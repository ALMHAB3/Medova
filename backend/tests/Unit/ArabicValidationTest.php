<?php

namespace Tests\Unit;

use Illuminate\Support\Arr;
use PHPUnit\Framework\TestCase;

class ArabicValidationTest extends TestCase
{
    /** A framework update that adds a rule fails here instead of showing its raw key to users. */
    public function test_every_validation_message_is_translated_with_the_same_placeholders(): void
    {
        $root = dirname(__DIR__, 2);
        $english = Arr::dot(Arr::except(require $root.'/vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php', ['custom', 'attributes']));
        $arabic = Arr::dot(require $root.'/lang/ar/validation.php');

        foreach ($english as $key => $message) {
            $this->assertArrayHasKey($key, $arabic);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic[$key], $key);
            $this->assertSame($this->placeholders($message), $this->placeholders($arabic[$key]), $key);
        }
    }

    /** @return list<string> */
    private function placeholders(string $message): array
    {
        preg_match_all('/:[a-z]+/', $message, $m);
        $found = array_values(array_unique($m[0]));
        sort($found);

        return $found;
    }
}
