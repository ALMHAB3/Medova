<?php

use App\Modules\Accounts\VerificationCodes;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('verification-codes:purge', function (VerificationCodes $codes) {
    $this->info($codes->purgeExpired().' expired codes deleted.');
})->purpose('Delete expired codes and the personal data waiting with them')->everyTenMinutes();

// Expired sessions, a day after they stopped working.
Schedule::command('sanctum:prune-expired --hours=24')->daily();
