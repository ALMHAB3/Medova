<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\SendRecoveryCode;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\TestCase;

class RecoveryTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn;

    public function test_recovery_ends_all_sessions_and_notifies_every_verified_channel(): void
    {
        $first = $this->patient();
        $this->confirmContact($first, $this->addContact($first, 'email', 'test@example.com')->json('challenge_id'))->assertNoContent();
        $second = $this->login(['device_id' => self::NEW_DEVICE])->json('token');
        $other = $this->patient(['username' => 'other_user', 'phone' => '0910000002']);
        $this->takeNotices();

        $response = $this->completeRecovery($this->recover())->assertNoContent();

        $this->assertSame('', $response->getContent());
        $this->assertSignedOut($first);
        $this->assertSignedOut($second);
        $this->assertSignedIn($other);
        $this->assertSame([['sms', '+218910000001', 'password_recovered'], ['email', 'test@example.com', 'password_recovered']], $this->takeNotices());
        $this->assertSame([['allowed', 'password_recovered', $this->userId(), null]], $this->audit('password%'));

        // The owner's devices stay known: no notice for them.
        $this->login()->assertStatus(401);
        $this->login(['password' => self::NEW_PASSWORD])->assertOk();
        $this->assertSame([], $this->takeNotices());
        $this->login(['login' => '0910000002'])->assertOk();
    }

    #[TestWith(['091-0000001', 'sms', '+218910000001'])]
    #[TestWith(['TEST@example.com', 'email', 'test@example.com'])]
    public function test_recovery_code_goes_only_to_the_typed_channel(string $login, string $channel, string $to): void
    {
        $token = $this->patient();
        $this->confirmContact($token, $this->addContact($token, 'email', 'test@example.com')->json('challenge_id'))->assertNoContent();
        $this->sender->codes = [];

        $challenge = $this->recover($login);

        $this->assertSame([[$channel, $to, $this->sender->lastCode()]], $this->sender->codes);
        $this->completeRecovery($challenge)->assertNoContent();
    }

    #[TestWith(['test@example.com'])]
    #[TestWith(['0910000009'])]
    #[TestWith(['test_user'])]
    #[TestWith(['!'])]
    #[TestWith(['0920000009'])]
    #[TestWith(['0920000009', 'staff'])]
    public function test_recovery_by_unverified_email_or_unknown_login_answers_202_and_sends_nothing(string $login, string $app = 'patient'): void
    {
        $this->patient();
        $this->invitedStaff();
        $known = $this->as(null)->postJson('/api/v1/auth/recover', ['app' => 'patient', 'login' => '0910000001'])->assertStatus(202);
        $sent = [$this->sender->codes, $this->takeNotices()];

        $response = $this->as(null)->postJson('/api/v1/auth/recover', ['app' => $app, 'login' => $login])->assertStatus(202);

        $this->assertSame(array_keys($known->json()), array_keys($response->json()));
        $this->assertSame(strlen($known->getContent()), strlen($response->getContent()));
        $this->assertSame($sent, [$this->sender->codes, $this->takeNotices()]);

        // Nor does a guess tell them apart.
        $this->assertSame(
            $this->completeRecovery($known->json('challenge_id'), $this->wrongCode())->assertStatus(422)->getContent(),
            $this->completeRecovery($response->json('challenge_id'), $this->wrongCode(), app: $app)->assertStatus(422)->getContent(),
        );
    }

    public function test_provider_failure_in_recovery_still_answers_202(): void
    {
        $this->patient();
        $this->useRedisQueue();
        $this->sender->down = true;

        $challenge = $this->recover();
        $this->runQueue();

        // The job tries again soon enough for the challenge to be still open.
        $this->sender->down = false;
        $this->travel(1)->minutes();
        $this->runQueue();
        $this->completeRecovery($challenge)->assertNoContent();
    }

    public function test_known_and_unknown_login_do_the_same_work_in_the_request(): void
    {
        $this->patient();
        Queue::fake();
        $work = function (string $login) {
            $queries = [];
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->recover($login);
            $queries = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $queries;
        };

        $known = $work('0910000001');

        $this->assertCount(1, $known);
        $this->assertStringNotContainsString('users', $known[0]);
        $this->assertSame($known, $work('0910000009'));
        $this->assertSame($known, $work('nobody'));
        Queue::assertPushed(SendRecoveryCode::class, 3);
    }

    public function test_queued_recovery_holds_no_phone_or_code_in_clear(): void
    {
        $this->patient();
        $this->useRedisQueue();
        $codes = $this->sender->codes;

        $this->recover();

        $payload = Redis::lindex('queues:default', 0);
        $command = json_decode($payload)->data->command;
        $this->assertStringNotContainsString('910000001', $payload.base64_decode($command));
        $this->assertSame($codes, $this->sender->codes);
        // Not even decrypted does it hold a code: that is made by the job.
        $this->assertNull($this->owner()->table('verification_codes')->value('code_hash'));
        $this->runQueue();
        $this->assertCount(2, $this->sender->codes);
    }

    public function test_failed_codes_are_counted_after_the_4xx_and_audited_for_a_known_user(): void
    {
        $token = $this->patient();
        $challenge = $this->recover();
        $code = $this->sender->lastCode();

        for ($i = 0; $i < 5; $i++) {
            $this->completeRecovery($challenge, $this->wrongCode())->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        }
        $this->completeRecovery($challenge, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->completeRecovery($this->recover('0910000009'), $code)->assertStatus(422);

        $this->assertSame(array_fill(0, 5, ['denied', 'recovery_failed', null, $this->userId()]), $this->audit('recovery%'));
        $this->assertSignedIn($token);
    }

    /** The time it takes would otherwise tell that the account exists. */
    public function test_a_wrong_code_is_audited_only_after_the_response(): void
    {
        $this->patient();
        $challenge = $this->recover();
        $during = null;
        Event::listen(RequestHandled::class, function () use (&$during) {
            $during = $this->audit('recovery%');
        });

        $this->completeRecovery($challenge, $this->wrongCode())->assertStatus(422);

        $this->assertSame([], $during);
        $this->assertCount(1, $this->audit('recovery%'));
    }

    public function test_parallel_wrong_recovery_codes_never_compare_more_than_five(): void
    {
        $this->patient();
        $challenge = $this->recover();

        $results = $this->parallel(array_fill(0, 12, fn () => $this->completeRecovery($challenge, $this->wrongCode())->status()));

        $this->assertSame(array_fill(0, 12, 422), $results);
        $this->assertCount(5, $this->audit('recovery%'));
        $this->completeRecovery($challenge)->assertStatus(422);
    }

    public function test_the_right_code_sent_many_times_at_once_works_once(): void
    {
        $this->patient();
        $challenge = $this->recover();

        $results = $this->parallel(array_map(fn (int $i) => fn () => $this->completeRecovery($challenge, password: "different secret $i")->status(), range(0, 3)));

        sort($results);
        $this->assertSame([204, 422, 422, 422], $results);
        $this->assertCount(1, $this->audit('password%'));
    }

    public function test_an_earlier_code_ends_with_a_later_change_of_password_or_contact(): void
    {
        $token = $this->patient();
        $changes = [
            fn () => $this->changePassword($token)->assertNoContent(),
            fn () => $this->confirmContact($token, $this->addContact($token, 'email', 'new@example.com', self::NEW_PASSWORD)->json('challenge_id'))->assertNoContent(),
            fn () => $this->completeRecovery($this->recover('new@example.com'), password: 'a third good secret')->assertNoContent(),
        ];

        foreach ($changes as $change) {
            $challenge = $this->recover();
            $code = $this->sender->lastCode();
            $change();
            $this->completeRecovery($challenge, $code)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        }
        $this->login(['password' => 'a third good secret'])->assertOk();
    }

    /** The rule can be checked only once the code shows whose account it is, so it must not cost the code. */
    public function test_a_password_that_breaks_the_rules_leaves_the_code_usable(): void
    {
        $this->patient();
        $challenge = $this->recover();

        foreach (['short', 'my test_USER 1', 'x 091 0000001'] as $bad) {
            $response = $this->completeRecovery($challenge, password: $bad)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
            $this->assertSame(['password'], array_keys($response->json('error.fields')));
        }
        $this->completeRecovery($challenge, $this->wrongCode(), 'my test_USER 1')->assertJsonPath('error.code', 'invalid_code');

        // The password in use is not refused here: whoever forgot it cannot be told that it was right.
        $this->completeRecovery($challenge, password: self::PASSWORD)->assertNoContent();
    }

    public function test_a_code_for_another_purpose_does_not_recover(): void
    {
        $token = $this->patient();
        $challenge = $this->addContact($token, 'email', 'new@example.com')->json('challenge_id');

        $this->completeRecovery($challenge)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
    }

    public function test_three_recoveries_an_hour_whoever_it_is(): void
    {
        $this->patient();
        foreach (['0910000001', '0910000009'] as $login) {
            foreach (range(1, 3) as $i) {
                $this->recover($login);
            }
            $this->as(null)->postJson('/api/v1/auth/recover', ['app' => 'patient', 'login' => $login])->assertStatus(429);
        }
    }

    public function test_recovery_unlocks_a_known_device(): void
    {
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 1]);
        $this->patient();
        $this->login(['password' => 'wrong'])->assertStatus(401);
        $this->login()->assertStatus(429);

        $this->completeRecovery($this->recover())->assertNoContent();

        $this->login(['password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_a_failed_job_logs_nothing_private(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');

        try {
            $this->patient();
            $this->useRedisQueue();
            $this->sender->failure = \RuntimeException::class;
            $this->sender->down = true;
            $this->recover();
            $this->login(['device_id' => self::NEW_DEVICE])->assertOk();
            $this->runQueue();

            $log = file_get_contents($file);
            $this->assertSame(2, substr_count($log, 'Message not delivered'));
            foreach (['910000001', 'Could not send', self::NEW_DEVICE, self::PASSWORD] as $private) {
                $this->assertStringNotContainsString($private, $log);
            }
        } finally {
            unlink($file);
        }
    }

    /** Recovery proves a contact only. It gives no token, so the login and its second factor are still to come. */
    public function test_staff_recovery_gives_no_session(): void
    {
        $this->invitedStaff(['password' => Hash::make(self::PASSWORD)]);

        $this->completeRecovery($this->recover('0920000009', 'staff'), app: 'staff')->assertNoContent();

        $this->assertSame(0, $this->owner()->table('personal_access_tokens')->count());
        $this->login(['app' => 'staff', 'login' => '0920000009', 'password' => self::NEW_PASSWORD])->assertOk();
    }

    private function invitedStaff(array $change = []): void
    {
        $this->owner()->table('users')->insert($change + ['id' => $this->owner()->scalar('select uuidv7()'), 'kind' => 'staff', 'phone' => '+218920000009', 'phone_verified_at' => now()]);
    }
}
