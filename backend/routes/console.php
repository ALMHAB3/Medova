<?php

use App\Modules\Accounts\VerificationCodes;
use Illuminate\Support\Facades\Artisan;

Artisan::command('verification-codes:purge', function (VerificationCodes $codes) {
    $this->info($codes->purgeExpired().' expired codes deleted.');
})->purpose('Delete expired codes and the personal data waiting with them')->everyTenMinutes();
