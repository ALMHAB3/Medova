<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Accounts\Workplace;
use App\Modules\Shared\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * After someone lost a role: a notice for whoever has an account, and otherwise the end of an invitation without work,
 * which nobody could accept in the meantime. Only here is it found out which, so that the time of the request does not tell.
 */
final class TellRemovedStaff implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(private readonly string $userId, private readonly string $by, private readonly Workplace $workplace) {}

    public function handle(): void
    {
        Actor::run($this->by, $this->workplace->id, function () {
            $person = User::query()->findOrFail($this->userId);
            $person->isActive() ? AccountNotices::aboutWork($person, 'staff_role_ended', $this->workplace) : Invitations::endIfWithoutWork($this->userId);
        });
    }
}
