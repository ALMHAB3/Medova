<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\Actor;
use App\Modules\Shared\PlainText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The institution where someone acts now: for all its staff to read, and the rest for its manager (routes/api.php). */
final class OwnOrganizationController
{
    /** @return array<string, mixed> */
    public function show(): array
    {
        $organization = Organization::query()->findOrFail(Actor::organizationId());

        return $organization->only(['id', 'name', 'type', 'city'])
            + ['branches' => Branch::query()->where('organization_id', $organization->id)->orderBy('name')->get(['id', 'name'])->toArray()];
    }

    /** @return array{contracts: list<array<string, mixed>>} */
    public function contracts(): array
    {
        return ['contracts' => collect(Contract::history(Actor::organizationId()))->where('voided', false)
            ->map(fn (array $contract) => array_diff_key($contract, ['voided' => 0]))->values()->all()];
    }

    public function addBranch(Request $request): JsonResponse
    {
        return response()->json(Branch::add(Actor::organizationId(), $this->name($request))->only(['id', 'name']), 201);
    }

    /** @return array{id: string, name: string} */
    public function renameBranch(Request $request, string $branch): array
    {
        $branch = Branch::query()->where('organization_id', Actor::organizationId())->findOrFail($branch);
        $branch->rename($this->name($request));

        return $branch->only(['id', 'name']);
    }

    private function name(Request $request): string
    {
        PlainText::normalizeInput($request, 'name');

        return $request->validate(['name' => PlainText::nameRules(120)], attributes: ['name' => 'اسم الفرع'])['name'];
    }
}
