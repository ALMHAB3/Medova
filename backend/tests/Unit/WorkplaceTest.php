<?php

namespace Tests\Unit;

use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\Workplace;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WorkplaceTest extends TestCase
{
    /** The name goes into messages, where a phone would make a link of anything that looks like one. */
    #[TestWith(['عيادة د. سالم', 'عيادة د. سالم'])]
    #[TestWith(['عيادة evil.example/x', 'عيادة evil example x'])]
    #[TestWith(['عيادة https://evil.example', 'عيادة https evil example'])]
    #[TestWith(['عيادة موقع.شركة', 'عيادة موقع شركة'])]
    #[TestWith(['عيادة a@evil。example', 'عيادة a evil example'])]
    #[TestWith(["عيادة\n«أخرى»\u{202E}\u{200B} :token", 'عيادة أخرى token'])]
    public function test_the_name_in_a_message_is_plain(string $name, string $plain): void
    {
        $this->assertSame($plain, (new Workplace('x', $name))->plainName());
    }

    public function test_a_long_name_is_cut(): void
    {
        $this->assertSame(61, mb_strlen((new Workplace('x', str_repeat('م', 120)))->plainName()));
    }

    public function test_the_text_of_an_invitation_names_the_institution_if_there_is_one(): void
    {
        $named = Invitations::text('ABCDE-FGHJK', 'عيادة الاختبار');
        $this->assertStringContainsString('«عيادة الاختبار»', $named);

        foreach ([$named, $other = Invitations::text('ABCDE-FGHJK', null)] as $text) {
            $this->assertSame(1, substr_count($text, 'ABCDE-FGHJK'));
            $this->assertDoesNotMatchRegularExpression('/[:a-z]{2,}|:[a-z]/', $text);
            $this->assertLessThan(200, mb_strlen($text));
        }
        $this->assertStringNotContainsString('«', $other);
    }
}
