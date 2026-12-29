<?php

namespace Tests\Feature\Records;

use App\Modules\Records\Allergy;
use App\Modules\Records\RecordAccess;
use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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
        $works = ['read' => fn (string $id) => count(Allergy::overview($id)), 'write' => fn (string $id) => $this->allergy($id, 'أسبرين')];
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

    /** Whatever happens after the record was opened, the content may have gone out: once and exactly once in the audit. */
    #[DataProvider('endings')]
    public function test_a_look_is_written_down_however_the_request_ends(int $status, string $action, Closure $handler, bool $both = false): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $second = Actors::patient();
        $this->consent($doctor, $second);
        $opened = $both ? [$id, $this->patientId($second)] : [$id];
        $this->probe(fn () => $handler(...$opened));

        $this->as($doctor)->getJson('/api/v1/_probe')->assertStatus($status);

        $this->assertSame(array_map(fn (string $id) => ['allowed', $action, $doctor->id, $id], $opened), $this->audit('%allerg%'));
        $this->assertSame(array_map(fn (string $id) => ['allowed', null, $doctor->id, $doctor->organization, $id], $opened), $this->looks());
    }

    /** @return array<string, array{int, string, Closure}> */
    public static function endings(): array
    {
        $read = fn (string $id) => Allergy::overview($id)['allergies'][0]['substance'];
        $open = fn (string $id, Closure $work, string $action = RecordAccess::ALLERGIES_READ) => RecordAccess::open($id, $action, $work);

        return [
            'success' => [200, 'allergies_read', fn (string $id) => [$open($id, fn () => $read($id))]],
            'validation error in the work' => [422, 'allergies_read', fn (string $id) => $open($id, fn () => throw ValidationException::withMessages(['x' => $read($id)]))],
            'expected error in the work' => [422, 'allergies_read', fn (string $id) => $open($id, fn () => throw new ApiError('probe', $read($id), 422), RecordAccess::ALLERGY_ADDED)],
            'fault in the work' => [500, 'allergies_read', fn (string $id) => $open($id, fn () => throw new RuntimeException($read($id)), RecordAccess::ALLERGY_ADDED)],
            'fault in the database in the work' => [500, 'allergies_read', fn (string $id) => $open($id, fn () => [$read($id), DB::select('select 1/0')])],
            'expected error afterwards' => [422, 'allergies_read', fn (string $id) => throw new ApiError('probe', $open($id, fn () => $read($id)), 422)],
            'fault afterwards, of a change' => [500, 'allergies_read', fn (string $id) => throw new RuntimeException($open($id, fn () => $read($id), RecordAccess::ALLERGY_ADDED))],
            'refusing answer afterwards' => [409, 'allergies_read', fn (string $id) => response()->json([$open($id, fn () => $read($id))], 409)],
            'failing answer afterwards' => [503, 'allergies_read', fn (string $id) => response()->json([$open($id, fn () => $read($id))], 503)],
            'error of the work that the caller answers' => [200, 'allergies_read', function (string $id) use ($open, $read) {
                try {
                    return $open($id, fn () => throw new RuntimeException($read($id)), RecordAccess::ALLERGY_ADDED);
                } catch (RuntimeException $e) {
                    return [$e->getMessage()];
                }
            }],
            'savepoint of the caller undone' => [200, 'allergies_read', function (string $id) use ($open, $read) {
                try {
                    DB::transaction(fn () => throw new RuntimeException($open($id, fn () => $read($id), RecordAccess::ALLERGY_ADDED)));
                } catch (RuntimeException $e) {
                    return [$e->getMessage()];
                }
            }],
            'expected error after two records' => [422, 'allergies_read', function (string $id, string $second) use ($open, $read) {
                $substance = $open($id, fn () => $read($id));
                $open($second, fn () => Allergy::overview($second));

                throw new ApiError('probe', $substance, 422);
            }, true],
        ];
    }

    /** The connection of a worker serves many people, one after another. */
    public function test_nothing_about_an_open_record_stays_on_the_connection(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $left = fn () => array_map(fn (string $name) => DB::scalar('select current_setting(?, true)', [$name]) ?: null, ['app.open_record', 'app.ensured_0']);
        $process = DB::scalar('select pg_backend_pid()');

        Actor::run($doctor->id, $doctor->organization, function () use ($id, $left) {
            RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => $this->assertSame(["$id:allergies", null], $left()));
            $this->assertSame([null, 'yes'], $left());
        });
        $this->assertSame([null, null], $left());
        Actor::run($doctor->id, $doctor->organization, fn () => $this->assertSame([null, null], $left()));
        // Not even if the database alone had to forget it.
        Actor::run($doctor->id, $doctor->organization, fn () => DB::select("select app.open_record(?, 'allergies')", [$id]));
        $this->assertSame([null, null], $left());

        // With the mark of the first one, this look would count as saved.
        Actor::run($doctor->id, $doctor->organization, function () use ($id) {
            try {
                RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => throw new RuntimeException);
            } catch (RuntimeException) {
                // The run itself is saved.
            }
        });
        $this->assertSame($process, DB::scalar('select pg_backend_pid()'));
        $this->assertCount(2, $this->looks());
    }

    public function test_content_does_not_go_out_if_the_look_cannot_be_written_after_the_rollback(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $this->probe(fn () => RecordAccess::open($id, RecordAccess::ALLERGY_ADDED, fn () => throw new ApiError('probe', Allergy::overview($id)['allergies'][0]['substance'], 422)));
        $this->owner()->statement("alter table audit_logs add constraint test_refusal check (action <> 'allergies_read') not valid");

        try {
            $this->as($doctor)->getJson('/api/v1/_probe')->assertStatus(500)->assertJsonPath('error.code', 'server_error')->assertDontSee('بنسلين');
        } finally {
            $this->owner()->statement('alter table audit_logs drop constraint test_refusal');
        }
    }

    /** Then nobody can ask whether the record is still open, and that is no reason to say that it is closed. */
    public function test_a_lost_connection_in_the_work_is_a_fault_and_the_look_is_kept(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $this->probe(fn () => RecordAccess::open($id, RecordAccess::ALLERGY_ADDED, function () use ($id) {
            Allergy::overview($id);
            DB::statement("set local idle_in_transaction_session_timeout = '50ms'");
            usleep(200_000);
            DB::select('select 1');
        }));
        $this->as($doctor)->getJson('/api/v1/_probe')->assertStatus(503)->assertJsonPath('error.code', 'unavailable');

        $this->assertSame([['allowed', 'allergies_read', $doctor->id, $id]], $this->audit('%allerg%'));
    }

    /** Although the caller goes on and saves. */
    public function test_a_change_refused_at_the_end_is_not_saved_by_a_caller_who_goes_on(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $this->age('consents', $consent, '23:59:59.6');

        Actor::run($doctor->id, $doctor->organization, function () use ($id) {
            try {
                RecordAccess::open($id, RecordAccess::ALLERGY_ADDED, function () use ($id) {
                    $this->allergy($id, 'أسبرين');
                    usleep(600_000);
                });
                $this->fail('The record was open.');
            } catch (ApiError $e) {
                $this->assertSame('record_closed', $e->errorCode);
            }
        });

        $this->assertSame(1, $this->owner()->table('allergies')->count());
        $this->assertSame([['denied', 'consent_expired']], array_map(fn (array $look) => array_slice($look, 0, 2), $this->looks()));
    }

    public function test_an_error_of_the_work_does_not_carry_out_what_a_closed_record_held(): void
    {
        foreach ([fn (string $m) => new ApiError('probe', $m, 422), fn (string $m) => new RuntimeException($m), fn (string $m) => ValidationException::withMessages(['x' => $m])] as $error) {
            [$doctor, $patient, $consent] = $this->patientWithPenicillin();
            $id = $this->patientId($patient);
            $this->age('consents', $consent, '23:59:59.6');
            $this->probe(fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, function () use ($id, $error) {
                $substance = Allergy::overview($id)['allergies'][0]['substance'];
                usleep(600_000);

                throw $error($substance);
            }));

            $this->as($doctor)->getJson('/api/v1/_probe')->assertStatus(404)->assertJsonPath('error.code', 'record_closed')->assertDontSee('بنسلين');
            $this->assertSame(['denied'], array_column(array_filter($this->looks(), fn (array $look) => $look[2] === $doctor->id), 0));
        }
    }

    /** Neither the empty list, which would read as "nothing is recorded", nor the entries of someone who is not in the audit. */
    public function test_a_record_that_was_not_opened_is_a_loud_error_for_staff(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $second = Actors::patient();
        $this->consent($doctor, $second);
        [$id, $consented, $stranger] = [$this->patientId($patient), $this->patientId($second), $this->patientId(Actors::patient())];
        $loud = function (Closure $work) use ($doctor) {
            try {
                Actor::run($doctor->id, $doctor->organization, $work);
                $this->fail('No error.');
            } catch (QueryException $e) {
                $this->assertSame('MR001', $e->getCode());
            }
        };

        foreach ([$id, $consented, $stranger, (string) Str::uuid7()] as $target) {
            $loud(fn () => Allergy::overview($target));
            $loud(fn () => Allergy::stateNoneKnown($target));
            // Whether another one is open makes no difference.
            if ($target !== $id) {
                $loud(fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => Allergy::overview($target)));
            }
        }
        // It is closed again afterwards, also after an error.
        $loud(function () use ($id) {
            RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => Allergy::overview($id));
            Allergy::overview($id);
        });
        $loud(function () use ($id) {
            try {
                RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => throw new RuntimeException);
            } catch (RuntimeException) {
                Allergy::overview($id);
            }
        });
        // One inside another, and then the outer one again.
        Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, function () use ($id, $consented) {
            RecordAccess::open($consented, RecordAccess::ALLERGIES_READ, fn () => $this->assertSame('not_recorded', Allergy::overview($consented)['status']));
            $this->assertSame('listed', Allergy::overview($id)['status']);
        }));
    }

    /** It would be read when the record is closed again, or when nobody acts any more. */
    public function test_work_that_returns_something_lazy_is_a_fault(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $lazy = [
            LazyCollection::make([1]), (fn () => yield 1)(), fn () => 1, Allergy::query(), DB::table('organizations'), response()->stream(fn () => print 1),
            ['a' => ['b' => collect([LazyCollection::make([1])])]],
        ];

        foreach ($lazy as $result) {
            $this->assertThrows(fn () => Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => $result)), LogicException::class);
        }
        foreach ([null, 1, 'x', ['a' => 1], collect([1]), response()->json([1])] as $result) {
            $this->assertSame($result, Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => $result)));
        }
    }

    /** A doctor who reads without pause must not keep the revocation waiting: it goes before whatever comes after it. */
    public function test_a_waiting_revocation_goes_before_later_openings(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        [, , $status] = $this->parallel([
            fn () => Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => usleep(800_000))),
            function () use ($patient, $consent) {
                usleep(250_000);
                $this->revokeNow($patient, $consent);
            },
            function () use ($doctor, $id) {
                usleep(500_000);

                return $this->read($doctor, $id)->status();
            },
        ]);

        $this->assertSame(404, $status);
    }

    /** What the work could not see before it stays unseen. */
    public function test_a_new_consent_during_the_work_does_not_make_up_for_the_old_one(): void
    {
        [$doctor, $patient, $consent] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);
        $this->age('consents', $consent, '23:59:59.5');
        $work = function () use ($doctor, $patient) {
            usleep(700_000);
            $this->ownerConsent($doctor, $patient);
        };

        $this->assertThrows(fn () => Actor::run($doctor->id, $doctor->organization, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, $work)), ApiError::class);
        $this->read($doctor, $id)->assertOk();
    }

    public function test_the_reason_is_that_of_the_latest_consent(): void
    {
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->revokeNow($patient, $first = $this->consent($doctor, $patient));
        $this->age('consents', $second = $this->consent($doctor, $patient), '24 hours');
        $this->owner()->update("update consents set granted_at = granted_at - interval '2 days', expires_at = expires_at - interval '2 days' where id = ?", [$first]);

        $this->read($doctor, $this->patientId($patient))->assertStatus(404);
        $this->owner()->update("update consents set granted_at = granted_at - interval '9 days', expires_at = expires_at - interval '9 days' where id = ?", [$second]);
        $this->read($doctor, $this->patientId($patient))->assertStatus(404);

        $this->assertSame(['consent_expired', 'consent_revoked'], array_column($this->looks(), 1));
    }

    /** The lock is only worth something if what is read after it is newer. */
    public function test_other_isolation_levels_are_refused(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        foreach (['repeatable read', 'serializable'] as $level) {
            DB::statement("set session characteristics as transaction isolation level $level");
            try {
                foreach ([[$doctor, fn () => RecordAccess::open($id, RecordAccess::ALLERGIES_READ, fn () => 1)], [$patient, fn () => $this->allergy($id, 'سلفا')]] as [$who, $work]) {
                    $this->assertSame('0A000', $this->attempt($who, $work));
                }
            } finally {
                DB::purge('pgsql');
            }
        }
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

    /**
     * Finds the route of a later module that forgot the gate. Each one in an institution is either on this list, because it
     * touches no record, or is about a patient whom its address names: then whoever has no consent is refused there, and it is
     * written down.
     */
    public function test_every_route_of_an_institution_touches_no_record_or_goes_through_the_gate(): void
    {
        $withoutRecord = [
            'GET', 'GET contracts', 'POST branches', 'PATCH branches/{branch}', 'GET staff', 'POST staff', 'PATCH staff/{membership}',
            'DELETE staff/{membership}', 'POST staff/{membership}/invitation', 'POST consent-requests', 'GET consent-requests', 'GET consent-requests/{consentRequest}',
        ];
        $patient = $this->patientId(Actors::patient());
        $organization = Actors::organization();
        $through = $faults = $listed = [];

        foreach (Route::getRoutes() as $route) {
            $name = trim($route->methods()[0].' '.preg_replace('#^api/v1/organization/?#', '', $route->uri()));
            if (! str_starts_with($route->uri(), 'api/v1/organization')) {
                str_contains($route->uri(), 'patients/') && $faults[] = $route->uri(); // Nobody else opens the record of another.

                continue;
            }
            if (in_array($name, $withoutRecord, true)) {
                $listed[] = $name;

                continue;
            }
            if (! str_contains($route->uri(), '/patients/{patient}/')) {
                $faults[] = $name;

                continue;
            }
            $check = collect(Route::gatherRouteMiddleware($route))->first(fn ($class) => is_string($class) && str_contains($class, 'RequireOrganizationRole:'));
            foreach (explode(',', explode(':', $check)[1]) as $role) {
                $before = count($this->looks());
                $path = preg_replace('/\{\w+\??\}/', (string) Str::uuid7(), str_replace('{patient}', $patient, $route->uri()));
                $this->as(Actors::{$role}($organization))->json($route->methods()[0], "/$path")->assertStatus(404)->assertJsonPath('error.code', 'record_closed');
                $this->assertSame($before + 1, count($this->looks()), $name);
                $this->assertSame(['denied', $patient], [$this->looks()[$before][0], $this->looks()[$before][4]]);
            }
            $through[] = $name;
        }

        $this->assertSame([], $faults);
        $this->assertSame([], array_diff($withoutRecord, $listed));
        $this->assertSame(['GET patients/{patient}/allergies', 'POST patients/{patient}/allergies', 'POST patients/{patient}/allergies/none-known', 'DELETE patients/{patient}/allergies/{allergy}'], $through);
    }

    public function test_a_record_has_only_the_parts_that_are_known(): void
    {
        [$doctor, $patient] = $this->patientWithPenicillin();
        $id = $this->patientId($patient);

        foreach (array_unique(RecordAccess::ACTIONS) as $part) {
            $this->assertTrue($this->attempt($doctor, fn () => DB::scalar('select app.may_open_record(?, ?)', [$id, $part])));
            $this->assertArrayHasKey("{$part}_read", RecordAccess::ACTIONS);
        }
        foreach (['basics', 'Allergies', '', null] as $part) {
            foreach (['may_open_record', 'open_record'] as $function) {
                $this->assertSame('22023', $this->attempt($doctor, fn () => DB::scalar("select app.$function(?, ?)", [$id, $part])));
            }
            // For the patient too, whose own rows need no opening.
            $this->assertSame('22023', $this->owner()->transaction(function ($owner) use ($patient, $id, $part) {
                $owner->select("select set_config('app.user_id', ?, true)", [$patient->id]);
                try {
                    return $owner->transaction(fn () => $owner->select('select app.require_record(?, ?)', [$id, $part]));
                } catch (QueryException $e) {
                    return $e->getCode();
                }
            }));
        }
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

    /** A route of a later module, which does what it likes. */
    private function probe(Closure $handler): void
    {
        Route::group(['accounts' => ['staff']], fn () => Route::middleware(['api', 'organization-role:doctor'])->get('/api/v1/_probe', $handler));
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
        Actor::run($patient->id, null, fn () => $this->allergy($id, 'بنسلين'));

        return [$doctor, $patient, $consent ? $this->consent($doctor, $patient) : null];
    }

    /** @return list<array{string, ?string, string, ?string, ?string}> outcome, reason, actor, institution, patient */
    private function looks(): array
    {
        return $this->owner()->table('audit_logs')->where('subject_type', 'patient')->orderBy('id')->get()
            ->map(fn ($e) => [$e->outcome, $e->reason, $e->actor_user_id, $e->organization_id, $e->patient_id])->all();
    }
}
