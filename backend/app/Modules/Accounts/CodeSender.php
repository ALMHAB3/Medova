<?php

namespace App\Modules\Accounts;

/** Sends to a phone (channel sms) or an address (channel email). Neither may ever log what it sends or to whom. */
interface CodeSender
{
    /** @throws CodeDeliveryFailed */
    public function send(string $channel, string $to, string $code): void;

    /**
     * Sends a short message that holds no code.
     *
     * @param  string  $notice  which message, and
     * @param  string  $account  about which account of the person, patient or staff: AccountNotices::text gives the text
     * @param  ?string  $organization  the institution that a notice about work in one names
     *
     * @throws CodeDeliveryFailed
     */
    public function notice(string $channel, string $to, string $notice, string $account, ?string $organization = null): void;

    /**
     * Sends the token with which a person sets the password of a new staff account, always to a phone. Invitations::text gives the text.
     *
     * @param  ?string  $organization  the institution that invites, if one does
     *
     * @throws CodeDeliveryFailed
     */
    public function invitation(string $phone, string $token, ?string $organization = null): void;
}
