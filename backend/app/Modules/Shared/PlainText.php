<?php

namespace App\Modules\Shared;

use Normalizer;

/** A short text that people compare, such as the name of an institution. */
final class PlainText
{
    /** One spelling: ordinary letters for those that only look different, no tatweel or invisible signs, single spaces. */
    public static function normalize(string $text): string
    {
        $text = preg_replace(['/[\x{0640}\x{034F}\x{FE00}-\x{FE0F}\p{Cf}]+/u', '/[\p{Z}\s]+/u'], ['', ' '], Normalizer::normalize($text, Normalizer::FORM_KC));

        return trim(Normalizer::normalize($text, Normalizer::FORM_C)); // Again: a mark may now follow its letter.
    }
}
