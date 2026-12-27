<?php

namespace App\Console\Commands;

use App\Scraping\SeriesRehome;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Move a manga or comic whose series address died (its chapter list keeps
 * coming back empty) to the address the series has now, on its own source
 * or another installed one (App\Scraping\SeriesRehome). Hourly
 * (routes/console.php) while novarr.manga.rehome_enabled; by hand any time.
 * --novel= with --source= looks on that one source only, by the same rules;
 * finding nothing there is not remembered (the hourly run still looks).
 */
class RehomeDeadSeries extends Command
{
    protected $signature = 'manga:rehome
        {--novel= : Only this series (by id), even if it was looked up recently}
        {--source= : With --novel: look only on this installed source (its name as Novarr shows it, for example "Weeb Central", or its key) and move the series there if it carries its chapters}
        {--dry-run : Say what would be moved where; change nothing}';

    protected $description = 'Manga and comics only: a series whose chapter list keeps coming back empty (the site moved it) is looked up again, on its own source first, and moved to the address that carries its chapters. Downloaded chapters stay downloaded.';

    /** Two runs never overlap (the schedule and a manual run). */
    public const LOCK = 'manga:rehome';

    public function handle(SeriesRehome $rehome): int
    {
        $novelId = $this->option('novel') !== null && $this->option('novel') !== '' ? (int) $this->option('novel') : null;
        $source = $this->option('source') !== null && $this->option('source') !== '' ? (string) $this->option('source') : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($source !== null && $novelId === null) {
            $this->error('--source needs --novel');
            return self::FAILURE;
        }

        if (!SeriesRehome::enabled() && $novelId === null && !$dryRun) {
            $this->info('Re-homing is turned off (NOVARR_MANGA_REHOME_ENABLED); pass --novel= to run it for one series.');
            return self::SUCCESS;
        }

        $lock = Cache::lock(self::LOCK, (SeriesRehome::MAX_MINUTES + 10) * 60);
        if (!$lock->get()) {
            $this->warn('Another manga:rehome run is in progress; not starting a second one.');
            Log::info('manga:rehome: another run holds the lock; skipped.');
            return self::SUCCESS;
        }

        try {
            if ($dryRun) {
                $this->line('Dry run: nothing is moved or saved.');
            }
            $stats = $rehome->run($novelId, $dryRun, fn(string $line) => $this->line($line), $source);
        } finally {
            $lock->release();
        }

        $summary = ($dryRun ? "{$stats['moved']} series would be moved" : "Moved {$stats['moved']} series")
            . " of {$stats['novels']} looked up; {$stats['not_found']} not found at a new address.";
        $this->info($summary);
        if (!$dryRun && $stats['novels'] > 0) {
            Log::info("manga:rehome: {$summary}");
        }

        return self::SUCCESS;
    }
}
