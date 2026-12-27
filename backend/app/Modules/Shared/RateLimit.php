<?php

namespace App\Modules\Shared;

use Closure;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RedisException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Counts events in a sliding window. Without Redis everything it protects is refused. */
final class RateLimit
{
    /** One script, so parallel requests cannot all pass the check before any is counted. Returns the seconds to wait. */
    private const TAKE = <<<'LUA'
        local time = redis.call('TIME')
        local now = time[1] * 1000 + math.floor(time[2] / 1000)
        local wait = 0
        for i, key in ipairs(KEYS) do
            local max, window = tonumber(ARGV[2 * i]), tonumber(ARGV[2 * i + 1])
            redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window)
            if redis.call('ZCARD', key) >= max then
                local oldest = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
                wait = math.max(wait, tonumber(oldest[2]) + window - now)
            end
        end
        if wait > 0 then return math.ceil(wait / 1000) end
        for i, key in ipairs(KEYS) do
            redis.call('ZADD', key, now, ARGV[1])
            redis.call('PEXPIRE', key, ARGV[2 * i + 1])
        end
        return 0
        LUA;

    /**
     * Counts one event against every limit, or against none and throws 429 if one of them is full.
     *
     * @param  list<array{string, string, int, int}>  $limits  name, whom it is for (stored as a keyed hash), how many, in how many seconds
     * @return Closure(): void takes the event back
     */
    public static function take(array $limits): Closure
    {
        $id = (string) Str::uuid();
        $keys = $arguments = [];

        foreach ($limits as [$name, $whom, $max, $seconds]) {
            $keys[] = self::key($name, $whom);
            array_push($arguments, $max, $seconds * 1000);
        }

        try {
            $wait = Redis::eval(self::TAKE, count($keys), ...$keys, ...[$id, ...$arguments]);

            if (! is_int($wait)) {
                throw new RuntimeException('Redis did not run the limit.');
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

    /** Whether the event that take has just counted was the last one allowed. */
    public static function isFull(string $name, string $whom, int $max): bool
    {
        return Redis::zcard(self::key($name, $whom)) >= $max;
    }

    /** Starts the counter again. Never an error: at worst someone waits for the window to pass. */
    public static function forget(string $name, string $whom): void
    {
        rescue(fn () => Redis::del(self::key($name, $whom)));
    }

    private static function key(string $name, string $whom): string
    {
        return "limit:$name:".KeyedHash::of('limit', $whom);
    }
}
