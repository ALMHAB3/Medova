<?php

namespace App\Modules\Shared\Console;

use App\Modules\Shared\AuditArchive;
use App\Modules\Shared\AuditArchiveError;
use App\Modules\Shared\AuditDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * Copies new entries of the audit into the archive. The database plans a file, then it is written while no transaction is open,
 * and only when it is safely there does the position move. Stopped anywhere, the next run carries out the same plan again.
 */
final class ExportAuditCommand extends Command
{
    protected $signature = 'audit:export';

    protected $description = 'Copy new audit entries, encrypted, into the archive';

    public function handle(): int
    {
        try {
            $archive = new AuditArchive;
            $archive->prepare();
            $worked = AuditDatabase::alone('export', function (Connection $database) use ($archive) {
                while (($plan = $this->plan($database, $archive))->planned_at !== null) {
                    $entries = array_column($database->select('select * from app.audit_entries(?, ?, ?, ?) as entry', [
                        $plan->transaction_id, $plan->entry_id, $plan->planned_transaction_id, $plan->planned_entry_id,
                    ]), 'entry');
                    $hash = $archive->write($plan, $entries);
                    $database->select('select app.confirm_audit_export(?, ?)', [$plan->number + 1, $hash]);
                    $this->info(count($entries).' entries exported.');
                }
            });
        } catch (AuditArchiveError $e) {
            $this->error($e->getMessage());
            Log::error('Audit not exported', ['cause' => $e->getMessage()]);

            return self::FAILURE;
        }
        $worked || $this->info('Another export is at work.');

        return self::SUCCESS;
    }

    private function plan(Connection $database, AuditArchive $archive): object
    {
        $plan = $database->selectOne('select * from app.plan_audit_export(?)', [config('medova.audit.batch')]);
        $archive->ensureItEndsAt($plan);

        return $plan;
    }
}
