<?php

namespace App\Modules\Accounts\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets only the kinds of account through that the route names: Route::group(['accounts' => ['staff']], ...). A route that
 * names none is closed to everyone. The answer is 404, as for everything outside someone's reach.
 */
final class RequireAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(in_array($request->user()->kind, $request->route()->getAction('accounts') ?? [], true), 404);

        return $next($request);
    }
}
