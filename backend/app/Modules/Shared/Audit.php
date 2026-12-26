<?php

namespace App\Modules\Shared;

use App\Modules\Shared\Http\AssignRequestId;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Appends to audit_logs, inside Actor::run only. The database itself records who acted and when. */
final class Audit
{
    /** Saved with the work or not at all. If it cannot be written, the work fails. */
    public static function allowed(string $action, ?string $patientId = null, ?string $subjectType = null, ?string $subjectId = null): void
    {
        Actor::ensureActive();

        self::write(self::entry($action, $patientId, [
            'outcome' => 'allowed',
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]));
    }

    /** Written after the work has ended, so it stays when the denial rolls the work back. */
    public static function denied(string $action, ?string $patientId, string $reason): void
    {
        $entry = self::entry($action, $patientId, ['outcome' => 'denied', 'reason' => $reason]);

        Actor::afterwards(fn () => self::write($entry));
    }

    /**
     * @param  array<string, ?string>  $details
     * @return array<string, ?string>
     */
    private static function entry(string $action, ?string $patientId, array $details): array
    {
        $request = request();

        return [
            'action' => $action,
            'patient_id' => $patientId,
            // Laravel invents a request from 127.0.0.1 for the console; only a real one has passed the middleware.
            'ip' => $request->attributes->has(AssignRequestId::class) ? ($request->ip() ?: null) : null,
            // A command or job that did not come from a request gets an id of its own.
            'request_id' => Context::remember('request_id', fn () => (string) Str::uuid7()),
            ...$details,
        ];
    }

    /** @param  array<string, ?string>  $entry */
    private static function write(array $entry): void
    {
        DB::table('audit_logs')->insert($entry);
    }
}
