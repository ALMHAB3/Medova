<?php

namespace Tests\Feature\Organizations;

use App\Modules\Accounts\Invitations;
use App\Modules\Accounts\User;
use App\Modules\Organizations\CommissionRate;
use App\Modules\Organizations\Contract;
use App\Modules\Organizations\Manager;
use App\Modules\Organizations\Organization;
use App\Modules\Shared\Actor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AddsOrganizations;
use Tests\Support\CommitsData;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignsIn;
use Tests\Support\SignsInStaff;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    use AddsOrganizations, CommitsData, RegistersPatients, RunsInParallel, SignsIn, SignsInStaff;

    private const URL = '/api/v1/admin/organizations';

    public function test_an_administrator_adds_an_institution_with_its_contract_rates_and_manager(): void
    {
        [$admin, $token] = $this->administrator();

        $added = $this->addOrganization($token)->assertStatus(201);

        $id = $added->json('id');
        $expected = [
            'id' => $id, 'name' => 'مستشفى الاختبار', 'type' => 'hospital', 'city' => 'مدينة المثال', 'status' => 'active', 'suspension_reason' => null,
            'manager' => ['phone' => '+21892*****11', 'accepted' => false],
            'contracts' => [[
                'id' => $added->json('contracts.0.id'), 'reference' => 'T-1', 'signed_on' => '2026-01-10', 'starts_on' => '2026-02-01', 'ends_on' => null, 'voided' => false,
                'rates' => ['consultation' => 321, 'laboratory' => 4567],
            ]],
        ];
        $added->assertExactJson($expected);
        $this->as($token)->getJson(self::URL."/$id")->assertOk()->assertExactJson($expected);
        $this->assertSame([self::MANAGER], array_column($this->sender->invitations, 0));

        $this->acceptInvitation()->assertNoContent();
        $this->as($token)->getJson(self::URL."/$id")->assertJsonPath('manager.accepted', true);
        $this->assertSame([['allowed', 'organization_created', $admin, $id]], $this->audit('organization%'));
    }

    /** Nothing else sent, so that a rate can come from nowhere. */
    #[TestWith([['rates' => []]])]
    #[TestWith([['rates' => null]])]
    #[TestWith([['rates' => '']])]
    #[TestWith([[]])]
    public function test_organization_without_rate_is_refused(array $rates): void
    {
        [, $token] = $this->administrator();
        $form = $rates + array_diff_key($this->valid(), ['rates' => 0]);

        $this->as($token)->postJson(self::URL, $form)->assertStatus(422)->assertJsonPath('error.code', 'rate_required');

        $this->assertNothingAdded();
    }

    public function test_no_public_route_creates_an_organization(): void
    {
        $this->as(null)->postJson(self::URL, $this->valid())->assertStatus(401);
        $this->as($this->patient())->postJson(self::URL, $this->valid())->assertStatus(404);
        $this->assertNothingAdded();

        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'admin/organizations')) {
                $this->assertContains($route->methods() !== ['GET', 'HEAD'] || str_ends_with($route->uri(), 'staff') ? 'platform-role:administrator' : 'platform-role:administrator,finance', $route->gatherMiddleware(), $route->uri());
            }
        }
    }

    #[TestWith(['support'])]
    #[TestWith(['finance'])]
    #[TestWith([null])]
    public function test_support_and_finance_cannot_create(?string $role): void
    {
        $this->staff(self::ADMIN, $role);
        $token = $this->passedLogin(self::ADMIN);

        $this->addOrganization($token)->assertStatus(404)->assertJsonPath('error.code', 'not_found');

        $this->assertNothingAdded();
    }

    public function test_finance_reads_but_support_the_manager_and_others_do_not(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $this->acceptInvitation()->assertNoContent();
        $this->staff('+218920000002', 'finance');
        $this->staff('+218920000003', 'support');

        $finance = $this->passedLogin('+218920000002');
        $this->as($finance)->getJson(self::URL)->assertOk()->assertJsonPath('organizations.0.id', $id);
        $this->as($finance)->getJson(self::URL."/$id")->assertOk()->assertJsonPath('contracts.0.rates.consultation', 321)->assertJsonPath('manager.phone', '+21892*****11');

        foreach (['+218920000003', self::MANAGER] as $phone) {
            $other = $this->passedLogin($phone);
            $this->as($other)->getJson(self::URL)->assertStatus(404);
            $this->as($other)->getJson(self::URL."/$id")->assertStatus(404);
        }
    }

    #[DataProvider('badRates')]
    public function test_a_rate_that_was_not_agreed_as_a_whole_number_is_refused(mixed $rates, string $field, string $type = 'hospital'): void
    {
        $this->unknownFields = ['rates.surgery'];
        [, $token] = $this->administrator();

        $response = $this->addOrganization($token, ['rates' => $rates, 'type' => $type])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertSame([$field], array_keys($response->json('error.fields')));
        $this->assertDoesNotMatchRegularExpression('/[a-z]{3,}/', $response->json('error.fields')[$field][0]);
        $this->assertNothingAdded();
    }

    /** The test's own encoder would drop the fraction. */
    public function test_a_whole_number_written_as_a_decimal_is_refused(): void
    {
        [, $token] = $this->administrator();

        foreach (['32.0', '3e2', '99999999999999999999'] as $rate) {
            $json = str_replace('321', $rate, json_encode($this->valid()));
            $this->as($token)->call('POST', self::URL, server: $this->transformHeadersToServerVars(['Authorization' => "Bearer $token", 'Content-Type' => 'application/json']), content: $json)
                ->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['rates.consultation']);
        }
        $this->assertNothingAdded();
    }

    public static function badRates(): array
    {
        return [
            'zero' => [['consultation' => 0], 'rates.consultation'],
            'negative' => [['consultation' => -5], 'rates.consultation'],
            'too high' => [['consultation' => 10001], 'rates.consultation'],
            'decimal' => [['consultation' => 32.5], 'rates.consultation'],
            'text' => [['consultation' => '321'], 'rates.consultation'],
            'true' => [['consultation' => true], 'rates.consultation'],
            'list' => [['consultation' => [321]], 'rates.consultation'],
            'missing for one service' => [['laboratory' => 321, 'consultation' => null], 'rates.consultation'],
            'unknown service' => [['consultation' => 321, 'surgery' => 321], 'rates'],
            'without services' => [[321], 'rates'],
            'one number' => [321, 'rates'],
            'service that a laboratory does not have' => [['laboratory' => 321, 'consultation' => 321], 'rates.consultation', 'laboratory'],
            'service that a pharmacy does not have' => [['laboratory' => 321], 'rates.laboratory', 'pharmacy'],
        ];
    }

    #[TestWith([1])]
    #[TestWith([10000])]
    public function test_rate_bounds_are_1_to_10000(int $rate): void
    {
        [, $token] = $this->administrator();

        $this->addOrganization($token, ['rates' => ['follow_up' => $rate]])->assertStatus(201)->assertJsonPath('contracts.0.rates', ['follow_up' => $rate]);
    }

    public function test_missing_rate_reports_which_service_and_no_default_is_used(): void
    {
        [, $token] = $this->administrator();
        $message = $this->addOrganization($token, ['rates' => ['laboratory' => 321, 'consultation' => null]])->json('error.fields')['rates.consultation'][0];
        $this->assertStringContainsString('الكشف', $message);

        // A service that the contract does not name has no rate at all.
        $id = $this->addOrganization($token, ['rates' => ['laboratory' => 321]])->assertStatus(201)->json('id');
        $this->assertSame(1, $this->owner()->table('commission_rates')->count());
        $this->assertSame([321, null, null, null], array_map(fn (string $service) => $this->rate($id, $service, '2026-06-01'), ['laboratory', 'consultation', 'follow_up', 'surgery']));
    }

    public function test_every_type_has_only_its_own_services(): void
    {
        [, $token] = $this->administrator();
        $all = ['consultation', 'laboratory', 'pharmacy', 'follow_up'];
        $allowed = ['hospital' => $all, 'clinic' => $all, 'dental_clinic' => $all, 'laboratory' => ['laboratory'], 'pharmacy' => ['pharmacy']];
        $this->assertSame($allowed, CommissionRate::SERVICES);

        foreach ($allowed as $type => $services) {
            foreach ($all as $service) {
                $this->addOrganization($token, ['name' => "اختبار $type $service", 'type' => $type, 'rates' => [$service => 321]])->assertStatus(in_array($service, $services, true) ? 201 : 422);
            }
        }
    }

    #[DataProvider('badForms')]
    public function test_an_invalid_form_is_refused(array $change, string $field): void
    {
        $this->travelTo('2026-06-15 21:59:59'); // One second before midnight in Tripoli.
        [, $token] = $this->administrator();
        $contract = ($change['contract'] ?? null) === null ? $this->contract() : $change['contract'] + $this->contract();

        $response = $this->addOrganization($token, (array_key_exists('contract', $change) && $change['contract'] === null ? [] : ['contract' => $contract]) + $change)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');

        $this->assertContains($field, array_keys($response->json('error.fields')));
        foreach ($response->json('error.fields') as $messages) {
            $this->assertDoesNotMatchRegularExpression('/[a-z_]{3,}/', $messages[0]);
        }
        $this->assertNothingAdded();
    }

    public static function badForms(): array
    {
        return [
            'no name' => [['name' => null], 'name'],
            'one letter' => [['name' => 'م'], 'name'],
            'letters that disappear' => [['name' => 'مـ'], 'name'],
            'long name' => [['name' => str_repeat('م', 121)], 'name'],
            'no letters' => [['name' => '123 -'], 'name'],
            'name that is a list' => [['name' => ['x']], 'name'],
            'type' => [['type' => 'spa'], 'type'],
            'no type' => [['type' => null], 'type'],
            'city' => [['city' => str_repeat('م', 61)], 'city'],
            'phone' => [['manager_phone' => '0212345678'], 'manager_phone'],
            'no phone' => [['manager_phone' => null], 'manager_phone'],
            'no name of the manager' => [['manager_name' => null], 'manager_name'],
            'digits in the name of the manager' => [['manager_name' => 'سالم 2'], 'manager_name'],
            'no contract' => [['contract' => null], 'contract'],
            'no reference' => [['contract' => ['reference' => null]], 'contract.reference'],
            'invisible sign' => [['contract' => ['reference' => "T\x01"]], 'contract.reference'],
            'signed tomorrow' => [['contract' => ['signed_on' => '2026-06-16']], 'contract.signed_on'],
            'not a date' => [['contract' => ['signed_on' => '2026-02-30']], 'contract.signed_on'],
            'no start' => [['contract' => ['starts_on' => null]], 'contract.starts_on'],
            'time in a date' => [['contract' => ['starts_on' => '2026-06-01 10:00']], 'contract.starts_on'],
            'starts more than a year ahead' => [['contract' => ['starts_on' => '2027-06-16']], 'contract.starts_on'],
            'signed in the last century' => [['contract' => ['signed_on' => '1999-12-31']], 'contract.signed_on'],
            'started in the last century' => [['contract' => ['starts_on' => '1999-12-31']], 'contract.starts_on'],
            'ends in the next century' => [['contract' => ['ends_on' => '2100-01-01']], 'contract.ends_on'],
            'ended yesterday' => [['contract' => ['ends_on' => '2026-06-14']], 'contract.ends_on'],
            'ends before it starts' => [['contract' => ['ends_on' => '2026-01-31']], 'contract.ends_on'],
            'confirmation that is a text' => [['confirm_duplicate' => 'true'], 'confirm_duplicate'],
        ];
    }

    public function test_fields_that_nobody_asked_for_are_ignored(): void
    {
        $this->unknownFields = ['status', 'id', 'contract.id', 'contract.created_at', 'contract.organization_id'];
        [, $token] = $this->administrator();

        $this->addOrganization($token, ['status' => 'suspended', 'id' => 'x', 'contract' => $this->contract(['id' => 'x', 'created_at' => 'x', 'organization_id' => 'x'])])
            ->assertStatus(201)->assertJsonPath('status', 'active');
    }

    /** At this moment it is the 15th in UTC and the 16th in Tripoli. */
    public function test_days_are_those_of_tripoli_and_a_contract_may_last_one_day(): void
    {
        $this->travelTo('2026-06-15 22:00:00');
        [, $token] = $this->administrator();

        $id = $this->addOrganization($token, ['contract' => $this->contract(['signed_on' => '٢٠٢٦-٠٦-١٦', 'starts_on' => '2026-06-16', 'ends_on' => '2026-06-16'])])->assertStatus(201)->assertJsonPath('contracts.0.signed_on', '2026-06-16')->json('id');

        $this->assertSame(321, $this->rate($id, 'consultation', now()));
        $this->assertNull($this->rate($id, 'consultation', now()->subSecond()));
        $this->assertNull($this->rate($id, 'consultation', now()->addDay()));
    }

    public function test_the_outermost_dates_are_accepted(): void
    {
        $this->travelTo('2026-06-15 12:00:00');
        [, $token] = $this->administrator();

        $this->addOrganization($token, ['contract' => $this->contract(['signed_on' => '2000-01-01', 'starts_on' => '2000-01-01', 'ends_on' => '2099-12-31'])])->assertStatus(201);
        $this->addOrganization($token, ['name' => 'عيادة أخرى', 'contract' => $this->contract(['starts_on' => '2027-06-15'])])->assertStatus(201);
    }

    /** What people type differently is one name for the comparison, and is saved as it was typed. */
    #[TestWith(['عيادة الأمل', 'عياده الامل'])]
    #[TestWith(['مستشفى إيمان', 'مستشفي ايمان'])]
    #[TestWith(['مركز آمن', 'مركز امن'])]
    #[TestWith(['عيادة الياسمين الكبرى', 'عیادة الیاسمین الکبری'])]
    #[TestWith(['عيادة المُثنّى', 'عيادة المثنى'])]
    #[TestWith(['عيادة ٢', 'عيادة 2'])]
    public function test_spellings_of_one_name_are_a_duplicate(string $first, string $second): void
    {
        [, $token] = $this->administrator();
        $this->addOrganization($token, ['name' => $first, 'city' => 'مدينة المثال'])->assertStatus(201)->assertJsonPath('name', $first);

        $this->addOrganization($token, ['name' => $second, 'city' => 'مدينه المثال'])->assertStatus(422)->assertJsonPath('error.code', 'organization_exists');
        $this->addOrganization($token, ['name' => $second, 'confirm_duplicate' => true])->assertStatus(201)->assertJsonPath('name', $second);
    }

    /** Presentation forms, a joiner and a variation selector, none of which can be seen. */
    public function test_letters_that_only_look_different_are_saved_as_the_ordinary_ones(): void
    {
        [, $token] = $this->administrator();

        $this->addOrganization($token, ['name' => "\u{FEE3}\u{FEAE}\u{034F}\u{FEDB}\u{FE0F}\u{FEB0} Test"])->assertStatus(201)->assertJsonPath('name', 'مركز Test');
    }

    public function test_names_have_one_spelling_and_a_second_of_the_same_city_must_be_confirmed(): void
    {
        [, $token] = $this->administrator();
        $this->addOrganization($token, ['name' => "  عيادة \u{200F} الاختبـــار  Test ", 'city' => 'مدينة  المثال'])->assertStatus(201)
            ->assertJsonPath('name', 'عيادة الاختبار Test')->assertJsonPath('city', 'مدينة المثال');

        $same = ['name' => 'عيادة الاختبار TEST', 'manager_phone' => '0920000012'];
        $this->addOrganization($token, $same)->assertStatus(422)->assertJsonPath('error.code', 'organization_exists');
        $this->addOrganization($token, $same + ['confirm_duplicate' => false])->assertStatus(422);
        $this->assertSame([1, 0], [$this->owner()->table('organizations')->count(), $this->owner()->table('users')->where('phone', '+218920000012')->count()]);

        $this->addOrganization($token, $same + ['confirm_duplicate' => true])->assertStatus(201);
        $this->addOrganization($token, $same + ['city' => 'مدينة أخرى'])->assertStatus(201);
    }

    public function test_two_at_once_with_the_same_name_add_one(): void
    {
        [, $token] = $this->administrator();

        $results = $this->parallel(array_fill(0, 3, fn () => $this->addOrganization($token)->status()));

        sort($results);
        $this->assertSame([201, 422, 422], $results);
        $this->assertSame(1, $this->owner()->table('organizations')->count());
    }

    /** Both are saved with one person, whose phone is new. */
    public function test_two_at_once_with_the_same_manager_share_the_account(): void
    {
        [, $token] = $this->administrator();

        $results = $this->parallel(array_map(fn (string $name) => fn () => $this->addOrganization($token, ['name' => $name])->status(), ['عيادة أولى', 'عيادة ثانية']));

        $this->assertSame([201, 201], $results);
        $this->assertSame(1, $this->owner()->table('users')->where('phone', self::MANAGER)->count());
        $this->assertSame(2, $this->owner()->table('staff_memberships')->count());
    }

    public function test_manager_receives_invitation_after_commit_only(): void
    {
        [$admin, $token] = $this->administrator();
        $this->useRedisQueue();

        // Refused for its name, after everything else was valid: nothing is saved and nobody is invited.
        $this->addOrganization($token)->assertStatus(201);
        $this->addOrganization($token, ['manager_phone' => '0920000012'])->assertStatus(422);
        $this->assertSame([], $this->sender->invitations);
        $this->assertSame(1, Redis::llen('queues:default'));
        $this->assertStringNotContainsString('920000011', Redis::lindex('queues:default', 0));

        $this->runQueue();

        $this->assertSame([self::MANAGER], array_column($this->sender->invitations, 0));
        $manager = $this->owner()->table('staff_memberships')->value('user_id');
        $this->assertSame([['allowed', 'invitation_sent', $admin, $manager]], $this->audit('invitation_sent'));
    }

    public function test_a_failed_message_is_tried_again_and_does_not_undo_the_institution(): void
    {
        [, $token] = $this->administrator();
        $this->useRedisQueue();
        $this->sender->down = true;
        $this->addOrganization($token)->assertStatus(201);
        $this->runQueue();

        $this->sender->down = false;
        $this->travel(2)->minutes();
        $this->runQueue();

        $this->acceptInvitation()->assertNoContent();
    }

    public function test_invitation_whose_job_was_lost_can_be_sent_again(): void
    {
        [$admin, $token] = $this->administrator();
        $this->useRedisQueue();
        $id = $this->addOrganization($token)->json('id');
        Redis::del('queues:default');
        $resend = fn (string $id) => $this->as($token)->postJson(self::URL."/$id/invitation");

        $resend($id)->assertNoContent();
        $this->assertSame([['allowed', 'invitation_sent', $admin, $this->owner()->table('staff_memberships')->value('user_id')]], $this->audit('invitation_sent'));
        $first = $this->sender->lastInvitation();
        $resend($id)->assertNoContent();

        $this->acceptInvitation($first)->assertStatus(422);
        $this->acceptInvitation()->assertNoContent();
        $resend($id)->assertStatus(422)->assertJsonPath('error.code', 'already_accepted');
        $resend((string) Str::uuid7())->assertStatus(404);
    }

    /** The notice for other staff says how to leave, which a manager cannot. */
    public function test_a_new_manager_is_told_of_that_role_on_acceptance(): void
    {
        [, $token] = $this->administrator();
        $this->addOrganization($token)->assertStatus(201);
        $this->takeNotices();

        $this->acceptInvitation()->assertNoContent();

        $this->assertSame([['sms', self::MANAGER, 'manager_appointed']], $this->takeNotices());
    }

    public function test_an_active_account_becomes_manager_as_it_is_and_is_told(): void
    {
        [, $token] = $this->administrator();
        $id = $this->staff(self::MANAGER);
        $before = $this->owner()->table('users')->where('id', $id)->first();

        $organization = $this->addOrganization($token)->assertStatus(201)->assertJsonPath('manager.accepted', true)->json('id');

        $this->assertSame([], $this->sender->invitations);
        $this->assertSame([['sms', self::MANAGER, 'manager_appointed']], $this->takeNotices());
        $this->assertEquals($before, $this->owner()->table('users')->where('id', $id)->first());
        $this->assertSame([$id, $organization, 'manager'], array_values((array) $this->owner()->table('staff_memberships')->first(['user_id', 'organization_id', 'role'])));
    }

    public function test_the_manager_can_be_replaced(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $old = $this->sender->lastInvitation();
        $replace = fn (string $phone) => $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => $phone, 'manager_name' => 'مدير آخر']);

        $replace('092 000 0011')->assertStatus(422)->assertJsonPath('error.code', 'already_manager');
        $replace('0212345678')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $replace('0920000012')->assertOk()->assertJsonPath('manager', ['phone' => '+21892*****12', 'accepted' => false]);

        // The first one has no work any more, so the open invitation ended.
        $this->acceptInvitation($old)->assertStatus(422)->assertJsonPath('error.code', 'invalid_invitation');
        $this->assertSame([self::MANAGER, '+218920000012'], array_column($this->sender->invitations, 0));
        $this->acceptInvitation()->assertNoContent();
        $this->assertSame([false, true], $this->owner()->table('staff_memberships')->orderBy('id')->pluck('ended_at')->map(fn ($at) => $at === null)->all());
        $this->assertContains(['allowed', 'organization_manager_replaced', $admin, $id], $this->audit('organization%'));
        $this->as($token)->postJson(self::URL.'/'.Str::uuid7().'/manager', ['phone' => '0920000012', 'manager_name' => 'مدير آخر'])->assertStatus(404);
    }

    /** The queue was slow: whoever lost the work meanwhile is not invited. */
    public function test_a_late_job_does_not_invite_a_manager_who_was_replaced(): void
    {
        [, $token] = $this->administrator();
        $this->useRedisQueue();
        $id = $this->addOrganization($token)->json('id');
        $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => '0920000012', 'manager_name' => 'مدير آخر'])->assertOk();

        $this->runQueue();

        $this->assertSame(['+218920000012'], array_column($this->sender->invitations, 0));
    }

    /** The invitation is made while the replacement is not saved yet: whichever comes second must see the first. */
    public function test_an_invitation_made_during_a_replacement_does_not_survive_it(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $old = User::query()->where('phone', self::MANAGER)->sole();

        $this->parallel([
            fn () => Actor::run($admin, null, function () use ($id) {
                Manager::replace(Organization::lock($id), '0920000012', 'مدير آخر');
                usleep(600_000);
            }),
            function () use ($old, $admin) {
                usleep(300_000);
                app(Invitations::class)->send($old, $admin);
            },
        ]);

        $this->assertSame(0, $this->owner()->table('staff_invitations')->where('user_id', $old->id)->count());
    }

    public function test_a_replaced_manager_who_is_active_is_told(): void
    {
        [, $token] = $this->administrator();
        $this->staff(self::MANAGER);
        $id = $this->addOrganization($token)->json('id');
        $this->takeNotices();

        $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => '0920000012', 'manager_name' => 'مدير آخر'])->assertOk();

        $this->assertSame([['sms', self::MANAGER, 'manager_role_ended']], $this->takeNotices());
    }

    /** Too many messages went to this phone in the last hour, so the job waits until one more is allowed. */
    public function test_an_invitation_beyond_the_limit_is_sent_when_the_limit_allows(): void
    {
        [, $token] = $this->administrator();
        $this->useRedisQueue();
        $id = $this->addOrganization($token)->json('id');
        Redis::del('queues:default');
        foreach (range(1, 3) as $i) {
            $this->as($token)->postJson(self::URL."/$id/invitation")->assertNoContent();
        }
        // Replaced and appointed again: the earlier invitation ended meanwhile.
        $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => '0920000012', 'manager_name' => 'مدير آخر'])->assertOk();
        $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => self::MANAGER, 'manager_name' => 'مدير آخر'])->assertOk();

        $this->runQueue();
        $this->assertCount(3, $this->sender->invitations);
        $waiting = Redis::zrange('queues:default:delayed', 0, -1, ['withscores' => true]);
        $this->assertCount(1, $waiting);
        $this->assertEqualsWithDelta(3600, current($waiting) - time(), 60);

        // An hour later. The counter has the clock of Redis, so the limit is raised instead.
        config(['medova.limits.sends_per_destination_per_hour' => 4]);
        $this->travel(61)->minutes();
        $this->runQueue();

        $this->assertCount(4, $this->sender->invitations);
        $this->acceptInvitation()->assertNoContent();
    }

    public function test_a_job_that_never_gets_through_gives_up_and_says_so_without_personal_data(): void
    {
        [, $token] = $this->administrator();
        $this->useRedisQueue();
        $this->addOrganization($token)->assertStatus(201);
        config(['medova.limits.sends_per_destination_per_hour' => 0]);
        Log::spy();

        foreach (range(1, 12) as $i) {
            $this->runQueue();
            $this->travel(61)->minutes();
        }

        $this->assertSame([0, 0], [Redis::llen('queues:default'), Redis::zcard('queues:default:delayed')]);
        $user = $this->owner()->table('staff_memberships')->value('user_id');
        Log::shouldHaveReceived('error')->with('Invitation not sent', ['user_id' => $user])->once();
    }

    public function test_an_invitation_stays_while_the_person_manages_another_institution(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $this->addOrganization($token, ['name' => 'عيادة أخرى'])->assertStatus(201);
        $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => '0920000012', 'manager_name' => 'مدير آخر'])->assertOk();

        $this->acceptInvitation(array_column($this->sender->invitations, 1)[1])->assertNoContent();
    }

    /** The other half: a platform role that is taken away leaves the work as a manager. */
    public function test_an_invitation_stays_when_a_manager_loses_a_platform_role(): void
    {
        [, $token] = $this->administrator();
        $this->addOrganization($token);
        $id = $this->as($token)->postJson('/api/v1/admin/platform-staff', ['phone' => self::MANAGER, 'role' => 'support'])->assertStatus(201)->json('id');

        $this->as($token)->deleteJson("/api/v1/admin/platform-staff/$id/roles/support")->assertNoContent();

        $this->acceptInvitation()->assertNoContent();
    }

    public function test_two_replacements_of_the_manager_at_once_leave_one_manager(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');

        $results = $this->parallel(array_map(fn (string $phone) => fn () => $this->as($token)->postJson(self::URL."/$id/manager", ['phone' => $phone, 'manager_name' => 'مدير آخر'])->status(), ['0920000012', '0920000013']));

        $this->assertSame([200, 200], $results);
        $this->assertSame([3, 1], [$this->owner()->table('staff_memberships')->count(), $this->owner()->table('staff_memberships')->whereNull('ended_at')->count()]);
    }

    public function test_new_contract_keeps_old_rate_readable(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $from = $this->day(3);

        $replaced = $this->replaceContract($token, $id, ['starts_on' => $from])->assertStatus(201);

        // The newest first.
        $this->assertSame([['T-2', $from, null, ['consultation' => 777]], ['T-1', '2026-02-01', $this->day(2), ['consultation' => 321, 'laboratory' => 4567]]],
            array_map(fn (array $c) => [$c['reference'], $c['starts_on'], $c['ends_on'], $c['rates']], $replaced->json('contracts')));
        $this->assertSame([321, 777, 4567, null], [
            $this->rate($id, 'consultation', $this->day(2)), $this->rate($id, 'consultation', $from),
            $this->rate($id, 'laboratory', $this->day(2)), $this->rate($id, 'laboratory', $from), // Not agreed again.
        ]);
        $this->assertNull($this->rate($id, 'consultation', '2026-01-31'));
        $this->assertContains(['allowed', 'contract_replaced', $admin, $id], $this->audit('contract%'));
    }

    public function test_a_replacement_that_does_not_fit_is_refused(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token, ['contract' => $this->contract(['starts_on' => $this->day(-10)])])->json('id');
        $refuse = fn (string $code, array $contract, array $rates = ['consultation' => 777]) => $this->replaceContract($token, $id, $contract, $rates)->assertStatus(422)->assertJsonPath('error.code', $code);

        $refuse('contract_starts_too_early', ['starts_on' => $this->day(-11)]);
        $refuse('contract_starts_too_early', ['starts_on' => $this->day(-10)]);
        // These days had a rate already.
        $refuse('contract_starts_in_past', ['starts_on' => $this->day(-1)]);
        $refuse('contract_reference_taken', ['starts_on' => $this->day(1), 'reference' => 'T-1']);
        $refuse('rate_required', ['starts_on' => $this->day(1)], []);
        $refuse('validation_failed', ['starts_on' => $this->day(1)], ['consultation' => '777']);
        $refuse('validation_failed', ['starts_on' => $this->day(1), 'ends_on' => $this->day(0)]);
        $this->replaceContract($token, (string) Str::uuid7(), ['starts_on' => $this->day(1)])->assertStatus(404);
        $this->assertSame([['T-1', null]], $this->owner()->table('institution_contracts')->get()->map(fn ($c) => [$c->reference, $c->ends_on])->all());

        $this->replaceContract($token, $id, ['starts_on' => $this->day(1)])->assertStatus(201);
        $refuse('future_contract_exists', ['starts_on' => $this->day(5), 'reference' => 'T-3']);
    }

    public function test_a_contract_that_starts_too_far_ahead_does_not_replace_one(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $year = now('Africa/Tripoli')->addYearNoOverflow();

        $this->replaceContract($token, $id, ['starts_on' => $year->copy()->addDay()->toDateString()])->assertStatus(422)->assertJsonPath('error.fields', fn (array $fields) => array_keys($fields) === ['contract.starts_on']);
        $this->replaceContract($token, $id, ['starts_on' => $year->toDateString()])->assertStatus(201);
    }

    /** A mistyped year, for example. The corrected one may keep the reference. */
    public function test_a_first_contract_that_has_not_started_can_be_corrected(): void
    {
        [$admin, $token] = $this->administrator();
        $wrong = $this->addOrganization($token, ['contract' => $this->contract(['starts_on' => $this->day(300)])]);
        [$id, $contract] = [$wrong->json('id'), $wrong->json('contracts.0.id')];
        $right = ['starts_on' => $this->day(0), 'reference' => 'T-1'];

        // Not by accident: without saying so, a waiting contract stays.
        $this->replaceContract($token, $id, $right)->assertStatus(422)->assertJsonPath('error.code', 'future_contract_exists');
        $this->replaceContract($token, $id, ['starts_on' => $this->day(-1)], corrects: $contract)->assertStatus(422)->assertJsonPath('error.code', 'contract_starts_in_past');
        $this->replaceContract($token, $id, $right, corrects: 'x')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $corrected = $this->replaceContract($token, $id, $right, corrects: $contract)->assertStatus(201);

        // The void one stays readable with its rates, and counts for nothing.
        $this->assertSame([[true, ['consultation' => 321, 'laboratory' => 4567]], [false, ['consultation' => 777]]], array_map(fn (array $c) => [$c['voided'], $c['rates']], $corrected->json('contracts')));
        $this->assertSame([777, 777, null], [$this->rate($id, 'consultation', $this->day(0)), $this->rate($id, 'consultation', $this->day(400)), $this->rate($id, 'laboratory', $this->day(400))]);
        $this->assertSame([['allowed', 'contract_voided', $admin, $contract], ['allowed', 'contract_replaced', $admin, $id]], $this->audit('contract%'));
    }

    /** The present contract runs on to the day before the corrected one, whether that is earlier or later. */
    #[TestWith([5])]
    #[TestWith([100])]
    #[TestWith([1])]
    public function test_a_correction_moves_the_end_of_the_present_contract(int $days): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $waiting = $this->replaceContract($token, $id, ['starts_on' => $this->day(50)], ['consultation' => 555])->json('contracts.0.id');

        $this->replaceContract($token, $id, ['starts_on' => $this->day($days)], corrects: $waiting)->assertStatus(201);

        $this->assertSame([321, 777], [$this->rate($id, 'consultation', $this->day($days - 1)), $this->rate($id, 'consultation', $this->day($days))]);
        $this->assertSame($this->day($days - 1), $this->owner()->table('institution_contracts')->where('reference', 'T-1')->value('ends_on'));
    }

    /** Its own end was agreed, so a correction does not carry it past that. */
    public function test_a_correction_never_extends_a_contract_beyond_the_agreed_end(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token, ['contract' => $this->contract(['ends_on' => $this->day(60)])])->json('id');
        $waiting = $this->replaceContract($token, $id, ['starts_on' => $this->day(50)], ['consultation' => 555])->json('contracts.0.id');

        $this->replaceContract($token, $id, ['starts_on' => $this->day(100)], corrects: $waiting)->assertStatus(201);

        $this->assertSame([321, null, null, 777], array_map(fn (int $days) => $this->rate($id, 'consultation', $this->day($days)), [60, 61, 99, 100]));
    }

    public function test_only_the_waiting_contract_of_the_institution_can_be_corrected(): void
    {
        [, $token] = $this->administrator();
        $first = $this->addOrganization($token);
        $id = $first->json('id');
        $other = $this->addOrganization($token, ['name' => 'عيادة أخرى', 'contract' => $this->contract(['starts_on' => $this->day(9)])])->json('contracts.0.id');
        $refuse = fn (string $contract) => $this->replaceContract($token, $id, ['starts_on' => $this->day(5), 'reference' => 'T-3'], corrects: $contract)->assertStatus(422)->assertJsonPath('error.code', 'contract_not_correctable');

        $refuse($first->json('contracts.0.id')); // It has started.
        $refuse($other);
        $waiting = $this->replaceContract($token, $id, ['starts_on' => $this->day(7)])->json('contracts.0.id');
        $this->replaceContract($token, $id, ['starts_on' => $this->day(8)], corrects: $waiting)->assertStatus(201);
        $refuse($waiting); // It is void already.
    }

    public function test_two_corrections_at_once_make_one(): void
    {
        [, $token] = $this->administrator();
        $added = $this->addOrganization($token, ['contract' => $this->contract(['starts_on' => $this->day(300)])]);
        [$id, $contract] = [$added->json('id'), $added->json('contracts.0.id')];

        $results = $this->parallel(array_map(fn (int $n) => fn () => $this->replaceContract($token, $id, ['starts_on' => $this->day($n), 'reference' => "T-$n"], corrects: $contract)->status(), [2, 3]));

        sort($results);
        $this->assertSame([201, 422], $results);
        $this->assertSame([2, 1], [$this->owner()->table('institution_contracts')->count(), $this->owner()->table('institution_contracts')->whereNull('voided_at')->count()]);
    }

    public function test_a_contract_that_started_today_is_replaced_from_tomorrow(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token, ['contract' => $this->contract(['starts_on' => $this->day(0)])])->json('id');

        $this->replaceContract($token, $id, ['starts_on' => $this->day(1)])->assertStatus(201)->assertJsonPath('contracts.1.ends_on', $this->day(0));
        $this->assertSame([321, 777], [$this->rate($id, 'consultation', $this->day(0)), $this->rate($id, 'consultation', $this->day(1))]);
    }

    /** The last agreed day of one is the first of the other, so it goes to the new one. */
    public function test_a_contract_may_start_on_the_last_day_of_the_present_one(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token, ['contract' => $this->contract(['ends_on' => $this->day(5)])])->json('id');

        $this->replaceContract($token, $id, ['starts_on' => $this->day(5)])->assertStatus(201)->assertJsonPath('contracts.1.ends_on', $this->day(4));
    }

    public function test_the_services_of_a_new_contract_depend_on_the_type_too(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token, ['type' => 'pharmacy', 'rates' => ['pharmacy' => 321]])->json('id');

        $this->replaceContract($token, $id, ['starts_on' => $this->day(1)], ['laboratory' => 777])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        $this->replaceContract($token, $id, ['starts_on' => $this->day(1)], ['pharmacy' => 777])->assertStatus(201);
    }

    public function test_a_contract_from_today_and_one_after_a_gap(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $this->replaceContract($token, $id, ['starts_on' => $this->day(0)])->assertStatus(201)->assertJsonPath('contracts.1.ends_on', $this->day(-1));

        // This one ended a while ago, so nothing is taken from it, and the gap stays without a rate.
        $end = $this->day(-20);
        $this->travel(-30)->days();
        $ended = $this->addOrganization($token, ['name' => 'عيادة منتهية', 'contract' => $this->contract(['ends_on' => $end])])->json('id');
        $this->travelBack();
        $this->replaceContract($token, $ended, ['starts_on' => $this->day(-10)])->assertStatus(201)->assertJsonPath('contracts.1.ends_on', $this->day(-20));
        $this->assertSame([321, null, 777], array_map(fn (int $days) => $this->rate($ended, 'consultation', $this->day($days)), [-20, -15, -10]));
    }

    public function test_two_replacements_at_once_make_one_contract(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');

        $results = $this->parallel(array_map(fn (int $n) => fn () => $this->replaceContract($token, $id, ['starts_on' => $this->day($n), 'reference' => "T-$n"])->status(), [2, 3]));

        sort($results);
        $this->assertSame([201, 422], $results);
        $this->assertSame(2, $this->owner()->table('institution_contracts')->count());
    }

    public function test_an_institution_is_suspended_for_a_reason_and_reactivated(): void
    {
        [$admin, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');
        $post = fn (string $action, array $data = [], ?string $of = null) => $this->as($token)->postJson(self::URL.'/'.($of ?? $id)."/$action", $data);

        foreach ([[], ['reason' => 'because'], ['reason' => ['contract_breach']]] as $data) {
            $post('suspend', $data)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $post('reactivate')->assertStatus(422)->assertJsonPath('error.code', 'already_active');
        $post('suspend', ['reason' => 'contract_breach'])->assertNoContent();
        $post('suspend', ['reason' => 'safety_concern'])->assertStatus(422)->assertJsonPath('error.code', 'already_suspended');
        $this->as($token)->getJson(self::URL."/$id")->assertJsonPath('status', 'suspended')->assertJsonPath('suspension_reason', 'contract_breach');
        $post('reactivate')->assertNoContent();
        $this->as($token)->getJson(self::URL."/$id")->assertJsonPath('status', 'active')->assertJsonPath('suspension_reason', null);
        $post('suspend', ['reason' => 'contract_breach'], (string) Str::uuid7())->assertStatus(404);

        $this->assertSame([
            ['allowed', 'organization_created', $admin, $id],
            ['allowed', 'organization_suspended_contract_breach', $admin, $id],
            ['allowed', 'organization_reactivated', $admin, $id],
        ], $this->audit('organization%'));
    }

    public function test_two_suspensions_at_once_make_one(): void
    {
        [, $token] = $this->administrator();
        $id = $this->addOrganization($token)->json('id');

        $results = $this->parallel(array_map(fn (string $reason) => fn () => $this->as($token)->postJson(self::URL."/$id/suspend", ['reason' => $reason])->status(), ['contract_breach', 'safety_concern']));

        sort($results);
        $this->assertSame([204, 422], $results);
        $this->assertCount(1, $this->audit('organization_suspended%'));
    }

    public function test_the_list_is_in_pages_with_the_newest_first(): void
    {
        [, $token] = $this->administrator();
        $ids = array_map(fn (int $i) => $this->addOrganization($token, ['name' => "عيادة $i"])->json('id'), range(1, 3));
        config(['medova.page_size' => 2]);

        $first = $this->as($token)->getJson(self::URL)->assertOk()->assertJsonPath('next', $ids[1]);
        $this->assertSame([$ids[2], $ids[1]], array_column($first->json('organizations'), 'id'));
        $this->assertSame(['id', 'name', 'type', 'city', 'status'], array_keys($first->json('organizations.0')));
        $this->as($token)->getJson(self::URL."?before=$ids[1]")->assertOk()->assertJsonPath('next', null)->assertJsonCount(1, 'organizations')->assertJsonPath('organizations.0.id', $ids[0]);
        $this->as($token)->getJson(self::URL.'?before=x')->assertStatus(422);
        $this->as($token)->getJson(self::URL.'/x')->assertStatus(404);
    }

    private function rate(string $id, string $service, CarbonImmutable|\DateTimeInterface|string $at): ?int
    {
        return Actor::run($this->owner()->table('platform_roles')->value('user_id'), null, fn () => Contract::rateFor($id, $service, CarbonImmutable::parse($at)));
    }

    private function assertNothingAdded(): void
    {
        foreach (['organizations', 'institution_contracts', 'commission_rates', 'staff_memberships'] as $table) {
            $this->assertSame(0, $this->owner()->table($table)->count());
        }
        $this->assertSame([], $this->sender->invitations);
    }
}
