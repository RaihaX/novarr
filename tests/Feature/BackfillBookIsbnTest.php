<?php

namespace Tests\Feature;

use App\Books\BookLibrary;
use App\Novel;
use App\NovelRequest;
use App\Support\CurrentReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Support\EpubBuilder;
use Tests\TestCase;

/**
 * `books:backfill-isbn`: the ISBN of the books added before one was stored,
 * from their ePub, else from the request that added them.
 */
class BackfillBookIsbnTest extends TestCase
{
    use RefreshDatabase;

    private const FILE_ISBN = '9780306406157';

    private const REQUEST_ISBN = '9780140328721';

    private string $booksDir;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config(['novarr.books.path' => $this->booksDir . '/uploads', 'novarr.books.calibre_path' => $this->booksDir . '/calibre']);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    /** A book as it was before ISBNs were stored, with this file (null: none on disk). */
    private function book(string $name, ?string $file, array $attrs = []): Novel
    {
        $book = new Novel();
        $book->forceFill($attrs + [
            'name' => $name, 'author' => 'Ada Wren', 'status' => 1, 'group_id' => 0, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => BookLibrary::URL_PREFIX . sha1($name), 'updated_at' => '2026-01-02 03:04:05',
        ])->save();
        if ($file !== null) {
            File::ensureDirectoryExists(dirname(BookLibrary::path($book)));
            File::copy($file, BookLibrary::path($book));
        }

        return $book->fresh();
    }

    private function withoutIsbn(): string
    {
        return EpubBuilder::epub3(['isbn' => null]);
    }

    private function request(Novel $book, ?string $isbn, int $daysAgo = 0): void
    {
        NovelRequest::create([
            'user_id' => CurrentReader::ownerId(), 'medium' => Novel::MEDIUM_BOOK, 'title' => $book->name, 'normalized_title' => 'x',
            'status' => NovelRequest::STATUS_APPROVED, 'candidates' => [], 'novel_id' => $book->id, 'upload_meta' => ['sha1' => 'a', 'isbn' => $isbn],
        ])->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    }

