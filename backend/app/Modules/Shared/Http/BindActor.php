<?php

namespace App\Modules\Shared\Http;

use App\Modules\Shared\Actor;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs the whole request as its user, in one transaction that is saved only if the request succeeds. */
final class BindActor
{
    public function handle(Request $request, Closure $next): Response
    {
        // X-Organization-Id is ignored until Task 7 can check that the user works there.
        $organizationId = null;

        try {
            return Actor::run($request->user()?->getAuthIdentifier(), $organizationId, function () use ($request, $next) {
                $response = $next($request);

                // Laravel has already turned any exception into a response here, so the status is what tells.
                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }

                return $response;
            });
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        }
    }
}
