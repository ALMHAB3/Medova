<?php

namespace Tests\Feature\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\RateLimit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class TwoFactorTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const PHONE = '+218920000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    /** Every route that exists, so that a later one cannot be forgotten. */
    public function test_staff_without_two_factor_reaches_nothing_else(): void
    {
        $this->staff(self::PHONE, 'administrator');
        $token = $this->staffLogin(self::PHONE)->json('token');
        $routes = $this->signedInRoutes('staff');
        usort($routes, fn (array $a, array $b) => str_ends_with($a[1], 'logout') <=> str_ends_with($b[1], 'logout')); // It ends the session.
        $reached = [];

        foreach ($routes as [$method, $uri]) {
            $response = $this->as($token)->json($method, $uri);
            if ($response->status() !== 403 || $response->json('error.code') !== 'two_factor_required') {
                $reached[] = $uri;
            }
        }

        $this->assertSame(['/api/v1/auth/two-factor/setup', '/api/v1/auth/two-factor/confirm', '/api/v1/auth/two-factor/verify', '/api/v1/auth/logout'], $reached);
    }

    /** One person may have both accounts, but a token is only ever good for its own. */
    public function test_a_token_reaches_only_the_routes_of_its_kind_of_account(): void
    {
        $patient = $this->patient();
        $this->staff(self::PHONE, 'administrator');
        $staff = $this->passedLogin(self::PHONE);
        $kinds = ['patient' => $patient, 'staff' => $staff];

        foreach ($kinds as $kind => $token) {
            $others = array_udiff($this->signedInRoutes(), $this->signedInRoutes($kind), fn ($a, $b) => $a <=> $b);
            $this->assertNotEmpty($others);
            foreach ($others as [$method, $uri]) {
                $this->as($token)->json($method, $uri)->assertStatus(404)->assertJsonPath('error.code', 'not_found');
            }
        }

        foreach (Route::getRoutes() as $route) {
            $this->assertSame(match (true) {
                str_starts_with($route->uri(), 'api/v1/me') => ['patient'],
                str_starts_with($route->uri(), 'api/v1/admin'), str_starts_with($route->uri(), 'api/v1/organization') => ['staff'],
                default => $route->getAction('accounts'),
            }, $route->getAction('accounts'), $route->uri());
        }

        // Whoever forgets to say whom a route is for has closed it.
        Route::middleware('api')->get('/api/v1/_forgotten', fn () => 'open');
        foreach ($kinds as $token) {
            $this->as($token)->getJson('/api/v1/_forgotten')->assertStatus(404);
        }
    }

    public function test_setup_confirm_and_a_later_login(): void
    {
        $id = $this->staff(self::PHONE);
        $login = $this->staffLogin(self::PHONE)->assertOk()->assertJsonPath('two_factor', 'setup');
        $token = $login->json('token');

        $url = $this->twoFactor($token, 'setup')->assertOk()->json('otpauth_url');
        $this->assertStringStartsWith('otpauth://totp/Medova:', $url);
        $this->assertStringNotContainsString('920000001', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(32, strlen($query['secret']));

        $this->twoFactor($token, 'confirm', ['code' => $this->wrongTotp($query['secret'])])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $codes = $this->twoFactor($token, 'confirm', ['code' => $this->totp($query['secret'])])->assertOk()->json('recovery_codes');
        $this->assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/', $code);
        }

        // This session has shown the code already.
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertOk();
        $this->assertSame([['sms', self::PHONE, 'two_factor_changed']], $this->takeNotices());
        $this->assertSame([
            ['allowed', 'two_factor_setup_started', $id, null],
            ['denied', 'two_factor_failed', $id, null],
            ['allowed', 'two_factor_changed', $id, null],
        ], $this->audit('two_factor%'));

        // The state belongs to the session: the next login starts without it.
        $next = $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->assertJsonPath('two_factor', 'verify')->json('token');
        $this->as($next)->getJson('/api/v1/auth/sessions')->assertStatus(403);
        $this->twoFactor($next, 'verify', ['code' => $this->totp($query['secret'], 1)])->assertNoContent();
        $this->as($next)->getJson('/api/v1/auth/sessions')->assertOk();
        $again = $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->json('token');
        $this->as($again)->getJson('/api/v1/auth/sessions')->assertStatus(403);
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertOk();
    }

    public function test_nothing_to_verify_before_the_setup(): void
    {
        $this->staff(self::PHONE);
        $token = $this->staffLogin(self::PHONE)->json('token');

        $this->twoFactor($token, 'verify', ['code' => '123456'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->twoFactor($token, 'confirm', ['code' => '123456'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->twoFactor($token, 'verify')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        // A setup that was not confirmed counts for nothing.
        $secret = $this->startTwoFactor($token);
        $this->twoFactor($token, 'verify', ['code' => $this->totp($secret)])->assertStatus(422);
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertStatus(403);
    }

    public function test_two_factor_secret_is_encrypted_at_rest(): void
    {
        $this->staff(self::PHONE);
        $token = $this->staffLogin(self::PHONE)->json('token');
        $secret = $this->startTwoFactor($token);
        $stored = fn () => json_encode([$this->owner()->table('two_factor_secrets')->get(), $this->owner()->table('two_factor_recovery_codes')->get()]);
        $this->assertStringNotContainsString($secret, $stored());

        $codes = $this->twoFactor($token, 'confirm', ['code' => $this->totp($secret)])->json('recovery_codes');

        $this->assertStringNotContainsString($secret, $stored());
        foreach ($codes as $code) {
            foreach ([$code, str_replace('-', '', $code), hash('sha256', $code), hash('sha256', str_replace('-', '', $code))] as $readable) {
                $this->assertStringNotContainsString($readable, $stored());
            }
        }
    }

    #[TestWith([-2, 422])]
    #[TestWith([-1, 204])]
    #[TestWith([1, 204])]
    #[TestWith([2, 422])]
    public function test_a_code_is_good_one_step_before_and_after_its_time(int $steps, int $status): void
    {
        [$secret, $token] = $this->enrolled();

        $this->twoFactor($token, 'verify', ['code' => $this->totp($secret, $steps)])->assertStatus($status);
    }

    public function test_same_totp_code_cannot_be_reused(): void
    {
        $this->staff(self::PHONE);
        $first = $this->staffLogin(self::PHONE)->json('token');
        [$secret] = $this->setUpTwoFactor($first);
        $second = $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->json('token');

        // Not even the one that confirmed the setup.
        $this->twoFactor($second, 'verify', ['code' => $this->totp($secret)])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->twoFactor($second, 'verify', ['code' => $this->totp($secret, 1)])->assertNoContent();
        $this->twoFactor($first, 'verify', ['code' => $this->totp($secret, 1)])->assertStatus(422);
        // An earlier step does not come back either.
        $this->twoFactor($first, 'verify', ['code' => $this->totp($secret)])->assertStatus(422);
    }

    public function test_one_totp_code_opens_one_session_when_sent_from_several_at_once(): void
    {
        [$secret] = $this->enrolled();
        $code = $this->totp($secret);
        $tokens = array_map(fn (int $i) => $this->staffLogin(self::PHONE, ['device_id' => "01900000-0000-4000-8000-00000000000$i"])->json('token'), range(1, 4));

        $results = $this->parallel(array_map(fn (string $token) => fn () => $this->twoFactor($token, 'verify', ['code' => $code])->status(), $tokens));

        sort($results);
        $this->assertSame([204, 422, 422, 422], $results);
    }

    public function test_recovery_code_works_once(): void
    {
        [, $token, $codes, $id] = $this->enrolled();
        $this->takeNotices();

        // As people type it.
        $typed = strtolower(str_replace(['-', '0', '1'], [' ', 'o', 'l'], $codes[0]));
        $this->twoFactor($token, 'verify', ['code' => " $typed "])->assertNoContent();

        $this->as($token)->getJson('/api/v1/auth/sessions')->assertOk();
        $this->assertSame([['sms', self::PHONE, 'recovery_code_used']], $this->takeNotices());
        $this->assertSame([['allowed', 'recovery_code_used', $id, null]], $this->audit('recovery_code%'));
        $next = $this->staffLogin(self::PHONE)->json('token');
        $this->twoFactor($next, 'verify', ['code' => $codes[0]])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->twoFactor($next, 'verify', ['code' => $codes[1]])->assertNoContent();
        $this->assertSame(8, $this->owner()->table('two_factor_recovery_codes')->count());
    }

    public function test_one_recovery_code_sent_many_times_at_once_works_once(): void
    {
        [, , $codes] = $this->enrolled();
        $tokens = array_map(fn (int $i) => $this->staffLogin(self::PHONE, ['device_id' => "01900000-0000-4000-8000-00000000000$i"])->json('token'), range(1, 4));

        $results = $this->parallel(array_map(fn (string $token) => fn () => $this->twoFactor($token, 'verify', ['code' => $codes[3]])->status(), $tokens));

        sort($results);
        $this->assertSame([204, 422, 422, 422], $results);
    }

    public function test_a_recovery_code_of_another_person_does_not_work(): void
    {
        [, , $codes] = $this->enrolled();
        [, $other] = $this->enrolled('+218920000002');

        $this->twoFactor($other, 'verify', ['code' => $codes[0]])->assertStatus(422);
        $this->assertSame(20, $this->owner()->table('two_factor_recovery_codes')->count());
    }

    /** Codes of the app and recovery codes share one counter, whatever the session. */
    public function test_sixth_wrong_two_factor_code_is_refused_over_http(): void
    {
        $this->assertSame(5, config('medova.limits.two_factor_failures_per_account_per_15_minutes'));
        [$secret, $token, $codes] = $this->enrolled();
        $other = $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->json('token');

        foreach ([$this->wrongTotp($secret), 'AAAAA-AAAAA', $this->wrongTotp($secret), 'x', $this->wrongTotp($secret)] as $wrong) {
            $this->twoFactor($token, 'verify', ['code' => $wrong])->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        }

        foreach ([$this->totp($secret), $codes[0]] as $right) {
            $response = $this->twoFactor($other, 'verify', ['code' => $right])->assertStatus(429);
            $this->assertEqualsWithDelta(900, (int) $response->headers->get('Retry-After'), 30);
        }
        // Five wrong codes, and two that were not even compared.
        $this->assertSame(['invalid_code' => 5, 'too_many_attempts' => 2], array_count_values($this->owner()->table('audit_logs')->where('action', 'two_factor_failed')->pluck('reason')->all()));

        // Someone else is not affected, and right codes are not counted.
        [, $free, $codes] = $this->enrolled('+218920000002');
        foreach (range(0, 6) as $i) {
            $this->twoFactor($free, 'verify', ['code' => $codes[$i]])->assertNoContent();
        }
    }

    public function test_parallel_wrong_two_factor_codes_never_compare_more_than_five(): void
    {
        [$secret, $token] = $this->enrolled();
        $wrong = $this->wrongTotp($secret);

        $results = $this->parallel(array_fill(0, 12, fn () => $this->twoFactor($token, 'verify', ['code' => $wrong])->status()));

        sort($results);
        $this->assertSame([...array_fill(0, 5, 422), ...array_fill(0, 7, 429)], $results);
        $this->assertSame(5, $this->owner()->table('audit_logs')->where('reason', 'invalid_code')->count());
    }

    /** Whoever gets this far has the password. */
    public function test_the_owner_hears_once_that_the_wrong_codes_are_used_up(): void
    {
        [$secret, $token] = $this->enrolled();
        $wrong = fn () => $this->twoFactor($token, 'verify', ['code' => $this->wrongTotp($secret)]);
        $this->takeNotices();

        foreach (range(1, 4) as $i) {
            $wrong()->assertStatus(422);
        }
        $this->assertSame([], $this->takeNotices());
        $wrong()->assertStatus(422);
        $this->assertSame([['sms', self::PHONE, 'two_factor_failures']], $this->takeNotices());

        foreach (range(1, 3) as $i) {
            $wrong()->assertStatus(429);
        }
        // Not even when one place becomes free within the same quarter of an hour.
        RateLimit::forget('two-factor-failures', $this->owner()->table('users')->value('id'));
        foreach (range(1, 5) as $i) {
            $wrong()->assertStatus(422);
        }
        $this->assertSame([], $this->takeNotices());
    }

    public function test_right_codes_never_count_towards_the_notice(): void
    {
        [$secret, $token, $codes] = $this->enrolled();
        foreach (range(1, 4) as $i) {
            $this->twoFactor($token, 'verify', ['code' => $this->wrongTotp($secret)])->assertStatus(422);
        }
        $this->takeNotices();

        $this->twoFactor($token, 'verify', ['code' => $codes[0]])->assertNoContent();

        $this->assertSame([['sms', self::PHONE, 'recovery_code_used']], $this->takeNotices());
    }

    public function test_staff_still_need_two_factor_after_recovery(): void
    {
        [$secret] = $this->enrolled();

        $this->completeRecovery($this->recover('0920000001', 'staff'), app: 'staff')->assertNoContent();
        $token = $this->staffLogin(self::PHONE, ['password' => self::NEW_PASSWORD])->assertOk()->assertJsonPath('two_factor', 'verify')->json('token');

        $this->as($token)->getJson('/api/v1/auth/sessions')->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');
        $this->twoFactor($token, 'verify', ['code' => $this->totp($secret)])->assertNoContent();
    }

    /** Someone with only the password must not bind an app of their own in place of the owner's. */
    public function test_replacing_the_authenticator_needs_a_passed_session_and_the_password(): void
    {
        [$secret, $token, $codes] = $this->enrolled();
        $thief = $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->json('token');
        $this->twoFactor($token, 'verify', ['code' => $this->totp($secret)])->assertNoContent();
        $this->takeNotices();

        $this->twoFactor($thief, 'setup', ['password' => self::PASSWORD])->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');
        $this->twoFactor($token, 'setup')->assertStatus(422)->assertJsonPath('error.code', 'wrong_password');
        $this->twoFactor($token, 'setup', ['password' => 'wrong'])->assertStatus(422)->assertJsonPath('error.code', 'wrong_password');
        $new = $this->startTwoFactor($token, ['password' => self::PASSWORD]);
        $this->twoFactor($thief, 'confirm', ['code' => $this->totp($new)])->assertStatus(403);

        // The old app works until the new one is confirmed.
        $this->twoFactor($token, 'verify', ['code' => $this->totp($secret, 1)])->assertNoContent();
        $this->travel(60)->seconds();
        $newCodes = $this->twoFactor($token, 'confirm', ['code' => $this->totp($new)])->assertOk()->json('recovery_codes');

        $this->assertSame([], array_intersect($codes, $newCodes));
        $this->assertSame(10, $this->owner()->table('two_factor_recovery_codes')->count());
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertOk();
        $this->as($thief)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->assertSame([['sms', self::PHONE, 'two_factor_changed']], $this->takeNotices());
        $next = $this->staffLogin(self::PHONE)->json('token');
        foreach ([$this->totp($secret, 1), $codes[1]] as $old) {
            $this->twoFactor($next, 'verify', ['code' => $old])->assertStatus(422);
        }
        $this->twoFactor($next, 'verify', ['code' => $this->totp($new, 1)])->assertNoContent();
    }

    /** Two sessions with the password only: whoever confirms first closes it for the other. */
    public function test_two_first_setups_at_once_leave_one(): void
    {
        $this->staff(self::PHONE);
        $tokens = [$this->staffLogin(self::PHONE)->json('token'), $this->staffLogin(self::PHONE, ['device_id' => self::NEW_DEVICE])->json('token')];
        $secret = $this->startTwoFactor($tokens[0]);

        $results = $this->parallel(array_map(fn (string $token) => fn () => $this->twoFactor($token, 'confirm', ['code' => $this->totp($secret)])->status(), $tokens));

        sort($results);
        $this->assertSame([200, 401], $results);
        $this->assertSame(10, $this->owner()->table('two_factor_recovery_codes')->count());
        $this->assertSame(1, $this->owner()->table('personal_access_tokens')->count());
    }

    public function test_the_database_shows_two_factor_to_its_owner_only(): void
    {
        [, , , $a] = $this->enrolled();
        [, , , $b] = $this->enrolled('+218920000002');

        foreach (['two_factor_secrets' => 1, 'two_factor_recovery_codes' => 10] as $table => $own) {
            $this->assertSame(0, DB::table($table)->count());
            $this->assertSame($own, Actor::run($a, null, fn () => DB::table($table)->count()));
            $this->assertSame(0, Actor::run($a, null, fn () => DB::table($table)->where('user_id', $b)->count()));
        }
        $this->assertSame(0, Actor::run($a, null, fn () => DB::table('two_factor_secrets')->where('user_id', $b)->update(['pending_secret' => 'x'])));
        $this->assertSame(0, Actor::run($a, null, fn () => DB::table('two_factor_recovery_codes')->where('user_id', $b)->delete()));
        $this->assertThrows(
            fn () => Actor::run($a, null, fn () => DB::table('two_factor_recovery_codes')->insert(['user_id' => $b, 'code_hash' => str_repeat('a', 64)])),
            fn (QueryException $e) => $e->getCode() === '42501',
        );
    }

    /**
     * An account with two-factor, and a new session that has not shown a code. No step is used up yet.
     *
     * @return array{string, string, list<string>, string} secret, token, recovery codes, user id
     */
    private function enrolled(string $phone = self::PHONE): array
    {
        $id = $this->staff($phone);
        [$secret, $codes] = $this->setUpTwoFactor($this->staffLogin($phone)->json('token'));
        $this->owner()->table('two_factor_secrets')->where('user_id', $id)->update(['last_used_step' => 1]);

        return [$secret, $this->staffLogin($phone)->json('token'), $codes, $id];
    }

    /** @return list<array{string, string}> method and path */
    private function signedInRoutes(?string $kind = null): array
    {
        $routes = [];
        foreach (Route::getRoutes() as $route) {
            $accounts = $route->getAction('accounts');
            if ($accounts !== null && ($kind === null || in_array($kind, $accounts))) {
                $routes[] = [$route->methods()[0], '/'.preg_replace_callback('/\{(\w+)}/', fn ($m) => $m[1] === 'role' ? 'support' : '01900000-0000-7000-8000-0000000000ff', $route->uri())];
            }
        }

        return $routes;
    }
}
