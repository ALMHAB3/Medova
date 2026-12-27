<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\KnownDevices;
use App\Modules\Accounts\Login;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn;

    #[TestWith(['sms', '091 000 0001'])]
    #[TestWith(['sms', '٠٠٢١٨٩١٠٠٠٠٠٠١'])]
    #[TestWith(['email', ' Test@Example.com '])]
    public function test_login_with_phone_or_verified_email(string $channel, string $login): void
    {
        $this->patient(['channel' => $channel]);

        $response = $this->login(['login' => $login])->assertOk();

        $this->assertSame(['token'], array_keys($response->json()));
        $this->assertSignedIn($response->json('token'));
        $this->assertSame([['allowed', 'login_succeeded', $this->userId(), null]], $this->audit('login%'));
    }

    /** The fourth email is of an account that also has an unverified one, the last login is nobody's. */
    #[DataProvider('refused')]
    public function test_every_refused_login_is_answered_identically(array $change): void
    {
        $this->patient();
        $this->staffWithoutPassword();
        $hashes = $this->countHashes();
        $reference = $this->login(['password' => 'wrong password'])->assertStatus(401)->assertJsonPath('error.code', 'invalid_login');

        $response = $this->login($change)->assertStatus(401);

        $this->assertSame($reference->getContent(), $response->getContent());
        $this->assertSame($this->names($reference), $this->names($response));
        $this->assertCount(2, $hashes->checked);
        $options = password_get_info($hashes->checked[0]);
        $this->assertSame('argon2id', $options['algoName']);
        $this->assertSame($options, password_get_info($hashes->checked[1]));
        $this->assertSame(1, $this->owner()->table('personal_access_tokens')->count());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function refused(): array
    {
        return [
            'unknown phone' => [['login' => '0910000009']],
            'unknown email' => [['login' => 'nobody@example.com']],
            'unverified email' => [['login' => 'test@example.com']],
            'username' => [['login' => 'test_user']],
            'malformed' => [['login' => '12 !']],
            'staff without a password' => [['app' => 'staff', 'login' => '0920000009']],
            'staff in the app of patients' => [['login' => '0920000009']],
            'patient in the app of staff' => [['app' => 'staff']],
            'new device' => [['password' => 'wrong password', 'device_id' => self::NEW_DEVICE]],
        ];
    }

    public function test_a_failed_login_is_audited_with_the_account_only_if_it_exists(): void
    {
        $this->patient();

        $this->login(['password' => 'wrong password'])->assertStatus(401);
        $this->login(['login' => 'nobody@example.com'])->assertStatus(401);

        $this->assertSame([['denied', 'login_failed', null, $this->userId()], ['denied', 'login_failed', null, null]], $this->audit('login%'));
    }

    #[TestWith([['app' => null]])]
    #[TestWith([['app' => 'doctor']])]
    #[TestWith([['login' => null]])]
    #[TestWith([['login' => ['0910000001']]])]
    #[TestWith([['password' => null]])]
    #[TestWith([['device_id' => 'my-phone']])]
    public function test_an_incomplete_form_is_422(array $change): void
    {
        $this->login($change)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_unknown_device_logs_in_and_sends_one_notice_known_device_sends_none(): void
    {
        $this->patient(['channel' => 'email']);
        $this->assertSame([], $this->takeNotices());

        $this->login(['login' => 'test@example.com'])->assertOk();
        $this->assertSame([], $this->takeNotices());

        $this->login(['login' => 'test@example.com', 'device_id' => self::NEW_DEVICE])->assertOk();
        $this->assertSame([['email', 'test@example.com', 'new_device']], $this->takeNotices());

        $this->login(['login' => 'test@example.com', 'device_id' => strtoupper(self::NEW_DEVICE)])->assertOk();
        $this->assertSame([], $this->takeNotices());
    }

    public function test_a_notice_that_cannot_be_sent_does_not_stop_the_login(): void
    {
        $this->patient();
        $this->sender->down = true;

        $this->assertSignedIn($this->login(['device_id' => self::NEW_DEVICE])->assertOk()->json('token'));
    }

    public function test_a_burst_of_new_devices_does_not_flood_the_owner(): void
    {
        $this->assertSame(5, config('medova.limits.notices_per_account_and_kind_per_hour'));
        config(['medova.limits.notices_per_account_and_kind_per_hour' => 2]);
        $token = $this->patient();

        foreach (range(2, 5) as $i) {
            $this->login(['device_id' => "01900000-0000-4000-8000-00000000000$i"])->assertOk();
        }
        $this->assertCount(2, $this->takeNotices());

        // Another account has a limit of its own.
        $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        $this->login(['login' => '0910000002', 'device_id' => self::NEW_DEVICE])->assertOk();
        $this->assertSame([['sms', '+218910000002', 'new_device']], $this->takeNotices());

        // Another kind of notice still arrives.
        $this->changePassword($token)->assertNoContent();
        $this->assertCount(1, $this->takeNotices());
    }

    public function test_a_queued_notice_holds_no_contact_in_clear_and_is_sent_again_after_a_failure(): void
    {
        $this->patient();
        $this->useRedisQueue();
        $this->login(['device_id' => self::NEW_DEVICE])->assertOk();

        $payload = Redis::lindex('queues:default', 0);
        $this->assertStringNotContainsString('910000001', $payload.base64_decode(json_decode($payload)->data->command));

        $this->sender->down = true;
        $this->runQueue();
        $this->sender->down = false;
        $this->travel(1)->hours();
        $this->runQueue();
        $this->assertSame([['sms', '+218910000001', 'new_device']], $this->takeNotices());
    }

    public function test_a_new_login_on_the_same_device_replaces_its_token(): void
    {
        $first = $this->patient();
        $other = $this->login(['device_id' => self::NEW_DEVICE])->json('token');

        $second = $this->login()->assertOk()->json('token');

        $this->assertSignedOut($first);
        $this->assertSignedIn($second);
        $this->assertSignedIn($other);
    }

    public function test_simultaneous_logins_on_one_new_device_leave_one_token_and_send_one_notice(): void
    {
        $this->patient();
        $this->useRedisQueue();

        $results = $this->parallel(array_fill(0, 5, fn () => $this->login(['device_id' => self::NEW_DEVICE])->status()));

        $this->assertSame(array_fill(0, 5, 200), $results);
        $this->assertSame(2, $this->owner()->table('personal_access_tokens')->count());
        $this->runQueue();
        $this->assertCount(1, $this->takeNotices());
    }

    #[TestWith(['0910000001'])]
    #[TestWith(['0910000009'])]
    public function test_after_ten_failures_in_15_minutes_the_login_waits(string $login): void
    {
        $this->assertSame(10, config('medova.limits.password_failures_per_account_per_15_minutes'));
        $this->patient();
        $form = ['login' => $login, 'device_id' => self::NEW_DEVICE];

        for ($i = 0; $i < 10; $i++) {
            $this->login(['password' => "wrong $i"] + $form)->assertStatus(401);
        }

        // The right password waits too. No hash is computed, so the answer does not even take longer.
        $hashes = $this->countHashes();
        $response = $this->login($form)->assertStatus(429)->assertJsonPath('error.code', 'too_many_requests');
        $this->assertEqualsWithDelta(900, (int) $response->headers->get('Retry-After'), 30);
        $this->assertSame([], $hashes->checked);

        // Another address does not help.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $this->login($form)->assertStatus(429);
    }

    public function test_failures_from_other_devices_do_not_lock_out_the_owner(): void
    {
        $this->patient();
        for ($i = 0; $i < 11; $i++) {
            $last = $this->login(['password' => 'wrong', 'device_id' => sprintf('01900000-0000-4000-8000-%012d', $i)]);
        }
        $last->assertStatus(429);

        $this->login()->assertOk();

        // The known device has a limit of its own.
        for ($i = 0; $i < 10; $i++) {
            $this->login(['password' => 'wrong'])->assertStatus(401);
        }
        $this->login()->assertStatus(429);
    }

    /** A device is known for its own account only. */
    public function test_a_device_of_another_account_is_unknown(): void
    {
        $this->patient();
        $this->patient(['username' => 'other_user', 'phone' => '0910000002', 'device_id' => self::NEW_DEVICE]);
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 1]);

        $this->login(['password' => 'wrong', 'device_id' => self::NEW_DEVICE])->assertStatus(401);
        $this->login(['password' => 'wrong', 'device_id' => '01900000-0000-4000-8000-0000000000d3'])->assertStatus(429);
    }

    public function test_failures_per_client(): void
    {
        $this->assertSame(50, config('medova.limits.password_failures_per_client_per_15_minutes'));
        config(['medova.limits.password_failures_per_client_per_15_minutes' => 3]);
        $this->patient();

        foreach (range(1, 3) as $i) {
            $this->login(['login' => "092000000$i"])->assertStatus(401);
        }
        $this->login(['device_id' => self::NEW_DEVICE])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        $this->login(['device_id' => self::NEW_DEVICE])->assertOk();
    }

    /** Many customers of a mobile network share one address, and any of them could fill its counter. */
    public function test_failures_from_the_same_address_do_not_lock_out_a_known_device(): void
    {
        config(['medova.limits.auth_requests_per_client_per_minute' => 1000]);
        $token = $this->patient();
        for ($i = 0; $i < 50; $i++) {
            $this->login(['login' => sprintf('09200000%02d', $i)])->assertStatus(401);
        }
        $this->login(['login' => '0920000099'])->assertStatus(429);

        $token = $this->login()->assertOk()->json('token');
        $this->addContact($token, 'email', 'new@example.com')->assertStatus(202);
        $this->changePassword($token)->assertNoContent();

        // Nor do its own failures count against the others there.
        config(['medova.limits.password_failures_per_client_per_15_minutes' => 51]);
        $this->login(['password' => 'wrong'])->assertStatus(401);
        $this->login(['login' => '0920000098'])->assertStatus(401);
        $this->login(['login' => '0920000097'])->assertStatus(429);
    }

    public function test_every_spelling_of_a_phone_shares_one_counter(): void
    {
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 3]);
        $this->patient();

        foreach (['0910000001', '+218 91-000-0001', '٠٠٢١٨٩١٠٠٠٠٠٠١'] as $login) {
            $this->login(['login' => $login, 'password' => 'wrong', 'device_id' => self::NEW_DEVICE])->assertStatus(401);
        }
        $this->login(['login' => '910000001', 'device_id' => self::NEW_DEVICE])->assertStatus(429);
    }

    public function test_successful_logins_are_not_counted(): void
    {
        config(['medova.limits.password_failures_per_client_per_15_minutes' => 2, 'medova.limits.password_failures_per_account_per_15_minutes' => 2]);
        $this->patient();

        $this->login(['password' => 'wrong'])->assertStatus(401);
        foreach (range(1, 4) as $i) {
            $this->login()->assertOk();
        }
        $this->login(['password' => 'wrong'])->assertStatus(401);
        $this->login()->assertStatus(429);

        // The same for the counter of the client, which only unknown devices use.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);
        foreach (range(2, 5) as $i) {
            $this->login(['device_id' => "01900000-0000-4000-8000-00000000000$i"])->assertOk();
        }
    }

    public function test_parallel_wrong_passwords_never_compare_more_than_ten(): void
    {
        $this->patient();

        $results = $this->parallel(array_fill(0, 14, fn () => $this->login(['password' => 'wrong', 'device_id' => self::NEW_DEVICE])->status()));

        sort($results);
        $this->assertSame([...array_fill(0, 10, 401), ...array_fill(0, 4, 429)], $results);
    }

    /** The old password was right when it was checked, but the token must not outlive it. */
    public function test_a_login_that_a_password_change_overtakes_gets_no_token(): void
    {
        $this->patient();
        $hashes = $this->countHashes();
        $hashes->afterCheck = fn () => $this->owner()->table('users')->update(['password' => $hashes->make('changed meanwhile')]);

        $this->login()->assertStatus(401)->assertJsonPath('error.code', 'invalid_login');
        $this->assertSame(0, $this->owner()->table('audit_logs')->where('action', 'login_succeeded')->count());
    }

    public function test_the_database_shows_devices_to_their_owner_only_and_keeps_hashes(): void
    {
        $this->patient();
        $this->login(['device_id' => self::NEW_DEVICE])->assertOk();
        $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        $a = $this->userId();
        $b = $this->userId('other_user');

        $rows = fn (string $user) => Actor::run($user, null, fn () => DB::table('known_devices')->get()->all());
        $this->assertCount(2, $rows($a));
        $this->assertCount(1, $rows($b));
        $this->assertSame(0, DB::table('known_devices')->count());
        $this->assertNotSame($rows($a)[0]->device_hash, $rows($a)[1]->device_hash);

        $all = json_encode([$rows($a), $this->owner()->table('personal_access_tokens')->get()]);
        $this->assertStringNotContainsString(self::REGISTERED, $all);
        $this->assertStringNotContainsString(self::NEW_DEVICE, $all);

        foreach ([
            fn () => DB::table('known_devices')->insert(['user_id' => $b, 'device_hash' => str_repeat('a', 64)]),
            fn () => DB::table('known_devices')->delete(),
            fn () => DB::table('known_devices')->update(['user_id' => $b]),
        ] as $forbidden) {
            $this->assertThrows(fn () => Actor::run($a, null, $forbidden), fn (QueryException $e) => $e->getCode() === '42501');
        }
    }

    /** A plain hash of an id that a client shows elsewhere could be recognised. */
    public function test_the_device_hash_depends_on_the_key(): void
    {
        $hash = KnownDevices::hash(self::REGISTERED);
        $this->assertSame($hash, KnownDevices::hash(strtoupper(self::REGISTERED)));

        Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $this->assertNotSame($hash, KnownDevices::hash(self::REGISTERED));
    }

    public function test_the_same_device_is_seen_again(): void
    {
        $this->patient();
        $user = $this->userId();
        $seen = fn () => Actor::run($user, null, fn () => DB::table('known_devices')->sole());
        $before = $seen();

        $this->login()->assertOk();

        $this->assertSame($before->first_seen_at, $seen()->first_seen_at);
        $this->assertGreaterThan($before->last_seen_at, $seen()->last_seen_at);
    }

    public function test_staff_sessions_last_12_hours(): void
    {
        $this->staffWithoutPassword();
        $this->owner()->table('users')->update(['password' => Hash::make(self::PASSWORD)]);

        $this->login(['app' => 'staff', 'login' => '0920000009'])->assertOk();

        $this->assertEqualsWithDelta(time() + 12 * 3600, strtotime($this->owner()->table('personal_access_tokens')->value('expires_at')), 30);
    }

    public function test_a_token_is_made_only_for_the_actor(): void
    {
        $this->patient();
        $user = User::query()->sole();

        $this->assertThrows(fn () => Login::issueToken($user, self::NEW_DEVICE), \LogicException::class);
        $this->assertFalse(Actor::run($user->id, null, fn () => KnownDevices::has($user->id, self::NEW_DEVICE)));
        $this->assertTrue(Actor::run($user->id, null, fn () => KnownDevices::has($user->id, self::REGISTERED)));
    }

    /** Notes the hash that each check really compared with. */
    private function countHashes(): Hasher
    {
        $hasher = new class(Hash::driver()) implements Hasher
        {
            public array $checked = [];

            public ?\Closure $afterCheck = null;

            public function __construct(private readonly Hasher $real) {}

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checked[] = $hashedValue;
                $right = $this->real->check($value, $hashedValue, $options);
                $this->afterCheck && ($this->afterCheck)();

                return $right;
            }

            public function make($value, array $options = [])
            {
                return $this->real->make($value, $options);
            }

            public function info($hashedValue)
            {
                return $this->real->info($hashedValue);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->real->needsRehash($hashedValue, $options);
            }
        };
        Hash::swap($hasher);

        return $hasher;
    }

    /** @return list<string> */
    private function names($response): array
    {
        return array_keys($response->headers->all());
    }

    private function staffWithoutPassword(): void
    {
        $this->owner()->table('users')->insert(['id' => $this->owner()->scalar('select uuidv7()'), 'kind' => 'staff', 'phone' => '+218920000009', 'phone_verified_at' => now()]);
    }
}
