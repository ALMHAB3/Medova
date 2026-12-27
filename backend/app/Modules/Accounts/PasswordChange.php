<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Support\Facades\Hash;

/** For a signed-in user, inside Actor::run. */
final class PasswordChange
{
    public static function handle(User $user, string $current, string $new): void
    {
        $user = Sessions::lockUser($user);
        self::confirmCurrent($user, $current);

        if ($new === $current) {
            throw new ApiError('same_password', 'اختر كلمة مرور تختلف عن الحالية.', 422);
        }

        User::query()->whereKey($user->id)->update(['password' => Hash::make($new)]);
        Sessions::endOthers($user);
        Audit::allowed('password_changed');
        AccountNotices::securityChanged($user, 'password_changed');
    }

    /** Failures count together with those of a login from the same device. */
    public static function confirmCurrent(User $user, string $password): void
    {
        if (! Passwords::check($user, $password, Login::deviceCounter($user, $user->currentAccessToken()->name))) {
            Audit::denied('password_check_failed', null, 'wrong_password');

            throw new ApiError('wrong_password', 'كلمة المرور الحالية غير صحيحة.', 422);
        }
    }
}
