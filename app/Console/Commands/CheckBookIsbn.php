<?php

namespace App\Console\Commands;

use App\Books\OpenLibraryIsbn;
use App\Novel;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Whether Open Library has a page for each book's ISBN (novels.isbn_known),
 * so a book whose ISBN it does not know links a search instead of a "not
 * found" page (App\Services\CatalogueLinks):
 *
 *   books:check-isbn             every book with an ISBN that was never
 *                                checked, then those found unknown over
 *                                RECHECK_DAYS ago (the catalogue grows)
 *   books:check-isbn --limit=N   stop after N books
 *   books:check-isbn --delay=MS  wait this long between two requests (1000)
 *   books:check-isbn --dry-run   ask, say what would be stored, store nothing
 *   books:check-isbn -v          a line for each book
 *
 * One request per book. An answer that settles nothing (an error, a timeout)
 * stores nothing, so the next run asks again; after MAX_UNDETERMINED of them
 * in a row the run stops: the catalogue is down or wants fewer requests.
 */
class CheckBookIsbn extends Command
{
    protected $signature = 'books:check-isbn
        {--limit= : Stop after this many books}
        {--delay= : Milliseconds to wait between requests (default 1000)}
        {--dry-run : Ask, and say what would be stored without saving}';

    protected $description = 'Check which books\' ISBNs Open Library has a page for, for their Details link';

    /** An ISBN it did not know is asked about again after this many days. */
    public const RECHECK_DAYS = 90;

    /** Answers in a row that settle nothing before the run stops. */
    public const MAX_UNDETERMINED = 5;

    private const DELAY_MS = 1000;

    public function handle(OpenLibraryIsbn $openLibrary): int
    {
        $limit = $this->option('limit');
        if ($limit !== null && (!ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('--limit must be a whole number, 1 or more.');

            return self::FAILURE;
        }
        $delay = $this->option('delay') ?? self::DELAY_MS;
        if (!ctype_digit((string) $delay)) {
            $this->error('--delay must be a whole number of milliseconds, 0 or more.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[dry run] ' : '';

        // Never checked first (null sorts first), then the longest ago: a limited run always reaches the new books.
        $books = Novel::query()
            ->whereNotNull('isbn')
            ->where(fn($q) => $q->whereNull('isbn_checked_at')->orWhere(
                fn($q) => $q->where('isbn_known', false)->where('isbn_checked_at', '<', now()->subDays(self::RECHECK_DAYS))
            ))
            ->orderBy('isbn_checked_at')
            ->orderBy('id')
            ->when($limit !== null, fn($q) => $q->limit((int) $limit))
            ->get(['id', 'name', 'isbn']);

        $counts = ['books' => 0, 'known' => 0, 'unknown' => 0, 'undetermined' => 0];
        $inARow = 0;
        foreach ($books as $book) {
            if ($counts['books'] > 0 && (int) $delay > 0) {
                Sleep::for((int) $delay)->milliseconds();
            }
            $counts['books']++;
            $known = $openLibrary->known($book->isbn);
            [$found, $answer] = match ($known) {
                true => ['known', 'Open Library has it'],
                false => ['unknown', 'Open Library does not have it'],
                null => ['undetermined', 'no clear answer, asked again next run'],
            };
            $counts[$found]++;
            if ($known !== null && !$dryRun) {
                // Only for the ISBN that was asked about, and not an edit of the book: updated_at stays.
                Novel::whereKey($book->id)->where('isbn', $book->isbn)->toBase()->update(['isbn_known' => $known, 'isbn_checked_at' => now()]);
            }
            $this->line("{$prefix}#{$book->id} {$book->name}: {$book->isbn}, {$answer}", null, 'v');

            $inARow = $known === null ? $inARow + 1 : 0;
            if ($inARow >= self::MAX_UNDETERMINED) {
                $this->warn("Stopped: {$inARow} requests in a row got no clear answer. Open Library is probably down or limiting requests; the rest is checked on a later run.");
                break;
            }
        }

        $this->info("{$prefix}Books looked at: {$counts['books']}");
        $this->line("  Known to Open Library: {$counts['known']}");
        $this->line("  Unknown to Open Library: {$counts['unknown']}");
        $this->line("  Undetermined: {$counts['undetermined']}");
        if ($dryRun) {
            $this->info('Nothing was written: run without --dry-run to store them.');
        }

        return self::SUCCESS;
    }
}
