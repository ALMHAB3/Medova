<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use Closure;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RedisException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** At most 3 sends to one destination and 10 from one address in any 60 minutes. Without Redis nothing is sent. */
final class SendLimit
{
    private const PER_DESTINATION = 3;

    private const PER_IP = 10;

    /** One script, so parallel requests cannot all pass the check before any is counted. Returns the seconds to wait. */
    private const TAKE = <<<'LUA'
        local time = redis.call('TIME')
        local now = time[1] * 1000 + math.floor(time[2] / 1000)
        local wait = 0
        for i, key in ipairs(KEYS) do
            redis.call('ZREMRANGEBYSCORE', key, '-inf', now - 3600000)
            if redis.call('ZCARD', key) >= tonumber(ARGV[i + 1]) then
                local oldest = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
                wait = math.max(wait, tonumber(oldest[2]) + 3600000 - now)
            end
        end
        if wait > 0 then return math.ceil(wait / 1000) end
        for _, key in ipairs(KEYS) do
            redis.call('ZADD', key, now, ARGV[1])
            redis.call('PEXPIRE', key, 3600000)
        end
        return 0
        LUA;

    /**
     * Counts one send. Both arguments are keyed hashes, never the plain values.
     *
     * @return Closure(): void gives the send back, for when it failed
     */
    public function take(string $destinationHash, ?string $ipHash): Closure
    {
        $limits = ["code-sends:to:$destinationHash" => self::PER_DESTINATION];
        if ($ipHash !== null) {
            $limits["code-sends:ip:$ipHash"] = self::PER_IP;
        }
        $keys = array_keys($limits);
        $id = (string) Str::uuid();

        try {
            $wait = Redis::eval(self::TAKE, count($keys), ...$keys, ...[$id, ...array_values($limits)]);

            if (! is_int($wait)) {
                throw new RuntimeException('Redis did not run the send limit.');
            }
        } catch (RedisException|RuntimeException $e) {
            report($e);
            throw new ApiError('unavailable', 'الخدمة غير متاحة الآن. حاول مرة أخرى لاحقًا.', 503);
        }

        if ($wait > 0) {
            throw new TooManyRequestsHttpException($wait);
        }

        return function () use ($keys, $id) {
            foreach ($keys as $key) {
                rescue(fn () => Redis::zrem($key, $id));
            }
        };
    }
}
