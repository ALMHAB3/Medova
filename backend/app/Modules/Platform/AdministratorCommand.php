<?php

namespace App\Modules\Platform;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Passwords;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Console\Question\Question;

/**
 * For the person who has the server, at its terminal. No arguments: they stay in the history of the shell and are seen in
 * the list of processes. For the same reason nothing can be piped in. No answer is repeated in the output or the log.
 */
abstract class AdministratorCommand extends Command
{
    protected string $done;

    protected string $refused;

    final public function handle(): int
    {
        // The stream is there only in tests.
        if (! $this->input->isInteractive() || ($this->input->getStream() === null && ! stream_isatty(STDIN))) {
            return $this->refuse('شغّل هذا الأمر من نافذة أوامر، واكتب البيانات بنفسك.');
        }

        $data = ['phone' => $this->askPhone('رقم الهاتف')] + $this->askMore() + [
            'password' => $this->askPassword('كلمة المرور الجديدة (لن تظهر)'),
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
        if (! $this->save($data['phone'], $data['email'] ?? null, Hash::make($data['password']))) {
            return $this->refuse($this->refused);
        }
        $this->info($this->done);

        return self::SUCCESS;
    }

    /** False if nothing was changed. */
    abstract protected function save(string $phone, ?string $email, string $passwordHash): bool;

    /** @return array<string, ?string> phone_again and email, if the command needs them */
    protected function askMore(): array
    {
        return [];
    }

    protected function askPhone(string $text): string
    {
        return Contact::normalize('sms', (string) $this->ask($text));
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
