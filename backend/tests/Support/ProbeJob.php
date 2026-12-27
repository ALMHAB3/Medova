<?php

namespace Tests\Support;

use App\Modules\Shared\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class ProbeJob implements ShouldQueue
{
    use Queueable;

    public static ?string $user = null;

    public function __construct(private string $userId) {}

    public function handle(): void
    {
        self::$user = Actor::run($this->userId, null, fn () => DB::selectOne('select app.current_user_id() as u')->u);
    }
}
