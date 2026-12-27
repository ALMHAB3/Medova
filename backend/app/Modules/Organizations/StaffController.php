<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\PersonName;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\Page;
use App\Modules\Shared\PlainText;
use App\Modules\Shared\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** For the manager of an institution, about its own staff (routes/api.php). */
final class StaffController
{
    /** @return array{staff: list<array<string, mixed>>, next: ?string} */
    public function index(Request $request): array
    {
        [$memberships, $next] = Page::of(StaffMembership::active(Actor::organizationId()), $request);
        $people = StaffMembership::people($memberships);

        return ['staff' => $memberships->map(fn (StaffMembership $membership) => $membership->shown($people[$membership->user_id]))->all(), 'next' => $next];
    }

    /**
     * The answer is the same for someone with an account, someone invited elsewhere and someone new, and so is the work in
     * this request: only the queued job finds out whether to send a notice or an invitation.
     */
    public function store(Request $request): JsonResponse
    {
        $organization = Organization::query()->findOrFail(Actor::organizationId());
        PlainText::normalizeInput($request, 'full_name');
        $data = $request->validate([
            'phone' => ['bail', 'required', ...Contact::rules('sms')],
            'full_name' => PersonName::fullRules(),
            'role' => ['bail', 'required', 'string', Rule::in(StaffMembership::ROLES_BY_TYPE[$organization->type])],
            'branch_id' => ['bail', 'nullable', 'string', 'uuid', Rule::exists('branches', 'id')->where('organization_id', $organization->id)],
        ]);
        $this->limit($request->user(), $organization->id);
        $person = Invitations::invite($data['phone'], null);
        $this->refuseOwn($request->user(), $person->id);

        $membership = StaffMembership::add($organization->id, $person, $data['role'], $data['full_name'], $data['branch_id'] ?? null);
        Audit::allowed('staff_added', null, 'staff_membership', $membership->id);
        Invitations::sendAfterCommit($person, $organization->name);

        return response()->json($membership->shown($person), 201);
    }

    /** One answer, also if there is nothing to accept any more. */
    public function invite(Request $request, string $membership): Response
    {
        $membership = StaffMembership::active(Actor::organizationId())->findOrFail($membership);
        $this->limit($request->user(), $membership->organization_id);
        Audit::allowed('staff_invitation_requested', null, 'staff_membership', $membership->id);
        Invitations::sendAfterCommit(User::staff([$membership->user_id])->sole());

        return response()->noContent(202);
    }

    /** Ends one role from the next request on. The person's account, sessions and other institutions are not touched. */
    public function destroy(Request $request, string $membership): Response
    {
        $membership = StaffMembership::active(Actor::organizationId())->findOrFail($membership);
        $this->refuseOwn($request->user(), $membership->user_id);
        abort_unless($membership->end(), 404);
        Audit::allowed('staff_removed', null, 'staff_membership', $membership->id);
        $person = User::staff([$membership->user_id])->sole();

        if ($person->isActive()) { // Otherwise there was only an invitation.
            AccountNotices::securityChanged($person, 'staff_role_ended', Organization::query()->findOrFail($membership->organization_id)->name);
        }

        return response()->noContent();
    }

    /** Each may send a message to a phone of the manager's choice. */
    private function limit(User $inviter, string $organizationId): void
    {
        RateLimit::take([
            ['staff-invitations', $inviter->id, config('medova.limits.staff_invitations_per_inviter_per_hour'), 3600],
            ['organization-invitations', $organizationId, config('medova.limits.staff_invitations_per_organization_per_hour'), 3600],
        ]);
    }

    private function refuseOwn(User $manager, string $personId): void
    {
        if ($personId === $manager->id) {
            throw new ApiError('own_membership', 'لا يمكنك تغيير دورك بنفسك. اطلب ذلك من إدارة مدوفا.', 422);
        }
    }
}
