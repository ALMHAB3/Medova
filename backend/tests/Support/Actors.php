<?php

namespace Tests\Support;

use App\Modules\Shared\Actor;
use App\Modules\Shared\FileNumber;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * One of each kind of person, ready for $this->as(...). The rows are written by the owner, without the way through
 * invitation, login and two-factor, which have tests of their own: this keeps the suite fast. Fake people and institutions
 * only, with arbitrary rates that nobody agreed to. Use with CommitsData and SignsIn.
 */
final class Actors
{
    private static int $people = 0;

    private static ?string $password = null;

    /** With a contract, two rates and an active manager. */
    public static function organization(string $type = 'hospital', string $name = 'مؤسسة الاختبار', array $contract = []): string
    {
        return self::owner()->transaction(function (Connection $db) use ($type, $name, $contract) {
            $id = $db->table('organizations')->insertGetId(['name' => $name, 'type' => $type, 'city' => 'مدينة المثال']);
            $contract = $db->table('institution_contracts')->insertGetId($contract + ['organization_id' => $id, 'reference' => 'T-1', 'signed_on' => '2026-01-10', 'starts_on' => '2026-02-01']);
            $service = in_array($type, ['laboratory', 'pharmacy'], true) ? $type : 'consultation';
            $db->table('commission_rates')->insert(['contract_id' => $contract, 'service_type' => $service, 'rate_bps' => 321]);
            self::member($id, 'manager');

            return $id;
        });
    }

    public static function administrator(): SignedIn
    {
        return self::platform('administrator');
    }

    public static function support(): SignedIn
    {
        return self::platform('support');
    }

    public static function finance(): SignedIn
    {
        return self::platform('finance');
    }

    /** Of a new institution, if none is given, as for all below. */
    public static function manager(?string $organization = null): SignedIn
    {
        $organization ??= self::organization();

        return self::session(self::owner()->table('staff_memberships')->where('organization_id', $organization)->where('role', 'manager')->whereNull('ended_at')->value('user_id'), $organization);
    }

    public static function reception(?string $organization = null): SignedIn
    {
        return self::staff('reception', $organization);
    }

    public static function doctor(?string $organization = null): SignedIn
    {
        return self::staff('doctor', $organization);
    }

    public static function laboratory(?string $organization = null): SignedIn
    {
        return self::staff('laboratory', $organization);
    }

    public static function pharmacist(?string $organization = null): SignedIn
    {
        return self::staff('pharmacist', $organization);
    }

    /** @param  array<string, string>  $change  of the names */
    public static function patient(array $change = []): SignedIn
    {
        $id = self::user('patient', ['username' => 'patient_'.++self::$people]);
        // Only the person can make this row, so not the owner either.
        Actor::run($id, null, fn () => DB::table('patients')->insert($change + ['user_id' => $id, 'file_number' => FileNumber::generate(), 'first_name' => 'تجربة', 'father_name' => 'الاختبار', 'family_name' => 'المثال', 'birth_date' => '1990-05-31', 'sex' => 'female']));

        return self::session($id);
    }

    /** Someone new, or a person who works elsewhere already. Returns the id of the person. */
    public static function member(string $organization, string $role, ?string $person = null): string
    {
        $person ??= self::user('staff');
        self::owner()->table('staff_memberships')->insert(['organization_id' => $organization, 'user_id' => $person, 'role' => $role, 'full_name' => 'موظف الاختبار']);

        return $person;
    }

    public static function phone(string $id): string
    {
        return self::owner()->table('users')->where('id', $id)->value('phone');
    }

    private static function staff(string $role, ?string $organization): SignedIn
    {
        $organization ??= self::organization();

        return self::session(self::member($organization, $role), $organization);
    }

    private static function platform(string $role): SignedIn
    {
        $id = self::user('staff');
        self::owner()->table('platform_roles')->insert(['user_id' => $id, 'role' => $role]);

        return self::session($id);
    }

    private static function user(string $kind, array $more = []): string
    {
        $id = self::owner()->scalar('select uuidv7()');
        self::$password ??= Hash::make('long enough secret');
        self::owner()->table('users')->insert($more + ['id' => $id, 'kind' => $kind, 'phone' => sprintf('+21893%07d', ++self::$people), 'phone_verified_at' => now(), 'password' => self::$password]);

        return $id;
    }

    private static function session(string $user, ?string $organization = null): SignedIn
    {
        $secret = Str::random(40);
        $id = self::owner()->table('personal_access_tokens')->insertGetId([
            'tokenable_type' => 'user', 'tokenable_id' => $user, 'name' => Str::random(20), 'token' => hash('sha256', $secret), 'abilities' => '["*"]',
            'expires_at' => now()->addHours(12), 'two_factor_passed_at' => now(),
        ]);

        return new SignedIn($user, "$id|$secret", $organization);
    }

    private static function owner(): Connection
    {
        return DB::connection('pgsql_owner');
    }
}
