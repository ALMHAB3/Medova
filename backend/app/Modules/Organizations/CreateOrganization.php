<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Support\Facades\DB;

/** After the negotiation: the institution, its signed contract, the agreed rates and its manager, all or nothing. */
final class CreateOrganization
{
    /**
     * Inside Actor::run for an administrator. The manager is invited after the commit.
     *
     * @param  array{name: string, type: string, city: string}  $organization
     * @param  array{reference: string, signed_on: string, starts_on: string, ends_on: ?string}  $contract
     * @param  array<string, int>  $ratesBps  as CommissionRate::errors accepts them
     */
    public static function handle(array $organization, array $contract, array $ratesBps, string $managerPhone, string $managerName, bool $confirmDuplicate = false): Organization
    {
        Actor::ensureActive();

        if (! $confirmDuplicate) {
            self::refuseDuplicate($organization['name'], $organization['city']);
        }
        $organization = Organization::query()->findOrFail(DB::table('organizations')->insertGetId($organization));
        Contract::add($organization->id, $contract, $ratesBps);
        Manager::appoint($organization, $managerPhone, $managerName);
        Audit::allowed('organization_created', null, 'organization', $organization->id);

        return $organization;
    }

    /** Two that are added at the same moment, as by a second click, wait for each other here. */
    private static function refuseDuplicate(string $name, string $city): void
    {
        DB::select("select pg_advisory_xact_lock(hashtextextended('organization:' || app.comparable_name(?) || ':' || app.comparable_name(?), 0))", [$name, $city]);

        if (Organization::query()->whereRaw('app.comparable_name(name) = app.comparable_name(?) and app.comparable_name(city) = app.comparable_name(?)', [$name, $city])->exists()) {
            throw new ApiError('organization_exists', 'توجد مؤسسة بهذا الاسم في هذه المدينة. إن كانت مؤسسة أخرى فعلًا، فأكّد إضافتها.', 422);
        }
    }
}
