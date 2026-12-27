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
     * @param  string  $notice  which message: a key of lang/ar/notices.php, where its text is
     *
     * @throws CodeDeliveryFailed
     */
    public function notice(string $channel, string $to, string $notice): void;
}
