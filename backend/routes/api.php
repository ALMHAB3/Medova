<?php

use App\Modules\Accounts\ContactController;
use App\Modules\Accounts\InvitationController;
use App\Modules\Accounts\ProfileController;
use App\Modules\Accounts\RecoveryController;
use App\Modules\Accounts\RegistrationController;
use App\Modules\Accounts\SessionController;
use App\Modules\Accounts\TwoFactorController;
use App\Modules\Organizations\OrganizationController;
use App\Modules\Organizations\OwnMembershipController;
use App\Modules\Organizations\OwnOrganizationController;
use App\Modules\Organizations\StaffController;
use App\Modules\Organizations\StaffMembership;
use App\Modules\Platform\PlatformStaffController;
use App\Modules\Platform\SecurityAlertController;
use App\Modules\Records\AccessLogController;
use App\Modules\Records\DoctorAllergyController;
use App\Modules\Records\DoctorConsentController;
use App\Modules\Records\PatientAllergyController;
use App\Modules\Records\PatientConsentController;
use App\Modules\Shared\Http\LimitPublicRequests;
use App\Modules\Shared\Http\ReadinessController;
use Illuminate\Support\Facades\Route;

// Every route needs a login and runs as its user (bootstrap/app.php), except those in this group.
Route::withoutMiddleware('signed-in')->group(function () {
    Route::get('/health', fn () => ['status' => 'ok']);
    Route::get('/ready', ReadinessController::class); // For the server itself only.

    Route::middleware(LimitPublicRequests::class)->group(function () {
        Route::post('/auth/register', [RegistrationController::class, 'register']);
        Route::post('/auth/register/verify', [RegistrationController::class, 'verify']);
        Route::post('/auth/login', [SessionController::class, 'login']);
        Route::post('/auth/recover', [RecoveryController::class, 'start']);
        Route::post('/auth/recover/complete', [RecoveryController::class, 'complete']);
        Route::post('/auth/invitation/accept', [InvitationController::class, 'accept']);
    });
});

// A patient and staff have separate accounts, even if they are one person. Each group says whose tokens it takes.
// Common to both is only what is about the account itself, all of it under /auth.
Route::group(['accounts' => ['patient', 'staff']], function () {
    Route::post('/auth/logout', [SessionController::class, 'logout'])->withoutMiddleware('two-factor');
    Route::get('/auth/sessions', [SessionController::class, 'index']);
    Route::delete('/auth/sessions/{id}', [SessionController::class, 'destroy'])->whereUuid('id');
    Route::post('/auth/password', [SessionController::class, 'changePassword']);

    // These call Actor::run themselves: messages are never sent inside a transaction.
    Route::withoutMiddleware('actor')->group(function () {
        Route::post('/auth/contacts', [ContactController::class, 'start']);
        Route::post('/auth/contacts/verify', [ContactController::class, 'confirm']);
    });
});

Route::group(['accounts' => ['patient']], function () {
    Route::get('/me', [ProfileController::class, 'show']);

    Route::prefix('/me')->whereUuid(['consentRequest', 'consent', 'allergy'])->group(function () {
        Route::get('/consent-requests', [PatientConsentController::class, 'requests']);
        Route::post('/consent-requests/{consentRequest}/approve', [PatientConsentController::class, 'approve']);
        Route::post('/consent-requests/{consentRequest}/decline', [PatientConsentController::class, 'decline']);
        Route::get('/consents', [PatientConsentController::class, 'consents']);
        Route::delete('/consents/{consent}', [PatientConsentController::class, 'revoke']);

        Route::get('/allergies', [PatientAllergyController::class, 'index']);
        Route::post('/allergies', [PatientAllergyController::class, 'store']);
        Route::post('/allergies/none-known', [PatientAllergyController::class, 'storeNoneKnown']);
        Route::delete('/allergies/{allergy}', [PatientAllergyController::class, 'withdraw']);
        Route::get('/access-log', AccessLogController::class);
    });
});

