<?php

namespace App\Modules\Accounts;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ProfileController
{
    /** @return array<string, mixed> */
    public function show(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return [
            'username' => $user->username,
            'phone' => ['masked' => Str::mask($user->phone, '*', 6, 5), 'verified' => $user->phone_verified_at !== null],
            'email' => $user->email === null ? null : [
                'masked' => $user->email[0].'***'.strrchr($user->email, '@'),
                'verified' => $user->email_verified_at !== null,
            ],
            // Null for staff. The condition repeats the row policy, which later tasks widen for doctors.
            'patient' => Patient::query()->where('user_id', $user->id)->first(['file_number', 'first_name', 'father_name', 'family_name']),
        ];
    }
}
