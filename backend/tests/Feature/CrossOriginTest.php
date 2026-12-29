<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** The web application of the staff comes from the server's own origin. A page from anywhere else gets nothing to read. */
class CrossOriginTest extends TestCase
{
    #[TestWith(['https://elsewhere.example'])]
    #[TestWith(['http://localhost:3000'])]
    #[TestWith(['null'])]
    public function test_no_other_origin_is_allowed(string $origin): void
    {
        $answers = [
            $this->call('OPTIONS', '/api/v1/auth/login', server: ['HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,authorization,x-organization-id']),
            $this->getJson('/api/v1/health', ['Origin' => $origin])->assertOk(),
            $this->getJson('/api/v1/me', ['Origin' => $origin])->assertStatus(401),
        ];

        foreach ($answers as $answer) {
            $this->assertSame([], preg_grep('/^access-control-/i', $answer->headers->keys()));
        }
    }
}
