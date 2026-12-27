<?php

namespace Tests\Feature\Shared;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CommitsData;
use Tests\Support\ProbeJob;
use Tests\TestCase;

class ActorTest extends TestCase
{
    use CommitsData;

    private const A = '01900000-0000-7000-8000-00000000000a';

    private const B = '01900000-0000-7000-8000-00000000000b';

    public function test_the_database_knows_the_actor(): void
    {
        $this->assertSame([self::A, self::B], Actor::run(self::A, self::B, fn () => $this->context()));
        $this->assertSame([self::A, null], Actor::run(self::A, null, fn () => $this->context()));
        $this->assertSame([null, null], Actor::run(null, null, fn () => $this->context()));
    }

    public function test_settings_do_not_leak_to_next_request(): void
    {
        $this->assertSame([null, null], $this->context());
        $backend = fn () => DB::selectOne('select pg_backend_pid() as pid')->pid;
        $first = $backend();

        Actor::run(self::A, self::B, fn () => null);
        $this->assertSame([null, null], $this->context());

        $this->assertThrows(fn () => Actor::run(self::A, self::B, fn () => throw new RuntimeException), RuntimeException::class);
        $this->assertSame([null, null], $this->context());

        $this->assertThrows(fn () => Actor::run(self::A, self::B, fn () => DB::select('select 1/0')), QueryException::class);
        $this->assertSame([null, null], $this->context());

        $this->assertSame([self::B, null], Actor::run(self::B, null, fn () => $this->context()));
        $this->assertSame($first, $backend(), 'The checks must share one database connection.');
    }

    public function test_an_invalid_id_is_refused_and_not_treated_as_a_guest(): void
    {
        foreach (['', 'x', "'"] as $id) {
            $this->assertThrows(fn () => Actor::run($id, null, fn () => $this->fail('The work ran.')), QueryException::class);
            $this->assertThrows(fn () => Actor::run(null, $id, fn () => $this->fail('The work ran.')), QueryException::class);
        }
    }

    #[DataProvider('others')]
    public function test_nested_other_actor_is_refused(?string $user, ?string $organization): void
    {
        $this->expectException(LogicException::class);

        Actor::run(self::A, self::B, fn () => Actor::run($user, $organization, fn () => $this->fail('The work ran.')));
    }

    /** @return array<string, array{?string, ?string}> */
    public static function others(): array
    {
        return [
            'other user' => [self::B, self::B],
            'other organization' => [self::A, self::A],
            'no organization' => [self::A, null],
            'nobody' => [null, null],
        ];
    }

    /** For a request, which checks in the transaction that the user works there. */
    public function test_an_actor_can_enter_one_organization_until_the_work_ends(): void
    {
        $denied = null;
        Actor::run(self::A, null, function () use (&$denied) {
            $this->assertThrows(fn () => Actor::organizationId(), LogicException::class);
            Actor::enterOrganization(strtoupper(self::B));
            $this->assertSame([[self::A, self::B], self::B], [$this->context(), Actor::organizationId()]);
            Actor::run(self::A, self::B, fn () => $this->assertSame([self::A, self::B], $this->context()));
            $this->assertThrows(fn () => Actor::run(self::A, null, fn () => null), LogicException::class);
            $this->assertThrows(fn () => Actor::enterOrganization(self::A), LogicException::class);
            Actor::afterwards(function () use (&$denied) {
                $denied = $this->context();
            }, fn () => null);
        });

        $this->assertSame([self::A, self::B], $denied);
        $this->assertSame([null, null], $this->context());
        $this->assertThrows(fn () => Actor::enterOrganization(self::B), LogicException::class);
        // Undone by a rollback to before it, it would be an institution only in PHP.
        $this->assertThrows(fn () => Actor::run(self::A, null, function () {
            rescue(fn () => DB::transaction(function () {
                Actor::enterOrganization(self::B);
                throw new RuntimeException;
            }), report: false);
        }), LogicException::class);
    }

