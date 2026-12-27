<?php

namespace App\Modules\Accounts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Holds ids only, never a token: each try makes a new one. If the job is lost, the invitation can be sent again by hand. */
final class SendInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly string $userId, private readonly ?string $by) {}

    public function handle(Invitations $invitations): void
    {
        // Whoever has lost the work meanwhile is not invited any more.
        if (! DB::scalar('select app.has_work(?)', [$this->userId])) {
            return;
        }

        try {
            $invitations->send(User::query()->findOrFail($this->userId), $this->by);
        } catch (TooManyRequestsHttpException) {
            // Enough were sent to this phone in the last hour, and the last one works.
        }
    }
}
