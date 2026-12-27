<?php

namespace App\Modules\Records;

use App\Modules\Shared\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The allergies of someone else, always through RecordAccess::open. */
final class DoctorAllergyController
{
    /** @return array<string, mixed> */
    public function index(string $patient): array
    {
        return RecordAccess::open($patient, RecordAccess::ALLERGIES_READ, fn () => Allergy::overview($patient));
    }

    public function store(Request $request, string $patient): JsonResponse
    {
        $id = RecordAccess::open($patient, RecordAccess::ALLERGY_ADDED, fn () => Allergy::add($patient, $request,
            fn () => Audit::allowed(RecordAccess::ALLERGY_WITHDRAWN, null, 'patient', $patient)));

        return response()->json(['id' => $id], 201);
    }

    public function storeNoneKnown(string $patient): JsonResponse
    {
        return response()->json(['id' => RecordAccess::open($patient, RecordAccess::NO_ALLERGIES_STATED, fn () => Allergy::stateNoneKnown($patient))], 201);
    }

    public function withdraw(string $patient, string $allergy): Response
    {
        RecordAccess::open($patient, RecordAccess::ALLERGY_WITHDRAWN, fn () => Allergy::withdraw($patient, $allergy));

        return response()->noContent();
    }
}
