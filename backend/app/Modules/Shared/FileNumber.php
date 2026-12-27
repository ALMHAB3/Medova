<?php

namespace App\Modules\Shared;

/** A patient's file number: MDV-, nine random digits and a Luhn check digit that catches typing mistakes. */
final class FileNumber
{
    public static function generate(): string
    {
        $digits = sprintf('%09d', random_int(0, 999_999_999));

        return 'MDV-'.$digits.(10 - self::sum($digits.'0') % 10) % 10;
    }

    public static function isValid(string $number): bool
    {
        return preg_match('/^MDV-[0-9]{10}$/D', $number) === 1 && self::sum(substr($number, 4)) % 10 === 0;
    }

    private static function sum(string $digits): int
    {
        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $position => $digit) {
            $sum += $position % 2 ? array_sum(str_split((string) ($digit * 2))) : (int) $digit;
        }

        return $sum;
    }
}
