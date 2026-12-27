<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\PhoneNumber;
use Closure;
use Illuminate\Support\Str;

/** A phone (channel sms) or an email address (channel email), as people type it. */
final class Contact
{
    /**
     * Something that is neither passes as an email that nobody has, so that it needs no answer of its own.
     *
     * @return array{string, string} channel and contact
     */
    public static function fromLogin(string $login): array
    {
        try {
            return ['sms', PhoneNumber::normalize($login)];
        } catch (ApiError) {
            return ['email', self::normalize('email', $login)];
        }
    }

    /** An invalid phone comes back as it was typed; the rules report it, together with the other fields. */
    public static function normalize(string $channel, string $contact): string
    {
        try {
            return $channel === 'sms' ? PhoneNumber::normalize($contact) : strtolower($contact);
        } catch (ApiError) {
            return $contact;
        }
    }

    /** Enough for the owner to recognise it. */
    public static function mask(string $channel, string $contact): string
    {
        return $channel === 'sms' ? Str::mask($contact, '*', 6, 5) : $contact[0].'***'.strrchr($contact, '@');
    }

    /** @return list<mixed> */
    public static function rules(string $channel): array
    {
        return $channel === 'sms' ? ['string', self::validPhone(...)] : ['string', 'max:254', 'email:filter'];
    }

    private static function validPhone(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            PhoneNumber::normalize($value);
        } catch (ApiError $e) {
            $fail($e->getMessage());
        }
    }
}
