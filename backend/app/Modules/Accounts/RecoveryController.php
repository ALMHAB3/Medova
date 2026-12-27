<?php

namespace App\Modules\Accounts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class RecoveryController
{
    use VerifiesCodes;

    public function __construct(private readonly Recovery $recovery) {}

    public function start(Request $request): JsonResponse
    {
        $data = $request->validate(['app' => User::KIND_RULES, 'login' => ['bail', 'required', 'string', 'max:254']]);

        return response()->json(['challenge_id' => $this->recovery->start($data['app'], $data['login'])], 202);
    }

    public function complete(Request $request): Response
    {
        $data = $this->validateCode($request, ['app' => User::KIND_RULES, 'password' => Passwords::LENGTH]);
        $this->recovery->complete($data['app'], $data['challenge_id'], $data['code'], $data['password']);

        return response()->noContent();
    }
}
