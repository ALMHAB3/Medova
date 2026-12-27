<?php

namespace Tests\Feature\Organizations;

use App\Modules\Shared\Actor;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\Support\AddsOrganizations;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

/** What the database refuses by itself, also to its owner. */
class OrganizationsSchemaTest extends TestCase
{
    use AddsOrganizations, CommitsData, RegistersPatients, SignsIn, SignsInStaff;

    /** Exact, so that a later grant must be stated here too. */
    public function test_the_application_has_exactly_these_rights(): void
    {
        $rights = $this->owner()->select(<<<'SQL'
            select c.relname || ' ' || a.privilege_type as p, string_agg(t.attname, ',' order by t.attnum) as columns
            from pg_class c left join pg_attribute t on t.attrelid = c.oid and t.attacl is not null,
                aclexplode(coalesce(t.attacl, c.relacl)) a
            where c.oid in ('app.organizations'::regclass, 'app.institution_contracts'::regclass, 'app.commission_rates'::regclass, 'app.staff_memberships'::regclass)
                and a.grantee in (0, 'medova_app'::regrole)
            group by 1 order by 1
            SQL);
        $this->assertSame([
            'commission_rates INSERT' => 'contract_id,service_type,rate_bps',
            'institution_contracts INSERT' => 'organization_id,reference,signed_on,starts_on,ends_on',
            'institution_contracts UPDATE' => 'ends_on',
            'organizations INSERT' => 'name,type,city',
            'organizations UPDATE' => 'status,suspension_reason',
            'staff_memberships INSERT' => 'organization_id,user_id,role',
            'staff_memberships UPDATE' => 'ended_at',
        ], array_column($rights, 'columns', 'p'));
        foreach (['organizations', 'institution_contracts', 'commission_rates', 'staff_memberships'] as $table) {
            $this->assertSame([true, false, false], array_map(fn (string $right) => $this->owner()->scalar("select has_table_privilege('medova_app', 'app.$table', ?)", [$right]), ['select', 'delete', 'truncate']));
        }
    }

    public function test_database_itself_refuses_organization_without_contract(): void
    {
        $this->assertRefusedAtCommit('23514', fn (Connection $db) => $this->organizationRow($db));
        $this->assertRefusedAtCommit('23514', function (Connection $db) {
            $this->contractRow($db, $id = $this->organizationRow($db));
            $this->managerRow($db, $id);
        });
        $this->assertRefusedAtCommit('23514', fn (Connection $db) => $this->rateRow($db, $this->contractRow($db, $this->organizationRow($db)))); // No manager.
        $this->assertSame(0, $this->owner()->table('organizations')->count());

        $this->complete();
        $this->assertSame(1, $this->owner()->table('organizations')->count());
    }

    /** The application gets the same refusal, and its connection stays usable. */
    public function test_the_application_cannot_save_an_organization_without_contract_either(): void
    {
        $admin = $this->staff(self::ADMIN, 'administrator');

        try {
            Actor::run($admin, null, fn () => $this->organizationRow(DB::connection()));
            $this->fail('It was saved.');
        } catch (PDOException $e) {
            $this->assertSame('23514', $e->getCode());
        }
        $this->assertSame(0, Actor::run($admin, null, fn () => DB::table('organizations')->count()));
    }

    public function test_a_later_contract_needs_a_rate_too(): void
    {
        $id = $this->complete(['ends_on' => '2026-03-01']);

        $this->assertRefusedAtCommit('23514', fn (Connection $db) => $this->contractRow($db, $id, ['reference' => 'T-2', 'starts_on' => '2026-03-02']));
    }

    public function test_overlapping_contracts_are_refused_by_database(): void
    {
        $id = $this->complete(['starts_on' => '2026-02-01', 'ends_on' => '2026-03-01']);
        $add = fn (string $from, ?string $to, string $reference) => $this->owner()->transaction(fn (Connection $db) => $this->rateRow($db, $this->contractRow($db, $id, ['starts_on' => $from, 'ends_on' => $to, 'reference' => $reference])));

        $this->assertState('23P01', fn () => $add('2026-03-01', null, 'T-2'));
        $this->assertState('23P01', fn () => $add('2026-01-01', '2026-02-01', 'T-2'));
        $this->assertState('23P01', fn () => $add('2026-01-01', null, 'T-2'));
        $this->assertState('23505', fn () => $add('2026-03-02', null, 'T-1'));
        $add('2026-03-02', null, 'T-2');
        $this->complete(['starts_on' => '2026-02-01']); // Another institution, the same days and reference.
    }

    public function test_contracts_and_rates_never_change(): void
    {
        $id = $this->complete();
        $contract = $this->owner()->table('institution_contracts')->value('id');

        foreach ([
            'update commission_rates set rate_bps = 5', 'delete from commission_rates', 'truncate commission_rates',
            'delete from institution_contracts', 'truncate institution_contracts cascade',
            "update institution_contracts set reference = 'x'", "update institution_contracts set starts_on = '2026-02-02'", "update institution_contracts set signed_on = '2026-01-01'",
        ] as $sql) {
            $this->assertState('42501', fn () => $this->owner()->statement($sql));
        }
        // A rate that is added later would change the contract as well.
        $this->assertState('42501', fn () => $this->rateRow($this->owner(), $contract, ['service_type' => 'pharmacy']));
        // An end needs a successor on the next day, and then stays.
        $this->assertState('23514', fn () => $this->owner()->table('institution_contracts')->update(['ends_on' => '2026-03-01']));
        $this->owner()->transaction(function (Connection $db) use ($id) {
            $db->table('institution_contracts')->update(['ends_on' => '2026-03-01']);
            $this->rateRow($db, $this->contractRow($db, $id, ['reference' => 'T-2', 'starts_on' => '2026-03-02']));
        });
        foreach ([null, '2026-03-02'] as $end) {
            $this->assertState('42501', fn () => $this->owner()->table('institution_contracts')->where('id', $contract)->update(['ends_on' => $end]));
        }
    }

