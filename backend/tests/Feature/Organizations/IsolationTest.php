<?php

namespace Tests\Feature\Organizations;

use App\Modules\Organizations\Contract;
use App\Modules\Organizations\RequireOrganizationRole;
use App\Modules\Records\RecordAccess;
use App\Modules\Shared\Actor;
use App\Modules\Shared\FileNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\InstitutionTables;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\TestCase;

/** The wall between institutions, over HTTP and in the database by itself. */
class IsolationTest extends TestCase
{
    use CommitsData, InstitutionTables, OpensRecords, RegistersPatients, RunsInParallel, SignsIn;

    private const URL = '/api/v1/organization';

    private const MINE = '/api/v1/auth/organizations';

    private const ROLES = ['manager', 'reception', 'doctor', 'laboratory', 'pharmacist'];

    public function test_manager_of_a_sees_nothing_of_b(): void
    {
        [$a, $b] = [Actors::organization(name: 'مؤسسة أ'), Actors::organization(name: 'مؤسسة ب')];
        [$manager, $other] = [Actors::manager($a), Actors::manager($b)];
        Actors::doctor($a);
        $foreignDoctor = Actors::doctor($b);
        $foreignBranch = $this->as($other)->postJson(self::URL.'/branches', ['name' => 'فرع ب'])->assertStatus(201)->json('id');
        $foreignMembership = $this->owner()->table('staff_memberships')->where('user_id', $foreignDoctor->id)->value('id');

        // Over HTTP.
        $this->as($manager)->getJson(self::URL)->assertOk()->assertJsonPath('id', $a)->assertJsonPath('branches', []);
        $staff = $this->as($manager)->getJson(self::URL.'/staff')->assertOk()->json('staff');
        $this->assertCount(2, $staff);
        $this->assertNotContains($foreignMembership, array_column($staff, 'id'));
        $this->as($manager)->getJson(self::URL.'/contracts')->assertOk()->assertJsonCount(1, 'contracts');
        $this->as($manager)->patchJson(self::URL."/branches/$foreignBranch", ['name' => 'اسم آخر'])->assertStatus(404);
        $this->as($manager)->deleteJson(self::URL."/staff/$foreignMembership")->assertStatus(404);
        $this->as($manager)->postJson(self::URL."/staff/$foreignMembership/invitation")->assertStatus(404);
        $this->as($manager)->postJson(self::URL.'/staff', ['phone' => '0920000099', 'full_name' => 'اسم تجربة', 'role' => 'doctor', 'branch_id' => $foreignBranch])
            ->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['branch_id']);

