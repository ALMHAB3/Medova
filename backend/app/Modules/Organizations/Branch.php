<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/** A place of an institution, inside Actor::run. Its staff see it, and its manager adds and renames it. */
class Branch extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public static function add(string $organizationId, string $name): self
    {
        $id = self::refuseTaken(fn () => self::query()->toBase()->insertGetId(['organization_id' => $organizationId, 'name' => $name]));
        Audit::allowed('branch_created', null, 'branch', $id);

        return self::query()->findOrFail($id);
    }

    public function rename(string $name): void
    {
        self::refuseTaken(fn () => $this->update(['name' => $name]));
        Audit::allowed('branch_renamed', null, 'branch', $this->id);
    }

    private static function refuseTaken(\Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('branch_exists', 'لمؤسستكم فرع بهذا الاسم من قبل.', 422);
        }
    }
}
