<?php

namespace App\Modules\Shared;

final class PhoneNumber
{
    /** Every way of writing one Libyan mobile number gives the same +2189########. */
    public static function normalize(string $input): string
    {
        // \p{Cf} is the invisible direction marks that come along when a number is copied from Arabic text.
        $digits = preg_replace('/[\p{Z}\p{Cf}\p{Pd}\s().\/]+/u', '', Digits::toAscii($input));

        if (! preg_match('/^(?:(?:\+|00)?218)?0?(9[0-9]{8})$/D', $digits ?? '', $match)) {
            throw new ApiError('invalid_phone', 'اكتب رقم هاتف محمول ليبي صحيحًا، مثل 0912345678.', 422);
        }

        return '+218'.$match[1];
    }
}
