<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Where a member of staff works, before an institution is chosen. Functions of the database give each only the own memberships. */
final class OwnMembershipController
{
    /** @return array{organizations: list<array<string, mixed>>} suspended ones too, whose status explains why nothing works there */
    public function index(): array
    {
        return ['organizations' => collect(DB::select('select * from app.my_memberships()'))->groupBy('id')->map(fn (Collection $roles) => [
            'id' => $roles[0]->id,
            'name' => $roles[0]->name,
            'type' => $roles[0]->type,
            'city' => $roles[0]->city,
            'status' => $roles[0]->status,
            'full_name' => $roles[0]->full_name,
            'roles' => $roles->map(fn (object $role) => ['role' => $role->role, 'branch_id' => $role->branch_id])->all(),
        ])->values()->all()];
    }

    public function leave(string $organization): Response
    {
        $result = DB::scalar('select app.leave_organization(?)', [$organization]);

        if ($result === 'manager') {
            throw new ApiError('last_manager', 'أنت مدير هذه المؤسسة. اطلب من إدارة مدوفا تعيين مدير آخر أولًا.', 422);
        }
        abort_unless($result === 'left', 404);
        Audit::allowed('organization_left', null, 'organization', $organization);

        return response()->noContent();
    }
}
