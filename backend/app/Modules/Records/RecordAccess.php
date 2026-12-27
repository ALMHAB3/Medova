<?php

namespace App\Modules\Records;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use Traversable;

/**
 * The only way to read or write the record of a patient who is someone else. Who may is decided by the database
 * (app.may_open_record). The medical tables are closed to the application, and the functions that lead to them raise an error
 * for a record that is not open here (app.require_record). Patients reach their own record without this.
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
     * Returns what $work returns, which must be complete. While $work runs, the functions of the database give this part of this
     * record and no other. A change whose work returns false changed nothing, and is audited as a reading.
     *
     * It counts only if the record was open from before the work until after it. Otherwise all of it is undone and refused,
     * whatever the work returned or threw. A revocation waits meanwhile. Whatever happens later in the request, the audit has
     * one entry: the content may have gone out in an error too.
     *
     * @param  Closure(): mixed  $work
     */
    public static function open(string $patientId, string $action, Closure $work): mixed
    {
        $part = self::ACTIONS[$action] ?? throw new LogicException('Not an action on a record.');
        $reading = "{$part}_read";
        self::limit();
        $outer = DB::scalar("select current_setting('app.open_record', true)") ?? '';
        $until = DB::scalar('select app.open_record(?, ?)', [$patientId, $part]) ?? self::refuse($patientId, $action);

        $level = DB::transactionLevel();

        try {
            return DB::transaction(function () use ($patientId, $part, $until, $action, $reading, $work) {
                $result = $work();

                if (self::isLazy($result)) {
                    throw new LogicException('What is read from a record must be complete, because it is closed again.');
                }
                if (! self::isStillOpen($patientId, $part, $until)) {
                    throw new LogicException('Refused below.');
                }
                Audit::allowed($result === false ? $reading : $action, null, 'patient', $patientId);
                Audit::seen($reading, true, 'patient', $patientId);

                return $result;
            });
        } catch (Throwable $e) {
            // Without its transaction, after a lost connection, the database does not know who is asking.
            if (DB::transactionLevel() === $level && ! self::isStillOpen($patientId, $part, $until)) {
                self::refuse($patientId, $action);
            }
            Audit::seen($reading, false, 'patient', $patientId);

            throw $e;
        } finally {
            if (DB::transactionLevel() === $level) {
                DB::select("select set_config('app.open_record', ?, true)", [$outer]);
            }
        }
    }

    /** By the same consent: a new one would not make up for what the work could not see before it. */
    private static function isStillOpen(string $patientId, string $part, string $until): bool
    {
        return DB::scalar('select app.may_open_record(?, ?) and clock_timestamp() < ?', [$patientId, $part, $until]);
    }

    /** Something that reads only later, when the record is closed or nobody acts any more, also inside a list. */
    private static function isLazy(mixed $result): bool
    {
        if (is_array($result) || $result instanceof Collection) {
            foreach ($result as $item) {
                if (self::isLazy($item)) {
                    return true;
                }
            }

            return false;
        }

        return $result instanceof Traversable || $result instanceof Closure || $result instanceof Builder || $result instanceof StreamedResponse;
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
