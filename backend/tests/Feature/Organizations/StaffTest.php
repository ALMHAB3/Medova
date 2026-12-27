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
        $manager = Actors::manager();
        $active = Actors::phone(Actors::doctor()->id);
        $this->add(Actors::manager(), ['phone' => self::NEW])->assertStatus(201);
        $this->useRedisQueue();
        $this->staffOf($manager); // The session's first use is written down.
        $queries = [];

        foreach ([$active, self::NEW] as $phone) {
            Redis::del('queues:default');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->add($manager, ['phone' => $phone])->assertStatus(201);
            $queries[] = array_column(DB::getQueryLog(), 'query');
            $this->assertSame(1, Redis::llen('queues:default'));
            $this->assertStringNotContainsString(substr($phone, 4), Redis::lindex('queues:default', 0));
        }

        $this->assertSame($queries[0], $queries[1]);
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

        $this->as(Actors::administrator())->postJson("/api/v1/admin/organizations/$manager->organization/manager", ['phone' => self::NEW])->assertOk();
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
        $this->as(Actors::administrator())->postJson("/api/v1/admin/organizations/$manager->organization/manager", ['phone' => Actors::phone(Actors::doctor()->id)])->assertOk();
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

    /** A name is what an institution wrote, until the person corrects it: then it is theirs everywhere they work. */
    public function test_a_person_corrects_the_own_name(): void
    {
        [$a, $b] = [Actors::manager(), Actors::manager()];
        $doctor = Actors::doctor($a->organization);
        Actors::member($b->organization, 'doctor', $doctor->id);
        $rename = fn (SignedIn $who, mixed $name) => $this->as($who)->patchJson('/api/v1/auth/profile', ['full_name' => $name]);

        foreach ([null, 'x', 'Test 2', ['x'], str_repeat('م', 121)] as $name) {
            $rename($doctor, $name)->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['full_name']);
        }
        $rename($doctor, ' عمر  الاختبـار')->assertNoContent();

        foreach ([$a, $b] as $manager) {
            $this->assertSame('عمر الاختبار', $this->staffOf($manager)[0]['full_name']);
            $this->assertNotSame('عمر الاختبار', $this->staffOf($manager)[1]['full_name']);
        }
        $this->assertSame([['allowed', 'staff_name_changed', $doctor->id, null]], $this->audit('staff%'));
        $rename(Actors::administrator(), 'عمر الاختبار')->assertStatus(404); // Works in no institution, so there is no name.
        $this->assertState('42501', fn () => Actor::run($a->id, $a->organization, fn () => DB::table('staff_memberships')->update(['full_name' => 'xx'])));
    }

    /** An administrator names only the phone of a manager, who adds the name. */
    public function test_a_manager_without_a_name_adds_it(): void
    {
        $administrator = Actors::administrator();
        $this->as($administrator)->postJson('/api/v1/admin/organizations', [
            'name' => 'عيادة جديدة', 'type' => 'clinic', 'city' => 'مدينة المثال', 'manager_phone' => self::NEW,
            'contract' => ['reference' => 'T-1', 'signed_on' => '2026-01-10', 'starts_on' => '2026-02-01'], 'rates' => ['consultation' => 321],
        ])->assertStatus(201);
        $this->accept()->assertNoContent();
        $token = $this->passedLogin(self::NEW);

        $this->as($token)->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.full_name', null);
        $this->as($token)->patchJson('/api/v1/auth/profile', ['full_name' => 'Test Manager'])->assertNoContent();
        $this->as($token)->getJson('/api/v1/auth/organizations')->assertJsonPath('organizations.0.full_name', 'Test Manager');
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
        $this->assertState('23514', fn () => $this->owner()->table('staff_memberships')->insert(['organization_id' => $a, 'user_id' => Actors::doctor()->id, 'role' => 'doctor'])); // Only a manager may have no name.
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

    private function addBranch(SignedIn $manager, string $name): TestResponse
    {
        return $this->as($manager)->postJson(self::URL.'/branches', ['name' => $name]);
    }

    /** @return list<array<string, mixed>> the newest first, so the manager comes last */
    private function staffOf(SignedIn $manager): array
    {
        return $this->as($manager)->getJson(self::URL.'/staff')->assertOk()->json('staff');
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
