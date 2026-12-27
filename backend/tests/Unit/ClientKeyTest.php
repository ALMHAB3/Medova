<?php

namespace Tests\Unit;

use App\Modules\Shared\ClientKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ClientKeyTest extends TestCase
{
    #[DataProvider('addresses')]
    public function test_one_client_has_one_key(?string $ip, ?string $key): void
    {
        $this->assertSame($key, ClientKey::of($ip));
    }

    /** @return list<array{?string, ?string}> */
    public static function addresses(): array
    {
        return [
            ['203.0.113.7', '203.0.113.7'],
            ['::ffff:203.0.113.7', '203.0.113.7'],
            ['::ffff:cb00:7107', '203.0.113.7'],
            ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'],
            ['2001:DB8:1:2::1', '2001:db8:1:2::/64'],
            ['2001:db8:1:3::1', '2001:db8:1:3::/64'],
            [null, null],
            ['unix:', null],
        ];
    }
}
