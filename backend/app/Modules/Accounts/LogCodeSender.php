<?php

namespace App\Modules\Accounts;

use LogicException;

/** Sends nothing: it writes to a local file outside git, so that a developer can read the code there. */
final class LogCodeSender implements CodeSender
{
    private readonly string $path;

    public function __construct(?string $path = null)
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('LogCodeSender is for development only. Configure a real provider.');
        }

        $this->path = $path ?? storage_path('app/private/dev-codes.log');
    }

    public function send(string $channel, string $to, string $code): void
    {
        $this->write("$channel $to code $code");
    }

    public function notice(string $channel, string $to, string $notice, string $account, ?string $organization = null): void
    {
        $this->write("$channel $to notice $notice: ".AccountNotices::text($notice, $account, $organization));
    }

    public function invitation(string $phone, string $token, ?string $organization = null): void
    {
        $this->write("sms $phone invitation $token: ".Invitations::text($token, $organization));
    }

    private function write(string $line): void
    {
        if (@file_put_contents($this->path, now()->toIso8601String()." $line\n", FILE_APPEND | LOCK_EX) === false) {
            throw new CodeDeliveryFailed('The development file cannot be written.');
        }

        chmod($this->path, 0600);
    }
}
