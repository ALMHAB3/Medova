<?php

namespace Tests\Feature\Records;

use App\Modules\Records\RecordAccess;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\TestCase;

/** The one door to a patient's record. What is behind it here are the allergies, which AllergyTest is about. */
class RecordAccessTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, RunsInParallel, SignsIn;

    public function test_doctor_with_consent_reads_and_an_allowed_entry_exists(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();

        $this->read($doctor, $this->patientId($patient))->assertOk()->assertJsonPath('status', 'listed')->assertJsonPath('allergies.0.substance', 'بنسلين');

        $this->assertSame([['allowed', null, $doctor->id, $doctor->organization, $this->patientId($patient)]], $this->looks());
    }

    public function test_doctor_without_consent_gets_404_and_a_denied_entry(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin(consent: false);
        $id = $this->patientId($patient);

        $this->read($doctor, $id)->assertStatus(404)->assertJsonPath('error.code', 'record_closed')->assertDontSee('بنسلين');

        $this->assertSame([['denied', 'no_consent', $doctor->id, $doctor->organization, $id]], $this->looks());
    }

    /** Whether there is such a patient, and what others may do, is nobody's business. */
    public function test_every_record_without_consent_is_closed_in_the_same_way(): void
    {
        [$doctor, $consented] = $this->patientWithPenicillin();
        $colleague = Actors::doctor($doctor->organization);
        $elsewhere = $doctor->in(Actors::organization());
        Actors::member($elsewhere->organization, 'doctor', $doctor->id);
        $revoked = Actors::patient();
        $this->revokeNow($revoked, $this->consent($doctor, $revoked));
        $unknown = (string) Str::uuid7();
        $answers = [];

        foreach ([[$doctor, $unknown], [$doctor, $this->patientId(Actors::patient())], [$colleague, $this->patientId($consented)], [$elsewhere, $this->patientId($consented)], [$colleague, $this->patientId($revoked)]] as [$who, $id]) {
            foreach (['getJson', 'postJson'] as $method) {
                DB::enableQueryLog();
                $response = $this->as($who)->$method($this->url($id));
                $queries = preg_grep('/personal_access_tokens/', array_column(DB::getQueryLog(), 'query'), PREG_GREP_INVERT);
                DB::flushQueryLog();
                DB::disableQueryLog();
                $answers[] = [$response->status(), $response->getContent(), array_diff_key($response->headers->all(), ['date' => 0, 'x-request-id' => 0]), array_values($queries)];
            }
        }

        $this->assertCount(1, array_unique($answers, SORT_REGULAR));
        $this->assertSame(404, $answers[0][0]);
        // The audit knows which of them was nobody, and still what was tried.
        $entry = $this->owner()->table('audit_logs')->where('subject_id', $unknown)->first();
        $this->assertSame(['denied', 'no_consent', null, 'patient'], [$entry->outcome, $entry->reason, $entry->patient_id, $entry->subject_type]);
        $this->as($doctor)->getJson($this->url('x'))->assertStatus(404)->assertJsonPath('error.code', 'not_found');
    }

    public function test_consent_ending_between_two_reads_closes_the_second(): void
    {
        $ends = [
            'consent_expired' => fn (SignedIn $doctor, SignedIn $patient, string $consent) => $this->age('consents', $consent, '24 hours'),
            'consent_revoked' => fn (SignedIn $doctor, SignedIn $patient, string $consent) => $this->revokeNow($patient, $consent),
            'consent_ended' => function (SignedIn $doctor) {
                $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->update(['ended_at' => now()]);
                Actors::member($doctor->organization, 'doctor', $doctor->id);
            },
        ];

        foreach ($ends as $reason => $end) {
            [$doctor, $patient, $consent] = $this->patientWithPenicillin();
            $id = $this->patientId($patient);
            $this->read($doctor, $id)->assertOk();
            $never = $this->read(Actors::doctor($doctor->organization), $id)->json('error.message');

            $end($doctor, $patient, $consent);

            $message = $this->read($doctor, $id)->assertStatus(404)->assertJsonPath('error.code', 'record_closed')->json('error.message');
            $this->assertStringContainsString('انتهت الموافقة', $message);
            $this->assertStringNotContainsString('انتهت', $never);
            $this->as($doctor)->postJson($this->url($id), ['substance' => 'أسبرين'])->assertStatus(404)->assertJsonPath('error.message', $message);
            $this->assertSame([$reason, $reason], array_column(array_slice($this->looks(), -2), 1));
            $this->consent($doctor, $patient);
            $this->read($doctor, $id)->assertOk();
        }
        $this->assertSame(3, $this->owner()->table('allergies')->count());
    }

    /** An empty list would say that nothing is recorded, so an access that ends on the way must be refused as a whole. */
    public function test_a_consent_that_ends_during_the_work_refuses_all_of_it(): void
    {
        $table = fn () => DB::table('allergies');
        $works = ['read' => fn (string $id) => $table()->count(), 'write' => fn (string $id) => $table()->insert(['patient_id' => $id, 'kind' => 'allergy', 'substance' => 'أسبرين'])];
        $ends = [
            'consent_expired' => fn () => usleep(600_000),
            'not_staff_here' => fn (SignedIn $doctor) => $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->update(['ended_at' => now()]),
        ];

        foreach ($works as $work) {
            foreach ($ends as $reason => $end) {
                [$doctor, $patient, $consent] = $this->patientWithPenicillin();
                $id = $this->patientId($patient);
                $this->age('consents', $consent, '23:59:59.6');

                try {
                    Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, function () use ($work, $end, $doctor, $id) {
                        $end($doctor);

                        return $work($id);
                    }));
                    $this->fail('The record was open.');
                } catch (ApiError $e) {
                    $this->assertSame(['record_closed', 404], [$e->errorCode, $e->status]);
                }
                $this->assertSame([['denied', $reason]], array_map(fn (array $look) => array_slice($look, 0, 2), array_slice($this->looks(), -1)));
                $this->assertNotContains('allowed', array_column($this->looks(), 0));
            }
        }
        $this->assertSame(0, $this->owner()->table('allergies')->where('substance', 'أسبرين')->count());
    }

    /** So "revoked" on the patient's screen means that no reading or writing is still under way. */
    public function test_a_revocation_waits_for_an_open_record_and_a_record_for_a_revocation(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $open = fn ($db) => $db->scalar("select app.open_record(?, 'allergies')", [$id]);
        $revoke = fn ($db) => $db->scalar('select app.revoke_consent(?)', [$consent]);

        $this->assertNotNull($this->attempt($doctor, fn () => $open(DB::connection())));
        $this->assertSame('55P03', $this->whileOpen($doctor, $open, $patient, $revoke));
        $this->assertSame('55P03', $this->whileOpen($patient, $revoke, $doctor, $open));
        $this->assertNotSame('55P03', $this->whileOpen($doctor, $open, $doctor, $open), 'Two readings do not wait for each other.');
    }

    /** Otherwise the audit would show a look after the revocation that it waited for. */
    public function test_a_revocation_counts_from_when_it_goes_on(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        [$until] = $this->parallel([
            fn () => Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, function () {
                usleep(500_000);

                return DB::scalar('select clock_timestamp()');
            })),
            function () use ($patient, $consent) {
                usleep(200_000);
                $this->revokeNow($patient, $consent);
            },
        ]);

        $this->assertTrue($this->owner()->scalar('select revoked_at > ? from consents where id = ?', [$until, $consent]));
    }

    public function test_revoking_while_the_doctor_reads_and_writes(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        [$reads, $writes] = $this->parallel([
            fn () => array_map(fn () => [($response = $this->read($doctor, $id))->status(), $response->json('status')], range(1, 12)),
            fn () => array_map(fn (int $i) => $this->as($doctor)->postJson($this->url($id), ['substance' => "مادة $i"])->status(), range(1, 12)),
            function () use ($patient, $consent) {
                usleep(random_int(20_000, 120_000));
                $this->as($patient)->deleteJson("/api/v1/me/consents/$consent")->assertNoContent();
            },
        ]);

        // Never an empty list, never an error, and nothing after the first refusal.
        $this->assertSame([], array_udiff($reads, [[200, 'listed'], [404, null]], fn ($a, $b) => $a <=> $b));
        $this->assertSame([], array_diff($writes, [201, 404]));
        foreach ([array_column($reads, 0), $writes] as $statuses) {
            $sorted = $statuses;
            sort($sorted);
            $this->assertSame($sorted, $statuses);
        }
        $revoked = $this->owner()->table('consents')->where('id', $consent)->value('revoked_at');
        $this->assertSame(0, $this->owner()->table('audit_logs')->where('subject_type', 'patient')->where('outcome', 'allowed')->where('occurred_at', '>', $revoked)->count());
        $this->assertSame(0, $this->owner()->table('allergies')->where('recorded_at', '>', $revoked)->count());
        $this->assertSame(count(array_keys($writes, 201)) + 1, $this->owner()->table('allergies')->count());
    }

    public function test_if_audit_cannot_be_written_the_read_fails(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $this->owner()->statement("alter table audit_logs add constraint test_refusal check (action not like 'allerg%') not valid");

        try {
            $this->read($doctor, $this->patientId($patient))->assertStatus(500)->assertDontSee('بنسلين');
            $this->as($doctor)->postJson($this->url($this->patientId($patient)), ['substance' => 'أسبرين'])->assertStatus(500);
        } finally {
            $this->owner()->statement('alter table audit_logs drop constraint test_refusal');
        }
        $this->assertSame(1, $this->owner()->table('allergies')->count());
    }

    /** "Recorded already" tells what is in the record, although the change is undone. */
    public function test_a_refused_change_still_counts_as_a_look(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();

        $this->as($doctor)->postJson($this->url($this->patientId($patient)).'/none-known')->assertStatus(422)->assertJsonPath('error.code', 'allergies_recorded');

        $this->assertSame([['allowed', 'allergies_read', $doctor->id, $this->patientId($patient)]], $this->audit('%allerg%'));
        $this->as($patient)->getJson('/api/v1/me/access-log')->assertJsonCount(1, 'entries');
    }

    /** Every one of them until then is in the audit, where Task 10 counts them. */
    public function test_61st_request_in_a_minute_is_429(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];

        foreach (range(1, 60) as $i) {
            $this->read($doctor, $i % 2 ? $this->patientId($patient) : (string) Str::uuid7())->assertStatus(404);
        }

        $this->read($doctor, $this->patientId($patient))->assertStatus(429)->assertHeader('Retry-After');
        $this->assertCount(60, $this->looks());
        $this->read(Actors::doctor($doctor->organization), $this->patientId($patient))->assertStatus(404);
    }

    /** The counter only slows down whoever tries many. A doctor must not miss an allergy because it is down. */
    public function test_a_record_opens_without_the_counter(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        config(['database.redis.default.port' => 1]);
        Redis::purge('default');
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();

        $this->read($doctor, $this->patientId($patient))->assertOk();

        $this->assertCount(1, $this->looks());
    }

    /** Finds the route of a later module that forgot the gate: whoever has no consent is refused there, and it is written down. */
    public function test_every_route_of_a_patients_record_goes_through_the_gate(): void
    {
        $patient = $this->patientId(Actors::patient());
        $organization = Actors::organization();
        $found = 0;

        foreach (Route::getRoutes() as $route) {
            if (! str_contains($route->uri(), 'patients/{')) {
                continue;
            }
            $found++;
            $this->assertStringContainsString('patients/{patient}', $route->uri());
            $check = collect(Route::gatherRouteMiddleware($route))->first(fn ($class) => is_string($class) && str_contains($class, 'RequireOrganizationRole:'));
            $this->assertNotNull($check, $route->uri());

            foreach (explode(',', explode(':', $check)[1]) as $role) {
                $before = count($this->looks());
                $path = preg_replace('/\{\w+\??\}/', (string) Str::uuid7(), str_replace('{patient}', $patient, $route->uri()));
                $this->as(Actors::{$role}($organization))->json($route->methods()[0], "/$path")->assertStatus(404)->assertJsonPath('error.code', 'record_closed');
                $this->assertSame($before + 1, count($this->looks()), $route->uri());
                $this->assertSame(['denied', $patient], [$this->looks()[$before][0], $this->looks()[$before][4]]);
            }
        }
        $this->assertSame(4, $found);
    }

    public function test_an_action_must_be_on_the_list_and_has_a_name_for_the_patient(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        $this->assertThrows(fn () => Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, 'something_else', fn () => null)), LogicException::class);
        foreach (array_keys(RecordAccess::ACTIONS) as $action) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', __("access.$action"), $action);
        }
    }

    private function read(SignedIn $doctor, string $patientId): TestResponse
    {
        return $this->as($doctor)->getJson($this->url($patientId));
    }

    private function url(string $patientId): string
    {
        return "/api/v1/organization/patients/$patientId/allergies";
    }

    /** @return array{SignedIn, SignedIn, ?string} the doctor, a patient with one allergy, and the consent */
    private function patientWithPenicillin(bool $consent = true): array
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->patientId($patient);
        Actor::run($patient->id, null, fn () => DB::table('allergies')->insert(['patient_id' => $id, 'kind' => 'allergy', 'substance' => 'بنسلين']));

        return [$doctor, $patient, $consent ? $this->consent($doctor, $patient) : null];
    }

    /** @return list<array{string, ?string, string, ?string, ?string}> outcome, reason, actor, institution, patient */
    private function looks(): array
    {
        return $this->owner()->table('audit_logs')->where('subject_type', 'patient')->orderBy('id')->get()
            ->map(fn ($e) => [$e->outcome, $e->reason, $e->actor_user_id, $e->organization_id, $e->patient_id])->all();
    }
}