        // By SQL that forgets every condition.
        Actor::run($manager->id, $a, function () use ($a, $foreignBranch) {
            $this->assertSame([$a], DB::table('organizations')->pluck('id')->all());
            $this->assertSame([$a], DB::table('institution_contracts')->pluck('organization_id')->all());
            $this->assertSame([$a, $a], DB::table('staff_memberships')->pluck('organization_id')->all());
            $this->assertSame([0, 1], [DB::table('branches')->count(), DB::table('commission_rates')->count()]);
            $this->assertSame(0, DB::table('branches')->where('id', $foreignBranch)->update(['name' => 'x y']));
            $this->assertSame(1, DB::table('staff_memberships')->update(['ended_at' => now()])); // The doctor of A, and not the manager.
        });
        $this->assertNull($this->owner()->table('staff_memberships')->where('id', $foreignMembership)->value('ended_at'));
    }

    /** The table that a later migration adds fails here until it has a fixture. */
    public function test_no_table_of_an_institution_shows_its_rows_to_another(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $people = [];
        foreach (self::ROLES as $role) {
            $people["$role of A"] = Actors::{$role}($a)->id;
        }
        $both = Actors::doctor($a)->id;
        Actors::member($b, 'reception', $both);
        $people['someone who works in both'] = $both;
        $people['a manager of A who works in B'] = Actors::member($b, 'doctor', $people['manager of A']);
        $people['an administrator who works in A'] = Actors::member($a, 'doctor', Actors::administrator()->id);
        $people['finance who works in A'] = Actors::member($a, 'reception', Actors::finance()->id);

        $fixtures = $this->fixtures();
        $tables = $this->institutionTables();
        $this->assertContains('staff_memberships', $tables);

        foreach ($tables as $table) {
            $this->assertArrayHasKey($table, $fixtures, "$table belongs to institutions: add rows for it to fixtures(), so that its isolation is tested.");
            $fixtures[$table]($a);
            $foreign = $fixtures[$table]($b);
            $this->assertNotSame(0, $this->owner()->table($table)->where($foreign)->count(), "The fixture of $table made nothing.");

            foreach ($people as $who => $person) {
                $this->assertSame(0, $this->visible($person, $a, $table, $foreign), "$who sees rows of B in $table.");
            }
            foreach (['doctor of A', 'manager of A'] as $who) {
                $this->assertSame(0, $this->visible($people[$who], null, $table, $foreign), "$who, without an institution, sees rows of B in $table.");
            }
            // The setting alone, which the application could give any value.
            $this->assertSame(0, $this->visible($people['doctor of A'], $b, $table, $foreign), "The setting alone shows rows of B in $table.");
            $this->assertSame(0, $this->visible(null, $b, $table, $foreign), "The setting alone shows rows of B in $table to nobody.");
        }
    }

    /** By SQL that names another institution, or forgets every condition. Nothing is kept, so each try finds the same rows. */
    public function test_only_the_manager_writes_and_only_in_the_own_institution(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $people = [];
        foreach (self::ROLES as $role) {
            $people[$role] = Actors::{$role}($a)->id;
            Actors::member($b, 'reception', $people[$role]); // So that a role in one could pass for the other.
        }
        foreach ([$a, $b] as $organization) {
            $this->owner()->table('branches')->insert(['organization_id' => $organization, 'name' => 'فرع الاختبار']);
        }
        $someone = Actors::doctor()->id;
        $others = $this->owner()->table('staff_memberships')->where('organization_id', $a)->where('role', '<>', 'manager')->count();

        foreach ($people + ['nobody' => null] as $who => $person) {
            foreach ([$a, $b, null] as $setting) {
                $isManager = $who === 'manager' && $setting === $a;
                $where = "$who, ".match ($setting) {
                    $a => 'in A', $b => 'in B', null => 'nowhere'
                };

                foreach ([$a, $b] as $target) {
                    $expected = $isManager && $target === $a ? 1 : '42501';
                    $this->assertSame($expected, $this->attempt(new SignedIn($person ?? '', '', $setting), fn () => (int) DB::table('branches')->insert(['organization_id' => $target, 'name' => 'فرع آخر'])), "$where adds a branch");
                    $this->assertSame($expected, $this->attempt(new SignedIn($person ?? '', '', $setting), fn () => (int) DB::table('staff_memberships')->insert(['organization_id' => $target, 'user_id' => $someone, 'role' => 'doctor', 'full_name' => 'xx'])), "$where adds staff");
                }
                // Without a condition no row has to be readable, so only the policy for the update decides.
                $this->assertSame($isManager ? 1 : 0, $this->attempt(new SignedIn($person ?? '', '', $setting), fn () => DB::update("update branches set name = 'xx'")), "$where renames branches");
                $this->assertSame($isManager ? $others : 0, $this->attempt(new SignedIn($person ?? '', '', $setting), fn () => DB::update("update staff_memberships set full_name = 'xx'")), "$where renames staff");
                $this->assertSame($isManager ? $others : 0, $this->attempt(new SignedIn($person ?? '', '', $setting), fn () => DB::update('update staff_memberships set ended_at = now()')), "$where ends staff");
            }
        }
    }

    public function test_only_the_manager_reads_the_memberships_of_others(): void
    {
        $organization = Actors::organization();
        $ended = Actors::doctor($organization);
        $this->owner()->table('staff_memberships')->where('user_id', $ended->id)->update(['ended_at' => now()]);

        foreach (array_slice(self::ROLES, 1) as $role) {
            $person = Actors::{$role}($organization);
            $this->assertSame([$person->id], Actor::run($person->id, $organization, fn () => DB::table('staff_memberships')->pluck('user_id')->all()));
        }
        $this->assertSame(0, Actor::run($ended->id, $organization, fn () => DB::table('staff_memberships')->count()));
        // Finance needs the manager to talk to, and nobody else.
        $this->assertSame(['manager'], Actor::run(Actors::finance()->id, null, fn () => DB::table('staff_memberships')->pluck('role')->all()));

        $manager = Actors::manager($organization);
        $this->as($manager)->getJson(self::URL.'/staff')->assertOk()->assertJsonCount(5, 'staff');
        $this->as(Actors::administrator())->getJson("/api/v1/admin/organizations/$organization/staff")->assertOk()->assertJsonCount(5, 'staff');
    }

    /** Between a reset and the new password nobody works anywhere. */
    public function test_a_role_is_void_without_a_password(): void
    {
        $doctor = Actors::doctor();
        $has = fn () => Actor::run($doctor->id, $doctor->organization, fn () => DB::scalar("select app.has_organization_role(?, '{doctor}')", [$doctor->organization]));
        $this->assertTrue($has());

        $this->owner()->table('users')->where('id', $doctor->id)->update(['password' => null]);

        $this->assertFalse($has());
    }

    /** @return array<string, \Closure(string): array<string, string>> makes a row for the institution, and tells which are its rows */
    private function fixtures(): array
    {
        $own = fn (string $organization) => ['organization_id' => $organization];

        return [
            'organizations' => fn (string $organization) => ['id' => $organization],
            'institution_contracts' => $own,
            'commission_rates' => fn (string $organization) => ['contract_id' => $this->owner()->table('institution_contracts')->where($own($organization))->value('id')],
            'staff_memberships' => $own,
            'branches' => function (string $organization) use ($own) {
                $this->owner()->table('branches')->insert($own($organization) + ['name' => 'فرع الاختبار']);

                return $own($organization);
            },
            'audit_logs' => function (string $organization) use ($own) {
                Actor::run(null, $organization, fn () => DB::table('audit_logs')->insert(['action' => 'probe_action', 'outcome' => 'allowed', 'request_id' => (string) Str::uuid7()]));

                return $own($organization);
            },
            'consent_requests' => $request = function (string $organization) use ($own) {
                $doctor = Actors::member($organization, 'doctor');
                Actor::run($doctor, $organization, fn () => DB::select('select * from app.request_consent(?, ?)', [FileNumber::generate(), str_repeat('a', 64)]));

                return $own($organization);
            },
            'consents' => function (string $organization) use ($own, $request) {
                $request($organization);
                $patient = Actors::patient()->id;
                $patient = Actor::run($patient, null, fn () => DB::table('patients')->value('id'));
                $this->owner()->insert('insert into consents (request_id, patient_id, membership_id, doctor_user_id, organization_id, granted_at, expires_at)
                    select id, ?, membership_id, doctor_user_id, organization_id, now(), now() + interval \'24 hours\' from consent_requests where organization_id = ? and id not in (select request_id from consents) limit 1', [$patient, $organization]);

                return $own($organization);
            },
            'security_alerts' => function (string $organization) use ($own) {
                $this->owner()->table('security_alerts')->insert($own($organization) + ['kind' => 'many_patients', 'actor_user_id' => Actors::member($organization, 'doctor'), 'window_start' => now(), 'last_at' => now(), 'count' => 31]);

                return $own($organization);
            },
            // Written by a doctor there, to whom alone the patient gave a consent.
            'allergies' => function (string $organization) use ($own) {
                [$doctor, $patient] = [Actors::doctor($organization), Actors::patient()];
                $this->consent($doctor, $patient);
                $id = $this->patientId($patient);
                Actor::run($doctor->id, $organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGY_ADDED, fn () => $this->allergy($id, 'بنسلين')));

                return $own($organization);
            },
        ];
    }

    private function visible(?string $person, ?string $organization, string $table, array $where): int
    {
        try {
            return Actor::run($person, $organization, fn () => DB::table($table)->where($where)->count());
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->getCode());

            return 0; // Closed to the application altogether.
        }
    }

    /** Not a member, unknown and suspended are one answer. */
    public function test_foreign_organization_header_is_404(): void
    {
        [$a, $b, $suspended] = [Actors::organization(), Actors::organization(), Actors::organization()];
        $doctor = Actors::doctor($a);
        Actors::member($suspended, 'doctor', $doctor->id);
        $this->suspend($suspended);

        $bodies = [];
        foreach ([$b, (string) Str::uuid7(), $suspended] as $id) {
            $bodies[] = $this->as($doctor->in($id))->getJson(self::URL)->assertStatus(404)->getContent();
        }

        $this->assertCount(1, array_unique($bodies));
        $this->as($doctor->in(strtoupper($a)))->getJson(self::URL)->assertOk()->assertJsonPath('id', $a);
    }

    public function test_an_organization_must_be_named_and_well_formed(): void
    {
        $doctor = Actors::doctor();

        foreach ([null, '', 'x', "$doctor->organization, $doctor->organization", "$doctor->organization'"] as $header) {
            $this->as($doctor->in($header))->getJson(self::URL)->assertStatus(422)->assertJsonPath('error.code', 'organization_required');
        }
        $this->assertSame([], $this->audit('organization%'));
    }

    public function test_the_other_routes_ignore_the_header(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];

        foreach ([$b, 'x'] as $header) {
            $this->as(Actors::doctor($a)->in($header))->getJson(self::MINE)->assertOk()->assertJsonPath('organizations.0.id', $a);
            $this->as(Actors::administrator()->in($header))->getJson('/api/v1/admin/organizations')->assertOk()->assertJsonCount(2, 'organizations');
            $this->as(Actors::patient()->in($header))->getJson('/api/v1/me')->assertOk();
        }
    }

    /** Deny by default: without this middleware nobody has checked the header. */
    public function test_every_organization_route_names_its_roles_and_runs_after_the_actor(): void
    {
        $roles = [];
        foreach (Route::getRoutes() as $route) {
            $middleware = Route::gatherRouteMiddleware($route);
            $check = collect($middleware)->search(fn ($class) => is_string($class) && str_starts_with($class, RequireOrganizationRole::class));
            $isOrganization = preg_match('#^api/v1/organization(/|$)#', $route->uri()) === 1;
            $this->assertSame($isOrganization, $check !== false, $route->uri());

            if ($isOrganization) {
                $this->assertSame(['staff'], $route->getAction('accounts'));
                $this->assertGreaterThan(array_search('App\Modules\Shared\Http\BindActor', $middleware), $check);
                $this->assertLessThan(array_search('Illuminate\Routing\Middleware\SubstituteBindings', $middleware), $check);
                $roles[$route->methods()[0].' '.substr($route->uri(), 20)] = explode(':', $middleware[$check])[1] ?? '';
            }
        }

        $this->assertSame([
            'GET ' => 'manager,reception,doctor,laboratory,pharmacist',
            'GET contracts' => 'manager',
            'POST branches' => 'manager',
            'PATCH branches/{branch}' => 'manager',
            'GET staff' => 'manager',
            'POST staff' => 'manager',
            'PATCH staff/{membership}' => 'manager',
            'DELETE staff/{membership}' => 'manager',
            'POST staff/{membership}/invitation' => 'manager',
            'POST consent-requests' => 'doctor',
            'GET consent-requests' => 'doctor',
            'GET consent-requests/{consentRequest}' => 'doctor',
            'GET patients/{patient}/allergies' => 'doctor',
            'POST patients/{patient}/allergies' => 'doctor',
            'POST patients/{patient}/allergies/none-known' => 'doctor',
            'DELETE patients/{patient}/allergies/{allergy}' => 'doctor',
        ], $roles);
    }

    public function test_a_route_that_names_no_role_is_closed(): void
    {
        Route::group(['accounts' => ['staff']], fn () => Route::middleware(['api', 'organization-role'])->get('/api/v1/_closed', fn () => 'open'));

        $this->as(Actors::manager())->getJson('/api/v1/_closed')->assertStatus(404);
    }

    public function test_a_role_must_fit_the_route(): void
    {
        $organization = Actors::organization();

        foreach (['reception', 'doctor', 'laboratory', 'pharmacist'] as $role) {
            $someone = Actors::{$role}($organization);
            $this->as($someone)->getJson(self::URL)->assertOk();
            foreach (['staff', 'contracts'] as $path) {
                $this->as($someone)->getJson(self::URL."/$path")->assertStatus(404);
            }
            $this->as($someone)->postJson(self::URL.'/staff', ['phone' => '0920000099', 'full_name' => 'اسم تجربة', 'role' => 'doctor'])->assertStatus(404);
            $this->as($someone)->postJson(self::URL.'/branches', ['name' => 'فرع'])->assertStatus(404);
        }
        // Platform roles are none in an institution.
        $this->as(Actors::administrator()->in($organization))->getJson(self::URL)->assertStatus(404);
    }

    public function test_removed_staff_loses_access_on_next_request(): void
    {
        $doctor = Actors::doctor();
        $manager = Actors::manager($doctor->organization);
        $elsewhere = Actors::organization();
        Actors::member($elsewhere, 'doctor', $doctor->id);
        $this->as($doctor)->getJson(self::URL)->assertOk();
        $membership = $this->owner()->table('staff_memberships')->where('organization_id', $doctor->organization)->where('user_id', $doctor->id)->value('id');

        $this->as($manager)->deleteJson(self::URL."/staff/$membership")->assertNoContent();

        $this->as($doctor)->getJson(self::URL)->assertStatus(404);
        $this->as($doctor->in($elsewhere))->getJson(self::URL)->assertOk();
        $this->as($doctor)->getJson(self::MINE)->assertOk()->assertJsonCount(1, 'organizations');
        // Nor by SQL, although the setting still names the institution.
        $this->assertSame(0, Actor::run($doctor->id, $doctor->organization, fn () => DB::table('organizations')->count()));
    }

    public function test_suspended_organization_blocks_all_its_staff(): void
    {
        $organization = Actors::organization();
        $people = array_map(fn (string $role) => Actors::{$role}($organization), self::ROLES);
        $administrator = Actors::administrator();

        $this->as($administrator)->postJson("/api/v1/admin/organizations/$organization/suspend", ['reason' => 'contract_breach'])->assertNoContent();

        foreach ($people as $person) {
            $this->as($person)->getJson(self::URL)->assertStatus(404);
            $this->assertSame([0, 0, 0], Actor::run($person->id, $organization, fn () => array_map(fn (string $table) => DB::table($table)->count(), ['organizations', 'staff_memberships', 'institution_contracts'])));
            // Why, they learn here, but not the reason.
            $mine = $this->as($person)->getJson(self::MINE)->assertOk()->assertJsonPath('organizations.0.status', 'suspended')->json('organizations.0');
            $this->assertArrayNotHasKey('suspension_reason', $mine);
        }

        $this->as($administrator)->postJson("/api/v1/admin/organizations/$organization/reactivate")->assertNoContent();
        $this->as($people[1])->getJson(self::URL)->assertOk();
    }

    /** The records of its patients must stay within reach. New services with a price stop elsewhere. */
    public function test_the_end_of_a_contract_does_not_shut_the_staff_out(): void
    {
        $manager = Actors::manager($organization = Actors::organization(contract: ['ends_on' => '2026-03-01']));

        $this->assertFalse(Actor::run($manager->id, $organization, fn () => DB::scalar('select app.organization_has_contract(?, ?)', [$organization, Contract::day()])));
        $this->as($manager)->getJson(self::URL)->assertOk();
        $this->as(Actors::doctor($organization))->getJson(self::URL)->assertOk();
    }

    public function test_doctor_in_two_organizations_acts_in_one_at_a_time(): void
    {
        [$a, $b] = [Actors::organization(name: 'مؤسسة أ'), Actors::organization(name: 'مؤسسة ب')];
        $doctor = Actors::doctor($a);
        Actors::member($b, 'reception', $doctor->id);

        foreach ([[$a, 'مؤسسة أ'], [$b, 'مؤسسة ب'], [$a, 'مؤسسة أ']] as [$id, $name]) {
            $this->as($doctor->in($id))->getJson(self::URL)->assertOk()->assertJsonPath('name', $name);
            $this->assertSame([[$name], [$id]], Actor::run($doctor->id, $id, fn () => [DB::table('organizations')->pluck('name')->all(), DB::table('staff_memberships')->distinct()->pluck('organization_id')->all()]));
        }
        // The role of one is none in the other.
        $has = fn (string $organization, string $role) => Actor::run($doctor->id, $a, fn () => DB::scalar('select app.has_organization_role(?, ?)', [$organization, "{{$role}}"]));
        $this->assertSame([true, false, false, true], [$has($a, 'doctor'), $has($a, 'reception'), $has($b, 'doctor'), $has($b, 'reception')]);
        $this->assertSame(0, Actor::run($doctor->id, null, fn () => DB::table('organizations')->count()));

        $this->as($doctor)->getJson(self::MINE)->assertOk()->assertExactJson(['organizations' => [
            ['id' => $a, 'name' => 'مؤسسة أ', 'type' => 'hospital', 'city' => 'مدينة المثال', 'status' => 'active', 'full_name' => 'موظف الاختبار', 'roles' => [['role' => 'doctor', 'branch_id' => null]]],
            ['id' => $b, 'name' => 'مؤسسة ب', 'type' => 'hospital', 'city' => 'مدينة المثال', 'status' => 'active', 'full_name' => 'موظف الاختبار', 'roles' => [['role' => 'reception', 'branch_id' => null]]],
        ]]);
    }

    public function test_manager_reads_own_rates_only(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        [$manager, $administrator] = [Actors::manager($a), Actors::administrator()];
        $replace = fn (int $rate, ?string $corrects) => $this->as($administrator)->postJson("/api/v1/admin/organizations/$a/contracts", [
            'contract' => ['reference' => 'T-2', 'signed_on' => '2026-01-10', 'starts_on' => Contract::day(now()->addDays(9))], 'rates' => ['consultation' => $rate], 'corrects' => $corrects,
        ])->assertStatus(201)->json('contracts.0.id');
        $new = $replace(666, $replace(555, null)); // The first is void now, and no concern of the manager.
        $rate = fn (SignedIn $person, string $organization) => Actor::run($person->id, $a, fn () => Contract::rateFor($organization, 'consultation', now()));

        $shown = $this->as($manager)->getJson(self::URL.'/contracts')->assertOk()->json('contracts');

        $this->assertSame([['id' => $new, 'reference' => 'T-2', 'signed_on' => '2026-01-10', 'starts_on' => Contract::day(now()->addDays(9)), 'ends_on' => null, 'rates' => ['consultation' => 666]], [321]], [$shown[0], array_column(array_column([$shown[1]], 'rates'), 'consultation')]);
        $this->assertCount(2, $shown);
        $this->assertSame([2, 2], Actor::run($manager->id, $a, fn () => [DB::table('institution_contracts')->count(), DB::table('commission_rates')->count()]));
        $this->assertSame([321, null], [$rate($manager, $a), $rate($manager, $b)]);
        // Nobody else in the institution.
        foreach (array_slice(self::ROLES, 1) as $role) {
            $person = Actors::{$role}($a);
            $this->assertNull($rate($person, $a));
            $this->assertSame([0, 0], Actor::run($person->id, $a, fn () => [DB::table('institution_contracts')->count(), DB::table('commission_rates')->count()]));
        }
    }

    public function test_an_administrator_who_works_in_an_institution_sees_only_that_one_there(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $administrator = Actors::administrator();
        Actors::member($a, 'doctor', $administrator->id);

        $this->assertSame([[$a], 2], [
            Actor::run($administrator->id, $a, fn () => DB::table('organizations')->pluck('id')->all()),
            Actor::run($administrator->id, null, fn () => DB::table('organizations')->count()),
        ]);
        $this->assertSame(0, Actor::run($administrator->id, $a, fn () => DB::table('institution_contracts')->count()));
    }

    public function test_the_actor_of_a_request_is_in_the_audit_with_the_institution(): void
    {
        $manager = Actors::manager();
        $this->as($manager)->postJson(self::URL.'/branches', ['name' => 'فرع أول'])->assertStatus(201);

        $this->assertSame([[$manager->id, $manager->organization]], $this->owner()->table('audit_logs')->where('action', 'branch_created')->get()->map(fn ($e) => [$e->actor_user_id, $e->organization_id])->all());
    }

    /** Whoever tries is in the audit, once in a while and not with every request. */
    public function test_a_refused_institution_is_audited_without_a_flood(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $doctor = Actors::doctor($a);

        foreach (range(1, 3) as $i) {
            $this->as($doctor->in($b))->getJson(self::URL)->assertStatus(404);
            $this->as($doctor)->getJson(self::URL.'/staff')->assertStatus(404);
        }

        // Of the institution where they do not work they are no actor.
        $entries = $this->owner()->table('audit_logs')->where('action', 'organization_access_refused')->orderBy('id')->get()->map(fn ($e) => [$e->outcome, $e->reason, $e->actor_user_id, $e->organization_id, $e->subject_type, $e->subject_id])->all();
        $this->assertSame([
            ['denied', 'not_staff_here', $doctor->id, null, 'organization', $b],
            ['denied', 'organization_role_missing', $doctor->id, $a, 'organization', $a],
        ], $entries);

        foreach (range(1, 30) as $i) {
            $this->as($doctor->in((string) Str::uuid7()))->getJson(self::URL)->assertStatus(404);
        }
        $this->assertCount(20, $this->audit('organization_access_refused'));
    }

    /** The same connection serves one request and job after another, each in another institution or in none. */
    public function test_no_institution_leaks_between_requests_and_jobs(): void
    {
        $names = ['مؤسسة أ', 'مؤسسة ب', 'مؤسسة ج'];
        $ids = array_map(fn (string $name) => Actors::organization(name: $name), $names);
        $doctor = Actors::doctor($ids[0]);
        Actors::member($ids[1], 'doctor', $doctor->id); // And not in the third.
        $now = fn () => DB::selectOne("select coalesce(current_setting('app.organization_id', true), '') as o, coalesce(current_setting('app.user_id', true), '') as u, pg_backend_pid() as pid");

        $results = $this->parallel(array_map(fn (int $start) => function () use ($start, $ids, $names, $doctor, $now) {
            $wrong = $pids = [];
            foreach (range(1, 24) as $i) {
                $n = ($start + $i) % 3;
                $response = $this->as($doctor->in($ids[$n]))->getJson(self::URL);
                $right = $n === 2 ? $response->status() === 404 : $response->json('name') === $names[$n];
                $job = Actor::run($doctor->id, null, fn () => DB::table('organizations')->count() + DB::table('staff_memberships')->count());
                $list = count($this->as($doctor->in($ids[$n]))->getJson(self::MINE)->json('organizations'));
                $left = $now();
                $pids[$left->pid] = true;
                if (! $right || $job !== 0 || $list !== 2 || $left->o !== '' || $left->u !== '') {
                    $wrong[] = [$i, $response->status(), $job, $list, $left];
                }
            }

            return [$wrong, count($pids)];
        }, [0, 1, 2, 3]));

        $this->assertSame(array_fill(0, 4, [[], 1]), $results);
    }

    private function suspend(string $organization): void
    {
        $this->owner()->table('organizations')->where('id', $organization)->update(['status' => 'suspended', 'suspension_reason' => 'contract_breach']);
    }
}
