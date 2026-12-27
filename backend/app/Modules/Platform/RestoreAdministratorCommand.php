<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\Sessions;
use App\Modules\Accounts\TwoFactor;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;

/**
 * The way back in for an administrator who has lost the authenticator and the recovery codes, when there is no other
 * administrator who could reset them. It gives a new password and removes the authenticator, and gives nobody the role.
 */
final class RestoreAdministratorCommand extends AdministratorCommand
{
    protected $signature = 'medova:restore-administrator';

    protected $description = 'Give an existing administrator a new password and remove their two-factor';

    protected string $done = 'تم تعيين كلمة المرور وإلغاء تطبيق التحقق. سجّل الدخول الآن من تطبيق العمل لربط تطبيق جديد.';

    protected string $refused = 'لم يتغير شيء: لا يوجد مدير للمنصة بهذا الهاتف.';

    protected function save(string $phone, ?string $email, string $passwordHash): bool
    {
        $user = User::findByVerified('staff', 'sms', $phone);

        return $user !== null && Actor::run($user->id, null, function () use ($user, $passwordHash) {
            $user = User::lock($user->id);

            // Not has(): the role is void for someone whom another administrator has reset, who may be restored too.
            if (! PlatformRole::isAssigned($user, 'administrator')) {
                return false;
            }

            User::query()->whereKey($user->id)->update(['password' => $passwordHash]);
            TwoFactor::clear($user);
            Sessions::endAll($user);
            Audit::allowed('administrator_restored');
            AccountNotices::securityChanged($user, 'administrator_restored');

            return true;
        });
    }
}
