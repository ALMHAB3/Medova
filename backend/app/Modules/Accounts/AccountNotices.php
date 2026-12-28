<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\RateLimit;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Tells the owner of an account what happened to it. */
final class AccountNotices
{
    /**
     * @param  string  $account  patient or staff: the same phone may have an account of each kind
     * @param  ?string  $organization  the name of the institution, for a notice about work in one
     */
    public static function text(string $notice, string $account, ?string $organization = null): string
    {
        return __("notices.$notice", ['account' => match ($account) {
            'patient' => 'حساب المريض',
            'staff' => 'حساب العمل',
        }, 'organization' => $organization ?? '']);
    }

    /**
     * Sends to every contact that is verified in $user, which must be as it was before the change: so a replaced
     * contact hears of it too. A queued job sends after the commit, and nothing that fails here stops the action.
     *
     * @param  string  $what  a key of lang/ar/notices.php
     */
    public static function securityChanged(User $user, string $what): void
    {
        self::send($user, $what, null, [self::limit("$user->id:$what")]);
    }

    /**
     * The same, for what a manager may cause. Each institution has a limit of its own, and all together have one that
     * does not count what is about the security of the account.
     */
    public static function aboutWork(User $user, string $what, Workplace $workplace): void
    {
        self::send($user, $what, $workplace->plainName(), [
            self::limit("$user->id:$what:$workplace->id"),
            ['institution-notices', $user->id, config('medova.limits.institution_notices_per_account_per_hour'), 3600],
        ]);
    }

    /** @return array{string, string, int, int} */
    private static function limit(string $whom): array
    {
        return ['notices', $whom, config('medova.limits.notices_per_account_and_kind_per_hour'), 3600];
    }

    /** @param  list<array{string, string, int, int}>  $limits */
    private static function send(User $user, string $what, ?string $organization, array $limits): void
    {
        Actor::ensureActive(); // Without a transaction to wait for, a queue that is down would fail the action.

        try {
            RateLimit::take($limits);
        } catch (TooManyRequestsHttpException|ApiError) {
            return; // The owner has had enough of these to know, or the queue is down as well.
        }
        self::dispatch($user, $what, $organization);
    }

    /** For a command, outside any transaction, that limits its notices itself. A queue that is down is an error, so that it can try again. */
    public static function now(User $user, string $what): void
    {
        self::dispatch($user, $what, null);
    }

    private static function dispatch(User $user, string $what, ?string $organization): void
    {
        foreach (['sms', 'email'] as $channel) {
            $column = User::contactColumn($channel);

            if ($user->{"{$column}_verified_at"} !== null) {
                SendNotice::dispatch($channel, $user->$column, $what, $user->kind, $organization);
            }
        }
    }
}
