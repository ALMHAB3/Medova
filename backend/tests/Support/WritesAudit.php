<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Entries of another time, which only the owner can write and only without the triggers. Use together with CommitsData. */
trait WritesAudit
{
    /**
     * One entry of this person at the record of each patient, all of them so many seconds ago. The patients need not exist.
     *
     * @param  list<string>  $patients
     * @param  array<string, mixed>  $change
     */
    protected function opened(string $person, array $patients, float $secondsAgo = 0, array $change = [], ?Connection $db = null): void
    {
        $this->unprotected(function (Connection $db) use ($person, $patients, $secondsAgo, $change) {
            $at = $db->scalar('select now() - make_interval(secs => ?)', [$secondsAgo]);
            $db->table('audit_logs')->insert(array_map(fn (string $patient) => $change + [
                'id' => DB::raw('uuidv7()'), 'transaction_id' => DB::raw('pg_current_xact_id()'), 'occurred_at' => $at, 'actor_user_id' => $person, 'actor_name' => 'طبيب المثال',
                'action' => 'allergies_read', 'outcome' => 'allowed', 'subject_type' => 'patient', 'subject_id' => $patient,
                'patient_id' => ($change['outcome'] ?? null) === 'denied' ? null : $patient, 'request_id' => DB::raw('uuidv7()'),
            ], $patients));
        }, $db);
    }

    /** What someone could do who holds the owner's role: triggers and row security of the audit are off in this one transaction. */
    protected function unprotected(Closure $work, ?Connection $db = null): void
    {
        ($db ?? $this->owner())->transaction(function (Connection $db) use ($work) {
            $db->unprepared('alter table audit_logs disable trigger user; alter table audit_logs no force row level security');
            $work($db);
            $db->unprepared('alter table audit_logs enable trigger user; alter table audit_logs force row level security');
        });
    }

    /** A second connection of the application or the owner, in a transaction that the caller ends. */
    protected function another(string $connection): Connection
    {
        config(["database.connections.{$connection}_other" => config("database.connections.$connection")]);
        $this->beforeApplicationDestroyed(fn () => DB::purge("{$connection}_other"));
        $other = DB::connection("{$connection}_other");
        $other->beginTransaction();

        return $other;
    }

    /** @return list<string> ids of nobody, the same for the same numbers */
    protected static function patients(int $from, int $to): array
    {
        return array_map(fn (int $i) => sprintf('01900000-0000-7000-8000-%012d', $i), range($from, $to));
    }
}
