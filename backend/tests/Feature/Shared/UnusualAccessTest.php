<?php

namespace Tests\Feature\Shared;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Shared\Actor;
use Carbon\CarbonImmutable;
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
use Tests\Support\WritesAudit;
use Tests\TestCase;

class UnusualAccessTest extends TestCase
{
    use CommitsData, OpensRecords, RegistersPatients, RunsInParallel, SignsIn, WritesAudit;

    private const URL = '/api/v1/admin/security-alerts';

    private const PERSON = '01900000-0000-7000-8000-00000000000a';

    private const OTHER = '01900000-0000-7000-8000-00000000000b';

    private const REFUSED = ['outcome' => 'denied', 'reason' => 'no_consent'];

    public function test_31_distinct_patients_in_an_hour_raise_one_alert(): void
    {
        $this->opened(self::PERSON, self::patients(1, 30), 1800);
        $this->opened(self::OTHER, self::patients(31, 60), 1800); // Of someone else.
        $this->flag();
        $this->assertSame([], $this->alerts());

        $this->opened(self::PERSON, self::patients(31, 31), 60);
        $this->flag();
        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
        $alert = $this->owner()->table('security_alerts')->sole();
        $this->assertSame('طبيب المثال', $alert->actor_name);
        $this->assertEqualsWithDelta(3660, now()->diffInSeconds($alert->window_start, true), 5);
        $this->assertEqualsWithDelta(60, now()->diffInSeconds($alert->last_at, true), 5);
    }

    /** The number belongs to the owner. */
    public function test_the_limits_are_those_that_were_decided(): void
    {
        $this->assertSame([30, 10], [config('medova.audit.patients_per_hour'), config('medova.audit.refusals_per_hour')]);
    }

    public function test_31_reads_of_one_patient_raise_none(): void
    {
        foreach (range(1, 3) as $round) {
            $this->opened(self::PERSON, array_fill(0, 40, self::patients(1, 1)[0]), $round * 60);
        }
        $this->opened(self::PERSON, self::patients(2, 30), 30);

        $this->flag();

        $this->assertSame([], $this->alerts());
    }

    #[TestWith([9, []])]
    #[TestWith([10, [[self::PERSON, 'many_refusals', 10]]])]
    public function test_10_denied_reads_in_an_hour_raise_an_alert(int $tries, array $alerts): void
    {
        // Of one patient and of numbers that nobody has.
        $this->opened(self::PERSON, array_fill(0, 5, self::patients(1, 1)[0]), 3000, self::REFUSED);
        $this->opened(self::PERSON, self::patients(2, $tries - 4), 10, self::REFUSED);
        $this->opened(self::PERSON, self::patients(1, 30), 10); // The two are counted apart.
        // What is not about a record does not count.
        $this->opened(self::PERSON, self::patients(40, 60), 10, ['subject_type' => 'organization'] + self::REFUSED);
        $this->opened(self::PERSON, self::patients(40, 60), 10, ['subject_type' => 'consent', 'action' => 'consent_requested']);

        $this->flag();

        $this->assertSame($alerts, $this->alerts());
    }

    /** Sixty minutes from any moment, and not from the full hour or from now. */
    #[TestWith([3599, 1])]
    #[TestWith([3600, 0])]
    public function test_the_window_slides(int $apart, int $alerts): void
    {
        $now = 5 * 3600; // The scheduler stood still for hours.
        $this->opened(self::PERSON, self::patients(1, 20), $now + $apart);
        $this->opened(self::PERSON, self::patients(21, 31), $now);

        $this->flag();

        $this->assertCount($alerts, $this->alerts());
    }

    /** The first look at a patient leaves the window, but a second one keeps the patient in it. */
    public function test_a_patient_counts_from_the_latest_look(): void
    {
        $this->opened(self::PERSON, self::patients(1, 5), 6000);
        $this->opened(self::PERSON, self::patients(1, 5), 3000);
        $this->opened(self::PERSON, self::patients(6, 30), 2000);
        $this->flag();
        $this->assertSame([], $this->alerts());

        $this->opened(self::PERSON, self::patients(31, 31), 10);
        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
    }

