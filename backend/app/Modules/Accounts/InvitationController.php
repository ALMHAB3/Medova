<?php

namespace App\Modules\Accounts;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class InvitationController
{
    public function accept(Request $request): Response
    {
        $data = $request->validate([
            'token' => ['bail', 'required', 'string', 'max:100'],
            'password' => Passwords::LENGTH,
        ]);
        Invitations::accept($data['token'], $data['password']);

        return response()->noContent();
    }
}
