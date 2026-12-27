<?php

namespace Tests\Feature;

use App\Modules\Shared\ApiError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ErrorFormatTest extends TestCase
{
    #[DataProvider('debug')]
    public function test_unexpected_error_is_generic(bool $debug): void
    {
        config(['app.debug' => $debug]);
        Route::get('/api/v1/_boom', fn () => throw new RuntimeException('secret detail'));

        // Exact, so nothing such as a trace or a file name can sit next to the error.
        $this->getJson('/api/v1/_boom')->assertStatus(500)->assertExactJson([
            'error' => ['code' => 'server_error', 'message' => 'حدث خطأ غير متوقع. حاول مرة أخرى لاحقًا.'],
        ]);
    }

    /** @return array<string, array{bool}> */
    public static function debug(): array
    {
        return ['debug off' => [false], 'debug on' => [true]];
    }

    /** A client that forgets the Accept header must get the same JSON, not HTML or a redirect. */
    #[DataProvider('accept')]
    public function test_validation_error_lists_the_fields(string $accept): void
    {
        Route::post('/api/v1/_form', fn (Request $r) => $r->validate(['phone' => 'required']));

        $response = $this->post('/api/v1/_form', [], ['Accept' => $accept])->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonPath('error.fields.phone.0', 'حقل رقم الهاتف مطلوب.');

        $this->assertSame(['error'], array_keys($response->json()));
        $this->assertArabic($response->json('error.message'));
    }

    #[DataProvider('accept')]
    public function test_unauthenticated(string $accept): void
    {
        Route::get('/api/v1/_private', fn () => throw new AuthenticationException);
        Route::get('/api/v1/_guarded', fn () => 'no')->middleware('auth');

        foreach (['_private', '_guarded'] as $path) {
            $this->assertError($this->get("/api/v1/$path", ['Accept' => $accept]), 401, 'unauthenticated');
        }
    }

    /** @return array<string, array{string}> */
    public static function accept(): array
    {
        return ['json' => ['application/json'], 'browser' => ['text/html']];
    }

    public function test_not_found(): void
    {
        $this->assertError($this->get('/api/v1/_nothing'), 404, 'not_found');

        Route::get('/api/v1/_missing', fn () => abort(404, 'secret detail'));
        $this->assertError($this->get('/api/v1/_missing'), 404, 'not_found');
    }

    public function test_method_not_allowed(): void
    {
        $this->assertError($this->post('/api/v1/health'), 405, 'method_not_allowed');
    }

    public function test_too_many_requests_keeps_retry_after(): void
    {
        Route::get('/api/v1/_limited', fn () => 'ok')->middleware('throttle:1,1');

        $this->get('/api/v1/_limited')->assertOk();
        $response = $this->get('/api/v1/_limited');

        $this->assertError($response, 429, 'too_many_requests');
        $response->assertHeader('Retry-After');
    }

    public function test_other_http_errors_do_not_leak_their_message(): void
    {
        foreach ([400 => 'bad_request', 403 => 'forbidden', 418 => 'bad_request', 502 => 'server_error', 503 => 'unavailable'] as $status => $code) {
            Route::get("/api/v1/_http$status", fn () => throw new HttpException($status, 'secret detail'));
            $this->assertError($this->get("/api/v1/_http$status"), $status, $code);
        }
    }

    public function test_api_error_is_shown_as_given(): void
    {
        Route::get('/api/v1/_api', fn () => throw new ApiError('consent_ended', 'انتهت الموافقة.', 409));

        $this->getJson('/api/v1/_api')->assertStatus(409)
            ->assertExactJson(['error' => ['code' => 'consent_ended', 'message' => 'انتهت الموافقة.']]);
    }

    private function assertError($response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('error.code', $code)->assertDontSee('secret detail');
        $this->assertSame(['error' => ['code', 'message']], array_map(array_keys(...), $response->json()));
        $this->assertArabic($response->json('error.message'));
    }

    private function assertArabic(string $text): void
    {
        $this->assertMatchesRegularExpression('/^[\p{Arabic}\s.،؟]+$/u', $text);
    }

    /** Whatever the answer is, and whoever refused it. */
    public function test_no_answer_may_be_stored(): void
    {
        foreach (['/api/v1/health', '/api/v1/me', '/api/v1/nothing', '/api/v1/health?x=%00'] as $path) {
            $this->getJson($path)->assertHeader('Cache-Control', 'no-store, private');
        }
    }
}
