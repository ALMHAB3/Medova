<?php

namespace App\Modules\Shared\Console;

use App\Modules\Shared\AuditArchive;
use App\Modules\Shared\AuditArchiveError;
use App\Modules\Shared\AuditDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * Reads the whole archive: that no file is missing, changed or out of place, that each can be decrypted, that it has the same
 * entries as the database now, and that both end at the same place. Reports every fault that it finds.
 */
final class VerifyAuditCommand extends Command
{
    protected $signature = 'audit:verify';

    protected $description = 'Check the archive of the audit against itself and the database';

    /** @var list<string> */
    private array $faults = [];

    public function handle(): int
    {
        $this->faults = [];

        try {
            $archive = new AuditArchive;
            // Together with an export, the end of the archive would not stand still.
            if (! AuditDatabase::alone('export', fn (Connection $database) => $this->verify($database, $archive))) {
                $this->faults[] = 'An export is at work. Try again.';
            }
        } catch (AuditArchiveError $e) {
            $this->faults[] = $e->getMessage();
        }
        foreach ($this->faults as $fault) {
            $this->error($fault);
        }
        if ($this->faults !== []) {
            Log::error('Audit archive not verified', ['faults' => count($this->faults), 'first' => $this->faults[0]]);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function verify(Connection $database, AuditArchive $archive): void
    {
        $progress = $database->selectOne('select * from app.audit_export_progress()');
        $files = $archive->files();
        [$previous, $position, $entries] = [null, ['0', '00000000-0000-0000-0000-000000000000'], 0];

        for ($number = 1; $number <= $progress->number; $number++) {
            $name = sprintf('File %010d', $number);

            if (! isset($files[$number])) {
                $this->faults[] = "$name is missing.";
                $previous = false;

                continue;
            }
            try {
                [$manifest, $archived] = $archive->read($files[$number]);
            } catch (AuditArchiveError $e) {
                $this->faults[] = $e->getMessage();
                $previous = false;

                continue;
            }
            // After a fault the next file has nothing to be compared with, and is not one more.
            if ($previous !== false && ($manifest['previous'] !== $previous || $manifest['after'] !== $position)) {
                $this->faults[] = "$name does not follow the one before it.";
            }
            if (! $this->isAsInDatabase($database, $manifest, $archived)) {
                $this->faults[] = "$name does not have the same entries as the database.";
            }
            [$previous, $position] = [hash_file('sha256', AuditArchive::manifestOf($files[$number])), $manifest['through']];
            $entries += count($archived);
        }
        if ($previous !== false) {
            $archive->ensureItEndsAt($progress);
        }
        $this->info("{$progress->number} files with $entries entries.");
    }

    /**
     * Compares what the archive has: columns that a later migration added are not in an older file.
     *
     * @param  array<string, mixed>  $manifest
     * @param  list<string>  $archived
     */
    private function isAsInDatabase(Connection $database, array $manifest, array $archived): bool
    {
        $now = $database->select('select * from app.audit_entries(?, ?, ?, ?) as entry', [...$manifest['after'], ...$manifest['through']]);

        if (count($now) !== count($archived)) {
            return false;
        }
        foreach ($archived as $i => $line) {
            $entry = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            if (array_intersect_key(json_decode($now[$i]->entry, true, flags: JSON_THROW_ON_ERROR), $entry) !== $entry) {
                return false;
            }
        }

        return true;
    }
}
