<?php

namespace App\Modules\Shared;

use App\Modules\Shared\Http\AssignRequestId;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Appends to audit_logs, inside Actor::run only. The database itself records who acted and when. */
final class Audit
{
    /** The same as in the checks of audit_logs. */
    private const CODE = '/^[a-z][a-z0-9_]{2,63}$/D';

    /** Saved with the work or not at all. If it cannot be written, the work fails. */
    public static function allowed(string $action, ?string $patientId = null, ?string $subjectType = null, ?string $subjectId = null): void
    {
        Actor::ensureActive();

        self::write(self::entry('allowed', $action, $patientId, null, $subjectType, $subjectId));
    }

    /** For what was allowed and seen although the work is rolled back, such as a change that a record refused. */
    public static function allowedAnyway(string $action, ?string $patientId = null, ?string $subjectType = null, ?string $subjectId = null): void
    {
        self::afterwards(self::entry('allowed', $action, $patientId, null, $subjectType, $subjectId));
    }

    /** Written after the work has ended, so it stays when the denial rolls the work back. */
    public static function denied(string $action, ?string $patientId, string $reason, ?string $subjectType = null, ?string $subjectId = null): void
    {
        self::afterwards(self::entry('denied', $action, $patientId, $reason, $subjectType, $subjectId));
    }

    /** @param  array<string, ?string>  $entry */
    private static function afterwards(array $entry): void
    {
        Actor::afterwards(
            fn () => self::write($entry),
            // A value that is not a code may be why it failed, and may be private.
            fn () => Log::error(ucfirst($entry['outcome']).' audit entry not saved', array_map(
                fn (string $value) => preg_match(self::CODE, $value) ? $value : 'invalid',
                array_filter(['action' => $entry['action'], 'reason' => $entry['reason']]),
            )),
        );
    }

    /** @return array<string, ?string> */
    private static function entry(string $outcome, string $action, ?string $patientId, ?string $reason, ?string $subjectType, ?string $subjectId): array
    {
        return [
            'outcome' => $outcome,
            'action' => $action,
            'patient_id' => $patientId,
            'reason' => $reason,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'ip' => AssignRequestId::ip(),
            // A command or job that did not come from a request gets an id of its own.
            'request_id' => Context::remember('request_id', fn () => (string) Str::uuid7()),
        ];
    }

    /** @param  array<string, ?string>  $entry */
    private static function write(array $entry): void
    {
        DB::table('audit_logs')->insert($entry);
    }
}
