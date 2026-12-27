<?php

namespace App\Modules\Shared\Http;

use App\Modules\Shared\ClientKey;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Counts every request of a client who is not signed in, whatever its result: each may be a guess. */
final class LimitPublicRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        RateLimit::take([['auth-requests', ClientKey::current() ?? 'unknown', config('medova.limits.auth_requests_per_client_per_minute'), 60]]);

        return $next($request);
    }
}
