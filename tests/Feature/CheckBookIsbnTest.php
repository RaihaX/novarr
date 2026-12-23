<?php

namespace Tests\Feature;

use App\Books\BookLibrary;
use App\Books\CatalogueHttp;
use App\Books\OpenLibraryIsbn;
use App\Console\Commands\CheckBookIsbn;
use App\Novel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Support\EpubBuilder;
use Tests\TestCase;

/**
 * Whether Open Library has a page for a book's ISBN: the question
 * (App\Books\OpenLibraryIsbn), `books:check-isbn`, and the answer forgotten
 * when the ISBN changes. The link it decides is CatalogueLinksTest's.
 */
class CheckBookIsbnTest extends TestCase
{
    use RefreshDatabase;

    private const ISBN = '9780306406157';

    private const OTHER_ISBN = '9780140328721';

    /** ISBN => the status Open Library answers with (0: a timeout); 404 for any other. */
    private array $answers = [];

    /** @var string[] the ISBNs asked about, in order */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Sleep::fake();
        $this->travelTo(Carbon::parse('2026-12-01 05:50:00'));
        Http::fake(function (Request $request) {
            $this->assertMatchesRegularExpression('#^https://openlibrary\.org/isbn/[0-9X]+\.json$#D', $request->url());
            $this->asked[] = $isbn = basename($request->url(), '.json');
            $status = $this->answers[$isbn] ?? 404;
            if ($status === 0) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response('{}', $status, $status === 302 ? ['Location' => 'https://openlibrary.org/books/OL1M.json'] : []);
        });
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        parent::tearDown();
    }

    private function book(string $name, ?string $isbn, array $attrs = []): Novel
    {
        $book = new Novel();
        $book->forceFill($attrs + [
            'name' => $name, 'author' => 'Ada Wren', 'status' => 1, 'group_id' => 0, 'medium' => Novel::MEDIUM_BOOK, 'isbn' => $isbn,
            'translator_url' => BookLibrary::URL_PREFIX . sha1($name), 'updated_at' => '2026-01-02 03:04:05',
        ])->save();

        return $book->fresh();
    }

    /** A valid ISBN-13 of its own for each $n. */
    private static function isbn(int $n): string
    {
        $body = '978' . str_pad((string) $n, 9, '0', STR_PAD_LEFT);
        $sum = 0;
        foreach (str_split($body) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return $body . (10 - $sum % 10) % 10;
    }

    /** Runs the command; returns what it printed. */
    private function check(array $options = [], int $verbosity = OutputInterface::VERBOSITY_NORMAL): string
    {
        $output = new BufferedOutput($verbosity);
        $this->assertSame(0, Artisan::call('books:check-isbn', $options, $output));

        return $output->fetch();
    }

    /** The summary's figures, in its order: looked at, known, unknown, undetermined. */
    private function assertCounts(array $expected, string $output): void
    {
        $labels = ['Books looked at', 'Known to Open Library', 'Unknown to Open Library', 'Undetermined'];
        foreach (array_combine($labels, $expected) as $label => $count) {
            $this->assertMatchesRegularExpression('/' . $label . ": {$count}$/m", $output);
        }
    }

    /** @return array{0: ?bool, 1: ?string} */
    private function stored(Novel $book): array
    {
        $book = $book->fresh();

        return [$book->isbn_known, $book->isbn_checked_at?->toDateTimeString()];
    }

    // --- The question ---------------------------------------------------------------

    public function test_the_answers_of_open_library(): void
    {
        foreach ([200 => true, 302 => true, 404 => false, 429 => null, 500 => null, 0 => null] as $status => $known) {
            $this->asked = [];
            $this->answers = [self::ISBN => $status];
            $this->assertSame($known, (new OpenLibraryIsbn())->known(self::ISBN), "answered {$status}");
            $this->assertSame([self::ISBN], $this->asked, 'one request: a redirect is not followed, nothing is retried');
        }
        Http::assertSent(fn(Request $request) => $request->method() === 'GET' && $request->hasHeader('User-Agent', CatalogueHttp::USER_AGENT));
    }

    public function test_what_is_not_an_isbn_is_unknown_and_not_asked(): void
    {
        $this->assertFalse((new OpenLibraryIsbn())->known('../search'));
        $this->assertFalse((new OpenLibraryIsbn())->known('9780306406158'));
        Http::assertNothingSent();
    }

    // --- books:check-isbn -----------------------------------------------------------

    public function test_it_stores_the_answers_and_a_second_run_asks_nothing(): void
    {
        $known = $this->book('Known', self::ISBN);
        $unknown = $this->book('Unknown', self::OTHER_ISBN);
        $none = $this->book('No ISBN', null);
        $this->answers = [self::ISBN => 302];

        $output = $this->check();
        $this->assertCounts([2, 1, 1, 0], $output);
        $this->assertStringNotContainsString("#{$known->id}", $output, 'the books are listed only with -v');
        $this->assertSame([true, '2026-12-01 05:50:00'], $this->stored($known));
        $this->assertSame([false, '2026-12-01 05:50:00'], $this->stored($unknown));
        $this->assertSame([null, null], $this->stored($none));
        $this->assertSame('2026-01-02 03:04:05', $known->fresh()->updated_at->toDateTimeString(), 'not an edit of the book');

        $this->assertCounts([0, 0, 0, 0], $this->check());
        $this->assertCount(2, $this->asked);
    }

    public function test_an_unknown_one_is_asked_again_after_ninety_days_a_known_one_never(): void
    {
        $days = fn(int $n) => now()->subDays($n);
        $old = $this->book('Old', self::isbn(1), ['isbn_known' => false, 'isbn_checked_at' => $days(CheckBookIsbn::RECHECK_DAYS + 1)]);
        $older = $this->book('Older', self::isbn(2), ['isbn_known' => false, 'isbn_checked_at' => $days(200)]);
        $recent = $this->book('Recent', self::isbn(3), ['isbn_known' => false, 'isbn_checked_at' => $days(CheckBookIsbn::RECHECK_DAYS - 1)]);
        $known = $this->book('Known', self::isbn(4), ['isbn_known' => true, 'isbn_checked_at' => $days(900)]);
        $new = $this->book('New', self::isbn(5));
        $this->answers = [self::isbn(1) => 200];

        $this->assertCounts([3, 1, 2, 0], $this->check());

        $this->assertSame([self::isbn(5), self::isbn(2), self::isbn(1)], $this->asked, 'the new ones first, then the longest ago');
        $this->assertSame([true, now()->toDateTimeString()], $this->stored($old));
        $this->assertSame([false, now()->toDateTimeString()], $this->stored($older));
        $this->assertSame([false, $days(89)->toDateTimeString()], $this->stored($recent));
        $this->assertSame([true, $days(900)->toDateTimeString()], $this->stored($known));
        $this->assertSame([false, now()->toDateTimeString()], $this->stored($new));
    }

    public function test_limit_and_delay(): void
    {
        foreach ([1, 2, 3, 4] as $n) {
            $this->book("Book {$n}", self::isbn($n));
        }

        $this->assertCounts([3, 0, 3, 0], $this->check(['--limit' => 3]));
        $this->assertSame([self::isbn(1), self::isbn(2), self::isbn(3)], $this->asked);
        // Between requests only: not before the first or after the last.
        Sleep::assertSequence([Sleep::for(1000)->milliseconds(), Sleep::for(1000)->milliseconds()]);

        $this->assertCounts([1, 0, 1, 0], $this->check(['--limit' => 3]));
        $this->assertSame(self::isbn(4), $this->asked[3]);
    }

    public function test_the_delay_can_be_set_or_turned_off(): void
    {
        $this->book('Book 1', self::isbn(1));
        $this->book('Book 2', self::isbn(2));

        $this->check(['--delay' => 0, '--dry-run' => true]);
        Sleep::assertNeverSlept();
        $this->check(['--delay' => 250]);
        Sleep::assertSequence([Sleep::for(250)->milliseconds()]);
    }

    public function test_options_that_are_no_numbers_are_refused(): void
    {
        $this->book('Book', self::ISBN);
        foreach ([['--limit' => 'two'], ['--limit' => 0], ['--delay' => 'soon'], ['--delay' => '-1']] as $options) {
            $this->artisan('books:check-isbn', $options)->assertFailed();
        }
        Http::assertNothingSent();
    }

    public function test_a_dry_run_asks_and_stores_nothing(): void
    {
        $known = $this->book('Known', self::ISBN);
        $unknown = $this->book('Unknown', self::OTHER_ISBN);
        $this->answers = [self::ISBN => 200];

        $output = $this->check(['--dry-run' => true], OutputInterface::VERBOSITY_VERBOSE);

        $this->assertCounts([2, 1, 1, 0], $output);
        $this->assertStringContainsString("[dry run] #{$known->id} Known: " . self::ISBN . ', Open Library has it', $output);
        $this->assertStringContainsString("[dry run] #{$unknown->id} Unknown: " . self::OTHER_ISBN . ', Open Library does not have it', $output);
        $this->assertStringContainsString('Nothing was written', $output);
        $this->assertSame([null, null], $this->stored($known));
        $this->assertSame([null, null], $this->stored($unknown));
    }

    public function test_an_undetermined_answer_stores_nothing(): void
    {
        $before = now()->subDays(100);
        $new = $this->book('New', self::isbn(1));
        $old = $this->book('Old', self::isbn(2), ['isbn_known' => false, 'isbn_checked_at' => $before]);
        $this->answers = [self::isbn(1) => 0, self::isbn(2) => 500];

        $output = $this->check();

        $this->assertCounts([2, 0, 0, 2], $output);
        $this->assertStringNotContainsString('Stopped', $output);
        $this->assertSame([null, null], $this->stored($new));
        $this->assertSame([false, $before->toDateTimeString()], $this->stored($old), 'the old answer stays');
    }

    public function test_five_undetermined_answers_in_a_row_stop_the_run(): void
    {
        // Four, an answer, then five: only the five in a row stop it.
        foreach (range(1, 12) as $n) {
            $this->book("Book {$n}", self::isbn($n));
            $this->answers[self::isbn($n)] = $n === 5 ? 200 : ($n % 2 === 0 ? 503 : 0);
        }

        $output = $this->check();

        $this->assertCounts([10, 1, 0, 9], $output);
        $this->assertStringContainsString('Stopped: 5 requests in a row got no clear answer', $output);
        $this->assertSame(self::isbn(10), end($this->asked));
        $this->assertSame(1, Novel::whereNotNull('isbn_checked_at')->count());
    }

    public function test_an_isbn_changed_while_it_was_asked_about_keeps_no_answer(): void
    {
        $book = $this->book('Changed', self::ISBN);
        $this->app->instance(OpenLibraryIsbn::class, new class extends OpenLibraryIsbn {
            public function known(string $isbn): ?bool
            {
                Novel::query()->update(['isbn' => '9780140328721']);

                return false;
            }
        });

        $this->check();
        $this->assertSame([null, null], $this->stored($book));
    }

    public function test_it_runs_nightly_with_a_limit(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn($e) => $e->description === 'books_check_isbn');
        $this->assertNotNull($event);
        $this->assertSame('50 5 * * *', $event->expression);
        $this->assertStringContainsString('books:check-isbn --limit=200', $event->command);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertTrue($event->runInBackground);
    }

    // --- The answer is about the stored ISBN ----------------------------------------

    public function test_a_changed_isbn_forgets_the_answer_any_other_edit_keeps_it(): void
    {
        $answer = ['isbn_known' => false, 'isbn_checked_at' => now()];
        $book = $this->book('Book', self::ISBN, $answer);

        $book->forceFill(['name' => 'Renamed', 'isbn' => self::ISBN])->save();
        $this->assertSame([false, now()->toDateTimeString()], $this->stored($book));

        $book->forceFill(['isbn' => self::OTHER_ISBN])->save();
        $this->assertSame([null, null], $this->stored($book));

        $book->forceFill($answer)->save();
        $book->forceFill(['isbn' => null])->save();
        $this->assertSame([null, null], $this->stored($book), 'also when it is taken away');
    }

    public function test_an_imported_and_a_backfilled_isbn_are_not_checked_yet(): void
    {
        $dir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config(['novarr.books.path' => $dir . '/uploads', 'novarr.books.calibre_path' => $dir . '/calibre']);
        try {
            $imported = app(BookLibrary::class)->import(EpubBuilder::epub3(), 'a.epub', lookup: false)['novel'];
            $this->assertSame(self::ISBN, $imported->fresh()->isbn);
            $this->assertSame([null, null], $this->stored($imported));

            // An answer left from an ISBN that is gone.
            Novel::whereKey($imported->id)->toBase()->update(['isbn' => null, 'isbn_known' => false, 'isbn_checked_at' => now()]);
            $this->artisan('books:backfill-isbn')->assertSuccessful();
            $this->assertSame(self::ISBN, $imported->fresh()->isbn);
            $this->assertSame([null, null], $this->stored($imported));
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
