<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ClientKey;
use App\Modules\Shared\Digits;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Support\Facades\Hash;

/** What a password must be, and the only place that compares one. */
final class Passwords
{
    public const LENGTH = ['bail', 'required', 'string', 'between:10,128'];

    public const GUESSABLE = 'يجب ألا تحتوي كلمة المرور على رقم هاتفك أو اسم المستخدم.';

    /** @return list<mixed> */
    public static function rules(?string $phone, ?string $username): array
    {
        return [...self::LENGTH, function (string $attribute, mixed $value, Closure $fail) use ($phone, $username) {
            if (self::isGuessable($value, $phone, $username)) {
                $fail(self::GUESSABLE);
            }
        }];
    }

    public static function isGuessable(string $password, ?string $phone, ?string $username): bool
    {
        $password = strtolower(Digits::toAscii($password));
        $phone = substr($phone ?? '', -9);

        // The phone may be written in groups. A shorter value is invalid, and is reported by its own rule.
        return (strlen($phone) === 9 && str_contains(preg_replace('/[^0-9]/', '', $password), $phone))
            || (strlen($username ?? '') >= 4 && str_contains($password, $username));
    }

    /**
     * Counts a failure before it compares, and takes it back if the password is right, so that parallel guesses
     * cannot exceed the limit. Without a user or a password it compares with a hash that nothing fits, which costs the same.
     *
     * @param  string  $whom  whose failures are counted together
     */
    public static function check(?User $user, string $password, string $whom): bool
    {
        $giveBack = RateLimit::take([
            ['password-failures', $whom, config('medova.limits.password_failures_per_account_per_15_minutes'), 900],
            ['password-failures-by', ClientKey::current() ?? 'unknown', config('medova.limits.password_failures_per_client_per_15_minutes'), 900],
        ]);

        if (! Hash::check($password, $user->password ?? self::impossibleHash())) {
            return false;
        }
        $giveBack();

        return true;
    }

    /** The settings are those of a new hash, because they decide how long a comparison takes. The rest is constant. */
    private static function impossibleHash(): string
    {
        ['memory' => $memory, 'time' => $time, 'threads' => $threads] = config('hashing.argon');

        return "\$argon2id\$v=19\$m=$memory,t=$time,p=$threads\$".str_repeat('A', 22).'$'.str_repeat('A', 43);
    }
}
