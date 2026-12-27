<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Holds ids and an institution only, never a token: each try makes a new one. If the job is lost, the invitation can be sent again by hand. */
final class SendInvitation implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly string $userId, private readonly ?string $by, private readonly ?Workplace $workplace = null, private readonly bool $added = false) {}

    public function handle(Invitations $invitations): void
    {
        // Whoever has lost the work meanwhile is not invited any more.
        if (! DB::scalar('select app.has_work(?)', [$this->userId])) {
            return;
        }
        $user = User::query()->findOrFail($this->userId);

        if ($this->added && $user->isActive()) {
            Actor::run($this->by, $this->workplace->id, fn () => AccountNotices::aboutWork($user, 'staff_added', $this->workplace));

            return;
        }

        try {
            $invitations->send($user, $this->by, $this->workplace);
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
