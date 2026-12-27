<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Sessions;
use App\Modules\Accounts\User;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\TestCase;

class SessionsTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn;

    public function test_a_user_lists_only_their_own_open_sessions(): void
    {
        $first = $this->withHeader('User-Agent', 'Medova/1.0 (Android 15)')->patient();
        $second = $this->withHeader('User-Agent', 'Medova/1.0 (iOS 26)')->login(['device_id' => self::NEW_DEVICE])->json('token');
        $this->login(['device_id' => '01900000-0000-4000-8000-0000000000d3'])->assertOk();
        $this->owner()->table('personal_access_tokens')->where('id', '>', explode('|', $second)[0])->update(['expires_at' => now()->subSecond()]);
        $this->patient(['username' => 'other_user', 'phone' => '0910000002']);

        $sessions = $this->as($first)->getJson('/api/v1/auth/sessions')->assertOk()->json('sessions');

        $this->assertSame([explode('|', $second)[0], explode('|', $first)[0]], array_column($sessions, 'id'));
        $this->assertSame(['Medova/1.0 (iOS 26)', 'Medova/1.0 (Android 15)'], array_column($sessions, 'device'));
        $this->assertSame([false, true], array_column($sessions, 'current'));
        $this->assertSame(['id', 'device', 'created_at', 'last_used_at', 'current'], array_keys($sessions[0]));
        $this->assertNull($sessions[0]['last_used_at']);
        $this->assertEqualsWithDelta(time(), strtotime($sessions[1]['last_used_at']), 30);
        $this->assertStringEndsWith('Z', $sessions[1]['created_at']);
    }

    #[DataProvider('agents')]
    public function test_the_device_label_is_cleaned(string $agent, ?string $label): void
    {
        $this->withServerVariables(['HTTP_USER_AGENT' => $agent])->patient();

        $this->assertSame($label, $this->owner()->table('personal_access_tokens')->value('device_label'));
    }

    /** @return array<string, array{string, ?string}> */
    public static function agents(): array
    {
        return [
            'spaces around' => ['  هاتف سامي ', 'هاتف سامي'],
            'too long' => [str_repeat('م', 300), str_repeat('م', 200)],
            'invalid utf-8' => ["Phone \xC3\x28", null],
            'control character' => ["Phone\x07", null],
            'direction override' => ["Phone\u{202E}", null],
            'empty' => ['', null],
        ];
    }

    public function test_logout_ends_this_session_only(): void
    {
        $first = $this->patient();
        $second = $this->login(['device_id' => self::NEW_DEVICE])->json('token');

        $this->as($first)->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertSignedOut($first);
        $this->assertSignedIn($second);
        $this->assertSame([['allowed', 'session_revoked', $this->userId(), explode('|', $first)[0]]], $this->audit('session%'));
    }

    public function test_a_user_ends_another_session_of_their_own(): void
    {
        $first = $this->patient();
        $second = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $id = explode('|', $second)[0];

        $this->as($first)->deleteJson("/api/v1/auth/sessions/$id")->assertNoContent();

        $this->assertSignedOut($second);
        $this->assertSignedIn($first);
        $this->assertSame([['allowed', 'session_revoked', $this->userId(), $id]], $this->audit('session%'));
        $this->as($first)->deleteJson("/api/v1/auth/sessions/$id")->assertStatus(404);
    }

    public function test_user_cannot_revoke_another_users_session(): void
    {
        $first = $this->patient();
        $other = $this->patient(['username' => 'other_user', 'phone' => '0910000002']);

        foreach ([explode('|', $other)[0], '01900000-0000-7000-8000-00000000000a', 'x'] as $id) {
            $this->as($first)->deleteJson("/api/v1/auth/sessions/$id")->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        }
        $this->assertSignedIn($other);
    }

    /** The table has no row security, so every query for a user's sessions starts in Sessions. */
    public function test_ending_sessions_never_reaches_another_user(): void
    {
        $this->patient();
        $other = $this->patient(['username' => 'other_user', 'phone' => '0910000002']);

        Sessions::endAll(User::query()->where('username', 'test_user')->sole());

        $this->assertSame([$this->userId('other_user')], $this->owner()->table('personal_access_tokens')->pluck('tokenable_id')->all());
        $this->assertSignedIn($other);

        foreach (glob(app_path('Modules/*/*.php')) as $file) {
            if (! in_array(basename($file), ['Sessions.php', 'PersonalAccessToken.php'])) {
                $this->assertDoesNotMatchRegularExpression('/personal_access_tokens|PersonalAccessToken::|tokens\(\)|createToken/', file_get_contents($file), $file);
            }
        }
    }

    public function test_expired_token_is_401(): void
    {
        $token = $this->patient();
        $this->assertSignedIn($token);

        $this->travel(90)->days();
        $this->travel(1)->minutes();

        $this->assertSignedOut($token);
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertStatus(401);
    }

    public function test_expired_sessions_are_deleted(): void
    {
        $this->patient();
        $this->travel(92)->days();
        $this->login(['device_id' => self::NEW_DEVICE])->assertOk();

        $this->artisan('sanctum:prune-expired')->assertSuccessful();

        $this->assertSame(1, $this->owner()->table('personal_access_tokens')->count());
        $this->artisan('schedule:list')->expectsOutputToContain('sanctum:prune-expired');
    }

    public function test_password_change_ends_all_other_sessions_and_notifies(): void
    {
        $first = $this->patient();
        $second = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $other = $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        $this->takeNotices();

        $this->changePassword($first)->assertNoContent();

        $this->assertSignedIn($first);
        $this->assertSignedOut($second);
        $this->assertSignedIn($other);
        $this->assertSame([['sms', '+218910000001', 'password_changed']], $this->takeNotices());
        $this->assertSame([['allowed', 'password_changed', $this->userId(), null]], $this->audit('password%'));
        $this->login()->assertStatus(401);
        $this->login(['password' => self::NEW_PASSWORD])->assertOk();
        $this->login(['login' => '0910000002'])->assertOk();
    }

    public function test_a_wrong_current_password_changes_nothing_and_is_counted(): void
    {
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 3]);
        $first = $this->patient();
        $second = $this->login(['device_id' => self::NEW_DEVICE])->json('token');

        foreach (range(1, 3) as $i) {
            $this->changePassword($first, 'wrong')->assertStatus(422)->assertJsonPath('error.code', 'wrong_password');
        }
        $this->changePassword($first)->assertStatus(429);

        // It is the same counter as for a login from this device, and not that of another one.
        $this->login()->assertStatus(429);
        $this->changePassword($second)->assertNoContent();
    }

    public function test_a_wrong_password_of_a_signed_in_user_is_audited(): void
    {
        $token = $this->patient();

        $this->changePassword($token, 'wrong')->assertStatus(422);
        $this->addContact($token, 'email', 'new@example.com', 'wrong')->assertStatus(422);

        $this->assertSame(array_fill(0, 2, ['denied', 'password_check_failed', $this->userId(), null]), $this->audit('password%'));
    }

    /** Laravel trims every field but those it knows as passwords. */
    public function test_spaces_around_a_password_count_everywhere(): void
    {
        [$first, $second, $third] = ['  the first secret ', ' the second secret  ', "\tthe third secret "];
        $token = $this->patient(['password' => $first]);
        $this->changePassword($token, trim($first), $second)->assertJsonPath('error.code', 'wrong_password');

        $this->changePassword($token, $first, $second)->assertNoContent();
        $this->login(['password' => trim($second)])->assertStatus(401);
        $token = $this->login(['password' => $second])->assertOk()->json('token');
        $this->addContact($token, 'email', 'new@example.com', trim($second))->assertStatus(422);
        $this->addContact($token, 'email', 'new@example.com', $second)->assertStatus(202);

        $this->completeRecovery($this->recover(), password: $third)->assertNoContent();
        $this->login(['password' => trim($third)])->assertStatus(401);
        $token = $this->login(['password' => $third])->assertOk()->json('token');
        $this->changePassword($token, $third)->assertNoContent();
    }

    #[TestWith(['too short'])]
    #[TestWith(['my TEST_user 1'])]
    #[TestWith(['abc0910000001'])]
    public function test_the_new_password_follows_the_rules_of_registration(string $new): void
    {
        $response = $this->changePassword($this->patient(), new: $new)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame(['new'], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z]{3,}/', $response->json('error.fields.new.0'));
    }

    public function test_the_same_password_is_refused_only_when_the_current_one_is_right(): void
    {
        $token = $this->patient();

        $this->changePassword($token, new: self::PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'same_password');
        $this->changePassword($token, self::NEW_PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'wrong_password');
    }

    public function test_two_simultaneous_password_changes_with_the_same_password_succeed_once(): void
    {
        $tokens = [$this->patient(), $this->login(['device_id' => self::NEW_DEVICE])->json('token')];

        $results = $this->parallel(array_map(fn (int $i) => fn () => $this->changePassword($tokens[$i], new: "different secret $i")->status(), [0, 1]));

        // The second waits for the first, which has then ended its session.
        sort($results);
        $this->assertSame([204, 401], $results);
        $this->assertSame(1, $this->owner()->table('personal_access_tokens')->count());
        $this->assertTrue(Hash::check('different secret 0', $hash = $this->owner()->table('users')->value('password')) || Hash::check('different secret 1', $hash));
    }
}
