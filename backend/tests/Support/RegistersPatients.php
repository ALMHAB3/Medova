<?php

namespace Tests\Support;

use App\Modules\Accounts\CodeSender;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use RuntimeException;

/** Fake people only. Use together with CommitsData. */
trait RegistersPatients
{
    protected FakeCodeSender $sender;

    protected function setUpRegistersPatients(): void
    {
        $this->sender = new FakeCodeSender;
        $this->app->instance(CodeSender::class, $this->sender);

        if (config('database.redis.default.database') !== '2') {
            throw new RuntimeException('Tests must use Redis database 2.');
        }
        Redis::flushdb();
    }

    /** @return array<string, mixed> */
    protected function form(array $change = []): array
    {
        return $change + [
            'first_name' => 'تجربة',
            'father_name' => 'عبد الاختبار',
            'family_name' => 'المثال',
            'birth_date' => '1990-05-31',
            'sex' => 'female',
            'phone' => '0910000001',
            'username' => 'test_user',
            'email' => 'test@example.com',
            'password' => 'long enough secret',
            'channel' => 'sms',
            'device_id' => '01900000-0000-4000-8000-0000000000d1',
        ];
    }

    protected function register(array $change = []): TestResponse
    {
        return $this->postJson('/api/v1/auth/register', $this->form($change));
    }

    /** Registers and returns the challenge id. */
    protected function challenge(array $change = []): string
    {
        return $this->register($change)->assertStatus(202)->json('challenge_id');
    }

    protected function verify(string $challenge, ?string $code = null): TestResponse
    {
        return $this->postJson('/api/v1/auth/register/verify', ['challenge_id' => $challenge, 'code' => $code ?? $this->sender->lastCode()]);
    }

    /** Registers, verifies and returns the token. */
    protected function patient(array $change = []): string
    {
        return $this->verify($this->challenge($change))->assertStatus(201)->json('token');
    }

    protected function wrongCode(): string
    {
        return $this->sender->lastCode() === '000000' ? '000001' : '000000';
    }
}
