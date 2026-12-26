<?php

namespace Tests\Feature\Shared;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CommitsData;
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

    /** @return array{?string, ?string} */
    private function context(): array
    {
        $r = DB::selectOne('select app.current_user_id() as u, app.current_organization_id() as o');

        return [$r->u, $r->o];
    }
}

class ProbeJob implements ShouldQueue
{
    use Queueable;

    public static ?string $user = null;

    public function __construct(private string $userId) {}

    public function handle(): void
    {
        self::$user = Actor::run($this->userId, null, fn () => DB::selectOne('select app.current_user_id() as u')->u);
    }
}
