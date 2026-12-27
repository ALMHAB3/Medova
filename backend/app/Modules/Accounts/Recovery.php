<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/** A new password for whoever holds a verified phone or email of the account. */
final class Recovery
{
    public function __construct(private readonly VerificationCodes $codes) {}

    /** Returns the challenge id. The same for every login: whether it exists is looked up later, by the job. */
    public function start(string $kind, string $login): string
    {
        [$channel, $to] = Contact::fromLogin($login);
        $challengeId = $this->codes->reserve(self::purpose($kind), $channel, $to);
        SendRecoveryCode::dispatch($challengeId, $kind, $channel, $to);

        return $challengeId;
    }

    /** One of its own for each kind of account, so that neither uses up the sends of the other. */
    public static function purpose(string $kind): string
    {
        return "{$kind}_recovery";
    }

    /** Ends every session and gives none: the login that follows is a normal one. */
    public function complete(string $kind, string $challengeId, string $code, string $password): void
    {
        try {
            $payload = $this->codes->consume($challengeId, self::purpose($kind), $code, fn (array $payload) => $this->refuseGuessable($payload['user_id'], $password));

            $this->setPassword($payload, Hash::make($password));
        } catch (InvalidCode $e) {
            // After the response, because the time it takes would tell that the account exists.
            defer(function () use ($e) {
                if ($userId = $e->payload['user_id'] ?? null) {
                    Actor::run(null, null, fn () => Audit::denied('recovery_failed', null, 'invalid_code', 'user', $userId));
                }
            }, always: true);

            throw $e;
        }
    }

    /** @param  array<string, string>  $payload */
    private function setPassword(array $payload, string $hash): void
    {
        Actor::run($payload['user_id'], null, function () use ($payload, $hash) {
            $user = User::lock($payload['user_id']);

            // The code was sent for the password and contacts of that moment.
            if ($user->credentialsHash() !== $payload['credentials']) {
                throw new InvalidCode($payload);
            }

            User::query()->whereKey($user->id)->update(['password' => $hash]);
            Sessions::endAll($user);
            Audit::allowed('password_recovered');
            AccountNotices::securityChanged($user, 'password_recovered');
        });
    }

    /** Only whoever has the right code gets here, so this tells nobody else about the phone or username. */
    private function refuseGuessable(string $userId, string $password): void
    {
        $user = User::query()->findOrFail($userId);

        if (Passwords::isGuessable($password, $user->phone, $user->username)) {
            throw ValidationException::withMessages(['password' => Passwords::GUESSABLE]);
        }
    }
}
