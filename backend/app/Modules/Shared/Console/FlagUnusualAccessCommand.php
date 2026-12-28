<?php

namespace App\Modules\Shared\Console;

use App\Modules\Accounts\AccountNotices;
use App\Modules\Accounts\User;
use App\Modules\Shared\AuditDatabase;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * Raises an alert for whoever opens the records of too many patients, or is refused too often, in an hour. The database does the
 * work and gives no names or patients here. A notice that cannot be handed to the queue fails the run, and the next one tries again.
 */
final class FlagUnusualAccessCommand extends Command
{
    protected $signature = 'audit:flag';

    protected $description = 'Look for unusual access to records and tell the administrators';

    public function handle(): int
    {
        $worked = AuditDatabase::alone('flag', function (Connection $database) {
            $size = config('medova.audit.batch');

            do {
                try {
                    $entries = $database->scalar('select app.flag_unusual_access(?, ?, ?)', [config('medova.audit.patients_per_hour'), config('medova.audit.refusals_per_hour'), $size]);
                } catch (QueryException $e) {
                    // Took too long, and nothing of it was saved. Fewer at a time, rather than never getting past them.
                    $size > 1 && $e->getCode() === '57014' ? $size = intdiv($size, 2) : throw $e;
                    $entries = $size;
                }
            } while ($entries === $size);

            $administrators = $database->select('select * from app.administrators_to_tell() as id');

            if ($administrators !== []) {
                User::staff(array_column($administrators, 'id'))->each(fn (User $person) => AccountNotices::now($person, 'security_alert'));
                $database->select('select app.administrators_were_told()');
            }
        });
        $worked || $this->info('Another run is at work.');

        return self::SUCCESS;
    }
}
