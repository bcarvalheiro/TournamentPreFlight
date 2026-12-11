<?php

namespace App\Console\Commands;

use App\Actions\SyncEvents;
use Illuminate\Console\Command;

/**
 * Runs the sync (M10). Scheduled nightly in routes/console.php; `--dry-run`
 * does the whole run and undoes it, to see what would change.
 */
class SyncEventsCommand extends Command
{
    protected $signature = 'events:sync {--dry-run : Show what would change, write nothing}';

    protected $description = 'Bring events and shops in line with the event source';

    public function handle(SyncEvents $sync): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $report = $sync->handle(dryRun: $dryRun);

        if ($report->abortedBecause !== null) {
            $this->error("Aborted: {$report->abortedBecause}");

            return self::FAILURE;
        }

        $this->table(
            ['Created', 'Updated', 'Unchanged', 'Flagged'],
            [[$report->created, $report->updated, $report->unchanged, $report->flagged]],
        );

        if ($dryRun) {
            $this->info('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }
}
