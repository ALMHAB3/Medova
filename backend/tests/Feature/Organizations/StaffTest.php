<?php

namespace Tests\Feature\Organizations;

use App\Modules\Shared\Actor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class StaffTest extends TestCase
{
    use CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const URL = '/api/v1/organization';

    private const NEW = '+218920000021';

    public function test_a_manager_adds_someone_who_accepts_and_works(): void
    {
        $manager = Actors::manager();
        $branch = $this->addBranch($manager, 'فرع أول')->assertStatus(201)->json('id');

        $added = $this->add($manager, ['phone' => '092 000 0021', 'full_name' => '  سالم  الاختبـار ', 'role' => 'reception', 'branch_id' => $branch])->assertStatus(201);

        $added->assertExactJson(['id' => $added->json('id'), 'full_name' => 'سالم الاختبار', 'phone' => '+21892*****21', 'role' => 'reception', 'branch_id' => $branch]);
        $this->assertSame([self::NEW], array_column($this->sender->invitations, 0));
        $this->assertSame([$added->json(), $this->managerRow($manager)], $this->staffOf($manager));
        $this->accept()->assertNoContent();

        $person = new SignedIn('', $this->passedLogin(self::NEW), $manager->organization);
        $this->as($person)->getJson(self::URL)->assertOk()->assertExactJson([
            'id' => $manager->organization, 'name' => 'مؤسسة الاختبار', 'type' => 'hospital', 'city' => 'مدينة المثال', 'branches' => [['id' => $branch, 'name' => 'فرع أول']],
        ]);
        $this->as($person)->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.roles', [['role' => 'reception', 'branch_id' => $branch]]);
        $this->assertSame([['allowed', 'staff_added', $manager->id, $added->json('id')]], $this->audit('staff%'));
    }

    /** The manager of A must not learn that this phone has an account, or that its owner works in B, or under which name. */
    public function test_membership_elsewhere_is_not_revealed(): void
    {
        [$a, $b] = [Actors::organization(name: 'مؤسسة أ'), Actors::organization(name: 'مؤسسة ب')];
        $manager = Actors::manager($a);
        $active = Actors::doctor($b);
        $this->add(Actors::manager($b), ['phone' => '0920000022', 'full_name' => 'اسم عند الأخرى'])->assertStatus(201);
        $answers = [];

        foreach (['active' => Actors::phone($active->id), 'invited elsewhere' => '+218920000022', 'new' => self::NEW] as $phone) {
            $response = $this->add($manager, ['phone' => $phone, 'full_name' => 'اسم من أ'])->assertStatus(201);
            $id = $response->json('id');
            $resent = $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(202);
            $answers[] = [array_diff_key($response->json(), ['id' => 0, 'phone' => 0]), $response->headers->keys(), $resent->getContent()];
        }

        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        $this->assertSame(['full_name' => 'اسم من أ', 'role' => 'doctor', 'branch_id' => null], $answers[0][0]);
        // The list tells no more: neither the id of the person, whose time is that of the account, nor whether they have accepted.
        foreach (array_slice($this->staffOf($manager), 0, 3) as $row) {
            $this->assertSame(['id', 'full_name', 'phone', 'role', 'branch_id'], array_keys($row));
            $this->assertSame('اسم من أ', $row['full_name']);
        }
        $this->assertSame('موظف الاختبار', $this->owner()->table('staff_memberships')->where('organization_id', $b)->where('user_id', $active->id)->value('full_name'));
    }

    /** What happens in the request is the same too: one job, and only the worker finds out who gets what. */
    public function test_the_request_does_the_same_for_active_and_invited_people(): void
    {
        $this->freezeTime(); // The time at which a session was last used is saved once a second.
        $manager = Actors::manager();
        $active = Actors::phone(Actors::doctor()->id);
        $this->add(Actors::manager(), ['phone' => self::NEW])->assertStatus(201);
        $this->useRedisQueue();
        $this->staffOf($manager); // The session's first use is written down.
        $added = $removed = $ids = [];

        foreach ([$active, self::NEW] as $phone) {
            $added[] = $this->requestOf(function () use ($manager, $phone, &$ids) {
                $ids[] = $this->add($manager, ['phone' => $phone])->assertStatus(201)->json('id');
            });
            $this->assertStringNotContainsString(substr($phone, 4), Redis::lindex('queues:default', 0));
        }
        // The other institution lets go of them, so that here the invitation ends with the role.
        $this->owner()->table('staff_memberships')->whereNotIn('id', $ids)->where('role', '<>', 'manager')->update(['ended_at' => now()]);
        foreach ($ids as $id) {
            $removed[] = $this->requestOf(fn () => $this->as($manager)->deleteJson(self::URL."/staff/$id")->assertNoContent());
        }

        $this->assertSame($added[0], $added[1]);
        $this->assertSame($removed[0], $removed[1]);
        $this->assertSame([1, 1], [$added[0][1], $removed[0][1]]);
    }

    /** @return array{list<string>, int} its queries, and how many jobs it queued */
    private function requestOf(\Closure $request): array
    {
        Redis::del('queues:default');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return [array_column(DB::getQueryLog(), 'query'), Redis::llen('queues:default')];
    }

    /** The invitation itself ends in the job, but from the removal on there is nothing to accept. */
    public function test_an_invitation_without_work_is_void_before_the_job_has_run(): void
    {
        $manager = Actors::manager();
        $id = $this->add($manager)->json('id');
        $this->useRedisQueue();

        $this->as($manager)->deleteJson(self::URL."/staff/$id")->assertNoContent();

        $this->accept()->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->runQueue();
        $this->assertSame(0, $this->owner()->table('staff_invitations')->count());
        $this->assertSame([$manager->organization], $this->owner()->table('audit_logs')->where('action', 'invitation_ended')->where('actor_user_id', $manager->id)->pluck('organization_id')->all());
        $this->assertSame([], $this->takeNotices());
    }

    public function test_an_invited_person_learns_who_added_them(): void
    {
        [$a, $b, $c] = array_map(fn (string $name) => Actors::manager(Actors::organization(name: $name)), ['عيادة أولى', 'عيادة ثانية', 'عيادة ثالثة']);
        $this->add($a)->assertStatus(201);
        $id = $this->add($b)->assertStatus(201)->json('id');
        $this->add($b, ['role' => 'laboratory'])->assertStatus(201);
        $this->assertSame(['عيادة أولى', 'عيادة ثانية', 'عيادة ثانية'], $this->sender->invitationOrganizations);
        $ended = $this->add($c)->assertStatus(201)->json('id'); // No more messages now, so this one waits.
        $this->as($c)->deleteJson(self::URL."/staff/$ended")->assertNoContent();

        $this->accept()->assertNoContent();

        $this->assertSame(array_fill(0, 2, ['sms', self::NEW, 'staff_added']), $this->takeNotices());
        $this->assertSame(['عيادة أولى', 'عيادة ثانية'], $this->sender->noticeOrganizations);
        // The entry says for which institution each was sent.
        $this->assertSame([$a->organization, $b->organization, $b->organization], $this->owner()->table('audit_logs')->where('action', 'invitation_sent')->orderBy('occurred_at')->pluck('organization_id')->all());
        $this->as($b)->deleteJson(self::URL."/staff/$id")->assertNoContent();
        $this->assertCount(1, $this->takeNotices());
    }

    public function test_an_invitation_that_is_sent_again_names_the_institution(): void
    {
        $manager = Actors::manager(Actors::organization(name: 'عيادة evil.example'));
        $id = $this->add($manager)->json('id');

        $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(202);

        $this->assertSame(['عيادة evil example', 'عيادة evil example'], $this->sender->invitationOrganizations);
    }

    /** Institutions together may not flood a person, nor use up what tells the person that the account is in danger. */
    public function test_notices_about_work_have_a_limit_for_the_person_over_all_institutions(): void
    {
        config(['medova.limits.notices_per_account_and_kind_per_hour' => 2, 'medova.limits.institution_notices_per_account_per_hour' => 3]);
        $person = Actors::doctor();
        [$a, $b, $c] = array_map(fn () => Actors::manager(Actors::organization(name: 'اسم واحد')), range(1, 3));
        $phone = ['phone' => Actors::phone($person->id)];
        $roles = ['reception', 'doctor', 'laboratory'];

        foreach ($roles as $role) {
            $this->add($a, $phone + ['role' => $role])->assertStatus(201);
        }
        $this->assertCount(2, $this->takeNotices()); // Of one kind from A.
        $this->add($b, $phone)->assertStatus(201);
        $this->assertCount(1, $this->takeNotices()); // B has a limit of its own, though it has the same name.
        $this->add($c, $phone)->assertStatus(201);
        $this->assertSame([], $this->takeNotices()); // But all together have one too.

        $this->changePassword($person->token)->assertNoContent();
        $this->assertSame([['sms', $phone['phone'], 'password_changed']], $this->takeNotices());
        $this->assertSame(10, (require config_path('medova.php'))['limits']['institution_notices_per_account_per_hour']);
    }

    public function test_an_active_person_is_told_which_institution_added_them(): void
    {
        $manager = Actors::manager(Actors::organization(name: 'عيادة التجربة'));
        $person = Actors::doctor();
        $before = $this->owner()->table('users')->where('id', $person->id)->first();

        $id = $this->add($manager, ['phone' => Actors::phone($person->id)])->assertStatus(201)->json('id');

        $this->assertSame([], $this->sender->invitations);
        $this->assertSame([['sms', Actors::phone($person->id), 'staff_added']], $this->takeNotices());
        $this->assertSame(['عيادة التجربة'], $this->sender->noticeOrganizations);
        $this->assertEquals($before, $this->owner()->table('users')->where('id', $person->id)->first());
        // It works at once, and a second invitation sends nothing.
        $this->as($person->in($manager->organization))->getJson(self::URL)->assertOk();
        $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(202);
        $this->assertSame([[], []], [$this->takeNotices(), $this->sender->invitations]);

        $this->as($manager)->deleteJson(self::URL."/staff/$id")->assertNoContent();
        $this->assertSame([['sms', Actors::phone($person->id), 'staff_role_ended']], $this->takeNotices());
    }

    public function test_an_invitation_can_be_sent_again(): void
    {
        $manager = Actors::manager();
        $id = $this->add($manager)->json('id');
        $first = $this->sender->lastInvitation();

        $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(202);

        $this->accept($first)->assertStatus(422);
        $this->accept()->assertNoContent();
        $this->as($manager)->postJson(self::URL.'/staff/'.Str::uuid7().'/invitation')->assertStatus(404);
    }

    /** Only an administrator appoints managers. */
    public function test_manager_cannot_grant_manager_or_change_self(): void
    {
        $manager = Actors::manager();
        $own = $this->managerRow($manager)['id'];

        $this->add($manager, ['role' => 'manager'])->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['role']);
        $this->add($manager, ['phone' => Actors::phone($manager->id)])->assertStatus(422)->assertJsonPath('error.code', 'own_membership');
        $this->as($manager)->deleteJson(self::URL."/staff/$own")->assertStatus(422)->assertJsonPath('error.code', 'own_membership');

        // The database says so by itself.
        $insert = fn (string $role, string $person) => fn () => Actor::run($manager->id, $manager->organization, fn () => DB::table('staff_memberships')->insert(['organization_id' => $manager->organization, 'user_id' => $person, 'role' => $role, 'full_name' => 'xx']));
        $someone = Actors::doctor()->id;
        $this->assertState('42501', $insert('manager', $someone));
        $this->assertState('42501', $insert('doctor', $manager->id));
        $this->assertSame(0, Actor::run($manager->id, $manager->organization, fn () => DB::table('staff_memberships')->update(['ended_at' => now()])));
        $this->assertCount(1, $this->staffOf($manager));
        $insert('doctor', $someone)();
    }

    /** A doctor who becomes manager keeps both. */
    public function test_one_person_may_have_several_roles_but_each_once(): void
    {
        $manager = Actors::manager();
        $first = $this->add($manager, ['role' => 'doctor', 'full_name' => 'سالم الاختبار'])->assertStatus(201);
        $this->add($manager, ['role' => 'doctor'])->assertStatus(422)->assertJsonPath('error.code', 'already_has_role');

        // Known here under this name already.
        $this->add($manager, ['role' => 'laboratory', 'full_name' => 'اسم آخر'])->assertStatus(201)->assertJsonPath('full_name', 'سالم الاختبار');
        $this->assertCount(3, $this->staffOf($manager));

        $this->as($manager)->deleteJson(self::URL.'/staff/'.$first->json('id'))->assertNoContent();
        $this->as($manager)->deleteJson(self::URL.'/staff/'.$first->json('id'))->assertStatus(404);
        $this->add($manager, ['role' => 'doctor'])->assertStatus(201);
        $this->accept()->assertNoContent();

        $this->as(Actors::administrator())->postJson("/api/v1/admin/organizations/$manager->organization/manager", ['phone' => self::NEW, 'manager_name' => 'مدير آخر'])->assertOk();
        $token = $this->passedLogin(self::NEW);
        $this->as($token)->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.full_name', 'سالم الاختبار')->assertJsonPath('organizations.0.roles.*.role', ['laboratory', 'doctor', 'manager']);
        $this->as($manager)->getJson(self::URL)->assertStatus(404);
    }

    /** What a type of institution does not offer, nobody works at there. */
    #[TestWith(['hospital', ['reception', 'doctor', 'laboratory', 'pharmacist']])]
    #[TestWith(['clinic', ['reception', 'doctor', 'laboratory', 'pharmacist']])]
    #[TestWith(['dental_clinic', ['reception', 'doctor', 'laboratory', 'pharmacist']])]
    #[TestWith(['laboratory', ['reception', 'laboratory']])]
    #[TestWith(['pharmacy', ['reception', 'pharmacist']])]
    public function test_the_roles_depend_on_the_type_of_the_institution(string $type, array $allowed): void
    {
        $manager = Actors::manager(Actors::organization($type));
        $person = Actors::doctor()->id;

        foreach (['reception', 'doctor', 'laboratory', 'pharmacist'] as $role) {
            $this->add($manager, ['role' => $role])->assertStatus(in_array($role, $allowed, true) ? 201 : 422);
            $insert = fn () => Actors::member($manager->organization, $role, $person);
            in_array($role, $allowed, true) ? $insert() : $this->assertState('23514', $insert);
        }
    }

    #[DataProvider('badForms')]
    public function test_an_invalid_form_is_refused(array $change, string $field): void
    {
        $manager = Actors::manager();

        $response = $this->add($manager, $change)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame([$field], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z_]{3,}/', $response->json('error.fields')[$field][0]);
        $this->assertCount(1, $this->staffOf($manager));
    }

    public static function badForms(): array
    {
        return [
            'phone' => [['phone' => '0212345678'], 'phone'],
            'no phone' => [['phone' => null], 'phone'],
            'no name' => [['full_name' => null], 'full_name'],
            'one letter' => [['full_name' => 'م'], 'full_name'],
            'digits' => [['full_name' => 'سالم 2'], 'full_name'],
            'two scripts' => [['full_name' => 'سالم Test'], 'full_name'],
            'long name' => [['full_name' => str_repeat('م', 121)], 'full_name'],
            'name that is a list' => [['full_name' => ['x']], 'full_name'],
            'no role' => [['role' => null], 'role'],
            'unknown role' => [['role' => 'administrator'], 'role'],
            'role that is a list' => [['role' => ['doctor']], 'role'],
            'branch' => [['branch_id' => 'x'], 'branch_id'],
            'unknown branch' => [['branch_id' => '01900000-0000-7000-8000-0000000000ff'], 'branch_id'],
        ];
    }

    public function test_adding_has_a_limit_for_the_inviter_and_for_the_institution(): void
    {
        config(['medova.limits.staff_invitations_per_inviter_per_hour' => 2, 'medova.limits.staff_invitations_per_organization_per_hour' => 3]);
        $manager = Actors::manager();
        $id = $this->add($manager)->assertStatus(201)->json('id');
        $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(202);

        $this->add($manager, ['phone' => '0920000022'])->assertStatus(429);
        $this->as($manager)->postJson(self::URL."/staff/$id/invitation")->assertStatus(429);
        $this->assertCount(2, $this->staffOf($manager));

        // A new manager has a counter of their own, but not the institution.
        $this->as(Actors::administrator())->postJson("/api/v1/admin/organizations/$manager->organization/manager", ['phone' => Actors::phone(Actors::doctor()->id), 'manager_name' => 'مدير آخر'])->assertOk();
        $new = Actors::manager($manager->organization);
        $this->add($new, ['phone' => '0920000023'])->assertStatus(201);
        $this->add($new, ['phone' => '0920000024'])->assertStatus(429);
        $this->add(Actors::manager(), ['phone' => '0920000024'])->assertStatus(201);
    }

    /** Someone who was only invited here has nothing left to accept, but whoever is invited elsewhere too has. */
    public function test_the_last_membership_of_an_invited_person_takes_the_invitation_with_it(): void
    {
        [$a, $b] = [Actors::manager(), Actors::manager()];
        [$first, $second] = [$this->add($a)->json('id'), $this->add($b)->json('id')];

        $this->as($a)->deleteJson(self::URL."/staff/$first")->assertNoContent();
        $this->assertSame(1, $this->owner()->table('staff_invitations')->count());
        $this->as($b)->deleteJson(self::URL."/staff/$second")->assertNoContent();

        $this->accept()->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->assertSame([['allowed', 'staff_removed', $a->id, $first], ['allowed', 'staff_removed', $b->id, $second]], $this->audit('staff_removed'));
        $this->assertSame([], $this->takeNotices()); // There was only an invitation.
    }

    public function test_a_person_can_leave_but_not_the_manager(): void
    {
        $manager = Actors::manager();
        $doctor = Actors::doctor($manager->organization);
        Actors::member($manager->organization, 'laboratory', $doctor->id);
        Actors::member($elsewhere = Actors::organization(), 'doctor', $doctor->id);
        $leave = fn (SignedIn $who, string $id) => $this->as($who)->deleteJson("/api/v1/auth/organizations/$id");

        $leave($doctor, $manager->organization)->assertNoContent();

        $this->as($doctor)->getJson(self::URL)->assertStatus(404);
        $this->as($doctor->in($elsewhere))->getJson(self::URL)->assertOk();
        $this->assertCount(1, $this->staffOf($manager));
        $leave($doctor, $manager->organization)->assertStatus(404);
        $leave($doctor, Actors::organization())->assertStatus(404);
        Actors::member($manager->organization, 'doctor', $manager->id);
        $leave($manager, $manager->organization)->assertStatus(422)->assertJsonPath('error.code', 'last_manager');
        $this->as($manager)->getJson(self::URL)->assertOk();
        $this->assertCount(2, $this->staffOf($manager));
        $this->assertSame([['allowed', 'organization_left', $doctor->id, $manager->organization]], $this->audit('organization_left'));

        // Also from one that is suspended.
        $this->owner()->table('organizations')->where('id', $elsewhere)->update(['status' => 'suspended', 'suspension_reason' => 'contract_breach']);
        $leave($doctor, $elsewhere)->assertNoContent();
    }

    /** Patients read this name, so the institution vouches for it. In another institution the person keeps the one from there. */
    public function test_a_manager_corrects_the_name_of_others_in_the_own_institution(): void
    {
        [$a, $b] = [Actors::manager(), Actors::manager()];
        $doctor = Actors::doctor($a->organization);
        Actors::member($a->organization, 'reception', $doctor->id);
        Actors::member($a->organization, 'laboratory', $doctor->id);
        Actors::member($b->organization, 'doctor', $doctor->id);
        Actors::member($a->organization, 'doctor', $a->id);
        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->where('role', 'laboratory')->update(['ended_at' => now()]);
        $id = $this->membership($doctor, $a->organization);
        $rename = fn (SignedIn $who, string $id, mixed $name = 'عمر الاختبار') => $this->as($who)->patchJson(self::URL."/staff/$id", ['full_name' => $name]);

        foreach ([null, 'x', 'Test 2', ['x'], str_repeat('م', 121)] as $name) {
            $rename($a, $id, $name)->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['full_name']);
        }
        $rename($a, $id, ' عمر  الاختبـار')->assertOk()->assertExactJson(['id' => $id, 'full_name' => 'عمر الاختبار', 'phone' => $this->staffOf($a)[2]['phone'], 'role' => 'doctor', 'branch_id' => null]);

        // What has ended is history, under the name of its time.
        $names = fn (string $organization) => $this->owner()->table('staff_memberships')->where('organization_id', $organization)->where('user_id', $doctor->id)->orderBy('role')->pluck('full_name', 'role')->all();
        $this->assertSame(['doctor' => 'عمر الاختبار', 'laboratory' => 'موظف الاختبار', 'reception' => 'عمر الاختبار'], $names($a->organization));
        $this->assertSame(['doctor' => 'موظف الاختبار'], $names($b->organization));
        $this->assertSame([['allowed', 'staff_name_changed', $a->id, $id]], $this->audit('staff%'));

        // Not the own one, in any role, and nobody else's elsewhere.
        foreach (['manager', 'doctor'] as $role) {
            $rename($a, $this->membership($a, $a->organization, $role))->assertStatus(422)->assertJsonPath('error.code', 'own_membership');
        }
        $rename($a, $this->membership($doctor, $b->organization))->assertStatus(404);
        $rename($a, $this->membership($doctor, $a->organization, 'laboratory'))->assertStatus(404);
        $rename($doctor, $id)->assertStatus(404);
        $this->as($doctor)->patchJson('/api/v1/auth/profile', ['full_name' => 'اسم آخر'])->assertStatus(404);
    }

    public function test_an_administrator_corrects_the_name_of_anyone_there(): void
    {
        $administrator = Actors::administrator();
        [$a, $b] = [Actors::manager(), Actors::manager()];
        $doctor = Actors::doctor($a->organization);
        Actors::member($a->organization, 'doctor', $a->id);
        Actors::member($b->organization, 'doctor', $a->id);
        $rename = fn (SignedIn $who, string $organization, string $id) => $this->as($who)->patchJson("/api/v1/admin/organizations/$organization/staff/$id", ['full_name' => 'عمر الاختبار']);
        [$own, $others] = [$this->membership($a, $a->organization, 'manager'), $this->membership($doctor, $a->organization)];

        foreach ([$own, $others] as $id) {
            $rename($administrator, $a->organization, $id)->assertOk()->assertJsonPath('id', $id)->assertJsonPath('full_name', 'عمر الاختبار')->assertJsonPath('accepted', true);
        }

        $this->assertSame(['عمر الاختبار'], array_unique(array_column($this->staffOf($a), 'full_name')));
        $this->assertSame(['موظف الاختبار'], array_unique(array_column($this->staffOf($b), 'full_name')));
        $this->assertSame([['allowed', 'staff_name_changed', $administrator->id, $own], ['allowed', 'staff_name_changed', $administrator->id, $others]], $this->audit('staff%'));
        $rename($administrator, $b->organization, $own)->assertStatus(404);
        foreach ([Actors::support(), Actors::finance(), $a] as $other) {
            $rename($other, $a->organization, $others)->assertStatus(404);
        }
    }

    /** By SQL. That others may not, and not elsewhere, is in IsolationTest. */
    public function test_the_database_lets_no_manager_change_the_own_name(): void
    {
        $manager = Actors::manager();
        Actors::doctor($manager->organization);
        Actors::member($manager->organization, 'doctor', $manager->id);
        $own = fn () => Actor::run($manager->id, $manager->organization, fn () => DB::table('staff_memberships')->where('user_id', $manager->id)->where('role', 'doctor')->update(['full_name' => 'xx']));

        $this->assertState('42501', $own);
        $this->assertSame(1, Actor::run($manager->id, $manager->organization, fn () => DB::table('staff_memberships')->where('user_id', '<>', $manager->id)->update(['full_name' => 'xx'])));
        $this->assertSame(1, Actor::run($manager->id, $manager->organization, fn () => DB::table('staff_memberships')->where('user_id', $manager->id)->where('role', 'doctor')->update(['ended_at' => now()])));
    }

    /** In a small clinic the doctor is often the manager, who may not give a role to themselves. */
    public function test_an_administrator_adds_any_role_to_the_manager_who_may_end_it(): void
    {
        $administrator = Actors::administrator();
        $manager = Actors::manager(Actors::organization('clinic', 'عيادة التجربة'));

        $added = $this->adminAdd($administrator, $manager->organization, ['phone' => $phone = Actors::phone($manager->id)])->assertStatus(201);

        $id = $added->json('id');
        $added->assertExactJson(['id' => $id, 'full_name' => 'موظف الاختبار', 'phone' => substr($phone, 0, 6).'*****'.substr($phone, -2), 'role' => 'doctor', 'branch_id' => null, 'user_id' => $manager->id, 'accepted' => true]);
        $this->as($manager)->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.roles.*.role', ['manager', 'doctor']);
        $this->assertSame([['sms', $phone, 'staff_added']], $this->takeNotices());
        $this->adminAdd($administrator, $manager->organization, ['phone' => $phone])->assertStatus(422)->assertJsonPath('error.code', 'already_has_role');

        $this->as($manager)->deleteJson(self::URL."/staff/$id")->assertNoContent();
        $this->as($manager)->deleteJson(self::URL.'/staff/'.$this->managerRow($manager)['id'])->assertStatus(422)->assertJsonPath('error.code', 'own_membership');
        $this->assertSame(['manager'], array_column($this->staffOf($manager), 'role'));
        $this->assertSame([['allowed', 'staff_added', $administrator->id, $id], ['allowed', 'staff_removed', $manager->id, $id]], $this->audit('staff%'));
    }

    public function test_an_administrator_adds_and_removes_staff(): void
    {
        $administrator = Actors::administrator();
        [$a, $b] = [Actors::manager(Actors::organization('pharmacy', 'صيدلية التجربة')), Actors::manager()];
        $this->add($b, ['full_name' => 'اسم عند الأخرى'])->assertStatus(201);

        // The administrator can read all institutions, but the name that another one wrote stays there.
        $id = $this->adminAdd($administrator, $a->organization, ['role' => 'pharmacist', 'full_name' => ' سالم  الاختبـار'])->assertStatus(201)->assertJsonPath('full_name', 'سالم الاختبار')->assertJsonPath('accepted', false)->json('id');
        $this->assertSame('صيدلية التجربة', end($this->sender->invitationOrganizations));

        $remove = fn (SignedIn $who, string $organization, string $id) => $this->as($who)->deleteJson("/api/v1/admin/organizations/$organization/staff/$id");
        $manager = $this->managerRow($a)['id'];
        $remove($administrator, $a->organization, $manager)->assertStatus(422)->assertJsonPath('error.code', 'manager_membership');
        $remove($administrator, $b->organization, $id)->assertStatus(404);
        $remove($administrator, $a->organization, (string) Str::uuid7())->assertStatus(404);
        foreach ([Actors::support(), Actors::finance(), $a] as $other) {
            $remove($other, $a->organization, $id)->assertStatus(404);
            $this->adminAdd($other, $a->organization, ['role' => 'reception'])->assertStatus(404);
        }
        $remove($administrator, $a->organization, $id)->assertNoContent();
        $remove($administrator, $a->organization, $id)->assertStatus(404);

        $this->assertCount(1, $this->staffOf($a));
        $this->accept()->assertNoContent(); // Still invited by the other one.
        $this->assertSame([['allowed', 'staff_removed', $administrator->id, $id]], $this->audit('staff_removed'));
        foreach (['role' => 'manager', 'phone' => 'x', 'full_name' => 'سالم 2'] as $field => $value) {
            $this->adminAdd($administrator, $a->organization, [$field => $value] + ['role' => 'reception'])->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === [$field]);
        }
        $this->adminAdd($administrator, $a->organization, ['role' => 'doctor'])->assertStatus(422); // Not in a pharmacy.
        $this->adminAdd($administrator, (string) Str::uuid7())->assertStatus(404);
    }

    public function test_the_manager_has_the_name_that_the_administrator_wrote(): void
    {
        $administrator = Actors::administrator();
        $id = $this->as($administrator)->postJson('/api/v1/admin/organizations', [
            'name' => 'عيادة جديدة', 'type' => 'clinic', 'city' => 'مدينة المثال', 'manager_phone' => self::NEW, 'manager_name' => ' سالم  الاختبـار',
            'contract' => ['reference' => 'T-1', 'signed_on' => '2026-01-10', 'starts_on' => '2026-02-01'], 'rates' => ['consultation' => 321],
        ])->assertStatus(201)->json('id');
        $this->assertSame(['عيادة جديدة'], $this->sender->invitationOrganizations);
        $this->accept()->assertNoContent();
        $this->as($this->passedLogin(self::NEW))->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.full_name', 'سالم الاختبار');

        $replace = fn (?string $name) => $this->as($administrator)->postJson("/api/v1/admin/organizations/$id/manager", ['phone' => '0920000022', 'manager_name' => $name]);
        $replace(null)->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['manager_name']);
        $replace('عمر الاختبار')->assertOk();
        $this->assertSame('عمر الاختبار', $this->owner()->table('staff_memberships')->whereNull('ended_at')->value('full_name'));
        $this->assertSame('عيادة جديدة', end($this->sender->invitationOrganizations));
        $this->assertSame([$id, $id], $this->owner()->table('audit_logs')->where('action', 'invitation_sent')->pluck('organization_id')->all());
    }

    public function test_branches_are_added_and_renamed(): void
    {
        $manager = Actors::manager();
        $first = $this->addBranch($manager, '  فرع   المطـار ')->assertStatus(201);
        $first->assertExactJson(['id' => $first->json('id'), 'name' => 'فرع المطار']);
        $second = $this->addBranch($manager, 'فرع البحر')->assertStatus(201)->json('id');
        $rename = fn (string $id, mixed $name) => $this->as($manager)->patchJson(self::URL."/branches/$id", ['name' => $name]);

        $this->addBranch($manager, 'فرع المطار')->assertStatus(422)->assertJsonPath('error.code', 'branch_exists');
        $rename($second, 'فرع المطار')->assertStatus(422)->assertJsonPath('error.code', 'branch_exists');
        $rename($second, 'فرع البحر الجديد')->assertOk()->assertExactJson(['id' => $second, 'name' => 'فرع البحر الجديد']);
        foreach ([null, 'x', '12', ['x'], str_repeat('م', 121)] as $name) {
            $this->assertStringContainsString('الفرع', $rename($second, $name)->assertStatus(422)->json('error.fields.name.0'));
        }
        $rename((string) Str::uuid7(), 'فرع آخر')->assertStatus(404);
        $this->addBranch(Actors::manager(), 'فرع المطار')->assertStatus(201);

        $this->as($manager)->getJson(self::URL)->assertJsonPath('branches.*.name', ['فرع البحر الجديد', 'فرع المطار']);
        $this->assertSame([['allowed', 'branch_created', $manager->id, $first->json('id')], ['allowed', 'branch_created', $manager->id, $second], ['allowed', 'branch_renamed', $manager->id, $second]], array_slice($this->audit('branch%'), 0, 3));
    }

    /** A branch of another institution cannot even be saved by the owner. */
    public function test_a_branch_belongs_to_the_institution_of_the_membership(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $branch = $this->owner()->table('branches')->insertGetId(['organization_id' => $b, 'name' => 'فرع ب']);

        $this->assertState('23503', fn () => $this->owner()->table('staff_memberships')->insert(['organization_id' => $a, 'user_id' => Actors::doctor()->id, 'role' => 'doctor', 'full_name' => 'xx', 'branch_id' => $branch]));
        $this->assertState('23502', fn () => $this->owner()->table('staff_memberships')->insert(['organization_id' => $a, 'user_id' => Actors::doctor()->id, 'role' => 'doctor'])); // Nobody is without a name.
    }

    public function test_an_administrator_finds_staff_through_the_institution_and_resets_two_factor(): void
    {
        $administrator = Actors::administrator();
        $manager = Actors::manager();
        $doctor = Actors::doctor($manager->organization);
        $phone = Actors::phone($doctor->id);
        $this->add($manager)->assertStatus(201);
        $list = fn (SignedIn $who) => $this->as($who)->getJson("/api/v1/admin/organizations/$manager->organization/staff");
        $reset = fn (SignedIn $who, string $id) => $this->as($who)->postJson("/api/v1/admin/staff/$id/two-factor/reset");

        $staff = $list($administrator)->assertOk()->assertJsonCount(3, 'staff')->assertJsonPath('next', null)->json('staff');
        $this->assertSame(['id' => $staff[1]['id'], 'full_name' => 'موظف الاختبار', 'phone' => substr($phone, 0, 6).'*****'.substr($phone, -2), 'role' => 'doctor', 'branch_id' => null, 'user_id' => $doctor->id, 'accepted' => true], $staff[1]);
        $this->assertFalse($staff[0]['accepted']);
        foreach ([Actors::support(), Actors::finance(), $manager] as $other) {
            $list($other)->assertStatus(404);
            $reset($other, $doctor->id)->assertStatus(404);
        }

        $this->sender->invitations = [];
        $reset($administrator, $doctor->id)->assertOk()->assertExactJson(['invitation_sent' => true]);
        $this->as($doctor)->getJson(self::URL)->assertStatus(401);
        $this->assertSame([['sms', $phone, 'two_factor_reset']], $this->takeNotices());
        $this->accept()->assertNoContent();
        $this->staffLogin($phone)->assertOk()->assertJsonPath('two_factor', 'setup');

        // Nor someone who has left, whom only the platform could still know.
        $left = Actors::doctor($manager->organization);
        $this->owner()->table('staff_memberships')->where('user_id', $left->id)->update(['ended_at' => now()]);
        $reset($administrator, $left->id)->assertStatus(404);
        // Not someone who works in no institution, of whom this page knows nothing.
        $reset($administrator, Actors::support()->id)->assertStatus(404);
        $reset($administrator, (string) Str::uuid7())->assertStatus(404);
        Actors::member($manager->organization, 'doctor', $administrator->id);
        $reset($administrator, $administrator->id)->assertStatus(422)->assertJsonPath('error.code', 'own_two_factor');
    }

    public function test_the_list_of_staff_is_in_pages(): void
    {
        $manager = Actors::manager();
        foreach (range(1, 2) as $i) {
            Actors::doctor($manager->organization);
        }
        config(['medova.page_size' => 2]);

        $first = $this->as($manager)->getJson(self::URL.'/staff')->assertOk()->assertJsonCount(2, 'staff');
        $this->assertSame($first->json('staff.1.id'), $first->json('next'));
        $this->as($manager)->getJson(self::URL.'/staff?before='.$first->json('next'))->assertOk()->assertJsonPath('next', null)->assertJsonPath('staff.0.role', 'manager');
        $this->as($manager)->getJson(self::URL.'/staff?before=x')->assertStatus(422);
    }

    /** From the moment the removal is saved, no request that starts gets in, and none fails with a server error. */
    public function test_removal_during_use_ends_access_at_once(): void
    {
        $manager = Actors::manager();
        $doctor = Actors::doctor($manager->organization);
        $id = $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->value('id');
        $use = function () use ($doctor) {
            $seen = [];
            for ($i = 0; $i < 400 && count(array_keys(array_column($seen, 1), 404)) < 5; $i++) {
                $seen[] = [microtime(true), $this->as($doctor)->getJson(self::URL)->status()];
            }

            return $seen;
        };

        [$removed, $first, $second] = $this->parallel([
            function () use ($manager, $id) {
                usleep(60_000);

                return [$this->as($manager)->deleteJson(self::URL."/staff/$id")->status(), microtime(true)];
            }, $use, $use,
        ]);

        $this->assertSame(204, $removed[0]);
        foreach ([...$first, ...$second] as [$start, $status]) {
            $this->assertContains($status, $start > $removed[1] ? [404] : [200, 404]);
        }
        $this->assertSame([200, 404], [$first[0][1], end($first)[1]]);
    }

    public function test_adding_one_person_twice_at_once_adds_one(): void
    {
        $manager = Actors::manager();

        $results = $this->parallel(array_fill(0, 3, fn () => $this->add($manager)->status()));

        sort($results);
        $this->assertSame([201, 422, 422], $results);
        $this->assertSame([1, 2], [$this->owner()->table('users')->where('phone', self::NEW)->count(), count($this->staffOf($manager))]);
    }

    public function test_two_institutions_that_add_one_person_at_once_share_the_account(): void
    {
        $managers = [Actors::manager(), Actors::manager(), Actors::manager()];

        $results = $this->parallel(array_map(fn (SignedIn $manager) => fn () => $this->add($manager)->status(), $managers));

        $this->assertSame([201, 201, 201], $results);
        $this->assertSame([1, 3], [$this->owner()->table('users')->where('phone', self::NEW)->count(), $this->owner()->table('staff_memberships')->where('role', 'doctor')->count()]);
    }

    private function add(SignedIn $manager, array $change = []): TestResponse
    {
        return $this->as($manager)->postJson(self::URL.'/staff', $change + ['phone' => self::NEW, 'full_name' => 'اسم تجربة', 'role' => 'doctor']);
    }

    private function adminAdd(SignedIn $who, string $organization, array $change = []): TestResponse
    {
        return $this->as($who)->postJson("/api/v1/admin/organizations/$organization/staff", $change + ['phone' => self::NEW, 'full_name' => 'اسم تجربة', 'role' => 'doctor']);
    }

    private function addBranch(SignedIn $manager, string $name): TestResponse
    {
        return $this->as($manager)->postJson(self::URL.'/branches', ['name' => $name]);
    }

    /** @return list<array<string, mixed>> the newest first, so the manager comes last */
    private function staffOf(SignedIn $manager): array
    {
        return $this->as($manager)->getJson(self::URL.'/staff')->assertOk()->json('staff');
    }

    private function membership(SignedIn $person, string $organization, string $role = 'doctor'): string
    {
        return $this->owner()->table('staff_memberships')->where('organization_id', $organization)->where('user_id', $person->id)->where('role', $role)->value('id');
    }

    private function managerRow(SignedIn $manager): array
    {
        return collect($this->staffOf($manager))->firstWhere('role', 'manager');
    }

    private function accept(?string $token = null): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/invitation/accept', ['token' => $token ?? $this->sender->lastInvitation(), 'password' => self::PASSWORD]);
    }

    private function assertState(string $state, \Closure $work): void
    {
        try {
            $work();
        } catch (PDOException $e) {
            $this->assertSame($state, (string) $e->getCode(), $e->getMessage());

            return;
        }
        $this->fail("Not refused with $state.");
    }
}
