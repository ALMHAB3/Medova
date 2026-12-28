<?php

namespace App\Modules\Shared\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Queue\RedisQueue;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * Whether the server can work and is being looked after, for a monitor on the server itself. It tells which part has failed and
 * nothing else; why is in the log. It changes nothing, and answers also without the database or Redis: hence connections of its
 * own, which give up after two seconds.
 */
final class ReadinessController
{
    private const SECONDS = 2;

    /** Older than this has failed: one missed run is not yet a fault, two are. */
    private const OLDEST = [
        'last_backup_age_seconds' => 26 * 3600, // Once a day.
        'last_audit_export_age_seconds' => 45 * 60, // Every 15 minutes.
        'last_audit_flag_age_seconds' => 20 * 60, // Every 5 minutes, so this also shows that the scheduler runs.
        'queue_age_seconds' => 5 * 60, // A code by which someone recovers an account is good for ten.
    ];

    /** By which a proxy shows itself, in lower case. */
    private const PROXY_HEADERS = '/^(forwarded|via|x-forwarded.*|x-original-forwarded-for|x-real-ip|x-client-ip|cf-connecting-ip|true-client-ip)$/';

    /** With so many jobs waiting it is late, however old they are. */
    private const MOST_WAITING = 5000;

    public function __invoke(Request $request): JsonResponse
    {
        // The address of the connection, whatever a header says. Behind a proxy on this server everyone has that address too, so
        // whatever went through a proxy is refused.
        if (! in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1', '::ffff:127.0.0.1'], true) || preg_grep(self::PROXY_HEADERS, $request->headers->keys())) {
            abort(404);
        }

        $checks = $this->database() + $this->redis();
        $faults = array_diff($checks, ['ok']);
        $faults === [] || Log::warning('Not ready', ['checks' => $faults]);

        return new JsonResponse(['status' => $faults === [] ? 'ok' : 'failed', 'checks' => $checks], $faults === [] ? 200 : 503);
    }

    /** @return array<string, string> */
    private function database(): array
    {
        return $this->measure('database', ['wal_archiving', 'last_backup_age_seconds', 'last_audit_export_age_seconds', 'last_audit_flag_age_seconds'], function () {
            $limits = array_fill_keys(['lock_timeout', 'statement_timeout', 'transaction_timeout'], self::SECONDS.'s');
            $database = DB::connectUsing('readiness', ['options' => [PDO::ATTR_TIMEOUT => self::SECONDS], 'server_options' => $limits] + config('database.connections.pgsql'), force: true);

            try {
                return (array) $database->selectOne('select app.wal_archiving() as wal_archiving, app.backup_age() as last_backup_age_seconds,
                    export_seconds as last_audit_export_age_seconds, flag_seconds as last_audit_flag_age_seconds from app.audit_ages()');
            } finally {
                DB::purge('readiness');
            }
        });
    }

    /** @return array<string, string> */
    private function redis(): array
    {
        return $this->measure('redis', ['queue_age_seconds'], function () {
            // One second, because the password and the number of the database each wait for an answer.
            $config = config('database.redis');
            $config['readiness'] = ['timeout' => 1, 'read_timeout' => 1, 'max_retries' => 0, 'persistent' => false] + $config[config('queue.connections.redis.connection')];

            return ['queue_age_seconds' => self::queueAge(new RedisQueue(new RedisManager(app(), $config['client'], $config), config('queue.connections.redis.queue'), 'readiness'))];
        });
    }

    /** For how many seconds a job has been waiting that a worker could have taken. */
    private static function queueAge(RedisQueue $queue): int
    {
        $redis = $queue->getConnection();
        $name = $queue->getQueue(null);
        $now = now()->getTimestamp();

        // The oldest that nobody has tried yet. One that is tried again says when it was made, not since when it waits again.
        $since = [$now];
        for ($at = 0; $jobs = $redis->lrange($name, $at, $at + 499); $at += 500) {
            if ($at >= self::MOST_WAITING) {
                return PHP_INT_MAX;
            }
            $waiting = array_filter(array_map(fn (string $job) => json_decode($job), $jobs), fn (object $job) => $job->attempts === 0);
            if ($waiting !== []) {
                $since[] = reset($waiting)->createdAt;
                break;
            }
        }

        // For later, or taken by a worker: each with the time when it is to be tried (again). Only a worker looks after that.
        foreach (["$name:delayed", "$name:reserved"] as $set) {
            array_push($since, ...array_values($redis->zrange($set, 0, 0, ['withscores' => true])));
        }

        return (int) ($now - min($since));
    }

    /**
     * What $measure finds is known only if $dependency answers: otherwise that alone has failed.
     *
     * @param  list<string>  $names
     * @param  Closure(): array<string, int|bool|null>  $measure  a number is an age, null means never, and below zero a clock was put back
     * @return array<string, string>
     */
    private function measure(string $dependency, array $names, Closure $measure): array
    {
        try {
            $found = $measure();
        } catch (Throwable $e) {
            report($e);

            return [$dependency => 'failed'] + array_fill_keys($names, 'unknown');
        }
        $isWell = fn (string $name) => is_bool($found[$name]) ? $found[$name] : $found[$name] !== null && $found[$name] >= 0 && $found[$name] <= self::OLDEST[$name];

        return [$dependency => 'ok'] + array_combine($names, array_map(fn (string $name) => $isWell($name) ? 'ok' : 'failed', $names));
    }
}
