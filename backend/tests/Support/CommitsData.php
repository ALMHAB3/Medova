<?php

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/**
 * For tests of code that opens its own transactions, such as Actor. RefreshDatabase would wrap them in
 * another one, which Actor refuses. Here everything really commits, and the owner empties the tables afterwards.
 */
trait CommitsData
{
    protected function setUpCommitsData(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            $this->artisan('migrate:fresh')->assertSuccessful();
            $this->app[Kernel::class]->setArtisan(null);

            RefreshDatabaseState::$migrated = true;
        }
    }

    protected function tearDownCommitsData(): void
    {
        $tables = array_column($this->owner()->select("select format('%I.%I', schemaname, tablename) as name from pg_tables where schemaname = 'app' and tablename <> 'migrations'"), 'name');
        $triggers = fn (string $change) => implode('', array_map(fn (string $table) => "alter table $table $change trigger user;", $tables));

        // The triggers that make the audit append-only bind the owner too, so they are off for this moment. All at once, because
        // this runs after every test.
        $this->owner()->transaction(fn (Connection $owner) => $owner->unprepared("set local lock_timeout = '5s';".$triggers('disable').'truncate '.implode(', ', $tables).';'.$triggers('enable')));
    }

    protected function owner(): Connection
    {
        return DB::connection('pgsql_owner');
    }
}
