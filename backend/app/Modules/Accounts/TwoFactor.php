<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\KeyedHash;
use App\Modules\Shared\RateLimit;
use App\Modules\Shared\ReadableToken;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PragmaRX\Google2FA\Google2FA;
use stdClass;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * The second step of staff: a code from an authenticator app, or a recovery code. Inside Actor::run for the user, except
 * reset. The database shows these tables only to their owner. That a session has passed is kept with the session.
 */
final class TwoFactor
{
    private const STEP_SECONDS = 30;

    private const FAILURES = 'two-factor-failures';

    private const WARNINGS = 'two-factor-warnings';

    private const FAILURE_SECONDS = 900;

    public static function isSetUp(User $user): bool
    {
        return self::row($user)?->secret !== null;
    }

    /**
     * Returns the address that the app shows as a QR code. Nothing changes until confirm, so an app that is in use
     * goes on working. To replace that one, the session must have passed and the password is asked again.
     */
    public static function setUp(User $user, ?string $password): string
    {
        $user = Sessions::lockUser($user);

        if (self::refuseUnpassedReplacement($user)) {
            PasswordChange::confirmCurrent($user, $password ?? '');
        }

        $secret = (new Google2FA)->generateSecretKey(32); // 160 bits.
        DB::table('two_factor_secrets')->upsert(['user_id' => $user->id, 'pending_secret' => Crypt::encryptString($secret)], 'user_id', ['pending_secret']);
        Audit::allowed('two_factor_setup_started');

        return (new Google2FA)->getQRCodeUrl('Medova', Contact::mask('sms', $user->phone), $secret);
    }

    /**
     * Puts the new app in use, ends the other sessions and passes this one.
     *
     * @return list<string> the recovery codes, which cannot be shown again
     */
    public static function confirm(User $user, string $code): array
    {
        $user = Sessions::lockUser($user);
        self::refuseUnpassedReplacement($user);
        $row = self::row($user);

        self::check(function () use ($user, $row, $code) {
            $step = self::matchingStep($row?->pending_secret, $code, null);

            return $step !== null && DB::table('two_factor_secrets')->where('user_id', $user->id)
                ->update(['secret' => $row->pending_secret, 'pending_secret' => null, 'last_used_step' => $step]);
        }, $user);

        $codes = array_map(fn () => ReadableToken::generate(2, 5), range(1, 10)); // 50 bits each.
        DB::table('two_factor_recovery_codes')->where('user_id', $user->id)->delete();
        DB::table('two_factor_recovery_codes')->insert(array_map(fn (string $code) => ['user_id' => $user->id, 'code_hash' => self::hash($user, $code)], $codes));

        Sessions::endOthers($user);
        Sessions::passTwoFactor($user);
        Audit::allowed('two_factor_changed');
        AccountNotices::securityChanged($user, 'two_factor_changed');

        return $codes;
    }

    /** Passes this session with a code of the app or a recovery code. Each works once. */
    public static function verify(User $user, string $code): void
    {
        $user = Sessions::lockUser($user);
        $isRecoveryCode = preg_match('/^[0-9]{6}$/D', ReadableToken::normalize($code)) !== 1;

        self::check(fn () => $isRecoveryCode ? self::useRecoveryCode($user, $code) : self::useAppCode($user, $code), $user);

        Sessions::passTwoFactor($user);
        Audit::allowed($isRecoveryCode ? 'recovery_code_used' : 'two_factor_passed');

        if ($isRecoveryCode) {
            AccountNotices::securityChanged($user, 'recovery_code_used');
        }
    }

    /**
     * For a person who lost both the app and the recovery codes. Inside Actor::run for an administrator, which the
     * database checks again. The password goes too: whoever stole it could otherwise be the first to set up a new app.
     * So the person starts again from an invitation, which the caller sends after the commit.
     *
     * @return User as it is now, for Invitations::send
     */
    public static function reset(User $person, User $administrator): User
    {
        if ($person->id === $administrator->id) {
            throw new ApiError('own_two_factor', 'لا يمكنك إلغاء تحققك بنفسك. اطلب ذلك من مدير آخر للمنصة.', 422);
        }

        // It also holds the person's row, so that no login, recovery or change of a contact can happen at the same moment.
        abort_unless(DB::scalar('select app.reset_staff_account(?)', [$person->id]), 404);
        $person = User::query()->findOrFail($person->id);
        Sessions::endAll($person);
        self::forgetFailures($person);
        Audit::allowed('two_factor_reset', null, 'user', $person->id);
        AccountNotices::securityChanged($person, 'two_factor_reset');

        return $person;
    }

