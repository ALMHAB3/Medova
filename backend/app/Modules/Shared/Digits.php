<?php

namespace App\Modules\Shared;

final class Digits
{
    /** Turns Arabic-Indic and Persian digits into 0-9. */
    public static function toAscii(string $text): string
    {
        return str_replace(
            [...mb_str_split('٠١٢٣٤٥٦٧٨٩'), ...mb_str_split('۰۱۲۳۴۵۶۷۸۹')],
            [...range('0', '9'), ...range('0', '9')],
            $text,
        );
    }
}
