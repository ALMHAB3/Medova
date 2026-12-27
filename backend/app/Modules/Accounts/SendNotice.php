<?php

namespace App\Modules\Accounts;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Encrypted, because it holds a phone or an email. */
final class SendNotice implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly string $channel, private readonly string $to, private readonly string $notice, private readonly string $account, private readonly ?string $organization = null) {}

    public function handle(Delivery $delivery): void
    {
        $delivery->notice($this->channel, $this->to, $this->notice, $this->account, $this->organization);
    }
}
