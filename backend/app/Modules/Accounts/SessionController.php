<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Audit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SessionController
{
    /** @return array<string, string> */
    public function login(Request $request): array
    {
        $data = $request->validate([
            'app' => User::KIND_RULES,
            'login' => ['bail', 'required', 'string', 'max:254'],
            'password' => ['bail', 'required', 'string', 'max:128'],
            'device_id' => ['bail', 'required', 'string', 'uuid'],
        ]);

        return Login::attempt($data['app'], $data['login'], $data['password'], $data['device_id']);
    }

    /** @return array{sessions: list<array<string, mixed>>} */
    public function index(Request $request): array
    {
        return ['sessions' => Sessions::list($request->user())];
    }

    public function logout(Request $request): Response
    {
        return $this->destroy($request, $request->user()->currentAccessToken()->id);
    }

    public function destroy(Request $request, string $id): Response
    {
        abort_unless(Sessions::end($request->user(), $id), 404);
        Audit::allowed('session_revoked', null, 'session', $id);

        return response()->noContent();
    }

    public function changePassword(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'current' => ['bail', 'required', 'string', 'max:128'],
            'new' => Passwords::rules($user->phone, $user->username),
        ]);
        PasswordChange::handle($user, $data['current'], $data['new']);

        return response()->noContent();
    }
}
