<?php

namespace App\Modules\Shared;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** The connection of the role medova_audit, for the commands that copy and watch the audit. Nothing else may use it. */
final class AuditDatabase
{
    private const CONNECTION = 'pgsql_audit';

    /**
     * Runs $work alone: false, and nothing has run, if another process is at the same task. The lock belongs to the connection,
     * so it lasts over many short transactions and ends with the process, however that ends. A lost connection is an error and
     * not opened again, because the lock would be gone.
     *
     * @param  Closure(Connection): mixed  $work
     */
    public static function alone(string $task, Closure $work): bool
    {
        $database = DB::connection(self::CONNECTION);

        try {
            if (! $database->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', ["audit:$task"])) {
                return false;
            }
            $database->setReconnector(fn () => throw new AuditArchiveError('The connection to the database was lost.'));
            $work($database);

            return true;
        } finally {
            DB::purge(self::CONNECTION);
        }
    }
}
