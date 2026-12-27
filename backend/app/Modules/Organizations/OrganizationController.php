<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\PersonName;
use App\Modules\Accounts\TwoFactor;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Page;
use App\Modules\Shared\PlainText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** For administrators, and for finance to read (routes/api.php). */
final class OrganizationController
{
    /** @return array{organizations: list<array<string, string>>, next: ?string} the newest first; next is the "before" of the next page */
    public function index(Request $request): array
    {
        [$organizations, $next] = Page::of(Organization::query()->select(['id', 'name', 'type', 'city', 'status']), $request);

        return ['organizations' => $organizations->toArray(), 'next' => $next];
    }

    /** @return array{staff: list<array<string, mixed>>, next: ?string} for administrators only, who can reset a person from here */
    public function staff(Request $request, string $organization): array
    {
        [$memberships, $next] = Page::of(StaffMembership::active(Organization::query()->findOrFail($organization)->id), $request);
        $people = StaffMembership::people($memberships);

        return ['staff' => $memberships->map(fn (StaffMembership $membership) => self::shownStaff($membership, $people[$membership->user_id]))->all(), 'next' => $next];
    }

    /** Also for the manager, who cannot give a role to themselves: the doctor of a small clinic is often both. */
    public function addStaff(Request $request, string $organization): JsonResponse
    {
        $organization = Organization::query()->findOrFail($organization);
        $data = Staff::validated($request, $organization);
        $person = Invitations::invite($data['phone'], null);

        return response()->json(self::shownStaff(Staff::add($organization, $person, $data), $person), 201);
    }

    /** @return array<string, mixed> */
    public function renameStaff(Request $request, string $organization, string $membership): array
    {
        $membership = Staff::rename(StaffMembership::active($organization)->findOrFail($membership), $request);

        return self::shownStaff($membership, User::staff([$membership->user_id])->sole());
    }

    public function removeStaff(Request $request, string $organization, string $membership): Response
    {
        $membership = StaffMembership::active($organization)->findOrFail($membership);

        if ($membership->role === 'manager') {
            throw new ApiError('manager_membership', 'هذا دور مدير المؤسسة. عيّن مديرًا آخر بدلًا من إنهائه.', 422);
        }
        Staff::remove($membership, $request->user()->id);

        return response()->noContent();
    }

    /**
     * For someone who works in an institution, which can neither do this itself nor hears of it. Without the actor
     * middleware, as invite().
     *
     * @return array{invitation_sent: bool} if not, the manager of the institution can send it again
     */
    public function resetTwoFactor(Request $request, Invitations $invitations, string $user): array
    {
        $administrator = $request->user();
        $person = Actor::run($administrator->id, null, function () use ($administrator, $user) {
            abort_unless(StaffMembership::query()->where('user_id', $user)->whereNull('ended_at')->exists(), 404);

            return TwoFactor::reset(User::staff([$user])->sole(), $administrator);
        });

        return ['invitation_sent' => $invitations->trySend($person, $administrator->id)];
    }

    /** @return array<string, mixed> */
    public function show(string $organization): array
    {
        return self::shown(Organization::query()->findOrFail($organization));
    }

    public function store(OrganizationRequest $request): JsonResponse
    {
        return response()->json(self::shown(CreateOrganization::handle(
            $request->safe(['name', 'type', 'city']),
            $request->contract(),
            $request->rates(),
            $request->validated('manager_phone'),
            $request->validated('manager_name'),
            $request->validated('confirm_duplicate', false),
        )), 201);
    }

    public function replaceContract(ContractRequest $request, string $organization): JsonResponse
    {
        return response()->json(self::shown(ReplaceContract::handle($organization, $request->contract(), $request->rates(), $request->validated('corrects'))), 201);
    }

    public function suspend(Request $request, string $organization): Response
    {
        $data = $request->validate(['reason' => ['bail', 'required', 'string', Rule::in(Organization::SUSPENSION_REASONS)]]);
        Organization::lock($organization)->suspend($data['reason']);

        return response()->noContent();
    }

    public function reactivate(string $organization): Response
    {
        Organization::lock($organization)->reactivate();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    public function replaceManager(Request $request, string $organization): array
    {
        PlainText::normalizeInput($request, 'manager_name');
        $data = $request->validate(['phone' => ['bail', 'required', ...Contact::rules('sms')], 'manager_name' => PersonName::fullRules()]);
        $organization = Organization::lock($organization);
        Manager::replace($organization, $data['phone'], $data['manager_name']);

        return self::shown($organization);
    }

    /** Without the actor middleware, because a message is never sent inside a transaction. */
    public function invite(Request $request, Invitations $invitations, string $organization): Response
    {
        $administrator = $request->user()->id;
        [$manager, $workplace] = Actor::run($administrator, null, function () use ($organization) {
            $organization = Organization::query()->findOrFail($organization);

            return [Manager::of($organization->id), $organization->workplace()];
        });

        if (! $invitations->send($manager, $administrator, $workplace)) {
            throw new ApiError('already_accepted', 'قبل المدير الدعوة من قبل، وحسابه يعمل.', 422);
        }

        return response()->noContent();
    }

    /** @return array<string, mixed> with what a manager must not learn */
    private static function shownStaff(StaffMembership $membership, User $person): array
    {
        return $membership->shown($person) + ['user_id' => $person->id, 'accepted' => $person->isActive()];
    }

    /** @return array<string, mixed> */
    private static function shown(Organization $organization): array
    {
        $manager = Manager::of($organization->id);

        return $organization->only(['id', 'name', 'type', 'city', 'status', 'suspension_reason']) + [
            'manager' => ['phone' => Contact::mask('sms', $manager->phone), 'accepted' => $manager->isActive()],
            'contracts' => Contract::history($organization->id),
        ];
    }
}
