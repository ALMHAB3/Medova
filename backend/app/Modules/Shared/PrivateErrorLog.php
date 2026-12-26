<?php

namespace App\Modules\Shared;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Database messages contain row values: Laravel puts them in the SQL and PostgreSQL in its DETAIL line.
 * An exception caused by one is logged without any message, only what is needed to find the fault.
 */
final class PrivateErrorLog
{
    /** Returns false, which stops the default report, when it has logged the exception itself. */
    public static function report(Throwable $e): bool
    {
        for ($cause = $e; $cause && ! $cause instanceof PDOException; $cause = $cause->getPrevious());

        if (! $cause) {
            return true;
        }

        Log::error('Database error', array_filter([
            'exception' => $e::class,
            'cause' => $cause::class,
            'sqlstate' => $cause->errorInfo[0] ?? (string) $cause->getCode(),
            'sql' => $cause instanceof QueryException ? $cause->getSql() : null,
            'at' => self::location($cause),
        ]));

        return false;
    }

    /** The first line outside vendor, because every query exception is thrown from the framework. */
    private static function location(Throwable $e): string
    {
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            if (isset($frame['file']) && ! str_starts_with($frame['file'], base_path('vendor'))) {
                return $frame['file'].':'.$frame['line'];
            }
        }

        return $e->getFile().':'.$e->getLine();
    }
}