Route::group(['accounts' => ['staff']], function () {
    Route::withoutMiddleware('two-factor')->group(function () {
        Route::post('/auth/two-factor/setup', [TwoFactorController::class, 'setUp']);
        Route::post('/auth/two-factor/confirm', [TwoFactorController::class, 'confirm']);
        Route::post('/auth/two-factor/verify', [TwoFactorController::class, 'verify']);
    });

    // About the own memberships, before an institution is chosen.
    Route::get('/auth/organizations', [OwnMembershipController::class, 'index']);
    Route::delete('/auth/organizations/{organization}', [OwnMembershipController::class, 'leave'])->whereUuid('organization');

    // In the institution that X-Organization-Id names. Each route here says which of its roles it is for.
    Route::prefix('/organization')->whereUuid(['branch', 'membership', 'consentRequest', 'patient', 'allergy'])->group(function () {
        Route::get('/', [OwnOrganizationController::class, 'show'])->middleware('organization-role:'.implode(',', StaffMembership::ROLES));

        Route::middleware('organization-role:manager')->group(function () {
            Route::get('/contracts', [OwnOrganizationController::class, 'contracts']);
            Route::post('/branches', [OwnOrganizationController::class, 'addBranch']);
            Route::patch('/branches/{branch}', [OwnOrganizationController::class, 'renameBranch']);
            Route::get('/staff', [StaffController::class, 'index']);
            Route::post('/staff', [StaffController::class, 'store']);
            Route::patch('/staff/{membership}', [StaffController::class, 'rename']);
            Route::delete('/staff/{membership}', [StaffController::class, 'destroy']);
            Route::post('/staff/{membership}/invitation', [StaffController::class, 'invite']);
        });

        Route::middleware('organization-role:doctor')->group(function () {
            Route::post('/consent-requests', [DoctorConsentController::class, 'store']);
            Route::get('/consent-requests', [DoctorConsentController::class, 'index']);
            Route::get('/consent-requests/{consentRequest}', [DoctorConsentController::class, 'show']);

            // Whatever is under /patients/{patient} begins with RecordAccess::open, before it looks at the input.
            Route::get('/patients/{patient}/allergies', [DoctorAllergyController::class, 'index']);
            Route::post('/patients/{patient}/allergies', [DoctorAllergyController::class, 'store']);
            Route::post('/patients/{patient}/allergies/none-known', [DoctorAllergyController::class, 'storeNoneKnown']);
            Route::delete('/patients/{patient}/allergies/{allergy}', [DoctorAllergyController::class, 'withdraw']);
        });
    });

    Route::prefix('/admin')->middleware('platform-role:administrator')->whereUuid(['user', 'organization', 'membership', 'alert'])->group(function () {
        Route::get('/platform-staff', [PlatformStaffController::class, 'index']);
        Route::delete('/platform-staff/{user}/roles/{role}', [PlatformStaffController::class, 'removeRole']);

        // What audit:flag has found. The alert says who and how many, and nothing about the patients.
        Route::get('/security-alerts', [SecurityAlertController::class, 'index']);
        Route::post('/security-alerts/{alert}/seen', [SecurityAlertController::class, 'seen']);

        Route::post('/organizations', [OrganizationController::class, 'store']);
        Route::get('/organizations/{organization}/staff', [OrganizationController::class, 'staff']);
        Route::post('/organizations/{organization}/staff', [OrganizationController::class, 'addStaff']);
        Route::patch('/organizations/{organization}/staff/{membership}', [OrganizationController::class, 'renameStaff']);
        Route::delete('/organizations/{organization}/staff/{membership}', [OrganizationController::class, 'removeStaff']);
        Route::post('/organizations/{organization}/contracts', [OrganizationController::class, 'replaceContract']);
        Route::post('/organizations/{organization}/manager', [OrganizationController::class, 'replaceManager']);
        Route::post('/organizations/{organization}/suspend', [OrganizationController::class, 'suspend']);
        Route::post('/organizations/{organization}/reactivate', [OrganizationController::class, 'reactivate']);

        // As above.
        Route::withoutMiddleware('actor')->group(function () {
            Route::post('/platform-staff', [PlatformStaffController::class, 'store']);
            Route::post('/platform-staff/{user}/two-factor/reset', [PlatformStaffController::class, 'resetTwoFactor']);
            Route::post('/platform-staff/{user}/invitation', [PlatformStaffController::class, 'invite']);
            Route::post('/organizations/{organization}/invitation', [OrganizationController::class, 'invite']);
            Route::post('/staff/{user}/two-factor/reset', [OrganizationController::class, 'resetTwoFactor']);
        });
    });

    Route::prefix('/admin')->middleware('platform-role:administrator,finance')->whereUuid('organization')->group(function () {
        Route::get('/organizations', [OrganizationController::class, 'index']);
        Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
    });
});
