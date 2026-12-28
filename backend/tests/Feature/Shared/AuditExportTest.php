<?php

namespace Tests\Feature\Shared;

use App\Modules\Shared\Actor;
use App\Modules\Shared\Audit;
use App\Modules\Shared\AuditArchive;
use App\Modules\Shared\AuditArchiveError;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Actors;
use Tests\Support\CommitsData;
use Tests\Support\OpensRecords;
use Tests\Support\RunsInParallel;
use Tests\Support\WritesAudit;
use Tests\TestCase;

class AuditExportTest extends TestCase
{
    use CommitsData, OpensRecords, RunsInParallel, WritesAudit;

    private const USER = '01900000-0000-7000-8000-00000000000a';

    private string $archive;

    protected function setUp(): void
    {
        parent::setUp();
        $parent = sys_get_temp_dir().'/audit-'.Str::random(12);
        $this->archive = "$parent/archive";
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($parent));
        config(['logging.default' => 'single', 'logging.channels.single.path' => "$parent/log"]);
        config(['medova.audit.archive_path' => $this->archive, 'medova.audit.archive_key' => self::key(), 'medova.audit.previous_archive_keys' => [], 'medova.audit.batch' => 3]);
    }

    public function test_every_entry_is_exported_once_in_batches_with_all_its_columns(): void
    {
        $this->write(7);
        [$doctor, $patient] = [Actors::doctor(), Actors::patient()];
        $this->consent($doctor, $patient);
        $id = $this->patientId($patient);
        Actor::run($doctor->id, $doctor->organization, fn () => Audit::allowed('allergies_read', null, 'patient', $id));

        $this->export();

        $this->assertExported();
        $entry = collect($this->exported())->firstWhere('action', 'allergies_read');
        $this->assertSame(['موظف الاختبار', 'مؤسسة الاختبار', $id, $doctor->id], [$entry['actor_name'], $entry['organization_name'], $entry['patient_id'], $entry['actor_user_id']]);
        $this->assertSame([3, 3, 2], array_column($this->manifests(), 'entries'));

        $this->export(); // Nothing new, so no new file.
        $this->assertCount(3, $this->manifests());
        $this->write(1);
        $this->export();
        $this->assertExported();
        $this->assertCount(4, $this->manifests());
        $this->verify();
    }

    public function test_exported_file_is_encrypted_and_has_a_checksum(): void
    {
        Actor::run(self::USER, null, fn () => Audit::allowed('secret_action', self::patients(1, 1)[0]));

        $this->export();

        [$manifest] = $this->manifests();
        [$file] = $this->files();
        $bytes = file_get_contents($file);
        $this->assertSame(hash('sha256', $bytes), $manifest['sha256']);
        $this->assertNull($manifest['previous']);
        foreach ([$bytes, @gzdecode($bytes) ?: '', basename($file), json_encode($manifest)] as $public) {
            foreach (['secret_action', self::USER, self::patients(1, 1)[0]] as $private) {
                $this->assertStringNotContainsString($private, $public);
            }
        }
        $this->assertMatchesRegularExpression('/^0000000001_\d+-\d+_\d{8}T\d{6}Z\.jsonl\.gz\.enc$/D', basename($file));
        $this->assertSame([0700, 0600, 0600], array_map(fn (string $path) => fileperms($path) & 0777, [$this->archive, $file, ...glob("$this->archive/*.json")]));
        $this->assertSame([], array_filter(File::files($this->archive, true), fn ($file) => str_ends_with($file, '.tmp')));
    }

    #[TestWith(['confirming'])]
    #[TestWith(['writing the file'])]
    #[TestWith(['writing the manifest'])]
    #[TestWith(['writing under another name first'])]
    public function test_export_resumes_without_gap_or_duplicate_after_a_failed_run(string $when): void
    {
        $this->write(2);
        $this->export();
        $this->write(1);
        $confirm = 'execute on function confirm_audit_export(bigint, text)';
        $this->owner()->statement("revoke $confirm from medova_audit");

        try {
            $this->assertThrows(fn () => $this->artisan('audit:export')->run(), QueryException::class);
        } finally {
            $this->owner()->statement("grant $confirm to medova_audit");
        }
        $left = $this->files()[1];
        $manifest = AuditArchive::manifestOf($left);
        $this->assertFileExists($manifest);
        $this->assertExported(2, files: 1); // The third is in a file that does not count yet.
        $this->verify();

        $blocked = ['confirming' => null, 'writing the file' => $left, 'writing the manifest' => $manifest, 'writing under another name first' => dirname($left).'/.'.basename($left).'.tmp'][$when];
        if ($blocked !== null) {
            @unlink($blocked);
            mkdir($blocked);
            touch("$blocked/x");
            $this->artisan('audit:export')->assertFailed();
            unlink("$blocked/x");
            rmdir($blocked);
        }
        $this->write(1); // Does not move into the batch that was planned.
        $this->export();

        $this->assertExported(4, files: 3);
        $this->assertSame($left, $this->files()[1]);
        $this->verify();
    }

    public function test_entry_of_a_transaction_held_open_during_an_export_is_in_a_later_one(): void
    {
        $this->write(1);
        $slow = $this->another('pgsql');
        $slow->insert("insert into audit_logs (action, outcome, request_id) values ('slow_entry', 'allowed', uuidv7())");
        $this->write(2); // Later, but saved first.

        $this->export();
        $this->assertExported(1, files: 1);
        $this->assertGreaterThanOrEqual(0, $this->ages()->export_seconds);
        $slow->commit();
        $this->export();

        $this->assertExported(4, files: 2);
        $this->assertSame(1, collect($this->exported())->where('action', 'slow_entry')->count());
        $this->verify();
    }

    /** A run that finds nothing to do is no sign of health while entries wait behind a transaction that does not end. */
    public function test_the_age_counts_from_the_oldest_entry_that_waits(): void
    {
        $this->assertNull($this->ages()->export_seconds); // Never exported.
        $this->export();
        $this->assertLessThan(5, $this->ages()->export_seconds);
        $slow = $this->another('pgsql_owner');
        $slow->select('select pg_current_xact_id()');
        $this->opened(self::USER, self::patients(1, 1), 7200);
        $this->export();
        $this->assertEqualsWithDelta(7200, $this->ages()->export_seconds, 5);
        $slow->rollBack();
        $this->export();
        $this->assertLessThan(5, $this->ages()->export_seconds);
        $this->owner()->update("update audit_progress set done_at = now() - interval '1 day' where task = 'export'");
        $this->assertEqualsWithDelta(86400, $this->ages()->export_seconds, 5);
    }

    public function test_of_two_exports_at_once_one_works_and_the_other_leaves_quietly(): void
    {
        $this->write(1);
        $this->owner()->select("select pg_advisory_lock(hashtextextended('audit:export', 0))");

        $this->artisan('audit:export')->assertSuccessful();
        $this->assertSame([], $this->files());
        $this->artisan('audit:verify')->assertFailed(); // It must not say that all is well without a look.
        DB::purge('pgsql_owner'); // As when the process of the other one is killed.

        $this->write(11);
        $codes = $this->parallel(array_fill(0, 4, fn () => $this->artisan('audit:export')->run()));
        $this->assertSame([0, 0, 0, 0], $codes);
        $this->export();
        $this->assertExported(12, files: 4);
        $this->verify();
    }

    /** @return array<string, array{callable(self): mixed}> */
    public static function badKeys(): array
    {
        return [
            'none' => [fn () => null],
            'empty' => [fn () => ''],
            'the key of the application' => [fn () => config('app.key')],
            'the key of the application without its prefix' => [fn () => substr(config('app.key'), 7)],
            'an earlier key of the application' => [function () {
                config(['app.previous_keys' => [$key = self::key()]]);

                return $key;
            }],
            'too short' => [fn () => 'base64:'.base64_encode(random_bytes(16))],
            'not base64' => [fn () => str_repeat('?', 32)],
        ];
    }

    #[DataProvider('badKeys')]
    public function test_without_a_good_key_of_its_own_nothing_runs(callable $key): void
    {
        $this->write(1);
        config(['medova.audit.archive_key' => $key()]);

        $this->artisan('audit:export')->assertFailed();

        $this->assertStringContainsString('Audit not exported', $this->logged());
        $this->assertDirectoryDoesNotExist($this->archive);
        $this->artisan('audit:verify')->assertFailed();
        $this->assertNull($this->ages()->export_seconds);
    }

    public function test_the_archive_is_never_inside_the_application(): void
    {
        $this->write(1);
        symlink(storage_path('app/private'), dirname($this->archive).'-link');

        try {
            foreach ([null, '', 'relative/archive', storage_path('app/audit'), public_path('audit'), base_path(), dirname($this->archive).'-link/audit'] as $path) {
                config(['medova.audit.archive_path' => $path]);
                $this->artisan('audit:export')->assertFailed();
            }
        } finally {
            unlink(dirname($this->archive).'-link');
            @rmdir(storage_path('app/private/audit'));
        }
        $this->assertDirectoryDoesNotExist(storage_path('app/audit'));
        $this->assertDirectoryDoesNotExist(public_path('audit'));
    }

    public function test_after_a_new_key_the_older_files_can_still_be_read(): void
    {
        $this->write(1);
        $this->export();
        $old = config('medova.audit.archive_key');
        config(['medova.audit.archive_key' => self::key()]);
        $this->write(1);
        $this->export();

        $this->assertCount(2, array_unique(array_column($this->manifests(), 'key')));
        $this->artisan('audit:verify')->expectsOutputToContain('0000000001')->assertFailed(); // The old key is missing.
        config(['medova.audit.previous_archive_keys' => [$old]]);
        $this->verify();
        $this->assertExported(2);
    }

    /** @return array<string, array{callable(self, list<string>): mixed, string}> */
    public static function damage(): array
    {
        $edit = function (string $file, callable $change): void {
            file_put_contents($file, $change(file_get_contents($file)));
        };
        $rewrite = fn (string $file, array $change) => $edit($file, fn (string $json) => json_encode($change + json_decode($json, true)));

        return [
            'a changed byte' => [fn (self $t, array $f) => $edit($f[1], fn (string $bytes) => substr($bytes, 0, -1).chr(ord($bytes[-1]) ^ 1)), '0000000002'],
            'a changed byte and its checksum' => [function (self $t, array $f) use ($edit, $rewrite) {
                $edit($f[1], fn (string $bytes) => substr($bytes, 0, -1).chr(ord($bytes[-1]) ^ 1));
                $rewrite(AuditArchive::manifestOf($f[1]), ['sha256' => hash_file('sha256', $f[1])]);
            }, '0000000002'],
            'a file that is gone' => [fn (self $t, array $f) => unlink($f[1]), '0000000002'],
            'a manifest that is gone' => [fn (self $t, array $f) => unlink(AuditArchive::manifestOf($f[1])), '0000000002'],
            'both gone' => [fn (self $t, array $f) => [unlink($f[1]), unlink(AuditArchive::manifestOf($f[1]))], '0000000002'],
            'the last one gone' => [fn (self $t, array $f) => [unlink($f[2]), unlink(AuditArchive::manifestOf($f[2]))], '0000000003'],
            'another count' => [fn (self $t, array $f) => $rewrite(AuditArchive::manifestOf($f[1]), ['entries' => 2]), '0000000002'],
            'another manifest that says the same' => [fn (self $t, array $f) => $edit(AuditArchive::manifestOf($f[1]), fn (string $json) => "$json "), '0000000003'],
            'another manifest at the end' => [fn (self $t, array $f) => $edit(AuditArchive::manifestOf($f[2]), fn (string $json) => "$json "), '0000000003'],
            'an older file as a newer one' => [function (self $t, array $f) {
                [$old, $new] = [explode("\n", file_get_contents($f[0]), 2), json_decode(file_get_contents(AuditArchive::manifestOf($f[1])), true)];
                $t->forge($f[1], $new, $old[1]);
            }, '0000000002_.* was changed'],
            'a file cut off at a good place' => [function (self $t, array $f) {
                [$entries, $manifest] = [(new AuditArchive)->read($f[1])[1], json_decode(file_get_contents(AuditArchive::manifestOf($f[1])), true)];
                [$state, $nonce] = sodium_crypto_secretstream_xchacha20poly1305_init_push(base64_decode(substr(config('medova.audit.archive_key'), 7)));
                $header = json_encode(array_diff_key($manifest, ['sha256' => 0]));
                $t->forge($f[1], $manifest, $nonce.sodium_crypto_secretstream_xchacha20poly1305_push($state, gzencode(implode("\n", $entries)), $header));
            }, '0000000002_.* was changed'],
            'a header whose key is no text' => [fn (self $t, array $f) => $t->forge($f[1], ['key' => ['x']] + json_decode(file_get_contents(AuditArchive::manifestOf($f[1])), true), 'x'), '0000000002'],
            'a header whose number is no number' => [fn (self $t, array $f) => $t->forge($f[1], ['number' => ['x']] + json_decode(file_get_contents(AuditArchive::manifestOf($f[1])), true), 'x'), '0000000002'],
            'a header that is no object' => [fn (self $t, array $f) => $t->forge($f[1], ['x'], 'x'), '0000000002'],
            'two files with one number' => [fn (self $t, array $f) => copy($f[1], str_replace('0000000002_', '0000000002_1', $f[1])), '0000000002'],
            'an empty manifest' => [fn (self $t, array $f) => file_put_contents(AuditArchive::manifestOf($f[1]), ''), '0000000002'],
            'files from later than the database' => [fn (self $t, array $f) => $t->owner()->table('audit_progress')->update(['number' => 1, 'manifest_hash' => hash_file('sha256', AuditArchive::manifestOf($f[0]))]), '0000000002'],
            'an entry changed in the database' => [fn (self $t) => $t->withoutTriggers("update audit_logs set action = 'another_action' where id = (select max(id::text)::uuid from audit_logs)"), '0000000003'],
            'an entry removed from the database' => [fn (self $t) => $t->withoutTriggers('delete from audit_logs where id = (select max(id::text)::uuid from audit_logs)'), '0000000003'],
            'an entry added to the past' => [fn (self $t) => $t->withoutTriggers("insert into audit_logs (id, transaction_id, occurred_at, action, outcome, request_id)
                select uuidv7(), min(transaction_id::text::bigint)::text::xid8, now(), 'probe_action', 'allowed', uuidv7() from audit_logs"), '0000000002'], // After the first entry of its transaction.
        ];
    }

    #[DataProvider('damage')]
    public function test_a_missing_or_changed_file_or_entry_is_found(callable $damage, string $number): void
    {
        config(['medova.audit.batch' => 1]);
        $this->write(3);
        $this->export();
        $this->verify();

        $damage($this, $this->files());

        $this->assertSame(1, Artisan::call('audit:verify'));
        $this->assertMatchesRegularExpression("/$number/", Artisan::output());
    }

    public function test_two_files_with_one_number_stop_the_export(): void
    {
        $this->write(1);
        $this->export();
        copy($this->files()[0], str_replace('0000000001_', '0000000001_1', $this->files()[0]));
        $this->write(1);

        $this->artisan('audit:export')->assertFailed();
        $this->assertCount(2, $this->files());
    }

    /** What the archive holds is compared with what was to be written before anything is confirmed. */
    public function test_a_file_is_read_back(): void
    {
        $this->write(2);
        $plan = DB::connection('pgsql_audit')->selectOne('select * from app.plan_audit_export(3)');
        $archive = new AuditArchive;
        $archive->prepare();

        $this->assertThrows(fn () => $archive->write($plan, ['{}']), AuditArchiveError::class);
        $this->assertThrows(fn () => $archive->write($plan, ["{}\n{}"]), AuditArchiveError::class);
        $this->assertSame(64, strlen($archive->write($plan, ['{}', '{}'])));
    }

    public function test_only_the_file_that_was_planned_can_be_confirmed(): void
    {
        $confirm = function (int $number): string {
            try {
                DB::connection('pgsql_audit')->select('select app.confirm_audit_export(?, ?)', [$number, str_repeat('a', 64)]);

                return 'confirmed';
            } catch (QueryException $e) {
                return $e->getCode();
            }
        };
        $this->write(1);
        $this->export();

        $this->assertSame(['55000', '55000'], [$confirm(1), $confirm(2)]); // Nothing is planned.
        $this->write(1);
        DB::connection('pgsql_audit')->select('select app.plan_audit_export(3)');
        $this->assertSame(['55000', '55000', 'confirmed', '55000'], [$confirm(1), $confirm(3), $confirm(2), $confirm(2)]);
    }

    /** A copy for a drill or an auditor may be read-only, or belong to a group. Only the export needs a private place, and makes it. */
    public function test_verify_changes_nothing_and_the_export_refuses_an_open_directory(): void
    {
        $this->write(1);
        $this->export();

        foreach ([0555, 0755, 0750, 0701] as $mode) {
            chmod($this->archive, $mode);
            touch($this->archive, 1_000_000);
            $this->verify();
            $this->write(1);
            $mode === 0555 || $this->artisan('audit:export')->assertFailed();
            clearstatcache();
            $this->assertSame([$mode, 1_000_000], [fileperms($this->archive) & 0777, filemtime($this->archive)]);
        }
        chmod($this->archive, 0700);
        $this->export();
        $this->verify();
        File::deleteDirectory($this->archive);
        $this->artisan('audit:verify')->assertFailed();
        $this->assertDirectoryDoesNotExist($this->archive);
    }

    /** Two files that change places are each whole, so only what they say about themselves can tell. */
    public function test_files_that_changed_places_are_found(): void
    {
        config(['medova.audit.batch' => 1]);
        $this->write(2);
        $this->export();
        [$a, $b] = $this->files();
        rename($a, "$a.x");
        rename($b, $a);
        rename("$a.x", $b);
        foreach ([$a, $b] as $file) {
            $manifest = AuditArchive::manifestOf($file);
            file_put_contents($manifest, json_encode(['sha256' => hash_file('sha256', $file)] + json_decode(file_get_contents($manifest), true)));
        }

        $this->artisan('audit:verify')->expectsOutputToContain('0000000001')->assertFailed();
    }

    /** After the database was restored from an older backup, the archive has what the database has lost: it is never overwritten. */
    public function test_an_archive_that_does_not_fit_the_database_is_left_alone(): void
    {
        config(['medova.audit.batch' => 1]);
        $this->write(3);
        $this->export();
        $before = $this->contents();
        $state = (array) $this->owner()->table('audit_progress')->where('task', 'export')->first();
        [$first] = $this->manifests();
        $this->write(1);

        $restored = ['number' => 1, 'transaction_id' => $first['through'][0], 'entry_id' => $first['through'][1], 'manifest_hash' => hash_file('sha256', AuditArchive::manifestOf($this->files()[0]))];
        foreach ([$restored, ['number' => 0, 'transaction_id' => '0', 'manifest_hash' => null], ['number' => 5] + $state, ['manifest_hash' => str_repeat('0', 64)] + $state] as $change) {
            $this->owner()->table('audit_progress')->where('task', 'export')->update($change);
            $this->artisan('audit:export')->assertFailed();
            $this->assertSame($before, $this->contents());
        }
    }

    /** The counter of transactions starts again in a database that was loaded from a dump: new entries would be behind the position. */
    public function test_a_position_ahead_of_the_database_is_an_error(): void
    {
        $this->write(1);
        $this->export();
        $this->owner()->update("update audit_progress set transaction_id = '9000000000000' where task = 'export'");

        $this->assertThrows(fn () => $this->artisan('audit:export')->run(), QueryException::class);
    }

    public function test_the_application_cannot_name_the_transaction_of_an_entry(): void
    {
        Actor::run(self::USER, null, fn () => DB::table('audit_logs')->insert(['action' => 'probe_action', 'outcome' => 'allowed', 'request_id' => self::USER, 'transaction_id' => '1']));

        $this->assertGreaterThan(1, (int) $this->owner()->table('audit_logs')->sole()->transaction_id);
    }

    public function test_the_commands_are_scheduled_and_a_failure_is_logged(): void
    {
        $events = collect($this->app->make(Schedule::class)->events());

        foreach (['audit:export' => '*/15 * * * *', 'audit:flag' => '*/5 * * * *', 'audit:verify' => '0 0 * * 0'] as $command => $expression) {
            $event = $events->sole(fn ($event) => str_contains((string) $event->command, $command));
            $this->assertSame([$expression, true, true], [$event->expression, $event->withoutOverlapping, $event->onOneServer]);
            $this->assertLessThanOrEqual(60, $event->expiresAt);

            $event->finish($this->app, 0);
            $this->assertStringNotContainsString($command, $this->logged());
            $event->finish($this->app, 1);
            $this->assertStringContainsString("Scheduled command failed {\"command\":\"$command\"}", $this->logged());
        }
    }

    /** A file that fits its manifest. @param  array<mixed>  $manifest */
    public function forge(string $file, array $manifest, string $rest): void
    {
        unset($manifest['sha256']);
        $bytes = json_encode($manifest)."\n$rest";
        file_put_contents($file, $bytes);
        file_put_contents(AuditArchive::manifestOf($file), json_encode($manifest + ['sha256' => hash('sha256', $bytes)]));
    }

    public function withoutTriggers(string $sql): void
    {
        $this->unprotected(fn (Connection $owner) => $this->assertSame(1, $owner->affectingStatement($sql)));
    }

    public function owner(): Connection
    {
        return DB::connection('pgsql_owner');
    }

    public function write(int $entries): void
    {
        for ($i = 0; $i < $entries; $i++) {
            Actor::run(self::USER, null, fn () => Audit::allowed('probe_action'));
        }
    }

    private function logged(): string
    {
        return (string) @file_get_contents(dirname($this->archive).'/log');
    }

    private static function key(): string
    {
        return 'base64:'.base64_encode(random_bytes(32));
    }

    private function export(): void
    {
        $this->artisan('audit:export')->assertSuccessful();
    }

    private function verify(): void
    {
        $this->artisan('audit:verify')->assertSuccessful();
    }

    private function ages(): object
    {
        return DB::selectOne('select * from app.audit_ages()'); // As the application, for the readiness check.
    }

    /** @return list<string> */
    private function files(): array
    {
        return glob("$this->archive/*.enc");
    }

    /** @return list<array<string, mixed>> */
    private function manifests(): array
    {
        return array_map(fn (string $file) => json_decode(file_get_contents($file), true), glob("$this->archive/*.json"));
    }

    /** @return array<string, string> */
    private function contents(): array
    {
        return array_map(fn (string $file) => file_get_contents($file), array_combine($all = [...$this->files(), ...glob("$this->archive/*.json")], $all));
    }

    /** @return list<array<string, mixed>> of the files that count */
    private function exported(): array
    {
        $number = $this->owner()->table('audit_progress')->where('task', 'export')->value('number');

        return array_merge(...array_map(fn (string $file) => array_map(fn (string $line) => json_decode($line, true), (new AuditArchive)->read($file)[1]), array_slice($this->files(), 0, $number)));
    }

    /** Nothing twice, nothing left out, in order. */
    private function assertExported(?int $count = null, ?int $files = null): void
    {
        $expected = $this->owner()->table('audit_logs')->orderBy('transaction_id')->orderBy('id')->pluck('id')->all();
        $exported = array_column($this->exported(), 'id');
        $this->assertSame(array_slice($expected, 0, $count ?? count($expected)), $exported);
        $files === null || $this->assertSame($files, (int) $this->owner()->table('audit_progress')->where('task', 'export')->value('number'));
    }
}
