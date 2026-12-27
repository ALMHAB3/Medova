<?php

namespace Tests\Feature\Records;

use App\Modules\Records\RecordAccess;
use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\TestCase;

class AccessLogTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, SignsIn;

    private const URL = '/api/v1/me/access-log';

    public function test_access_log_shows_doctor_and_institution_but_not_other_patients(): void
    {
        [$doctor, $patient, $other] = [Actors::doctor(Actors::organization(name: 'مستشفى المثال')), Actors::patient(), Actors::patient()];
        $this->rename($doctor, 'طبيب المثال');
        foreach ([$patient, $other] as $someone) {
            $this->consent($doctor, $someone);
            $this->as($doctor)->getJson($this->allergies($someone))->assertOk();
        }
        $this->as($doctor)->postJson($this->allergies($patient), ['substance' => 'بنسلين'])->assertStatus(201);

        $log = $this->as($patient)->getJson(self::URL)->assertOk()->assertJsonCount(2, 'entries')->assertJsonPath('next', null)->json('entries');

        $this->assertSame([
            ['doctor_name' => 'طبيب المثال', 'organization' => 'مستشفى المثال', 'action' => 'أضاف حساسية إلى ملفك'],
            ['doctor_name' => 'طبيب المثال', 'organization' => 'مستشفى المثال', 'action' => 'اطلع على الحساسية'],
        ], array_map(fn (array $entry) => array_diff_key($entry, ['at' => 0]), $log));
        $this->assertEqualsWithDelta(0, now()->diffInSeconds($log[0]['at']), 5);
        $this->as($other)->getJson(self::URL)->assertJsonCount(1, 'entries');
        $this->as(Actors::patient())->getJson(self::URL)->assertExactJson(['entries' => [], 'next' => null]);
        $this->as($doctor)->getJson(self::URL)->assertStatus(404);
    }

    public function test_the_names_stay_as_they_were_at_the_moment_of_access(): void
    {
        [$doctor, $patient] = [Actors::doctor(Actors::organization(name: 'مستشفى المثال')), Actors::patient()];
        $elsewhere = $doctor->in(Actors::organization(name: 'عيادة المثال'));
        Actors::member($elsewhere->organization, 'doctor', $doctor->id);
        $this->rename($doctor, 'طبيب المثال');
        $this->rename($elsewhere, 'اسم في العيادة');
        foreach ([$doctor, $elsewhere] as $who) {
            $this->consent($who, $patient);
            $this->as($who)->getJson($this->allergies($patient))->assertOk();
        }

        $this->rename($doctor, 'طبيب آخر');
        $this->owner()->table('organizations')->update(['name' => 'مستشفى آخر']);
        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->update(['ended_at' => now()]);

        $this->assertSame([['اسم في العيادة', 'عيادة المثال'], ['طبيب المثال', 'مستشفى المثال']], array_map(fn (array $entry) => [$entry['doctor_name'], $entry['organization']], $this->as($patient)->getJson(self::URL)->json('entries')));
    }

    /** The name of the present membership, and not of one that ended before. */
    public function test_a_doctor_who_was_added_again_appears_under_the_new_name(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->rename($doctor, 'اسم قديم');
        $old = $this->owner()->table('staff_memberships')->where('user_id', $doctor->id);
        $old->update(['ended_at' => now()]);
        Actors::member($doctor->organization, 'doctor', $doctor->id);
        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->whereNull('ended_at')->update(['full_name' => 'اسم جديد']);
        // An ended one that was made later does not count either.
        $this->owner()->table('staff_memberships')->insert(['organization_id' => $doctor->organization, 'user_id' => $doctor->id, 'role' => 'reception', 'full_name' => 'اسم آخر']);
        $this->owner()->table('staff_memberships')->where('role', 'reception')->update(['ended_at' => now()]);
        $this->consent($doctor, $patient);

        $this->as($doctor)->getJson($this->allergies($patient))->assertOk();

        $this->as($patient)->getJson(self::URL)->assertJsonPath('entries.0.doctor_name', 'اسم جديد');
    }

    public function test_a_page_that_is_exactly_full_is_the_last(): void
    {
        config(['medova.page_size' => 2]);
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->consent($doctor, $patient);
        foreach (range(1, 2) as $i) {
            $this->as($doctor)->getJson($this->allergies($patient))->assertOk();
        }

        $this->as($patient)->getJson(self::URL)->assertJsonCount(2, 'entries')->assertJsonPath('next', null);
    }

    /** Refused tries are for Medova, who can tell a mistake from an attack. Consents have a list of their own. */
    public function test_only_what_others_have_seen_is_listed(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->as($doctor)->getJson($this->allergies($patient))->assertStatus(404);
        $this->as($doctor)->postJson('/api/v1/organization/consent-requests', ['file_number' => $this->fileNumber($patient)])->assertStatus(202);
        $this->assertSame([[$doctor->id, $this->patientId($patient)]], $this->owner()->table('audit_logs')->where('action', 'consent_requested')->get()->map(fn ($e) => [$e->actor_user_id, $e->patient_id])->all());
        $consent = $this->consent($doctor, $patient);
        $this->as($patient)->postJson('/api/v1/me/allergies', ['substance' => 'بنسلين'])->assertStatus(201);
        $this->as($patient)->getJson('/api/v1/me/allergies')->assertOk();
        $this->as($patient)->deleteJson("/api/v1/me/consents/$consent")->assertNoContent();

        $this->as($patient)->getJson(self::URL)->assertExactJson(['entries' => [], 'next' => null]);
    }

    public function test_pages_have_no_gap_and_no_entry_twice(): void
    {
        config(['medova.page_size' => 3]);
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->patientId($patient);
        $this->consent($doctor, $patient);
        // In one transaction, so close together that some share their millisecond.
        Actor::run($doctor->id, $doctor->organization, function () use ($id) {
            foreach (range(1, 5) as $i) {
                Audit::allowed(RecordAccess::ALLERGIES_READ, null, 'patient', $id);
                Audit::allowed(RecordAccess::ALLERGY_ADDED, null, 'patient', $id);
            }
        });
        $sizes = $actions = [];
        $next = null;

        do {
            $page = $this->as($patient)->getJson(self::URL.($next ? "?before=$next" : ''))->assertOk()->json();
            $sizes[] = count($page['entries']);
            array_push($actions, ...array_column($page['entries'], 'action'));
            $next = $page['next'];
            $this->as($doctor)->getJson($this->allergies($patient))->assertOk(); // A new one does not move the others.
        } while ($next);

        $this->assertSame([3, 3, 3, 1], $sizes);
        $this->assertSame(array_merge(...array_fill(0, 5, [__('access.allergy_added'), __('access.allergies_read')])), $actions);
        $this->as($patient)->getJson(self::URL.'?before=x')->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
    }

    public function test_the_log_is_only_for_the_patient_whose_it_is(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->consent($doctor, $patient);
        $this->as($doctor)->getJson($this->allergies($patient))->assertOk();

        foreach ([[1, $patient], [0, Actors::patient()], [0, $doctor], [0, Actors::manager($doctor->organization)], [0, Actors::administrator()], [0, new SignedIn('', '')]] as [$count, $who]) {
            $this->assertSame($count, $this->attempt($who, fn () => count(DB::select('select * from app.my_access_log(null, 10)'))));
        }
    }

    /** The database writes the names and the patient, whatever it is given. */
    public function test_the_names_in_the_audit_are_not_the_applications(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->rename($doctor, 'طبيب المثال');
        $row = ['action' => 'probe_action', 'outcome' => 'allowed', 'request_id' => (string) Str::uuid7(), 'actor_name' => 'اسم مزور', 'organization_name' => 'مؤسسة مزورة', 'patient_id' => $this->patientId(Actors::patient())];
        $id = $this->patientId($patient);

        Actor::run($doctor->id, $doctor->organization, fn () => DB::table('audit_logs')->insert([...$row, 'subject_type' => 'patient', 'subject_id' => $id]));
        Actor::run($doctor->id, $doctor->organization, fn () => DB::table('audit_logs')->insert([...$row, 'subject_type' => null, 'subject_id' => null]));
        // An entry of a look at nobody would hide whose record it was.
        foreach ([(string) Str::uuid7(), null] as $nobody) {
            $this->assertSame('23503', $this->attempt($doctor, fn () => DB::table('audit_logs')->insert([...$row, 'subject_type' => 'patient', 'subject_id' => $nobody])));
        }

        $this->assertSame([['طبيب المثال', 'مؤسسة الاختبار', $id], [null, null, $row['patient_id']]], $this->owner()->table('audit_logs')->where('action', 'probe_action')->orderBy('id')->get()->map(fn ($e) => [$e->actor_name, $e->organization_name, $e->patient_id])->all());
    }

    private function rename(SignedIn $doctor, string $name): void
    {
        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->where('organization_id', $doctor->organization)->update(['full_name' => $name]);
    }

    private function allergies(SignedIn $patient): string
    {
        return "/api/v1/organization/patients/{$this->patientId($patient)}/allergies";
    }
}
