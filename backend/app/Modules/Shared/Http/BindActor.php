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
        try {
            // Without an organization, whatever the header says: only organization-role checks it and then chooses one.
            return Actor::run($request->user()?->getAuthIdentifier(), null, function () use ($request, $next) {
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
