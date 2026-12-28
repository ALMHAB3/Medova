<?php

namespace Tests\Feature\Shared;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\TestCase;

/** Nothing of the application may hold a lock for long, because a revocation of a consent could be waiting for it. */
class DatabaseTimeoutTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn;

    public function test_the_application_has_limits_and_the_migrations_have_none(): void
    {
        $limits = fn ($db) => array_map(fn (string $name) => $db->scalar("select current_setting('$name')"), ['lock_timeout', 'statement_timeout', 'idle_in_transaction_session_timeout', 'transaction_timeout']);

        $this->assertSame(['10s', '10s', '5s', '10s'], $limits(DB::connection()));
        $this->assertSame(['0', '0', '0', '0'], $limits($this->owner()));
    }

    #[TestWith(['statement_timeout', 'select pg_sleep(1)'])]
    #[TestWith(['transaction_timeout', 'select pg_sleep(1)'])]
    #[TestWith(['transaction_timeout', 'select 1'])]
    #[TestWith(['idle_in_transaction_session_timeout', 'select 1'])]
    #[TestWith(['lock_timeout', 'select from organizations for update'])]
    public function test_a_request_that_takes_too_long_gets_a_clean_error(string $limit, string $sql): void
    {
        $administrator = Actors::administrator();
        Actors::organization();
        Route::group(['accounts' => ['staff']], fn () => Route::middleware('api')->get('/api/v1/_slow', function () use ($limit, $sql) {
            $limit === 'transaction_timeout' || DB::statement("set local $limit = '100ms'");
            $limit === 'lock_timeout' || usleep(400_000);

            return DB::select($sql);
        }));
        if ($limit === 'transaction_timeout') { // It counts from the beginning of the transaction, so it must be known then.
            config(["database.connections.pgsql.server_options.$limit" => '300ms']);
            DB::purge('pgsql');
        }
        $this->owner()->beginTransaction();

        try {
            $this->owner()->select('select from organizations for update');
            $this->as($administrator)->getJson('/api/v1/_slow')->assertStatus(503)->assertJsonPath('error.code', 'unavailable')->assertDontSee('select');
        } finally {
            $this->owner()->rollBack();
            config(["database.connections.pgsql.server_options.$limit" => '10s']);
            $limit === 'transaction_timeout' && DB::purge('pgsql');
        }

        $this->as($administrator)->getJson('/api/v1/admin/organizations')->assertOk(); // On a new connection, if that one was closed.
    }

    /** Two that wait for each other. PostgreSQL ends the one that looks last, a second after it began to wait: the request. */
    public function test_a_deadlock_gets_a_clean_error(): void
    {
        $administrator = Actors::administrator();
        Route::group(['accounts' => ['staff']], fn () => Route::middleware('api')->get('/api/v1/_deadlock', function () {
            DB::select('select pg_advisory_xact_lock(1)');
            usleep(2_000_000);

            return DB::select('select pg_advisory_xact_lock(2)');
        }));

        [$answer, $other] = $this->parallel([
            function () use ($administrator) {
                $response = $this->as($administrator)->getJson('/api/v1/_deadlock');

                return [$response->status(), $response->json('error.code')];
            },
            fn () => $this->owner()->transaction(function ($owner) {
                $owner->select('select pg_advisory_xact_lock(2)');
                usleep(300_000);
                $owner->select('select pg_advisory_xact_lock(1)');

                return 'went on';
            }),
        ]);

        $this->assertSame([[503, 'unavailable'], 'went on'], [$answer, $other]);
    }
}
