<?php

namespace App\Console\Commands;

use App\Novel;
use App\Services\SeriesTrash;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;

/**
 * Empties the Trash of series deleted more than N days ago
 * (App\Services\SeriesTrash). --days, else novarr.trash_purge_days
 * (NOVARR_TRASH_PURGE_DAYS, default 0); 0 = never, nothing is removed.
 * Daily, from the scheduler (routes/console.php), once the setting is on.
 */
class PurgeDeletedSeries extends Command
{
    protected $signature = 'novel:purge-deleted
        {--days= : Remove series deleted more than this many days ago (default NOVARR_TRASH_PURGE_DAYS; 0 = never)}
        {--dry-run : List what would be removed and remove nothing}';

    protected $description = 'Permanently remove series that have been in the Trash for more than N days (default: never)';

    public function handle(SeriesTrash $trash): int
    {
        $option = $this->option('days');
        if ($option !== null && !ctype_digit((string) $option)) {
            $this->error('--days must be a whole number of days.');

            return self::FAILURE;
        }
        $days = $option !== null ? (int) $option : (int) config('novarr.trash_purge_days', 0);
        if ($days <= 0) {
            $this->info('Deleted series stay in the Trash (0 days = never removed); nothing done.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $removed = 0;
        $failed = 0;
        $due = Novel::onlyTrashed()->where('deleted_at', '<', now()->subDays($days))
            ->orderBy('deleted_at')->orderBy('id')->get(['id', 'name', 'deleted_at']);
        foreach ($due as $novel) {
            $what = "#{$novel->id} {$novel->name} (deleted {$novel->deleted_at->format('Y-m-d')})";
            if ($dryRun) {
                $this->line("Would remove {$what}");
                continue;
            }
            // Claimed first: restored since the query, or being removed already, it is left alone.
            if (!$trash->requestPurge((int) $novel->id)) {
                $this->line("Skipped {$what}: restored, or being removed already");
                continue;
            }
            try {
                $trash->purge((int) $novel->id, 0);
                $removed++;
                $this->line("Removed {$what}");
            } catch (\Throwable $e) {
                $trash->purgeFailed((int) $novel->id);
                $failed++;
                $reason = $e instanceof LockTimeoutException ? 'it is still being downloaded' : $e->getMessage();
                Log::warning("Removing deleted series {$novel->id} failed: {$reason}");
                $this->warn("Could not remove {$what}: {$reason}");
            }
        }

        $this->info($dryRun
            ? "Would remove {$due->count()} deleted series older than {$days} days (dry run: nothing removed)."
            : "Removed {$removed} deleted series older than {$days} days.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
