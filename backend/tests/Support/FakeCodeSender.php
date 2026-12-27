<?php

namespace Tests\Support;

use App\Modules\Accounts\CodeDeliveryFailed;
use App\Modules\Accounts\CodeSender;
use Illuminate\Support\Facades\DB;
use LogicException;

class FakeCodeSender implements CodeSender
{
    /** @var list<array{string, string, string}> */
    public array $codes = [];

    /** @var list<array{string, string, string}> */
    public array $notices = [];

    /** @var list<string> whose account each notice was about: patient or staff */
    public array $noticeAccounts = [];

    /** @var list<?string> the institution that each notice named */
    public array $noticeOrganizations = [];

    /** @var list<array{string, string}> phone and token */
    public array $invitations = [];

    /** @var list<?string> the institution that each invitation named */
    public array $invitationOrganizations = [];

    public bool $down = false;

    /** @var class-string<\Throwable> */
    public string $failure = CodeDeliveryFailed::class;

    public function send(string $channel, string $to, string $code): void
    {
        $this->deliver("$channel $to $code");
        $this->codes[] = [$channel, $to, $code];
    }

    public function notice(string $channel, string $to, string $notice, string $account, ?string $organization = null): void
    {
        $this->deliver("$channel $to $notice");
        $this->notices[] = [$channel, $to, $notice];
        $this->noticeAccounts[] = $account;
        $this->noticeOrganizations[] = $organization;
    }

    public function invitation(string $phone, string $token, ?string $organization = null): void
    {
        $this->deliver("$phone $token");
        $this->invitations[] = [$phone, $token];
        $this->invitationOrganizations[] = $organization;
    }

    public function lastInvitation(): string
    {
        return end($this->invitations)[1];
    }

    public function lastCode(): string
    {
        return end($this->codes)[2];
    }

    private function deliver(string $message): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Sent inside a transaction.');
        }
        if ($this->down) {
            // As careless as a real provider's client: its message repeats the whole request.
            throw new $this->failure("Could not send $message");
        }
    }
}
