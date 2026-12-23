<?php

namespace App\Console\Commands;

use App\Books\BookLibrary;
use App\Books\Epub;
use App\Novel;
use App\Services\CatalogueLinks;
use Illuminate\Console\Command;

/**
 * The ISBN of the books added before one was stored (novels.isbn), so their
 * Details link is that exact edition (App\Services\CatalogueLinks):
 *
 *   books:backfill-isbn             every book with a library file and no
 *                                   stored ISBN: its ePub's, else the one of
 *                                   the newest request that has a valid one
 *   books:backfill-isbn --limit=N   stop after N books
 *   books:backfill-isbn --dry-run   say what would be stored, store nothing
 *   books:backfill-isbn -v          a line for each book
 *
 * A stored ISBN is never overwritten, so it is safe to re-run or interrupt.
 * A book whose file is missing or cannot be read is counted and left as it
 * is: a later run, with the file back, still reads it. Asks no one anything.
 */
class BackfillBookIsbn extends Command
{
    protected $signature = 'books:backfill-isbn
        {--limit= : Stop after this many books}
        {--dry-run : Say what would be stored without saving}';

    protected $description = 'Store the ISBN of books that have none yet, from their ePub or the request that added them';

    /** Books read from the database at a time. */
    private const CHUNK = 100;

    public function handle(): int
    {
        $limit = $this->option('limit');
        if ($limit !== null && (!ctype_digit((string) $limit) || (int) $limit < 1)) {
            $this->error('--limit must be a whole number, 1 or more.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $prefix = $dryRun ? '[dry run] ' : '';

        // The books Novel::hasLibraryFile() is true for. By id, so storing one never shifts the next chunk.
        $books = Novel::query()
            ->where(fn($q) => $q->where('medium', Novel::MEDIUM_BOOK)->orWhere('translator_url', 'like', BookLibrary::URL_PREFIX . '%'))
            ->whereNull('isbn')
            ->select(['id', 'name', 'source_ref'])
            ->lazyById(self::CHUNK);
        if ($limit !== null) {
            $books = $books->take((int) $limit);
        }

        $counts = ['books' => 0, 'file' => 0, 'request' => 0, 'none' => 0, 'unreadable' => 0];
        foreach ($books as $book) {
            $counts['books']++;
            [$found, $isbn, $why] = $this->find($book);
            $counts[$found]++;
            if ($isbn !== null && !$dryRun) {
                // Still none (an ISBN stored meanwhile stays), and not an edit of the book: updated_at stays.
                // Not checked against Open Library yet (books:check-isbn).
                Novel::whereKey($book->id)->whereNull('isbn')->toBase()->update(['isbn' => $isbn, 'isbn_known' => null, 'isbn_checked_at' => null]);
            }
            $this->line("{$prefix}#{$book->id} {$book->name}: " . ($isbn !== null ? "{$isbn} ({$why})" : $why), null, 'v');
        }

        $this->info("{$prefix}Books looked at: {$counts['books']}");
        $this->line("  ISBN found in the file: {$counts['file']}");
        $this->line("  ISBN taken from a request: {$counts['request']}");
        $this->line("  No ISBN found: {$counts['none']}");
        $this->line("  File missing or unreadable: {$counts['unreadable']}");
        if ($dryRun) {
            $this->info('Nothing was written: run without --dry-run to store them.');
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: ?string, 2: string}  what to count it as, its ISBN, where from or why none */
    private function find(Novel $book): array
    {
        $path = BookLibrary::path($book);
        if (!is_file($path)) {
            return ['unreadable', null, 'its file is missing'];
        }
        try {
            $epub = Epub::open($path);
            try {
                $isbn = $epub->metadata()['isbn'];
            } finally {
                $epub->close();
            }
        } catch (\Throwable $e) {
            return ['unreadable', null, 'its file could not be read: ' . $e->getMessage()];
        }
        if ($isbn !== null) {
            return ['file', $isbn, 'from the file'];
        }
        $isbn = CatalogueLinks::isbnFromRequests($book);

        return $isbn !== null ? ['request', $isbn, 'from a request'] : ['none', null, 'no ISBN in the file or a request'];
    }
}
