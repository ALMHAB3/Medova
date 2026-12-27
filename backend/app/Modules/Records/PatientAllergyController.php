<?php

namespace App\Modules\Records;

use App\Modules\Accounts\Patient;
use App\Modules\Shared\Audit;
use App\Modules\Shared\RateLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The patient's own allergies, always open to them. Reading is not audited, because it is no news to anyone; a change is. */
final class PatientAllergyController
{
    /** @return array<string, mixed> with what was withdrawn */
    public function index(): array
    {
        $patient = $this->own();

        return Allergy::overview($patient) + ['withdrawn' => Allergy::withdrawn($patient)];
    }

    public function store(Request $request): JsonResponse
    {
        $patient = $this->ownToChange();
        $id = Allergy::add($patient, $request, fn () => $this->audit(RecordAccess::ALLERGY_WITHDRAWN, $patient));
        $this->audit(RecordAccess::ALLERGY_ADDED, $patient);

        return response()->json(['id' => $id], 201);
    }

    public function storeNoneKnown(): JsonResponse
    {
        $patient = $this->ownToChange();
        $id = Allergy::stateNoneKnown($patient);
        $this->audit(RecordAccess::NO_ALLERGIES_STATED, $patient);

        return response()->json(['id' => $id], 201);
    }

    public function withdraw(string $allergy): Response
    {
        $patient = $this->ownToChange();

        if (Allergy::withdraw($patient, $allergy)) {
            $this->audit(RecordAccess::ALLERGY_WITHDRAWN, $patient);
        }

        return response()->noContent();
    }

    /** The database shows a patient only the own row. */
    private function own(): string
    {
        return Patient::query()->soleValue('id');
    }

    private function ownToChange(): string
    {
        $patient = $this->own();
        RateLimit::take([['own-record-changes', $patient, config('medova.limits.own_record_changes_per_patient_per_hour'), 3600]]);

        return $patient;
    }

    private function audit(string $action, string $patient): void
    {
        Audit::allowed($action, null, 'patient', $patient);
    }
}
