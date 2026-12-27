<?php

namespace Tests\Feature;

use Tests\Support\CommitsData;
use Tests\TestCase;

/** Rules for everything that the migrations have made or will make. */
class CatalogTest extends TestCase
{
    use CommitsData;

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

    /** What belongs to an institution is closed to all others, and the setting that names it grants nothing by itself. */
    public function test_every_table_with_organization_id_forces_rls(): void
    {
        $tables = $this->owner()->select(<<<'SQL'
            select relname, relrowsecurity and relforcerowsecurity as forced from pg_class join pg_attribute on attrelid = pg_class.oid
            where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and attname = 'organization_id' and not attisdropped
            SQL);

        $this->assertContains('staff_memberships', array_column($tables, 'relname'));
        foreach ($tables as $table) {
            $this->assertTrue($table->forced, $table->relname);
        }

        $policies = $this->owner()->select("select tablename, policyname, coalesce(qual, '') || ' ' || coalesce(with_check, '') as rule from pg_policies where schemaname = 'app'");
        $using = array_filter($policies, fn ($policy) => str_contains($policy->rule, 'current_organization_id'));
        $this->assertNotEmpty($using);
        foreach ($using as $policy) {
            $this->assertStringContainsString('has_organization_role', $policy->rule, "$policy->tablename: $policy->policyname");
        }
    }
}
