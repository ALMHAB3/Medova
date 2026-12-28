<?php

use App\Modules\Accounts\VerificationCodes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

Artisan::command('verification-codes:purge', function (VerificationCodes $codes) {
    $this->info($codes->purgeExpired().' expired codes deleted.');
})->purpose('Delete expired codes and the personal data waiting with them')->everyTenMinutes();

// Expired sessions, a day after they stopped working.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Each also makes sure by itself that it runs alone. The lock of the scheduler ends after so many minutes if a server dies with it.
foreach (['audit:export' => ['*/15 * * * *', 60], 'audit:flag' => ['*/5 * * * *', 15], 'audit:verify' => ['0 0 * * 0', 60]] as $command => [$times, $minutes]) {
    Schedule::command($command)->cron($times)->withoutOverlapping($minutes)->onOneServer()
        ->onFailure(fn () => Log::error('Scheduled command failed', ['command' => $command]));
}
