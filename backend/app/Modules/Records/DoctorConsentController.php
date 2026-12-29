<?php

namespace App\Modules\Records;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\FileNumber;
use App\Modules\Shared\KeyedHash;
use App\Modules\Shared\RateLimit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** A doctor asks a patient for consent by the file number, in the institution where the doctor acts now (routes/api.php). */
final class DoctorConsentController
{
    /**
     * The answer, the work and the limits are the same for a number that nobody has. Nothing is sent, because a message would
     * cost, could be used to flood a patient, and would tell by its queue: the patient finds the request in the app.
     */
    public function store(Request $request): JsonResponse
    {
        $doctor = $request->user()->id;
        $typed = $request->validate(['file_number' => ['bail', 'required', 'string', 'max:50']])['file_number'];

        try {
            $number = FileNumber::normalize($typed);
        } catch (ApiError $e) {
            RateLimit::take([['mistyped-file-numbers', $doctor, config('medova.limits.mistyped_file_numbers_per_doctor_per_hour'), 3600]]);

            throw $e;
        }
        RateLimit::take([
            ['consent-requests', $doctor, config('medova.limits.consent_requests_per_doctor_per_hour'), 3600],
            ['doctor-file-number-requests', "$doctor:$number", config('medova.limits.consent_requests_per_doctor_and_file_number_per_hour'), 3600],
            ['file-number-requests', $number, config('medova.limits.consent_requests_per_file_number_per_hour'), 3600],
        ]);
        $made = DB::selectOne('select * from app.request_consent(?, ?)', [$number, KeyedHash::of('consent.file_number', $number)]) ?? abort(404);
        Audit::allowed('consent_requested', null, 'consent_request', $made->request_id);

        return response()->json(['request_id' => $made->request_id, 'expires_at' => CarbonImmutable::parse($made->valid_until)->toIso8601ZuluString()], 202);
    }

    /**
     * The own ones that are pending, or approved with a consent that is still active: an application that was closed or loaded
     * again has lost their ids. Not audited, as for a single one: it says nothing that the doctor was not told before.
     *
     * @return array{requests: list<array<string, mixed>>} the newest first
     */
    public function index(): array
    {
        return ['requests' => array_map(
            fn (object $request) => ['id' => $request->id] + self::shown($request),
            DB::select('select * from app.doctor_consent_requests()'),
        )];
    }

    /** @return array<string, mixed> */
    public function show(string $consentRequest): array
    {
        return self::shown(DB::selectOne('select * from app.consent_request_status(?)', [$consentRequest]) ?? abort(404));
    }

    /** @return array<string, mixed> who the patient is only once they have approved, and while that consent is active */
    private static function shown(object $request): array
    {
        return [
            'status' => $request->status,
            'expires_at' => CarbonImmutable::parse($request->expires_at)->toIso8601ZuluString(),
            'patient' => $request->patient_id === null ? null : ['id' => $request->patient_id, 'name' => $request->patient_name],
            'consent_expires_at' => $request->consent_expires_at === null ? null : CarbonImmutable::parse($request->consent_expires_at)->toIso8601ZuluString(),
        ];
    }
}
