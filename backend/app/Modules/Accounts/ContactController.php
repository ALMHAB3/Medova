<?php

namespace App\Modules\Accounts;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ContactController
{
    use VerifiesCodes;

    public function __construct(private readonly Contacts $contacts) {}

    public function start(Request $request): JsonResponse
    {
        ['channel' => $channel, 'password' => $password] = $request->validate([
            'channel' => ['bail', 'required', 'string', 'in:sms,email'],
            'password' => ['bail', 'required', 'string', 'max:128'],
        ]);

        if (is_string($request->input('to'))) {
            $request->merge(['to' => Contact::normalize($channel, $request->input('to'))]);
        }
        ['to' => $to] = $request->validate(['to' => ['bail', 'required', ...Contact::rules($channel)]]);

        return response()->json(['challenge_id' => $this->contacts->start($request->user(), $channel, $to, $password)], 202);
    }

    public function confirm(Request $request): Response
    {
        $data = $this->validateCode($request);
        $this->contacts->confirm($request->user(), $data['challenge_id'], $data['code']);

        return response()->noContent();
    }
}
