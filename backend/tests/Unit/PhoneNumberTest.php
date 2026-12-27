<?php

namespace Tests\Unit;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    #[DataProvider('sameNumber')]
    public function test_formats_are_one_number(string $in): void
    {
        $this->assertSame('+218912345678', PhoneNumber::normalize($in));
    }

    /** @return list<array{string}> */
    public static function sameNumber(): array
    {
        return [
            ['0912345678'], ['091 234 5678'], ['91-2345678'], ['+218912345678'], ['00218912345678'], ['٠٩١٢٣٤٥٦٧٨'],
            ['۰۹۱۲۳۴۵۶۷۸'], ['+٢١٨ ٩١ ٢٣٤ ٥٦٧٨'], ['218912345678'], ['+218 (0)91 234.5678'], ['091/234/5678'], ['091–234—5678'], ["\u{202A}+218 91\u{00A0}2345678\u{202C}"],
        ];
    }

    #[DataProvider('notLibyanMobile')]
    public function test_anything_else_is_refused(string $in): void
    {
        try {
            PhoneNumber::normalize($in);
            $this->fail("$in was accepted.");
        } catch (ApiError $e) {
            $this->assertSame(['invalid_phone', 422], [$e->errorCode, $e->status]);
        }
    }

    /** @return list<array{string}> */
    public static function notLibyanMobile(): array
    {
        return [[''], ['091234567'], ['09123456789'], ['0212345678'], ['+20912345678'], ['+0912345678'], ['091234567x'], ['0912345678/1'], ["\xFF"], ['९१२३४५६७८']];
    }
}
