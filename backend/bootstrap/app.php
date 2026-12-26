<?php

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Http\ErrorResponse;
use App\Modules\Shared\Http\RejectMalformedInput;
use App\Modules\Shared\PrivateErrorLog;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// Stack traces must never contain call arguments, whatever php.ini says.
ini_set('zend.exception_ignore_args', '1');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(RejectMalformedInput::class);

        // There is no login page to redirect to: a guest gets the 401 error.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The server has no HTML pages, so this covers every path, whatever the client accepts.
        $exceptions->render(fn (Throwable $e) => ErrorResponse::from($e));
        $exceptions->report(fn (Throwable $e) => PrivateErrorLog::report($e));
        $exceptions->dontReportWhen(fn (Throwable $e) => $e instanceof ApiError && $e->status < 500);
    })->create();