    /** Small batches, each of which sees only a part of the hour as new. */
    public function test_a_burst_is_found_whatever_the_runs_and_batches_cut_apart(): void
    {
        config(['medova.audit.batch' => 7]);
        foreach (array_chunk(self::patients(1, 31), 4) as $i => $patients) {
            $this->opened(self::PERSON, $patients, 3000 - $i * 60);
            $i % 3 === 0 && $this->flag();
        }
        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
        $this->assertSame(1, $this->owner()->table('security_alerts')->count());
    }

    /** An entry that is saved late belongs before some that were looked at already. */
    public function test_an_entry_that_is_saved_late_completes_an_earlier_window(): void
    {
        $this->opened(self::PERSON, self::patients(1, 15), 3500);
        $this->opened(self::PERSON, self::patients(16, 30), 100);
        $this->flag();
        $this->opened(self::PERSON, self::patients(31, 31), 3400);

        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
    }

    /** With a real transaction that ends later than others that began after it. */
    public function test_an_entry_of_a_transaction_held_open_is_counted_later(): void
    {
        config(['medova.audit.patients_per_hour' => 1]);
        [$doctor, $a, $b] = [Actors::doctor(), Actors::patient(), Actors::patient()];
        [$a, $b] = [$this->patientId($a), $this->patientId($b)];
        $slow = $this->another('pgsql');
        $slow->select("select set_config('app.user_id', ?, true)", [$doctor->id]);
        $insert = "insert into audit_logs (action, outcome, subject_type, subject_id, request_id) values ('allergies_read', 'allowed', 'patient', ?, uuidv7())";
        $slow->insert($insert, [$a]);
        Actor::run($doctor->id, $doctor->organization, fn () => DB::insert($insert, [$b]));
        $this->flag();
        $slow->commit();

        $this->flag();

        $this->assertSame([[$doctor->id, 'many_patients', 2]], $this->alerts());
    }

