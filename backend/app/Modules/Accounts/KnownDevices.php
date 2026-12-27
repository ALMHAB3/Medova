<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\KeyedHash;
use Illuminate\Support\Facades\DB;

/** The devices that have logged in to an account. The database shows them only to that account, inside Actor::run. */
final class KnownDevices
{
    /** Whoever read the database could otherwise pass for a known device. */
    public static function hash(string $deviceId): string
    {
        return KeyedHash::of('device', strtolower($deviceId));
    }

    public static function has(string $userId, string $deviceId): bool
    {
        return DB::table('known_devices')->where('user_id', $userId)->where('device_hash', self::hash($deviceId))->exists();
    }

    /** Returns true for a new device, unless it is the first one of the account. */
    public static function remember(string $userId, string $deviceId): bool
    {
        // The last part does not yet see the row that the first part inserts.
        return DB::scalar(<<<'SQL'
            with seen as (
                insert into known_devices (user_id, device_hash) values (?, ?)
                on conflict (user_id, device_hash) do update set last_seen_at = now()
                returning old.user_id is null as is_new
            )
            select is_new and exists (select from known_devices where user_id = ?) from seen
            SQL, [$userId, self::hash($deviceId), $userId]);
    }
}
