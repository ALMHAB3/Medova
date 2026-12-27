<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsData;
use Tests\Support\InstitutionTables;
use Tests\TestCase;

/** Rules for everything that the migrations have made or will make. */
class CatalogTest extends TestCase
{
    use CommitsData, InstitutionTables;

    /** The condition by which a patient reaches the own rows, as PostgreSQL prints it. */
    private const OWN = '.patient_id) AND (p.user_id = ( SELECT current_user_id() AS current_user_id))';

    public function test_every_table_forces_row_security_unless_it_is_listed_here(): void
    {
        $open = $this->owner()->select(<<<'SQL'
            select relname from pg_class
            where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and not (relrowsecurity and relforcerowsecurity)
            order by 1
            SQL);

        $this->assertSame([
            'migrations', // Laravel's own list, closed to the application.
            'personal_access_tokens', // Read before anyone is the actor, because it says who that is. Holds hashes only.
        ], array_column($open, 'relname'));
        $this->assertFalse($this->owner()->scalar("select has_table_privilege('medova_app', 'app.migrations', 'select, insert, update, delete')"));
    }

    public function test_every_definer_function_pins_search_path_and_is_not_public(): void
    {
        $functions = $this->owner()->select(<<<'SQL'
            select proname, proconfig::text as config,
                exists (select from aclexplode(coalesce(proacl, acldefault('f', proowner))) where grantee = 0) as public
            from pg_proc where pronamespace = 'app'::regnamespace and prosecdef
            SQL);

        $this->assertGreaterThan(10, count($functions));
        foreach ($functions as $function) {
            $this->assertSame('{"search_path=pg_catalog, app, pg_temp"}', $function->config, $function->proname);
            $this->assertFalse($function->public, $function->proname);
        }
    }

    /** The setting that names an institution grants nothing by itself, for reading or for writing. */
    public function test_every_table_with_organization_id_forces_rls(): void
    {
        $this->assertContains('staff_memberships', $this->institutionTables());
        $this->assertSame([], $this->faults());
    }

    /** The rules above are worth something only if they find what breaks them. */
    #[DataProvider('badChanges')]
    public function test_a_change_that_opens_an_institution_is_found(string $sql, string $fault): void
    {
        $table = 'create table app.bad (id uuid primary key default uuidv7(), organization_id uuid not null references app.organizations (id));
            alter table app.bad enable row level security; alter table app.bad force row level security;';
        $owner = $this->owner();
        $owner->beginTransaction();

        try {
            $owner->unprepared($table);
            $this->assertSame([], $this->faults());
            $owner->unprepared($sql);
            $this->assertSame([$fault], $this->faults());
        } finally {
            $owner->rollBack();
        }
    }

