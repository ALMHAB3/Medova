<?php

namespace App\Modules\Shared;

use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** Runs work in one transaction in which the database knows who is acting, and so which rows they may see. */
final class Actor
{
    /** Set only while its transaction is open. */
    private static ?self $current = null;

    /** @var list<Closure> */
    private array $afterwards = [];

    private function __construct(
        private readonly ?string $userId,
        private readonly ?string $organizationId,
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

            return DB::transaction(fn () => $work());
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException('A transaction that Actor did not start is already open.');
        }

        return $actor->begin($work);
    }

    /**
     * Runs $work for the same actor in a new transaction once the current one has ended, committed or not.
     * It cannot change the outcome: a failure is only reported.
     */
    public static function afterwards(Closure $work): void
    {
        self::ensureActive();
        self::$current->afterwards[] = $work;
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
            DB::beginTransaction();
            self::$current = $this;

            // The casts refuse a malformed id, which would otherwise be able to look like nobody.
            DB::select("select set_config('app.user_id', coalesce(cast(? as uuid)::text, ''), true), set_config('app.organization_id', coalesce(cast(? as uuid)::text, ''), true)", [$this->userId, $this->organizationId]);

            $result = $work();

            if (DB::transactionLevel() !== 1) {
                throw new LogicException('The work ended with a different transaction open.');
            }

            // Fails here if an earlier error was swallowed: COMMIT alone would silently roll back.
            DB::statement('set constraints all immediate');

            // Callbacks that run after the commit, such as queued jobs, are no longer part of this work.
            self::$current = null;
            DB::commit();

            return $result;
        } catch (Throwable $e) {
            self::$current = null;
            DB::rollBack(0);

            throw $e;
        } finally {
            self::$current = null;

            foreach ($this->afterwards as $afterwards) {
                try {
                    self::run($this->userId, $this->organizationId, $afterwards);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }
    }
}
