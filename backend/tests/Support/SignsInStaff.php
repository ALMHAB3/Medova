<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

/** Fake people only. Use together with SignsIn. */
trait SignsInStaff
{
    /** An account that has accepted its invitation. Returns its id. */
    protected function staff(string $phone, ?string $role = null, array $change = []): string
    {
        $id = $this->owner()->scalar('select uuidv7()');
        $this->owner()->table('users')->insert($change + ['id' => $id, 'kind' => 'staff', 'phone' => $phone, 'phone_verified_at' => now(), 'password' => Hash::make(self::PASSWORD)]);

        if ($role !== null) {
            $this->owner()->table('platform_roles')->insert(['user_id' => $id, 'role' => $role]);
        }

        return $id;
    }

    /** @param  array<string, mixed>  $change */
    protected function staffLogin(string $phone, array $change = []): TestResponse
    {
        return $this->login($change + ['app' => 'staff', 'login' => $phone]);
    }

    /** A session that needs no second factor any more, for tests of something else. */
    protected function passedLogin(string $phone, array $change = []): string
    {
        $token = $this->staffLogin($phone, $change)->assertOk()->json('token');
        $this->owner()->table('personal_access_tokens')->where('id', strstr($token, '|', true))->update(['two_factor_passed_at' => now()]);

        return $token;
    }

    protected function twoFactor(string $token, string $step, array $data = []): TestResponse
    {
        return $this->as($token)->postJson("/api/v1/auth/two-factor/$step", $data);
    }

    /**
     * Sets up two-factor as an app would, with the code of the current time step.
     *
     * @return array{string, list<string>} secret and recovery codes
     */
    protected function setUpTwoFactor(string $token, array $data = []): array
    {
        $secret = $this->startTwoFactor($token, $data);

        return [$secret, $this->twoFactor($token, 'confirm', ['code' => $this->totp($secret)])->assertOk()->json('recovery_codes')];
    }

    protected function startTwoFactor(string $token, array $data = []): string
    {
        parse_str(parse_url($this->twoFactor($token, 'setup', $data)->assertOk()->json('otpauth_url'), PHP_URL_QUERY), $query);

        return $query['secret'];
    }

    /** @param  int  $steps  of 30 seconds, from now */
    protected function totp(string $secret, int $steps = 0): string
    {
        return (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30) + $steps);
    }

    protected function wrongTotp(string $secret): string
    {
        $right = array_map(fn (int $steps) => $this->totp($secret, $steps), range(-2, 2));

        return array_values(array_diff(['000000', '000001', '000002', '000003', '000004', '000005'], $right))[0];
    }
}
