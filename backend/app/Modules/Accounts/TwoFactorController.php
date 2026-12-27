<?php

namespace App\Modules\Accounts;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class TwoFactorController
{
    private const CODE = ['code' => ['bail', 'required', 'string', 'max:50']];

    /** @return array{otpauth_url: string} */
    public function setUp(Request $request): array
    {
        $data = $request->validate(['password' => ['bail', 'nullable', 'string', 'max:128']]);

        return ['otpauth_url' => TwoFactor::setUp($request->user(), $data['password'] ?? null)];
    }

    /** @return array{recovery_codes: list<string>} */
    public function confirm(Request $request): array
    {
        return ['recovery_codes' => TwoFactor::confirm($request->user(), $request->validate(self::CODE)['code'])];
    }

    public function verify(Request $request): Response
    {
        TwoFactor::verify($request->user(), $request->validate(self::CODE)['code']);

        return response()->noContent();
    }
}
