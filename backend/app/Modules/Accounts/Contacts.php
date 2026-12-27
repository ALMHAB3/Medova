<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Database\UniqueConstraintViolationException;

/** Confirms the phone or email of a signed-in user, or replaces it. */
final class Contacts
{
    public function __construct(private readonly VerificationCodes $codes) {}

    /** Returns the challenge id. If the contact belongs to another account of the same kind the answer is the same, and its owner is told. */
    public function start(User $user, string $channel, string $to, string $password): string
    {
        Actor::run($user->id, null, fn () => PasswordChange::confirmCurrent($user, $password));

        $owner = User::findByVerified($user->kind, $channel, $to);
        if ($owner?->id === $user->id) {
            throw new ApiError('contact_in_use', 'هذا الرقم أو البريد مؤكد في حسابك من قبل.', 422);
        }

        return $this->codes->issue(
            self::purpose($user),
            $channel,
            $to,
            ['user_id' => $user->id, 'channel' => $channel, 'to' => $to],
            $owner,
        );
    }

    public function confirm(User $user, string $challengeId, string $code): void
    {
        $contact = $this->codes->consume($challengeId, self::purpose($user), $code, function (array $payload) use ($user) {
            if ($payload['user_id'] !== $user->id) {
                throw new InvalidCode;
            }
        });

        try {
            Actor::run($user->id, null, fn () => $this->save(Sessions::lockUser($user), $contact['channel'], $contact['to']));
        } catch (UniqueConstraintViolationException) {
            // Another account confirmed it after the code was sent. The holder of the code may know.
            throw new ApiError('contact_taken', 'هذا الرقم أو البريد مؤكد في حساب آخر.', 422);
        }
    }

    /** Of its own, so that public requests, or the person's other account, cannot use up its sends. */
    private static function purpose(User $user): string
    {
        return "{$user->kind}_contact";
    }

    private function save(User $user, string $channel, string $to): void
    {
        $column = User::contactColumn($channel);
        $replaces = $user->{"{$column}_verified_at"} !== null && $to !== $user->$column;

        User::query()->whereKey($user->id)->update([$column => $to, "{$column}_verified_at" => now()]);

        if ($replaces) {
            Sessions::endOthers($user);
        }
        Audit::allowed($replaces ? 'contact_replaced' : 'contact_confirmed');
        AccountNotices::securityChanged($user, $column.($replaces ? '_changed' : '_confirmed'));
    }
}
