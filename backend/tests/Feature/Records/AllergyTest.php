<?php

namespace Tests\Feature\Records;

use App\Modules\Shared\Actor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RegistersPatients;
use Tests\Support\RunsInParallel;
use Tests\Support\SignedIn;
use Tests\Support\SignsIn;
use Tests\TestCase;

class AllergyTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, RunsInParallel, SignsIn;

    private const MINE = '/api/v1/me/allergies';

    public function test_patient_reads_own_record(): void
    {
        [$patient, $other] = [Actors::patient(), Actors::patient()];

        $id = $this->add($patient, 'بنسلين', 'طفح جلدي')->assertStatus(201)->json('id');

        $shown = $this->as($patient)->getJson(self::MINE)->assertOk()->assertJsonCount(1, 'allergies')->json();
        $this->assertSame(['status' => 'listed', 'none_known' => [], 'withdrawn' => []], array_diff_key($shown, ['allergies' => 0]));
        $this->assertSame(['id' => $id, 'substance' => 'بنسلين', 'reaction' => 'طفح جلدي', 'source' => 'patient', 'author' => null, 'organization' => null, 'can_withdraw' => true], array_diff_key($shown['allergies'][0], ['recorded_at' => 0]));
        $this->assertEqualsWithDelta(0, now()->diffInSeconds($shown['allergies'][0]['recorded_at']), 5);
        $this->as($other)->getJson(self::MINE)->assertExactJson(['status' => 'not_recorded', 'allergies' => [], 'none_known' => [], 'withdrawn' => []]);
        // Reading the own record is no news to anyone. A change is written down.
        $this->assertSame([['allowed', 'allergy_added', $patient->id, $this->patientId($patient)]], $this->audit('allerg%'));
    }

    public function test_doctor_adds_and_the_patient_sees_who_wrote_it_under_the_name_of_that_day(): void
    {
        [$doctor, $patient, $url] = $this->opened(Actors::doctor(Actors::organization(name: 'مستشفى المثال')));
        $member = fn () => $this->owner()->table('staff_memberships')->where('user_id', $doctor->id);
        $member()->update(['full_name' => 'طبيب المثال']);

        $this->as($doctor)->postJson($url, ['substance' => 'أسبرين'])->assertStatus(201);
        $member()->update(['full_name' => 'طبيب آخر']);
        $this->owner()->table('organizations')->update(['name' => 'مستشفى آخر']);

        $expected = ['substance' => 'أسبرين', 'reaction' => null, 'source' => 'doctor', 'author' => 'طبيب المثال', 'organization' => 'مستشفى المثال'];
        $forPatient = $this->as($patient)->getJson(self::MINE)->json('allergies.0');
        $forDoctor = $this->as($doctor)->getJson($url)->assertOk()->json('allergies.0');
        $this->assertSame($expected + ['can_withdraw' => false], array_diff_key($forPatient, ['id' => 0, 'recorded_at' => 0]));
        $this->assertSame($expected + ['can_withdraw' => true], array_diff_key($forDoctor, ['id' => 0, 'recorded_at' => 0]));
        $this->assertSame(['allergy_added', 'allergies_read'], array_column($this->audit('allerg%'), 1));
        $this->assertSame([$doctor->id, $doctor->organization], array_values((array) $this->owner()->table('allergies')->select('recorded_by', 'organization_id')->first()));
    }

    /** The most dangerous mistake would be to read "nobody has asked" as "no allergies". */
    public function test_nothing_recorded_is_not_the_same_as_none_known(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $status = fn () => [$this->as($doctor)->getJson($url)->json('status'), $this->as($patient)->getJson(self::MINE)->json('status')];
        $this->assertSame(['not_recorded', 'not_recorded'], $status());

        $this->as($patient)->postJson(self::MINE.'/none-known')->assertStatus(201);
        $this->assertSame(['none_known', 'none_known'], $status());
        $this->as($doctor)->getJson($url)->assertJsonPath('none_known.0.source', 'patient')->assertJsonPath('none_known.0.can_withdraw', false)->assertJsonMissingPath('none_known.0.substance')->assertJsonMissingPath('withdrawn');
        // The doctor has asked as well. Each may say it once.
        $this->as($doctor)->postJson("$url/none-known")->assertStatus(201);
        $this->as($doctor)->postJson("$url/none-known")->assertStatus(422)->assertJsonPath('error.code', 'already_recorded');

        // An allergy ends all of these, whoever adds it.
        $added = $this->add($patient, 'بنسلين')->assertStatus(201)->json('id');
        $this->assertSame(['listed', 'listed'], $status());
        $this->as($patient)->getJson(self::MINE)->assertJsonPath('none_known', [])->assertJsonCount(2, 'withdrawn');
        $this->assertSame([$patient->id], $this->owner()->table('allergies')->whereNotNull('withdrawn_at')->distinct()->pluck('withdrawn_by')->all());
        foreach ([[$patient, self::MINE], [$doctor, $url]] as [$who, $path]) {
            $this->as($who)->postJson("$path/none-known")->assertStatus(422)->assertJsonPath('error.code', 'allergies_recorded');
        }

        // Nobody has said "none" since, so it is unknown again.
        $this->withdraw($patient, $added)->assertNoContent();
        $this->assertSame(['not_recorded', 'not_recorded'], $status());
    }

    /** A doctor who confirms what the patient said leaves an entry that stays when the patient withdraws. */
    public function test_the_same_entry_twice_is_refused_but_a_doctor_may_confirm_or_add_to_it(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $this->add($patient, 'أسبرين', 'طفح')->assertStatus(201);
        $before = $this->owner()->table('allergies')->count();

        foreach (['أسبرين', ' اسبرين ', 'أسْبـرين'] as $same) {
            $this->add($patient, $same, 'طفح')->assertStatus(422)->assertJsonPath('error.code', 'already_recorded');
        }
        $this->assertSame($before, $this->owner()->table('allergies')->count());

        $this->as($doctor)->postJson($url, ['substance' => 'أسبرين', 'reaction' => 'طفح'])->assertStatus(201);
        $this->as($doctor)->postJson($url, ['substance' => 'أسبرين', 'reaction' => 'ضيق تنفس'])->assertStatus(201);
        $colleague = Actors::doctor();
        $this->consent($colleague, $patient);
        $this->as($colleague)->postJson($url, ['substance' => 'اسبرين', 'reaction' => 'طفح'])->assertStatus(422)->assertJsonPath('error.code', 'already_recorded');
        $this->as($patient)->getJson(self::MINE)->assertJsonCount(3, 'allergies');
    }

    public function test_doctor_cannot_change_entry_written_by_patient(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $colleague = Actors::doctor($doctor->organization);
        $this->consent($colleague, $patient);
        $byPatient = $this->add($patient, 'بنسلين')->json('id');
        $byColleague = $this->as($colleague)->postJson($url, ['substance' => 'أسبرين'])->json('id');
        $own = $this->as($doctor)->postJson($url, ['substance' => 'لاتكس'])->json('id');

        foreach ([$byPatient, $byColleague] as $id) {
            $this->as($doctor)->deleteJson("$url/$id")->assertStatus(422)->assertJsonPath('error.code', 'not_your_entry');
            $this->as($doctor)->postJson($url, ['substance' => 'سلفا', 'replaces' => $id])->assertStatus(422)->assertJsonPath('error.code', 'not_your_entry');
            $this->assertSame(0, $this->attempt($doctor, fn () => DB::table('allergies')->where('id', $id)->update(['withdrawn_at' => now()])));
            foreach (['substance', 'recorded_by', 'withdrawn_by', 'source', 'recorded_at'] as $column) {
                $this->assertSame('42501', $this->attempt($doctor, fn () => DB::table('allergies')->where('id', $id)->update([$column => null])), $column);
            }
        }
        foreach ([$byColleague, $own] as $id) {
            $this->withdraw($patient, $id)->assertStatus(422)->assertJsonPath('error.code', 'not_your_entry');
            $this->assertSame(0, $this->attempt($patient, fn () => DB::table('allergies')->where('id', $id)->update(['withdrawn_at' => now()])));
        }

        $this->as($doctor)->deleteJson("$url/$own")->assertNoContent();
        $this->as($doctor)->deleteJson("$url/$own")->assertNoContent(); // The first answer may have been lost.
        $this->as($doctor)->getJson($url)->assertJsonCount(2, 'allergies');
        $this->as($patient)->getJson(self::MINE)->assertJsonPath('withdrawn.0.id', $own)->assertJsonPath('withdrawn.0.can_withdraw', false);
        $this->assertCount(2, $this->audit('allergy_withdrawn')); // Every opening of the record, also when nothing was left to change.
    }

    public function test_an_entry_is_reached_only_under_its_own_patient(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        [$other] = [Actors::patient()];
        $this->consent($doctor, $other);
        $id = $this->as($doctor)->postJson($url, ['substance' => 'بنسلين'])->json('id');

        foreach ([$id, (string) Str::uuid7()] as $target) {
            $this->as($doctor)->deleteJson("/api/v1/organization/patients/{$this->patientId($other)}/allergies/$target")->assertStatus(404)->assertJsonPath('error.code', 'not_found');
            $this->withdraw($other, $target)->assertStatus(404);
            $this->add($other, 'سلفا', null, $target)->assertStatus(404);
        }
        $this->assertNull($this->owner()->table('allergies')->where('id', $id)->value('withdrawn_at'));
    }

    public function test_a_correction_withdraws_and_adds_at_once_or_does_neither(): void
    {
        $patient = Actors::patient();
        $old = $this->add($patient, 'بنسلين')->json('id');
        $this->add($patient, 'أسبرين')->assertStatus(201);

        $this->add($patient, 'أسبرين', null, $old)->assertStatus(422)->assertJsonPath('error.code', 'already_recorded');
        $this->assertNull($this->owner()->table('allergies')->where('id', $old)->value('withdrawn_at'));

        $this->add($patient, 'بنسلين', 'طفح', $old)->assertStatus(201);
        $this->as($patient)->getJson(self::MINE)->assertJsonCount(2, 'allergies')->assertJsonPath('withdrawn.0.id', $old);
        $this->assertSame(['allergy_added', 'allergy_added', 'allergy_withdrawn', 'allergy_added'], array_column($this->audit('allerg%'), 1));
        $this->add($patient, 'سلفا', null, $old)->assertStatus(422)->assertJsonPath('error.code', 'already_withdrawn');
        // Nothing but a note of the wrong spelling is lost when only the reaction was missing.
        $this->assertSame(1, $this->owner()->table('allergies')->whereNotNull('withdrawn_at')->count());
    }

    public function test_the_text_is_checked_and_written_in_one_way(): void
    {
        $patient = Actors::patient();

        foreach ([[], ['substance' => 'x'], ['substance' => '  '], ['substance' => '12'], ['substance' => ['x']], ['substance' => str_repeat('س', 121)], ['substance' => 'بنسلين', 'reaction' => 'x'], ['substance' => 'بنسلين', 'reaction' => str_repeat('س', 301)], ['substance' => 'بنسلين', 'reaction' => 7], ['substance' => 'بنسلين', 'replaces' => 'x']] as $body) {
            $this->as($patient)->postJson(self::MINE, $body)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
        $this->add($patient, "  \u{202E}بنـسلين\n  G ", " \u{0640} ")->assertStatus(201);
        $this->add($patient, str_repeat('س', 120), str_repeat('ض', 300))->assertStatus(201);

        $this->assertSame([['بنسلين G', null], [str_repeat('س', 120), str_repeat('ض', 300)]], $this->owner()->table('allergies')->orderBy('id')->get()->map(fn ($e) => [$e->substance, $e->reaction])->all());
    }

    /** What is written may hold anything, so it stays in its table. */
    public function test_the_text_appears_nowhere_else(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $log = storage_path('logs/laravel.log');
        $from = is_file($log) ? filesize($log) : 0;
        $this->as($doctor)->postJson($url, ['substance' => 'مادة سرية', 'reaction' => 'أثر سري'])->assertStatus(201);
        $this->owner()->statement("alter table allergies add constraint test_refusal check (substance <> 'مادة أخرى سرية') not valid");

        try {
            $this->as($doctor)->postJson($url, ['substance' => 'مادة أخرى سرية'])->assertStatus(500)->assertDontSee('سرية');
        } finally {
            $this->owner()->statement('alter table allergies drop constraint test_refusal');
        }

        $this->assertStringNotContainsString('سري', is_file($log) ? file_get_contents($log, offset: $from) : '');
        $this->assertStringNotContainsString('سري', json_encode($this->owner()->table('audit_logs')->get(), JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $this->sender->notices);
    }

    /** Over HTTP and by SQL, in the institution where the consent is and where the entry was written. */
    public function test_reception_manager_administrator_support_never_read_allergies(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $this->as($doctor)->postJson($url, ['substance' => 'بنسلين'])->assertStatus(201);
        $this->add($patient, 'أسبرين')->assertStatus(201);
        [$id, $a] = [$this->patientId($patient), $doctor->organization];
        $people = ['doctor' => $doctor, 'patient' => $patient, 'another doctor' => Actors::doctor($a), 'doctor elsewhere' => Actors::doctor(), 'doctor of B in A' => Actors::doctor()->in($a), 'the doctor nowhere' => $doctor->in(null), 'another patient' => Actors::patient(), 'nobody' => new SignedIn('', '')];
        foreach (['manager', 'reception', 'laboratory', 'pharmacist'] as $role) {
            $people[$role] = Actors::{$role}($a);
        }
        foreach (['administrator', 'support', 'finance'] as $role) {
            $people[$role] = Actors::{$role}();
            $people["$role in A"] = $people[$role]->in($a);
        }
        $row = ['patient_id' => $id, 'kind' => 'allergy', 'substance' => 'سلفا'];

        foreach ($people as $who => $person) {
            $isOpen = in_array($who, ['doctor', 'patient'], true);
            $this->assertSame($isOpen ? 2 : 0, $this->attempt($person, fn () => DB::table('allergies')->count()), "$who reads");
            $this->assertSame($isOpen ? 1 : 0, $this->attempt($person, fn () => DB::update('update allergies set withdrawn_at = now()')), "$who withdraws");
            $this->assertSame($isOpen ? 1 : '42501', $this->attempt($person, fn () => (int) DB::table('allergies')->insert($row)), "$who adds");
            // Without the right to it, not even whether there are any.
            $this->assertSame($isOpen ? 'AL001' : '42501', $this->attempt($person, fn () => (int) DB::table('allergies')->insert(['patient_id' => $id, 'kind' => 'none_known'])), "$who states none");
            foreach (['source' => 'doctor', 'recorded_by' => $doctor->id, 'organization_id' => $a, 'author_name' => 'x', 'withdrawn_at' => now()] as $column => $value) {
                $this->assertSame('42501', $this->attempt($person, fn () => (int) DB::table('allergies')->insert($row + [$column => $value])), "$who gives $column");
            }
            foreach (['delete from allergies', 'truncate allergies', "update allergies set substance = 'xx'"] as $sql) {
                $this->assertSame('42501', $this->attempt($person, fn () => DB::statement($sql)), "$who: $sql");
            }
            if (! $isOpen && $person->id !== '') {
                $this->as($person)->getJson($url)->assertDontSee('بنسلين')->assertDontSee('أسبرين');
                $this->assertContains($this->as($person)->getJson($url)->status(), [404, 422]);
            }
        }
        $this->as($doctor)->getJson(self::MINE)->assertStatus(404);
        $this->as($patient)->getJson($url)->assertStatus(404);
    }

    /** The owner as well, for whom row security is no obstacle. */
    public function test_nothing_is_deleted_or_rewritten(): void
    {
        $patient = Actors::patient();
        $id = $this->add($patient, 'بنسلين')->json('id');
        $withdrawn = $this->add($patient, 'أسبرين')->json('id');
        $this->withdraw($patient, $withdrawn)->assertNoContent();
        $refused = function (string $sql) {
            try {
                $this->owner()->statement($sql);
                $this->fail("The owner ran: $sql");
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['42501', '23514'], $sql);
            }
        };

        foreach (['delete from allergies', 'truncate allergies', "update allergies set substance = 'xx'", 'update allergies set withdrawn_at = null', "update allergies set withdrawn_at = now() where id = '$withdrawn'", "update allergies set recorded_at = now(), withdrawn_at = now() where id = '$id'"] as $sql) {
            $refused($sql);
        }
        // The time is that of the database, whatever is asked for.
        $this->ownerAs($patient, fn ($db) => $db->update("update allergies set withdrawn_at = '2001-01-01' where id = ?", [$id]));
        $row = $this->owner()->table('allergies')->where('id', $id)->first();
        $this->assertSame([$patient->id, true], [$row->withdrawn_by, str_starts_with($row->withdrawn_at, now()->format('Y'))]);
    }

    public function test_a_patient_has_at_most_100_own_entries_and_a_doctor_can_still_add(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $id = $this->patientId($patient);
        Actor::run($patient->id, null, fn () => array_map(fn (int $i) => DB::table('allergies')->insert(['patient_id' => $id, 'kind' => 'allergy', 'substance' => "مادة $i"]), range(1, 100)));

        $this->add($patient, 'بنسلين')->assertStatus(422)->assertJsonPath('error.code', 'too_many_allergies');
        $this->as($doctor)->postJson($url, ['substance' => 'بنسلين'])->assertStatus(201);
        $this->as($doctor)->getJson($url)->assertJsonCount(101, 'allergies');
    }

    public function test_61st_change_of_a_patient_in_an_hour_is_429(): void
    {
        $patient = Actors::patient();

        foreach (range(1, 60) as $i) {
            $this->add($patient, 'x')->assertStatus(422);
        }
        $this->add($patient, 'بنسلين')->assertStatus(429);
        $this->as($patient)->getJson(self::MINE)->assertOk();
    }

    #[TestWith(['patient'])]
    #[TestWith(['doctor'])]
    public function test_the_same_substance_many_times_at_once_is_one_entry(string $who): void
    {
        [$doctor, $patient, $url] = $this->opened();
        [$person, $path] = $who === 'patient' ? [$patient, self::MINE] : [$doctor, $url];

        $statuses = $this->parallel(array_fill(0, 4, fn () => $this->as($person)->postJson($path, ['substance' => 'بنسلين'])->status()));

        $this->assertEqualsCanonicalizing([201, 422, 422, 422], $statuses);
        $this->assertSame(1, $this->owner()->table('allergies')->count());
    }

    public function test_withdrawing_many_times_at_once_counts_once(): void
    {
        $patient = Actors::patient();
        $id = $this->add($patient, 'بنسلين')->json('id');

        $this->assertSame([204, 204, 204, 204], $this->parallel(array_fill(0, 4, fn () => $this->withdraw($patient, $id)->status())));

        $this->assertCount(1, $this->audit('allergy_withdrawn'));
    }

    /** Whichever comes first, "none known" never stands beside an allergy. */
    public function test_stating_none_while_an_allergy_is_added(): void
    {
        [$doctor, $patient, $url] = $this->opened();

        [$none, $added] = $this->parallel([
            fn () => $this->as($patient)->postJson(self::MINE.'/none-known')->status(),
            fn () => $this->as($doctor)->postJson($url, ['substance' => 'بنسلين'])->status(),
        ]);

        $this->assertSame(201, $added);
        $this->assertContains($none, [201, 422]);
        $this->assertSame(['allergy'], $this->owner()->table('allergies')->whereNull('withdrawn_at')->pluck('kind')->all());
        $this->as($doctor)->getJson($url)->assertJsonPath('status', 'listed');
    }

    /** Neither sees what the other has not saved yet, so one must wait for the other. */
    public function test_changes_of_one_patients_allergies_come_one_after_another(): void
    {
        [$doctor, $patient] = $this->opened();
        [$id, $other] = [$this->patientId($patient), Actors::patient()];
        $add = fn ($db) => $db->table('allergies')->insert(['patient_id' => $id, 'kind' => 'allergy', 'substance' => 'بنسلين']);
        $none = fn ($db) => $db->table('allergies')->insert(['patient_id' => $id, 'kind' => 'none_known']);

        $this->assertSame('55P03', $this->whileOpen($doctor, $add, $patient, $none));
        $this->assertSame('55P03', $this->whileOpen($patient, $none, $doctor, $add));
        $otherId = $this->patientId($other);
        $this->assertTrue($this->whileOpen($doctor, $add, $other, fn ($db) => $db->table('allergies')->insert(['patient_id' => $otherId, 'kind' => 'none_known'])));
    }

    /** The locks of the consent, of the patient and of the entries in all orders: nobody waits for ever. */
    public function test_changes_answers_and_revocations_at_once_are_no_deadlock(): void
    {
        [$doctor, $patient, $url] = $this->opened();
        $consent = $this->owner()->table('consents')->value('id');
        $number = $this->fileNumber($patient);

        $results = $this->parallel([
            fn () => array_map(fn (int $i) => $this->as($doctor)->postJson($url, ['substance' => "مادة $i"])->status(), range(1, 8)),
            fn () => array_map(fn (int $i) => $this->add($patient, "شيء $i")->status(), range(1, 8)),
            fn () => array_map(fn () => $this->as($doctor)->postJson('/api/v1/organization/consent-requests', ['file_number' => $number])->status(), range(1, 3)),
            fn () => array_map(function () use ($patient) {
                foreach ($this->as($patient)->getJson('/api/v1/me/consent-requests')->json('requests') as $request) {
                    $this->as($patient)->postJson("/api/v1/me/consent-requests/{$request['id']}/approve");
                }

                return 201;
            }, range(1, 6)),
            fn () => array_map(fn () => $this->as($patient)->deleteJson("/api/v1/me/consents/$consent")->status(), range(1, 4)),
        ]);

        $this->assertSame([], array_diff(array_merge(...$results), [201, 202, 204, 404]));
    }

    /** @return array{SignedIn, SignedIn, string} a doctor with the consent of a patient, and the address of the allergies */
    private function opened(?SignedIn $doctor = null): array
    {
        $doctor ??= Actors::doctor();
        $patient = Actors::patient();
        $this->consent($doctor, $patient);

        return [$doctor, $patient, "/api/v1/organization/patients/{$this->patientId($patient)}/allergies"];
    }

    private function add(SignedIn $patient, string $substance, ?string $reaction = null, ?string $replaces = null): TestResponse
    {
        return $this->as($patient)->postJson(self::MINE, ['substance' => $substance, 'reaction' => $reaction, 'replaces' => $replaces]);
    }

    private function withdraw(SignedIn $patient, string $id): TestResponse
    {
        return $this->as($patient)->deleteJson(self::MINE."/$id");
    }
}
