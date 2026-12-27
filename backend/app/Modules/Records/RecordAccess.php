<?php

namespace App\Modules\Records;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only way to read or write the record of a patient who is someone else. Who may is decided by the database
 * (app.may_open_record), which row security asks again for every row. Patients reach their own record without this.
 */
final class RecordAccess
{
    public const ALLERGIES_READ = 'allergies_read';

    public const ALLERGY_ADDED = 'allergy_added';

    public const ALLERGY_WITHDRAWN = 'allergy_withdrawn';

    public const NO_ALLERGIES_STATED = 'no_allergies_stated';

    /** The part of the record that each belongs to, whose reading is called "<part>_read". Their names for the patient are in lang/ar/access.php. */
    public const ACTIONS = [
        self::ALLERGIES_READ => 'allergies',
        self::ALLERGY_ADDED => 'allergies',
        self::ALLERGY_WITHDRAWN => 'allergies',
        self::NO_ALLERGIES_STATED => 'allergies',
    ];

    /**
     * Returns what $work returns, which must be complete: nothing lazy or streamed, because it would be read when the actor
     * is gone. It counts only if the record was open from before the work until after it. Otherwise a consent that expires
     * on the way would leave an empty list, which reads as "nothing is recorded". Meanwhile a revocation waits.
     *
     * @param  Closure(): mixed  $work
     */
    public static function open(string $patientId, string $action, Closure $work): mixed
    {
        $part = self::ACTIONS[$action] ?? throw new LogicException('Not an action on a record.');
        self::limit();
        $until = DB::scalar('select app.open_record(?, ?)', [$patientId, $part]) ?? self::refuse($patientId, $action);
        Audit::allowed($action, null, 'patient', $patientId);

        try {
            // A savepoint, so that the database can still be asked after an error.
            $result = DB::transaction($work);
        } catch (QueryException $e) {
            // Row security refuses a write with this. If the record is still open, something else is wrong.
            $e->getCode() === '42501' && ! self::isStillOpen($patientId, $part, $until) ? self::refuse($patientId, $action) : throw $e;
        } catch (ApiError $e) {
            // "Recorded already" and the like tell what is in the record, but undo the entry above.
            Audit::allowedAnyway("{$part}_read", null, 'patient', $patientId);

            throw $e;
        }

        return self::isStillOpen($patientId, $part, $until) ? $result : self::refuse($patientId, $action);
    }

    /** By the same consent: a new one would not make up for what the work could not see before it. */
    private static function isStillOpen(string $patientId, string $part, string $until): bool
    {
        return DB::scalar('select app.may_open_record(?, ?) and clock_timestamp() < ?', [$patientId, $part, $until]);
    }

    /** Whether there is such a patient is not said, neither here nor to the caller. */
    private static function refuse(string $patientId, string $action): never
    {
        $reason = DB::scalar('select app.record_refusal(?)', [$patientId]);
        Audit::denied($action, null, $reason, 'patient', $patientId);

        throw new ApiError('record_closed', str_starts_with($reason, 'consent_')
            ? 'انتهت الموافقة على فتح هذا الملف. اطلب من المريض موافقة جديدة.'
            : 'هذا الملف مغلق. اطلب من المريض الموافقة على فتحه.', 404);
    }

    private static function limit(): void
    {
        try {
            RateLimit::take([['record-requests', Actor::userId(), config('medova.limits.record_requests_per_person_per_minute'), 60]]);
        } catch (ApiError) {
            // Without the counter the record opens all the same: a doctor must not miss an allergy, and the audit has every request.
        }
    }
}
