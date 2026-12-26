<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MalformedInputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::any('/api/v1/_echo', fn (Request $r) => ['input' => $r->input()]);
        Route::get('/api/v1/_echo/{part}', fn (string $part) => ['part' => $part]);
    }

    #[DataProvider('badJson')]
    public function test_malformed_json_is_a_bad_request(string $body): void
    {
        $this->assertBadRequest($this->sendJson($body));
    }

    /** @return array<string, array{string}> */
    public static function badJson(): array
    {
        return [
            'broken' => ['{"a":'],
            'spaces only' => ['  '],
            'invalid UTF-8 value' => ["{\"a\":\"\xFF\"}"],
            'invalid UTF-8 key' => ["{\"\xFF\":1}"],
            'nested invalid UTF-8 key' => ["{\"a\":{\"\xFF\":{\"b\":1}}}"],
            'half a surrogate pair' => ['{"a":"\ud800"}'],
            'NUL value' => ['{"a":"x\u0000y"}'],
            'NUL key' => ['{"x\u0000y":1}'],
            'nested NUL value' => ['{"a":[{"b":"\u0000"}]}'],
            'nested NUL key holding an array' => ['{"a":{"\u0000b":{"c":1}}}'],
            'NUL in a bare string' => ['"\u0000"'],
            'too deep' => [str_repeat('[', 600).str_repeat(']', 600)],
        ];
    }

    /** @param  array<mixed>  $data */
    #[DataProvider('badData')]
    public function test_malformed_form_and_query_are_bad_requests(array $data): void
    {
        $this->assertBadRequest($this->post('/api/v1/_echo', $data));
        $this->assertBadRequest($this->get('/api/v1/_echo?'.http_build_query($data)));
        $this->assertBadRequest($this->call('POST', '/api/v1/_echo', server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: http_build_query($data)));
    }

    /** @return array<string, array{array<mixed>}> */
    public static function badData(): array
    {
        return [
            'invalid UTF-8 value' => [['a' => "\xFF"]],
            'invalid UTF-8 key' => [["b\xFF" => 'x']],
            'nested invalid UTF-8 key holding an array' => [['a' => ["b\xFF" => ['c' => 'x']]]],
            'NUL value' => [['a' => "x\0y"]],
            'NUL key holding an array' => [['a' => ["b\0" => ['c' => 'x']]]],
        ];
    }

    public function test_malformed_path_and_file_name_are_bad_requests(): void
    {
        $this->assertBadRequest($this->get('/api/v1/_echo/%FF'));
        $this->assertBadRequest($this->get('/api/v1/_echo/%00'));
        $this->assertBadRequest($this->get('/api/v1/%FF'));
        $this->assertBadRequest($this->post('/api/v1/_echo', ['f' => [UploadedFile::fake()->create("a\xFF.pdf")]]));
    }

    public function test_well_formed_input_passes(): void
    {
        $this->sendJson('')->assertOk()->assertExactJson(['input' => []]);
        $this->sendJson('{"اسم":{"أ":["قيمة",1,null,true]}}')->assertOk()->assertExactJson(['input' => ['اسم' => ['أ' => ['قيمة', 1, null, true]]]]);
        $this->post('/api/v1/_echo', ['اسم' => 'قيمة'])->assertOk()->assertExactJson(['input' => ['اسم' => 'قيمة']]);
        $this->get('/api/v1/_echo?a='.rawurlencode('قيمة'))->assertOk()->assertExactJson(['input' => ['a' => 'قيمة']]);
        $this->get('/api/v1/_echo/'.rawurlencode('قيمة'))->assertOk()->assertExactJson(['part' => 'قيمة']);
        $this->post('/api/v1/_echo', ['f' => UploadedFile::fake()->create('تقرير.pdf')])->assertOk();
    }

    private function sendJson(string $body): TestResponse
    {
        return $this->call('POST', '/api/v1/_echo', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
    }

    private function assertBadRequest(TestResponse $response): void
    {
        $response->assertStatus(400)->assertExactJson(['error' => ['code' => 'bad_request', 'message' => 'الطلب غير صحيح.']]);
    }
}
