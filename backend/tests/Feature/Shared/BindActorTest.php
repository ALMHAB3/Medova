<?php

namespace Tests\Feature\Shared;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;
use RuntimeException;
use Tests\Support\CommitsData;
use Tests\Support\ProbeJob;
use Tests\TestCase;

class BindActorTest extends TestCase
{
    use CommitsData;

    private const USER = '01900000-0000-7000-8000-00000000000a';

    private const PATIENT = '01900000-0000-7000-8000-00000000000c';

    public function test_the_request_runs_as_its_user(): void
    {
        Route::get('/api/v1/_who', fn () => ['user' => $this->currentUser()])->middleware('actor');

        $this->getJson('/api/v1/_who')->assertOk()->assertExactJson(['user' => null]);
        $this->actingAs(new GenericUser(['id' => self::USER]))->getJson('/api/v1/_who')->assertExactJson(['user' => self::USER]);
        $this->assertNull($this->currentUser());
    }

    public function test_the_organization_header_is_not_trusted(): void
    {
        Route::get('/api/v1/_where', fn () => ['organization' => DB::selectOne('select app.current_organization_id() as o')->o])->middleware('actor');

        $this->getJson('/api/v1/_where', ['X-Organization-Id' => self::PATIENT])->assertOk()->assertExactJson(['organization' => null]);
    }

    /** Route bindings read the database, so they must already see the actor. */
    public function test_the_actor_is_set_after_login_and_before_route_bindings(): void
    {
        Route::bind('probe', fn () => $this->currentUser());
        Route::group(['accounts' => ['patient']], fn () => Route::get('/api/v1/_bound/{probe}', fn (string $probe) => ['user' => $probe])->middleware(['api', 'actor', 'auth']));

        $this->getJson('/api/v1/_bound/x')->assertStatus(401);
        $this->actingAs(new GenericUser(['id' => self::USER, 'kind' => 'patient']))->getJson('/api/v1/_bound/x')->assertExactJson(['user' => self::USER]);
    }

    public function test_a_successful_request_commits(): void
    {
        $this->route(fn () => ['ok' => true]);

        $this->postJson('/api/v1/_work')->assertOk();

        $this->assertSame(['work_done', 'work_refused'], $this->actions());
    }

    public function test_a_redirect_commits(): void
    {
        $this->route(fn () => redirect('/api/v1/health', 303));

        $this->postJson('/api/v1/_work')->assertStatus(303);

        $this->assertSame(['work_done', 'work_refused'], $this->actions());
    }

    /** The work is saved by then, so an error would make the client repeat it. */
    public function test_a_queue_that_is_down_does_not_fail_saved_work(): void
    {
        Exceptions::fake();
        config([
            'database.redis.down' => ['host' => '127.0.0.1', 'port' => 1, 'max_retries' => 0],
            'queue.connections.redis.connection' => 'down',
        ]);
        $ran = false;
        $this->route(function () use (&$ran) {
            ProbeJob::dispatch(self::USER)->onConnection('redis');
            DB::afterCommit(function () use (&$ran) {
                $ran = true;
            });

            return ['ok' => true];
        });

        $this->postJson('/api/v1/_work')->assertOk();

        $this->assertTrue($ran);
        $this->assertSame(['work_done', 'work_refused'], $this->actions());
        Exceptions::assertReported(RedisException::class);
    }

    #[DataProvider('failures')]
    public function test_a_failed_request_rolls_back_but_keeps_the_denied_entry(string $failure, int $status, string $code): void
    {
        $this->route(fn (Request $request) => match ($failure) {
            'api error' => throw new ApiError('record_closed', 'الملف مغلق.', 404),
            'validation' => $request->validate(['phone' => 'required']),
            'exception' => throw new RuntimeException('secret detail'),
            'database' => DB::select('select 1/0'),
            'returned' => response()->json(['error' => ['code' => 'returned']], 409),
            'thrown response' => throw new HttpResponseException(response()->json(['error' => ['code' => 'thrown']], 409)),
        });

        $response = $this->postJson('/api/v1/_work')->assertStatus($status)->assertJsonPath('error.code', $code)->assertDontSee('secret detail');

        $this->assertSame(['work_refused'], $this->actions());
        $this->assertSame($response->headers->get('X-Request-Id'), $this->owner()->table('audit_logs')->value('request_id'));
        $this->assertNull($this->currentUser());
    }

    /** @return array<string, array{string, int, string}> */
    public static function failures(): array
    {
        return [
            'ApiError' => ['api error', 404, 'record_closed'],
            'validation error' => ['validation', 422, 'validation_failed'],
            'unexpected exception' => ['exception', 500, 'server_error'],
            'database error' => ['database', 500, 'server_error'],
            'returned error response' => ['returned', 409, 'returned'],
            'thrown response' => ['thrown response', 409, 'thrown'],
        ];
    }

    public function test_a_denied_entry_that_cannot_be_written_keeps_the_denial(): void
    {
        Log::spy();
        Route::get('/api/v1/_denied', function () {
            Audit::denied('record_opened', self::PATIENT, 'Not a code');
            throw new ApiError('record_closed', 'الملف مغلق.', 404);
        })->middleware('actor');

        $this->getJson('/api/v1/_denied')->assertStatus(404)->assertJsonPath('error.code', 'record_closed');
        Log::shouldHaveReceived('error')->with('Denied audit entry not saved', ['action' => 'record_opened', 'reason' => 'invalid'])->once();
    }

    public function test_the_address_is_the_connection_and_not_a_forwarded_header(): void
    {
        $this->route(fn () => ['ok' => true]);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/v1/_work', [], ['X-Forwarded-For' => '198.51.100.1', 'Forwarded' => 'for=198.51.100.1', 'X-Real-Ip' => '198.51.100.1'])
            ->assertOk();

        $this->assertSame(['203.0.113.7', '203.0.113.7'], $this->owner()->table('audit_logs')->pluck('ip')->all());
    }

    public function test_request_id_is_returned_in_header(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');
        $this->route(function () {
            Log::info('probe');

            return ['ok' => true];
        });

        try {
            $id = $this->postJson('/api/v1/_work')->assertOk()->headers->get('X-Request-Id');

            $this->assertTrue(Str::isUuid($id));
            $this->assertSame([$id, $id], $this->owner()->table('audit_logs')->pluck('request_id')->all());
            $this->assertStringContainsString($id, file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function test_every_response_has_a_new_request_id_from_the_server(): void
    {
        Route::get('/api/v1/_boom', fn () => throw new RuntimeException);
        $sent = (string) Str::uuid();
        $ids = [];

        foreach (['/api/v1/health' => 200, '/api/v1/_nothing' => 404, '/api/v1/_boom' => 500, '/api/v1/%FF' => 400] as $path => $status) {
            $ids[] = $id = $this->getJson($path, ['X-Request-Id' => $sent])->assertStatus($status)->headers->get('X-Request-Id');
            $this->assertTrue(Str::isUuid($id), $path);
        }

        $this->assertNotContains($sent, $ids);
        $this->assertCount(4, array_unique($ids));
    }

    private function route(callable $end): void
    {
        Route::post('/api/v1/_work', function (Request $request) use ($end) {
            Audit::allowed('work_done');
            Audit::denied('work_refused', self::PATIENT, 'no_consent');

            return $end($request);
        })->middleware('actor');
    }

    private function currentUser(): ?string
    {
        return DB::selectOne('select app.current_user_id() as u')->u;
    }

    /** @return list<string> */
    private function actions(): array
    {
        return $this->owner()->table('audit_logs')->orderBy('action')->pluck('action')->all();
    }
}
