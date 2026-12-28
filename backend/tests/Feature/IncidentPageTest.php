<?php

namespace Tests\Feature;

use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

/** Runs the SQL of docs/runbooks/incident.md as it is written there, against accounts that someone has stolen. */
class IncidentPageTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, SignsIn, SignsInStaff;

    private const SINCE = '2026-01-01 00:00:00+02';

    public function test_a_stolen_administrator_is_found_closed_and_followed(): void
    {
        $id = $this->staff('+218920000001', 'administrator');
        $token = $this->passedLogin('0920000001');
        // The thief takes the phone out of the account, and invites a second one.
        $this->confirmContact($token, $this->addContact($token, 'sms', '0920000009')->json('challenge_id'))->assertNoContent();
        $this->as($token)->postJson('/api/v1/admin/platform-staff', ['phone' => '0920000008', 'role' => 'administrator'])->assertCreated();
        $this->postJson('/api/v1/auth/invitation/accept', ['token' => $this->sender->lastInvitation(), 'password' => self::PASSWORD])->assertNoContent();
        $second = $this->passedLogin('0920000008');

        $this->assertSame([], $this->page('find', ['find' => '920000001']));
        $found = $this->page('find', ['find' => 'administrator']);
        $this->assertContains([$id, '+218920000009'], array_map(fn (object $row) => [$row->id, $row->phone], $found));
        $this->assertNotNull(collect($found)->firstWhere('id', $id)->contact_changed);
        $this->assertCount(1, $this->page('close', ['id' => $id]));

        $this->as($token)->getJson('/api/v1/auth/sessions')->assertStatus(401);
        $this->staffLogin('0920000009')->assertStatus(401);
        $this->assertNoRecovery('0920000009', 'staff');
        $this->assertSame([['allowed', 'account_closed', null, $id]], $this->audit('account_%'));

        // The second one still works, and is on the list of what the first one did.
        $this->as($second)->getJson('/api/v1/admin/platform-staff')->assertOk();
        $added = collect($this->page('actions', ['id' => $id, 'since' => self::SINCE]))->firstWhere('action', 'platform_administrator_granted');
        $this->assertSame(['+218920000008', true], [$added->person_phone, $added->person_can_log_in]);
        $this->page('close', ['id' => $added->person]);
        $this->as($second)->getJson('/api/v1/admin/platform-staff')->assertStatus(401);

        // Back to its owner, by an invitation to the phone that is theirs.
        $this->staff('+218920000002', 'administrator');
        $this->assertSame('+218920000001', $this->page('reopen', ['id' => $id, 'phone' => '+218920000001'])[0]->reopened);
        $this->as($this->passedLogin('0920000002'))->postJson("/api/v1/admin/platform-staff/$id/invitation")->assertNoContent();
        $this->as(null)->postJson('/api/v1/auth/invitation/accept', ['token' => $this->sender->lastInvitation(), 'password' => self::NEW_PASSWORD])->assertNoContent();
        $this->staffLogin('0920000001', ['password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_what_a_stolen_manager_added_names_the_person_and_the_institution(): void
    {
        $manager = Actors::manager();
        $this->as($manager)->postJson('/api/v1/organization/staff', ['phone' => '0920000007', 'full_name' => 'طبيب مزعوم', 'role' => 'doctor'])->assertCreated();

        $added = collect($this->page('actions', ['id' => $manager->id, 'since' => self::SINCE]))->firstWhere('action', 'staff_added');

        $this->assertSame(['طبيب مزعوم', '+218920000007', false], [$added->person_name, $added->person_phone, $added->person_can_log_in]);
        $this->assertNotNull($added->organization);
        $this->assertSame([$added->person], array_column($this->page('find', ['find' => 'مزعوم']), 'id'));
    }

    public function test_a_patient_whose_phone_was_replaced_is_shut_and_gets_back_in(): void
    {
        $token = $this->patient();
        $id = $this->userId();
        $this->confirmContact($token, $this->addContact($token, 'sms', '0910000009')->json('challenge_id'))->assertNoContent();
        $this->confirmContact($token, $this->addContact($token, 'email', 'thief@example.com')->json('challenge_id'))->assertNoContent();
        $doctor = Actors::doctor();
        $consent = $this->consent($doctor, new SignedIn($id, $token));
        $this->as($token)->postJson('/api/v1/me/allergies', ['substance' => 'كتبها السارق'])->assertCreated();

        $this->assertSame([$id], array_column($this->page('find', ['find' => 'المثال']), 'id'));
        $this->assertCount(1, $this->page('close', ['id' => $id]));

        $this->assertSignedOut($token);
        foreach (['0910000001', '0910000009', 'thief@example.com'] as $login) {
            $this->login(['login' => $login])->assertStatus(401);
            $this->assertNoRecovery($login, 'patient');
        }
        $this->assertNotNull($this->owner()->table('consents')->where('id', $consent)->value('revoked_at'));
        $written = $this->page('patients', ['id' => $id, 'since' => self::SINCE]);
        $this->assertStringContainsString('allergy_added', $written[0]->actions);

        $this->page('reopen', ['id' => $id, 'phone' => '+218910000001']);
        $this->login()->assertStatus(401);
        $this->completeRecovery($this->recover())->assertNoContent();
        $this->login(['password' => self::NEW_PASSWORD])->assertOk();
        $this->assertSame(['account_closed', 'account_reopened'], array_column($this->audit('account_%'), 1));
    }

    public function test_after_a_new_key_no_password_of_staff_is_enough(): void
    {
        $this->patient();
        $this->staff('+218920000001', 'administrator');

        $this->page('key');

        $this->staffLogin('0920000001')->assertStatus(401);
        $this->assertNoRecovery('0920000001', 'staff');
        $this->login()->assertOk();
    }

    public function test_an_unknown_account_changes_nothing(): void
    {
        $this->patient();
        $before = $this->owner()->table('users')->get();

        foreach (['close', 'reopen'] as $block) {
            $this->assertSame([], $this->page($block, ['id' => '00000000-0000-0000-0000-000000000000', 'phone' => '+218910000008']));
        }

        $this->assertEquals([$before, []], [$this->owner()->table('users')->get(), $this->audit('account_%')]);
        $this->assertSame([], $this->page('find', ['find' => '']));
    }

    private function assertNoRecovery(string $login, string $app): void
    {
        $sent = count($this->sender->codes);
        $this->recover($login, $app);
        $this->assertCount($sent, $this->sender->codes);
    }

    /**
     * What the last statement of the block shows. The page runs it as the superuser, who may also write the audit.
     *
     * @param  array<string, string>  $values  of the psql variables
     * @return list<object>
     */
    private function page(string $block, array $values = []): array
    {
        $this->assertSame(1, preg_match("/<<'SQL'\n-- $block\n(.*?)\n *SQL\n/s", file_get_contents(base_path('../docs/runbooks/incident.md')), $found), $block);
        $sql = preg_replace_callback("/:'(\w+)'/", fn (array $name) => $this->owner()->getPdo()->quote($values[$name[1]]), $found[1]);
        $statements = preg_split('/;\s*(?:\n|$)/', $sql, flags: PREG_SPLIT_NO_EMPTY);
        $last = array_pop($statements);

        return $this->owner()->transaction(function ($owner) use ($statements, $last) {
            $owner->unprepared('create policy incident on app.audit_logs for insert to current_user with check (true)');
            array_map($owner->unprepared(...), $statements);
            $rows = $owner->getPdo()->query($last)->fetchAll(\PDO::FETCH_OBJ);
            $owner->unprepared('drop policy incident on app.audit_logs');

            return $rows;
        });
    }
}
