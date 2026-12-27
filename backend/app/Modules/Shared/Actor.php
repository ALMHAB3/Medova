<?php

namespace App\Modules\Shared;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;
use Throwable;

/** Runs work in one transaction in which the database knows who is acting, and so which rows they may see. */
final class Actor
{
    /** Set only while its transaction is open. */
    private static ?self $current = null;

    /** @var list<array{Closure, Closure}> */
    private array $afterwards = [];

    /** @var array<string, Closure> by the setting that says whether it is saved */
    private array $ensured = [];

    /** What the database was told, and must still know at the end. */
    private ?stdClass $settings = null;

    private function __construct(
        private readonly ?string $userId,
        private ?string $organizationId,
    ) {}

    /** Null means nobody is logged in, or no organization is chosen. */
    public static function run(?string $userId, ?string $organizationId, Closure $work): mixed
    {
        $actor = new self(
            $userId === null ? null : strtolower($userId),
            $organizationId === null ? null : strtolower($organizationId),
        );

        if (self::$current) {
            if ([$actor->userId, $actor->organizationId] !== [self::$current->userId, self::$current->organizationId]) {
                throw new LogicException('Another actor is already at work.');
            }

            return self::transaction($work);
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException('A transaction that Actor did not start is already open.');
        }

        return $actor->begin($work);
    }

    /**
     * Runs $work for the same actor in a new transaction once the current one has ended, committed or not.
     * It cannot change the outcome: a failure is only reported, and then $failed is called.
     */
    public static function afterwards(Closure $work, Closure $failed): void
    {
        self::ensureActive();
        self::$current->afterwards[] = [$work, $failed];
    }

    /**
     * Makes sure that $work is saved however this ends. $done says that it has just been done. If that is undone, by the
     * rollback of a part or of everything, it runs once more, for the same actor: at the end of this transaction, or in a new
     * one after it. If it fails there, that error takes the place of the result or the error that would have gone out.
     */
    public static function ensure(Closure $work, bool $done): void
    {
        self::ensureActive();
        $setting = 'app.ensured_'.count(self::$current->ensured);
        self::$current->ensured[$setting] = $work;

        if ($done) {
            DB::select("select set_config(?, 'yes', true)", [$setting]); // Undone together with the work.
        }
    }

    /**
     * From here on the current actor acts in this organization, also in the audit. For work that begins without one, such
     * as a request, and only once the database has said in this transaction that the user works there.
     */
    public static function enterOrganization(string $organizationId): void
    {
        self::ensureActive();

        if (self::$current->organizationId !== null) {
            throw new LogicException('The actor is in an organization already.');
        }
        self::$current->settings->organization_id = DB::scalar("select set_config('app.organization_id', cast(? as uuid)::text, true)", [$organizationId]);
        self::$current->organizationId = self::$current->settings->organization_id;
    }

    public static function userId(): string
    {
        return self::$current?->userId ?? throw new LogicException('Nobody is acting.');
    }

    /** The organization in which the current actor acts. */
    public static function organizationId(): string
    {
        return self::$current?->organizationId ?? throw new LogicException('No organization has been chosen.');
    }

    public static function ensureActive(): void
    {
        if (! self::$current) {
            throw new LogicException('This must be called inside Actor::run.');
        }
    }

    private function begin(Closure $work): mixed
    {
        try {
            return self::transaction(function () use ($work) {
                self::$current = $this;

                // The casts refuse a malformed id, which would otherwise be able to look like nobody.
                // app.run tells this transaction from one that the work might put in its place.
                $this->settings = DB::selectOne(<<<'SQL'
                    select set_config('app.user_id', coalesce(cast(? as uuid)::text, ''), true) as user_id,
                        set_config('app.organization_id', coalesce(cast(? as uuid)::text, ''), true) as organization_id,
                        set_config('app.run', gen_random_uuid()::text, true) as run
                    SQL, [$this->userId, $this->organizationId]);

                $result = $work();

                foreach ($this->ensured as $setting => $ensured) {
                    if (DB::scalar('select current_setting(?, true)', [$setting]) !== 'yes') {
                        $ensured();
                    }
                }

                // This query also fails if an earlier error was swallowed: COMMIT alone would silently roll back.
                if (DB::transactionLevel() !== 1 || $this->settings != DB::selectOne("select current_setting('app.user_id', true) as user_id, current_setting('app.organization_id', true) as organization_id, current_setting('app.run', true) as run")) {
                    throw new LogicException('The work ended in a different transaction or as a different actor.');
                }

                // Callbacks that run after the commit, such as queued jobs, are no longer part of this work.
                self::$current = null;

                return $result;
            });
        } catch (Throwable $e) {
            self::$current = null;

            foreach ($this->ensured as $ensured) {
                self::run($this->userId, $this->organizationId, $ensured);
            }

            throw $e;
        } finally {
            self::$current = null;

            foreach ($this->afterwards as [$afterwards, $failed]) {
                try {
                    self::run($this->userId, $this->organizationId, $afterwards);
                } catch (Throwable $e) {
                    report($e);
                    $failed();
                }
            }
        }
    }

    /** Like DB::transaction, but a rollback that fails, as on a lost connection, does not hide the original error. */
    private static function transaction(Closure $work): mixed
    {
        $level = DB::transactionLevel();

        try {
            DB::beginTransaction();
            $result = $work();
            DB::commit();

            return $result;
        } catch (Throwable $e) {
            try {
                DB::rollBack($level);
            } catch (Throwable $rollback) {
                report($rollback);

                // The state of the connection is unknown, so the next work must open a new one.
                DB::disconnect();
            }

            throw $e;
        }
    }
}
