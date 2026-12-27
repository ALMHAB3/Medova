<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\VerificationCodes;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\TestCase;

class VerificationCodesTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel;

    private const PHONE = '+218910000001';

    public function test_the_payload_comes_back_with_the_right_code_only(): void
    {
        $id = $this->codes()->issue('some_purpose', 'sms', self::PHONE, ['name' => 'قيمة']);

        $this->assertInvalid($id, 'other_purpose', $this->sender->lastCode());
        $this->assertInvalid($id, 'some_purpose', $this->wrongCode());
        $this->assertSame(['name' => 'قيمة'], $this->codes()->consume($id, 'some_purpose', $this->sender->lastCode()));
    }

    public function test_the_table_holds_nothing_readable(): void
    {
        $this->codes()->issue('some_purpose', 'sms', self::PHONE, ['name' => 'private-name']);
        $code = $this->sender->lastCode();

        $row = $this->owner()->table('verification_codes')->sole();
        $text = json_encode($row).base64_decode($row->payload);
        foreach (['910000001', 'private-name', hash('sha256', $code), hash('sha256', self::PHONE)] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
        $this->assertStringNotContainsString("\"$code\"", $text);
    }

    public function test_the_application_cannot_touch_the_table_itself(): void
    {
        foreach (['select 1 from verification_codes', 'delete from verification_codes', 'update verification_codes set attempts = 0'] as $sql) {
            $this->assertThrows(fn () => DB::statement($sql), fn (QueryException $e) => $e->getCode() === '42501');
        }

        $tables = $this->owner()->select("select relname from pg_class where relnamespace = 'app'::regnamespace and relname in ('patients', 'verification_codes', 'users', 'known_devices') and relrowsecurity and relforcerowsecurity");
        $this->assertCount(4, $tables);

        $functions = $this->owner()->select("select proconfig, proacl::text as acl from pg_proc where pronamespace = 'app'::regnamespace and prosecdef");
        $this->assertGreaterThanOrEqual(6, count($functions));
        foreach ($functions as $function) {
            $this->assertStringContainsString('search_path=pg_catalog, app, pg_temp', $function->proconfig);
            $this->assertDoesNotMatchRegularExpression('/[{,]=X/', $function->acl); // An entry without a name is PUBLIC.
        }
    }

    public function test_parallel_wrong_codes_never_compare_more_than_five(): void
    {
        $id = $this->codes()->issue('some_purpose', 'sms', self::PHONE, ['a' => 1]);

        // A code can be compared only with what this function returns.
        $results = $this->parallel(array_fill(0, 12, fn () => DB::select('select * from app.try_verification_code(?, ?)', [$id, 'some_purpose'])));

        $compared = array_merge(...$results);
        $this->assertCount(5, $compared);
        $this->assertCount(5, array_filter(array_column($compared, 'payload')));
        $this->assertInvalid($id, 'some_purpose', $this->sender->lastCode());
    }

    public function test_parallel_right_codes_return_the_payload_once(): void
    {
        $id = $this->codes()->issue('some_purpose', 'sms', self::PHONE, ['a' => 1]);
        $code = $this->sender->lastCode();

        $results = $this->parallel(array_fill(0, 5, fn () => rescue(fn () => $this->codes()->consume($id, 'some_purpose', $code), report: false)));

        $this->assertSame([['a' => 1]], array_values(array_filter($results)));
    }

    public function test_parallel_wrong_codes_over_http_close_the_challenge(): void
    {
        $challenge = $this->challenge();

        $results = $this->parallel(array_fill(0, 12, fn () => $this->verify($challenge, $this->wrongCode())->status()));

        $this->assertSame(array_fill(0, 12, 422), $results);
        $this->assertSame(5, $this->owner()->table('verification_codes')->value('attempts'));
        $this->verify($challenge)->assertStatus(422);
    }

    public function test_three_sends_an_hour_per_destination(): void
    {
        foreach (range(1, 3) as $i) {
            $this->codes()->issue('some_purpose', 'sms', self::PHONE);
        }
        $this->assertThrows(fn () => $this->codes()->issue('some_purpose', 'sms', self::PHONE), TooManyRequestsHttpException::class);
        $this->codes()->issue('some_purpose', 'sms', '+218910000002');

        // Move the oldest send out of the hour: one place is free again, not three.
        $key = Redis::keys('limit:sends-to:*');
        $this->assertCount(2, $key);
        foreach ($key as $name) {
            $name = str_replace(config('database.redis.options.prefix'), '', $name);
            $this->assertStringNotContainsString('910000001', $name);
            $oldest = Redis::zrange($name, 0, 0)[0];
            Redis::zadd($name, (time() - 3601) * 1000, $oldest);
        }
        $this->codes()->issue('some_purpose', 'sms', self::PHONE);
        $this->assertThrows(fn () => $this->codes()->issue('some_purpose', 'sms', self::PHONE), TooManyRequestsHttpException::class);
    }

    public function test_sends_an_hour_per_client(): void
    {
        $this->assertSame(60, config('medova.limits.sends_per_client_per_hour'));
        config(['medova.limits.sends_per_client_per_hour' => 10]);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::1']);
        foreach (range(0, 9) as $i) {
            $this->register(['phone' => "091000001$i"])->assertStatus(202);
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2:ffff::9'])->register(['phone' => '0910000020'])->assertStatus(429);
        $this->assertEqualsWithDelta(3600, (int) $response->headers->get('Retry-After'), 30);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->register(['phone' => '0910000020'])->assertStatus(202);
    }

    public function test_parallel_sends_do_not_exceed_the_limit(): void
    {
        $results = $this->parallel(array_fill(0, 8, fn () => $this->register()->status()));

        sort($results);
        $this->assertSame([202, 202, 202, 429, 429, 429, 429, 429], $results);
        $this->assertSame(3, $this->owner()->table('verification_codes')->count());
    }

    public function test_without_redis_nothing_is_sent(): void
    {
        config(['database.redis.default' => ['host' => '127.0.0.1', 'port' => 1, 'max_retries' => 0]]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();

        $this->register()->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertThrows(fn () => $this->codes()->issue('some_purpose', 'sms', self::PHONE), fn (ApiError $e) => $e->errorCode === 'unavailable');
        $this->assertSame([], $this->sender->codes);
        $this->assertSame(0, $this->owner()->table('verification_codes')->count());
    }

    public function test_codes_are_refused_inside_a_transaction(): void
    {
        $this->assertThrows(fn () => Actor::run(null, null, fn () => $this->codes()->issue('some_purpose', 'sms', self::PHONE)), LogicException::class);
        $this->assertThrows(fn () => Actor::run(null, null, fn () => $this->codes()->consume(self::PHONE, 'some_purpose', '1')), LogicException::class);
        $this->assertSame([], $this->sender->codes);
    }

    public function test_expired_challenges_are_purged(): void
    {
        $this->codes()->issue('some_purpose', 'sms', self::PHONE);
        $this->owner()->update("update verification_codes set expires_at = now() - interval '1 second'");
        $kept = $this->codes()->issue('some_purpose', 'sms', self::PHONE);

        $this->artisan('verification-codes:purge')->assertSuccessful();

        $this->assertSame([$kept], $this->owner()->table('verification_codes')->pluck('id')->all());
        $this->artisan('schedule:list')->expectsOutputToContain('verification-codes:purge');
    }

    /** Otherwise anyone could use up the sends that the owner of a phone needs for recovery. */
    public function test_each_purpose_has_its_own_sends(): void
    {
        foreach (range(1, 3) as $i) {
            $this->codes()->issue('registration', 'sms', self::PHONE);
        }

        $this->codes()->issue('recovery', 'sms', self::PHONE);
        $this->assertCount(4, $this->sender->codes);
    }

    public function test_requests_a_minute_per_client(): void
    {
        $this->assertSame(30, config('medova.limits.auth_requests_per_client_per_minute'));
        config(['medova.limits.auth_requests_per_client_per_minute' => 4]);

        // A probed username, a delivery that failed and invalid input all count.
        $this->patient();
        $this->register()->assertJsonPath('error.code', 'username_taken');
        $this->sender->down = true;
        $this->register(['username' => 'other_user', 'phone' => '0910000002'])->assertStatus(503);

        $this->register([])->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests')->assertHeader('Retry-After');
        $this->verify('x', '1')->assertStatus(429);
        $this->getJson('/api/v1/health')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->verify('x', '1')->assertStatus(422);
    }

    public function test_a_reserved_challenge_sends_nothing_and_no_code_fits_it(): void
    {
        $id = $this->codes()->reserve('recovery', 'sms', self::PHONE);

        $this->assertSame([[], []], [$this->sender->codes, $this->sender->notices]);
        $this->assertNull($this->owner()->table('verification_codes')->sole()->code_hash);
        $this->assertInvalid($id, 'recovery', '123456');
        $this->assertSame(1, $this->owner()->table('verification_codes')->value('attempts'));

        // It counts as a send, whether or not the login exists.
        $this->codes()->reserve('recovery', 'sms', self::PHONE);
        $this->codes()->reserve('recovery', 'sms', self::PHONE);
        $this->assertThrows(fn () => $this->codes()->reserve('recovery', 'sms', self::PHONE), TooManyRequestsHttpException::class);
    }

    public function test_a_reserved_challenge_can_get_its_code_later(): void
    {
        $id = $this->codes()->reserve('recovery', 'sms', self::PHONE);

        // A job may run again after a failure; the newest code is the right one.
        $this->sender->down = true;
        $this->assertThrows(fn () => $this->codes()->fulfil($id, 'recovery', 'sms', self::PHONE, ['a' => 1]), fn (ApiError $e) => $e->errorCode === 'delivery_failed');
        $this->sender->down = false;
        $this->assertTrue($this->codes()->fulfil($id, 'recovery', 'sms', self::PHONE, ['a' => 1]));

        $this->assertSame(['a' => 1], $this->codes()->consume($id, 'recovery', $this->sender->lastCode()));
        $this->assertFalse($this->codes()->fulfil($id, 'recovery', 'sms', self::PHONE));
        $this->assertCount(1, $this->sender->codes);
    }

    public function test_only_the_reserved_destination_and_purpose_can_be_fulfilled(): void
    {
        $id = $this->codes()->reserve('recovery', 'sms', self::PHONE);

        $this->assertFalse($this->codes()->fulfil($id, 'recovery', 'sms', '+218910000002'));
        $this->assertFalse($this->codes()->fulfil($id, 'registration', 'sms', self::PHONE));
        for ($i = 0; $i < 5; $i++) {
            $this->assertInvalid($id, 'recovery', '123456');
        }
        $this->assertFalse($this->codes()->fulfil($id, 'recovery', 'sms', self::PHONE));
        $this->assertSame([], $this->sender->codes);
    }

    public function test_no_code_fits_the_challenge_of_a_taken_contact(): void
    {
        $this->patient();
        $id = $this->challenge(['username' => 'other_user']);

        $this->assertNull($this->owner()->table('verification_codes')->sole()->code_hash);
        $this->verify($id, $this->sender->lastCode())->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
    }

    public function test_an_invitation_lives_48_hours_and_everything_else_10_minutes(): void
    {
        foreach (['registration' => 600, 'recovery' => 600, 'invitation' => 172800] as $purpose => $seconds) {
            $id = $this->codes()->issue($purpose, 'sms', self::PHONE);
            $this->assertEqualsWithDelta($seconds, $this->owner()->scalar('select extract(epoch from expires_at - uuid_extract_timestamp(id)) from verification_codes where id = ?', [$id]), 1);
        }
    }

    public function test_a_new_invitation_replaces_the_earlier_one_once_it_is_sent(): void
    {
        $first = $this->codes()->issue('invitation', 'sms', self::PHONE, ['n' => 1]);
        $firstCode = $this->sender->lastCode();
        $other = $this->codes()->issue('invitation', 'sms', '+218910000002', ['n' => 2]);
        $otherCode = $this->sender->lastCode();

        $this->sender->down = true;
        $this->assertThrows(fn () => $this->codes()->issue('invitation', 'sms', self::PHONE), ApiError::class);
        $this->assertSame(2, $this->owner()->table('verification_codes')->count());

        $this->sender->down = false;
        $second = $this->codes()->issue('invitation', 'sms', self::PHONE, ['n' => 3]);
        $this->assertInvalid($first, 'invitation', $firstCode);
        $this->assertSame(['n' => 3], $this->codes()->consume($second, 'invitation', $this->sender->lastCode()));
        $this->assertSame(['n' => 2], $this->codes()->consume($other, 'invitation', $otherCode));
    }

    /** Anyone can start these for someone else's phone, so a new one must not cancel the owner's code. */
    #[TestWith(['registration'])]
    #[TestWith(['recovery'])]
    public function test_a_new_public_challenge_leaves_the_earlier_one_valid(string $purpose): void
    {
        $id = $this->codes()->issue($purpose, 'sms', self::PHONE, ['n' => 1]);
        $code = $this->sender->lastCode();
        $this->codes()->issue($purpose, 'sms', self::PHONE);

        $this->assertSame(['n' => 1], $this->codes()->consume($id, $purpose, $code));
    }

    public function test_the_code_hash_depends_on_the_key(): void
    {
        $id = $this->codes()->issue('some_purpose', 'sms', self::PHONE);
        $code = $this->sender->lastCode();
        $key = app('encrypter');

        Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $this->assertInvalid($id, 'some_purpose', $code);

        Crypt::swap($key);
        $this->assertSame([], $this->codes()->consume($id, 'some_purpose', $code));
    }

    private function codes(): VerificationCodes
    {
        return app(VerificationCodes::class);
    }

    private function assertInvalid(string $id, string $purpose, string $code): void
    {
        $this->assertThrows(fn () => $this->codes()->consume($id, $purpose, $code), fn (ApiError $e) => $e->errorCode === 'invalid_code');
    }
}
