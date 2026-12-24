<?php

namespace App\Console\Commands;

use App\BookAuthorCatalogue;
use App\Books\AuthorCatalogue;
use App\Books\AuthorWorks;
use App\Books\Hardcover;
use Illuminate\Console\Command;

/**
 * The BOOK series Hardcover lists for each of the library's authors, owned
 * or not (App\Books\AuthorCatalogue, App\BookAuthorCatalogue).
 *
 *   books:author-catalogue                 a row per author, then Hardcover for at most
 *                                          --limit authors never asked or asked 30+ days ago
 *   books:author-catalogue --author="Name" that author only (asked even when fresh); the other
 *                                          authors' rows are left alone
 *   books:author-catalogue --all           every author, also those asked in the last 30 days
 *                                          (--limit is ignored; --author wins over it)
 *   books:author-catalogue --dry-run       say what would be asked, ask and change nothing
 *
 * Authors whose list the owner hid are asked only by --author. Runs nightly
 * (routes/console.php); AuthorCatalogue::queueFirstLookup() queues
 * `--author` for one never checked. Hardcover's calls are spaced by
 * Hardcover::throttle(); three failures in a row end the run.
 */
class BookAuthorCatalogueCommand extends Command
{
    protected $signature = 'books:author-catalogue
        {--author= : This author only (asked even when fresh)}
        {--limit=100 : Authors asked of Hardcover in this run}
        {--all : Ask about every author again, also those asked in the last 30 days}
        {--dry-run : List what would be asked without asking or saving}';

    protected $description = 'Keep a row per author of the library\'s books and fill it with the series Hardcover lists for them';

    /** Failures in a row that end the run (Hardcover down or refusing the token). */
    private const MAX_FAILURES = 3;

    public function handle(AuthorCatalogue $catalogue): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[dry run] ' : '';

        $one = trim((string) $this->option('author'));
        if (!$dryRun && $one === '') {
            $s = AuthorCatalogue::sync();
            $this->info("Authors: {$s['authors']} in the library, {$s['created']} new, {$s['deleted']} removed.");
        }

        if ($one !== '') {
            $row = $dryRun ? BookAuthorCatalogue::forAuthor($one) : AuthorCatalogue::rowFor($one);
            if ($row === null && $dryRun && ($author = AuthorWorks::of($one)) !== null) {
                $row = new BookAuthorCatalogue(['name' => $author['name']]);   // a real run would make it
            }
            if ($row === null) {
                $this->error("No author \"{$one}\" in the library.");

                return self::FAILURE;
            }
            $rows = collect([$row]);
        } elseif ($this->option('all')) {
            $rows = AuthorCatalogue::all();
        } else {
            $rows = AuthorCatalogue::due(max(0, (int) $this->option('limit')));
        }

        if (!AuthorCatalogue::enabled()) {
            $this->warn(Hardcover::enabled()
                ? 'The authors\' series are switched off (NOVARR_BOOKS_AUTHOR_CATALOGUE): nothing asked.'
                : 'Hardcover is not set up (NOVARR_HARDCOVER_TOKEN): nothing asked.');

            return self::SUCCESS;
        }
        if ($dryRun) {
            foreach ($rows as $row) {
                $this->line("{$prefix}Would ask about \"{$row->name}\"" . ($row->checked_at ? ' (checked ' . $row->checked_at->toDateString() . ')' : ' (never checked)'));
            }
            $this->info("{$prefix}{$rows->count()} author(s) would be asked.");

            return self::SUCCESS;
        }

        $counts = ['asked' => 0, 'found' => 0, 'none' => 0, 'failed' => 0];
        $inARow = 0;
        foreach ($rows as $row) {
            $counts['asked']++;
            // A copy: refresh() fills it with the author's series, which $rows would hold on to for the whole run.
            $result = $catalogue->refresh(clone $row);
            if ($result === null) {
                $counts['failed']++;
                if (++$inARow >= self::MAX_FAILURES) {
                    $this->warn('Hardcover failed ' . self::MAX_FAILURES . ' times in a row: stopping.');
                    break;
                }
                continue;
            }
            $inARow = 0;
            $counts[$result ? 'found' : 'none']++;
        }
        $this->info("Hardcover: {$counts['asked']} author(s) asked, {$counts['found']} found, {$counts['none']} with no list there, {$counts['failed']} could not be asked.");

        return $counts['asked'] > 0 && $counts['failed'] === $counts['asked'] ? self::FAILURE : self::SUCCESS;
    }
}
