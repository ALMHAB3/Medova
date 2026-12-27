<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Http\AssignRequestId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;

/** The tokens of one user. Their table has no row security, so every query for them starts in of(). */
final class Sessions
{
    /**
     * One per device: the earlier token of the same device ends. The caller must hold the user's row, or have just
     * made it, so that two at once cannot both add one. The text of the token is shown once; the database keeps a hash.
     */
    public static function start(User $user, string $deviceId): string
    {
        $device = KnownDevices::hash($deviceId);
        self::of($user)->where('name', $device)->delete();

        $secret = $user->generateTokenString();
        $token = (new PersonalAccessToken)->forceFill([
            'tokenable_type' => $user->getMorphClass(),
            'tokenable_id' => $user->id,
            'name' => $device,
            'token' => hash('sha256', $secret),
            'abilities' => ['*'],
            'device_label' => AssignRequestId::userAgent(),
            // By the application's clock, which is also the one that checks it.
            'expires_at' => $user->kind === 'staff' ? now()->addHours(12) : now()->addDays(90),
        ]);
        $token->save();

        return "$token->id|$secret";
    }

    /** @return list<array<string, mixed>> the open ones, newest first */
    public static function list(User $user): array
    {
        return self::of($user)->where('expires_at', '>', now())->orderByDesc('id')->get()->map(fn (PersonalAccessToken $token) => [
            'id' => $token->id,
            'device' => $token->device_label,
            'created_at' => $token->created_at->toIso8601ZuluString(),
            'last_used_at' => $token->last_used_at?->toIso8601ZuluString(),
            'current' => $token->id === $user->currentAccessToken()->id,
        ])->all();
    }

    /** False if the user has no such session. */
    public static function end(User $user, string $id): bool
    {
        return self::of($user)->whereKey($id)->delete() === 1;
    }

    /** Of this session only: the next login needs two-factor again. */
    public static function passTwoFactor(User $user): void
    {
        self::of($user)->whereKey($user->currentAccessToken()->id)->update(['two_factor_passed_at' => now()]);
    }

    public static function hasPassedTwoFactor(User $user): bool
    {
        return $user->currentAccessToken()->two_factor_passed_at !== null;
    }

    public static function endOthers(User $user): void
    {
        self::of($user)->whereKeyNot($user->currentAccessToken()->id)->delete();
    }

    public static function endAll(User $user): void
    {
        self::of($user)->delete();
    }

    /**
     * The signed-in user as saved now, whose row nobody else can change until this transaction ends. A recovery or
     * password change that came first may have ended the session after the request was let in; then it is refused.
     */
    public static function lockUser(User $user): User
    {
        Actor::ensureActive();
        $fresh = User::lock($user->id);

        if (! self::of($user)->whereKey($user->currentAccessToken()->id)->exists()) {
            throw new AuthenticationException;
        }

        return $fresh->withAccessToken($user->currentAccessToken());
    }

    /** @return Builder<PersonalAccessToken> */
    private static function of(User $user): Builder
    {
        return PersonalAccessToken::query()->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id);
    }
}
