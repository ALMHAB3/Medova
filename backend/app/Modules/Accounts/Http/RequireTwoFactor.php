<?php

namespace App\Modules\Accounts\Http;

use App\Modules\Accounts\Sessions;
use App\Modules\Accounts\TwoFactor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Every signed-in route has this, except those that remove it in routes/api.php. Patients have no second step. */
final class RequireTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()->kind !== 'patient' && ! Sessions::hasPassedTwoFactor($request->user())) {
            throw TwoFactor::required();
        }

        return $next($request);
    }
}
