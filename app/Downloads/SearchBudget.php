<?php

namespace App\Downloads;

use Illuminate\Support\Facades\Cache;

/**
 * Prowlarr searches made today (the app's timezone), against the daily cap
 * (novarr.downloads.searches_per_day, default 60): indexers such as NZBgeek
 * and NZBFinder allow only so many API calls a day, and each Prowlarr
 * search is one call per indexer. Every search counts (record()); only the
 * automatic ones are refused once the cap is reached (available()).
 *
 * The automatic searches of books added many at a time (DownloadWanted::$bulk)
 * are counted a second time by themselves (recordBulk()): the scheduled run
 * searches no more of them once they have used their share of the day's cap
 * (novarr.downloads.add_many_share, bulkAvailable()).
 */
final class SearchBudget
{
    private static function key(string $of = ''): string
    {
        return 'downloads.searches.' . $of . now()->format('Y-m-d');
    }

    public static function record(): void
    {
        self::count(self::key());
    }

    /** An automatic search of a bulk row, besides record(). */
    public static function recordBulk(): void
    {
        self::count(self::key('bulk.'));
    }

    private static function count(string $key): void
    {
        Cache::add($key, 0, 172800);
        Cache::increment($key);
    }

    public static function used(): int
    {
        return (int) Cache::get(self::key(), 0);
    }

    public static function available(): bool
    {
        return self::used() < DownloadProfile::searchesPerDay();
    }

    public static function usedInBulk(): int
    {
        return (int) Cache::get(self::key('bulk.'), 0);
    }

    /** How many of a day's searches bulk rows may use. */
    public static function bulkPerDay(): int
    {
        $share = min(1.0, max(0.0, (float) config('novarr.downloads.add_many_share', 0.5)));

        // Rounded first: 100 × 0.29 is 28.999… in floating point.
        return (int) floor(round(DownloadProfile::searchesPerDay() * $share, 6));
    }

    /** May the scheduled run search another bulk row today? (The whole day's cap applies as well: available().) */
    public static function bulkAvailable(): bool
    {
        return self::usedInBulk() < self::bulkPerDay();
    }
}
