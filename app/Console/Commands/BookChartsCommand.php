<?php

namespace App\Console\Commands;

use App\Books\HardcoverCharts;
use Illuminate\Console\Command;

/**
 * The Requests page's Hardcover charts of the book shelves and genres
 * (App\Books\HardcoverCharts): the month's trending pool and every shelf
 * and genre's Trending now and New & popular, fetched afresh and cached,
 * so no reader waits for a cold chart (about thirty Hardcover calls, a
 * second apart). A chart that could not be fetched keeps its cached list.
 * Nightly (routes/console.php), only with Hardcover set up.
 */
class BookChartsCommand extends Command
{
    protected $signature = 'books:charts';

    protected $description = "Rebuild the Hardcover charts (Trending now, New & popular) of the Requests page's book shelves and genres";

    public function handle(HardcoverCharts $charts): int
    {
        if (!HardcoverCharts::enabled()) {
            $this->info('Hardcover is not set up (NOVARR_HARDCOVER_TOKEN) or switched off: nothing to rebuild.');

            return self::SUCCESS;
        }

        $result = $charts->rebuild(function (string $genre, bool $ok) {
            $this->line($ok ? "{$genre}: rebuilt." : "{$genre}: could not be fetched; the cached charts stay.");
        });
        if ($result['pool'] === null) {
            $this->error("Hardcover's trending books could not be fetched: the cached charts stay.");

            return self::FAILURE;
        }
        $this->info("Trending pool: {$result['pool']} books. Charts rebuilt for {$result['built']} shelves and genres"
            . ($result['failed'] !== [] ? ', ' . count($result['failed']) . ' failed.' : '.'));

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
