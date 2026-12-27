<?php

namespace App\Modules\Shared;

use Illuminate\Http\Request;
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

    /** Before validation. What is not a text stays as it is, for the rules to refuse. */
    public static function normalizeInput(Request $request, string ...$fields): void
    {
        foreach ($fields as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => self::normalize($request->input($field))]);
            }
        }
    }

    /** @return list<string> for the name of a place, an institution or a substance */
    public static function nameRules(int $max): array
    {
        return ['bail', 'required', ...self::rules($max)];
    }

    /** @return list<string> at least one letter, and nothing invisible */
    public static function rules(int $max): array
    {
        return ['string', 'min:2', 'regex:/^(?=.*\p{L})\P{C}+$/Du', "max:$max"];
    }
}
