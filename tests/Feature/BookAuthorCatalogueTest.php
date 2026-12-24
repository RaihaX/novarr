<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\BookAuthorCatalogue;
use App\Books\AuthorCatalogue;
use App\Books\AuthorWorks;
use App\Books\Hardcover;
use App\Books\SeriesCatalogue;
use App\BookSeriesInfo;
use App\Jobs\RunNovelCommand;
use App\Novel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The series Hardcover lists for each of the library's authors: the works
 * per author (App\Books\AuthorWorks), the table and its sync, the refresh
 * from Hardcover (App\Books\AuthorCatalogue, Http::fake), the owner's
 * correction, `books:author-catalogue`, its schedule and its queueing.
 */
class BookAuthorCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 12:00:00');
        config([
            'novarr.books.hardcover_token' => 'test-token',
            'novarr.books.hardcover_interval_ms' => 0,
            'novarr.books.author_catalogue' => true,
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $author, ?string $series = null, string $medium = Novel::MEDIUM_BOOK): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => $medium, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => null, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    private function audiobook(string $title, ?string $author, ?Novel $book = null, ?string $series = null): Audiobook
    {
        return Audiobook::create([
            'title' => $title, 'novel_id' => $book?->id, 'author' => $author, 'series' => $series, 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 3_600_000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    private function row(string $name, array $attrs = []): BookAuthorCatalogue
    {
        return BookAuthorCatalogue::create($attrs + ['key' => BookAuthorCatalogue::keyOf($name), 'name' => $name]);
    }

    /** One of Hardcover's raw series, with one book. */
    private static function series(int $id, string $name): array
    {
        return [
            'id' => $id, 'name' => $name, 'slug' => 'series-' . $id, 'description' => null, 'books_count' => 1, 'primary_books_count' => 1,
            'is_completed' => false, 'author' => ['name' => 'Ada Wren'],
            'book_series' => [['position' => 1, 'details' => '1', 'featured' => true, 'book' => [
                'id' => 5000 + $id, 'title' => 'Opening of ' . $name, 'slug' => 'book-' . $id, 'release_year' => 2010, 'users_count' => 1000 - $id,
                'compilation' => false, 'canonical_id' => null, 'image' => null, 'contributions' => [['contribution' => null, 'author' => ['name' => 'Ada Wren']]],
            ]]],
        ];
    }

    private static function hit(int $id, string $name = 'Ada Wren', int $books = 10): array
    {
        return ['id' => (string) $id, 'name' => $name, 'books_count' => $books, 'slug' => 'ada-wren', 'series_names' => [], 'books' => []];
    }

    /**
     * Hardcover answers $hits to the author search, the page of $series an
     * offset asks for to the series query, and $authors to the slug query.
     * A status code is that failure; $series may be a callable (offset).
     */
    private function fakeHardcover(array|int $hits = [], array|int|callable $series = [], array|int $authors = []): void
    {
        // A fresh fake each time (stubs would add up), and no day's cache of the last answers.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Cache::flush();
        Http::fake(['api.hardcover.app/*' => function (HttpRequest $request) use ($hits, $series, $authors) {
            $query = (string) $request->data()['query'];
            $variables = (array) $request->data()['variables'];
            $answer = match (true) {
                str_contains($query, 'query_type: "Author"') => is_int($hits) ? $hits
                    // Typesense's answer as a JSON string, as Hardcover sends it.
                    : ['search' => ['results' => json_encode(['hits' => array_map(fn(array $d) => ['document' => $d], $hits)])]],
                str_contains($query, 'authors(where: {slug') => is_int($authors) ? $authors : ['authors' => $authors],
                str_contains($query, 'author_id: {_in: $ids}') => match (true) {
                    is_int($series) => $series,
                    is_callable($series) => $series($variables['offset']),
                    default => ['series' => array_slice($series, $variables['offset'], $variables['limit'])],
                },
                default => 500,
            };

            return is_int($answer) ? Http::response('nope', $answer) : Http::response(['data' => $answer]);
        }]);
    }

    /** @return list<array> the variables of the series queries sent */
    private function seriesAsked(): array
    {
        return Http::recorded(fn(HttpRequest $r) => str_contains($r->data()['query'], 'author_id'))
            ->map(fn(array $pair) => $pair[0]->data()['variables'])->values()->all();
    }

    private function refresh(BookAuthorCatalogue $row): ?bool
    {
        return app(AuthorCatalogue::class)->refresh($row);
    }

    // --- The works per author --------------------------------------------------

    public function test_every_author_of_a_work_has_it_and_spellings_of_one_are_one(): void
    {
        $this->book('Alone', 'A. B. Wren', 'Long Sky');
        $this->book('Another', 'A.B. Wren', 'long sky');
        $this->book('Third', 'A.B. Wren');
        $together = $this->book('Together', 'Bo Finch, A.B. Wren', 'Duets');
        $this->audiobook('Together', 'Somebody Else', $together);
        $this->audiobook('Only heard', 'Bo Finch', null, 'Ears');
        $this->book('Nobody\'s', 'Unknown');
        $this->book('Web novel', 'Wei Web', null, Novel::MEDIUM_NOVEL);
        AudiobookLibrary::forgetNovelMap();

        $index = AuthorWorks::index();
        $this->assertEqualsCanonicalizing(['ab wren', 'bo finch'], array_keys($index));
        $this->assertSame('A.B. Wren', $index['ab wren']['name'], 'the spelling most works use');
        $this->assertSame(['Long Sky', 'long sky', 'Duets'], $index['ab wren']['series']);
        $this->assertCount(4, $index['ab wren']['units']);
        $this->assertSame(['Duets', 'Ears'], $index['bo finch']['series']);
        $this->assertSame([['Together'], ['Only heard']], array_column($index['bo finch']['units'], 'titles'));
        $this->assertCount(1, $index['bo finch']['units'][0]['audiobooks'], 'the audiobook is with its book');

        $this->assertSame($index['ab wren'], AuthorWorks::of('a b wren'));
        $this->assertNull(AuthorWorks::of('Nobody Known'));
    }

    public function test_the_first_spelling_wins_a_tie_and_the_index_is_kept_until_forgotten(): void
    {
        $this->book('One', 'J. K. Wren');
        $this->book('Two', 'JK Wren');
        $this->assertSame('J. K. Wren', AuthorWorks::of('J.K. Wren')['name']);

        $this->book('Three', 'JK Wren');
        $this->assertSame('J. K. Wren', AuthorWorks::of('J.K. Wren')['name']);
        AuthorWorks::forget();
        $this->assertSame('JK Wren', AuthorWorks::of('J.K. Wren')['name']);
    }

    public function test_the_statements_do_not_grow_with_the_library(): void
    {
        $add = function (int $from, int $to) {
            for ($i = $from; $i <= $to; $i++) {
                $book = $this->book("Book {$i}", "Author Number{$i}", $i % 2 ? "Series {$i}" : null);
                $this->audiobook("Heard {$i}", "Author Number{$i}", $book);
                $this->audiobook("Alone {$i}", "Reader Number{$i}");
                $this->audiobook("Web {$i}", null, $this->book("Web {$i}", "Web Number{$i}", null, Novel::MEDIUM_NOVEL));
            }
        };
        $statements = function (): int {
            AuthorWorks::forget();
            AudiobookLibrary::forgetNovelMap();
            DB::flushQueryLog();
            DB::enableQueryLog();
            AuthorWorks::index();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $add(1, 5);
        $few = $statements();
        $add(6, 40);

        $this->assertSame($few, $statements());
        $this->assertLessThanOrEqual(4, $few);
        $this->assertCount(120, AuthorWorks::index());
    }

    // --- sync ------------------------------------------------------------------

    public function test_sync_creates_renames_and_deletes_and_keeps_the_owners_rows(): void
    {
        $this->book('One', 'Ada Wren');
        $this->book('Two', 'Bo Finch');
        $renamed = $this->row('ADA WREN', ['checked_at' => now(), 'series' => [['name' => 'Kept']]]);
        $gone = $this->row('Gone Author');
        $linked = $this->row('Linked Author', ['linked_by_owner_at' => now()]);
        $hidden = $this->row('Hidden Author', ['hidden_by_owner_at' => now()]);

        $this->assertSame(['authors' => 2, 'created' => 1, 'deleted' => 1], AuthorCatalogue::sync());
        $this->assertSame('Ada Wren', $renamed->fresh()->name);
        $this->assertSame([['name' => 'Kept']], $renamed->fresh()->series);
        $this->assertNull($gone->fresh());
        $this->assertNotNull($linked->fresh());
        $this->assertNotNull($hidden->fresh());
        $this->assertSame('Bo Finch', BookAuthorCatalogue::forAuthor('bo finch')?->name);

        $this->book('Three', 'Cy Heron');
        $this->assertSame(['authors' => 3, 'created' => 1, 'deleted' => 0], AuthorCatalogue::sync(), 'the library is read afresh');
        $this->assertSame(['authors' => 3, 'created' => 0, 'deleted' => 0], AuthorCatalogue::sync());
    }

    public function test_the_rows_helpers(): void
    {
        $row = $this->row('Ada Wren');
        $this->assertFalse($row->isKnown());
        $this->assertSame([], $row->seriesList());
        $this->assertNull($row->hardcoverUrl());
        $this->assertNull(BookAuthorCatalogue::forAuthor(' '));

        $row->forceFill(['hardcover_ids' => [3], 'hardcover_slug' => 'ada-wren', 'series' => [['name' => 'Long Sky']]])->save();
        $row = $row->fresh();
        $this->assertTrue($row->isKnown());
        $this->assertSame([['name' => 'Long Sky']], $row->seriesList());
        $this->assertSame('https://hardcover.app/authors/ada-wren', $row->hardcoverUrl());

        $row->forceFill(['hidden_by_owner_at' => now()])->save();
        $this->assertSame([], $row->seriesList());
    }

    // --- refresh -----------------------------------------------------------------

    public function test_refresh_stores_the_series_of_every_page(): void
    {
        $this->book('Opening of Series 7', 'Ada Wren', 'Series 7');
        AuthorCatalogue::sync();
        $row = BookAuthorCatalogue::forAuthor('Ada Wren');
        $this->fakeHardcover([self::hit(11), self::hit(12, 'Ada  Wren', 2), self::hit(13, 'Bo Finch')], array_map(fn(int $i) => self::series($i, "Series {$i}"), range(1, 30)));

        $this->assertTrue($this->refresh($row));

        $row = $row->fresh();
        $this->assertSame([11, 12], $row->hardcover_ids);
        $this->assertSame('Ada Wren', $row->hardcover_name);
        $this->assertSame('ada-wren', $row->hardcover_slug);
        $this->assertTrue($row->checked_at->equalTo(now()));
        $this->assertSame(array_map(fn(int $i) => "Series {$i}", range(1, 30)), array_column($row->series, 'name'), 'most readers first');
        $this->assertSame('Opening of Series 1', $row->series[0]['entries'][0]['title']);
        $this->assertSame([['ids' => [11, 12], 'limit' => 25, 'offset' => 0], ['ids' => [11, 12], 'limit' => 25, 'offset' => 25]], $this->seriesAsked());
        Http::assertSent(fn(HttpRequest $r) => $r->data()['variables'] === ['q' => 'Ada Wren', 'n' => 8]);
        Http::assertSent(fn(HttpRequest $r) => str_contains($r->data()['query'], 'canonical_id: {_is_null: true}') && str_contains($r->data()['query'], 'limit: 200)'));
    }

    public function test_the_pages_end_at_the_most_allowed(): void
    {
        $row = $this->row('Ada Wren');
        $this->fakeHardcover([self::hit(11)], fn(int $offset) => ['series' => array_map(fn(int $i) => self::series($i, "Series {$i}"), range($offset + 1, $offset + 25))]);

        $this->assertTrue($this->refresh($row));
        $this->assertCount(AuthorCatalogue::MAX_PAGES, $this->seriesAsked());
    }

    public function test_the_librarys_series_and_titles_are_the_evidence_and_its_linked_series_is_kept(): void
    {
        $this->book('Sky One', 'Ada Wren', 'Long Sky');
        BookSeriesInfo::create(['key' => 'long sky', 'name' => 'Long Sky', 'hardcover_id' => 9]);
        $copy = ['id' => 9, 'name' => 'Long Sky (copy)'] + self::series(1, 'Long Sky');
        $this->fakeHardcover([self::hit(11), ['books' => ['Sky One']] + self::hit(12, 'Ada M. Wren', 1)], [self::series(1, 'Long Sky'), $copy]);
        $row = $this->row('Ada Wren');

        $this->assertTrue($this->refresh($row));
        $this->assertSame([12], $row->fresh()->hardcover_ids);
        $this->assertSame([9], array_column($row->fresh()->series, 'hardcover_id'));
    }

    public function test_an_author_hardcover_does_not_know_is_stored_as_such(): void
    {
        $row = $this->row('Ada Wren', ['hardcover_ids' => [4], 'hardcover_name' => 'Old', 'hardcover_slug' => 'old', 'series' => [['name' => 'Old']]]);
        $this->fakeHardcover([self::hit(13, 'Bo Finch')]);

        $this->assertFalse($this->refresh($row));

        $row = $row->fresh();
        $this->assertNull($row->hardcover_ids);
        $this->assertNull($row->hardcover_name);
        $this->assertNull($row->hardcover_slug);
        $this->assertSame([], $row->series);
        $this->assertNotNull($row->checked_at);
        $this->assertSame([], $this->seriesAsked());
    }

    public function test_an_author_without_series_there_is_known_but_has_none(): void
    {
        $row = $this->row('Ada Wren');
        $this->fakeHardcover([self::hit(11)]);

        $this->assertFalse($this->refresh($row));
        $this->assertSame([11], $row->fresh()->hardcover_ids);
        $this->assertSame([], $row->fresh()->series);
        $this->assertNotNull($row->fresh()->checked_at);
    }

    public function test_a_failing_call_leaves_the_row_as_it_was(): void
    {
        $row = $this->row('Ada Wren', ['hardcover_ids' => [4], 'series' => [['name' => 'Old']], 'checked_at' => now()->subDays(40)]);
        // But for when it was tried: that moves it to the back of the queue.
        $kept = fn() => collect((array) DB::table('book_author_catalogues')->where('id', $row->id)->first())->except(['tried_at', 'updated_at'])->all();
        $before = $kept();
        $full = ['series' => array_map(fn(int $i) => self::series($i, "Series {$i}"), range(1, 25))];

        foreach ([
            'the search' => [500, []],
            'the first page' => [[self::hit(11)], 500],
            'the second page' => [[self::hit(11)], fn(int $offset) => $offset === 0 ? $full : 500],
            'an answer without a list' => [[self::hit(11)], fn() => ['series' => null]],
        ] as $what => [$hits, $series]) {
            $this->fakeHardcover($hits, $series);
            $this->assertNull($this->refresh($row), $what);
            $this->assertEquals($before, $kept(), $what);
            $this->assertNotNull($row->fresh()->tried_at, $what);
        }
    }

    public function test_a_search_answered_without_results_is_a_failure_not_an_unknown_author(): void
    {
        Http::fake(['api.hardcover.app/*' => Http::response(['data' => ['search' => ['results' => null]]])]);
        $row = $this->row('Ada Wren');

        $this->assertNull($this->refresh($row));
        $this->assertNull($row->fresh()->checked_at);
    }

    public function test_an_author_the_owner_linked_is_not_searched_for(): void
    {
        $row = $this->row('Ada Wren');
        // Linked after this row was loaded, as during a long nightly run.
        BookAuthorCatalogue::forAuthor('Ada Wren')->forceFill(['linked_by_owner_at' => now(), 'hardcover_ids' => [77], 'hardcover_name' => 'A. Wren', 'hardcover_slug' => 'a-wren'])->save();
        $this->fakeHardcover(500, [self::series(1, 'Long Sky')]);

        $this->assertTrue($this->refresh($row));

        Http::assertSentCount(1);
        $this->assertSame([77], $this->seriesAsked()[0]['ids']);
        $row = $row->fresh();
        $this->assertSame([[77], 'A. Wren', 'a-wren'], [$row->hardcover_ids, $row->hardcover_name, $row->hardcover_slug]);
        $this->assertNotNull($row->linked_by_owner_at);
    }

    public function test_nothing_is_asked_when_switched_off(): void
    {
        $row = $this->row('Ada Wren');
        config(['novarr.books.author_catalogue' => false]);

        $this->assertFalse(AuthorCatalogue::enabled());
        $this->assertNull($this->refresh($row));
        Http::assertNothingSent();
    }

    // --- The owner's correction ------------------------------------------------------

    public function test_the_owner_links_an_author_by_address_or_slug(): void
    {
        foreach ([
            'https://hardcover.app/authors/ada-wren-2',
            ' https://hardcover.app/authors/Ada-Wren-2/books?sort=new#top ',
            'https://hardcover.app/authors/ada-wren-2?x=1',
            'Ada-Wren-2',
        ] as $i => $address) {
            $row = $this->row("Author Number{$i}", ['checked_at' => now()]);
            $this->fakeHardcover(authors: [['id' => 55, 'name' => 'Ada  Wren', 'slug' => 'ada-wren-2', 'books_count' => 3]]);

            $this->assertTrue(app(AuthorCatalogue::class)->linkBySlug($row, $address), $address);
            Http::assertSent(fn(HttpRequest $r) => $r->data()['variables'] === ['slug' => 'ada-wren-2']);
            $row = $row->fresh();
            $this->assertSame([[55], 'Ada Wren', 'ada-wren-2'], [$row->hardcover_ids, $row->hardcover_name, $row->hardcover_slug]);
            $this->assertNotNull($row->linked_by_owner_at);
            $this->assertNull($row->checked_at);
        }
    }

    public function test_a_link_that_leads_nowhere_changes_nothing(): void
    {
        $row = $this->row('Ada Wren', ['checked_at' => now()]);
        $catalogue = app(AuthorCatalogue::class);

        $this->fakeHardcover();
        foreach (['', 'Ada Wren', 'https://hardcover.app/books/ada-wren', 'https://hardcover.app/authors/', 'https://example.com/authors/ada-wren', "ada-wren\"}"] as $junk) {
            $this->assertFalse($catalogue->linkBySlug($row, $junk), $junk);
        }
        Http::assertNothingSent();

        $this->assertFalse($catalogue->linkBySlug($row, 'nobody-there'));
        Http::assertSentCount(1);
        $this->fakeHardcover(authors: 500);
        $this->assertNull($catalogue->linkBySlug($row, 'ada-wren'));

        $this->assertNull($row->fresh()->linked_by_owner_at);
        $this->assertNotNull($row->fresh()->checked_at);
    }

    public function test_unlink_forgets_the_authors_record_and_series(): void
    {
        $row = $this->row('Ada Wren', [
            'linked_by_owner_at' => now(), 'hardcover_ids' => [55], 'hardcover_name' => 'Ada Wren', 'hardcover_slug' => 'ada-wren',
            'series' => [['name' => 'Long Sky']], 'checked_at' => now(),
        ]);
        app(AuthorCatalogue::class)->unlink($row);

        $row = $row->fresh();
        foreach (['linked_by_owner_at', 'hardcover_ids', 'hardcover_name', 'hardcover_slug', 'series', 'checked_at'] as $field) {
            $this->assertNull($row->{$field}, $field);
        }
    }

    // --- due and the command -----------------------------------------------------------

    public function test_due_is_never_checked_first_then_the_oldest_past_thirty_days(): void
    {
        $this->row('Just Stale', ['checked_at' => now()->subDays(SeriesCatalogue::STALE_DAYS)->subSecond()]);
        $this->row('Thirty Days', ['checked_at' => now()->subDays(SeriesCatalogue::STALE_DAYS)]);
        $this->row('Older Still', ['checked_at' => now()->subDays(90)]);
        $this->row('Never One');
        $this->row('Never Two');
        $this->row('Hidden Never', ['hidden_by_owner_at' => now()]);

        $this->assertSame(['Never One', 'Never Two', 'Older Still', 'Just Stale'], AuthorCatalogue::due(10)->pluck('name')->all());
        $this->assertSame(['Never One', 'Never Two', 'Older Still'], AuthorCatalogue::due(3)->pluck('name')->all());
        $this->assertSame(['Never One', 'Never Two', 'Older Still', 'Just Stale', 'Thirty Days'], AuthorCatalogue::all()->pluck('name')->all());
    }

    public function test_the_command_makes_the_rows_and_asks_about_those_due(): void
    {
        $this->book('One', 'Ada Wren');
        $this->book('Two', 'Bo Finch');
        $this->fakeHardcover([self::hit(11)], [self::series(1, 'Long Sky')]);

        $this->artisan('books:author-catalogue')->assertSuccessful()
            ->expectsOutputToContain('Authors: 2 in the library, 2 new, 0 removed.')
            ->expectsOutputToContain('Hardcover: 2 author(s) asked, 1 found, 1 with no list there, 0 could not be asked.');
        $this->artisan('books:author-catalogue')->assertSuccessful()->expectsOutputToContain('Hardcover: 0 author(s) asked');
        $this->artisan('books:author-catalogue', ['--author' => 'ada wren'])->assertSuccessful()->expectsOutputToContain('Hardcover: 1 author(s) asked, 1 found');
        $this->artisan('books:author-catalogue', ['--all' => true, '--limit' => 1])->assertSuccessful()->expectsOutputToContain('Hardcover: 2 author(s) asked');
    }

    public function test_a_dry_run_asks_and_changes_nothing(): void
    {
        $this->row('Stored Author');
        $this->book('One', 'Ada Wren');
        $this->fakeHardcover();

        $this->artisan('books:author-catalogue', ['--dry-run' => true])->assertSuccessful()
            ->expectsOutputToContain('Would ask about "Stored Author" (never checked)')->expectsOutputToContain('1 author(s) would be asked');
        $this->artisan('books:author-catalogue', ['--dry-run' => true, '--author' => 'ada wren'])->assertSuccessful()
            ->expectsOutputToContain('Would ask about "Ada Wren"');
        $this->assertSame(['Stored Author'], BookAuthorCatalogue::pluck('name')->all());
        Http::assertNothingSent();
    }

    public function test_the_command_says_what_is_missing_when_it_is_off(): void
    {
        $this->book('One', 'Ada Wren');
        config(['novarr.books.author_catalogue' => false]);
        $this->artisan('books:author-catalogue')->assertSuccessful()->expectsOutputToContain('NOVARR_BOOKS_AUTHOR_CATALOGUE');
        config(['novarr.books.author_catalogue' => true, 'novarr.books.hardcover_token' => '']);
        $this->artisan('books:author-catalogue')->assertSuccessful()->expectsOutputToContain('NOVARR_HARDCOVER_TOKEN');
        Http::assertNothingSent();
    }

    public function test_an_author_the_library_does_not_have_is_an_error(): void
    {
        $this->artisan('books:author-catalogue', ['--author' => 'No Such'])->assertFailed()->expectsOutputToContain('No author "No Such"');
        $this->artisan('books:author-catalogue', ['--author' => 'No Such', '--dry-run' => true])->assertFailed();
    }

    public function test_an_author_that_failed_goes_behind_those_not_tried_yet(): void
    {
        foreach (['Ada', 'Bo', 'Cy', 'Di', 'Ed'] as $given) {
            $this->book("Book of {$given}", "{$given} Wren");
        }
        AuthorCatalogue::sync();
        $first = AuthorCatalogue::due(10)->pluck('name')->all();
        $this->fakeHardcover(500);
        $this->refresh(BookAuthorCatalogue::forAuthor($first[0]));
        $this->travel(1)->minutes();
        $this->refresh(BookAuthorCatalogue::forAuthor($first[1]));

        // Still due (never answered), after the three never tried, the one tried longest ago first.
        $this->assertSame([$first[2], $first[3], $first[4], $first[0], $first[1]], AuthorCatalogue::due(10)->pluck('name')->all());
    }

    public function test_three_failures_in_a_row_end_the_run(): void
    {
        foreach (['Ada', 'Bo', 'Cy', 'Di', 'Ed'] as $given) {
            $this->book("Book of {$given}", "{$given} Wren");
        }
        $this->fakeHardcover(500);

        $this->artisan('books:author-catalogue')->assertFailed()->expectsOutputToContain('stopping')
            ->expectsOutputToContain('3 author(s) asked, 0 found, 0 with no list there, 3 could not be asked');
        Http::assertSentCount(3);
    }

    public function test_the_command_runs_nightly_only_when_enabled(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn($e) => $e->description === 'books_author_catalogue');
        $this->assertNotNull($event);
        $this->assertSame('45 5 * * *', $event->expression);
        $this->assertStringContainsString('books:author-catalogue --limit=100', $event->command);
        $this->assertTrue($event->filtersPass(app()));
        config(['novarr.books.author_catalogue' => false]);
        $this->assertFalse($event->filtersPass(app()));
    }

    // --- Queueing ------------------------------------------------------------------------

    public function test_a_first_lookup_is_queued_once_an_hour(): void
    {
        Bus::fake();
        $this->assertTrue(AuthorCatalogue::queueFirstLookup('B. V. Larson'));
        $this->assertFalse(AuthorCatalogue::queueFirstLookup('B.V. Larson'), 'the same author');
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
        Bus::assertDispatched(RunNovelCommand::class, fn(RunNovelCommand $job) => $job->artisanCommand === 'books:author-catalogue'
            && $job->params === ['--author' => 'B. V. Larson'] && $job->queue === 'commands');

        $this->assertTrue(AuthorCatalogue::queueRefresh('B. V. Larson'), 'the owner\'s own is held apart');
        $this->assertFalse(AuthorCatalogue::queueRefresh('B. V. Larson'));
        $this->travel(61)->seconds();
        $this->assertTrue(AuthorCatalogue::queueRefresh('B. V. Larson'));
        $this->travel(1)->hours();
        $this->assertTrue(AuthorCatalogue::queueFirstLookup('B. V. Larson'));
    }

    public function test_no_first_lookup_of_a_checked_author_of_nobody_or_when_off(): void
    {
        Bus::fake();
        $this->row('Ada Wren', ['checked_at' => now()->subYear()]);
        $this->row('Bo Finch');
        $this->assertFalse(AuthorCatalogue::queueFirstLookup('Ada Wren'));
        $this->assertFalse(AuthorCatalogue::queueFirstLookup(' '));
        config(['novarr.books.author_catalogue' => false]);
        $this->assertFalse(AuthorCatalogue::queueFirstLookup('Bo Finch'));
        config(['novarr.books.author_catalogue' => true, 'novarr.books.hardcover_token' => '']);
        $this->assertFalse(AuthorCatalogue::queueFirstLookup('Bo Finch'));
        Bus::assertNothingDispatched();

        config(['novarr.books.hardcover_token' => 'test-token']);
        $this->assertTrue(AuthorCatalogue::queueFirstLookup('Bo Finch'));
    }

    public function test_the_author_search_reads_both_forms_of_an_answer(): void
    {
        Http::fake(['api.hardcover.app/*' => Http::sequence()
            ->push(['data' => ['search' => ['results' => ['hits' => [['document' => self::hit(1)], ['document' => ['id' => 2, 'name' => ' ']]]]]]])
            ->push(['data' => ['search' => ['results' => json_encode(['found' => 0, 'hits' => []])]]])]);

        $this->assertSame([self::hit(1)], app(Hardcover::class)->searchAuthors('Ada Wren'));
        $this->assertSame([], app(Hardcover::class)->searchAuthors('Nobody'));
    }
}