    public function test_an_alert_grows_while_it_goes_on_and_a_new_one_comes_after_a_quiet_hour(): void
    {
        $this->opened(self::PERSON, self::patients(1, 31), 20000);
        $this->flag();
        $this->opened(self::PERSON, self::patients(32, 50), 19000);
        $this->flag();
        $this->opened(self::PERSON, self::patients(51, 60), 15500); // Only 10 in that hour, so nothing unusual.
        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 50]], $this->alerts());
        $this->assertEqualsWithDelta(19000, now()->diffInSeconds($this->owner()->table('security_alerts')->value('last_at'), true), 5);

        // Over the limit again, more than an hour after the last time.
        $this->opened(self::PERSON, self::patients(61, 91), 15000);
        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 50], [self::PERSON, 'many_patients', 41]], $this->alerts());
    }

    public function test_the_count_is_the_highest_of_any_hour(): void
    {
        $this->opened(self::PERSON, self::patients(1, 45), 8000);
        $this->opened(self::PERSON, self::patients(46, 50), 5000);
        $this->flag();
        $this->opened(self::PERSON, self::patients(51, 80), 4000); // Goes on, with 35.
        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 50]], $this->alerts());
        $this->assertEqualsWithDelta(4000, now()->diffInSeconds($this->owner()->table('security_alerts')->value('last_at'), true), 5);
    }

    public function test_an_alert_that_was_seen_does_not_come_back_with_older_or_newer_entries(): void
    {
        $this->opened(self::PERSON, self::patients(1, 31), 10000);
        $this->flag();
        $this->markSeen(Actors::administrator(), $this->owner()->table('security_alerts')->value('id'))->assertNoContent();

        $this->opened(self::PERSON, self::patients(32, 32), 20000); // The hour that was seen lies between these two.
        $this->opened(self::PERSON, self::patients(33, 33), 10);
        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
    }

    /** Otherwise it could be seen with what the next batch would raise again. */
    public function test_an_alert_holds_only_what_was_looked_at(): void
    {
        $this->opened(self::PERSON, self::patients(1, 40), 60);

        DB::connection('pgsql_audit')->select('select app.flag_unusual_access(30, 10, 35)');

        $this->assertSame([[self::PERSON, 'many_patients', 35]], $this->alerts());
    }

    public function test_an_alert_keeps_the_institutions_of_earlier_runs(): void
    {
        [$a, $b] = [Actors::organization(), Actors::organization()];
        $this->opened(self::PERSON, self::patients(1, 31), 8000, ['organization_id' => $a, 'organization_name' => 'أ']);
        $this->opened(self::PERSON, self::patients(1, 31), 6000, ['organization_id' => $b, 'organization_name' => 'ب']);
        $this->flag();
        $this->opened(self::PERSON, self::patients(1, 31), 3000, ['organization_id' => $b, 'organization_name' => 'ب']);
        $this->flag();

        $this->assertCount(1, $this->alerts());
        $this->assertEquals([$a => 'أ', $b => 'ب'], json_decode($this->owner()->table('security_alerts')->value('organizations'), true));
    }

    public function test_one_run_takes_all_batches(): void
    {
        config(['medova.audit.batch' => 5]);
        $this->opened(self::PERSON, self::patients(1, 31), 60);

        $this->flag();

        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
    }

    public function test_what_goes_on_after_an_administrator_has_seen_it_is_a_new_alert(): void
    {
        $administrator = Actors::administrator();
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->flag();
        $id = $this->owner()->table('security_alerts')->value('id');
        $this->markSeen($administrator, $id)->assertNoContent();
        $this->flag();
        $this->assertCount(1, $this->alerts());

        $this->opened(self::PERSON, self::patients(32, 32), 30); // Before it was seen, but the administrator could not know.
        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 31], [self::PERSON, 'many_patients', 32]], $this->alerts());

        $this->opened(self::PERSON, self::patients(33, 33));
        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 31], [self::PERSON, 'many_patients', 33]], $this->alerts());
        $this->markSeen($administrator, $this->owner()->table('security_alerts')->max(DB::raw('id::text')))->assertNoContent();

        $this->opened(self::PERSON, self::patients(34, 34), 60); // Saved late, and from before the last one that was seen.
        $this->flag();
        $this->assertSame([31, 33, 34], array_column($this->alerts(), 2));
        $this->assertSame([true, true, false], $this->owner()->table('security_alerts')->orderBy('id')->pluck('seen_at')->map(fn ($at) => $at !== null)->all());
    }

    /** What was added after the administrator opened the list would otherwise be put away unread. */
    public function test_an_alert_that_has_grown_since_it_was_read_is_not_marked(): void
    {
        $administrator = Actors::administrator();
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->flag();
        $read = $this->as($administrator)->getJson(self::URL)->json('alerts.0');
        $this->opened(self::PERSON, self::patients(32, 45), 60);
        $this->flag();

        $this->markSeen($administrator, $read['id'], $read['changed_at'])->assertStatus(422)->assertJsonPath('error.code', 'alert_changed');
        $this->assertNull($this->owner()->table('security_alerts')->value('seen_at'));
        $this->markSeen($administrator, $read['id'])->assertNoContent();
    }

    public function test_an_alert_seen_while_a_run_is_adding_to_it_loses_nothing(): void
    {
        $administrator = Actors::administrator();
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->flag();
        $this->opened(self::PERSON, self::patients(32, 40), 50);
        $read = $this->as($administrator)->getJson(self::URL)->json('alerts.0');

        // The run comes first: the administrator must look again.
        [, $answer] = $this->parallel([
            fn () => DB::connection('pgsql_audit')->transaction(function ($database) {
                $database->select('select app.flag_unusual_access(30, 10, 5000)');
                usleep(600_000);
            }),
            function () use ($administrator, $read) {
                usleep(250_000);

                return $this->markSeen($administrator, $read['id'], $read['changed_at'])->json('error.code');
            },
        ]);
        $this->assertSame('alert_changed', $answer);
        $this->assertSame([40], array_column($this->alerts(), 2));

        // The administrator comes first: the rest is a new alert.
        $this->opened(self::PERSON, self::patients(41, 42), 40);
        $this->parallel([
            fn () => Actor::run($administrator->id, null, function () use ($read) {
                $changed = DB::table('security_alerts')->where('id', $read['id'])->value('changed_at');
                $result = DB::scalar('select app.mark_alert_seen(?, ?)', [$read['id'], $changed]);
                usleep(600_000);

                return $result;
            }),
            function () {
                usleep(250_000);
                $this->flag();
            },
        ]);
        $this->assertSame([40, 42], array_column($this->alerts(), 2));
        $this->assertSame([true, false], $this->owner()->table('security_alerts')->orderBy('id')->pluck('seen_at')->map(fn ($at) => $at !== null)->all());
    }

    /** One person must not be able to stop the watch over all others. */
    public function test_a_flood_by_one_person_hides_nobody(): void
    {
        $this->unprotected(fn ($owner) => $owner->insert("insert into audit_logs (id, transaction_id, occurred_at, actor_user_id, action, outcome, reason, subject_type, subject_id, request_id)
            select uuidv7(), pg_current_xact_id(), now() - make_interval(secs => 1800 - i * 0.05), ?, 'allergies_read', 'denied', 'no_consent', 'patient', uuidv7(), uuidv7() from generate_series(1, 30000) i", [self::PERSON]));
        $this->opened(self::OTHER, self::patients(1, 40), 10);
        $start = microtime(true);

        $this->flag();

        $this->assertSame([[self::PERSON, 'many_refusals', 30000], [self::OTHER, 'many_patients', 40]], $this->alerts());
        $this->assertLessThan(8, microtime(true) - $start);
    }

    /** A batch that takes too long is tried again in halves, so the watch goes on. */
    public function test_a_batch_that_takes_too_long_gets_smaller(): void
    {
        config(['medova.audit.batch' => 40, 'database.connections.pgsql_audit.server_options.statement_timeout' => '200ms']);
        foreach (range(1, 40) as $i) { // Each in a transaction of its own.
            $this->opened(self::PERSON, self::patients($i, $i), 10);
        }
        $body = $this->owner()->scalar("select pg_get_functiondef('app.next_audit_entries(xid8, uuid, integer)'::regprocedure)");
        $this->owner()->unprepared(preg_replace('/\bbegin\b/i', 'begin if p_size > 10 then perform pg_sleep(1); end if;', $body, 1));

        try {
            $this->flag();
            $this->assertSame([[self::PERSON, 'many_patients', 40]], $this->alerts());

            $this->owner()->unprepared(preg_replace('/\bbegin\b/i', 'begin perform pg_sleep(1);', $body, 1));
            $this->assertThrows(fn () => $this->artisan('audit:flag')->run(), QueryException::class); // Not even one entry: an error for all to see.
        } finally {
            $this->owner()->unprepared($body);
        }
    }

    /** The doctor counts over all institutions, and what patients do in their own record is nobody else's look. */
    public function test_openings_in_all_institutions_count_together_and_the_own_record_does_not(): void
    {
        config(['medova.audit.patients_per_hour' => 1]);
        [$a, $b] = [Actors::organization(name: 'مستشفى أ'), Actors::organization(name: 'عيادة ب')];
        $doctor = Actors::doctor($a);
        Actors::member($b, 'doctor', $doctor->id);
        $patients = [Actors::patient(), Actors::patient(), Actors::patient()];
        foreach ([$doctor, $doctor->in($b)] as $i => $there) {
            $this->consent($there, $patients[$i]);
            $this->as($there)->getJson($this->allergies($patients[$i]))->assertOk();
        }
        // Patient 3 is under the own name in the record of nobody else.
        $own = $this->patientId($patients[2]);
        $this->opened($patients[2]->id, [$own, self::patients(1, 1)[0]]);

        $this->flag();

        $this->assertSame([[$doctor->id, 'many_patients', 2]], $this->alerts());
        $alert = $this->as(Actors::administrator())->getJson(self::URL)->assertOk()->assertJsonCount(1, 'alerts')->assertJsonPath('next', null)->json('alerts.0');
        $this->assertSame(['id', 'kind', 'person', 'organization', 'organizations', 'count', 'window_start', 'last_at', 'changed_at', 'seen_at', 'seen_by'], array_keys($alert));
        $this->assertSame([['id' => $doctor->id, 'name' => 'موظف الاختبار'], ['id' => null, 'name' => 'عدة مؤسسات'], null, null], [$alert['person'], $alert['organization'], $alert['seen_at'], $alert['seen_by']]);
        $this->assertEqualsCanonicalizing([['id' => $a, 'name' => 'مستشفى أ'], ['id' => $b, 'name' => 'عيادة ب']], $alert['organizations']);
    }

    public function test_the_alert_names_the_institution_as_it_was_called_then(): void
    {
        config(['medova.audit.patients_per_hour' => 1]);
        [$a, $b] = [Actors::organization(name: 'مستشفى أ'), Actors::organization(name: 'مستشفى أ')];
        $doctor = Actors::doctor($a);
        Actors::member($b, 'doctor', $doctor->id);
        $administrator = Actors::administrator();
        $open = function (SignedIn $there): void {
            $this->consent($there, $patient = Actors::patient());
            $this->as($there)->getJson($this->allergies($patient))->assertOk();
        };
        $open($doctor);
        $open($doctor);
        $this->owner()->table('organizations')->where('id', $a)->update(['name' => 'اسم جديد']);
        $this->flag();
        $shown = fn () => $this->as($administrator)->getJson(self::URL)->assertJsonCount(1, 'alerts')->json('alerts.0');
        $this->assertSame([['id' => $a, 'name' => 'مستشفى أ'], [['id' => $a, 'name' => 'مستشفى أ']]], [$shown()['organization'], $shown()['organizations']]);

        $open($doctor->in($b)); // Another one of the same name.
        $this->flag();
        $this->assertSame(['id' => null, 'name' => 'عدة مؤسسات'], $shown()['organization']);
        $open($doctor); // Stays so, whatever the last run saw.
        $this->flag();
        $this->assertSame(['id' => null, 'name' => 'عدة مؤسسات'], $shown()['organization']);
        $this->assertCount(2, $shown()['organizations']);
    }

    public function test_alert_contains_no_patient_identity(): void
    {
        config(['medova.audit.patients_per_hour' => 1, 'medova.audit.refusals_per_hour' => 2]);
        [$doctor, $patient, $other] = [Actors::doctor(), Actors::patient(), Actors::patient()];
        foreach ([$patient, $other] as $one) {
            $this->as($doctor)->getJson($this->allergies($one))->assertStatus(404);
            $this->consent($doctor, $one);
            $this->as($doctor)->getJson($this->allergies($one))->assertOk();
        }
        $this->flag();

        $answer = $this->as(Actors::administrator())->getJson(self::URL)->assertOk()->assertJsonCount(2, 'alerts')->getContent();
        $everything = $answer.$this->owner()->table('security_alerts')->get()->toJson().$this->owner()->table('audit_progress')->get()->toJson().json_encode($this->sender->notices);
        foreach ([$patient, $other] as $one) {
            foreach (['id', 'user_id', 'file_number', 'first_name'] as $column) {
                $this->assertStringNotContainsString($this->patientRow($one)->$column, $everything);
            }
        }
        foreach ($this->owner()->table('audit_logs')->pluck('request_id')->merge($this->owner()->table('audit_logs')->where('subject_type', 'patient')->pluck('occurred_at')->slice(0, -1)) as $way) {
            $this->assertStringNotContainsString($way, $answer);
        }
    }

    public function test_support_cannot_see_alerts(): void
    {
        $this->opened(self::PERSON, self::patients(1, 31));
        $this->flag();
        $id = $this->owner()->table('security_alerts')->value('id');

        foreach ([Actors::support(), Actors::finance(), Actors::manager(), Actors::doctor(), Actors::patient()] as $person) {
            $this->as($person)->getJson(self::URL)->assertStatus(404);
            $this->markSeen($person, $id)->assertStatus(404);
            $this->assertSame(0, $this->attempt($person, fn () => DB::table('security_alerts')->count()));
            $this->assertSame('forbidden', $this->attempt($person, fn () => DB::scalar('select app.mark_alert_seen(?, now())', [$id])));
        }
        $this->as(null)->getJson(self::URL)->assertStatus(401);
        $this->assertNull($this->owner()->table('security_alerts')->value('seen_at'));
    }

    public function test_an_alert_is_marked_as_seen_once_with_who_and_when(): void
    {
        [$first, $second] = [Actors::administrator(), Actors::administrator()];
        $this->opened(self::PERSON, self::patients(1, 31));
        $this->flag();
        $id = $this->as($first)->getJson(self::URL)->json('alerts.0.id');

        $this->markSeen($first, $id)->assertNoContent();
        $seen = $this->as($first)->getJson(self::URL)->json('alerts.0');
        $this->markSeen($second, $id)->assertNoContent(); // Harmless, and changes nothing.

        $this->assertSame($first->id, $seen['seen_by']);
        $this->assertEqualsWithDelta(0, now()->diffInSeconds($seen['seen_at']), 5);
        $this->assertSame($seen, $this->as($second)->getJson(self::URL)->json('alerts.0'));
        $this->assertSame([['allowed', 'security_alert_seen', $first->id, $id]], $this->audit('security%'));
        $this->markSeen($first, (string) Str::uuid7(), $seen['changed_at'])->assertStatus(404);
        $this->markSeen($first, 'x', $seen['changed_at'])->assertStatus(404);
        foreach ([null, 'x', '2026-12-28', ['x']] as $wrong) {
            $this->as($first)->postJson(self::URL."/$id/seen", ['changed_at' => $wrong])->assertStatus(422)->assertJsonPath('error.code', 'validation_failed');
        }
    }

    public function test_an_administrator_cannot_put_the_own_alert_away(): void
    {
        [$administrator, $other] = [Actors::administrator(), Actors::administrator()];
        $this->opened($administrator->id, self::patients(1, 31));
        $this->flag();
        $id = $this->owner()->table('security_alerts')->value('id');

        $this->markSeen($administrator, $id)->assertStatus(422)->assertJsonPath('error.code', 'own_alert');
        $this->assertNull($this->owner()->table('security_alerts')->value('seen_at'));
        $this->markSeen($other, $id)->assertNoContent();
    }

    public function test_an_alert_is_never_taken_back_or_removed(): void
    {
        $administrator = Actors::administrator();
        $this->opened(self::PERSON, self::patients(1, 31));
        $this->flag();
        $id = $this->owner()->table('security_alerts')->value('id');
        $this->markSeen($administrator, $id)->assertNoContent();

        foreach (['update security_alerts set seen_at = null, seen_by = null', 'update security_alerts set seen_at = now()', 'update security_alerts set count = 99, last_at = now()', "update security_alerts set actor_user_id = '".self::OTHER."'", 'delete from security_alerts', 'truncate security_alerts'] as $sql) {
            foreach ([fn () => $this->owner()->statement($sql), fn () => Actor::run($administrator->id, null, fn () => DB::statement($sql))] as $try) {
                try {
                    $try();
                    $this->fail("Allowed: $sql");
                } catch (QueryException $e) {
                    $this->assertSame('42501', $e->getCode(), $sql);
                }
            }
        }
    }

    public function test_the_list_comes_in_pages(): void
    {
        config(['medova.page_size' => 2]);
        foreach (range(1, 3) as $i) {
            $this->opened(self::patients(900 + $i, 900 + $i)[0], self::patients(1, 31));
            $this->flag();
        }
        $administrator = Actors::administrator();

        $first = $this->as($administrator)->getJson(self::URL)->assertJsonCount(2, 'alerts')->json();
        $second = $this->as($administrator)->getJson(self::URL."?before={$first['next']}")->assertJsonCount(1, 'alerts')->assertJsonPath('next', null)->json();

        $this->assertSame(self::patients(903, 903)[0], $first['alerts'][0]['person']['id']);
        $this->assertSame(self::patients(901, 901)[0], $second['alerts'][0]['person']['id']);
    }

    public function test_administrators_are_told_at_most_once_an_hour_without_a_name(): void
    {
        $administrators = [Actors::administrator(), Actors::administrator()];
        Actors::support();
        $this->flag();
        $this->assertSame([], $this->sender->notices);

        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->flag();
        $expected = array_map(fn (SignedIn $one) => ['sms', Actors::phone($one->id), 'security_alert'], $administrators);
        $this->assertSame($expected, $this->takeNotices());
        $this->assertStringNotContainsString('طبيب المثال', AccountNotices::text('security_alert', 'staff'));

        $this->flag();
        $this->opened(self::OTHER, self::patients(1, 31), 30);
        $this->flag();
        $this->assertCount(2, $this->alerts());
        $this->assertSame([], $this->takeNotices()); // The second one waits until the hour is over, and is not forgotten.

        $this->owner()->update("update audit_progress set told_at = told_at - interval '1 hour' where task = 'flag'");
        $this->flag();
        $this->assertSame($expected, $this->takeNotices());
        $this->owner()->update("update audit_progress set told_at = told_at - interval '1 day' where task = 'flag'");
        $this->owner()->statement('alter table security_alerts disable trigger user');
        $this->owner()->update("update security_alerts set raised_at = now() - interval '2 days'");
        $this->owner()->statement('alter table security_alerts enable trigger user');
        $this->flag();
        $this->assertSame([], $this->takeNotices()); // Told already.
    }

    /** The alert stays, the run fails for all to see, and the next one tells. */
    public function test_a_notice_that_could_not_be_sent_is_sent_by_the_next_run(): void
    {
        Actors::administrator();
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        config(['queue.default' => 'redis']);
        $port = config('database.redis.default.port');
        config(['database.redis.default.port' => 1, 'database.redis.default.max_retries' => 0]);
        $this->freshRedis();

        try {
            $this->artisan('audit:flag')->run();
            $this->fail('The queue was down.');
        } catch (\RedisException) {
            $this->assertCount(1, $this->alerts());
        } finally {
            config(['database.redis.default.port' => $port, 'queue.default' => 'sync']);
            $this->freshRedis();
        }

        $this->flag();
        $this->assertCount(1, $this->sender->notices);
        $this->assertCount(1, $this->alerts());
    }

    /** A run that fails in the middle has neither moved on nor left half an alert. */
    public function test_a_failed_run_loses_nothing(): void
    {
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->owner()->unprepared("create function app.break_it() returns trigger language plpgsql as 'begin raise exception ''broken''; end'; create trigger break_it before insert on app.security_alerts for each row execute function app.break_it()");

        try {
            $this->assertThrows(fn () => $this->artisan('audit:flag')->run(), QueryException::class);
        } finally {
            $this->owner()->unprepared('drop trigger break_it on app.security_alerts; drop function app.break_it()');
        }

        $this->flag();
        $this->assertSame([[self::PERSON, 'many_patients', 31]], $this->alerts());
        $this->assertLessThan(5, DB::selectOne('select * from app.audit_ages()')->flag_seconds);
    }

    public function test_a_second_run_at_the_same_time_leaves_quietly(): void
    {
        $this->opened(self::PERSON, self::patients(1, 31), 60);
        $this->owner()->select("select pg_advisory_lock(hashtextextended('audit:flag', 0))");
        $this->flag();
        $this->assertSame([], $this->alerts());

        DB::purge('pgsql_owner');
        $this->flag();
        $this->assertCount(1, $this->alerts());
    }

    private function flag(): void
    {
        $this->artisan('audit:flag')->assertSuccessful();
    }

    /** As it is now, if $changedAt does not say how it was read. */
    private function markSeen(SignedIn $who, string $id, ?string $changedAt = null): TestResponse
    {
        $changedAt ??= CarbonImmutable::parse($this->owner()->table('security_alerts')->where('id', $id)->value('changed_at'))->format('Y-m-d\TH:i:s.u\Z');

        return $this->as($who)->postJson(self::URL."/$id/seen", ['changed_at' => $changedAt]);
    }

    private function freshRedis(): void
    {
        $this->app->forgetInstance('redis');
        $this->app->forgetInstance('queue');
        Redis::clearResolvedInstances();
    }

    /** @return list<array{string, string, int}> the oldest first */
    private function alerts(): array
    {
        return $this->owner()->table('security_alerts')->orderBy('id')->get()->map(fn ($alert) => [$alert->actor_user_id, $alert->kind, $alert->count])->all();
    }

    private function allergies(SignedIn $patient): string
    {
        return "/api/v1/organization/patients/{$this->patientId($patient)}/allergies";
    }
}
