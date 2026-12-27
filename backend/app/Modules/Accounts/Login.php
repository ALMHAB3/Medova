<?php

namespace App\Modules\Accounts;

final class Login
{
    /** The only way a token is made. Its text is shown once; the database keeps a hash. The name is the device. */
    public static function issueToken(User $user, string $deviceId): string
    {
        $expires = $user->kind === 'staff' ? now()->addHours(12) : now()->addDays(90);

        return $user->createToken($deviceId, ['*'], $expires)->plainTextToken;
    }
}
