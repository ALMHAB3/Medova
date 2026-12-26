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
}
