<?php

namespace App\Modules\Platform;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** platform-role:administrator, or several of which one is enough. For everyone else the route does not exist. Works with and without the actor middleware. */
final class RequirePlatformRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless(Actor::run($request->user()->id, null, function () use ($roles) {
            if (collect($roles)->contains(fn (string $role) => PlatformRole::has($role))) {
                return true;
            }
            Audit::denied('platform_administration_refused', null, 'platform_role_missing');

            return false;
        }), 404);

        return $next($request);
    }
}
