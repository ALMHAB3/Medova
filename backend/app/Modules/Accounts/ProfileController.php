<?php

namespace App\Modules\Accounts;

use Illuminate\Http\Request;

/** Of patients only. */
final class ProfileController
{
    /** @return array<string, mixed> */
    public function show(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return [
            'username' => $user->username,
            'phone' => ['masked' => Contact::mask('sms', $user->phone), 'verified' => $user->phone_verified_at !== null],
            'email' => $user->email === null ? null : [
                'masked' => Contact::mask('email', $user->email),
                'verified' => $user->email_verified_at !== null,
            ],
            // The condition repeats the row policy, which later tasks widen for doctors.
            'patient' => Patient::query()->where('user_id', $user->id)->first(['file_number', 'first_name', 'father_name', 'family_name']),
        ];
    }
}
