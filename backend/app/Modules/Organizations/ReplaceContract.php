<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Carbon\CarbonImmutable;

/** The only way to change a rate: a new contract, which ends the present one on the day before it starts. */
final class ReplaceContract
{
    /**
     * Inside Actor::run for an administrator.
     *
     * @param  array{reference: string, signed_on: string, starts_on: string, ends_on: ?string}  $contract
     * @param  array<string, int>  $ratesBps  as CommissionRate::errors accepts them
     */
    public static function handle(string $organizationId, array $contract, array $ratesBps): Organization
    {
        $organization = Organization::lock($organizationId);
        $contracts = Contract::query()->where('organization_id', $organization->id);
        $last = (clone $contracts)->orderByDesc('starts_on')->firstOrFail();
        $from = $contract['starts_on'];
        $today = Contract::day();

        if ((clone $contracts)->where('reference', $contract['reference'])->exists()) {
            throw new ApiError('contract_reference_taken', 'لهذه المؤسسة عقد بهذا الرقم من قبل.', 422);
        }
        if ($last->starts_on > $today) {
            throw new ApiError('future_contract_exists', 'لهذه المؤسسة عقد لم يبدأ بعد. أضف العقد التالي بعد أن يبدأ.', 422);
        }
        if ($from <= $last->starts_on) {
            throw new ApiError('contract_starts_too_early', 'يجب أن يبدأ العقد الجديد بعد بداية العقد الحالي.', 422);
        }
        if ($last->ends_on === null || $last->ends_on >= $from) {
            if ($from < $today) {
                throw new ApiError('contract_starts_in_past', 'هذه الأيام يغطيها العقد الحالي، ولا تتغير نسبة يوم مضى. ابدأ العقد الجديد من اليوم أو بعده.', 422);
            }
            $last->update(['ends_on' => CarbonImmutable::parse($from)->subDay()->toDateString()]);
        }
        Contract::add($organization->id, $contract, $ratesBps);
        Audit::allowed('contract_replaced', null, 'organization', $organization->id);

        return $organization;
    }
}
