<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\User;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The roles of people who run the platform itself, inside Actor::run. They are changed only through functions of the
 * database, which check there that the actor is an administrator. A role is void until its person has accepted.
 */
final class PlatformRole
{
    public const ALL = ['administrator', 'support', 'finance'];

    public static function has(string $role): bool
    {
        return DB::scalar('select app.has_platform_role(?)', [$role]);
    }

    public static function grant(User $person, string $role): void
    {
        $result = DB::scalar('select app.grant_platform_role(?, ?)', [$person->id, $role]);
        abort_if($result === 'forbidden', 404);

        if ($result === 'granted') {
            Audit::allowed("platform_{$role}_granted", null, 'user', $person->id);
        }
    }

    public static function remove(string $personId, string $role): void
    {
        $result = DB::scalar('select app.remove_platform_role(?, ?)', [$personId, $role]);

        if ($result === 'last') {
            throw new ApiError('last_administrator', 'هذا آخر مدير للمنصة. أضف مديرًا آخر وانتظر قبوله الدعوة أولًا.', 422);
        }
        abort_unless($result === 'removed', 404);
        Audit::allowed("platform_{$role}_removed", null, 'user', $personId);
    }

    /** False if there is an administrator already. Only for the command that creates the first one. */
    public static function grantFirstAdministrator(User $person): bool
    {
        return DB::scalar('select app.grant_first_administrator(?)', [$person->id]);
    }

    /**
     * For an administrator, to whom the database shows all.
     *
     * @return list<array<string, mixed>> the people who have a role, the first one first
     */
    public static function people(?string $id = null): array
    {
        $roles = DB::table('platform_roles')->when($id, fn ($query) => $query->where('user_id', $id))->orderBy('role')->get()->groupBy('user_id');

        return User::staff($roles->keys()->all())->map(fn (User $person) => [
            'id' => $person->id,
            'phone' => $person->phone,
            'email' => $person->email,
            'accepted' => $person->isActive(),
            'roles' => $roles[$person->id]->pluck('role')->all(),
        ])->all();
    }

    /** 404 for anyone without a role, so that this page does not reach the staff of institutions. */
    public static function person(string $id): User
    {
        abort_unless(DB::table('platform_roles')->where('user_id', $id)->exists(), 404);

        return User::staff([$id])->sole();
    }
}
