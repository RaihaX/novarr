<?php

namespace App\Console\Commands;

use App\Books\Hardcover;
use App\Books\SeriesCatalogue;
use App\BookSeriesInfo;
use Illuminate\Console\Command;

/**
 * What the catalogue knows of the library's BOOK series (App\Books\
 * SeriesCatalogue, App\BookSeriesInfo): the series page's author,
 * description, book count and reading order.
 *
 *   books:series-info                 a row per series, then Hardcover for at most
 *                                     --limit series never asked or asked 30+ days ago
 *   books:series-info --series="Name" that series only (asked even when fresh)
 *   books:series-info --all           every series, also those asked in the last 30 days
 *                                     (--limit is ignored; --series wins over it)
 *   books:series-info --dry-run       say what would be asked, ask and change nothing
 *
 * Runs nightly (routes/console.php); a series page opened before its
 * series was ever checked queues `--series` for it. Hardcover's calls are
 * spaced by Hardcover::throttle(); three failures in a row end the run.
 */
class BookSeriesInfoCommand extends Command
{
    protected $signature = 'books:series-info
        {--series= : Refresh this series only}
        {--limit=40 : Series asked of Hardcover in this run}
        {--all : Ask about every series again, also those asked in the last 30 days}
        {--dry-run : List what would be asked without asking or saving}';

    protected $description = 'Keep a row per book series and fill it from Hardcover (description, books, reading order)';

    /** Failures in a row that end the run (Hardcover down or refusing the token). */
    private const MAX_FAILURES = 3;

    public function handle(SeriesCatalogue $catalogue): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[dry run] ' : '';

        if (!$dryRun) {
            $s = SeriesCatalogue::sync();
            $this->info("Series: {$s['series']} in the library, {$s['created']} new, {$s['renamed']} renamed, {$s['deleted']} removed.");
        }

        $one = $this->option('series');
        if ($one !== null && trim((string) $one) !== '') {
            $info = BookSeriesInfo::findByName((string) $one);
            if ($info === null) {
                $this->error("No series \"{$one}\" in the library.");

                return self::FAILURE;
            }
            $rows = collect([$info]);
        } elseif ($this->option('all')) {
            $rows = SeriesCatalogue::all();
        } else {
            $rows = SeriesCatalogue::due(max(0, (int) $this->option('limit')));
        }

        if (!Hardcover::enabled()) {
            $this->warn('Hardcover is not set up (NOVARR_HARDCOVER_TOKEN): nothing asked.');

            return self::SUCCESS;
        }
        if ($dryRun) {
            foreach ($rows as $row) {
                $this->line("{$prefix}Would ask about \"{$row->name}\"" . ($row->checked_at ? ' (checked ' . $row->checked_at->toDateString() . ')' : ' (never checked)'));
            }
            $this->info("{$prefix}{$rows->count()} series would be asked.");

            return self::SUCCESS;
        }

        $counts = ['asked' => 0, 'found' => 0, 'unknown' => 0, 'failed' => 0];
        $inARow = 0;
        foreach ($rows as $row) {
            $counts['asked']++;
            $result = $catalogue->refresh($row);
            if ($result === null) {
                $counts['failed']++;
                if (++$inARow >= self::MAX_FAILURES) {
                    $this->warn('Hardcover failed ' . self::MAX_FAILURES . ' times in a row: stopping.');
                    break;
                }
                continue;
            }
            $inARow = 0;
            $counts[$result ? 'found' : 'unknown']++;
        }
        $this->info("Hardcover: {$counts['asked']} series asked, {$counts['found']} found, {$counts['unknown']} not known there, {$counts['failed']} could not be asked.");

        return $counts['asked'] > 0 && $counts['failed'] === $counts['asked'] ? self::FAILURE : self::SUCCESS;
    }
}
