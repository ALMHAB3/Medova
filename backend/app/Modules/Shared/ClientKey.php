<?php

namespace App\Modules\Shared;

use App\Modules\Shared\Http\AssignRequestId;

/** What every limit counts as one client. */
final class ClientKey
{
    /** Null outside a request. */
    public static function current(): ?string
    {
        return self::of(AssignRequestId::ip());
    }

    /** An IPv6 subscriber has a whole /64 and could use a new address each time; an IPv4 address is one client. */
    public static function of(?string $ip): ?string
    {
        $bytes = $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) ? inet_pton($ip) : false;

        return match (true) {
            $bytes === false => null,
            strlen($bytes) === 4 => inet_ntop($bytes),
            str_starts_with($bytes, str_repeat("\0", 10)."\xFF\xFF") => inet_ntop(substr($bytes, 12)), // IPv4 inside IPv6.
            default => inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64',
        };
    }
}