    /** Runs the command; returns what it printed. */
    private function backfill(array $options = [], int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
    {
        $output = new \Symfony\Component\Console\Output\BufferedOutput($verbosity);
        $this->assertSame(0, Artisan::call('books:backfill-isbn', $options, $output));

        return $output->fetch();
    }

    /** The summary's figures, in its order: looked at, file, request, none, unreadable. */
    private function assertCounts(array $expected, string $output): void
    {
        $labels = ['Books looked at', 'ISBN found in the file', 'ISBN taken from a request', 'No ISBN found', 'File missing or unreadable'];
        foreach (array_combine($labels, $expected) as $label => $count) {
            $this->assertMatchesRegularExpression('/' . preg_quote($label, '/') . ": {$count}$/m", $output);
        }
    }

    private function stored(Novel $book): ?string
    {
        return $book->fresh()->isbn;
    }

    public function test_it_stores_the_files_isbn_else_the_newest_requests_and_a_second_run_changes_nothing(): void
    {
        $file = $this->book('From The File', EpubBuilder::epub3());
        $this->request($file, self::REQUEST_ISBN);
        $calibre = $this->book('From Calibre', EpubBuilder::epub2(), ['source_ref' => 'calibre:uuid-1']);
        // Moved to Novels: still the library's file.
        $moved = $this->book('Moved', EpubBuilder::epub3(), ['medium' => Novel::MEDIUM_NOVEL]);
        $request = $this->book('From A Request', $this->withoutIsbn());
        $this->request($request, self::FILE_ISBN, 9);
        $this->request($request, '978-0-14-032872-1', 5);
        $this->request($request, '123', 1);
        $none = $this->book('None', $this->withoutIsbn());
        $kept = $this->book('Kept', EpubBuilder::epub3(), ['isbn' => self::REQUEST_ISBN]);
        // Not a library file: never looked at.
        $novel = $this->book('A Web Novel', null, ['medium' => Novel::MEDIUM_NOVEL, 'translator_url' => 'https://novelfire.net/book/x']);

        $this->assertCounts([5, 3, 1, 1, 0], $this->backfill());

        $this->assertSame(self::FILE_ISBN, $this->stored($file), 'the file before the request');
        $this->assertSame('0306406152', $this->stored($calibre));
        $this->assertSame(self::FILE_ISBN, $this->stored($moved));
        $this->assertSame(self::REQUEST_ISBN, $this->stored($request), 'the newest valid one, without its hyphens');
        $this->assertNull($this->stored($none));
        $this->assertSame(self::REQUEST_ISBN, $this->stored($kept), 'never overwritten');
        $this->assertNull($this->stored($novel));
        $this->assertSame('2026-01-02 03:04:05', $file->fresh()->updated_at->toDateTimeString(), 'not an edit of the book');

        $before = Novel::orderBy('id')->get()->toArray();
        $this->assertCounts([1, 0, 0, 1, 0], $this->backfill());
        $this->assertSame($before, Novel::orderBy('id')->get()->toArray());
    }

    public function test_a_dry_run_says_the_same_and_stores_nothing(): void
    {
        $file = $this->book('From The File', EpubBuilder::epub3());
        $request = $this->book('From A Request', $this->withoutIsbn());
        $this->request($request, self::REQUEST_ISBN);
        $none = $this->book('None', $this->withoutIsbn());
        $before = Novel::orderBy('id')->get()->toArray();

        $output = $this->backfill(['--dry-run' => true], OutputInterface::VERBOSITY_VERBOSE);

        $this->assertCounts([3, 1, 1, 1, 0], $output);
        $this->assertStringContainsString("[dry run] #{$file->id} From The File: " . self::FILE_ISBN . ' (from the file)', $output);
        $this->assertStringContainsString("[dry run] #{$request->id} From A Request: " . self::REQUEST_ISBN . ' (from a request)', $output);
        $this->assertStringContainsString("[dry run] #{$none->id} None: no ISBN in the file or a request", $output);
        $this->assertStringContainsString('Nothing was written', $output);
        $this->assertSame($before, Novel::orderBy('id')->get()->toArray());
    }

    public function test_a_missing_or_unreadable_file_does_not_stop_the_run(): void
    {
        $missing = $this->book('Missing', null);
        $this->request($missing, self::REQUEST_ISBN);
        $broken = $this->book('Broken', EpubBuilder::notAnEpub());
        $good = $this->book('Good', EpubBuilder::epub3());

        $output = $this->backfill([], OutputInterface::VERBOSITY_VERBOSE);

        $this->assertCounts([3, 1, 0, 0, 2], $output);
        $this->assertStringContainsString("#{$missing->id} Missing: its file is missing", $output);
        $this->assertStringContainsString("#{$broken->id} Broken: its file could not be read", $output);
        $this->assertNull($this->stored($missing));
        $this->assertNull($this->stored($broken));
        $this->assertSame(self::FILE_ISBN, $this->stored($good));
    }

    public function test_limit_stops_after_that_many_books(): void
    {
        $books = array_map(fn(int $i) => $this->book("Book {$i}", EpubBuilder::epub3()), [1, 2, 3]);

        $output = $this->backfill(['--limit' => 2]);
        $this->assertCounts([2, 2, 0, 0, 0], $output);
        $this->assertStringNotContainsString('Book 1', $output, 'the books are listed only with -v');
        $this->assertSame([self::FILE_ISBN, self::FILE_ISBN, null], array_map(fn(Novel $b) => $this->stored($b), $books));

        // The next run goes on with the rest.
        $this->assertCounts([1, 1, 0, 0, 0], $this->backfill(['--limit' => 2]));
        $this->assertSame(self::FILE_ISBN, $this->stored($books[2]));

        $this->artisan('books:backfill-isbn', ['--limit' => 'two'])->assertFailed();
        $this->artisan('books:backfill-isbn', ['--limit' => 0])->assertFailed();
    }

    public function test_more_books_than_one_chunk_are_each_looked_at_once(): void
    {
        for ($i = 0; $i < 205; $i++) {
            $this->book("Book {$i}", null);
        }
        $last = $this->book('Last', EpubBuilder::epub3());

        $this->assertCounts([206, 1, 0, 0, 205], $this->backfill());
        $this->assertSame(self::FILE_ISBN, $this->stored($last));
    }
}
