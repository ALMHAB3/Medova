<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class InvitationsTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const PHONE = '+218920000001';

    public function test_accepting_verifies_the_phone_only_and_sets_the_password(): void
    {
        $user = $this->invite(email: 'Doctor@Example.com');
        $this->assertSame([[self::PHONE, $this->sender->lastInvitation()]], $this->sender->invitations);
        $this->assertMatchesRegularExpression('/^([0-9A-HJKMNP-TV-Z]{4}-){4}[0-9A-HJKMNP-TV-Z]{4}$/', $this->sender->lastInvitation());
        $this->staffLogin(self::PHONE)->assertStatus(401);

        $response = $this->accept()->assertNoContent();

        $this->assertSame('', $response->getContent());
        $row = $this->owner()->table('users')->sole();
        $this->assertSame([$user->id, 'staff', 'doctor@example.com', null], [$row->id, $row->kind, $row->email, $row->email_verified_at]);
        $this->assertNotNull($row->phone_verified_at);
        $this->assertSame([['allowed', 'invitation_sent', null, $user->id], ['allowed', 'invitation_accepted', $user->id, null]], $this->audit('invitation%'));
        $this->staffLogin('doctor@example.com')->assertStatus(401);
        $this->staffLogin('0920000001')->assertOk()->assertJsonPath('two_factor', 'setup');
    }

    public function test_a_token_works_once(): void
    {
        $this->invite();
        $this->accept()->assertNoContent();

        $this->accept(password: self::NEW_PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->staffLogin(self::PHONE)->assertOk();
    }

    public function test_one_token_sent_many_times_at_once_works_once(): void
    {
        $this->invite();

        $results = $this->parallel(array_map(fn (int $i) => fn () => $this->accept(password: "different secret $i")->status(), range(0, 3)));

        sort($results);
        $this->assertSame([204, 422, 422, 422], $results);
    }

    #[TestWith([48 * 3600 - 60, 204])]
    #[TestWith([48 * 3600 + 60, 422])]
    public function test_a_token_lives_48_hours(int $seconds, int $status): void
    {
        $this->invite();
        $this->owner()->update("update staff_invitations set expires_at = expires_at - make_interval(secs => $seconds)");

        $this->accept()->assertStatus($status);
    }

    public function test_a_token_may_be_typed_loosely(): void
    {
        $this->invite();
        $token = $this->sender->lastInvitation();

        $loose = "\u{200F} ".strtr(strtolower(str_replace('-', ' ', $token)), ['0' => 'O', '1' => 'l']).' ';
        $this->accept($loose)->assertNoContent();
    }

    #[TestWith([null, 'validation_failed'])]
    #[TestWith([['x'], 'validation_failed'])]
    #[TestWith(['', 'validation_failed'])]
    #[TestWith(['- -', 'invalid_invitation'])]
    #[TestWith(['0000-0000-0000-0000-0000', 'invalid_invitation'])]
    #[TestWith(['دعوة', 'invalid_invitation'])]
    public function test_a_wrong_token_is_refused(mixed $token, string $code): void
    {
        $this->invite();

        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $token, 'password' => self::PASSWORD])->assertStatus(422)->assertJsonPath('error.code', $code);
    }

    /** The phone is known only once the token is right, and that must not cost the token. */
    public function test_a_password_that_breaks_the_rules_leaves_the_token_usable(): void
    {
        $this->invite();

        foreach (['short', 'x 092 0000001'] as $bad) {
            $response = $this->accept(password: $bad)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
            $this->assertSame(['password'], array_keys($response->json('error.fields')));
        }
        $this->accept(password: '  spaces count here  ')->assertNoContent();
        $this->staffLogin(self::PHONE, ['password' => 'spaces count here'])->assertStatus(401);
        $this->staffLogin(self::PHONE, ['password' => '  spaces count here  '])->assertOk();
    }

    public function test_only_a_keyed_hash_of_the_token_is_kept(): void
    {
        $this->invite();
        $token = str_replace('-', '', $this->sender->lastInvitation());

        $row = $this->owner()->table('staff_invitations')->sole();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->token_hash);
        $this->assertNotSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertThrows(fn () => DB::table('staff_invitations')->count(), fn (QueryException $e) => $e->getCode() === '42501');
    }

    public function test_a_new_invitation_reuses_the_person_and_replaces_the_token(): void
    {
        $first = $this->invite();
        $token = $this->sender->lastInvitation();
        $second = $this->invite('092-000 0001', 'other@example.com');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $this->owner()->table('users')->count());
        $this->accept($token)->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        // The inviter may have mistyped the first email. Without one, the last stays.
        $this->invite('0920000001');
        $this->assertSame('other@example.com', $this->owner()->table('users')->value('email'));
        $this->accept()->assertNoContent();
    }

    public function test_parallel_invitations_make_one_person(): void
    {
        $ids = $this->parallel(array_fill(0, 5, fn () => Actor::run(null, null, fn () => Invitations::invite('0920000001', null)->id)));

        $this->assertCount(1, array_unique($ids));
        $this->assertSame(1, $this->owner()->table('users')->count());
    }

    /** Task 7 needs one person who works in two institutions. */
    public function test_an_active_account_is_returned_and_nothing_of_it_changes(): void
    {
        $id = $this->staff(self::PHONE);
        $token = $this->passedLogin(self::PHONE);
        $before = $this->owner()->table('users')->sole();

        $user = Actor::run(null, null, fn () => Invitations::invite('0920000001', 'other@example.com'));
        $this->assertFalse($this->invitations()->send($user, null));

        $this->assertSame($id, $user->id);
        $this->assertTrue($user->isActive());
        $this->assertEquals($before, $this->owner()->table('users')->sole());
        $this->assertSame([], $this->sender->invitations);
        $this->as($token)->getJson('/api/v1/auth/sessions')->assertOk();
    }

    /** Whoever invites learns nothing about patients: there is nothing special to see. */
    public function test_the_phone_of_a_patient_is_invited_like_any_other(): void
    {
        $this->patient(['phone' => '0920000001']);

        $user = $this->invite();

        $this->assertFalse($user->isActive());
        $this->accept(password: self::NEW_PASSWORD)->assertNoContent();
        $this->staffLogin(self::PHONE, ['password' => self::NEW_PASSWORD])->assertOk();
        $this->login(['login' => '0920000001'])->assertOk();
    }

    /** The person is saved first, and the message goes out after the commit. */
    public function test_saving_and_sending_are_separate(): void
    {
        $user = Actor::run(null, null, fn () => Invitations::invite('0920000001', null));
        $this->assertSame([], $this->sender->invitations);

        $this->assertThrows(fn () => Actor::run(null, null, fn () => $this->invitations()->send($user, null)), LogicException::class);
        $this->assertThrows(fn () => Invitations::invite('0920000001', null), LogicException::class);
        $this->assertSame([], $this->sender->invitations);

        $this->assertFalse($this->invitations()->send($user, null));
        $this->assertSame([], $this->sender->invitations);
        $this->giveWork($user);
        $this->assertTrue($this->invitations()->send($user, null));
        $this->accept()->assertNoContent();
    }

    public function test_a_failed_delivery_is_told_not_counted_and_can_be_repeated(): void
    {
        $user = $this->invite();
        $this->sender->down = true;
        foreach (range(1, 4) as $i) {
            $this->assertThrows(fn () => $this->invitations()->send($user, null), fn (ApiError $e) => $e->errorCode === 'delivery_failed');
        }
        $this->sender->down = false;

        $this->assertTrue($this->invitations()->send($user, null));
        $this->accept()->assertNoContent();
    }

    public function test_three_invitations_an_hour_to_one_phone(): void
    {
        foreach (range(1, 3) as $i) {
            $user = $this->invite();
        }

        $this->assertThrows(fn () => $this->invitations()->send($user, null), TooManyRequestsHttpException::class);
        // The last one that was sent still works.
        $this->accept()->assertNoContent();
    }

    /** They could otherwise set the first password without the token. */
    public function test_an_invited_person_cannot_use_recovery(): void
    {
        $this->invite();

        $this->recover(self::PHONE, 'staff');

        $this->assertSame([], $this->sender->codes);
    }

    public function test_a_phone_that_another_account_confirmed_meanwhile(): void
    {
        $this->invite();
        $this->staff(self::PHONE);

        $this->accept()->assertStatus(422)->assertJsonPath('error.code', 'contact_taken');
        // From now on the phone leads to the account that has it.
        $this->assertTrue(Actor::run(null, null, fn () => Invitations::invite('0920000001', null))->isActive());
    }

    public function test_the_database_gives_no_invitation_to_an_account_that_has_a_password(): void
    {
        $id = $this->staff(self::PHONE, 'support');
        $renew = fn () => DB::scalar('select app.renew_invitation(?, ?)', [$id, str_repeat('a', 64)]);
        $this->assertFalse($renew());

        // Even one that got there would not reset the password.
        $this->owner()->table('users')->update(['password' => null]);
        $user = User::query()->sole();
        $this->assertTrue($this->invitations()->send($user, null));
        $this->owner()->table('users')->update(['password' => Hash::make(self::PASSWORD)]);
        $this->accept(password: self::NEW_PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->staffLogin(self::PHONE)->assertOk();
    }

    public function test_the_database_gives_no_invitation_to_a_patient_and_changes_the_email_of_nobody_active(): void
    {
        $this->patient();
        $id = $this->staff(self::PHONE, change: ['email' => 'doctor@example.com']);
        $this->assertFalse(DB::scalar('select app.renew_invitation(?, ?)', [$this->userId(), str_repeat('a', 64)]));

        foreach ([$this->userId(), $id] as $user) {
            DB::select('select app.set_invited_email(?, ?)', [$user, 'x@example.com']);
        }
        // Nor of someone who was active before a reset, whose email may be confirmed.
        $this->owner()->table('users')->where('id', $id)->update(['password' => null]);
        DB::select('select app.set_invited_email(?, ?)', [$id, 'x@example.com']);

        $this->assertSame(['doctor@example.com', 'test@example.com'], $this->owner()->table('users')->orderBy('email')->pluck('email')->all());
    }

    private function invitations(): Invitations
    {
        return app(Invitations::class);
    }

    private function invite(string $phone = '0920000001', ?string $email = null): User
    {
        $user = Actor::run(null, null, fn () => Invitations::invite($phone, $email));
        $this->giveWork($user);
        $this->assertTrue($this->invitations()->send($user, null));

        return $user;
    }

    /** Nobody is invited for nothing. */
    private function giveWork(User $user): void
    {
        $this->owner()->table('platform_roles')->insertOrIgnore(['user_id' => $user->id, 'role' => 'support']);
    }

    private function accept(?string $token = null, string $password = self::PASSWORD): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/invitation/accept', ['token' => $token ?? $this->sender->lastInvitation(), 'password' => $password]);
    }
}
