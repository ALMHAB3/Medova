<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ClientKey;
use App\Modules\Shared\KeyedHash;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Six-digit codes that prove someone holds a phone or an email. The table is closed to the application: it is
 * reached only through the functions of its migration, by the id of one challenge. The purpose decides there how
 * long a code lives: 48 hours for an invitation, otherwise 10 minutes.
 */
final class VerificationCodes
{
    public function __construct(private readonly Delivery $delivery) {}

    /**
     * Sends a code and returns the challenge id. A new invitation ends the earlier ones to the same destination.
     * Nothing else does: anyone can start a registration or recovery, and could so cancel the owner's code.
     *
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $payload  kept encrypted and returned by consume;
     *                                                                         a closure runs only if the send is allowed
     * @param  ?string  $notice  sends this notice instead of a code. The challenge then looks real, but no code fits it.
     */
    public function issue(string $purpose, string $channel, string $to, array|Closure $payload = [], ?string $notice = null): string
    {
        $this->refuseTransaction(); // The provider may be slow, and its answer cannot be rolled back.
        $giveBack = $this->countSend($purpose, $channel, $to);
        $id = null;

        try {
            $code = $notice === null ? $this->newCode() : null;
            $id = $this->create($purpose, $channel, $to, value($payload), $code);
            $notice === null ? $this->delivery->code($channel, $to, $code) : $this->delivery->notice($channel, $to, $notice);
        } catch (Throwable $e) {
            $giveBack();
            if ($id !== null) {
                rescue(fn () => $this->remove($id));
            }

            throw $e;
        }

        if ($purpose === 'invitation') {
            DB::select('select app.replace_earlier_invitations(?)', [$id]);
        }

        return $id;
    }

    /**
     * Counts as a send but sends nothing, and no code fits the challenge until fulfil gives it one. So an answer can
     * be given before anything has looked whether the account exists.
     */
    public function reserve(string $purpose, string $channel, string $to): string
    {
        $this->refuseTransaction();
        $giveBack = $this->countSend($purpose, $channel, $to);

        try {
            return $this->create($purpose, $channel, $to, [], null);
        } catch (Throwable $e) {
            $giveBack();
            throw $e;
        }
    }

    /**
     * Sends the code of a reserved challenge. Returns false if it has ended meanwhile. If the delivery fails it can
     * be called again, and then only the newest code fits.
     *
     * @param  array<string, mixed>  $payload
     */
    public function fulfil(string $challengeId, string $purpose, string $channel, string $to, array $payload = []): bool
    {
        $this->refuseTransaction();
        $code = $this->newCode();
        $destination = $this->destinationHash($channel, $to);

        if (! DB::scalar('select app.fulfil_verification_code(?, ?, ?, ?, ?)', [
            $challengeId, $purpose, $destination, $this->codeHash($purpose, $destination, $code), $this->encrypt($payload),
        ])) {
            return false;
        }

        $this->delivery->code($channel, $to, $code);

        return true;
    }

    /**
     * Returns the payload of the right code, once. Every other case gives the same error.
     *
     * @param  ?Closure(array<string, mixed>): void  $check  runs once the code is right. If it throws, the code can be
     *                                                       used again while tries are left.
     * @return array<string, mixed>
     *
     * @throws InvalidCode
     */
    public function consume(string $challengeId, string $purpose, string $code, ?Closure $check = null): array
    {
        $this->refuseTransaction(); // The try must be committed before the code is compared.

        $try = DB::selectOne('select * from app.try_verification_code(?, ?)', [$challengeId, $purpose]);

        if (! $try) {
            throw new InvalidCode;
        }
        if (! hash_equals($try->code_hash ?? str_repeat('-', 64), $this->codeHash($purpose, $try->destination_hash, $code))) {
            throw new InvalidCode(rescue(fn () => $this->decrypt($try->payload), [], report: false)); // Unreadable once APP_KEY has changed.
        }
        $payload = $this->decrypt($try->payload);

        if ($check) {
            $check($payload);
        }

        // Only one of several right answers at the same moment removes the challenge.
        return $this->remove($challengeId) ? $payload : throw new InvalidCode($payload);
    }

    /** Deletes what has expired, with the personal data in it. Returns how many. */
    public function purgeExpired(): int
    {
        return DB::scalar('select app.purge_verification_codes()');
    }

    /** @return Closure(): void gives the send back */
    private function countSend(string $purpose, string $channel, string $to): Closure
    {
        // Per purpose, so that sends anyone can cause for one purpose do not use up those of another.
        $limits = [['sends-to', "$purpose:$channel:$to", config('medova.limits.sends_per_destination_per_hour'), 3600]];

        if ($client = ClientKey::current()) {
            $limits[] = ['sends-by', $client, config('medova.limits.sends_per_client_per_hour'), 3600];
        }

        return RateLimit::take($limits);
    }

    /** @param  array<string, mixed>  $payload */
    private function create(string $purpose, string $channel, string $to, array $payload, ?string $code): string
    {
        $destination = $this->destinationHash($channel, $to);

        return DB::scalar('select app.issue_verification_code(?, ?, ?, ?)', [
            $purpose, $destination, $code === null ? null : $this->codeHash($purpose, $destination, $code), $this->encrypt($payload),
        ]);
    }

    private function remove(string $challengeId): bool
    {
        return (bool) DB::scalar('select app.remove_verification_code(?)', [$challengeId]);
    }

    private function newCode(): string
    {
        return sprintf('%06d', random_int(0, 999_999));
    }

    /** @param  array<string, mixed>  $payload */
    private function encrypt(array $payload): string
    {
        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function decrypt(string $payload): array
    {
        return json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR);
    }

    private function destinationHash(string $channel, string $to): string
    {
        return KeyedHash::of('verification.destination', "$channel:$to");
    }

    private function codeHash(string $purpose, string $destinationHash, string $code): string
    {
        return KeyedHash::of('verification.code', "$purpose:$destinationHash:$code");
    }

    private function refuseTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Verification codes cannot be used inside a transaction.');
        }
    }
}
