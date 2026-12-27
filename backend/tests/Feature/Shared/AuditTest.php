<?php

namespace Tests\Feature\Shared;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\CommitsData;
use Tests\TestCase;

class AuditTest extends TestCase
{
    use CommitsData;

    private const USER = '01900000-0000-7000-8000-00000000000a';

    private const ORGANIZATION = '01900000-0000-7000-8000-00000000000b';

    private const PATIENT = '01900000-0000-7000-8000-00000000000c';

    private const OTHER = '01900000-0000-7000-8000-00000000000d';

    public function test_allowed_entry_is_complete(): void
    {
        $this->asActor(fn () => Audit::allowed('record_opened', self::PATIENT, 'allergy', self::OTHER));

        $entry = $this->entry();
        $this->assertSame(
            [self::USER, self::ORGANIZATION, 'record_opened', self::PATIENT, 'allergy', self::OTHER, 'allowed', null],
            [$entry->actor_user_id, $entry->organization_id, $entry->action, $entry->patient_id, $entry->subject_type, $entry->subject_id, $entry->outcome, $entry->reason],
        );
        $this->assertNull($entry->ip, 'Outside HTTP there is no address, not the 127.0.0.1 of an invented request.');
        $this->assertSame(Context::get('request_id'), $entry->request_id);
        $this->assertTrue($this->owner()->selectOne("select occurred_at between now() - interval '1 minute' and now() as ok from audit_logs")->ok);
    }

    public function test_denied_entry_survives_rollback(): void
    {
        $this->assertThrows(fn () => $this->asActor(function () {
            Audit::allowed('record_opened', self::PATIENT);
            Audit::denied('record_opened', self::PATIENT, 'no_consent');
            throw new RuntimeException('denied');
        }), RuntimeException::class, 'denied');

        $entry = $this->entry();
        $this->assertSame(
            [self::USER, self::ORGANIZATION, 'record_opened', self::PATIENT, 'denied', 'no_consent', Context::get('request_id')],
            [$entry->actor_user_id, $entry->organization_id, $entry->action, $entry->patient_id, $entry->outcome, $entry->reason, $entry->request_id],
        );
    }

    public function test_denied_entry_can_name_its_subject(): void
    {
        $this->asActor(fn () => Audit::denied('login_failed', null, 'wrong_password', 'user', self::OTHER));

        $entry = $this->entry();
        $this->assertSame(['user', self::OTHER, 'wrong_password'], [$entry->subject_type, $entry->subject_id, $entry->reason]);
    }

    public function test_denied_entry_is_written_when_the_work_succeeds(): void
    {
        $this->asActor(function () {
            Audit::denied('record_opened', self::PATIENT, 'no_consent');
            Audit::allowed('record_listed');
        });

        $this->assertEqualsCanonicalizing(['record_opened', 'record_listed'], $this->owner()->table('audit_logs')->pluck('action')->all());
        $this->assertSame(1, $this->owner()->table('audit_logs')->distinct()->count('request_id'));
    }

    public function test_denied_entry_of_a_nested_part_is_kept(): void
    {
        $this->asActor(fn () => $this->assertThrows(fn () => $this->asActor(function () {
            Audit::denied('record_opened', self::PATIENT, 'no_consent');
            throw new RuntimeException;
        }), RuntimeException::class));

        $this->assertSame('denied', $this->entry()->outcome);
    }

    public function test_denied_entries_do_not_reach_the_next_actor(): void
    {
        $this->asActor(fn () => Audit::denied('record_opened', self::PATIENT, 'no_consent'));
        Actor::run(self::OTHER, null, fn () => null);

        $this->assertSame(self::USER, $this->entry()->actor_user_id);
    }

    public function test_allowed_entry_disappears_with_failed_work(): void
    {
        $this->assertThrows(fn () => $this->asActor(function () {
            Audit::allowed('record_opened', self::PATIENT);
            throw new RuntimeException;
        }), RuntimeException::class);

        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
    }

    #[DataProvider('swallowed')]
    public function test_if_an_allowed_entry_cannot_be_written_the_work_fails(bool $swallowed): void
    {
        $this->assertThrows(fn () => $this->asActor(function () use ($swallowed) {
            Audit::allowed('record_listed');
            try {
                Audit::allowed('Not a valid action');
            } catch (QueryException $e) {
                $swallowed || throw $e;
            }
        }), QueryException::class);

        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
    }

    /** @return array<string, array{bool}> */
    public static function swallowed(): array
    {
        return ['thrown' => [false], 'swallowed by the caller' => [true]];
    }

    public function test_a_denied_entry_that_cannot_be_written_keeps_the_original_error(): void
    {
        $log = $this->logFile();

        $this->assertThrows(fn () => $this->asActor(function () {
            Audit::denied('record_opened', self::PATIENT, 'Private text 0910000001');
            Audit::denied('record_opened', self::PATIENT, 'no_consent');
            throw new RuntimeException('original');
        }), RuntimeException::class, 'original');

        $this->assertSame('no_consent', $this->entry()->reason);
        $text = file_get_contents($log);
        $this->assertSame(1, substr_count($text, 'Database error'));
        $this->assertStringContainsString('Denied audit entry not saved {"action":"record_opened","reason":"invalid"}', $text);
        $this->assertStringContainsString('23514', $text);
        $this->assertStringContainsString(Context::get('request_id'), $text);
        $this->assertStringNotContainsString('0910000001', $text);
        $this->assertStringNotContainsString(self::PATIENT, $text);
    }

    public function test_a_lost_denied_entry_is_named_in_the_log(): void
    {
        $log = $this->logFile();

        $this->asActor(fn () => Audit::denied('record_opened', 'not-a-uuid', 'no_consent'));

        $this->assertStringContainsString('Denied audit entry not saved {"action":"record_opened","reason":"no_consent"}', file_get_contents($log));
    }

