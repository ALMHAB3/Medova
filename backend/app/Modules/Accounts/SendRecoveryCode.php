<?php

namespace App\Modules\Accounts;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Looks up the account only here, where nobody waits for the answer. Encrypted, because it holds what was typed. */
final class SendRecoveryCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> together less than the ten minutes that the challenge lives */
    public array $backoff = [10, 30, 60, 120];

    public function __construct(private readonly string $challengeId, private readonly string $kind, private readonly string $channel, private readonly string $to) {}

    public function handle(VerificationCodes $codes): void
    {
        $user = User::findByVerified($this->kind, $this->channel, $this->to);

        // Without a password it is staff whose invitation is still open, and only that may set the first one.
        if ($user?->isActive()) {
            $codes->fulfil($this->challengeId, Recovery::purpose($this->kind), $this->channel, $this->to, ['user_id' => $user->id, 'credentials' => $user->credentialsHash()]);
        }
    }
}
