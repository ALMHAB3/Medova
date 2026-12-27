<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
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
        $before = $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']])['before'] ?? null;
        $size = config('medova.page_size');
        $found = Organization::query()->when($before, fn ($query) => $query->where('id', '<', $before))
            ->orderByDesc('id')->limit($size + 1)->get(['id', 'name', 'type', 'city', 'status']);
        $page = $found->take($size);

        return ['organizations' => $page->toArray(), 'next' => $found->count() > $size ? $page->last()->id : null];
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
        $data = $request->validate(['phone' => ['bail', 'required', ...Contact::rules('sms')]]);
        $organization = Organization::lock($organization);
        Manager::replace($organization, $data['phone']);

        return self::shown($organization);
    }

    /** Without the actor middleware, because a message is never sent inside a transaction. */
    public function invite(Request $request, Invitations $invitations, string $organization): Response
    {
        $administrator = $request->user()->id;
        $manager = Actor::run($administrator, null, fn () => Manager::of(Organization::query()->findOrFail($organization)->id));

        if (! $invitations->send($manager, $administrator)) {
            throw new ApiError('already_accepted', 'قبل المدير الدعوة من قبل، وحسابه يعمل.', 422);
        }

        return response()->noContent();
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
