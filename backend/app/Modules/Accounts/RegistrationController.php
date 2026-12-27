<?php

namespace App\Modules\Accounts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RegistrationController
{
    use VerifiesCodes;

    public function __construct(private readonly Registration $registration) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        return response()->json(['challenge_id' => $this->registration->start($request->validated())], 202);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $this->validateCode($request);
        $account = $this->registration->complete($data['challenge_id'], $data['code']);

        return response()->json(['token' => $account['token'], 'patient' => ['file_number' => $account['file_number']]], 201);
    }
}
