<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The one manager of an institution, whom only an administrator appoints. Inside Actor::run. */
final class Manager
{
    public static function of(string $organizationId): User
    {
        return User::staff([self::active($organizationId)->value('user_id')])->sole();
    }

    /** Someone who works on the platform already keeps the account as it is and gets a notice, and others an invitation. */
    public static function appoint(string $organizationId, string $phone): void
    {
        self::save($organizationId, Invitations::invite($phone, null));
    }

    public static function replace(Organization $organization, string $phone): void
    {
        $old = self::of($organization->id);
        $new = Invitations::invite($phone, null);

        if ($new->id === $old->id) {
            throw new ApiError('already_manager', 'هذا الشخص هو مدير المؤسسة الآن.', 422);
        }
        self::active($organization->id)->update(['ended_at' => now()]); // The database puts its own time.
        Invitations::endIfWithoutWork($old->id);
        if ($old->isActive()) { // Otherwise there was only an invitation, which has just ended.
            AccountNotices::securityChanged($old, 'manager_role_ended');
        }
        self::save($organization->id, $new);
        Audit::allowed('organization_manager_replaced', null, 'organization', $organization->id);
    }

    private static function save(string $organizationId, User $person): void
    {
        DB::table('staff_memberships')->insert(['organization_id' => $organizationId, 'user_id' => $person->id, 'role' => 'manager']);

        if ($person->isActive()) {
            AccountNotices::securityChanged($person, 'manager_appointed');
        } else {
            Invitations::sendAfterCommit($person);
        }
    }

    private static function active(string $organizationId): Builder
    {
        return DB::table('staff_memberships')->where('organization_id', $organizationId)->where('role', 'manager')->whereNull('ended_at');
    }
}
