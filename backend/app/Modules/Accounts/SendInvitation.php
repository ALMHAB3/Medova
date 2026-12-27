<?php

namespace App\Modules\Accounts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Holds ids only, never a token: each try makes a new one. If the job is lost, the invitation can be sent again by hand. */
final class SendInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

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
        } catch (TooManyRequestsHttpException $e) {
            // An earlier invitation may have ended since, with the work it was for, so this one waits until it may be sent.
            $this->attempts() < $this->tries ? $this->release($e->getHeaders()['Retry-After']) : $this->fail($e);
        }
    }

    /** After the last try. An administrator sees that the person has not accepted, and can send it again. */
    public function failed(): void
    {
        Log::error('Invitation not sent', ['user_id' => $this->userId]);
    }
}
