<?php

namespace Tests\Unit;

use App\Modules\Accounts\AccountNotices;
use Tests\TestCase;

class NoticesTest extends TestCase
{
    /** The same phone may have both, so each says which account it is about. */
    public function test_every_notice_has_an_arabic_text_without_a_code_or_placeholder(): void
    {
        $texts = require lang_path('ar/notices.php');

        $kinds = ['account_exists', 'new_device', 'password_changed', 'password_recovered', 'phone_confirmed', 'phone_changed', 'email_confirmed', 'email_changed', 'two_factor_changed', 'two_factor_reset', 'two_factor_failures', 'recovery_code_used', 'platform_role_granted', 'manager_appointed', 'manager_role_ended', 'staff_added', 'staff_role_ended', 'security_alert', 'administrator_restored'];
        $this->assertSame($kinds, array_keys($texts));
        foreach ($kinds as $kind) {
            $text = AccountNotices::text($kind, 'staff', 'مؤسسة الاختبار');
            $this->assertStringContainsString('حساب العمل', $text);
            $this->assertStringContainsString('حساب المريض', AccountNotices::text($kind, 'patient'));
            $this->assertSame(str_starts_with($kind, 'staff_'), str_contains($text, '«مؤسسة الاختبار»'));
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $text);
            $this->assertDoesNotMatchRegularExpression('/[:a-z0-9]/i', $text);
        }
    }

    /** Whoever could bind an app knows the password, and cannot be shut out by changing it in a session. */
    public function test_a_new_authenticator_sends_the_owner_to_recovery_and_support(): void
    {
        $this->assertStringContainsString('فاستعد حسابك الآن من شاشة الدخول ثم تواصل مع الدعم', AccountNotices::text('two_factor_changed', 'staff'));
    }

    /** Whoever added a contact of their own can recover through it, so a new password alone does not stop them. */
    public function test_the_notices_of_a_contact_send_the_owner_to_support(): void
    {
        foreach (['phone_confirmed', 'phone_changed', 'email_confirmed', 'email_changed'] as $kind) {
            $this->assertStringContainsString('الدعم الآن', AccountNotices::text($kind, 'patient'));
        }
        $this->assertStringContainsString('فغيّر كلمة المرور ثم تواصل مع الدعم الآن', AccountNotices::text('email_confirmed', 'patient'));
    }
}
