<?php

namespace Tests\Feature\Records;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use App\Modules\Shared\FileNumber;
use App\Modules\Shared\KeyedHash;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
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

/** The clock of the database cannot be moved, so rows are made older instead. */
class ConsentTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, RunsInParallel, SignsIn;

    private const ASK = '/api/v1/organization/consent-requests';

    private const REQUESTS = '/api/v1/me/consent-requests';

    private const CONSENTS = '/api/v1/me/consents';

    public function test_a_doctor_asks_the_patient_approves_and_the_doctor_learns_who_it_is(): void
    {
        $organization = Actors::organization(name: 'مستشفى المثال');
        [$doctor, $patient] = [Actors::doctor($organization), Actors::patient()];
        $branch = $this->owner()->table('branches')->insertGetId(['organization_id' => $organization, 'name' => 'فرع المثال']);
        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->update(['full_name' => 'طبيب المثال', 'branch_id' => $branch]);

        $asked = $this->ask($doctor, $this->fileNumber($patient))->assertStatus(202);

        $id = $asked->json('request_id');
        $asked->assertExactJson(['request_id' => $id, 'expires_at' => $asked->json('expires_at')]);
        $this->assertEqualsWithDelta(15 * 60, now()->diffInSeconds($asked->json('expires_at')), 5);
        $this->poll($doctor, $id)->assertExactJson(['status' => 'pending', 'expires_at' => $asked->json('expires_at'), 'patient' => null, 'consent_expires_at' => null]);
        $this->as($patient)->getJson(self::REQUESTS)->assertOk()->assertExactJson(['requests' => [
            ['id' => $id, 'doctor_name' => 'طبيب المثال', 'organization' => 'مستشفى المثال', 'branch' => 'فرع المثال', 'expires_at' => $asked->json('expires_at')],
        ]]);
        $this->assertFalse($this->hasConsent($doctor, $patient));

        $this->answer($patient, $id, 'approve')->assertNoContent();

        $this->assertTrue($this->hasConsent($doctor, $patient));
        $answer = $this->poll($doctor, $id)->assertJsonPath('status', 'approved')
            ->assertJsonPath('patient', ['id' => $this->patientId($patient), 'name' => 'تجربة الاختبار المثال']);
        $this->assertEqualsWithDelta(24 * 3600, now()->diffInSeconds($answer->json('consent_expires_at')), 5);
        $this->as($patient)->getJson(self::REQUESTS)->assertExactJson(['requests' => []]);
        $consent = $this->owner()->table('consents')->sole();
        $shown = $this->as($patient)->getJson(self::CONSENTS)->assertOk()->assertJsonCount(1, 'consents')->json('consents.0');
        $this->assertSame(['id' => $consent->id, 'doctor_name' => 'طبيب المثال', 'organization' => 'مستشفى المثال', 'branch' => 'فرع المثال', 'status' => 'active', 'expires_at' => $answer->json('consent_expires_at'), 'revoked_at' => null], array_diff_key($shown, ['granted_at' => 0]));
    }

    public function test_unknown_file_number_looks_like_a_real_one(): void
    {
        $this->freezeSecond(); // The time at which a session was last used is saved once a second.
        $this->useRedisQueue();
        $doctor = Actors::doctor();
        [$real, $unknown] = [$this->fileNumber(Actors::patient()), FileNumber::generate()];
        $answers = $queries = [];
        $this->as($doctor)->getJson('/api/v1/organization')->assertOk(); // The first request of a session also notes when it was used.

        foreach ([$real, $unknown] as $number) {
            DB::enableQueryLog();
            $asked = $this->ask($doctor, $number)->assertStatus(202);
            $queries[] = array_column(DB::getQueryLog(), 'query');
            DB::flushQueryLog();
            DB::disableQueryLog();
            $polled = $this->poll($doctor, $asked->json('request_id'));
            $this->age('consent_requests', $asked->json('request_id'), '15 minutes');
            $expired = $this->poll($doctor, $asked->json('request_id'))->assertJsonPath('status', 'expired');
            $answers[] = array_map($this->shape(...), [$asked, $polled, $expired]);
        }

        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($queries[0], $queries[1]);
        $this->assertSame([], Redis::keys('*queues*'));
        $this->assertSame([], $this->sender->notices);
        // Nothing of the number is kept, only that a number was tried.
        $this->assertSame([true, false], $this->owner()->table('audit_logs')->where('action', 'consent_requested')->orderBy('id')->get()->map(fn ($e) => $e->patient_id !== null)->all());
        foreach (['consent_requests', 'audit_logs'] as $table) {
            $this->assertStringNotContainsString(substr($unknown, 4), $this->owner()->table($table)->get()->toJson());
        }
        // Anyone could try all numbers against an ordinary hash.
        $this->assertSame([KeyedHash::of('consent.file_number', $real), KeyedHash::of('consent.file_number', $unknown)], $this->owner()->table('consent_requests')->orderBy('id')->pluck('file_number_hash')->all());
    }

    /** After a reload the application knows no id any more. */
    public function test_a_doctor_finds_the_own_open_requests_and_consents_again(): void
    {
        $doctor = Actors::doctor();
        $this->approved($doctor, $named = Actors::patient(['family_name' => 'الأول']));
        $consent = $this->owner()->table('consents')->sole();
        $pending = $this->request($doctor, Actors::patient());
        $audit = $this->audit();

        $listed = $this->mine($doctor);

        $this->assertSame([$pending, $consent->request_id], array_column($listed, 'id'));
        $this->assertSame(['id' => $this->patientId($named), 'name' => 'تجربة الاختبار الأول'], $listed[1]['patient']);
        foreach ($listed as $request) {
            $this->poll($doctor, $request['id'])->assertExactJson(array_diff_key($request, ['id' => 0]));
        }
        $this->assertSame($audit, $this->audit()); // As for the single request, nothing here is news.
    }

    public function test_the_list_has_only_what_is_pending_or_still_open(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $left = fn () => array_column($this->mine($doctor), 'status');

        $declined = $this->request($doctor, $patient);
        $this->answer($patient, $declined, 'decline')->assertNoContent();
        $this->assertSame([], $left());

        $expired = $this->request($doctor, $patient);
        $this->age('consent_requests', $expired, '14:58 minutes');
        $this->assertSame(['pending'], $left());
        $this->age('consent_requests', $expired, '15 minutes');
        $this->assertSame([], $left());

        [, , $consent] = $this->approved($doctor, $patient = Actors::patient());
        // Approved at the last moment, which is the longest that a request can matter.
        $this->age('consent_requests', $this->owner()->table('consents')->value('request_id'), '24 hours 14 minutes 57 seconds');
        $this->age('consents', $consent, '23:59:58');
        $this->assertSame(['approved'], $left());
        $this->age('consents', $consent, '24:00:00');
        $this->assertSame([], $left());

        [, , $consent] = $this->approved($doctor, $patient);
        $this->assertSame(['approved'], $left());
        $this->revoke($patient, $consent)->assertNoContent();
        $this->assertSame([], $left());
    }

    /** Neither by being there or not, nor by what is in it, its place, its length or the work for it. */
    public function test_the_list_does_not_tell_whether_a_file_number_exists(): void
    {
        $this->freezeSecond(); // The time at which a session was last used is saved once a second.
        $shapes = $queries = [];

        foreach ([$this->fileNumber(Actors::patient()), FileNumber::generate()] as $number) {
            $doctor = Actors::doctor();
            $this->mine($doctor); // The first request of a session also notes when it was used.
            $first = $this->ask($doctor, $number)->json('request_id'); // The second takes its place.
            $ids = [$this->ask($doctor, $number)->json('request_id'), $this->ask($doctor, FileNumber::generate())->json('request_id'), $this->request($doctor, Actors::patient())];
            DB::enableQueryLog();
            $answer = $this->as($doctor)->getJson(self::ASK)->assertOk();
            $queries[] = array_column(DB::getQueryLog(), 'query');
            DB::flushQueryLog();
            DB::disableQueryLog();
            $this->assertSame(array_reverse($ids), array_column($answer->json('requests'), 'id'));
            $this->assertNotContains($first, $ids);
            foreach ($answer->json('requests') as $request) {
                $this->assertSame(['id', 'status', 'expires_at', 'patient', 'consent_expires_at'], array_keys($request));
                $this->assertSame(['pending', null, null], [$request['status'], $request['patient'], $request['consent_expires_at']]);
            }
            foreach ($ids as $id) {
                $this->age('consent_requests', $id, '15 minutes');
            }
            $shapes[] = [$this->shape($answer), $this->shape($this->as($doctor)->getJson(self::ASK)->assertExactJson(['requests' => []]))];
        }

        $this->assertSame($shapes[0], $shapes[1]);
        $this->assertSame($queries[0], $queries[1]);
    }

    public function test_the_list_is_of_that_doctor_in_that_organization_only(): void
    {
        [$doctor, $patient] = $this->approved();
        $this->request($doctor, Actors::patient());
        $elsewhere = $doctor->in(Actors::organization());
        Actors::member($elsewhere->organization, 'doctor', $doctor->id);
        $there = $this->request($elsewhere, $patient);

        $this->assertCount(2, $this->mine($doctor));
        $this->assertSame([$there], array_column($this->mine($elsewhere), 'id'));
        foreach ([Actors::doctor($doctor->organization), Actors::doctor()] as $other) {
            $this->assertSame([], $this->mine($other));
        }
        foreach ([$patient->in($doctor->organization), Actors::manager($doctor->organization), Actors::reception($doctor->organization), Actors::doctor()->in($doctor->organization), Actors::administrator()->in($doctor->organization)] as $other) {
            $this->as($other)->getJson(self::ASK)->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        }
        $this->as($doctor->in(null))->getJson(self::ASK)->assertStatus(422)->assertJsonPath('error.code', 'organization_required');
        $this->as(null)->getJson(self::ASK)->assertStatus(401);
    }

    public function test_the_list_ends_with_the_membership(): void
    {
        [$doctor] = $this->approved();
        $this->request($doctor, Actors::patient());
        $function = fn () => $this->attempt($doctor, fn () => count(DB::select('select * from app.doctor_consent_requests()')));
        $this->assertSame(2, $function());
        $this->leave($doctor);

        $this->as($doctor)->getJson(self::ASK)->assertStatus(404);
        $this->assertSame(0, $function());

        Actors::member($doctor->organization, 'doctor', $doctor->id); // Who starts from nothing.
        $this->assertSame([], $this->mine($doctor));

        $this->request($doctor, Actors::patient());
        $this->owner()->table('organizations')->where('id', $doctor->organization)->update(['status' => 'suspended', 'suspension_reason' => 'contract_breach']);
        $this->as($doctor)->getJson(self::ASK)->assertStatus(404);
        $this->assertSame(0, $function());
    }

    public function test_the_list_has_an_end(): void
    {
        $doctor = Actors::doctor();
        $this->request($doctor, Actors::patient());
        $row = array_diff_key((array) $this->owner()->table('consent_requests')->sole(), ['id' => 0]);
        $rows = array_map(fn (int $i) => ['file_number_hash' => hash('sha256', "$i")] + $row, range(1, 500));
        $this->owner()->table('consent_requests')->insert($rows);
        $newest = $this->owner()->table('consent_requests')->orderByDesc('id')->value('id');

        $listed = $this->mine($doctor);

        $this->assertCount(500, $listed);
        $this->assertSame($newest, $listed[0]['id']);
    }

    public function test_wrong_check_digit_is_422_before_any_lookup(): void
    {
        $doctor = Actors::doctor();
        $number = $this->fileNumber(Actors::patient());
        $wrong = substr($number, 0, -1).(($number[-1] + 1) % 10);

        foreach ([$wrong, 'MDV-1', 'x'] as $typed) {
            $this->ask($doctor, $typed)->assertStatus(422)->assertJsonPath('error.code', 'invalid_file_number');
        }
        foreach (range(4, 20) as $i) {
            $this->ask($doctor, $wrong)->assertStatus(422);
        }
        $this->ask($doctor, $wrong)->assertStatus(429);

        $this->assertSame(0, $this->owner()->table('consent_requests')->count());
        $this->ask($doctor, $number)->assertStatus(202);
        foreach ([null, ['x'], 7, str_repeat('1', 51)] as $other) {
            $this->ask($doctor, $other)->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
    }

    public function test_the_number_may_be_typed_as_people_type_it(): void
    {
        $patient = Actors::patient();
        $digits = substr($this->fileNumber($patient), 4);

        foreach ([$digits, "mdv $digits", 'MDV-'.strtr($digits, array_combine(range(0, 9), mb_str_split('٠١٢٣٤٥٦٧٨٩')))] as $typed) {
            $this->ask(Actors::doctor(), $typed)->assertStatus(202);
        }

        $this->as($patient)->getJson(self::REQUESTS)->assertJsonCount(3, 'requests');
    }

    public function test_consent_lasts_24_hours(): void
    {
        [$doctor, $patient, $consent] = $this->approved();

        $this->age('consents', $consent, '23:59:59');
        $this->assertTrue($this->hasConsent($doctor, $patient));

        $this->age('consents', $consent, '24:00:00');
        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->as($patient)->getJson(self::CONSENTS)->assertJsonPath('consents.0.status', 'expired');
        $this->poll($doctor, $this->owner()->table('consents')->value('request_id'))->assertJsonPath('patient', null)->assertJsonPath('consent_expires_at', null);
    }

    /** now() would stand still for as long as the transaction is open. */
    public function test_consent_ends_also_inside_a_long_transaction(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $id = $this->patientId($patient);
        $has = fn () => DB::scalar('select app.has_active_consent(?)', [$id]);

        $this->assertSame([true, false], Actor::run($doctor->id, $doctor->organization, function () use ($has, $consent) {
            DB::select('select 1');
            $this->age('consents', $consent, '23:59:59.5');
            $before = $has();
            usleep(600_000);

            return [$before, $has()];
        }));
    }

    public function test_consent_is_for_that_doctor_in_that_organization_only(): void
    {
        [$doctor, $patient] = $this->approved();
        $elsewhere = Actors::organization();
        Actors::member($elsewhere, 'doctor', $doctor->id);
        $request = $this->owner()->table('consent_requests')->value('id');

        $this->assertTrue($this->hasConsent($doctor, $patient));
        $this->assertFalse($this->hasConsent($doctor, Actors::patient()));
        foreach ([$doctor->in($elsewhere), $doctor->in(null), Actors::doctor($doctor->organization), Actors::doctor(), Actors::manager($doctor->organization), Actors::reception($doctor->organization), $patient->in($doctor->organization)] as $other) {
            $this->assertFalse($this->hasConsent($other, $patient));
        }
        foreach ([$doctor->in($elsewhere), Actors::doctor($doctor->organization), Actors::doctor(), Actors::manager($doctor->organization), Actors::reception($doctor->organization)] as $other) {
            $this->as($other)->getJson(self::ASK."/$request")->assertStatus(404);
        }
        $this->as(Actors::reception($doctor->organization))->postJson(self::ASK, ['file_number' => $this->fileNumber($patient)])->assertStatus(404);
    }

    public function test_request_cannot_be_approved_after_15_minutes(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);

        $this->age('consent_requests', $id, '15 minutes');

        $this->as($patient)->getJson(self::REQUESTS)->assertExactJson(['requests' => []]);
        foreach (['approve', 'decline'] as $answer) {
            $this->answer($patient, $id, $answer)->assertStatus(422)->assertJsonPath('error.code', 'request_expired');
        }
        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->poll($doctor, $id)->assertJsonPath('status', 'expired');

        $id = $this->request($doctor, $patient);
        $this->age('consent_requests', $id, '14:58 minutes');
        $this->answer($patient, $id, 'approve')->assertNoContent();
    }

    public function test_approving_twice_creates_one_consent(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);

        $this->answer($patient, $id, 'approve')->assertNoContent();
        $this->age('consent_requests', $id, '20 minutes');
        $this->answer($patient, $id, 'approve')->assertNoContent();

        $this->assertSame(1, $this->owner()->table('consents')->count());
        $this->answer($patient, $id, 'decline')->assertStatus(422)->assertJsonPath('error.code', 'already_answered');
        $this->assertTrue($this->hasConsent($doctor, $patient));
        $this->assertSame([['allowed', 'consent_requested', $doctor->id, $id], ['allowed', 'consent_approved', $patient->id, $id]], $this->audit('consent%'));
    }

    public function test_a_declined_request_stays_declined(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);

        $this->answer($patient, $id, 'decline')->assertNoContent();
        $this->answer($patient, $id, 'decline')->assertNoContent();

        $this->answer($patient, $id, 'approve')->assertStatus(422)->assertJsonPath('error.code', 'already_answered');
        $this->poll($doctor, $id)->assertJsonPath('status', 'declined')->assertJsonPath('patient', null);
        $this->assertSame(0, $this->owner()->table('consents')->count());
        $this->assertCount(1, $this->audit('consent_declined'));
    }

    public function test_revocation_is_immediate(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $request = $this->owner()->table('consent_requests')->value('id');

        $this->revoke($patient, $consent)->assertNoContent();

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->poll($doctor, $request)->assertJsonPath('status', 'approved')->assertJsonPath('patient', null);
        $this->as($patient)->getJson(self::CONSENTS)->assertJsonPath('consents.0.status', 'revoked');
        $this->revoke($patient, $consent)->assertNoContent();
        $this->assertSame([['allowed', 'consent_revoked', $patient->id, $consent]], $this->audit('consent_revoked'));
    }

    /** The doctor must have no access at all afterwards, whichever of them was revoked. */
    #[TestWith([0])]
    #[TestWith([1])]
    public function test_revoking_one_consent_ends_all_of_that_doctor_there(int $which): void
    {
        [$doctor, $patient, $first] = $this->approved();
        $this->age('consents', $first, '20 hours');
        [, , $second] = $this->approved($doctor, $patient);
        [$other] = $this->approved(null, $patient);
        $elsewhere = $doctor->in(Actors::organization());
        Actors::member($elsewhere->organization, 'doctor', $doctor->id);
        $this->approved($elsewhere, $patient);
        [$colleague] = $this->approved(Actors::doctor($doctor->organization), $patient);
        $this->assertSame(5, $this->owner()->table('consents')->count());

        // The renewal lasts 24 hours from the approval.
        $this->age('consents', $first, '24 hours');
        $this->assertTrue($this->hasConsent($doctor, $patient));
        $this->age('consents', $first, '20 hours');

        $this->revoke($patient, [$first, $second][$which])->assertNoContent();

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->assertTrue($this->hasConsent($elsewhere, $patient));
        $this->assertTrue($this->hasConsent($other, $patient));
        $this->assertTrue($this->hasConsent($colleague, $patient));
    }

    /** Also when the older one, still on the screen, has expired. */
    public function test_revoking_an_expired_consent_ends_its_renewal(): void
    {
        [$doctor, $patient, $first] = $this->approved();
        $this->age('consents', $first, '25 hours');
        $this->approved($doctor, $patient);

        $this->revoke($patient, $first)->assertNoContent();

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->assertNull($this->owner()->table('consents')->where('id', $first)->value('revoked_at'));
    }

    public function test_patient_cannot_answer_anothers_request(): void
    {
        [$doctor, $patient, $other] = [Actors::doctor(), Actors::patient(), Actors::patient()];
        $id = $this->request($doctor, $patient);
        $unknown = $this->ask($doctor, FileNumber::generate())->json('request_id');

        foreach ([$id, $unknown, (string) Str::uuid7()] as $target) {
            $this->answer($other, $target, 'approve')->assertStatus(404);
            $this->answer($other, $target, 'decline')->assertStatus(404);
        }
        $this->answer($doctor, $id, 'approve')->assertStatus(404);
        $this->answer($patient, $id, 'approve')->assertNoContent();
        $this->revoke($other, $this->owner()->table('consents')->value('id'))->assertStatus(404);
        $this->assertTrue($this->hasConsent($doctor, $patient));
        $this->as($other)->getJson(self::REQUESTS)->assertExactJson(['requests' => []]);
        $this->as($other)->getJson(self::CONSENTS)->assertExactJson(['consents' => []]);
        $this->as($patient)->postJson(self::REQUESTS.'/x/approve')->assertStatus(404);
    }

    public function test_21st_request_in_an_hour_by_one_doctor_is_429(): void
    {
        $doctor = Actors::doctor();
        $elsewhere = $doctor->in(Actors::organization());
        Actors::member($elsewhere->organization, 'doctor', $doctor->id);

        foreach (range(1, 20) as $i) {
            $this->ask($i % 2 ? $doctor : $elsewhere, FileNumber::generate())->assertStatus(202);
        }

        $this->ask($doctor, $this->fileNumber(Actors::patient()))->assertStatus(429)->assertHeader('Retry-After');
        $this->ask(Actors::doctor($doctor->organization), FileNumber::generate())->assertStatus(202);
    }

    /** Of one doctor, who must not be able to use up the limit of a patient for the others. */
    public function test_4th_request_of_one_doctor_for_one_file_number_is_429(): void
    {
        $answers = [];

        foreach ([$this->fileNumber(Actors::patient()), FileNumber::generate()] as $number) {
            $doctor = Actors::doctor();
            foreach (range(1, 3) as $i) {
                $this->ask($doctor, $number)->assertStatus(202);
            }
            $answers[] = $this->ask($doctor, substr($number, 4))->assertStatus(429)->getContent();
            $this->ask($doctor, FileNumber::generate())->assertStatus(202);
            $this->ask(Actors::doctor($doctor->organization), $number)->assertStatus(202);
        }

        $this->assertSame($answers[0], $answers[1]);
    }

    /** By all doctors together, so that a patient is not flooded, and for a number that nobody has as well. */
    public function test_16th_request_in_an_hour_for_one_file_number_is_429(): void
    {
        $answers = [];

        foreach ([$this->fileNumber(Actors::patient()), FileNumber::generate()] as $number) {
            foreach (range(1, 15) as $i) {
                $doctor = $i % 3 === 1 ? Actors::doctor() : $doctor;
                $this->ask($doctor, $number)->assertStatus(202);
            }
            $answers[] = $this->ask(Actors::doctor(), $number)->assertStatus(429)->getContent();
        }

        $this->assertSame($answers[0], $answers[1]);
    }

    public function test_a_repeated_request_takes_the_place_of_the_open_one(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $statuses = [];

        foreach ([$this->fileNumber($patient), FileNumber::generate()] as $number) {
            [$first, $second] = [$this->ask($doctor, $number)->json('request_id'), $this->ask($doctor, $number)->json('request_id')];
            $this->assertNotSame($first, $second);
            $statuses[] = [$this->poll($doctor, $first)->json('status'), $this->poll($doctor, $second)->json('status')];
            $open ??= [$first, $second];
        }

        $this->assertSame([['expired', 'pending'], ['expired', 'pending']], $statuses);
        $this->as($patient)->getJson(self::REQUESTS)->assertJsonCount(1, 'requests')->assertJsonPath('requests.0.id', $open[1]);
        $this->answer($patient, $open[0], 'approve')->assertStatus(422)->assertJsonPath('error.code', 'request_expired');
        $this->answer($patient, $open[1], 'approve')->assertNoContent();
    }

    public function test_consent_is_void_while_the_institution_is_suspended_and_goes_on_afterwards(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $pending = $this->request($doctor, $patient);
        $number = $this->fileNumber($patient);
        $set = fn (string $status) => $this->owner()->table('organizations')->where('id', $doctor->organization)->update(['status' => $status, 'suspension_reason' => $status === 'active' ? null : 'contract_breach']);

        $set('suspended');

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->assertSame(0, $this->attempt($doctor, fn () => count(DB::select('select * from app.request_consent(?, ?)', [$number, str_repeat('a', 64)]))));
        $this->answer($patient, $pending, 'approve')->assertStatus(422)->assertJsonPath('error.code', 'request_expired');
        $this->as($patient)->getJson(self::REQUESTS)->assertExactJson(['requests' => []]);

        $set('active');

        $this->assertTrue($this->hasConsent($doctor, $patient));
        $set('suspended');
        $this->revoke($patient, $consent)->assertNoContent();
        $set('active');
        $this->assertFalse($this->hasConsent($doctor, $patient));
    }

    public function test_consent_is_void_after_a_reset_of_the_doctors_account(): void
    {
        [$doctor, $patient] = $this->approved();

        $this->owner()->table('users')->where('id', $doctor->id)->update(['password' => null]);

        $this->assertFalse($this->hasConsent($doctor, $patient));
    }

    public function test_a_doctor_who_leaves_and_returns_needs_a_new_consent(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $pending = $this->request($doctor, $patient);
        Actors::member($doctor->organization, 'reception', $doctor->id); // Another role that stays.

        $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->where('role', 'doctor')->update(['ended_at' => now()]);

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->as($patient)->getJson(self::REQUESTS)->assertExactJson(['requests' => []]);
        $this->as($patient)->getJson(self::CONSENTS)->assertJsonPath('consents.0.status', 'ended');

        Actors::member($doctor->organization, 'doctor', $doctor->id);

        $this->assertFalse($this->hasConsent($doctor, $patient));
        $this->answer($patient, $pending, 'approve')->assertStatus(422)->assertJsonPath('error.code', 'request_expired');
        $this->as($doctor)->getJson(self::ASK."/$pending")->assertStatus(404);
        $this->approved($doctor, $patient);
        $this->assertTrue($this->hasConsent($doctor, $patient));
    }

    /** Which of the two came first is what the patient reads, also later. */
    public function test_a_consent_whose_doctor_left_is_ended_only_if_it_still_had_time(): void
    {
        $status = fn (SignedIn $patient) => $this->as($patient)->getJson(self::CONSENTS)->json('consents.0.status');
        [$doctor, $patient, $consent] = $this->approved();
        $this->age('consents', $consent, '23:59:59.5');
        $this->leave($doctor);
        $this->assertSame('ended', $status($patient));
        usleep(600_000);
        $this->assertSame('ended', $status($patient));

        [$doctor, $patient, $consent] = $this->approved();
        $this->age('consents', $consent, '25 hours');
        $this->leave($doctor);
        $this->assertSame('expired', $status($patient));
    }

    /** What the patient agreed to, or was asked, whatever is renamed afterwards. */
    public function test_the_names_stay_as_they_were_when_the_doctor_asked(): void
    {
        [$doctor, $patient] = [Actors::doctor($organization = Actors::organization(name: 'مستشفى المثال')), Actors::patient()];
        $branch = $this->owner()->table('branches')->insertGetId(['organization_id' => $organization, 'name' => 'فرع المثال']);
        $member = fn () => $this->owner()->table('staff_memberships')->where('user_id', $doctor->id);
        $member()->update(['full_name' => 'طبيب المثال', 'branch_id' => $branch]);
        $names = ['doctor_name' => 'طبيب المثال', 'organization' => 'مستشفى المثال', 'branch' => 'فرع المثال'];
        $shown = fn (string $url, string $list) => array_intersect_key($this->as($patient)->getJson($url)->assertOk()->json("$list.0"), $names);
        $id = $this->request($doctor, $patient);

        $member()->update(['full_name' => 'طبيب آخر', 'branch_id' => null]);
        $this->owner()->table('organizations')->where('id', $organization)->update(['name' => 'مستشفى آخر']);
        $this->owner()->table('branches')->update(['name' => 'فرع آخر']);

        $this->assertSame($names, $shown(self::REQUESTS, 'requests'));
        $this->answer($patient, $id, 'approve')->assertNoContent();
        $this->assertSame($names, $shown(self::CONSENTS, 'consents'));
    }

    public function test_the_database_itself_keeps_the_times_and_answers_possible(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $open = $this->request($doctor, $patient);
        $unknown = $this->ask($doctor, FileNumber::generate())->json('request_id');
        $refuse = function (string $sql, string $id) {
            try {
                $this->owner()->update($sql, [$id]);
                $this->fail("Accepted: $sql");
            } catch (QueryException $e) {
                $this->assertSame('23514', $e->getCode());
            }
        };

        $refuse("update consents set expires_at = expires_at + interval '1 second' where id = ?", $consent);
        $refuse("update consent_requests set expires_at = expires_at + interval '1 second' where id = ?", $open);
        $refuse("update consent_requests set answer = 'approved', answered_at = expires_at where id = ?", $open);
        $refuse("update consent_requests set answer = 'approved', answered_at = created_at where id = ?", $unknown);
        $refuse("update consent_requests set answer = 'approved' where id = ?", $open);
        $this->assertSame(1, $this->owner()->update("update consent_requests set answer = 'replaced', answered_at = expires_at where id = ?", [$unknown]));
    }

    /** An entry that names nobody would hide whose record it was about. */
    public function test_an_audit_entry_about_an_unknown_consent_is_refused(): void
    {
        foreach (['consent', 'consent_request'] as $type) {
            foreach ([(string) Str::uuid7(), null] as $id) {
                $this->assertSame('23503', $this->attempt(Actors::patient(), fn () => Audit::allowed('consent_revoked', null, $type, $id)));
            }
        }
    }

    /** One connection has not committed yet: what must wait for it does, and what must not does not. */
    public function test_the_locks_that_keep_answers_requests_and_removals_in_order(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        [$renewal, $number] = [$this->request($doctor, $patient), $this->fileNumber($patient)];
        $colleague = Actors::doctor($doctor->organization);
        $membership = $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->value('id');
        $manager = Actors::manager($doctor->organization);
        $hash = str_repeat('a', 64);
        $approve = fn ($db) => $db->select("select * from app.answer_consent_request(?, 'approved')", [$renewal]);
        $revoke = fn ($db) => $db->select('select app.revoke_consent(?)', [$consent]);
        $ask = fn ($db) => $db->select('select * from app.request_consent(?, ?)', [$number, $hash]);
        $remove = fn ($db) => $db->update('update staff_memberships set ended_at = now() where id = ?', [$membership]);

        $this->assertSame('55P03', $this->whileOpen($patient, $approve, $patient, $revoke));
        $this->assertSame('55P03', $this->whileOpen($patient, $revoke, $patient, $approve));
        $this->assertSame('55P03', $this->whileOpen($patient, $approve, $manager, $remove));
        $this->assertSame('55P03', $this->whileOpen($doctor, $ask, $manager, $remove));
        // The foreign key of a new request holds the patient too, but only against a change of the key.
        $this->assertCount(1, $this->whileOpen($patient, $approve, $colleague, $ask));
        $this->assertCount(1, $this->whileOpen($colleague, $ask, $patient, $approve));
    }

    public function test_a_long_history_shows_what_is_active_first(): void
    {
        [$doctor, $patient, $active] = $this->approved();
        $row = (array) $this->owner()->table('consents')->first();
        $request = (array) $this->owner()->table('consent_requests')->first();
        foreach (range(1, 55) as $i) {
            $id = $this->owner()->table('consent_requests')->insertGetId(['file_number_hash' => hash('sha256', "$i")] + array_diff_key($request, ['id' => 0]));
            $old = $this->owner()->table('consents')->insertGetId(['request_id' => $id] + array_diff_key($row, ['id' => 0]));
            $this->age('consents', $old, '30 hours');
        }

        $this->as($patient)->getJson(self::CONSENTS)->assertJsonCount(50, 'consents')->assertJsonPath('consents.0.id', $active)->assertJsonPath('consents.1.id', $old)->assertJsonPath('consents.1.status', 'expired');
    }

    public function test_doctor_cannot_insert_a_consent_by_sql(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);
        $request = (array) $this->owner()->table('consent_requests')->first();
        $consent = ['request_id' => $id, 'granted_at' => now(), 'expires_at' => now()->addHours(24)] + array_intersect_key($request, array_flip(['patient_id', 'membership_id', 'doctor_user_id', 'organization_id']));

        $this->assertSame('42501', $this->attempt($doctor, fn () => DB::table('consents')->insert($consent)));
        $this->assertSame(0, $this->attempt($doctor, fn () => count(DB::select("select * from app.answer_consent_request(?, 'approved')", [$id]))));
        $this->assertFalse($this->hasConsent($doctor, $patient));
    }

    /** Both tables are closed to the application, and each function lets only the right person do anything. */
    public function test_only_a_doctor_there_asks_and_only_the_patient_answers(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $pending = $this->request($doctor, $patient);
        [$a, $b] = [$doctor->organization, Actors::organization()];
        $people = ['doctor' => $doctor, 'doctor of B' => Actors::doctor($b)->in($a), 'doctor nowhere' => $doctor->in(null), 'doctor in B' => $doctor->in($b), 'patient' => $patient->in(null), 'patient in A' => $patient->in($a), 'other patient' => Actors::patient()];
        foreach (['manager', 'reception', 'laboratory', 'pharmacist'] as $role) {
            $people[$role] = Actors::{$role}($a);
        }
        foreach (['administrator', 'support', 'finance'] as $role) {
            $people[$role] = Actors::{$role}();
            $people["$role in A"] = $people[$role]->in($a);
        }
        $people['nobody'] = new SignedIn('', '');

        foreach ($people as $who => $person) {
            foreach (['consent_requests', 'consents'] as $table) {
                foreach (["select 1 from $table", "update $table set expires_at = 'infinity'", "delete from $table", "truncate $table", "insert into $table default values"] as $sql) {
                    $this->assertSame('42501', $this->attempt($person, fn () => DB::statement($sql)), "$who: $sql");
                }
            }
            $count = fn (string $sql, array $values = []) => $this->attempt($person, fn () => count(DB::select($sql, $values)));
            $isPatient = in_array($who, ['patient', 'patient in A'], true);
            $this->assertSame($who === 'doctor' ? 1 : 0, $count('select * from app.request_consent(?, ?)', [$this->fileNumber($patient), str_repeat('a', 64)]), "$who asks");
            $this->assertSame($who === 'doctor' ? 1 : 0, $count('select * from app.consent_request_status(?)', [$pending]), "$who polls");
            $this->assertSame($who === 'doctor' ? 2 : 0, $count('select * from app.doctor_consent_requests()'), "$who lists the own requests");
            $this->assertSame($isPatient ? 1 : 0, $count('select * from app.my_consent_requests()'), "$who lists requests");
            $this->assertSame($isPatient ? 1 : 0, $count('select * from app.my_consents()'), "$who lists consents");
            $this->assertSame($isPatient ? 1 : 0, $count("select * from app.answer_consent_request(?, 'approved')", [$pending]), "$who approves");
            $this->assertSame($isPatient ? 1 : 0, $count("select * from app.answer_consent_request(?, 'declined')", [$pending]), "$who declines");
            $this->assertSame($isPatient ? 1 : null, $this->attempt($person, fn () => DB::scalar('select app.revoke_consent(?)', [$consent])), "$who revokes");
        }
        $this->assertSame('23514', $this->attempt($patient, fn () => DB::select("select * from app.answer_consent_request(?, 'replaced')", [$pending])));
    }

    /** The doctor sees no patient before the approval, and nobody of the institution reads the audit, which knows. */
    public function test_the_audit_knows_the_patient_and_shows_it_to_nobody(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $declined = $this->request($doctor, $patient);
        $this->answer($patient, $declined, 'decline')->assertNoContent();
        $this->revoke($patient, $consent)->assertNoContent();

        $entries = $this->owner()->table('audit_logs')->where('action', 'like', 'consent%')->orderBy('id')->get();

        $this->assertSame(['consent_requested', 'consent_approved', 'consent_requested', 'consent_declined', 'consent_revoked'], $entries->pluck('action')->all());
        $this->assertSame([$this->patientId($patient)], $entries->pluck('patient_id')->unique()->all());
        $this->assertSame([$doctor->organization], $entries->pluck('organization_id')->unique()->all());
        foreach ([$doctor, Actors::manager($doctor->organization), $patient, Actors::administrator()] as $person) {
            $this->assertSame('42501', $this->attempt($person, fn () => DB::select('select patient_id from audit_logs')));
        }
    }

    public function test_approving_many_times_at_once_creates_one_consent(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);

        $this->assertSame([204, 204, 204, 204], $this->parallel(array_fill(0, 4, fn () => $this->answer($patient, $id, 'approve')->status())));

        $this->assertSame(1, $this->owner()->table('consents')->count());
        $this->assertCount(1, $this->audit('consent_approved'));
    }

    public function test_of_approve_and_decline_at_once_one_wins(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);

        [$approve, $decline] = $this->parallel(array_map(fn (string $answer) => fn () => $this->answer($patient, $id, $answer)->status(), ['approve', 'decline']));

        $this->assertEqualsCanonicalizing([204, 422], [$approve, $decline]);
        $this->assertSame($approve === 204, $this->hasConsent($doctor, $patient));
        $this->assertCount(1, [...$this->audit('consent_approved'), ...$this->audit('consent_declined')]);
    }

    /** An answer that had to wait counts from when it goes on, not from when it came. */
    public function test_an_approval_that_waits_beyond_the_expiry_is_too_late(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);
        $this->age('consent_requests', $id, '14:59 minutes');

        [, $status] = $this->parallel([
            fn () => $this->owner()->transaction(function () use ($id) {
                $this->owner()->select('select from consent_requests where id = ? for update', [$id]);
                usleep(1_500_000);
            }),
            function () use ($patient, $id) {
                usleep(200_000);

                return $this->answer($patient, $id, 'approve')->status();
            },
        ]);

        $this->assertSame(422, $status);
        $this->assertSame(0, $this->owner()->table('consents')->count());
    }

    public function test_approvals_around_the_moment_of_expiry(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $id = $this->request($doctor, $patient);
        $this->age('consent_requests', $id, '14:59.9 minutes');

        $results = $this->parallel(array_map(fn (int $i) => function () use ($patient, $id, $i) {
            usleep($i * 25_000);

            return $this->answer($patient, $id, 'approve')->status();
        }, range(0, 5)));

        $request = $this->owner()->table('consent_requests')->sole();
        $this->assertSame(in_array(204, $results, true) ? 1 : 0, $this->owner()->table('consents')->count());
        $this->assertSame([], array_diff($results, [204, 422]));
        $this->assertTrue($request->answered_at === null || $request->answered_at < $request->expires_at);
    }

    /** Whichever came first: a revocation that came second leaves nothing, and one that came first ended only the old one. */
    public function test_revoking_while_a_renewal_is_approved(): void
    {
        [$doctor, $patient, $consent] = $this->approved();
        $renewal = $this->request($doctor, $patient);

        $this->assertSame([204, 204], $this->parallel([fn () => $this->revoke($patient, $consent)->status(), fn () => $this->answer($patient, $renewal, 'approve')->status()]));

        $order = $this->owner()->table('audit_logs')->whereIn('action', ['consent_revoked', 'consent_approved'])->orderByDesc('occurred_at')->limit(1)->value('action');
        $this->assertSame($order === 'consent_approved', $this->hasConsent($doctor, $patient));
        $this->assertNotNull($this->owner()->table('consents')->where('id', $consent)->value('revoked_at'));
    }

    public function test_removing_the_doctor_while_the_patient_approves(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $manager = Actors::manager($doctor->organization);
        $id = $this->request($doctor, $patient);
        $membership = $this->owner()->table('staff_memberships')->where('user_id', $doctor->id)->value('id');

        [$removed, $approved] = $this->parallel([
            fn () => $this->as($manager)->deleteJson("/api/v1/organization/staff/$membership")->status(),
            fn () => $this->answer($patient, $id, 'approve')->status(),
        ]);

        $this->assertSame(204, $removed);
        $this->assertContains($approved, [204, 422]);
        $this->assertSame($approved === 204 ? 1 : 0, $this->owner()->table('consents')->count());
        $this->assertFalse($this->hasConsent($doctor, $patient));
        Actors::member($doctor->organization, 'doctor', $doctor->id);
        $this->assertFalse($this->hasConsent($doctor, $patient));
    }

    public function test_the_same_request_many_times_at_once_leaves_one_open(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];

        foreach ([$this->fileNumber($patient), FileNumber::generate()] as $number) {
            $this->assertSame([202, 202, 202], $this->parallel(array_fill(0, 3, fn () => $this->ask($doctor, $number)->status())));
        }

        $this->as($patient)->getJson(self::REQUESTS)->assertJsonCount(1, 'requests');
        $this->assertSame(2, $this->owner()->table('consent_requests')->whereNull('answer')->count());
    }

    private function leave(SignedIn $doctor): void
    {
        $this->as($doctor)->deleteJson("/api/v1/auth/organizations/$doctor->organization")->assertNoContent();
    }

    private function ask(SignedIn $doctor, mixed $number): TestResponse
    {
        return $this->as($doctor)->postJson(self::ASK, ['file_number' => $number]);
    }

    private function request(SignedIn $doctor, SignedIn $patient): string
    {
        return $this->ask($doctor, $this->fileNumber($patient))->assertStatus(202)->json('request_id');
    }

    private function poll(SignedIn $doctor, string $id): TestResponse
    {
        return $this->as($doctor)->getJson(self::ASK."/$id")->assertOk();
    }

    /** @return list<array<string, mixed>> */
    private function mine(SignedIn $doctor): array
    {
        return $this->as($doctor)->getJson(self::ASK)->assertOk()->json('requests');
    }

    private function answer(SignedIn $patient, string $id, string $answer): TestResponse
    {
        return $this->as($patient)->postJson(self::REQUESTS."/$id/$answer");
    }

    private function revoke(SignedIn $patient, string $consent): TestResponse
    {
        return $this->as($patient)->deleteJson(self::CONSENTS."/$consent");
    }

    /** @return array{SignedIn, SignedIn, string} the doctor, the patient and the new consent */
    private function approved(?SignedIn $doctor = null, ?SignedIn $patient = null): array
    {
        $doctor ??= Actors::doctor();
        $patient ??= Actors::patient();
        $id = $this->request($doctor, $patient);
        $this->answer($patient, $id, 'approve')->assertNoContent();

        return [$doctor, $patient, $this->owner()->table('consents')->where('request_id', $id)->value('id')];
    }

    private function hasConsent(SignedIn $doctor, SignedIn $patient): bool
    {
        $id = $this->patientId($patient);

        return Actor::run($doctor->id, $doctor->organization, fn () => DB::scalar('select app.has_active_consent(?)', [$id]));
    }

    /** What a client can see of an answer, without what differs between any two. */
    private function shape(TestResponse $response): array
    {
        $headers = array_diff_key($response->headers->all(), ['date' => 0, 'x-request-id' => 0]);
        $body = preg_replace(['/[0-9a-f-]{36}/', '/\d{4}-\d\d-\d\dT[\d:]+Z/'], ['id', 'time'], $response->getContent());

        return [$response->status(), $headers, $body, strlen($response->getContent())];
    }
}