    public function test_audit_outside_an_actor_is_refused(): void
    {
        $this->assertThrows(fn () => Audit::allowed('record_opened'), LogicException::class);
        $this->assertThrows(fn () => Audit::denied('record_opened', null, 'no_consent'), LogicException::class);
        $this->assertSame(0, $this->owner()->table('audit_logs')->count());
    }

    public function test_the_database_sets_who_and_when(): void
    {
        $this->asActor(fn () => DB::table('audit_logs')->insert($this->row([
            'id' => self::OTHER,
            'occurred_at' => '2001-01-01',
            'actor_user_id' => self::OTHER,
            'organization_id' => self::OTHER,
        ])));

        $entry = $this->entry();
        $this->assertSame([self::USER, self::ORGANIZATION], [$entry->actor_user_id, $entry->organization_id]);
        $this->assertNotSame(self::OTHER, $entry->id);
        $this->assertStringStartsNotWith('2001', $entry->occurred_at);
    }

    /** @param  array<string, mixed>  $change */
    #[DataProvider('invalid')]
    public function test_the_database_refuses_an_invalid_entry(array $change): void
    {
        try {
            $this->asActor(fn () => DB::table('audit_logs')->insert($this->row($change)));
            $this->fail('The entry was accepted.');
        } catch (QueryException $e) {
            $this->assertSame('23514', $e->getCode());
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalid(): array
    {
        return [
            'denied without reason' => [['outcome' => 'denied']],
            'allowed with reason' => [['reason' => 'no_consent']],
            'unknown outcome' => [['outcome' => 'maybe', 'reason' => 'no_consent']],
            'free text as reason' => [['outcome' => 'denied', 'reason' => 'The patient said no']],
            'Arabic reason' => [['outcome' => 'denied', 'reason' => 'رفض']],
            'free text as action' => [['action' => 'Opened a record']],
            'action with a second line' => [['action' => "record_opened\n"]],
            'short action' => [['action' => 'ab']],
            'long action' => [['action' => str_repeat('a', 65)]],
            'free text as subject' => [['subject_type' => 'Some person', 'subject_id' => self::OTHER]],
            'subject id without type' => [['subject_id' => self::OTHER]],
        ];
    }

    public function test_application_cannot_update_or_delete_audit(): void
    {
        $this->asActor(fn () => Audit::allowed('record_opened'));

        foreach (["update audit_logs set action = 'changed'", 'delete from audit_logs', 'truncate audit_logs'] as $sql) {
            $this->assertDenied($sql);
        }
        $this->assertSame('record_opened', $this->entry()->action);
    }

    /** The refusals above can come from the trigger or a policy, which would hide a grant too many. */
    public function test_application_may_only_insert(): void
    {
        $privileges = [];
        foreach (['INSERT', 'SELECT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            $privileges[$privilege] = DB::selectOne("select has_table_privilege('medova_app', 'app.audit_logs', ?) as p", [$privilege])->p;
        }

        $this->assertSame(['INSERT' => true, 'SELECT' => false, 'UPDATE' => false, 'DELETE' => false, 'TRUNCATE' => false], $privileges);
    }

    public function test_application_cannot_read_audit_directly(): void
    {
        $this->asActor(fn () => Audit::allowed('record_opened'));

        $this->assertDenied('select * from audit_logs');
        $this->assertDenied("insert into audit_logs (action, outcome, request_id) values ('record_opened', 'allowed', uuidv7()) returning id");
    }

    public function test_owner_update_is_blocked_by_trigger(): void
    {
        $this->asActor(fn () => Audit::allowed('record_opened'));

        foreach (["update audit_logs set action = 'changed'", 'delete from audit_logs', 'delete from audit_logs where false', 'truncate audit_logs'] as $sql) {
            try {
                $this->owner()->statement($sql);
                $this->fail("The owner ran: $sql");
            } catch (QueryException $e) {
                $this->assertStringContainsString('audit_logs is append-only', $e->getMessage());
            }
        }
        $this->assertSame('record_opened', $this->entry()->action);
    }

    public function test_row_security_is_forced_and_functions_are_not_public(): void
    {
        $table = $this->owner()->selectOne("select relrowsecurity, relforcerowsecurity from pg_class where oid = 'app.audit_logs'::regclass");
        $this->assertSame([true, true], [$table->relrowsecurity, $table->relforcerowsecurity]);

        $public = $this->owner()->select("select proname from pg_proc p, aclexplode(coalesce(proacl, acldefault('f', proowner))) a where pronamespace = 'app'::regnamespace and a.grantee = 0");
        $this->assertSame([], $public);
    }

    private function asActor(Closure $work): mixed
    {
        return Actor::run(self::USER, self::ORGANIZATION, $work);
    }

    /** @param  array<string, mixed>  $change */
    private function row(array $change = []): array
    {
        return $change + ['action' => 'record_opened', 'outcome' => 'allowed', 'request_id' => self::OTHER];
    }

    private function entry(): object
    {
        return $this->owner()->table('audit_logs')->sole();
    }

    private function assertDenied(string $sql): void
    {
        try {
            $this->asActor(fn () => DB::statement($sql));
            $this->fail("medova_app ran: $sql");
        } catch (QueryException $e) {
            $this->assertSame('42501', $e->getCode());
        }
    }

    private function logFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'log');
        $this->beforeApplicationDestroyed(fn () => unlink($file));
        config(['logging.default' => 'single', 'logging.channels.single.path' => $file]);
        Log::forgetChannel('single');

        return $file;
    }
}
