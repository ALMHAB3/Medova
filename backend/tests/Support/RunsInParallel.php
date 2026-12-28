<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/** Runs work in several real processes, each with its own connections, which all start at the same moment. */
trait RunsInParallel
{
    /**
     * @param  list<Closure(): mixed>  $works
     * @return list<mixed> what each returned
     */
    protected function parallel(array $works): array
    {
        $directory = sys_get_temp_dir().'/parallel-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);

        // A child would otherwise share, and break, the sockets of this process.
        $this->closeConnections();
        $children = [];

        try {
            foreach ($works as $i => $work) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    $this->child($work, "$directory/$i", "$directory/go");
                }
                $children[$i] = $pid;
            }

            $this->waitFor(fn () => count(glob("$directory/*.ready")) === count($works));
            touch("$directory/go");
            $this->waitFor(function () use (&$children) {
                $children = array_filter($children, fn (int $pid) => pcntl_waitpid($pid, $status, WNOHANG) === 0);

                return $children === [];
            });

            return array_map(function (int $i) use ($directory) {
                [$error, $result] = unserialize(file_get_contents("$directory/$i"));

                return $error === null ? $result : throw new RuntimeException("Process $i failed: $error");
            }, array_keys($works));
        } finally {
            foreach ($children as $pid) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            array_map(unlink(...), glob("$directory/*"));
            rmdir($directory);
        }
    }

    private function child(Closure $work, string $file, string $go): never
    {
        try {
            DB::select('select 1');
            Redis::ping();
            touch("$file.ready");
            $this->waitFor(fn () => file_exists($go));
            $result = [null, $work()];
        } catch (Throwable $e) {
            $result = [$e::class.': '.$e->getMessage(), null];
        }
        file_put_contents($file, serialize($result));

        // An ordinary exit would run PHPUnit's own shutdown a second time.
        posix_kill(getmypid(), SIGKILL);
        exit;
    }

    private function waitFor(Closure $ready): void
    {
        $end = microtime(true) + 30;

        while (! $ready()) {
            if (microtime(true) > $end) {
                throw new RuntimeException('The parallel processes did not finish in time.');
            }
            usleep(200);
            clearstatcache();
        }
    }

    private function closeConnections(): void
    {
        DB::purge('pgsql');
        DB::purge('pgsql_owner');
        DB::purge('pgsql_audit');
        Redis::purge('default');
    }
}
