<?php

namespace App\Modules\Shared\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives each request an id that links its response, log lines, audit entries and jobs.
 * Always the server's own: a client could otherwise mix its entries with another request's.
 */
final class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = (string) Str::uuid7();
        $request->attributes->set(self::class, true);
        Context::add('request_id', $id);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $id);

        return $response;
    }

    /** The client's address. Null outside a request, where Laravel invents one from 127.0.0.1. */
    public static function ip(): ?string
    {
        return request()->attributes->has(self::class) ? (request()->ip() ?: null) : null;
    }

    /** What the client calls itself, at most 200 letters. Null if it says nothing, or has invisible or invalid ones. */
    public static function userAgent(): ?string
    {
        $agent = request()->attributes->has(self::class) ? trim((string) request()->userAgent()) : '';

        return preg_match('/^\P{C}+$/Du', $agent) === 1 ? mb_substr($agent, 0, 200) : null;
    }
}
