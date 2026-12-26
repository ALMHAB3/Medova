<?php

namespace Tests\Feature;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Seeding as the owner would hide a missing grant or policy. RefreshDatabase's $seed uses migrate:fresh. */
class SeedingRoleTest extends TestCase
{
    #[DataProvider('commands')]
    public function test_seeding_runs_as_the_application_role(string $command, array $options): void
    {
        RoleRecordingSeeder::$roles = [];

        $this->artisan($command, $options)->assertSuccessful();

        $this->assertSame(['medova_app'], RoleRecordingSeeder::$roles);
        $this->assertSame('pgsql', DB::getDefaultConnection());
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function commands(): array
    {
        $seed = ['--seed' => true, '--seeder' => RoleRecordingSeeder::class];

        return [
            'migrate' => ['migrate', $seed],
            'migrate:fresh' => ['migrate:fresh', $seed],
            'migrate:refresh' => ['migrate:refresh', $seed],
            'db:seed' => ['db:seed', ['--class' => RoleRecordingSeeder::class]],
            'db:seed as owner' => ['db:seed', ['--class' => RoleRecordingSeeder::class, '--database' => 'pgsql_owner']],
        ];
    }
}

class RoleRecordingSeeder extends Seeder
{
    /** @var list<string> */
    public static array $roles = [];

    public function run(): void
    {
        self::$roles[] = DB::selectOne('select current_user as u')->u;
    }
}
