<?php

namespace App\Modules\Shared;

use Illuminate\Support\Facades\Crypt;

/** For values with few possibilities, such as phones and codes: a plain hash could be reversed by trying them all. */
final class KeyedHash
{
    /** Each kind has a key of its own, derived from APP_KEY. */
    public static function of(string $kind, string $value): string
    {
        return hash_hmac('sha256', $value, hash_hkdf('sha256', Crypt::getKey(), 32, "medova.$kind"));
    }
}
