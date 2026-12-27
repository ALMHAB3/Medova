<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

/** A doctor may be a patient too, with the same phone, email, device and even password. The app that asks decides which. */
class SeparateAccountsTest extends TestCase
{
    use CommitsData, RegistersPatients, SignsIn, SignsInStaff;

    private const PHONE = '+218910000001';

    public function test_one_phone_and_email_may_have_an_account_of_each_kind(): void
    {
        $patient = $this->patient();
        $staff = $this->staff(self::PHONE, change: ['email' => 'test@example.com', 'email_verified_at' => now()]);
        $this->confirmContact($patient, $this->addContact($patient, 'email', 'test@example.com')->assertStatus(202)->json('challenge_id'))->assertNoContent();

        foreach (['0910000001', 'test@example.com'] as $login) {
            $this->login(['login' => $login])->assertOk()->assertJsonMissingPath('two_factor');
            $this->staffLogin($login)->assertOk()->assertJsonPath('two_factor', 'setup');
        }
        $this->assertSame([$this->userId(), $staff], array_values(array_unique(array_column($this->audit('login_succeeded'), 2))));

        // Within one kind it is still one account only.
        $this->assertThrows(fn () => $this->staff(self::PHONE), UniqueConstraintViolationException::class);
    }

    public function test_a_patient_can_register_with_the_phone_of_staff(): void
    {
        $this->staff(self::PHONE);

        $this->patient();

        $this->assertSame([], $this->takeNotices());
        $this->assertSame(['patient', 'staff'], $this->owner()->table('users')->where('phone', self::PHONE)->orderBy('kind')->pluck('kind')->all());
    }

    public function test_the_password_of_one_account_does_not_open_the_other(): void
    {
        $this->patient();
        $this->staff(self::PHONE);
        $this->changePassword($this->login()->json('token'))->assertNoContent();

        $this->staffLogin('0910000001', ['password' => self::NEW_PASSWORD])->assertStatus(401);
        $this->login(['password' => self::NEW_PASSWORD])->assertOk();
        $this->staffLogin('0910000001')->assertOk();
    }

    public function test_failures_in_one_app_do_not_lock_the_other(): void
    {
        config(['medova.limits.password_failures_per_account_per_15_minutes' => 2, 'medova.limits.password_failures_per_client_per_15_minutes' => 3]);
        $this->patient();
        $this->staff(self::PHONE);
        $form = ['device_id' => self::NEW_DEVICE];

        foreach (range(1, 2) as $i) {
            $this->login(['password' => 'wrong'] + $form)->assertStatus(401);
        }
        $this->login($form)->assertStatus(429);
        $this->login(['login' => '0910000009'])->assertStatus(401);
        $this->login(['login' => '0910000008'])->assertStatus(429);

        $this->staffLogin('0910000001', $form)->assertOk();
    }

    public function test_recovery_changes_only_the_account_of_its_app(): void
    {
        $patient = $this->patient();
        $this->staff(self::PHONE);
        $staff = $this->passedLogin('0910000001');
        $this->takeNotices();

        // Three an hour, for each.
        foreach (range(1, 3) as $i) {
            $challenge = $this->recover();
        }
        $this->as(null)->postJson('/api/v1/auth/recover', ['app' => 'patient', 'login' => '0910000001'])->assertStatus(429);
        $patientCode = $this->sender->lastCode();
        $staffChallenge = $this->recover(app: 'staff');

        // The code of one app does not complete the recovery of the other.
        $this->completeRecovery($staffChallenge, app: 'patient')->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->completeRecovery($staffChallenge, app: 'staff')->assertNoContent();

        $this->assertSame(['staff'], $this->sender->noticeAccounts);
        $this->as($staff)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->assertSignedIn($patient);
        $this->login()->assertOk();
        $this->staffLogin('0910000001', ['password' => self::NEW_PASSWORD])->assertOk();

        $this->completeRecovery($challenge, $patientCode)->assertNoContent();
        $this->assertSame(['staff', 'patient'], $this->sender->noticeAccounts);
        $this->login()->assertStatus(401);
    }

    public function test_recovery_needs_the_app(): void
    {
        foreach ([[], ['app' => 'doctor'], ['app' => ['staff']]] as $app) {
            $this->postJson('/api/v1/auth/recover', $app + ['login' => '0910000001'])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
            $this->postJson('/api/v1/auth/recover/complete', $app + ['challenge_id' => '01900000-0000-7000-8000-00000000000a', 'code' => '123456', 'password' => self::PASSWORD])
                ->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
    }

    public function test_confirming_a_contact_has_its_own_sends_and_codes_for_each_account(): void
    {
        $patient = $this->patient();
        $this->staff(self::PHONE);
        $staff = $this->passedLogin('0910000001');
        foreach (range(1, 3) as $i) {
            $challenge = $this->addContact($patient, 'email', 'new@example.com')->assertStatus(202)->json('challenge_id');
        }
        $this->addContact($patient, 'email', 'new@example.com')->assertStatus(429);

        $this->confirmContact($staff, $challenge)->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        // Not even counted as a try: for the other account there is no such challenge.
        $this->assertSame(0, (int) $this->owner()->table('verification_codes')->where('id', $challenge)->value('attempts'));
        $this->addContact($staff, 'email', 'new@example.com')->assertStatus(202);
    }

    public function test_other_modules_get_staff_accounts_only(): void
    {
        $this->patient();
        $id = $this->staff(self::PHONE);

        $this->assertSame([$id], User::staff([$this->userId(), $id])->pluck('id')->all());
    }

    public function test_a_contact_is_compared_with_accounts_of_the_same_kind(): void
    {
        $this->patient(['phone' => '0910000002']);
        $this->staff('+218920000001');
        $this->staff('+218920000002');
        $token = $this->passedLogin('0920000001');

        // A patient has it: no obstacle.
        $this->confirmContact($token, $this->addContact($token, 'sms', '0910000002')->assertStatus(202)->json('challenge_id'))->assertNoContent();
        $this->assertSame([['sms', '+218920000001', 'phone_changed']], $this->takeNotices());

        // Another member of staff has it: the same answer, and that one is told.
        $this->sender->noticeAccounts = [];
        $this->addContact($token, 'sms', '0920000002')->assertStatus(202);
        $this->assertSame([['sms', '+218920000002', 'account_exists']], $this->takeNotices());
        $this->assertSame(['staff'], $this->sender->noticeAccounts);
    }
}
