<?php

namespace Tests\Feature;

use App\Modules\Records\RecordAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsData;
use Tests\Support\InstitutionTables;
use Tests\TestCase;

/** Rules for everything that the migrations have made or will make. */
class CatalogTest extends TestCase
{
    use CommitsData, InstitutionTables;

    /** Tables that name a patient and hold nothing medical, and why the rule for medical tables is not theirs. */
    private const NOT_MEDICAL = [
        'patients', // Who someone is, not how they are. The patient sees the own row, and nobody else any.
        'consent_requests', // Closed to the application (ConsentTest).
        'consents',
        'audit_logs', // Insert only.
    ];

    /** All functions that name a medical table. */
    private const MEDICAL_FUNCTIONS = [
        'allergies_of(uuid)' => 'asks first',
        'add_allergy(uuid,text,text,text)' => 'asks first',
        'withdraw_allergy(uuid,uuid)' => 'asks first',
        'stamp_allergy()' => 'without asking', // Triggers, for a row that one of the above has written.
        'settle_allergies()' => 'without asking',
        'may_open_record(uuid,text)' => 'without asking', // Names the part, not the table.
    ];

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

    /** The application reaches a medical table only through functions that ask first whether that record is open. */
    public function test_medical_tables_are_closed_but_for_functions_that_ask_whether_the_record_is_open(): void
    {
        $this->assertSame(['allergies'], $this->medicalTables());
        $this->assertSame([], $this->medicalFaults());

        foreach (array_keys(self::MEDICAL_FUNCTIONS) as $name) {
            $this->assertNotNull($this->owner()->scalar('select to_regprocedure(?)', [$name]), $name);
        }
    }

    /** @param  list<string>  $faults */
    #[DataProvider('badMedicalChanges')]
    public function test_a_change_that_opens_a_medical_table_is_found(string $sql, array $faults): void
    {
        $this->owner()->beginTransaction();

        try {
            $this->owner()->unprepared($sql);
            $this->assertSame($faults, $this->medicalFaults());
        } finally {
            $this->owner()->rollBack();
        }
    }

