<?php

use App\Modules\Accounts\ContactController;
use App\Modules\Accounts\ProfileController;
use App\Modules\Accounts\RecoveryController;
use App\Modules\Accounts\RegistrationController;
use App\Modules\Accounts\SessionController;
use App\Modules\Shared\Http\LimitPublicRequests;
use Illuminate\Support\Facades\Route;

// Every route needs a login and runs as its user (bootstrap/app.php), except those in this group.
Route::withoutMiddleware('signed-in')->group(function () {
    Route::get('/health', fn () => ['status' => 'ok']);

    Route::middleware(LimitPublicRequests::class)->group(function () {
        Route::post('/auth/register', [RegistrationController::class, 'register']);
        Route::post('/auth/register/verify', [RegistrationController::class, 'verify']);
        Route::post('/auth/login', [SessionController::class, 'login']);
        Route::post('/auth/recover', [RecoveryController::class, 'start']);
        Route::post('/auth/recover/complete', [RecoveryController::class, 'complete']);
    });
});

// These need a login too, but call Actor::run themselves: verification codes refuse to be inside a transaction.
Route::withoutMiddleware('actor')->group(function () {
    Route::post('/me/contacts', [ContactController::class, 'start']);
    Route::post('/me/contacts/verify', [ContactController::class, 'confirm']);
});

Route::post('/auth/logout', [SessionController::class, 'logout']);
Route::get('/auth/sessions', [SessionController::class, 'index']);
Route::delete('/auth/sessions/{id}', [SessionController::class, 'destroy'])->whereUuid('id');
Route::post('/auth/password', [SessionController::class, 'changePassword']);
Route::get('/me', [ProfileController::class, 'show']);
