<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Everyone else is invited by someone, so the first administrator is made here.
 *
 * No message can prove the phone: on the first day there may be no provider yet. The operator vouches for it by typing
 * it twice, because whoever has a mistyped phone could recover the password and be first to set up two-factor. For the
 * same reason the runbook says to log in and set it up at once.
 */
final class CreateAdministratorCommand extends AdministratorCommand
{
    protected $signature = 'medova:create-administrator';

    protected $description = 'Create the first administrator of the platform, once';

    protected string $done = 'تم إنشاء مدير المنصة. سجّل الدخول الآن من تطبيق العمل لربط تطبيق التحقق بخطوتين.';

    protected string $refused = 'يوجد مدير للمنصة من قبل، وهو من يدعو غيره، أو يوجد حساب عمل بهذا الهاتف.';

    protected function askMore(): array
    {
        return ['phone_again' => $this->askPhone('رقم الهاتف مرة أخرى'), 'email' => $this->ask('البريد الإلكتروني (اختياري)')];
    }

    protected function save(string $phone, ?string $email, string $passwordHash): bool
    {
        $id = DB::scalar('select uuidv7()');

        try {
            Actor::run($id, null, function () use ($id, $phone, $email, $passwordHash) {
                $user = User::create([
                    'id' => $id,
                    'kind' => 'staff',
                    'phone' => $phone,
                    'phone_verified_at' => now(),
                    'email' => $email === null ? null : Contact::normalize('email', $email),
                    'password' => $passwordHash,
                ]);

                // Of two runs at the same moment, the second waits here for the first.
                if (! PlatformRole::grantFirstAdministrator($user)) {
                    throw new AdministratorExists;
                }
                Audit::allowed('first_administrator_created');
            });
        } catch (AdministratorExists|UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