    /** @return array<string, array{string, list<string>}> */
    public static function badMedicalChanges(): array
    {
        $right = "app.record_row(patient_id, 'allergies')";
        $table = fn (string $name, string $columns, string $rule) => "create table app.$name (id uuid primary key default uuidv7(), $columns);
            alter table app.$name enable row level security; alter table app.$name force row level security;
            create policy {$name}_record on app.$name to current_user using ($rule) with check ($rule);";
        $policy = fn (string $rule, string $to = 'current_user') => ["create policy bad_policy on app.allergies for select to $to using ($rule)", ['allergies.bad_policy: not the rule']];
        $function = fn (string $head, string $body) => "create function app.bad(p_patient_id uuid) $head set search_path = pg_catalog, app, pg_temp as \$\$ $body \$\$; grant execute on function app.bad(uuid) to medova_app";
        $all = 'returns setof app.allergies language plpgsql security definer';

        return [
            'the opposite' => $policy("$right = false"),
            'an answer of either kind' => $policy("$right is not null"),
            'otherwise a role' => $policy("case when $right then true else app.has_platform_role('support') end"),
            'open when in doubt' => $policy("coalesce($right, true)"),
            'or a role' => $policy("$right or app.has_organization_role(app.current_organization_id(), '{doctor}')"),
            'everyone' => $policy('true'),
            'the right rule for the application' => $policy($right, 'medova_app'),
            'the right rule for the public' => $policy($right, 'public'),
            'an unknown part' => $policy("app.record_row(patient_id, 'basics')"),
            'another patient' => $policy("app.record_row(id, 'allergies')"),
            'reading' => ['grant select on app.allergies to medova_app', ['allergies: medova_app may SELECT']],
            'reading one column' => ['grant select (kind) on app.allergies to medova_app', ['allergies: medova_app may SELECT']],
            'changing one column' => ['grant update (withdrawn_at) on app.allergies to medova_app', ['allergies: medova_app may UPDATE']],
            'deleting, for the public' => ['grant delete on app.allergies to public', ['allergies: medova_app may DELETE']],
            'not forced' => ['alter table app.allergies no force row level security', ['allergies: row security not forced']],
            'child without the patient' => [$table('bad', 'allergy_id uuid not null references app.allergies (id)', 'true'), ['bad.bad_record: not the rule', 'bad: no patient_id that names a patient']],
            'grandchild' => [$table('good', 'patient_id uuid not null references app.patients (id)', $right).$table('bad', 'good_id uuid references app.good (id)', 'true'), ['bad.bad_record: not the rule', 'bad: no patient_id that names a patient']],
            'column with another name' => [$table('bad', 'patient uuid not null references app.patients (id)', 'app.record_row(patient, \'allergies\')'), ['bad.bad_record: not the rule', 'bad: no patient_id that names a patient']],
            'patient who may be missing' => [$table('bad', 'patient_id uuid references app.patients (id)', "app.record_row(patient_id, 'allergies')"), ['bad: no patient_id that names a patient']],
            'patient without a foreign key' => [$table('bad', 'patient_id uuid not null', "app.record_row(patient_id, 'allergies')"), ['bad: no patient_id that names a patient']],
            'function that does not ask' => [$function($all, 'begin return query select * from app.allergies where patient_id = p_patient_id; end'), ['bad(uuid): does not ask first']],
            'function that asks too late' => [$function($all, "begin return query select * from app.allergies; perform app.require_record(p_patient_id, 'allergies'); end"), ['bad(uuid): does not ask first']],
            'function that asks in a comment' => [$function($all, "begin -- perform app.require_record(p_patient_id, 'allergies');\n return query select * from app.allergies; end"), ['bad(uuid): does not ask first']],
            'function with another kind of answer' => [$function('returns bigint language sql security definer', 'select count(*) from allergies'), ['bad(uuid): does not ask first']],
            'function that calls such a function' => [$function('returns bigint language sql security definer', 'select count(*) from app.allergies_of(p_patient_id)'), []], // That one asks.
            'function that calls a reader without a grant' => ["create function app.hidden() returns bigint language sql security definer set search_path = pg_catalog, app, pg_temp as 'select count(*) from app.allergies';
                ".$function('returns bigint language sql security definer', 'select app.hidden()'), ['hidden(): does not ask first']],
            'function with a query in a text' => [$function('returns bigint language plpgsql security definer', "declare n bigint; begin execute 'select count(*) from allergies' into n; return n; end"),
                ['bad(uuid): puts a query together, so nobody can tell which tables it reads', 'bad(uuid): does not ask first']],
            'function with a query in pieces' => [$function('returns bigint language plpgsql security definer', "declare n bigint; begin execute 'select count(*) from aller' || 'gies' into n; return n; end"),
                ['bad(uuid): puts a query together, so nobody can tell which tables it reads']],
            'function that reads while it declares' => [$function('returns bigint language plpgsql security definer', "declare n bigint := (select count(*) from app.allergies); begin perform app.require_record(p_patient_id, 'allergies'); return n; end"), ['bad(uuid): does not ask first']],
            'function that asks but is new' => [$function($all, "begin perform app.require_record(p_patient_id, 'allergies'); return query select * from app.allergies; end"), ['bad(uuid): not on the list']],
            'another function of a listed name' => ["create function app.stamp_allergy(p_id uuid) returns bigint language sql as 'select count(*) from app.allergies'", ['stamp_allergy(uuid): does not ask first']],
        ];
    }

    /** @return list<string> every table that leads to a patient by foreign keys or names one, but for those above */
    private function medicalTables(): array
    {
        $names = array_column($this->owner()->select(<<<'SQL'
            with recursive own as (
                select 'app.patients'::regclass::oid as id
                union select attrelid from pg_attribute join pg_class on pg_class.oid = attrelid
                    where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and attname ~ 'patient' and atttypid = 'uuid'::regtype and not attisdropped
                union select conrelid from pg_constraint join own on confrelid = own.id where contype = 'f'
            ) select relname from own join pg_class on pg_class.oid = own.id order by 1
            SQL), 'relname');

        return array_values(array_diff($names, self::NOT_MEDICAL));
    }

    /** @return list<string> */
    private function medicalFaults(): array
    {
        $faults = [];
        $tables = $this->medicalTables();

        foreach ($tables as $table) {
            foreach ($this->owner()->select("select * from pg_policies where schemaname = 'app' and tablename = ? order by policyname", [$table]) as $policy) {
                // The whole of it, and not only that it has the right words somewhere.
                $isRule = fn (?string $rule) => $rule === null || (preg_match("/^record_row\(patient_id, '(\w+)'::text\)$/D", $rule, $part) === 1 && in_array($part[1], RecordAccess::ACTIONS, true));
                if ($policy->roles !== '{medova_owner}' || ! $isRule($policy->qual) || ! $isRule($policy->with_check)) {
                    $faults[] = "$table.$policy->policyname: not the rule";
                }
            }
            if (! $this->owner()->scalar('select relrowsecurity and relforcerowsecurity from pg_class where oid = ?::regclass', ["app.$table"])) {
                $faults[] = "$table: row security not forced";
            }
            if (! $this->owner()->scalar("select exists (select from pg_attribute join pg_constraint on conrelid = attrelid and conkey = array[attnum]
                where attrelid = ?::regclass and attname = 'patient_id' and attnotnull and contype = 'f' and confrelid = 'app.patients'::regclass)", ["app.$table"])) {
                $faults[] = "$table: no patient_id that names a patient";
            }
            foreach (['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'] as $right) {
                if ($this->owner()->scalar("select has_any_column_privilege('medova_app', ?, ?)", ["app.$table", $right])) {
                    $faults[] = "$table: medova_app may $right";
                }
            }
            foreach (['DELETE', 'TRUNCATE', 'TRIGGER'] as $right) {
                if ($this->owner()->scalar("select has_table_privilege('medova_app', ?, ?)", ["app.$table", $right])) {
                    $faults[] = "$table: medova_app may $right";
                }
            }
        }

        // Every function that names such a table, also one that only another function may call, and also inside a text.
        $names = '/\b('.implode('|', $tables).')\b/i';
        foreach ($this->owner()->select("select oid::regprocedure::text as name, pg_get_functiondef(oid) as definition from pg_proc
            where pronamespace = 'app'::regnamespace and prokind in ('f', 'p') order by 1") as $function) {
            $body = preg_replace('/--.*$/m', '', $function->definition);
            $may = self::MEDICAL_FUNCTIONS[$function->name] ?? null;

            if (preg_match('/\bexecute\b/i', $body) === 1) {
                $faults[] = "$function->name: puts a query together, so nobody can tell which tables it reads";
            }
            if (preg_match($names, $body) !== 1 || $may === 'without asking') {
                continue;
            }
            // Before anything else, also before what it declares.
            if (preg_match('/^[^;]*?\bas \$function\$\s*(?:declare\s+[^:=]*?;\s*)?begin\s+perform app\.require_record\(p_patient_id, \'\w+\'\);/is', $body) !== 1) {
                $faults[] = "$function->name: does not ask first";
            } elseif ($may === null) {
                $faults[] = "$function->name: not on the list";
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
            'security_alerts_administrator' => 'has_platform_role(', // An institution does not learn that it is watched.
            'audit_logs_insert' => 'true', // Insert only, and the stamp trigger writes who and where.
        ];
        // Ids without a foreign key, because the entry must outlive whatever it describes.
        $unbound = ['audit_logs.actor_user_id', 'audit_logs.organization_id', 'audit_logs.patient_id', 'audit_logs.subject_id', 'audit_logs.request_id',
            'audit_progress.entry_id', 'audit_progress.planned_entry_id', 'security_alerts.actor_user_id'];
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
