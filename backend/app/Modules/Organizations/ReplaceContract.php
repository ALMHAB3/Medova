<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The only way to change a rate: a new contract, which ends the present one on the day before it starts. A contract that has
 * not started yet can be corrected: it becomes void, and the new one takes its place.
 */
final class ReplaceContract
{
    /**
     * Inside Actor::run for an administrator.
     *
     * @param  array{reference: string, signed_on: string, starts_on: string, ends_on: ?string}  $contract
     * @param  array<string, int>  $ratesBps  as CommissionRate::errors accepts them
     * @param  ?string  $corrects  the id of the contract that has not started, so that none is made void by accident or twice
     */
    public static function handle(string $organizationId, array $contract, array $ratesBps, ?string $corrects = null): Organization
    {
        $organization = Organization::lock($organizationId);
        $inForce = fn () => Contract::query()->where('organization_id', $organization->id)->whereNull('voided_at')->orderByDesc('starts_on');
        $last = $inForce()->firstOrFail();
        $from = $contract['starts_on'];
        $today = Contract::day();

        if ($corrects !== null) {
            $last = self::void($last, strtolower($corrects), $today, $inForce);
        } elseif ($last->starts_on > $today) {
            throw new ApiError('future_contract_exists', 'لهذه المؤسسة عقد لم يبدأ بعد. إن كان فيه خطأ، فصحّحه بدل إضافة عقد آخر.', 422);
        }

        if ($inForce()->where('reference', $contract['reference'])->exists()) {
            throw new ApiError('contract_reference_taken', 'لهذه المؤسسة عقد بهذا الرقم من قبل.', 422);
        }
        if ($last && $from <= $last->starts_on) {
            throw new ApiError('contract_starts_too_early', 'يجب أن يبدأ العقد الجديد بعد بداية العقد الحالي.', 422);
        }
        $isCovered = $last && ($last->agreed_ends_on === null || $last->agreed_ends_on >= $from);
        if ($from < $today && ($isCovered || $corrects !== null)) {
            throw new ApiError('contract_starts_in_past', 'لا تتغير نسبة يوم مضى. ابدأ هذا العقد من اليوم أو بعده.', 422);
        }

        // After a correction this may be later than before, but never beyond the end that was agreed.
        $last?->update(['ends_on' => $isCovered ? CarbonImmutable::parse($from)->subDay()->toDateString() : $last->agreed_ends_on]);
        Contract::add($organization->id, $contract, $ratesBps);
        Audit::allowed('contract_replaced', null, 'organization', $organization->id);

        return $organization;
    }

    /** Returns the contract before it, if there is one. */
    private static function void(Contract $last, string $corrects, string $today, Closure $inForce): ?Contract
    {
        if ($last->id !== $corrects || $last->starts_on <= $today) {
            throw new ApiError('contract_not_correctable', 'لا يُصحَّح إلا العقد الذي لم يبدأ بعد. حدّث الصفحة وتأكد من العقود.', 422);
        }
        $last->update(['voided_at' => now()]);
        Audit::allowed('contract_voided', null, 'institution_contract', $last->id);

        return $inForce()->first();
    }
}
