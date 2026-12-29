<?php

namespace Tests\Feature\Platform;

use App\Modules\Shared\Actor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class PlatformRoleTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const ADMIN = '+218920000001';

    private const OTHER = '+218920000002';

    /** Support, finance and staff without a platform role: for each, no route of administrators exists. */
    #[TestWith(['support'])]
    #[TestWith(['finance'])]
    #[TestWith([null])]
    public function test_support_cannot_add_platform_staff(?string $role): void
    {
        $this->unknownFields = ['phone', 'role']; // Each route gets what only one of them takes.
        $id = $this->staff(self::OTHER, $role);
        $token = $this->passedLogin(self::OTHER);
        $routes = 0;

        foreach (Route::getRoutes() as $route) {
            if (in_array('platform-role:administrator', $route->gatherMiddleware(), true)) {
                $routes++;
                $uri = '/'.str_replace(['{user}', '{organization}', '{membership}', '{alert}', '{role}'], [$id, $id, $id, $id, 'support'], $route->uri());
                $this->as($token)->json($route->methods()[0], $uri, ['phone' => '0920000009', 'role' => 'administrator'])->assertStatus(404)->assertJsonPath('error.code', 'not_found');
            }
        }

        $this->assertSame(18, $routes);
        $this->assertSame(1, $this->owner()->table('users')->count());
        $this->assertSame(array_fill(0, $routes, ['denied', 'platform_administration_refused', $id, null]), $this->audit('platform%'));
    }

    public function test_an_administrator_adds_lists_and_removes_staff(): void
    {
        [$admin, $token] = $this->administrator();

        $added = $this->add($token, ['phone' => '092 000 0002', 'email' => 'Support@Example.com', 'role' => 'support'])->assertStatus(201);
        $id = $added->json('id');
        $added->assertExactJson(['id' => $id, 'phone' => self::OTHER, 'email' => 'support@example.com', 'accepted' => false, 'roles' => ['support'], 'invitation_sent' => true]);
        $this->assertSame([self::OTHER], array_column($this->sender->invitations, 0));

        // Adding again is harmless, and a person may have several roles.
        $this->add($token, ['role' => 'support'])->assertStatus(201);
        $this->add($token, ['role' => 'finance'])->assertStatus(201)->assertJsonPath('id', $id)->assertJsonPath('roles', ['finance', 'support']);
        $this->accept()->assertNoContent();

        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertOk()->assertExactJson(['staff' => [
            ['id' => $admin, 'phone' => self::ADMIN, 'email' => null, 'accepted' => true, 'roles' => ['administrator']],
            ['id' => $id, 'phone' => self::OTHER, 'email' => 'support@example.com', 'accepted' => true, 'roles' => ['finance', 'support']],
        ]]);

        $this->remove($token, $id, 'support')->assertNoContent();
        $this->remove($token, $id, 'support')->assertStatus(404);
        $this->remove($token, $id, 'owner')->assertStatus(404);
        $this->remove($token, (string) Str::uuid7(), 'support')->assertStatus(404);
        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertJsonPath('staff.1.roles', ['finance']);

        $this->assertSame([
            ['allowed', 'platform_support_granted', $admin, $id],
            ['allowed', 'platform_finance_granted', $admin, $id],
            ['allowed', 'platform_support_removed', $admin, $id],
        ], $this->audit('platform%'));
    }

    /** The roles of a person who already works elsewhere on the platform start at once, without an invitation. */
    public function test_an_active_account_gets_the_role_without_an_invitation(): void
    {
        $id = $this->staff(self::OTHER);
        $other = $this->passedLogin(self::OTHER);
        [, $token] = $this->administrator();
        $this->as($other)->getJson('/api/v1/admin/platform-staff')->assertStatus(404);

        $this->add($token, ['role' => 'administrator'])->assertStatus(201)->assertJsonPath('id', $id)->assertJsonPath('accepted', true)->assertJsonPath('invitation_sent', false);

        $this->assertSame([], $this->sender->invitations);
        $this->assertSame([['sms', self::OTHER, 'platform_role_granted']], $this->takeNotices());
        $this->add($token, ['role' => 'administrator'])->assertStatus(201); // Nothing new, so no notice.
        $this->assertSame([], $this->takeNotices());
        $this->as($other)->getJson('/api/v1/admin/platform-staff')->assertOk();
        $this->as($token)->postJson("/api/v1/admin/platform-staff/$id/invitation")->assertStatus(422)->assertJsonPath('error.code', 'already_accepted');
    }

    #[TestWith([['phone' => '0212345678'], 'phone'])]
    #[TestWith([['phone' => null], 'phone'])]
    #[TestWith([['email' => 'x'], 'email'])]
    #[TestWith([['role' => 'owner'], 'role'])]
    #[TestWith([['role' => ['support']], 'role'])]
    public function test_an_invalid_form_is_refused(array $change, string $field): void
    {
        [, $token] = $this->administrator();

        $response = $this->add($token, $change)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame([$field], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z]{3,}/', $response->json("error.fields.$field.0"));
    }

    public function test_an_invitation_that_was_not_delivered_can_be_sent_again(): void
    {
        [$admin, $token] = $this->administrator();
        $this->sender->down = true;

        $this->add($token)->assertStatus(201)->assertJsonPath('invitation_sent', false);

        // The person is saved, and shown as not accepted.
        $id = $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertJsonPath('staff.1.accepted', false)->json('staff.1.id');
        $resend = fn (string $id) => $this->as($token)->postJson("/api/v1/admin/platform-staff/$id/invitation");
        $resend($id)->assertStatus(503)->assertJsonPath('error.code', 'delivery_failed');
        $this->sender->down = false;
        $resend($id)->assertNoContent();
        $this->accept()->assertNoContent();
        $resend((string) Str::uuid7())->assertStatus(404);
        $this->staff('+218920000003');
        $resend($this->owner()->table('users')->where('phone', '+218920000003')->value('id'))->assertStatus(404);
        $this->assertSame(array_fill(0, 3, ['allowed', 'invitation_sent', $admin, $id]), $this->audit('invitation_sent'));
    }

    /** The role is saved either way, so the answer is a success that says what is missing. */
    public function test_a_role_is_saved_even_when_no_more_messages_may_be_sent(): void
    {
        [, $token] = $this->administrator();
        foreach ([true, true, true, false] as $sent) {
            $this->add($token)->assertStatus(201)->assertJsonPath('invitation_sent', $sent);
        }

        $id = $this->owner()->table('users')->where('phone', self::OTHER)->value('id');
        $this->as($token)->postJson("/api/v1/admin/platform-staff/$id/invitation")->assertStatus(429);
    }

    public function test_a_removed_role_ends_at_the_next_request(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->staff(self::OTHER, 'administrator');
        $other = $this->passedLogin(self::OTHER);

        $this->remove($other, $admin, 'administrator')->assertNoContent();

        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertStatus(404);
        $this->as($other)->getJson('/api/v1/admin/platform-staff')->assertOk()->assertJsonPath('staff.0.id', $id);
    }

    public function test_last_administrator_cannot_be_removed(): void
    {
        [$admin, $token] = $this->administrator();
        // An administrator who has not accepted cannot replace the last one.
        $this->add($token, ['role' => 'administrator'])->assertStatus(201);

        $this->remove($token, $admin, 'administrator')->assertStatus(422)->assertJsonPath('error.code', 'last_administrator');

        $this->accept()->assertNoContent();
        $this->remove($token, $admin, 'administrator')->assertNoContent();
        $this->assertSame(1, $this->owner()->table('platform_roles')->where('role', 'administrator')->count());
    }

    public function test_two_administrators_who_remove_each_other_at_once_leave_one(): void
    {
        [$a, $tokenA] = $this->administrator();
        $b = $this->staff(self::OTHER, 'administrator');
        $tokenB = $this->passedLogin(self::OTHER);

        $results = $this->parallel([
            fn () => $this->remove($tokenA, $b, 'administrator')->status(),
            fn () => $this->remove($tokenB, $a, 'administrator')->status(),
        ]);

        // The second one was no administrator any more when its turn came.
        sort($results);
        $this->assertSame([204, 404], $results);
        $this->assertSame(1, $this->owner()->table('platform_roles')->count());
    }

    public function test_two_administrators_who_leave_at_once_leave_one(): void
    {
        [$a, $tokenA] = $this->administrator();
        $b = $this->staff(self::OTHER, 'administrator');
        $tokenB = $this->passedLogin(self::OTHER);

        $results = $this->parallel([
            fn () => $this->remove($tokenA, $a, 'administrator')->status(),
            fn () => $this->remove($tokenB, $b, 'administrator')->status(),
        ]);

        sort($results);
        $this->assertSame([204, 422], $results);
        $this->assertSame(1, $this->owner()->table('platform_roles')->count());
    }

    public function test_staff_reset_of_two_factor_needs_another_administrator(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->staff(self::OTHER, 'support');
        $other = $this->staffLogin(self::OTHER)->json('token');
        $this->setUpTwoFactor($other);
        $institutionStaff = $this->staff('+218920000003');
        $this->patient();

        $this->reset($token, $admin)->assertStatus(422)->assertJsonPath('error.code', 'own_two_factor');
        $this->reset($other, $admin)->assertStatus(404);
        foreach ([(string) Str::uuid7(), $institutionStaff, $this->userId()] as $unknown) {
            $this->reset($token, $unknown)->assertStatus(404);
        }
        $unpassed = $this->staffLogin(self::ADMIN, ['device_id' => self::NEW_DEVICE])->json('token');
        $this->reset($unpassed, $id)->assertStatus(403)->assertJsonPath('error.code', 'two_factor_required');

        $this->assertSame([1, 0], [$this->owner()->table('two_factor_secrets')->count(), $this->owner()->table('users')->whereNull('password')->count()]);
        $this->assertSame([], $this->sender->invitations);
    }

    /** The person may have been reset because someone else has the password, so that alone must be worth nothing. */
    public function test_a_reset_leads_through_the_phone_to_a_new_password_and_a_new_authenticator(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->staff(self::OTHER, 'administrator', ['email' => 'other@example.com', 'email_verified_at' => now()]);
        $other = $this->staffLogin(self::OTHER)->json('token');
        [$secret, $codes] = $this->setUpTwoFactor($other);
        $recovery = $this->recover(self::OTHER, 'staff');
        $recoveryCode = $this->sender->lastCode();
        $sent = $this->sender->codes;
        foreach (range(1, 5) as $i) {
            $this->twoFactor($other, 'verify', ['code' => $this->wrongTotp($secret)])->assertStatus(422);
        }
        $this->takeNotices();

        $this->reset($token, $id)->assertOk()->assertExactJson(['invitation_sent' => true]);

        $this->assertSame([['sms', self::OTHER, 'two_factor_reset'], ['email', 'other@example.com', 'two_factor_reset']], $this->takeNotices());
        $this->assertSame([self::OTHER], array_column($this->sender->invitations, 0));
        $this->assertSame([['allowed', 'two_factor_reset', $admin, $id]], $this->audit('two_factor_reset'));
        $this->assertSame([0, 0], [$this->owner()->table('two_factor_secrets')->count(), $this->owner()->table('two_factor_recovery_codes')->count()]);

        // The session, the password and the forgotten-password way are all closed. Its answer is the usual one.
        $this->as($other)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->staffLogin(self::OTHER)->assertStatus(401)->assertJsonPath('error.code', 'invalid_login');
        $this->completeRecovery($recovery, $recoveryCode, app: 'staff')->assertStatus(422)->assertJsonPath('error.code', 'invalid_code');
        $this->recover(self::OTHER, 'staff');
        $this->recover('other@example.com', 'staff');
        $this->assertSame($sent, $this->sender->codes);

        // The role is void meanwhile, so the other administrator is the last one.
        $this->as($token)->getJson('/api/v1/admin/platform-staff')->assertJsonPath('staff.1.accepted', false)->assertJsonPath('staff.1.roles', ['administrator']);
        $this->remove($token, $admin, 'administrator')->assertStatus(422)->assertJsonPath('error.code', 'last_administrator');

        $this->accept(self::NEW_PASSWORD)->assertNoContent();
        $next = $this->staffLogin('other@example.com', ['password' => self::NEW_PASSWORD])->assertOk()->assertJsonPath('two_factor', 'setup')->json('token');
        // The wrong codes from before the reset are forgotten.
        $new = $this->setUpTwoFactor($next)[0];
        $this->twoFactor($next, 'verify', ['code' => $codes[0]])->assertStatus(422);
        $this->twoFactor($next, 'verify', ['code' => $this->totp($new, 1)])->assertNoContent();
        $this->as($next)->getJson('/api/v1/admin/platform-staff')->assertOk()->assertJsonPath('staff.1.accepted', true);
        $this->remove($token, $admin, 'administrator')->assertNoContent();
    }

    public function test_a_reset_whose_message_was_not_delivered_stands_and_the_message_can_be_sent_again(): void
    {
        [, $token] = $this->administrator();
        $this->add($token);
        $old = $this->sender->lastInvitation();
        $id = $this->owner()->table('users')->where('phone', self::OTHER)->value('id');
        $this->owner()->table('users')->where('id', $id)->update(['password' => '$argon2id$fake', 'phone_verified_at' => now()]);
        $this->sender->down = true;

        $this->reset($token, $id)->assertOk()->assertExactJson(['invitation_sent' => false]);

        // An earlier token does not come back to life.
        $this->accept(token: $old)->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->sender->down = false;
        $this->as($token)->postJson("/api/v1/admin/platform-staff/$id/invitation")->assertNoContent();
        $this->accept()->assertNoContent();
    }

    /** The phone was confirmed by the account after someone else had been invited with it. */
    public function test_a_reset_is_possible_while_an_invited_person_has_the_same_phone(): void
    {
        [, $token] = $this->administrator();
        $this->add($token);
        $id = $this->staff(self::OTHER, 'finance');

        $this->reset($token, $id)->assertOk();

        $this->accept()->assertNoContent();
        $this->assertNotNull($this->owner()->table('users')->where('id', $id)->value('password'));
        $this->add($token, ['role' => 'support'])->assertJsonPath('id', $id);
    }

    public function test_two_administrators_who_reset_each_other_at_once_leave_one(): void
    {
        [$a, $tokenA] = $this->administrator();
        $b = $this->staff(self::OTHER, 'administrator');
        $tokenB = $this->passedLogin(self::OTHER);

        $results = $this->parallel([fn () => $this->reset($tokenA, $b)->status(), fn () => $this->reset($tokenB, $a)->status()]);

        // The second is refused as someone without the role, or without a session.
        sort($results);
        $this->assertContains($results, [[200, 401], [200, 404]]);
        $this->assertSame(1, $this->owner()->table('users')->whereNotNull('password')->count());
    }

    public function test_the_last_role_of_an_invited_person_takes_the_invitation_with_it(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->add($token, ['role' => 'support'])->json('id');
        $this->add($token, ['role' => 'finance']);

        $this->remove($token, $id, 'support')->assertNoContent();
        $this->assertSame(1, $this->owner()->table('staff_invitations')->count());
        $this->remove($token, $id, 'finance')->assertNoContent();

        $this->accept()->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->assertSame([['allowed', 'invitation_ended', $admin, $id]], $this->audit('invitation_ended'));
        // Invited again, it is the same person.
        $this->add($token)->assertJsonPath('id', $id);
        $this->accept()->assertNoContent();
    }

    public function test_a_code_that_is_right_during_a_reset_leaves_no_session(): void
    {
        [, $token] = $this->administrator();
        $id = $this->staff(self::OTHER, 'support');
        $codes = $this->setUpTwoFactor($this->staffLogin(self::OTHER)->json('token'))[1];
        $other = $this->staffLogin(self::OTHER)->json('token');

        $results = $this->parallel([
            fn () => $this->reset($token, $id)->status(),
            fn () => $this->twoFactor($other, 'verify', ['code' => $codes[0]])->status(),
        ]);

        $this->assertContains($results, [[200, 204], [200, 401]]);
        $this->as($other)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->assertSame(0, $this->owner()->table('personal_access_tokens')->where('tokenable_id', $id)->count());
    }

    public function test_the_database_changes_roles_only_for_an_administrator(): void
    {
        $support = $this->staff(self::OTHER, 'support');
        $admin = $this->staff(self::ADMIN, 'administrator');
        $as = fn (?string $actor, string $sql, array $values) => Actor::run($actor, null, fn () => DB::scalar("select app.$sql", $values));

        foreach ([null, $support] as $actor) {
            $this->assertSame('forbidden', $as($actor, 'grant_platform_role(?, ?)', [$support, 'administrator']));
            $this->assertSame('forbidden', $as($actor, 'remove_platform_role(?, ?)', [$admin, 'administrator']));
            $this->assertFalse($as($actor, 'reset_staff_account(?)', [$admin]));
        }
        $this->assertFalse($as($admin, 'reset_staff_account(?)', [$admin]));
        $this->assertFalse($as($support, 'grant_first_administrator(?)', [$support]));

        foreach (['insert into platform_roles (user_id, role) values (?, \'finance\')', 'delete from platform_roles where user_id = ?', 'update platform_roles set role = \'administrator\' where user_id = ?'] as $sql) {
            $this->assertThrows(fn () => Actor::run($admin, null, fn () => DB::statement($sql, [$support])), fn (QueryException $e) => $e->getCode() === '42501');
        }
        $this->assertSame(2, $this->owner()->table('platform_roles')->count());

        // Others see their own role only.
        $see = fn (?string $actor) => Actor::run($actor, null, fn () => DB::table('platform_roles')->orderBy('role')->pluck('role')->all());
        $this->assertSame([[], ['support'], ['administrator', 'support']], [$see(null), $see($support), $see($admin)]);
    }

    public function test_a_role_is_void_until_the_invitation_is_accepted(): void
    {
        $id = $this->staff(self::ADMIN, 'administrator', ['password' => null, 'phone_verified_at' => null]);
        $has = fn (?string $actor, string $role) => Actor::run($actor, null, fn () => DB::scalar('select app.has_platform_role(?)', [$role]));
        $this->assertFalse($has($id, 'administrator'));

        $this->owner()->table('users')->update(['password' => '$argon2id$fake', 'phone_verified_at' => now()]);

        $this->assertTrue($has($id, 'administrator'));
        $this->assertFalse($has($id, 'support'));
        $this->assertFalse($has(null, 'administrator'));
    }

    /** @return array{string, string} id and token */
    private function administrator(): array
    {
        return [$this->staff(self::ADMIN, 'administrator'), $this->passedLogin(self::ADMIN)];
    }

    private function add(string $token, array $change = []): TestResponse
    {
        return $this->as($token)->postJson('/api/v1/admin/platform-staff', $change + ['phone' => self::OTHER, 'role' => 'support']);
    }

    private function remove(string $token, string $id, string $role): TestResponse
    {
        return $this->as($token)->deleteJson("/api/v1/admin/platform-staff/$id/roles/$role");
    }

    private function reset(string $token, string $id): TestResponse
    {
        return $this->as($token)->postJson("/api/v1/admin/platform-staff/$id/two-factor/reset");
    }

    private function accept(string $password = self::PASSWORD, ?string $token = null): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/invitation/accept', ['token' => $token ?? $this->sender->lastInvitation(), 'password' => $password]);
    }
}
