<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Contact;
use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Shared\ApiError;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * One role of one person in one institution, inside Actor::run. The database shows the memberships of an institution to its
 * staff and to administrators, and lets its manager change all but those of a manager and the own ones.
 *
 * full_name is what the institution wrote when it added the person, or what the person corrected. It is kept for each
 * institution, because whoever types a phone must not learn under which name its owner works elsewhere, or that they do.
 */
class StaffMembership extends Model
{
    public const ROLES = ['manager', 'reception', 'doctor', 'laboratory', 'pharmacist'];

    private const ALL = ['reception', 'doctor', 'laboratory', 'pharmacist'];

    /**
     * What a manager may give: the desk, which every type has, and who provides the services of the type
     * (CommissionRate::SERVICES). The database has the same rule.
     */
    public const ROLES_BY_TYPE = [
        'hospital' => self::ALL,
        'clinic' => self::ALL,
        'dental_clinic' => self::ALL,
        'laboratory' => ['reception', 'laboratory'],
        'pharmacy' => ['reception', 'pharmacist'],
    ];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return Builder<self> */
    public static function active(string $organizationId): Builder
    {
        return self::query()->where('organization_id', $organizationId)->whereNull('ended_at');
    }

    /** Someone who has a role in this institution already keeps the name they have there. */
    public static function add(string $organizationId, User $person, string $role, ?string $name = null, ?string $branchId = null): self
    {
        $known = self::active($organizationId)->where('user_id', $person->id)->whereNotNull('full_name')->value('full_name');

        try {
            $id = self::query()->toBase()->insertGetId(['organization_id' => $organizationId, 'user_id' => $person->id, 'role' => $role, 'full_name' => $known ?? $name, 'branch_id' => $branchId]);
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('already_has_role', 'لهذا الشخص هذا الدور في مؤسستكم من قبل.', 422);
        }

        return self::query()->findOrFail($id);
    }

    /** False if it has ended already, or is one that the actor may not end. */
    public function end(): bool
    {
        if (self::query()->whereKey($this->id)->whereNull('ended_at')->update(['ended_at' => now()]) !== 1) { // The database puts its own time.
            return false;
        }
        Invitations::endIfWithoutWork($this->user_id);

        return true;
    }

    /**
     * Without the id of the person, which tells when the account was made, and without whether they have accepted: either
     * would tell a manager that the person works elsewhere.
     *
     * @return array{id: string, full_name: ?string, phone: string, role: string, branch_id: ?string}
     */
    public function shown(User $person): array
    {
        return ['id' => $this->id, 'full_name' => $this->full_name, 'phone' => Contact::mask('sms', $person->phone), 'role' => $this->role, 'branch_id' => $this->branch_id];
    }

    /**
     * @param  Collection<int, self>  $memberships
     * @return Collection<string, User> by their ids
     */
    public static function people(Collection $memberships): Collection
    {
        return User::staff($memberships->pluck('user_id')->unique()->all())->keyBy('id');
    }
}
