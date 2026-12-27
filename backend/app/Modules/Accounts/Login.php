<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Support\Str;

final class Login
{
    /**
     * Whatever is wrong, the answer and the work are the same: nobody learns which accounts exist.
     *
     * @param  string  $kind  of account that the app is for: patient or staff
     * @return array{token: string, two_factor?: 'setup'|'verify'} the second only for staff: what their app must show next
     */
    public static function attempt(string $kind, string $login, string $password, string $deviceId): array
    {
        [$channel, $to] = Contact::fromLogin($login);
        $user = User::findByVerified($kind, $channel, $to);

        // Guesses from elsewhere fill the counters of the login and the client, and must not lock out a device that has logged in
        // before. Only someone who holds that device's id could notice the difference.
        $userId = $user->id ?? (string) Str::uuid7();
        $known = Actor::run($userId, null, fn () => KnownDevices::has($userId, $deviceId));

        $right = $known
            ? Passwords::checkFromKnownDevice($user, $password, KnownDevices::hash($deviceId))
            : Passwords::check($user, $password, $kind, "$channel:$to");

        if (! $right) {
            Actor::run(null, null, fn () => Audit::denied('login_failed', null, 'invalid_login', $user ? 'user' : null, $user?->id));

            throw self::invalid();
        }

        return Actor::run($user->id, null, function () use ($user, $deviceId) {
            // A password or contact changed since it was compared must not give a session.
            if (User::lock($user->id)->credentialsHash() !== $user->credentialsHash()) {
                throw self::invalid();
            }
            Audit::allowed('login_succeeded');

            return ['token' => self::issueToken($user, $deviceId)]
                + ($user->kind === 'staff' ? ['two_factor' => TwoFactor::isSetUp($user) ? 'verify' : 'setup'] : []);
        });
    }

    /**
     * The only way a token is made, inside Actor::run for the user, whose row must be locked or new. The device is
     * known from then on. The owner gets a notice if it is not their first.
     */
    public static function issueToken(User $user, string $deviceId): string
    {
        Actor::ensureActive();

        if (KnownDevices::remember($user->id, $deviceId)) {
            AccountNotices::securityChanged($user, 'new_device');
        }

        return Sessions::start($user, $deviceId);
    }

    private static function invalid(): ApiError
    {
        return new ApiError('invalid_login', 'بيانات الدخول أو كلمة المرور غير صحيحة.', 401);
    }
}
