<?php

namespace App\Modules\Organizations;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Never changed after it is saved, except that a later contract ends it, or a corrected one makes it void before its first
 * day. A void one is history only. Its dates are days in Tripoli, as Y-m-d.
 */
class Contract extends Model
{
    protected $table = 'institution_contracts';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * The agreed rate in basis points at this moment, or null if none was agreed. There is no other rate to fall back
     * on, so the caller must refuse the service. Null as well for an actor who may not read the contract.
     */
    public static function rateFor(string $organizationId, string $service, CarbonInterface $at): ?int
    {
        $day = self::day($at);

        return DB::table('commission_rates')->join('institution_contracts', 'id', '=', 'contract_id')
            ->whereNull('voided_at')->where('organization_id', $organizationId)->where('service_type', $service)->where('starts_on', '<=', $day)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $day))->value('rate_bps');
    }

    /** The day in Tripoli, now or at a given moment. */
    public static function day(?CarbonInterface $at = null): string
    {
        return ($at ?? CarbonImmutable::now())->toImmutable()->setTimezone('Africa/Tripoli')->toDateString();
    }

    /**
     * @param  array{reference: string, signed_on: string, starts_on: string, ends_on: ?string}  $contract
     * @param  array<string, int>  $ratesBps
     */
    public static function add(string $organizationId, array $contract, array $ratesBps): void
    {
        $id = DB::table('institution_contracts')->insertGetId(['organization_id' => $organizationId] + $contract);

        // The database refuses, at the end, a contract that got none.
        DB::table('commission_rates')->insert(array_map(
            fn (string $service, int $rate) => ['contract_id' => $id, 'service_type' => $service, 'rate_bps' => $rate],
            array_keys($ratesBps), $ratesBps,
        ));
    }

    /** @return list<array<string, mixed>> all of an institution, void ones too, with their rates, the latest start first */
    public static function history(string $organizationId): array
    {
        $contracts = self::query()->where('organization_id', $organizationId)->orderByDesc('starts_on')->orderByDesc('id')->get();
        $rates = DB::table('commission_rates')->whereIn('contract_id', $contracts->modelKeys())->orderBy('service_type')->get()->groupBy('contract_id');

        return $contracts->map(fn (self $contract) => $contract->only(['id', 'reference', 'signed_on', 'starts_on', 'ends_on']) + ['voided' => $contract->voided_at !== null, 'rates' => $rates[$contract->id]->pluck('rate_bps', 'service_type')->all()])->all();
    }
}
