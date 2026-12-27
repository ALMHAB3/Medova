<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\RateLimit;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Tells the owner of an account what happened to it. */
final class AccountNotices
{
    /** @param  string  $account  patient or staff: the same phone may have an account of each kind */
    public static function text(string $notice, string $account): string
    {
        return __("notices.$notice", ['account' => match ($account) {
            'patient' => 'حساب المريض',
            'staff' => 'حساب العمل',
        }]);
    }

    /**
     * Sends to every contact that is verified in $user, which must be as it was before the change: so a replaced
     * contact hears of it too. A queued job sends after the commit, and nothing that fails here stops the action.
     *
     * @param  string  $what  a key of lang/ar/notices.php
     */
    public static function securityChanged(User $user, string $what): void
    {
        Actor::ensureActive(); // Without a transaction to wait for, a queue that is down would fail the action.

        try {
            RateLimit::take([['notices', "$user->id:$what", config('medova.limits.notices_per_account_and_kind_per_hour'), 3600]]);
        } catch (TooManyRequestsHttpException|ApiError) {
            return; // The owner has had enough of these to know, or the queue is down as well.
        }

        foreach (['sms', 'email'] as $channel) {
            $column = User::contactColumn($channel);

            if ($user->{"{$column}_verified_at"} !== null) {
                SendNotice::dispatch($channel, $user->$column, $what, $user->kind);
            }
        }
    }
}