    /** @return array<string, array{string, string}> */
    public static function badChanges(): array
    {
        $own = 'organization_id = (select app.current_organization_id())';
        $role = "(select app.has_organization_role(app.current_organization_id(), '{manager}'))";
        $policy = fn (string $rule) => "create policy bad_policy on app.bad $rule";

        return [
            'insert with check (true)' => [$policy('for insert to medova_app with check (true)'), 'bad.bad_policy: with_check'],
            'insert with the role only' => [$policy("for insert to medova_app with check ($role)"), 'bad.bad_policy: with_check'],
            'insert with the institution only' => [$policy("for insert to medova_app with check ($own)"), 'bad.bad_policy: with_check'],
            'insert with either' => [$policy("for insert to medova_app with check ($own or $role)"), 'bad.bad_policy: with_check'],
            'update of anything' => [$policy("for update to medova_app using (true) with check ($own and $role)"), 'bad.bad_policy: qual'],
            'update into anything' => [$policy("for update to medova_app using ($own and $role) with check (true)"), 'bad.bad_policy: with_check'],
            'everything, for everyone' => [$policy("using ($own and $role) with check ($role)"), 'bad.bad_policy: with_check'],
            'delete' => [$policy("for delete to medova_app using ($own)"), 'bad.bad_policy: qual'],
            'select' => [$policy("for select to medova_app using ($own)"), 'bad.bad_policy: qual'],
            'view' => ['create view app.bad_view as select * from app.staff_memberships', 'bad_view: reads as its owner'],
            'view that says so' => ['create view app.bad_view with (security_invoker = false) as select * from app.staff_memberships', 'bad_view: reads as its owner'],
            'materialized view' => ['create materialized view app.bad_view as select * from app.staff_memberships', 'bad_view: reads as its owner'],
            'child without a foreign key' => ['create table app.bad_child (id uuid primary key, bad_id uuid not null);
                alter table app.bad_child enable row level security; alter table app.bad_child force row level security', 'bad_child.bad_id: no foreign key'],
            'not forced' => ['alter table app.bad no force row level security', 'bad: row security not forced'],
        ];
    }

    /**
     * Row security of what belongs to a patient lets in the patient and whoever may open the record, and no role by itself:
     * no manager, reception, laboratory, pharmacist, administrator, support or finance.
     */
    public function test_every_table_of_patients_is_open_only_to_the_patient_and_through_the_record(): void
    {
        $this->assertSame([], $this->patientFaults());

        $bad = [
            "(select app.has_organization_role(app.current_organization_id(), '{doctor}'))",
            "(select app.has_platform_role('administrator'))",
            "app.may_open_record(patient_id, 'allergies') or (select app.has_platform_role('support'))",
            'true',
        ];
        foreach ($bad as $rule) {
            $this->owner()->beginTransaction();

            try {
                $this->owner()->unprepared("create policy bad_policy on app.allergies for select to medova_app using ($rule)");
                $this->assertSame(['allergies.bad_policy'], $this->patientFaults());
            } finally {
                $this->owner()->rollBack();
            }
        }
        $this->owner()->beginTransaction();

        try {
            $this->owner()->unprepared('create table app.bad (id uuid primary key, patient_id uuid references app.patients (id)); alter table app.bad enable row level security');
            $this->assertSame(['bad: row security not forced'], $this->patientFaults());
        } finally {
            $this->owner()->rollBack();
        }
    }

    /** @return list<string> */
    private function patientFaults(): array
    {
        $others = ['audit_logs_insert']; // Insert only, for everyone who acts. Nobody reads the audit but its owner.
        $faults = [];
        $tables = $this->owner()->select(<<<'SQL'
            select relname, relrowsecurity and relforcerowsecurity as forced from pg_class join pg_attribute on attrelid = pg_class.oid
            where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and attname = 'patient_id' and not attisdropped order by 1
            SQL);
        $this->assertContains('allergies', array_column($tables, 'relname'));

        foreach ($tables as $table) {
            if (! $table->forced) {
                $faults[] = "$table->relname: row security not forced";
            }
            foreach ($this->owner()->select("select * from pg_policies where schemaname = 'app' and tablename = ? and roles && '{medova_app,public}' order by policyname", [$table->relname]) as $policy) {
                foreach (array_filter([$policy->qual, $policy->with_check]) as $rule) {
                    $right = ! str_contains($rule, ' OR ') && (str_contains($rule, self::OWN) || preg_match('/(?<!NOT )may_open_record\(patient_id, /', $rule) === 1);
                    if (! $right && ! in_array($policy->policyname, $others, true)) {
                        $faults[] = "$table->relname.$policy->policyname";
                    }
                }
            }
        }

        return $faults;
    }

    public function test_rules_that_are_right_are_not_faults(): void
    {
        $this->owner()->beginTransaction();

        try {
            $this->owner()->unprepared(<<<'SQL'
                create table app.good (id uuid primary key default uuidv7(), organization_id uuid not null references app.organizations (id));
                alter table app.good enable row level security;
                alter table app.good force row level security;
                create policy good_policy on app.good to medova_app using (organization_id = app.current_organization_id() and app.has_organization_role(app.current_organization_id(), '{doctor}'));
                create view app.good_view with (security_invoker = true) as select * from app.good;
                SQL);
            $this->assertSame([], $this->faults());
        } finally {
            $this->owner()->rollBack();
        }
    }

    /**
     * What the catalog can say about the wall between institutions. Whether a rule that looks right also works is for
     * IsolationTest.
     *
     * @return list<string>
     */
    private function faults(): array
    {
        // Policies that do not name the institution and a role in it, what each clause says instead, and why that is right.
        $others = [
            'organizations_administrator' => 'has_platform_role(', // Medova itself. False while an institution is chosen.
            'institution_contracts_administrator' => 'has_platform_role(',
            'commission_rates_administrator' => 'has_platform_role(',
            'staff_memberships_administrator' => 'has_platform_role(',
            'organizations_finance' => 'has_platform_role(',
            'institution_contracts_finance' => 'has_platform_role(',
            'commission_rates_finance' => 'has_platform_role(',
            'staff_memberships_finance' => 'has_platform_role(',
            'allergies_patient' => self::OWN, // The patient, in whichever institution it was written.
            'allergies_patient_insert' => self::OWN,
            'allergies_patient_withdraw' => self::OWN,
            'allergies_doctor' => 'may_open_record(', // The consent opens what every institution wrote.
            'allergies_doctor_withdraw' => 'may_open_record(',
            'audit_logs_insert' => 'true', // Insert only, and the stamp trigger writes who and where.
        ];
        // Ids without a foreign key, because the entry must outlive whatever it describes.
        $unbound = ['audit_logs.actor_user_id', 'audit_logs.organization_id', 'audit_logs.patient_id', 'audit_logs.subject_id', 'audit_logs.request_id'];
        $faults = [];
        $tables = $this->institutionTables();
        $list = '{'.implode(',', $tables).'}';

        foreach ($this->owner()->select("select relname from pg_class where relnamespace = 'app'::regnamespace and relname = any (?) and not (relrowsecurity and relforcerowsecurity) order by 1", [$list]) as $table) {
            $faults[] = "$table->relname: row security not forced";
        }

        $policies = $this->owner()->select("select * from pg_policies where schemaname = 'app' and tablename = any (?) and roles && '{medova_app,public}' order by policyname", [$list]);
        foreach ($policies as $policy) {
            $clauses = match ($policy->cmd) {
                'INSERT' => ['with_check'],
                'SELECT', 'DELETE' => ['qual'],
                'UPDATE', 'ALL' => ['qual', 'with_check'],
            };
            foreach ($clauses as $clause) {
                $rule = $policy->$clause ?? $policy->qual; // Without a check of its own, a new row must fit the first clause.
                $other = $others[$policy->policyname] ?? null;
                if ($other !== null ? ! str_contains($rule, $other) : ! $this->namesInstitutionAndRole($rule, $policy->tablename)) {
                    $faults[] = "$policy->tablename.$policy->policyname: $clause";
                }
            }
        }

        // Such a view runs as medova_owner, whom every table lets read everything.
        foreach ($this->owner()->select("select relname from pg_class where relnamespace = 'app'::regnamespace and (relkind = 'm' or (relkind = 'v'
            and not coalesce((select option_value::boolean from pg_options_to_table(reloptions) where option_name = 'security_invoker'), false))) order by 1") as $view) {
            $faults[] = "$view->relname: reads as its owner";
        }

        // Without a foreign key nothing says that a child belongs to an institution, and the rules above would pass it by.
        foreach ($this->owner()->select(<<<'SQL'
            select relname || '.' || attname as name from pg_attribute join pg_class on pg_class.oid = attrelid
            where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and atttypid = 'uuid'::regtype and attnum > 0 and not attisdropped and attname <> 'id'
                and not exists (select from pg_constraint where contype = 'f' and conrelid = attrelid and attnum = any (conkey))
            order by 1
            SQL) as $column) {
            if (! in_array($column->name, $unbound, true)) {
                $faults[] = "$column->name: no foreign key";
            }
        }

        return $faults;
    }

    private function namesInstitutionAndRole(string $rule, string $table): bool
    {
        $column = $table === 'organizations' ? 'id' : 'organization_id';

        return preg_match("/[( .]$column = (?:\( SELECT )?(?:app\.)?current_organization_id\(\)/", $rule) === 1
            && preg_match('/(?<!NOT )(?:app\.)?has_organization_role\((?:app\.)?current_organization_id\(\), /', $rule) === 1
            && ! str_contains($rule, ' OR ');
    }
}
