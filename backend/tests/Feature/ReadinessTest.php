<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsData;
use Tests\Support\ProbeJob;
use Tests\TestCase;

/** The backup itself, and what a real failure of the archive looks like here, are for infra/backup/restore-drill.sh. */
class ReadinessTest extends TestCase
{
    use CommitsData;

    private const CHECKS = ['database', 'wal_archiving', 'last_backup_age_seconds', 'last_audit_export_age_seconds', 'last_audit_flag_age_seconds', 'redis', 'queue_age_seconds'];

    private const FROM_DATABASE = ['wal_archiving', 'last_backup_age_seconds', 'last_audit_export_age_seconds', 'last_audit_flag_age_seconds'];

    private string $archiving;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('2', config('database.redis.default.database'));
        Redis::flushdb();

        // The database of the tests keeps no WAL archive.
        $this->archiving = $this->owner()->scalar("select pg_get_functiondef('app.wal_archiving()'::regprocedure)");
        $this->archiving('true');
        $this->backup('1 hour');
        $this->owner()->insert("insert into audit_progress (task, done_at) values ('export', now()), ('flag', now())");
    }

    protected function tearDown(): void
    {
        $this->owner()->unprepared($this->archiving);
        parent::tearDown();
    }

    public function test_ready_when_all_is_well(): void
    {
        $this->ready()->assertOk()->assertExactJson(['status' => 'ok', 'checks' => array_fill_keys(self::CHECKS, 'ok')]);
    }

    /** Both at once would take the time of both, so each has its own test. */
    #[DataProvider('unreachable')]
    public function test_a_database_that_does_not_answer_is_named_in_time(bool $silent): void
    {
        $this->breakConnection('database.connections.pgsql.port', $silent);

        $this->assertNotReady(['database'], self::FROM_DATABASE);
    }

    #[DataProvider('unreachable')]
    public function test_a_redis_that_does_not_answer_is_named_in_time(bool $silent): void
    {
        $this->breakConnection('database.redis.default.port', $silent);

        $this->assertNotReady(['redis'], ['queue_age_seconds']);
    }

    /** @return array<string, array{bool}> */
    public static function unreachable(): array
    {
        return ['nobody listens' => [false], 'somebody listens and says nothing' => [true]];
    }

    public function test_a_backup_is_old_after_26_hours(): void
    {
        $this->backup('25 hours 59 minutes');
        $this->ready()->assertOk();

        $this->backup('26 hours 1 minute');
        $this->assertNotReady(['last_backup_age_seconds']);
    }

    public function test_without_any_backup_it_is_not_ready(): void
    {
        $this->owner()->delete('delete from backup_status');

        $this->assertNotReady(['last_backup_age_seconds']);
    }

    public function test_a_failing_wal_archive_is_named(): void
    {
        $this->archiving('false');

        $this->assertNotReady(['wal_archiving']);
    }

    /** As it really is here: the server of the tests has no archive at all. */
    public function test_a_server_without_an_archive_is_not_ready(): void
    {
        $this->owner()->unprepared($this->archiving);

        $this->assertNotReady(['wal_archiving']);
    }

    #[DataProvider('auditTasks')]
    public function test_an_audit_command_that_stands_still_is_named(string $task, string $young, string $old, string $check): void
    {
        $this->owner()->update("update audit_progress set done_at = now() - interval '$young' where task = ?", [$task]);
        $this->ready()->assertOk();

        $this->owner()->update("update audit_progress set done_at = now() - interval '$old' where task = ?", [$task]);
        $this->assertNotReady([$check]);

        $this->owner()->delete('delete from audit_progress where task = ?', [$task]);
        $this->assertNotReady([$check]);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function auditTasks(): array
    {
        return [
            'export' => ['export', '44 minutes', '46 minutes', 'last_audit_export_age_seconds'],
            'flag' => ['flag', '19 minutes', '21 minutes', 'last_audit_flag_age_seconds'],
        ];
    }

    public function test_a_job_that_nobody_takes_is_named(): void
    {
        Queue::connection('redis')->push(new ProbeJob('waiting'));
        $this->ready()->assertOk();

        $this->travel(6)->minutes();
        $this->assertNotReady(['queue_age_seconds']);
    }

    public function test_a_job_for_later_is_late_only_after_its_time(): void
    {
        Queue::connection('redis')->later(3600, new ProbeJob('later'));
        $this->travel(64)->minutes();
        $this->ready()->assertOk();

        $this->travel(2)->minutes();
        $this->assertNotReady(['queue_age_seconds']);
    }

    public function test_a_job_whose_worker_died_is_named(): void
    {
        Queue::connection('redis')->push(new ProbeJob('taken'));
        $this->assertNotNull(Queue::connection('redis')->pop());
        $this->ready()->assertOk();

        $this->travel(7)->minutes();
        $this->assertNotReady(['queue_age_seconds']);
    }

    /** It is as old as before, but has only just come back. */
    public function test_a_job_that_is_tried_again_is_not_late(): void
    {
        $queue = Queue::connection('redis');
        $queue->push(new ProbeJob('again'));
        $queue->pop()->release(600);
        $this->travel(601)->seconds();
        $queue->migrateExpiredJobs($queue->getQueue(null).':delayed', $queue->getQueue(null));
        $this->ready()->assertOk();

        $queue->push(new ProbeJob('new'));
        $this->travel(6)->minutes();
        $this->assertNotReady(['queue_age_seconds']);
    }

    public function test_a_job_behind_many_that_are_tried_again_is_found(): void
    {
        $queue = Queue::connection('redis');
        $again = json_encode(['attempts' => 1, 'createdAt' => now()->getTimestamp()]);
        Redis::rpush($queue->getQueue(null), ...array_fill(0, 1200, $again));
        $this->ready()->assertOk();

        $queue->push(new ProbeJob('behind them'));
        $this->travel(6)->minutes();
        $this->assertNotReady(['queue_age_seconds']);
    }

    /** So many that nobody looks further: they are late themselves. */
    public function test_a_queue_full_of_jobs_that_are_tried_again_is_named(): void
    {
        $queue = Queue::connection('redis');
        Redis::rpush($queue->getQueue(null), ...array_fill(0, 5001, json_encode(['attempts' => 1, 'createdAt' => now()->getTimestamp()])));

        $this->assertNotReady(['queue_age_seconds']);
    }

    /** A clock that was put back must not hide for days that nothing runs. */
    public function test_what_is_said_to_be_in_the_future_is_not_well(): void
    {
        $this->backup('-1 hour');
        $this->owner()->update("update audit_progress set done_at = now() + interval '1 hour'");
        Redis::zadd(Queue::connection('redis')->getQueue(null).':reserved', now()->addHour()->getTimestamp(), '{}'); // This one is as it should be.

        $this->assertNotReady(['last_backup_age_seconds', 'last_audit_export_age_seconds', 'last_audit_flag_age_seconds']);
    }

    public function test_a_database_that_makes_it_wait_is_named_in_time(): void
    {
        $this->owner()->transaction(function () {
            $this->owner()->statement('lock table backup_status in access exclusive mode');

            $this->assertNotReady(['database'], self::FROM_DATABASE);
        });
    }

    #[DataProvider('strangers')]
    public function test_only_the_server_itself_gets_an_answer(array $server): void
    {
        $this->withServerVariables($server)->getJson('/api/v1/ready')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    /** @return array<string, array{array<string, string>}> */
    public static function strangers(): array
    {
        return [
            'another address' => [['REMOTE_ADDR' => '192.0.2.1']],
            'another address that says it is this one' => [['REMOTE_ADDR' => '192.0.2.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1']],
            'through a proxy on this server' => [['HTTP_X_FORWARDED_FOR' => '192.0.2.1']],
            'through a proxy, as this server' => [['HTTP_X_FORWARDED_FOR' => '127.0.0.1']],
            'Forwarded' => [['HTTP_FORWARDED' => 'for=192.0.2.1']],
            'X-Real-IP' => [['HTTP_X_REAL_IP' => '192.0.2.1']],
            'only the protocol' => [['HTTP_X_FORWARDED_PROTO' => 'https']],
            'Via' => [['HTTP_VIA' => '1.1 proxy']],
            'X-Forwarded-Host' => [['HTTP_X_FORWARDED_HOST' => 'medova.example']],
            'X-Forwarded-Port' => [['HTTP_X_FORWARDED_PORT' => '443']],
            'another X-Forwarded' => [['HTTP_X_FORWARDED_SERVER' => 'proxy']],
            'X-Client-IP' => [['HTTP_X_CLIENT_IP' => '192.0.2.1']],
            'CF-Connecting-IP' => [['HTTP_CF_CONNECTING_IP' => '192.0.2.1']],
            'True-Client-IP' => [['HTTP_TRUE_CLIENT_IP' => '192.0.2.1']],
            'X-Original-Forwarded-For' => [['HTTP_X_ORIGINAL_FORWARDED_FOR' => '192.0.2.1']],
        ];
    }

    #[DataProvider('loopback')]
    public function test_every_form_of_the_loopback_address_is_this_server(string $address): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $address])->getJson('/api/v1/ready')->assertOk();
    }

    /** @return list<array{string}> */
    public static function loopback(): array
    {
        return [['127.0.0.1'], ['::1'], ['::ffff:127.0.0.1']];
    }

    /** Whoever asks every few seconds is never told to wait, and changes nothing. */
    public function test_it_can_be_asked_often_and_changes_nothing(): void
    {
        for ($i = 0; $i < 70; $i++) {
            $this->ready()->assertOk();
        }
        $this->assertSame(0, Redis::dbsize());
        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
    }

    public function test_the_application_can_neither_read_nor_forge_the_backup(): void
    {
        $db = $this->app['db']->connection();

        foreach (['select * from app.backup_status', 'update app.backup_status set covers = now()', 'delete from app.backup_status', 'insert into app.backup_status (covers) values (now())'] as $sql) {
            try {
                $db->statement($sql);
                $this->fail($sql);
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode(), $sql);
            }
        }
    }

    private function ready(): TestResponse
    {
        return $this->getJson('/api/v1/ready');
    }

    /**
     * @param  list<string>  $failed
     * @param  list<string>  $unknown
     */
    private function assertNotReady(array $failed, array $unknown = []): void
    {
        $start = hrtime(true);
        $this->ready()->assertStatus(503)->assertExactJson([
            'status' => 'failed',
            'checks' => array_fill_keys($failed, 'failed') + array_fill_keys($unknown, 'unknown') + array_fill_keys(self::CHECKS, 'ok'),
        ]);
        $this->assertLessThan(3, (hrtime(true) - $start) / 1e9);
    }

    private function backup(string $age): void
    {
        $this->owner()->insert("insert into backup_status (covers) values (now() - interval '$age') on conflict (one) do update set covers = excluded.covers");
    }

    private function archiving(string $answer): void
    {
        $this->owner()->unprepared("create or replace function app.wal_archiving() returns boolean language sql stable security definer set search_path = pg_catalog, app, pg_temp as 'select $answer'");
    }

    private function breakConnection(string $port, bool $silent): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        config([$port => (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1)]);
        $silent ? $this->beforeApplicationDestroyed(fn () => fclose($listener)) : fclose($listener);
    }
}
