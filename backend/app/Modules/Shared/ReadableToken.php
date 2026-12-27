<?php

namespace App\Modules\Shared;

/** A random secret that people copy by hand, in Crockford's base32: no I, L, O or U, and 5 bits in each letter. */
final class ReadableToken
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** For example two groups of five: K7Q2M-X04TB. */
    public static function generate(int $groups, int $size): string
    {
        $group = fn () => implode('', array_map(fn () => self::ALPHABET[random_int(0, 31)], range(1, $size)));

        return implode('-', array_map($group, range(1, $groups)));
    }

    /** However it was typed: any case, spaces, hyphens, Arabic digits, or a letter that looks like a digit. */
    public static function normalize(string $typed): string
    {
        $token = preg_replace('/[\p{Z}\p{Cf}\p{Pd}\s]+/u', '', Digits::toAscii($typed));

        return strtr(strtoupper($token), ['O' => '0', 'I' => '1', 'L' => '1']);
    }
}
