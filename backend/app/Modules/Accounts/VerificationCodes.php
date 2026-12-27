<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Http\AssignRequestId;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Six-digit codes that prove someone holds a phone or an email. The table is closed to the application: it is
 * reached only through the functions of its migration, by the id of one challenge.
 */
final class VerificationCodes
{
    public function __construct(private readonly CodeSender $sender, private readonly SendLimit $limit) {}

    /**
     * Sends a code and returns the challenge id.
     *
     * @param  array<string, mixed>|Closure(): array<string, mixed>  $payload  kept encrypted and returned by consume;
     *                                                                         a closure runs only if the send is allowed
     * @param  ?string  $notice  sends this notice instead of a code. The challenge then looks real, but no code fits it.
     */
    public function issue(string $purpose, string $channel, string $to, array|Closure $payload = [], ?string $notice = null): string
    {
        $this->refuseTransaction(); // The provider may be slow, and its answer cannot be rolled back.

        $destination = $this->hash('destination', "$channel:$to");
        $ip = AssignRequestId::ip();
        $giveBack = $this->limit->take($destination, $ip === null ? null : $this->hash('ip', $ip));
        $id = null;

        try {
            $code = sprintf('%06d', random_int(0, 999_999));
            $id = DB::scalar('select app.issue_verification_code(?, ?, ?, ?)', [
                $purpose,
                $destination,
                $notice === null ? $this->codeHash($purpose, $destination, $code) : bin2hex(random_bytes(32)),
                Crypt::encryptString(json_encode(value($payload), JSON_THROW_ON_ERROR)),
            ]);

            $notice === null ? $this->sender->send($channel, $to, $code) : $this->sender->notice($channel, $to, $notice);

            return $id;
        } catch (Throwable $e) {
            $giveBack();
            if ($id !== null) {
                rescue(fn () => $this->remove($id));
            }

            // The cause is not attached: a provider's message may contain the phone or the code.
            throw $e instanceof CodeDeliveryFailed
                ? new ApiError('delivery_failed', 'تعذر إرسال الرمز الآن. حاول مرة أخرى بعد قليل.', 503)
                : $e;
        }
    }

    /**
     * Returns the payload of the right code, once. Every other case gives the same error.
     *
     * @return array<string, mixed>
     */
    public function consume(string $challengeId, string $purpose, string $code): array
    {
        $this->refuseTransaction(); // The try must be committed before the code is compared.

        $try = DB::selectOne('select * from app.try_verification_code(?, ?)', [$challengeId, $purpose]);

        // Only one of several right answers at the same moment removes the challenge.
        if (! $try
            || ! hash_equals($try->code_hash, $this->codeHash($purpose, $try->destination_hash, $code))
            || ! $this->remove($challengeId)) {
            throw new ApiError('invalid_code', 'الرمز غير صحيح أو انتهت صلاحيته. تأكد منه أو اطلب رمزًا جديدًا.', 422);
        }

        return json_decode(Crypt::decryptString($try->payload), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Deletes what has expired, with the personal data in it. Returns how many. */
    public function purgeExpired(): int
    {
        return DB::scalar('select app.purge_verification_codes()');
    }

    private function remove(string $challengeId): bool
    {
        return (bool) DB::scalar('select app.remove_verification_code(?)', [$challengeId]);
    }

    private function codeHash(string $purpose, string $destinationHash, string $code): string
    {
        return $this->hash('code', "$purpose:$destinationHash:$code");
    }

    /** Keyed, because there are few codes and phone numbers: a plain hash of them could be reversed by trying all. */
    private function hash(string $kind, string $value): string
    {
        return hash_hmac('sha256', $value, hash_hkdf('sha256', Crypt::getKey(), 32, "medova.verification.$kind"));
    }

    private function refuseTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Verification codes cannot be used inside a transaction.');
        }
    }
}
