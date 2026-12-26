<?php

namespace Tests\Feature;

use Illuminate\Queue\Failed\NullFailedJobProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class PrivateLogTest extends TestCase
{
    private const PRIVATE = '0910000001';

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->log = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $this->log]);
        Log::forgetChannel('single');

        $owner = DB::connection('pgsql_owner');
        $owner->statement('drop table if exists app.log_probe');
        $owner->statement('create table app.log_probe (phone text unique)');
        $owner->statement('grant select, insert on app.log_probe to medova_app');
        DB::table('log_probe')->insert(['phone' => self::PRIVATE]);
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql_owner')->statement('drop table if exists app.log_probe');
        unlink($this->log);

        parent::tearDown();
    }

    #[DataProvider('wrapping')]
    public function test_a_database_error_is_logged_without_its_values(bool $wrapped): void
    {
        Route::get('/api/v1/_duplicate', function () use ($wrapped) {
            try {
                DB::table('log_probe')->insert(['phone' => self::PRIVATE]);
            } catch (Throwable $e) {
                throw $wrapped ? new RuntimeException('Saving failed: '.$e->getMessage(), 0, $e) : $e;
            }
        });

        $this->getJson('/api/v1/_duplicate')->assertStatus(500)->assertJsonPath('error.code', 'server_error');

        $log = file_get_contents($this->log);
        $this->assertStringNotContainsString(self::PRIVATE, $log);
        $this->assertStringContainsString('23505', $log);
        $this->assertStringContainsString('values (?)', $log);
        $this->assertStringContainsString('PrivateLogTest.php:', $log);
        $this->assertStringContainsString($wrapped ? 'RuntimeException' : 'UniqueConstraintViolationException', $log);
        $this->assertSame(1, substr_count($log, 'testing.ERROR'));
    }

    /** @return array<string, array{bool}> */
    public static function wrapping(): array
    {
        return ['direct' => [false], 'wrapped' => [true]];
    }

    /** PHP can print the arguments of each call in a stack trace, for example a password. */
    public function test_stack_traces_have_no_arguments(): void
    {
        ini_set('zend.exception_string_param_max_len', '15'); // PHP's own default; php.ini may hide it.
        Route::get('/api/v1/_boom', fn () => $this->fails(self::PRIVATE));

        $this->getJson('/api/v1/_boom')->assertStatus(500);

        $log = file_get_contents($this->log);
        $this->assertStringContainsString('fails(', $log);
        $this->assertStringNotContainsString(self::PRIVATE, $log);
    }

    public function test_failed_jobs_store_neither_payload_nor_exception(): void
    {
        $this->assertInstanceOf(NullFailedJobProvider::class, app('queue.failer'));
    }

    private function fails(string $value): never
    {
        throw new RuntimeException('unrelated');
    }
}
