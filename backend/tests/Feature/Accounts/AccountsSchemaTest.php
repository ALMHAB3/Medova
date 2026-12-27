<?php

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Login;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommitsData;
use Tests\TestCase;

class AccountsSchemaTest extends TestCase
{
    use CommitsData;

    private const ID = '01900000-0000-7000-8000-00000000000a';

    /** Exact, so that a later grant must be stated here too. */
    public function test_the_application_has_exactly_these_rights(): void
    {
        $tables = "('users', 'patients', 'personal_access_tokens', 'verification_codes', 'known_devices', 'platform_roles', 'staff_invitations', 'two_factor_secrets', 'two_factor_recovery_codes')";
        $whole = $this->owner()->select("select table_name || ' ' || privilege_type as p from information_schema.role_table_grants where grantee in ('medova_app', 'PUBLIC') and table_schema = 'app' and table_name in $tables order by 1");
        $this->assertSame(['known_devices SELECT', 'patients SELECT', 'personal_access_tokens DELETE', 'personal_access_tokens INSERT', 'personal_access_tokens SELECT', 'platform_roles SELECT', 'two_factor_recovery_codes DELETE', 'two_factor_recovery_codes SELECT', 'two_factor_secrets SELECT', 'users SELECT'], array_column($whole, 'p'));

        // Rights given on single columns only.
        $columns = $this->owner()->select(<<<SQL
            select c.relname || ' ' || a.privilege_type as p, string_agg(t.attname, ',' order by t.attnum) as columns
            from pg_attribute t join pg_class c on c.oid = t.attrelid, aclexplode(t.attacl) a
            where c.relnamespace = 'app'::regnamespace and c.relname in $tables and a.grantee in (0, 'medova_app'::regrole)
            group by 1 order by 1
            SQL);
        $this->assertSame([
            'known_devices INSERT' => 'user_id,device_hash',
            'known_devices UPDATE' => 'last_seen_at',
            'patients INSERT' => 'user_id,file_number,first_name,father_name,family_name,birth_date,sex',
            'personal_access_tokens UPDATE' => 'last_used_at,two_factor_passed_at',
            'two_factor_recovery_codes INSERT' => 'user_id,code_hash',
            'two_factor_secrets INSERT' => 'user_id,pending_secret',
            'two_factor_secrets UPDATE' => 'secret,pending_secret,last_used_step',
            'users INSERT' => 'id,kind,username,phone,phone_verified_at,email,email_verified_at,password',
            'users UPDATE' => 'phone,phone_verified_at,email,email_verified_at,password',
        ], array_column($columns, 'columns', 'p'));
    }

    /** @param  array<string, ?string>  $change */
    #[DataProvider('badUsers')]
    public function test_the_database_refuses_a_bad_account(array $change): void
    {
        $this->assertThrows(fn () => $this->addUser($change), fn (QueryException $e) => $e->getCode() === '23514');
    }

    /** @return array<string, array{array<string, ?string>}> */
    public static function badUsers(): array
    {
        return [
            'patient without a verified contact' => [['phone_verified_at' => null]],
            'verified email that does not exist' => [['email_verified_at' => '2026-01-01']],
            'plain password' => [['password' => 'long enough secret']],
            'bcrypt password' => [['password' => '$2y$12$abcdefghijklmnopqrstuv']],
            'patient without password' => [['password' => null]],
            'staff with a password and no verified contact' => [['kind' => 'staff', 'username' => null, 'phone_verified_at' => null]],
        ];
    }

    public function test_the_database_refuses_a_patient_file_for_staff(): void
    {
        $this->addUser(['kind' => 'staff', 'username' => null]);

        $this->assertThrows(
            fn () => Actor::run(self::ID, null, fn () => DB::table('patients')->insert(['user_id' => self::ID, 'file_number' => 'MDV-1234567897', 'first_name' => 'اسم', 'father_name' => 'اسم', 'family_name' => 'اسم', 'birth_date' => '1990-01-01', 'sex' => 'male'])),
            fn (QueryException $e) => $e->getCode() === '23503',
        );
    }

    public function test_the_database_refuses_a_platform_role_or_invitation_for_a_patient(): void
    {
        $this->addUser();

        $this->assertThrows(fn () => $this->owner()->table('platform_roles')->insert(['user_id' => self::ID, 'role' => 'support']), fn (QueryException $e) => $e->getCode() === '23503');
        $this->assertThrows(fn () => $this->owner()->table('staff_invitations')->insert(['user_id' => self::ID, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()]), fn (QueryException $e) => $e->getCode() === '23503');
    }

    #[DataProvider('badNames')]
    public function test_the_database_refuses_a_blank_name(string $name): void
    {
        $this->addUser();
        $row = ['user_id' => self::ID, 'file_number' => 'MDV-1234567897', 'first_name' => 'اسم', 'father_name' => 'اسم', 'family_name' => 'اسم', 'birth_date' => '1990-01-01', 'sex' => 'male'];

        foreach (['first_name', 'father_name', 'family_name'] as $field) {
            $this->assertThrows(
                fn () => Actor::run(self::ID, null, fn () => DB::table('patients')->insert([$field => $name] + $row)),
                fn (QueryException $e) => $e->getCode() === '23514',
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function badNames(): array
    {
        return ['empty' => [''], 'spaces' => ['    '], 'no-break spaces' => ["\u{00A0}\u{00A0}"], 'too long' => [str_repeat('م', 251)]];
    }

    public function test_a_staff_token_lasts_12_hours(): void
    {
        $this->addUser(['kind' => 'staff', 'username' => null, 'phone_verified_at' => null, 'password' => null]);

        Actor::run(self::ID, null, fn () => Login::issueToken(User::query()->sole(), 'device'));

        $this->assertEqualsWithDelta(time() + 12 * 3600, strtotime($this->owner()->table('personal_access_tokens')->value('expires_at')), 30);
    }

    /** @param  array<string, ?string>  $change */
    private function addUser(array $change = []): void
    {
        $this->owner()->table('users')->insert($change + [
            'id' => self::ID, 'kind' => 'patient', 'username' => 'test_user', 'phone' => '+218910000001',
            'phone_verified_at' => '2026-01-01', 'password' => '$argon2id$fake',
        ]);
    }
}