    public function test_nested_same_actor_shares_the_transaction(): void
    {
        $transaction = fn () => DB::selectOne('select pg_current_xact_id()::text as id')->id;

        Actor::run(self::A, null, function () use ($transaction) {
            $outer = $transaction();

            $this->assertSame([$outer, self::A], Actor::run(strtoupper(self::A), null, fn () => [$transaction(), $this->context()[0]]));

            // A failed inner part can be handled without losing the outer work.
            $this->assertThrows(fn () => Actor::run(self::A, null, function () {
                Audit::allowed('inner_work');
                DB::select('select 1/0');
            }), QueryException::class);

            $this->assertSame([self::A, null], $this->context());
            Audit::allowed('outer_work');
        });

        $this->assertSame(['outer_work'], $this->owner()->table('audit_logs')->pluck('action')->all());
    }

    public function test_a_transaction_opened_elsewhere_is_refused(): void
    {
        DB::beginTransaction();

        try {
            $this->assertThrows(fn () => Actor::run(self::A, null, fn () => $this->fail('The work ran.')), LogicException::class);
        } finally {
            DB::rollBack();
        }

        $this->assertSame(self::A, Actor::run(self::A, null, fn () => $this->context()[0]));
    }

    /** Otherwise the settings of this actor would stay on the connection. */
    public function test_work_that_leaves_its_own_transaction_open_fails(): void
    {
        $this->assertThrows(fn () => Actor::run(self::A, null, function () {
            Audit::allowed('unfinished_work');
            DB::beginTransaction();
        }), LogicException::class);

        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame([null, null], $this->context());
        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
    }

    /** PostgreSQL answers COMMIT with a silent rollback when an earlier statement failed. */
    public function test_a_swallowed_database_error_is_not_reported_as_success(): void
    {
        $this->expectException(QueryException::class);

        Actor::run(self::A, null, function () {
            try {
                DB::select('select 1/0');
            } catch (QueryException) {
            }
        });
    }

    public function test_an_after_commit_callback_can_act_as_someone_else(): void
    {
        $seen = null;

        Actor::run(self::A, null, function () use (&$seen) {
            DB::afterCommit(function () use (&$seen) {
                $seen = Actor::run(self::B, null, fn () => $this->context());
            });
        });

        $this->assertSame([self::B, null], $seen);
    }

    public function test_a_callback_that_fails_after_commit_does_not_undo_success(): void
    {
        Exceptions::fake();
        $ran = [];

        $result = Actor::run(self::A, null, function () use (&$ran) {
            Audit::allowed('saved_work');
            DB::afterCommit(fn () => throw new RuntimeException('first'));
            Actor::run(self::A, null, fn () => DB::afterCommit(fn () => throw new RuntimeException('nested')));
            DB::afterCommit(function () use (&$ran) {
                $ran[] = 'last';
            });

            return 'result';
        });

        $this->assertSame(['result', ['last']], [$result, $ran]);
        $this->assertSame(['saved_work'], $this->owner()->table('audit_logs')->pluck('action')->all());
        Exceptions::assertReportedCount(2);
    }

    /** A deferred constraint is checked by COMMIT itself. */
    public function test_a_failed_commit_is_a_failure(): void
    {
        $this->owner()->unprepared('create table app.commit_probe (id int unique deferrable initially deferred); grant insert on app.commit_probe to medova_app');
        $ran = false;

        try {
            $this->assertThrows(fn () => Actor::run(self::A, null, function () use (&$ran) {
                Audit::allowed('lost_work');
                DB::afterCommit(function () use (&$ran) {
                    $ran = true;
                });
                DB::statement('insert into commit_probe values (1), (1)');
            }), fn (PDOException $e) => $e->getCode() === '23505');
        } finally {
            $this->owner()->statement('drop table app.commit_probe');
        }

        $this->assertFalse($ran);
        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
        $this->assertSame([null, null], $this->context());
    }

    #[DataProvider('nesting')]
    public function test_a_lost_connection_keeps_the_original_error(bool $nested): void
    {
        Exceptions::fake();
        $ran = false;
        $work = function () use (&$ran) {
            DB::afterCommit(function () use (&$ran) {
                $ran = true;
            });
            $this->loseConnection();
            throw new RuntimeException('original');
        };

        $this->assertThrows(
            fn () => Actor::run(self::A, null, $nested ? fn () => Actor::run(self::A, null, $work) : $work),
            RuntimeException::class,
            'original',
        );

        Exceptions::assertReported(PDOException::class);
        $this->assertSame([self::B, null], Actor::run(self::B, null, fn () => $this->context()));
        $this->assertFalse($ran, 'A callback of the lost work ran with the next one.');
    }

