<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\FileNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/** Nothing is created until the code is right. Until then the details wait, encrypted, in the challenge. */
final class Registration
{
    private const PURPOSE = 'registration';

    public function __construct(private readonly VerificationCodes $codes) {}

    /**
     * Returns the challenge id. If the contact that would get the code already belongs to an account, the answer is
     * the same, and the owner is told. The other contact stays unverified, so it does not matter whose it is.
     *
     * @param  array<string, ?string>  $data  as validated by RegisterRequest
     */
    public function start(array $data): string
    {
        if (User::query()->where('username', $data['username'])->exists()) {
            throw $this->usernameTaken();
        }

        $to = $data[User::contactColumn($data['channel'])];
        $taken = User::findByVerified($data['channel'], $to) !== null;

        return $this->codes->issue(
            self::PURPOSE,
            $data['channel'],
            $to,
            // Hashing is slow on purpose, so it waits until the send limit has been passed.
            fn () => ['password' => Hash::make($data['password'])] + $data,
            $taken ? 'account_exists' : null,
        );
    }

    /** @return array{token: string, file_number: string} */
    public function complete(string $challengeId, string $code): array
    {
        $data = $this->codes->consume($challengeId, self::PURPOSE, $code);
        $userId = DB::scalar('select uuidv7()');

        try {
            return Actor::run($userId, null, function () use ($userId, $data) {
                $user = User::create([
                    'id' => $userId,
                    'kind' => 'patient',
                    'username' => $data['username'],
                    'phone' => $data['phone'],
                    'email' => $data['email'] ?? null,
                    'password' => $data['password'],
                    User::contactColumn($data['channel']).'_verified_at' => now(),
                ]);

                return ['file_number' => $this->createPatient($userId, $data), 'token' => Login::issueToken($user, $data['device_id'])];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Someone else took it after this registration started. The holder of the code may know.
            throw match ($e->index) {
                'users_username' => $this->usernameTaken(),
                'users_verified_phone', 'users_verified_email' => new ApiError('contact_taken', 'يوجد حساب بهذا الهاتف أو البريد. سجّل الدخول بدلًا من إنشاء حساب جديد.', 422),
                default => $e,
            };
        }
    }

    /** @param  array<string, ?string>  $data */
    private function createPatient(string $userId, array $data): string
    {
        for ($i = 0; $i < 5; $i++) {
            $number = FileNumber::generate();

            // Zero rows means that the number is in use. An error would end the whole transaction.
            if (Patient::query()->insertOrIgnore([
                'user_id' => $userId,
                'file_number' => $number,
                'first_name' => $data['first_name'],
                'father_name' => $data['father_name'],
                'family_name' => $data['family_name'],
                'birth_date' => $data['birth_date'],
                'sex' => $data['sex'],
            ])) {
                return $number;
            }
        }

        throw new RuntimeException('No free file number found.');
    }

    private function usernameTaken(): ApiError
    {
        return new ApiError('username_taken', 'اسم المستخدم مستخدم من قبل. اختر اسمًا آخر.', 422);
    }
}
