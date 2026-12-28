<?php

use App\Modules\Accounts\Http\RequireAccount;
use App\Modules\Accounts\Http\RequireTwoFactor;
use App\Modules\Organizations\RequireOrganizationRole;
use App\Modules\Platform\CreateAdministratorCommand;
use App\Modules\Platform\RequirePlatformRole;
use App\Modules\Platform\RestoreAdministratorCommand;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Console\ExportAuditCommand;
use App\Modules\Shared\Console\FlagUnusualAccessCommand;
use App\Modules\Shared\Console\VerifyAuditCommand;
use App\Modules\Shared\Http\AssignRequestId;
use App\Modules\Shared\Http\BindActor;
use App\Modules\Shared\Http\ErrorResponse;
use App\Modules\Shared\Http\ForbidStorage;
use App\Modules\Shared\Http\RejectMalformedInput;
use App\Modules\Shared\PrivateErrorLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\SubstituteBindings;

// Stack traces must never contain call arguments, whatever php.ini says.
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
    )
    ->withCommands([CreateAdministratorCommand::class, RestoreAdministratorCommand::class, ExportAuditCommand::class, FlagUnusualAccessCommand::class, VerifyAuditCommand::class])
    ->withMiddleware(function (Middleware $middleware): void {
        // First the id, so that a refused request has one too.
        $middleware->prepend([AssignRequestId::class, ForbidStorage::class, RejectMalformedInput::class]);

        // After login, and before route bindings, which already read the database.
        $middleware->alias(['actor' => BindActor::class, 'two-factor' => RequireTwoFactor::class, 'platform-role' => RequirePlatformRole::class, 'organization-role' => RequireOrganizationRole::class]);
        foreach ([RequireAccount::class, RequireTwoFactor::class, BindActor::class, RequireOrganizationRole::class] as $class) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $class);
        }

        // Deny by default: a route in routes/api.php is public only if it removes this group, is closed to everyone
        // unless it names the kinds of account it is for, and wants two-factor from staff unless it removes that.
        $middleware->group('signed-in', ['auth:sanctum', RequireAccount::class, 'two-factor', 'actor']);
        $middleware->api(append: ['signed-in']);

        // Spaces belong to a password. Laravel spares the fields named password, but not these.
        $middleware->trimStrings(except: ['current', 'new']);

        // There is no login page to redirect to: a guest gets the 401 error.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The server has no HTML pages, so this covers every path, whatever the client accepts.
        $exceptions->render(fn (Throwable $e) => ErrorResponse::from($e));
        $exceptions->report(fn (Throwable $e) => PrivateErrorLog::report($e));
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof ApiError && $e->status < 500);
    })->create();
