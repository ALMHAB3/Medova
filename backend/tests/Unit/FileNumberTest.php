<?php

namespace Tests\Unit;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\FileNumber;
use PHPUnit\Framework\TestCase;

class FileNumberTest extends TestCase
{
    public function test_generated_numbers_are_valid(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $number = FileNumber::generate();
            $this->assertMatchesRegularExpression('/^MDV-[0-9]{10}$/D', $number);
            $this->assertTrue(FileNumber::isValid($number), $number);
        }
    }

    public function test_the_check_digit_is_luhn(): void
    {
        $this->assertTrue(FileNumber::isValid('MDV-1234567897')); // A published Luhn example.

        foreach (range(0, 9) as $digit) {
            $this->assertSame($digit === 7, FileNumber::isValid("MDV-123456789$digit"));
        }
    }

    public function test_one_wrong_digit_is_found(): void
    {
        $number = 'MDV-1234567897';

        for ($i = 4; $i < 14; $i++) {
            $this->assertFalse(FileNumber::isValid(substr_replace($number, (string) (($number[$i] + 1) % 10), $i, 1)));
        }
    }

    public function test_other_shapes_are_invalid(): void
    {
        foreach (['', '1234567897', 'mdv-1234567897', 'MDV-123456789', "MDV-1234567897\n", 'MDV-12345678970'] as $number) {
            $this->assertFalse(FileNumber::isValid($number), $number);
        }
    }

    public function test_ways_of_typing_are_one_number(): void
    {
        foreach (['MDV-1234567897', 'mdv1234567897', ' MDV 123-456 7897 ', '1234567897', 'MDV-١٢٣٤٥٦٧٨٩٧', "\u{200F}MDV–۱۲۳۴۵۶۷۸۹۷"] as $typed) {
            $this->assertSame('MDV-1234567897', FileNumber::normalize($typed), $typed);
        }
    }

    public function test_a_mistyped_number_is_refused(): void
    {
        foreach (['', 'MDV', '1234567898', '123456789', '12345678970', 'ABC-1234567897', 'MDV-MDV-1234567897'] as $typed) {
            try {
                FileNumber::normalize($typed);
                $this->fail($typed);
            } catch (ApiError $e) {
                $this->assertSame(['invalid_file_number', 422], [$e->errorCode, $e->status]);
            }
        }
    }
}
