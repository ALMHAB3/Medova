<?php

namespace App\Modules\Records;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** Who asks to open the patient's record and who may. Functions of the database give each patient only the own ones. */
final class PatientConsentController
{
    /** @return array{requests: list<array<string, ?string>>} those that can still be answered */
    public function requests(): array
    {
        return ['requests' => $this->shown('select * from app.my_consent_requests()')];
    }

    /** @return array{consents: list<array<string, ?string>>} */
    public function consents(): array
    {
        return ['consents' => $this->shown('select * from app.my_consents()')];
    }

    public function approve(string $consentRequest): Response
    {
        return $this->answer($consentRequest, 'approved');
    }

    public function decline(string $consentRequest): Response
    {
        return $this->answer($consentRequest, 'declined');
    }

    /** All active ones of that doctor in that institution. */
    public function revoke(string $consent): Response
    {
        $ended = DB::scalar('select app.revoke_consent(?)', [$consent]) ?? abort(404);

        if ($ended > 0) {
            Audit::allowed('consent_revoked', null, 'consent', $consent);
        }

        return response()->noContent();
    }

    /** The same answer again changes nothing and is no error: the first response may have been lost on the way. */
    private function answer(string $id, string $answer): Response
    {
        $now = DB::selectOne('select * from app.answer_consent_request(?, ?)', [$id, $answer]) ?? abort(404);

        if ($now->result === 'expired') {
            throw new ApiError('request_expired', 'انتهى وقت هذا الطلب. اطلب من الطبيب إرسال طلب جديد.', 422);
        }
        if ($now->result !== $answer) {
            throw new ApiError('already_answered', $now->result === 'approved'
                ? 'وافقت على هذا الطلب من قبل. لمنع الاطلاع اسحب الموافقة من قائمة الموافقات.'
                : 'رفضت هذا الطلب من قبل. إن غيّرت رأيك فاطلب من الطبيب إرسال طلب جديد.', 422);
        }
        if ($now->changed) {
            Audit::allowed("consent_$answer", null, 'consent_request', $id);
        }

        return response()->noContent();
    }

    /** @return list<array<string, ?string>> */
    private function shown(string $sql): array
    {
        return array_map(function (object $row) {
            foreach (['granted_at', 'expires_at', 'revoked_at'] as $time) {
                if (isset($row->$time)) {
                    $row->$time = CarbonImmutable::parse($row->$time)->toIso8601ZuluString();
                }
            }

            return (array) $row;
        }, DB::select($sql));
    }
}
