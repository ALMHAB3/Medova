<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RegistrationController
{
    public function __construct(private readonly Registration $registration) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        return response()->json(['challenge_id' => $this->registration->start($request->validated())], 202);
    }

    public function verify(Request $request): JsonResponse
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Digits::toAscii($request->input('code'))]);
        }

        $data = $request->validate([
            'challenge_id' => ['bail', 'required', 'string', 'uuid'],
            'code' => ['bail', 'required', 'string', 'digits:6'],
        ]);
        $account = $this->registration->complete($data['challenge_id'], $data['code']);

        return response()->json(['token' => $account['token'], 'patient' => ['file_number' => $account['file_number']]], 201);
    }
}
