<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/** Fake institutions only, with arbitrary rates that nobody agreed to. Use together with SignsInStaff. */
trait AddsOrganizations
{
    protected const ADMIN = '+218920000001';

    protected const MANAGER = '+218920000011';

    /** @return array{string, string} id and token */
    protected function administrator(): array
    {
        return [$this->staff(self::ADMIN, 'administrator'), $this->passedLogin(self::ADMIN)];
    }

    /** @return array<string, mixed> */
    protected function valid(array $change = []): array
    {
        return $change + [
            'name' => 'مستشفى الاختبار',
            'type' => 'hospital',
            'city' => 'مدينة المثال',
            'manager_phone' => '0920000011',
            'manager_name' => 'مدير الاختبار',
            'contract' => $this->contract(),
            'rates' => ['consultation' => 321, 'laboratory' => 4567],
        ];
    }

    /** @return array<string, ?string> */
    protected function contract(array $change = []): array
    {
        return $change + ['reference' => 'T-1', 'signed_on' => '2026-01-10', 'starts_on' => '2026-02-01', 'ends_on' => null];
    }

    protected function addOrganization(string $token, array $change = []): TestResponse
    {
        return $this->as($token)->postJson('/api/v1/admin/organizations', $this->valid($change));
    }

    protected function replaceContract(string $token, string $id, array $contract, array $rates = ['consultation' => 777], ?string $corrects = null): TestResponse
    {
        return $this->as($token)->postJson("/api/v1/admin/organizations/$id/contracts", ['contract' => $this->contract($contract + ['reference' => 'T-2']), 'rates' => $rates] + ($corrects === null ? [] : ['corrects' => $corrects]));
    }

    protected function acceptInvitation(?string $token = null): TestResponse
    {
        return $this->as(null)->postJson('/api/v1/auth/invitation/accept', ['token' => $token ?? $this->sender->lastInvitation(), 'password' => self::PASSWORD]);
    }

    /** A calendar day in Tripoli, so many days from today. */
    protected function day(int $days): string
    {
        return now('Africa/Tripoli')->addDays($days)->toDateString();
    }
}
