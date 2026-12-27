<?php

namespace Tests\Unit;

use Tests\TestCase;

class NoticesTest extends TestCase
{
    public function test_every_notice_has_an_arabic_text_without_a_code_or_placeholder(): void
    {
        $texts = require lang_path('ar/notices.php');

        $kinds = ['account_exists', 'new_device', 'password_changed', 'password_recovered', 'phone_confirmed', 'phone_changed', 'email_confirmed', 'email_changed'];
        $this->assertSame($kinds, array_keys($texts));
        foreach ($texts as $text) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $text);
            $this->assertDoesNotMatchRegularExpression('/[:a-z0-9]/i', $text);
        }
    }
}
