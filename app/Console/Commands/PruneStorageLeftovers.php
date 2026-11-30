<?php

namespace App\Console\Commands;

use App\Services\StorageCleanup;
use App\Support\Bytes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Remove the leftovers on the manga disk (App\Services\StorageCleanup):
 * folders of series or chapters no longer in the library at all, and
 * unfinished downloads in the scratch folder older than a day. Not
 * scheduled: run by hand or from "Clean up" on Health → Storage (queued
 * through the Commands runner). Shares MeasureStorage::LOCK, so it never
 * overlaps another clean-up or a measurement; afterwards (not on a dry run)
 * the storage is measured again so the page shows the new figures.
 */
class PruneStorageLeftovers extends Command
{
    protected $signature = 'storage:prune-leftovers
        {--dry-run : List what would be removed and remove nothing}';

    protected $description = 'Remove leftover manga folders (series or chapters no longer in the library) and unfinished downloads older than a day';

    public function handle(StorageCleanup $cleanup): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $lock = Cache::lock(MeasureStorage::LOCK, 3600);
        if (!$lock->get()) {
            $this->warn('A storage measurement or clean-up is already running; nothing done.');

            return self::SUCCESS;
        }

        try {
            $result = $cleanup->prune($dryRun, fn(string $line) => $this->line($line));
        } catch (\Throwable $e) {
            $this->error('Stopped: the database could not be read (' . $e->getMessage() . '); nothing more removed.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        switch ($result['status']) {
            case StorageCleanup::STATUS_DATABASE:
                $this->error('The database cannot be read (' . ($result['error'] ?? 'unknown error') . '); nothing done.');

                return self::FAILURE;
            case StorageCleanup::STATUS_MISSING:
                $this->error("The manga folder {$result['root']} is not there (not mounted?); nothing done.");

                return self::FAILURE;
            case StorageCleanup::STATUS_UNREADABLE:
                $this->error("The manga folder {$result['root']} cannot be read; nothing done.");

                return self::FAILURE;
        }

        $count = count($result['removed']);
        $folders = $count . ' leftover ' . Str::plural('folder', $count);
        if ($dryRun) {
            $this->info($count === 0 ? 'No leftovers: nothing would be removed.' : "Would remove {$folders}, " . Bytes::human($result['bytes']) . ' (dry run: nothing removed).');
        } else {
            $this->info($count === 0 ? 'No leftovers: nothing removed.' : "Removed {$folders}, " . Bytes::human($result['bytes']) . '.');
        }
        if ($result['skipped'] !== []) {
            $this->line(count($result['skipped']) . ' skipped (checked again just before deleting).');
        }
        if ($result['failed'] !== []) {
            $this->warn(count($result['failed']) . ' could not be removed completely (see the log).');
        }

        if (!$dryRun) {
            $this->line('Measuring the storage again.');
            $this->call('storage:measure');
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
