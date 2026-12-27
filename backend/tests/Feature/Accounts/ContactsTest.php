<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\TestCase;

class ContactsTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn;

    public function test_second_channel_can_be_confirmed_and_then_used_for_login_and_recovery(): void
    {
        $token = $this->patient();
        $other = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $this->takeNotices();

        $response = $this->addContact($token, 'email', 'Test@Example.com')->assertStatus(202);
        $this->assertSame(['challenge_id'], array_keys($response->json()));
        $this->login(['login' => 'test@example.com'])->assertStatus(401);
        $this->confirmContact($token, $response->json('challenge_id'))->assertNoContent();

        // Nothing was replaced, so the other session stays, but the phone hears of it.
        $this->assertSignedIn($other);
        $this->assertSame([['sms', '+218910000001', 'email_confirmed']], $this->takeNotices());
        $this->assertSame([['allowed', 'contact_confirmed', $this->userId(), null]], $this->audit('contact%'));
        $this->as($token)->getJson('/api/v1/me')->assertJsonPath('email.verified', true);

        $this->login(['login' => 'test@example.com'])->assertOk();
        $this->completeRecovery($this->recover('test@example.com'))->assertNoContent();
    }

    public function test_replacing_phone_needs_password_and_code_ends_other_sessions_and_notifies_old_phone(): void
    {
        $token = $this->patient();
        $this->confirmContact($token, $this->addContact($token, 'email', 'test@example.com')->json('challenge_id'))->assertNoContent();
        $other = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $this->takeNotices();

        $this->addContact($token, 'sms', '0910000002', 'wrong')->assertStatus(422)->assertJsonPath('error.code', 'wrong_password');
        $challenge = $this->addContact($token, 'sms', '091 000 0002')->assertStatus(202)->json('challenge_id');
        $this->assertSame(['sms', '+218910000002'], array_slice(end($this->sender->codes), 0, 2));
        $this->confirmContact($token, $challenge, $this->wrongCode())->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->login()->assertOk();
        $token = $this->login()->json('token');
        $this->confirmContact($token, $challenge)->assertNoContent();

        $this->assertSignedIn($token);
        $this->assertSignedOut($other);
        $this->assertSame([['sms', '+218910000001', 'phone_changed'], ['email', 'test@example.com', 'phone_changed']], $this->takeNotices());
        $this->login()->assertStatus(401);
        $this->login(['login' => '0910000002'])->assertOk();
        // The old number is free for someone else.
        $this->patient(['username' => 'other_user', 'email' => null]);
    }

    public function test_contact_taken_by_another_account_is_not_revealed(): void
    {
        $this->patient();
        $token = $this->patient(['username' => 'other_user', 'phone' => '0910000002', 'email' => null]);
        $sent = $this->sender->codes;

        $taken = $this->addContact($token, 'sms', '0910000001')->assertStatus(202);
        $this->assertSame($sent, $this->sender->codes);
        $this->assertSame([['sms', '+218910000001', 'account_exists']], $this->takeNotices());

        $free = $this->addContact($token, 'sms', '0910000003')->assertStatus(202);
        $this->assertSame(array_keys($free->json()), array_keys($taken->json()));
        $this->assertSame(strlen($free->getContent()), strlen($taken->getContent()));
        $this->assertSame(
            $this->confirmContact($token, $free->json('challenge_id'), $this->wrongCode())->assertStatus(422)->getContent(),
            $this->confirmContact($token, $taken->json('challenge_id'), $this->wrongCode())->assertStatus(422)->getContent(),
        );
    }

    public function test_only_the_user_who_asked_can_confirm(): void
    {
        $token = $this->patient();
        $other = $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        $challenge = $this->addContact($token, 'email', 'new@example.com')->json('challenge_id');

        $this->confirmContact($other, $challenge)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->as(null)->postJson('/api/v1/auth/contacts/verify', ['challenge_id' => $challenge, 'code' => $this->sender->lastCode()])->assertStatus(401);

        $this->confirmContact($token, $challenge)->assertNoContent();
        $this->assertSame(['new@example.com', 'test@example.com'], $this->owner()->table('users')->orderBy('phone')->pluck('email')->all());
    }

    public function test_two_accounts_confirming_the_same_contact_at_once(): void
    {
        $tokens = [$this->patient(), $this->patient(['username' => 'other_user', 'phone' => '0910000002'])];
        $works = [];
        foreach ($tokens as $token) {
            $challenge = $this->addContact($token, 'email', 'shared@example.com')->assertStatus(202)->json('challenge_id');
            $code = $this->sender->lastCode();
            $works[] = function () use ($token, $challenge, $code) {
                $response = $this->confirmContact($token, $challenge, $code);

                return $response->status().' '.($response->status() === 204 ? '' : $response->json('error.code'));
            };
        }

        $results = $this->parallel($works);

        sort($results);
        $this->assertSame(['204 ', '422 contact_taken'], $results);
        $this->assertSame(1, $this->owner()->table('users')->whereNotNull('email_verified_at')->count());
    }

    /** The owner took the account back while someone else's session was about to replace the phone. */
    public function test_a_confirmation_that_a_recovery_overtakes_is_refused(): void
    {
        $this->patient();
        $thief = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $challenge = $this->addContact($thief, 'sms', '0910000002')->json('challenge_id');
        $code = $this->sender->lastCode();
        $recovery = $this->recover();
        $recoveryCode = $this->sender->lastCode();

        $results = $this->parallel([
            fn () => $this->confirmContact($thief, $challenge, $code)->status(),
            fn () => $this->completeRecovery($recovery, $recoveryCode)->status(),
        ]);

        // Whichever came first ended what the other one relied on.
        $this->assertContains($results, [[204, 422], [401, 204]]);
        $this->assertSame($results[0] === 204 ? '+218910000002' : '+218910000001', $this->owner()->table('users')->value('phone'));
    }

    /** The same with the recovery always first: after the login of the request was checked, and its code was right. */
    public function test_a_session_that_a_recovery_ended_during_the_request_changes_nothing(): void
    {
        $this->patient();
        $thief = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $challenge = $this->addContact($thief, 'sms', '0910000002')->json('challenge_id');
        $code = $this->sender->lastCode();
        $recovery = $this->recover();
        $recoveryCode = $this->sender->lastCode();
        $recovered = null;
        DB::listen(function (QueryExecuted $query) use (&$recovered, $recovery, $recoveryCode) {
            if ($recovered === null && str_contains($query->sql, 'remove_verification_code')) {
                $recovered = 0;
                $recovered = $this->completeRecovery($recovery, $recoveryCode)->status();
            }
        });

        $this->confirmContact($thief, $challenge, $code)->assertStatus(401)->assertJsonPath('error.code', 'unauthenticated');

        $this->assertSame(204, $recovered);
        $this->assertSame('+218910000001', $this->owner()->table('users')->value('phone'));
        $this->assertSame([], $this->audit('contact%'));
    }

    public function test_wrong_passwords_are_counted(): void
    {
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 2]);
        $token = $this->patient();

        $this->addContact($token, 'email', 'new@example.com', 'wrong')->assertStatus(422);
        $this->changePassword($token, 'wrong')->assertStatus(422);
        $this->addContact($token, 'email', 'new@example.com')->assertStatus(429);
        $this->assertCount(1, $this->sender->codes);
    }

    public function test_the_contact_in_use_is_refused_clearly(): void
    {
        $this->addContact($this->patient(), 'sms', '0910000001')->assertStatus(422)->assertJsonPath('error.code', 'contact_in_use');
    }

    #[DataProvider('invalid')]
    public function test_invalid_contact_is_refused(string $channel, mixed $to, string $field): void
    {
        $response = $this->as($this->patient())->postJson('/api/v1/auth/contacts', ['channel' => $channel, 'to' => $to, 'password' => self::PASSWORD]);

        $response->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->assertSame([$field], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z]{3,}/', $response->json("error.fields.$field.0"));
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function invalid(): array
    {
        return [
            'landline' => ['sms', '0212345678', 'to'],
            'email as phone' => ['sms', 'a@example.com', 'to'],
            'phone as email' => ['email', '0910000002', 'to'],
            'list' => ['email', ['a@example.com'], 'to'],
            'nothing' => ['sms', null, 'to'],
            'channel' => ['whatsapp', '0910000002', 'channel'],
        ];
    }

    /** Anyone can use up the recovery codes of a phone, but not those of a signed-in user. */
    public function test_public_requests_do_not_use_up_the_sends_of_a_contact(): void
    {
        $token = $this->patient();
        foreach (range(1, 3) as $i) {
            $this->recover('new@example.com');
        }

        $this->addContact($token, 'email', 'new@example.com')->assertStatus(202);
    }

    public function test_a_failed_delivery_is_told_and_not_counted(): void
    {
        $token = $this->patient();
        $this->sender->down = true;
        foreach (range(1, 4) as $i) {
            $this->addContact($token, 'email', 'new@example.com')->assertStatus(503)->assertJsonPath('error.code', 'delivery_failed');
        }
        $this->sender->down = false;
        $this->addContact($token, 'email', 'new@example.com')->assertStatus(202);
    }

    public function test_the_database_lets_an_account_change_only_itself(): void
    {
        $this->patient();
        $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        [$a, $b] = [$this->userId(), $this->userId('other_user')];

        $change = fn () => User::query()->update(['email' => 'changed@example.com']);
        $this->assertSame(0, $change());
        $this->assertSame(1, Actor::run($a, null, $change));
        $this->assertSame(['changed@example.com', 'test@example.com'], $this->owner()->table('users')->orderBy('phone')->pluck('email')->all());
        $this->assertSame(0, Actor::run($a, null, fn () => User::query()->whereKey($b)->update(['email' => 'x@example.com'])));

        foreach (['kind' => 'staff', 'username' => 'changed_name', 'id' => $b] as $column => $value) {
            $this->assertThrows(fn () => Actor::run($a, null, fn () => User::query()->update([$column => $value])), fn (QueryException $e) => $e->getCode() === '42501');
        }
        $this->assertThrows(fn () => Actor::run($a, null, fn () => User::query()->delete()), fn (QueryException $e) => $e->getCode() === '42501');
    }
}