    /** Inside Actor::run for the user, whose row must be locked. */
    public static function clear(User $user): void
    {
        DB::table('two_factor_secrets')->where('user_id', $user->id)->update(['secret' => null, 'pending_secret' => null, 'last_used_step' => null]);
        DB::table('two_factor_recovery_codes')->where('user_id', $user->id)->delete();
        self::forgetFailures($user);
    }

    /** Returns whether an app is in use. Whoever has only the password must not put another in its place. */
    private static function refuseUnpassedReplacement(User $user): bool
    {
        $isSetUp = self::isSetUp($user);

        if ($isSetUp && ! Sessions::hasPassedTwoFactor($user)) {
            throw self::required();
        }

        return $isSetUp;
    }

    public static function required(): ApiError
    {
        return new ApiError('two_factor_required', 'أكمل التحقق بخطوتين أولًا.', 403);
    }

    /**
     * Counts a failure before anything is compared, and takes it back if the code was right. The count is not part of
     * the transaction, so the rollback of a failed request leaves it. The lock on the user's row, which every caller
     * holds, makes the codes of one person come one after another.
     */
    private static function check(Closure $isRight, User $user): void
    {
        $max = config('medova.limits.two_factor_failures_per_account_per_15_minutes');

        try {
            $giveBack = RateLimit::take([[self::FAILURES, $user->id, $max, self::FAILURE_SECONDS]]);
        } catch (TooManyRequestsHttpException $e) {
            Audit::denied('two_factor_failed', null, 'too_many_attempts');

            throw $e;
        }

        if (! $isRight()) {
            Audit::denied('two_factor_failed', null, 'invalid_code');

            if (RateLimit::isFull(self::FAILURES, $user->id, $max)) {
                // In a transaction of its own, because this one is rolled back and its messages with it.
                Actor::afterwards(fn () => self::warnOwner($user), fn () => null);
            }

            throw new ApiError('invalid_code', 'الرمز غير صحيح أو استُخدم من قبل. اكتب الرمز الظاهر الآن في تطبيق التحقق، أو انتظر الرمز التالي.', 422);
        }
        $giveBack();
    }

    /** Whoever gets as far as this step has the password. Once in a window, however many codes follow. */
    private static function warnOwner(User $user): void
    {
        try {
            RateLimit::take([[self::WARNINGS, $user->id, 1, self::FAILURE_SECONDS]]);
        } catch (TooManyRequestsHttpException) {
            return;
        }
        AccountNotices::securityChanged($user, 'two_factor_failures');
    }

    private static function forgetFailures(User $user): void
    {
        RateLimit::forget(self::FAILURES, $user->id);
        RateLimit::forget(self::WARNINGS, $user->id);
    }

    private static function useAppCode(User $user, string $code): bool
    {
        $row = self::row($user);
        $step = self::matchingStep($row?->secret, $code, $row?->last_used_step);

        // The condition repeats what the lock on the user's row already ensures: a step is used once.
        return $step !== null && DB::table('two_factor_secrets')->where('user_id', $user->id)->where('last_used_step', '<', $step)
            ->update(['last_used_step' => $step]) === 1;
    }

    private static function useRecoveryCode(User $user, string $code): bool
    {
        return DB::table('two_factor_recovery_codes')->where('user_id', $user->id)->where('code_hash', self::hash($user, $code))->delete() === 1;
    }

    /** The time step whose code this is, from one before now to one after, if it is later than the last one used. */
    private static function matchingStep(?string $secret, string $code, ?int $lastUsed): ?int
    {
        if ($secret === null) {
            return null;
        }
        $now = intdiv(now()->getTimestamp(), self::STEP_SECONDS);

        return (new Google2FA)->verifyKeyNewer(Crypt::decryptString($secret), ReadableToken::normalize($code), $lastUsed ?? 0, 1, $now) ?: null;
    }

    private static function row(User $user): ?stdClass
    {
        return DB::table('two_factor_secrets')->where('user_id', $user->id)->first();
    }

    private static function hash(User $user, string $code): string
    {
        return KeyedHash::of('two_factor.recovery', "$user->id:".ReadableToken::normalize($code));
    }
}
