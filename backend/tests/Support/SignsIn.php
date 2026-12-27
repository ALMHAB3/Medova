<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;

/** Fake people only. Use together with RegistersPatients, whose patient is test_user on the device REGISTERED. */
trait SignsIn
{
    protected const REGISTERED = '01900000-0000-4000-8000-0000000000d1';

    protected const NEW_DEVICE = '01900000-0000-4000-8000-0000000000d2';

    protected const PASSWORD = 'long enough secret';

    protected const NEW_PASSWORD = 'another good secret';

    /** @param  array<string, mixed>  $change */
    protected function login(array $change = []): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/login', $change + [
            'app' => 'patient', 'login' => '0910000001', 'password' => self::PASSWORD, 'device_id' => self::REGISTERED,
        ]);
    }

    /** Asks for a code and returns the challenge id. */
    protected function recover(string $login = '0910000001', string $app = 'patient'): string
    {
        return $this->as(null)->postJson('/api/v1/auth/recover', ['app' => $app, 'login' => $login])->assertStatus(202)->json('challenge_id');
    }

    protected function completeRecovery(string $challenge, ?string $code = null, string $password = self::NEW_PASSWORD, string $app = 'patient'): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/recover/complete', ['app' => $app, 'challenge_id' => $challenge, 'code' => $code ?? $this->sender->lastCode(), 'password' => $password]);
    }

    protected function changePassword(string $token, string $current = self::PASSWORD, string $new = self::NEW_PASSWORD): TestResponse
    {
        return $this->as($token)->postJson('/api/v1/auth/password', ['current' => $current, 'new' => $new]);
    }

    protected function addContact(string $token, string $channel, string $to, string $password = self::PASSWORD): TestResponse
    {
        return $this->as($token)->postJson('/api/v1/auth/contacts', ['channel' => $channel, 'to' => $to, 'password' => $password]);
    }

    protected function confirmContact(string $token, string $challenge, ?string $code = null): TestResponse
    {
        return $this->as($token)->postJson('/api/v1/auth/contacts/verify', ['challenge_id' => $challenge, 'code' => $code ?? $this->sender->lastCode()]);
    }

    /** Each call is a new request, but the guard would otherwise remember the previous user. */
    protected function as(SignedIn|string|null $who): static
    {
        Auth::forgetGuards();
        $organization = $who instanceof SignedIn ? $who->organization : null;
        $token = $who instanceof SignedIn ? $who->token : $who;
        $organization === null ? $this->withoutHeader('X-Organization-Id') : $this->withHeader('X-Organization-Id', $organization);

        return $token === null ? $this->withoutToken() : $this->withToken($token);
    }

    protected function assertSignedIn(string $token): void
    {
        $this->as($token)->getJson('/api/v1/me')->assertOk();
    }

    protected function assertSignedOut(string $token): void
    {
        $this->as($token)->getJson('/api/v1/me')->assertStatus(401);
    }

    /** What was sent since the last call, without what the patients of the test needed to register. */
    protected function takeNotices(): array
    {
        [$notices, $this->sender->notices] = [$this->sender->notices, []];

        return $notices;
    }

    /** @return list<array{string, string, ?string, ?string}> outcome, action, actor, subject */
    protected function audit(string $like = '%'): array
    {
        return $this->owner()->table('audit_logs')->where('action', 'like', $like)->orderBy('occurred_at')->get()
            ->map(fn ($e) => [$e->outcome, $e->action, $e->actor_user_id, $e->subject_id])->all();
    }

    protected function userId(string $username = 'test_user'): string
    {
        return $this->owner()->table('users')->where('username', $username)->value('id');
    }

    /** Uses the real queue, which survives the request, instead of running jobs at once. */
    protected function useRedisQueue(): void
    {
        config(['queue.default' => 'redis']);
    }

    protected function runQueue(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    }
}
