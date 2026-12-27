<?php

use App\Modules\Accounts\ProfileController;
use App\Modules\Accounts\RegistrationController;
use Illuminate\Support\Facades\Route;

// Every route needs a login and runs as its user (bootstrap/app.php), except those in this group.
Route::withoutMiddleware('signed-in')->group(function () {
    Route::get('/health', fn () => ['status' => 'ok']);
    Route::post('/auth/register', [RegistrationController::class, 'register']);
    Route::post('/auth/register/verify', [RegistrationController::class, 'verify']);
});

Route::get('/me', [ProfileController::class, 'show']);