    public function test_the_database_knows_the_bounds_and_the_services_of_each_type(): void
    {
        foreach ([0, -1, 10001] as $rate) {
            $this->assertState('23514', fn () => $this->complete(rate: ['rate_bps' => $rate]));
        }
        $this->assertState('23514', fn () => $this->complete(rate: ['service_type' => 'surgery']));
        $this->assertState('23514', fn () => $this->complete(type: 'pharmacy'));
        $this->assertState('23514', fn () => $this->complete(type: 'laboratory'));
        $this->complete(type: 'laboratory', rate: ['service_type' => 'laboratory']);
    }

    public function test_an_institution_always_has_one_manager_who_is_staff(): void
    {
        $id = $this->complete();

        $this->assertState('23514', fn () => $this->owner()->table('staff_memberships')->update(['ended_at' => now()]));
        $this->assertState('23514', fn () => $this->owner()->table('staff_memberships')->delete());
        $this->assertState('23505', fn () => $this->managerRow($this->owner(), $id));
        $this->patient();
        $this->assertState('23503', fn () => $this->owner()->table('staff_memberships')->insert(['organization_id' => $id, 'user_id' => $this->userId(), 'role' => 'doctor']));
    }

    public function test_only_administrators_write_and_only_they_and_finance_read(): void
    {
        $id = $this->complete();
        $people = [
            'administrator' => $this->staff(self::ADMIN, 'administrator'),
            'finance' => $this->staff('+218920000002', 'finance'),
            'support' => $this->staff('+218920000003', 'support'),
            'manager' => $this->owner()->table('staff_memberships')->value('user_id'),
            'nobody' => null,
        ];
        $tables = ['organizations', 'institution_contracts', 'commission_rates', 'staff_memberships'];

        foreach ($people as $who => $person) {
            $seen = Actor::run($person, null, fn () => array_map(fn (string $table) => DB::table($table)->count(), $tables));
            $this->assertSame(in_array($who, ['administrator', 'finance'], true) ? [1, 1, 1, 1] : [0, 0, 0, 0], $seen, $who);

            $changed = Actor::run($person, null, fn () => DB::table('organizations')->update(['status' => 'suspended', 'suspension_reason' => 'contract_breach']));
            $this->assertSame($who === 'administrator' ? 1 : 0, $changed, $who);

            if ($who !== 'administrator') {
                $this->assertState('42501', fn () => Actor::run($person, null, fn () => DB::insert("insert into organizations (name, type, city) values ('xx', 'clinic', 'xx')")));
                $this->assertState('42501', fn () => Actor::run($person, $id, fn () => DB::table('staff_memberships')->insert(['organization_id' => $id, 'user_id' => $people['support'], 'role' => 'manager'])));
            }
        }
    }

    public function test_the_database_tells_whether_a_contract_covers_a_day(): void
    {
        $id = $this->complete(['starts_on' => '2026-02-01', 'ends_on' => '2026-03-01']);
        $has = fn (string $id, string $day) => Actor::run(null, null, fn () => DB::scalar('select app.organization_has_contract(?, ?)', [$id, $day]));

        $this->assertSame([false, true, true, false], array_map(fn (string $day) => $has($id, $day), ['2026-01-31', '2026-02-01', '2026-03-01', '2026-03-02']));
        $this->assertFalse($has('01900000-0000-7000-8000-00000000000a', '2026-02-01'));
    }

    private function complete(array $contract = [], array $rate = [], string $type = 'hospital'): string
    {
        return $this->owner()->transaction(function (Connection $db) use ($contract, $rate, $type) {
            $id = $this->organizationRow($db, $type);
            $this->rateRow($db, $this->contractRow($db, $id, $contract), $rate);
            $this->managerRow($db, $id);

            return $id;
        });
    }

    private function organizationRow(Connection $db, string $type = 'hospital'): string
    {
        return $db->table('organizations')->insertGetId(['name' => 'عيادة تجربة', 'type' => $type, 'city' => 'مدينة المثال']);
    }

    private function contractRow(Connection $db, string $organization, array $change = []): string
    {
        return $db->table('institution_contracts')->insertGetId($change + $this->contract() + ['organization_id' => $organization]);
    }

    private function rateRow(Connection $db, string $contract, array $change = []): void
    {
        $db->table('commission_rates')->insert($change + ['contract_id' => $contract, 'service_type' => 'consultation', 'rate_bps' => 321]);
    }

    private function managerRow(Connection $db, string $organization): void
    {
        $id = $db->scalar('select uuidv7()');
        $db->table('users')->insert(['id' => $id, 'kind' => 'staff', 'phone' => sprintf('+2189%08d', random_int(0, 99_999_999))]);
        $db->table('staff_memberships')->insert(['organization_id' => $organization, 'user_id' => $id, 'role' => 'manager']);
    }

    /** Every statement succeeds, and only the end of the transaction does not. */
    private function assertRefusedAtCommit(string $state, \Closure $work): void
    {
        $finished = false;
        $this->assertState($state, function () use ($work, &$finished) {
            $this->owner()->transaction(function (Connection $db) use ($work, &$finished) {
                $work($db);
                $finished = true;
            });
        });
        $this->assertTrue($finished);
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
