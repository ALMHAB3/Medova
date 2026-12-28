<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\KeyedHash;
use App\Modules\Shared\PhoneNumber;
use App\Modules\Shared\RateLimit;
use App\Modules\Shared\ReadableToken;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * How staff get an account. invite() saves the person together with whatever they are invited for, and send() sends
 * the message after the commit. If that fails, or the job for it was lost, send() can simply be called again.
 */
final class Invitations
{
    public function __construct(private readonly Delivery $delivery) {}

    /**
     * The staff account of this phone, inside Actor::run: an active one as it is, the one that was invited before, or
     * a new one. The phone is the identity, and the only place an invitation goes to, so that nobody gets two
     * accounts. The email replaces that of someone who has never accepted, and of nobody else. That the person is also a
     * patient plays no part.
     */
    public static function invite(string $phone, ?string $email): User
    {
        Actor::ensureActive();
        $phone = PhoneNumber::normalize($phone);
        $email = $email === null ? null : Contact::normalize('email', $email);

        // An active account comes first: someone else may have been invited with a phone that it confirmed later.
        $find = fn () => User::query()->where('kind', 'staff')->where('phone', $phone)
            ->where(fn ($query) => $query->whereNotNull('phone_verified_at')->orWhereNull('password'))
            ->orderBy('phone_verified_at')->first();

        if (! $user = $find()) {
            DB::insert(<<<'SQL'
                insert into users (id, kind, phone, email) values (uuidv7(), 'staff', ?, ?)
                on conflict (phone) where kind = 'staff' and password is null and phone_verified_at is null do nothing
                SQL, [$phone, $email]);
            $user = $find();
        }

        if ($email !== null && $email !== $user->email && ! $user->isActive()) {
            DB::select('select app.set_invited_email(?, ?)', [$user->id, $email]);
            $user = $user->refresh();
        }

        return $user;
    }

    /**
     * Sends a new token, which replaces the earlier one, and lives 48 hours. False if the account is active already, or
     * if the person has no work any more: then there is nothing to accept.
     *
     * @param  ?string  $by  the user who invites, for the audit
     * @param  ?Workplace  $workplace  the institution that the invitation is for, if any: for the message and the audit
     */
    public function send(User $user, ?string $by, ?Workplace $workplace = null): bool
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('An invitation cannot be sent inside a transaction.');
        }
        if ($user->isActive()) {
            return false;
        }

        $giveBack = RateLimit::take([['sends-to', "invitation:sms:$user->phone", config('medova.limits.sends_per_destination_per_hour'), 3600]]);
        $token = ReadableToken::generate(5, 4); // 100 bits.

        try {
            $pending = Actor::run($by, $workplace?->id, function () use ($user, $token) {
                if (! DB::scalar('select app.renew_invitation(?, ?)', [$user->id, self::hash($token)])) {
                    return false; // Accepted or lost the work meanwhile.
                }
                Audit::allowed('invitation_sent', null, 'user', $user->id);

                return true;
            });

            if ($pending) {
                $this->delivery->invitation($user->phone, $token, $workplace?->plainName());
            }
        } catch (\Throwable $e) {
            $giveBack();
            throw $e;
        }

        return $pending;
    }

    /**
     * Inside Actor::run, for people who are invited together with other work: a queued job sends once that is saved. The
     * job also finds out whether there is anything to accept, so that the caller cannot tell.
     *
     * @param  bool  $added  whether the workplace has just added the person: an active one gets a notice instead
     */
    public static function sendAfterCommit(User $user, Workplace $workplace, bool $added = false): void
    {
        Actor::ensureActive();
        SendInvitation::dispatch($user->id, DB::scalar('select app.current_user_id()'), $workplace, $added);
    }

    /**
     * For a success that stands without the message: false if it could not be sent, or if there was nothing to accept.
     * Then send() can be called again, and tells what is wrong.
     */
    public function trySend(User $user, ?string $by): bool
    {
        return rescue(fn () => $this->send($user, $by), false);
    }

    /**
     * To be called, inside Actor::run, whenever someone loses a role: without any work left, an open invitation ends.
     * Which work counts is decided by the function in the database.
     */
    public static function endIfWithoutWork(string $userId): void
    {
        if (DB::scalar('select app.end_invitation_without_work(?)', [$userId])) {
            Audit::allowed('invitation_ended', null, 'user', $userId);
        }
    }

    /**
     * Sets the password of someone who has none, because they are new or were reset. The token was sent to
     * the phone, so that is verified, and nothing else. Gives no session.
     */
    public static function accept(string $token, string $password): void
    {
        $hash = self::hash($token);
        $userId = DB::scalar('select app.invited_user(?)', [$hash]) ?? throw self::invalid();

        // Only the holder of the token gets here, so this tells nobody else about the phone. The token stays usable.
        if (Passwords::isGuessable($password, User::query()->findOrFail($userId)->phone, null)) {
            throw ValidationException::withMessages(['password' => Passwords::GUESSABLE]);
        }
        $passwordHash = Hash::make($password);

        try {
            Actor::run($userId, null, function () use ($userId, $hash, $passwordHash) {
                // Of several at the same moment, only one ends the invitation.
                // Whoever has lost the work has nothing to accept, even if the job that ends the invitation is still to come.
                if (User::lock($userId)->isActive() || ! DB::scalar('select app.has_work(?)', [$userId]) || ! DB::scalar('select app.end_invitation(?)', [$hash])) {
                    throw self::invalid();
                }

                User::query()->whereKey($userId)->update(['password' => $passwordHash, 'phone_verified_at' => now()]);
                Audit::allowed('invitation_accepted');
                self::tellWhereTheyWork(User::query()->findOrFail($userId));
            });
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('contact_taken', 'هذا الرقم مؤكد في حساب عمل آخر. سجّل الدخول إليه، أو تواصل مع من دعاك.', 422);
        }
    }

    /** An invitation names only the institution that caused it, and others may have added the person without a message. */
    private static function tellWhereTheyWork(User $user): void
    {
        foreach (DB::select("select id, name, bool_or(role = 'manager') as is_manager from app.my_memberships() group by id, name order by id") as $organization) {
            $organization->is_manager // Who cannot leave, as the other notice says.
                ? AccountNotices::securityChanged($user, 'manager_appointed')
                : AccountNotices::aboutWork($user, 'staff_added', new Workplace($organization->id, $organization->name));
        }
    }

    /** @param  ?string  $organization  as Workplace::plainName gives it */
    public static function text(string $token, ?string $organization): string
    {
        return __($organization === null ? 'invitations.platform' : 'invitations.organization', ['token' => $token, 'organization' => $organization ?? '']);
    }

    private static function hash(string $token): string
    {
        return KeyedHash::of('invitation', ReadableToken::normalize($token));
    }

    private static function invalid(): ApiError
    {
        return new ApiError('invalid_invitation', 'رمز الدعوة غير صحيح أو انتهت صلاحيته. تأكد منه أو اطلب دعوة جديدة ممن دعاك.', 422);
    }
}
