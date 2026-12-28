<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DatabaseRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_role_cannot_bypass_security(): void
    {
        $r = DB::selectOne('select rolsuper, rolbypassrls, rolcreaterole, rolcreatedb from pg_roles where rolname = current_user');

        $this->assertSame([false, false, false, false], [$r->rolsuper, $r->rolbypassrls, $r->rolcreaterole, $r->rolcreatedb]);
        $this->assertSame('medova_app', DB::selectOne('select current_user as u')->u);
    }

    #[DataProvider('schemas')]
    public function test_application_role_cannot_create_a_table(string $schema): void
    {
        try {
            DB::statement("create table $schema.intruder (id int)");
            $this->fail('medova_app created a table.');
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->getCode());
        }
    }

    /** @return array<string, array{string}> */
    public static function schemas(): array
    {
        return ['app' => ['app'], 'public' => ['public'], 'temporary' => ['pg_temp']];
    }

    public function test_application_role_owns_nothing_and_can_create_in_no_schema(): void
    {
        $this->assertSame([], DB::select("select nspname from pg_namespace where has_schema_privilege(current_user, oid, 'CREATE')"));
        $this->assertSame([], DB::select("select objid from pg_shdepend where refclassid = 'pg_authid'::regclass and deptype = 'o' and refobjid = current_user::regrole"));
        $this->assertFalse(DB::selectOne("select has_database_privilege(current_user, current_database(), 'CREATE') as c")->c);
        $this->assertSame([], DB::select('select 1 from pg_auth_members where member = current_user::regrole'));
    }

    public function test_migrations_run_as_the_owner_without_options(): void
    {
        $table = DB::selectOne("select schemaname, tableowner, has_table_privilege('medova_app', 'app.migrations', 'SELECT') as readable from pg_tables where tablename = 'migrations'");

        $this->assertSame(['app', 'medova_owner', false], [$table->schemaname, $table->tableowner, $table->readable]);
        $this->assertSame('pgsql', DB::getDefaultConnection());
    }

    public function test_owner_is_not_a_superuser(): void
    {
        $r = DB::selectOne("select rolsuper, rolbypassrls, rolcreaterole, rolcreatedb from pg_roles where rolname = 'medova_owner'");

        $this->assertSame([false, false, false, false], [$r->rolsuper, $r->rolbypassrls, $r->rolcreaterole, $r->rolcreatedb]);
    }

    public function test_new_functions_are_not_executable_by_the_application(): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->beginTransaction();

        try {
            $owner->statement('create function app.probe() returns int language sql as $$ select 1 $$');
            $this->assertFalse($owner->selectOne("select has_function_privilege('medova_app', 'app.probe()', 'EXECUTE') as x")->x);
        } finally {
            $owner->rollBack();
        }
    }

    /** It reads the audit through its functions and nothing else, and the application has none of them. */
    public function test_the_audit_role_has_only_its_functions(): void
    {
        $audit = DB::connection('pgsql_audit');
        $r = $audit->selectOne('select current_user as name, rolsuper, rolbypassrls, rolcreaterole, rolcreatedb from pg_roles where rolname = current_user');
        $this->assertSame(['medova_audit', false, false, false, false], array_values((array) $r));
        $this->assertSame([], $audit->select("select nspname from pg_namespace where has_schema_privilege(current_user, oid, 'CREATE')"));
        $this->assertSame([], $audit->select('select 1 from pg_auth_members where member = current_user::regrole or roleid = current_user::regrole'));
        $this->assertSame([], $audit->select("select relname from pg_class where relnamespace = 'app'::regnamespace and relkind in ('r', 'v', 'm', 'p', 'S')
            and (has_table_privilege(current_user, oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER') or has_any_column_privilege(current_user, oid, 'SELECT, INSERT, UPDATE, REFERENCES'))"));

        $functions = $audit->select("select proname, has_function_privilege('medova_app', oid, 'EXECUTE') as application from pg_proc where pronamespace = 'app'::regnamespace and has_function_privilege(current_user, oid, 'EXECUTE') order by 1");
        $this->assertSame(['administrators_to_tell', 'administrators_were_told', 'audit_entries', 'audit_export_progress', 'confirm_audit_export', 'flag_unusual_access', 'plan_audit_export'], array_column($functions, 'proname'));
        $this->assertSame([], array_filter($functions, fn ($function) => $function->application));
        // This one is for the others only.
        $this->assertFalse($audit->scalar("select has_function_privilege('medova_app', 'app.next_audit_entries(xid8, uuid, integer)', 'EXECUTE')"));
    }

    public function test_application_role_cannot_create_large_objects(): void
    {
        foreach (['lo_create(0)', 'lo_creat(-1)', "lo_from_bytea(0, 'x')", "lo_import('/etc/hostname')"] as $call) {
            try {
                DB::transaction(fn () => DB::select("select $call"));
                $this->fail("medova_app ran $call.");
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode(), $call);
            }
        }
    }

    public function test_application_role_can_connect_to_its_own_databases_only(): void
    {
        $names = DB::select("select datname from pg_database where datallowconn and has_database_privilege(current_user, oid, 'CONNECT') order by datname");

        $this->assertSame(['medova', 'medova_test'], array_column($names, 'datname'));
    }

    /** Without a password of its own the audit role must not try that of another. */
    public function test_a_missing_audit_password_has_no_substitute(): void
    {
        [$server, $env, $process] = [$_SERVER, $_ENV, getenv('DB_AUDIT_PASSWORD')];
        putenv('DB_AUDIT_PASSWORD');
        unset($_SERVER['DB_AUDIT_PASSWORD'], $_ENV['DB_AUDIT_PASSWORD']);

        try {
            $connections = (require config_path('database.php'))['connections'];
            $this->assertSame(['medova_audit', null], [$connections['pgsql_audit']['username'], $connections['pgsql_audit']['password']]);
            $this->assertNotNull($connections['pgsql']['password']);
        } finally {
            [$_SERVER, $_ENV] = [$server, $env];
            $process === false || putenv("DB_AUDIT_PASSWORD=$process");
        }
    }

    public function test_no_environment_variable_can_change_the_application_role(): void
    {
        $previous = $_SERVER['DB_USERNAME'] ?? null;
        $_SERVER['DB_USERNAME'] = 'medova_owner';

        try {
            $this->assertSame('medova_app', (require config_path('database.php'))['connections']['pgsql']['username']);
        } finally {
            if ($previous === null) {
                unset($_SERVER['DB_USERNAME']);
            } else {
                $_SERVER['DB_USERNAME'] = $previous;
            }
        }
    }
}
