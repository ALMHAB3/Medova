<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\TwoFactor;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** For administrators only (routes/api.php). */
final class PlatformStaffController
{
    public function __construct(private readonly Invitations $invitations) {}

    /** @return array{staff: list<array<string, mixed>>} */
    public function index(): array
    {
        return ['staff' => PlatformRole::people()];
    }

    /** The person and the role are saved even if the message cannot be delivered. It can then be sent again. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['bail', 'required', ...Contact::rules('sms')],
            'email' => ['bail', 'nullable', ...Contact::rules('email')],
            'role' => ['bail', 'required', 'string', Rule::in(PlatformRole::ALL)],
        ]);
        $administrator = $request->user()->id;

        [$person, $shown] = Actor::run($administrator, null, function () use ($data) {
            $person = Invitations::invite($data['phone'], $data['email'] ?? null);
            PlatformRole::grant($person, $data['role']);

            return [$person, PlatformRole::people($person->id)[0]];
        });
        $this->invitations->send($person, $administrator);

        return response()->json($shown, 201);
    }

    public function invite(Request $request, string $user): Response
    {
        $administrator = $request->user()->id;
        $person = Actor::run($administrator, null, fn () => PlatformRole::person($user));

        if (! $this->invitations->send($person, $administrator)) {
            throw new ApiError('already_accepted', 'قبل هذا الشخص الدعوة من قبل، وحسابه يعمل.', 422);
        }

        return response()->noContent();
    }

    public function removeRole(string $user, string $role): Response
    {
        PlatformRole::remove($user, $role);

        return response()->noContent();
    }

    public function resetTwoFactor(Request $request, string $user): Response
    {
        TwoFactor::reset(PlatformRole::person($user), $request->user());

        return response()->noContent();
    }
}
