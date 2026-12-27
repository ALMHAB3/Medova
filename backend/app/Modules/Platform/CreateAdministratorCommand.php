<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Passwords;
use App\Modules\Accounts\User;
use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

/**
 * Everyone else is invited by someone, so the first administrator is made here, by whoever has the server.
 *
 * No message can prove the phone: on the first day there may be no provider yet. The operator vouches for it by typing
 * it twice, because whoever has a mistyped phone could recover the password and be first to set up two-factor. For the
 * same reason the runbook says to log in and set it up at once.
 */
final class CreateAdministratorCommand extends Command
{
    /** No arguments: they stay in the history of the shell and are seen in the list of processes. */
    protected $signature = 'medova:create-administrator';

    protected $description = 'Create the first administrator of the platform, once';

    public function handle(): int
    {
        // The stream is there only in tests.
        if (! $this->input->isInteractive() || ($this->input->getStream() === null && ! stream_isatty(STDIN))) {
            return $this->refuse('شغّل هذا الأمر من نافذة أوامر، واكتب البيانات بنفسك.');
        }

        $data = [
            'phone' => Contact::normalize('sms', (string) $this->ask('رقم الهاتف')),
            'phone_again' => Contact::normalize('sms', (string) $this->ask('رقم الهاتف مرة أخرى')),
            'email' => $this->ask('البريد الإلكتروني (اختياري)'),
            'password' => $this->askPassword('كلمة المرور (لن تظهر)'),
            'password_again' => $this->askPassword('كلمة المرور مرة أخرى'),
        ];
        $errors = Validator::make($data, [
            'phone' => ['bail', 'required', ...Contact::rules('sms')],
            'phone_again' => 'same:phone',
            'email' => ['bail', 'nullable', ...Contact::rules('email')],
            'password' => Passwords::rules($data['phone'], null),
            'password_again' => 'same:password',
        ], ['phone_again.same' => 'رقما الهاتف غير متطابقين.', 'password_again.same' => 'كلمتا المرور غير متطابقتين.'])->errors();

        if ($errors->isNotEmpty()) {
            return $this->refuse(...$errors->all());
        }
        if (! $this->create($data['phone'], $data['email'], Hash::make($data['password']))) {
            return $this->refuse('يوجد مدير للمنصة من قبل، وهو من يدعو غيره، أو يوجد حساب عمل بهذا الهاتف.');
        }
        $this->info('تم إنشاء مدير المنصة. سجّل الدخول الآن من تطبيق العمل لربط تطبيق التحقق بخطوتين.');

        return self::SUCCESS;
    }

    private function create(string $phone, ?string $email, string $passwordHash): bool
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

    /** Spaces belong to a password, so only the end of the line is removed. If it cannot be hidden, it is not asked. */
    private function askPassword(string $text): string
    {
        $question = (new Question($text))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);

        return rtrim((string) $this->output->askQuestion($question), "\r\n");
    }

    private function refuse(string ...$messages): int
    {
        array_map($this->error(...), $messages);

        return self::FAILURE;
    }
}