    public function test_a_rollback_callback_that_fails_does_not_hide_the_original_error(): void
    {
        Exceptions::fake();
        $ran = false;

        $this->assertThrows(fn () => Actor::run(self::A, null, function () use (&$ran) {
            DB::afterCommit(function () use (&$ran) {
                $ran = true;
            });
            DB::afterRollBack(fn () => throw new RuntimeException('rollback'));
            throw new RuntimeException('original');
        }), RuntimeException::class, 'original');

        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'rollback');
        $this->assertSame([self::B, null], Actor::run(self::B, null, fn () => $this->context()));
        $this->assertFalse($ran);
    }

    /** @return array<string, array{bool}> */
    public static function nesting(): array
    {
        return ['direct' => [false], 'nested' => [true]];
    }

    /** The work after the hidden commit would run as nobody, and the part before it could not be undone. */
    #[DataProvider('actors')]
    public function test_work_that_replaces_the_transaction_fails(?string $user): void
    {
        $this->assertThrows(fn () => Actor::run($user, null, function () {
            DB::commit();
            DB::beginTransaction();
            DB::statement("insert into audit_logs (action, outcome, request_id) values ('later_work', 'allowed', uuidv7())");
        }), LogicException::class);

        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_work_that_changes_the_actor_fails(): void
    {
        $this->expectException(LogicException::class);

        Actor::run(self::A, null, fn () => DB::select("select set_config('app.user_id', ?, true)", [self::B]));
    }

    /** @return array<string, array{?string}> */
    public static function actors(): array
    {
        return ['user' => [self::A], 'nobody' => [null]];
    }

    #[DataProvider('queues')]
    public function test_a_job_runs_only_after_commit(string $connection): void
    {
        $queue = 'test-'.Str::uuid();
        ProbeJob::$user = null;

        try {
            Actor::run(self::A, null, function () use ($connection, $queue) {
                ProbeJob::dispatch(self::B)->onConnection($connection)->onQueue($queue);

                $this->assertSame(0, Queue::connection($connection)->size($queue));
                $this->assertNull(ProbeJob::$user);
            });

            if ($connection === 'redis') {
                $this->assertSame(1, Queue::connection('redis')->size($queue));
                $this->artisan('queue:work', ['connection' => 'redis', '--queue' => $queue, '--once' => true])->assertSuccessful();
            }

            $this->assertSame(self::B, ProbeJob::$user);
        } finally {
            Queue::connection('redis')->clear($queue);
        }
    }

    #[DataProvider('queues')]
    public function test_a_job_is_dropped_when_the_work_rolls_back(string $connection): void
    {
        $queue = 'test-'.Str::uuid();
        ProbeJob::$user = null;

        try {
            $this->assertThrows(fn () => Actor::run(self::A, null, function () use ($connection, $queue) {
                ProbeJob::dispatch(self::B)->onConnection($connection)->onQueue($queue);
                throw new RuntimeException;
            }), RuntimeException::class);

            Actor::run(self::A, null, fn () => null); // A later commit must not release it either.

            $this->assertSame(0, Queue::connection($connection)->size($queue));
            $this->assertNull(ProbeJob::$user);
        } finally {
            Queue::connection('redis')->clear($queue);
        }
    }

    /** @return array<string, array{string}> */
    public static function queues(): array
    {
        return ['redis' => ['redis'], 'sync, used by the tests' => ['sync']];
    }

    /** Ends this connection from another one, as a database restart would. */
    private function loseConnection(): void
    {
        $pid = DB::selectOne('select pg_backend_pid() as pid')->pid;
        config(['database.connections.second' => config('database.connections.pgsql')]);

        DB::connection('second')->select('select pg_terminate_backend(?, 5000)', [$pid]);
        DB::purge('second');
    }

    /** @return array{?string, ?string} */
    private function context(): array
    {
        $r = DB::selectOne('select app.current_user_id() as u, app.current_organization_id() as o');

        return [$r->u, $r->o];
    }
}
