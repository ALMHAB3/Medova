<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\Page;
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
     * The answer is the same for someone with an account, someone invited elsewhere and someone new. So is the work in this
     * request, but for the row of someone new, which tells only that nobody has invited this phone yet: the queued job finds
     * out whether to send a notice or an invitation.
     */
    public function store(Request $request): JsonResponse
    {
        $organization = Organization::query()->findOrFail(Actor::organizationId());
        $data = Staff::validated($request, $organization, ['branch_id' => ['bail', 'nullable', 'string', 'uuid', Rule::exists('branches', 'id')->where('organization_id', $organization->id)]]);
        $this->limit($request->user(), $organization->id);
        $person = Invitations::invite($data['phone'], null);

        if ($person->id === $request->user()->id) {
            throw new ApiError('own_membership', 'لا يمكنك إضافة دور لنفسك. اطلب ذلك من إدارة مدوفا.', 422);
        }

        return response()->json(Staff::add($organization, $person, $data)->shown($person), 201);
    }

    /** One answer, also if there is nothing to accept any more. */
    public function invite(Request $request, string $membership): Response
    {
        $membership = StaffMembership::active(Actor::organizationId())->findOrFail($membership);
        $this->limit($request->user(), $membership->organization_id);
        Audit::allowed('staff_invitation_requested', null, 'staff_membership', $membership->id);
        Invitations::sendAfterCommit(User::staff([$membership->user_id])->sole(), Organization::query()->findOrFail($membership->organization_id)->workplace());

        return response()->noContent(202);
    }

    /** @return array<string, mixed> */
    public function rename(Request $request, string $membership): array
    {
        $membership = StaffMembership::active(Actor::organizationId())->findOrFail($membership);

        if ($membership->user_id === $request->user()->id) {
            throw new ApiError('own_membership', 'لا يمكنك تغيير اسمك بنفسك. اطلب ذلك من إدارة مدوفا.', 422);
        }

        return Staff::rename($membership, $request)->shown(User::staff([$membership->user_id])->sole());
    }

    /** The own ones too, but that of the manager. */
    public function destroy(Request $request, string $membership): Response
    {
        $membership = StaffMembership::active(Actor::organizationId())->findOrFail($membership);

        if ($membership->role === 'manager') {
            throw new ApiError('own_membership', 'لا يمكنك إنهاء دورك مديرًا بنفسك. اطلب ذلك من إدارة مدوفا.', 422);
        }
        Staff::remove($membership, $request->user()->id);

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
}
