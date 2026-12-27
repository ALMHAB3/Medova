<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\PersonName;
use App\Modules\Accounts\User;
use App\Modules\Shared\Audit;
use App\Modules\Shared\PlainText;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Who works in an institution besides its manager, for the manager and for administrators. Inside Actor::run. */
final class Staff
{
    /**
     * @param  array<string, list<mixed>>  $more
     * @return array<string, ?string> phone, full_name, role and $more
     */
    public static function validated(Request $request, Organization $organization, array $more = []): array
    {
        PlainText::normalizeInput($request, 'full_name');

        return $request->validate([
            'phone' => ['bail', 'required', ...Contact::rules('sms')],
            'full_name' => PersonName::fullRules(),
            'role' => ['bail', 'required', 'string', Rule::in(StaffMembership::ROLES_BY_TYPE[$organization->type])],
        ] + $more);
    }

    /** @param  array<string, ?string>  $data  as validated() gives it */
    public static function add(Organization $organization, User $person, array $data): StaffMembership
    {
        $membership = StaffMembership::add($organization->id, $person, $data['role'], $data['full_name'], $data['branch_id'] ?? null);
        Audit::allowed('staff_added', null, 'staff_membership', $membership->id);
        Invitations::sendAfterCommit($person, $organization->workplace(), added: true);

        return $membership;
    }

    /**
     * Patients read this name, so whoever answers for the institution corrects it, and never the person. All present roles
     * there have one name. Other institutions keep theirs.
     */
    public static function rename(StaffMembership $membership, Request $request): StaffMembership
    {
        PlainText::normalizeInput($request, 'full_name');
        $name = $request->validate(['full_name' => PersonName::fullRules()])['full_name'];
        abort_if(StaffMembership::active($membership->organization_id)->where('user_id', $membership->user_id)->update(['full_name' => $name]) === 0, 404);
        Audit::allowed('staff_name_changed', null, 'staff_membership', $membership->id);

        return $membership->refresh();
    }

    /** From the next request on. The person's account, sessions and other institutions are not touched. */
    public static function remove(StaffMembership $membership, string $by): void
    {
        $workplace = Organization::query()->findOrFail($membership->organization_id)->workplace();
        // Of two at once one changes nothing. The database puts its own time.
        abort_unless(StaffMembership::active($membership->organization_id)->whereKey($membership->id)->update(['ended_at' => now()]) === 1, 404);
        Audit::allowed('staff_removed', null, 'staff_membership', $membership->id);
        TellRemovedStaff::dispatch($membership->user_id, $by, $workplace);
    }
}
