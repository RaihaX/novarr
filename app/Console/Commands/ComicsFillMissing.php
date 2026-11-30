<?php

namespace App\Console\Commands;

use App\Downloads\ComicIssueFinder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Comic issues no reader site can deliver (set aside by `manga:fill-missing`),
 * looked for on Usenet / torrents and grabbed for their series
 * (App\Downloads\ComicIssueFinder); `comics:scan` fills the series' own
 * issue rows when the download arrives. Hourly; takes its own lock.
 */
class ComicsFillMissing extends Command
{
    protected $signature = 'comics:fill-missing
        {--novel= : Only this series (id)}
        {--dry-run : Search and say what would be grabbed; grab and write nothing}';

    protected $description = 'Look for comic issues no reader site has on Usenet / torrents and grab them for their series';

    private const LOCK = 'comics_fill_missing';

    public function handle(ComicIssueFinder $finder): int
    {
        $novelId = $this->option('novel') !== null ? (int) $this->option('novel') : null;
        $dryRun = (bool) $this->option('dry-run');

        $lock = Cache::lock(self::LOCK, 1800);
        if (!$lock->get()) {
            $this->warn('Another comics:fill-missing run is going on.');

            return self::SUCCESS;
        }
        try {
            $stats = $finder->run($novelId, $dryRun, fn(string $line) => $this->line($line));
        } finally {
            $lock->release();
        }

        $this->info($dryRun
            ? "Dry run: {$stats['series']} series, {$stats['searched']} searched, {$stats['planned']} grabs planned."
            : "{$stats['series']} series, {$stats['searched']} searched, {$stats['grabbed']} grabbed.");

        return self::SUCCESS;
    }
}
