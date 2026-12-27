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

    /** The person and the role are saved even if the message cannot be sent. The answer says so, and invite() sends it again. */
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

        return response()->json($shown + ['invitation_sent' => $this->invitations->trySend($person, $administrator)], 201);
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

    /** @return array{invitation_sent: bool} as in store() */
    public function resetTwoFactor(Request $request, string $user): array
    {
        $administrator = $request->user();
        $person = Actor::run($administrator->id, null, fn () => TwoFactor::reset(PlatformRole::person($user), $administrator));

        return ['invitation_sent' => $this->invitations->trySend($person, $administrator->id)];
    }
}
