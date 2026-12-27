<?php

namespace App\Modules\Organizations;

use App\Modules\Accounts\Workplace;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Database\Eloquent\Model;

/** Inside Actor::run: the database shows all institutions to administrators and finance, and to staff the one that they act in. Only administrators change them. */
class Organization extends Model
{
    /** Codes only: a text could name a person. Each is also part of an audit action. */
    public const SUSPENSION_REASONS = ['contract_breach', 'unpaid_dues', 'licence_problem', 'safety_concern', 'institution_request'];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** 404 if there is none. Whatever changes an institution holds it first, so that changes come one after another. */
    public static function lock(string $id): self
    {
        return self::query()->lockForUpdate()->findOrFail($id);
    }

    public function workplace(): Workplace
    {
        return new Workplace($this->id, $this->name);
    }

    public function suspend(string $reason): void
    {
        if ($this->status === 'suspended') {
            throw new ApiError('already_suspended', 'هذه المؤسسة موقوفة من قبل.', 422);
        }
        $this->update(['status' => 'suspended', 'suspension_reason' => $reason]);
        Audit::allowed("organization_suspended_$reason", null, 'organization', $this->id);
    }

    public function reactivate(): void
    {
        if ($this->status === 'active') {
            throw new ApiError('already_active', 'هذه المؤسسة تعمل، وليست موقوفة.', 422);
        }
        $this->update(['status' => 'active', 'suspension_reason' => null]);
        Audit::allowed('organization_reactivated', null, 'organization', $this->id);
    }
}
