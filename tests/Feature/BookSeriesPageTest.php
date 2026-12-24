<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\Books\SeriesCatalogue;
use App\BookSeriesInfo;
use App\Jobs\RunNovelCommand;
use App\Novel;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * BOOK series' metadata and page: the table (App\BookSeriesInfo) and its
 * sync, the refresh from Hardcover (App\Books\SeriesCatalogue, Http::fake
 * with the live answer for "Skyward"), `books:series-info` and its
 * schedule, the series page (/series?name=) for a reader and the owner,
 * GET /api/v1/series, and group-by-series in the Books table and on the
 * audiobook shelf. Sign-in is off (every call is the owner) unless a test
 * turns it on.
 */
class BookSeriesPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.books.hardcover_token' => 'Bearer test-token',
            'novarr.books.hardcover_interval_ms' => 0,
        ]);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $series = null, ?float $index = null, ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    private function audiobook(string $title, ?int $novelId = null, array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => $title, 'novel_id' => $novelId, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 3_600_000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** Hardcover's answer for "Skyward" (the live API, saved). */
    private static function skyward(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/series-skyward.json')), true);
    }

    /**
     * Hardcover answers $eq to the exact-name query (or $byName(name) when
     * given), $seriesHits (search documents) to the series search, $byId to
     * the by-id query that reads the hits, and $search to the book search.
     * A status code is that failure.
     */
    private function fakeHardcover(
        array|int $eq,
        array|int $seriesHits = [],
        array|int $byId = ['data' => ['series' => []]],
        ?callable $byName = null,
        array $search = ['data' => ['search' => ['results' => ['hits' => []]]]],
    ): void {
        // A fresh fake each time (stubs would add up), and no day's cache of the last answers.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Cache::flush();
        Cache::put('dashboard_attention', [], 900);
        Http::fake(['api.hardcover.app/*' => function (HttpRequest $request) use ($eq, $seriesHits, $byId, $byName, $search) {
            $query = (string) ($request->data()['query'] ?? '');
            $answer = match (true) {
                str_contains($query, 'query_type: "Series"') => is_int($seriesHits) ? $seriesHits
                    // Typesense's answer as a JSON string, as Hardcover sends it.
                    : ['data' => ['search' => ['results' => json_encode(['hits' => array_map(fn(array $d) => ['document' => $d], $seriesHits)])]]],
                str_contains($query, 'search(') => $search,
                str_contains($query, '_in: $ids') => $byId,
                $byName !== null => $byName((string) ($request->data()['variables']['name'] ?? '')),
                default => $eq,
            };

            return is_int($answer) ? Http::response('nope', $answer) : Http::response($answer);
        }]);
    }

    /** No request sent to Hardcover used a case-insensitive filter. */
    private function assertNoIlikeSent(): void
    {
        Http::assertNotSent(fn(HttpRequest $r) => str_contains(strtolower($r->body()), 'ilike'));
    }

    /** The library's Skyward: books 1 and 3, the audiobook of 1, and Starsight's audiobook alone. */
    private function skywardLibrary(): array
    {
        $skyward = $this->book('Skyward', 'Skyward', 1);
        $cytonic = $this->book('Cytonic', 'Skyward', 3);

        return [
            'skyward' => $skyward,
            'cytonic' => $cytonic,
            'skywardAudio' => $this->audiobook('Skyward (Unabridged)', $skyward->id),
            'starsightAudio' => $this->audiobook('Starsight', null, ['series' => 'skyward ', 'series_index' => 2]),
        ];
    }

    private function refreshed(string $name = 'Skyward'): BookSeriesInfo
    {
        $this->fakeHardcover(self::skyward());
        SeriesCatalogue::sync();
        $info = BookSeriesInfo::findByName($name);
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));

        return $info->fresh();
    }

    // --- The table: sync ---------------------------------------------------------

    public function test_sync_keeps_a_row_per_series_name_of_books_and_audiobooks(): void
    {
        $this->book('Skyward', 'Skyward Flight', 1);
        $this->book('ReDawn', 'skyward  flight', 2);
        $this->book('Evershore', 'Skyward Flight', 3);
        $this->book('No series', '');
        $mistborn = $this->book('The Final Empire', 'Mistborn', 1);
        // Its own series; and through its book.
        $this->audiobook('Elantris', null, ['series' => 'Elantris']);
        $this->audiobook('The Final Empire', $mistborn->id);

        $counts = SeriesCatalogue::sync();
        $this->assertSame(['series' => 3, 'created' => 3, 'renamed' => 0, 'deleted' => 0], $counts);
        $this->assertSame(['elantris' => 'Elantris', 'mistborn' => 'Mistborn', 'skyward flight' => 'Skyward Flight'],
            BookSeriesInfo::orderBy('key')->pluck('name', 'key')->all());

        // Gone from the library: removed, unless the owner edited it.
        Audiobook::where('title', 'Elantris')->forceDelete();
        $mistborn->update(['series' => 'Mistborn Era One']);
        BookSeriesInfo::where('key', 'mistborn')->update(['description' => 'Mine', 'description_edited_at' => now()]);
        $counts = SeriesCatalogue::sync();
        $this->assertSame(['series' => 2, 'created' => 1, 'renamed' => 0, 'deleted' => 1], $counts);
        $this->assertSame(['mistborn', 'mistborn era one', 'skyward flight'], BookSeriesInfo::orderBy('key')->pluck('key')->all());
    }

    // --- refresh -----------------------------------------------------------------

    public function test_refresh_stores_what_hardcover_knows_and_the_reading_order(): void
    {
        $this->skywardLibrary();
        $info = $this->refreshed();

        $this->assertSame('hardcover', $info->source);
        $this->assertSame('Brandon Sanderson', $info->author);
        $this->assertSame(4, $info->books_count);
        $this->assertTrue($info->completed);
        $this->assertNull($info->description);
        $this->assertSame(999, $info->hardcover_id);
        $this->assertSame('https://hardcover.app/series/skyward-brandon-sanderson', $info->hardcoverUrl());
        $this->assertNotNull($info->checked_at);
        // Not "En Defensa del Elíseo" (0.5): the prequel's Spanish edition, with 3 readers on Hardcover.
        $this->assertSame(['Skyward', 'Starsight', 'Sunreach', 'ReDawn', 'Cytonic', 'Evershore', 'Hyperthief', 'Defiant'],
            array_column($info->entries, 'title'));
        Http::assertSent(fn(HttpRequest $r) => $r->data()['variables'] === ['name' => 'Skyward'] && str_contains($r->data()['query'], '{_eq: $name}'));
    }

    public function test_refresh_tries_ignoring_case_marks_unknown_series_checked_and_leaves_a_failure_alone(): void
    {
        $this->book('Skyward', 'skyward', 1);
        SeriesCatalogue::sync();
        $info = BookSeriesInfo::findByName('Skyward');

        // _eq finds nothing for "skyward"; the series search finds "Skyward", read by its id.
        $this->fakeHardcover(['data' => ['series' => []]], [['id' => '999', 'name' => 'Skyward', 'books_count' => 9]], self::skyward());
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $this->assertSame(4, $info->fresh()->books_count);
        $this->assertNoIlikeSent();

        // Unknown: checked, nothing else touched.
        $this->book('Nowhere Book', 'Nowhere', 1);
        SeriesCatalogue::sync();
        $nowhere = BookSeriesInfo::findByName('Nowhere');
        $this->fakeHardcover(['data' => ['series' => []]]);
        $this->assertFalse(app(SeriesCatalogue::class)->refresh($nowhere));
        $this->assertNotNull($nowhere->fresh()->checked_at);
        $this->assertNull($nowhere->fresh()->source);

        // Hardcover down: no change at all, checked_at stays unset.
        $this->book('Down Book', 'Down', 1);
        SeriesCatalogue::sync();
        $down = BookSeriesInfo::findByName('Down');
        $this->fakeHardcover(500);
        $this->assertNull(app(SeriesCatalogue::class)->refresh($down));
        $this->assertNull($down->fresh()->checked_at);

        // Without a token nothing is asked.
        config(['novarr.books.hardcover_token' => '']);
        $this->assertNull(app(SeriesCatalogue::class)->refresh($down));
    }

    public function test_refresh_keeps_the_owners_description(): void
    {
        $this->book('Skyward', 'Skyward', 1);
        SeriesCatalogue::sync();
        BookSeriesInfo::where('key', 'skyward')->update(['description' => 'The owner wrote this.', 'description_edited_at' => now()]);
        $answer = self::skyward();
        $answer['data']['series'][0]['description'] = 'Hardcover says this.';
        $this->fakeHardcover($answer);

        app(SeriesCatalogue::class)->refresh(BookSeriesInfo::findByName('Skyward'));
        $this->assertSame('The owner wrote this.', BookSeriesInfo::findByName('Skyward')->description);
        $this->assertSame(4, BookSeriesInfo::findByName('Skyward')->books_count);
    }

    // --- The command and its schedule ---------------------------------------------

    public function test_the_command_asks_the_oldest_first_within_the_limit_and_stops_after_three_failures(): void
    {
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon'] as $name) {
            $this->book("{$name} One", $name, 1);
        }
        SeriesCatalogue::sync();
        BookSeriesInfo::where('key', 'alpha')->update(['checked_at' => now()->subDays(40)]);
        BookSeriesInfo::where('key', 'beta')->update(['checked_at' => now()->subDays(3)]);

        $this->fakeHardcover(['data' => ['series' => []]]);
        $this->artisan('books:series-info', ['--limit' => 3])->assertSuccessful()
            ->expectsOutputToContain('Hardcover: 3 series asked, 0 found, 3 not known there');
        // The three never checked first; Alpha (40 days) waits for the next run, Beta is fresh.
        $recent = fn() => BookSeriesInfo::where('checked_at', '>', now()->subMinute())->orderBy('key')->pluck('key')->all();
        $this->assertSame(['delta', 'epsilon', 'gamma'], $recent());
        $this->artisan('books:series-info', ['--limit' => 3])->assertSuccessful()->expectsOutputToContain('Hardcover: 1 series asked');
        $this->assertSame(['alpha', 'delta', 'epsilon', 'gamma'], $recent());

        // Three failures in a row: the run ends.
        BookSeriesInfo::query()->update(['checked_at' => null]);
        $this->fakeHardcover(503);
        $this->artisan('books:series-info')->expectsOutputToContain('stopping')->assertFailed();
        Http::assertSentCount(3);

        // One series, and a dry run.
        $this->fakeHardcover(self::skyward());
        $this->artisan('books:series-info', ['--series' => 'gamma', '--dry-run' => true])->assertSuccessful()->expectsOutputToContain('Would ask about "Gamma"');
        Http::assertNothingSent();
        $this->artisan('books:series-info', ['--series' => 'No Such'])->assertFailed();
    }

    public function test_the_command_runs_nightly(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn($e) => $e->description === 'books_series_info');
        $this->assertNotNull($event);
        $this->assertSame('10 5 * * *', $event->expression);
        $this->assertStringContainsString("books:series-info --limit=200", $event->command);
    }

    // --- The page ------------------------------------------------------------------

    public function test_a_series_the_library_does_not_have_is_404(): void
    {
        $this->book('Skyward', 'Skyward', 1);
        $this->get(route('series.show', ['name' => 'Nope']))->assertNotFound();
        $this->get(route('series.show'))->assertNotFound();
        $this->get(route('series.show', ['name' => '  ']))->assertNotFound();
    }

    public function test_without_catalogue_data_the_page_lists_the_librarys_works_in_order(): void
    {
        Bus::fake();
        $lib = $this->skywardLibrary();

        $html = $this->get(route('series.show', ['name' => 'SKYWARD']))->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="page-title mb-0" id="seriesTitle">Skyward</h1>', $html);
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">3</span> of <span class="mono-num">3</span> in your library</span>', $html);
        $this->assertStringNotContainsString('Complete', $html);
        $this->assertStringNotContainsString('id="seriesSource"', $html);
        // 1 Skyward (book + its audiobook), 2 Starsight (the audiobook alone), 3 Cytonic.
        $pos = fn(string $s) => strpos($html, $s);
        $this->assertLessThan($pos('>Starsight<'), $pos('href="' . route('novels.show', $lib['skyward']->id) . '">Skyward</a>'));
        $this->assertLessThan($pos('href="' . route('novels.show', $lib['cytonic']->id) . '">Cytonic</a>'), $pos('>Starsight<'));
        $this->assertStringContainsString('href="' . route('audiobooks.show', $lib['skywardAudio']->id) . '" class="series-work" data-work="audiobook"', $html);
        $this->assertStringContainsString('href="' . route('audiobooks.show', $lib['starsightAudio']->id) . '" class="series-work" data-work="audiobook"', $html);
        $this->assertSame(2, substr_count($html, 'data-work="book"'));
        $this->assertStringNotContainsString('data-request', $html);
        // Never asked in the request: queued once.
        Bus::assertDispatched(RunNovelCommand::class, fn(RunNovelCommand $job) => $job->artisanCommand === 'books:series-info' && $job->params === ['--series' => 'Skyward']);
        $this->get(route('series.show', ['name' => 'Skyward']))->assertOk();
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
    }

    public function test_with_catalogue_data_the_page_shows_the_reading_order_and_requests_the_missing(): void
    {
        Bus::fake();
        $lib = $this->skywardLibrary();
        $this->refreshed();
        BookSeriesInfo::where('key', 'skyward')->update(['description' => 'Spensa wants to fly.']);
        // Finished reading Skyward? No chapters: "Not started".

        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>Brandon Sanderson</a></p>~', $html);
        // One basis: the rows shown. The catalogue's "4 books" (its main books) is not beside it.
        $this->assertStringNotContainsString('<span class="mono-num">4</span> books', $html);
        $this->assertStringContainsString('<span title="Publication status: complete">Complete</span>', $html);
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">3</span> of <span class="mono-num">8</span> in your library</span>', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">5</span> not in your library</span>', $html);
        $this->assertStringContainsString('Spensa wants to fly.', $html);
        $this->assertStringContainsString('From <a href="https://hardcover.app/series/skyward-brandon-sanderson"', $html);

        // Eight entries in order; Starsight is the library's audiobook; Defiant is missing.
        $this->assertSame(8, substr_count($html, 'data-entry'));
        $this->assertSame(3, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertSame(5, substr_count($html, 'class="series-entry is-missing"'));
        $this->assertStringContainsString('<span class="series-entry-number mono-num" >2.1</span>', $html);
        $request = route('requests.index', ['medium' => 'book', 'q' => 'Defiant Brandon Sanderson']);
        $this->assertStringContainsString('href="' . e($request) . '" class="btn btn-secondary btn-sm series-request" data-request', $html);
        $this->assertStringNotContainsString(e(route('requests.index', ['medium' => 'book', 'q' => 'Starsight Brandon Sanderson'])), $html);
        $this->assertLessThan(strpos($html, '>Cytonic</a>'), strpos($html, 'data-work="audiobook"'));
        // Checked: not queued again.
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    public function test_the_owner_refreshes_and_edits_the_description_a_reader_cannot(): void
    {
        Bus::fake();
        $this->book('Skyward', 'Skyward', 1);
        $this->book('Starsight', 'Skyward', 2);
        SeriesCatalogue::sync();

        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertStringContainsString('id="seriesRefresh"', $html);
        $this->assertStringContainsString('id="seriesEditDescription"', $html);

        $this->post(route('series.refresh'), ['name' => 'skyward'])
            ->assertRedirect(route('series.show', ['name' => 'Skyward']))
            ->assertSessionHas('success', '“Skyward” is being refreshed from Hardcover: reload in a minute.');
        Bus::assertDispatched(RunNovelCommand::class, fn(RunNovelCommand $job) => $job->params === ['--series' => 'Skyward']);

        $this->post(route('series.description'), ['name' => 'Skyward', 'description' => "  Line one.\r\nLine two.  "])->assertRedirect();
        $info = BookSeriesInfo::findByName('Skyward');
        $this->assertSame("Line one.\nLine two.", $info->description);
        $this->assertNotNull($info->description_edited_at);
        $this->assertStringContainsString('Line one.<br />', $this->get(route('series.show', ['name' => 'Skyward']))->getContent());

        $this->post(route('series.description'), ['name' => 'Skyward', 'description' => ''])->assertSessionHas('success', 'Description cleared: the next refresh fills it from Hardcover.');
        $this->assertNull(BookSeriesInfo::findByName('Skyward')->description);
        $this->assertNull(BookSeriesInfo::findByName('Skyward')->description_edited_at);
        $this->post(route('series.refresh'), ['name' => 'Nope'])->assertNotFound();

        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());
        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="seriesRefresh"', $html);
        $this->assertStringNotContainsString('id="seriesEditDescription"', $html);
        $this->post(route('series.description'), ['name' => 'Skyward', 'description' => 'Vandal'])->assertForbidden();
        $this->post(route('series.refresh'), ['name' => 'Skyward'])->assertForbidden();
        $this->assertNull(BookSeriesInfo::findByName('Skyward')->description);
    }

    public function test_the_page_takes_a_fixed_number_of_queries(): void
    {
        Bus::fake();
        $count = function (int $n): int {
            Novel::query()->forceDelete();
            Audiobook::query()->forceDelete();
            for ($i = 1; $i <= $n; $i++) {
                $book = $this->book("Saga Book {$i}", 'Saga', $i);
                $this->audiobook("Saga Book {$i}", $book->id);
                $this->audiobook("Saga Side {$i}", null, ['series' => 'Saga', 'series_index' => $i + 0.5]);
            }
            SeriesCatalogue::sync();
            BookSeriesInfo::query()->update(['checked_at' => now()]);
            $this->get(route('series.show', ['name' => 'Saga']))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('series.show', ['name' => 'Saga']))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $two = $count(2);
        $this->assertSame($two, $count(12));
        $this->assertLessThan(20, $two);
    }

    // --- Books: the series bar, the card and the table -----------------------------------

    public function test_the_books_card_and_table_row_open_the_series_page_and_the_series_view_links_it(): void
    {
        $this->book('Skyward', 'Skyward', 1);
        $this->book('Starsight', 'Skyward', 2);
        $this->book('Cytonic', 'Skyward', 3);
        $this->book('Elantris');
        $page = e(route('series.show', ['name' => 'Skyward']));

        $grid = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'grid', 'sort' => 'name']))->assertOk()->getContent();
        $this->assertStringContainsString('href="' . $page . '" class="lib-tile-link"', $grid);

        $table = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'table', 'sort' => 'name']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($table, '<tr class="lib-series-row" data-series="Skyward">'));
        $this->assertSame(1, substr_count($table, '<div class="novel-row lib-series-row" data-series="Skyward">'));
        $this->assertStringContainsString('<a href="' . $page . '" class="novel-name">Skyward</a>', $table);
        $this->assertStringContainsString('<span class="mono-num">3</span> books', $table);
        $this->assertStringContainsString('0 of 3 finished', $table);
        $this->assertStringNotContainsString('>Starsight</a>', $table);
        $this->assertStringContainsString('>Elantris</a>', $table);
        // Grouped, the table has no Series column: a series is a row.
        $this->assertStringNotContainsString('col-series', $table);
        $this->assertStringNotContainsString('lib-series-under', $table, 'Elantris has no series to name');
        // Sorted by name, the row goes by the series' name: after Elantris (in the table, after the narrow list).
        $tbody = substr($table, strpos($table, '<tbody>'));
        $this->assertLessThan(strpos($tbody, 'data-series="Skyward"'), strpos($tbody, '>Elantris</a>'));

        // A search lists the books themselves, with the Series column.
        $search = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'table', 'search' => 'Star']))->assertOk()->getContent();
        $this->assertStringNotContainsString('lib-series-row', $search);
        $this->assertStringContainsString('>Starsight</a>', $search);
        $this->assertStringContainsString('<th class="col-series">Series</th>', $search);
        $this->assertStringNotContainsString('lib-series-under', $search);

        // The only book of its series here is a row of its own, its series under its title.
        $this->book('Warbreaker', 'Warbreaker Saga', 1);
        $table = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'table', 'sort' => 'name']))->assertOk()->getContent();
        $this->assertStringContainsString('>Warbreaker</a>', $table);
        $this->assertStringContainsString('<span class="lib-series-under"><a href="' . e(route('series.show', ['name' => 'Warbreaker Saga'])) . '" class="lib-series-cell">Warbreaker Saga</a> <span class="mono-num">#1</span></span>', $table);
        $this->assertStringNotContainsString('col-series', $table);

        // The old ?series= view still lists its books, with a link to the page.
        $view = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'table', 'series' => 'Skyward']))->assertOk()->getContent();
        $this->assertStringContainsString('href="' . $page . '" class="btn btn-secondary btn-sm" id="libSeriesPageLink">Series page</a>', $view);
        $this->assertStringContainsString('>Starsight</a>', $view);
        $this->assertStringNotContainsString('lib-series-row', $view);
    }

    // --- Audiobooks: effective series and grouping ----------------------------------

    public function test_the_shelf_groups_a_series_of_two_or_more_and_labels_by_the_effective_series(): void
    {
        $collection = $this->book('Skyward Flight: the Collection', 'Skyward', 2.1);
        $sunreach = $this->audiobook('Sunreach', $collection->id);
        $redawn = $this->audiobook('ReDawn', $collection->id);
        $evershore = $this->audiobook('Evershore', null, ['series' => 'Skyward', 'series_index' => 3.1, 'duration_ms' => 1_800_000]);
        $alone = $this->audiobook('Elantris', null, ['series' => 'Elantris', 'series_index' => 1]);
        DB::table('audiobook_progress')->insert([
            'user_id' => CurrentReader::ownerId(), 'audiobook_id' => $redawn->id, 'position_ms' => 3_600_000, 'speed' => 1,
            'finished_at' => now(), 'updated_at' => now(),
        ]);
        $page = e(route('series.show', ['name' => 'Skyward']));

        $grid = $this->get(route('audiobooks.index', ['view' => 'grid', 'sort' => 'title']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($grid, 'class="ab-item ab-item-series"'));
        $this->assertStringContainsString('<a href="' . $page . '" class="home-tile"', $grid);
        $this->assertStringContainsString('<span class="home-tile-meta ab-tile-series">3 audiobooks · 2 h 30 min</span>', $grid);
        $this->assertStringContainsString('1 of 3 finished', $grid);
        // A one-audiobook series stays a tile, with its label.
        $this->assertStringContainsString('<span class="home-tile-meta ab-tile-series">Elantris #1</span>', $grid);
        $this->assertStringNotContainsString('audiobooks/' . $sunreach->id . '"', $grid);
        // Sorted by title, the series goes by its name: after Elantris.
        $this->assertLessThan(strpos($grid, 'ab-item-series'), strpos($grid, '>Elantris</span>'));

        $table = $this->get(route('audiobooks.index', ['view' => 'table']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($table, '<tr class="ab-series-row" data-series="Skyward">'));
        $this->assertStringContainsString('Series · 3 audiobooks', $table);

        // A search or a chip: every audiobook on its own, with the book's series as its label.
        $search = $this->get(route('audiobooks.index', ['view' => 'grid', 'q' => 'a']))->assertOk()->getContent();
        $this->assertStringNotContainsString('ab-item-series', $search);
        $this->assertStringContainsString('<span class="home-tile-meta ab-tile-series">Skyward #2.1</span>', $search);
        $this->assertStringContainsString('<span class="home-tile-meta ab-tile-series">Skyward #3.1</span>', $search);
        $chip = $this->get(route('audiobooks.index', ['view' => 'table', 'filter' => 'unstarted']))->assertOk()->getContent();
        $this->assertStringNotContainsString('ab-series-row', $chip);

        // The player names the effective series and links its page.
        $this->assertStringContainsString('<a href="' . $page . '" class="ab-series-link"><span data-ab-series>Skyward #2.1</span></a>',
            $this->get(route('audiobooks.show', $sunreach->id))->assertOk()->getContent());
        $this->assertNotNull($evershore);
        $this->assertNotNull($alone);
    }

    public function test_a_standalone_audiobook_is_not_put_under_another_book_of_its_series(): void
    {
        // The files' titles carry the series' name, so they all resemble each other.
        $name = 'The Legends of the First Empire';
        $myth = $this->book('Age of Myth', $name, 1, 'Michael J. Sullivan');
        $own = $this->audiobook('Age of Myth [Dramatized Adaptation]', $myth->id, ['author' => 'Michael J. Sullivan', 'series' => $name, 'series_index' => 1,
            'original_title' => 'Legends of the First Empire 1: Age of Myth (1 of 2)']);
        $legend = $this->audiobook('Age of Legend [Dramatized Adaptation]', null, ['author' => 'Michael J. Sullivan', 'series' => $name, 'series_index' => 4,
            'original_title' => 'The Legends Of The First Empire Age Of Legend']);
        $unnumbered = $this->audiobook('Age of Death (Dramatized Adaptation)', null, ['author' => 'Michael J. Sullivan', 'series' => $name,
            'original_title' => 'The Legends Of The First Empire Age Of Death']);
        // One the library has standalone under the book's own title still joins the book.
        $twin = $this->audiobook('Age of Myth', null, ['author' => 'Michael J. Sullivan', 'series' => $name, 'series_index' => 1]);

        $works = \App\Books\SeriesWorks::load(BookSeriesInfo::keyOf($name));
        $units = array_map(fn(array $u) => [$u['novel']?->id, array_map(fn(Audiobook $a) => $a->id, $u['audiobooks'])], \App\Books\SeriesWorks::units($works['books'], $works['audiobooks']));

        $this->assertEqualsCanonicalizing([[$myth->id, [$own->id, $twin->id]], [null, [$legend->id]], [null, [$unnumbered->id]]],
            array_map(fn(array $u) => [$u[0], collect($u[1])->sort()->values()->all()], $units));

        // On the page each sits on its own row of the reading order.
        Bus::fake();
        $order = $this->storedOrder($name, [[1, 'Age of Myth'], [4, 'Age of Legend'], [5, 'Age of Death']]);
        $order->update(['entries' => array_map(fn(array $e) => ['authors' => ['Michael J. Sullivan']] + $e, $order->entries)]);
        $rows = [];
        foreach (\App\Books\SeriesPage::build($name)['entries'] as $entry) {
            $rows[$entry['title']] = collect($entry['audiobooks'])->map(fn(Audiobook $a) => $a->id)->sort()->values()->all();
        }
        $this->assertSame(['Age of Myth' => [$own->id, $twin->id], 'Age of Legend' => [$legend->id], 'Age of Death' => [$unnumbered->id]], $rows);
    }

    public function test_shelf_pages_count_a_series_as_one_item(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->audiobook(sprintf('Saga %02d', $i), null, ['series' => 'Saga', 'series_index' => $i]);
        }
        for ($i = 1; $i <= 59; $i++) {
            $this->audiobook(sprintf('Single %02d', $i));
        }

        // 1 series + 59 audiobooks = 60 items: one page.
        $html = $this->get(route('audiobooks.index', ['view' => 'grid', 'sort' => 'title']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'ab-item-series'));
        $this->assertSame(59, substr_count($html, '<li class="ab-item">'));
        $this->assertStringNotContainsString('>Next</a>', $html);
        $this->assertStringContainsString('<span class="mono-num">89</span> audiobooks.', $html);

        // Searching: 89 on their own, two pages.
        $this->assertStringContainsString('>Next</a>', $this->get(route('audiobooks.index', ['q' => 's']))->getContent());
    }

    // --- The API -------------------------------------------------------------------------

    public function test_the_api_presents_the_series_with_catalogue_data(): void
    {
        Bus::fake();
        $lib = $this->skywardLibrary();
        $this->refreshed();

        $json = $this->getJson('/api/v1/series?name=skyward')->assertOk()->json('series');

        $this->assertSame(['name', 'author', 'description', 'books_count', 'completed', 'in_library', 'source', 'url', 'entries', 'missing_numbers', 'catalogue_links'], array_keys($json));
        $this->assertSame([], $json['missing_numbers']);
        // Its own Hardcover page, the address of url: the exact record, not a search.
        $this->assertSame([['catalogue' => 'hardcover', 'label' => 'Hardcover', 'url' => $json['url'], 'exact' => true, 'kind' => 'catalogue']], $json['catalogue_links']);
        $this->assertSame(['Skyward', 'Brandon Sanderson', null, 4, true, 3, 'hardcover', 'https://hardcover.app/series/skyward-brandon-sanderson'],
            [$json['name'], $json['author'], $json['description'], $json['books_count'], $json['completed'], $json['in_library'], $json['source'], $json['url']]);
        $this->assertCount(8, $json['entries']);
        $keys = ['position', 'title', 'author', 'year', 'cover_url', 'in_library', 'novel', 'audiobooks', 'request_query'];
        foreach ($json['entries'] as $entry) {
            $this->assertSame($keys, array_keys($entry));
        }
        [$skyward, $starsight, $sunreach] = $json['entries'];

        // The book and its audiobook: exactly the list endpoints' summaries.
        $novels = collect($this->getJson('/api/v1/novels?medium=book')->json('novels'))->keyBy('id');
        $audiobooks = collect($this->getJson('/api/v1/audiobooks')->json('audiobooks'))->keyBy('id');
        $this->assertEquals(1.0, $skyward['position']);
        $this->assertTrue($skyward['in_library']);
        $this->assertSame($novels[$lib['skyward']->id], $skyward['novel']);
        $this->assertSame([$audiobooks[$lib['skywardAudio']->id]], $skyward['audiobooks']);
        $this->assertNull($skyward['request_query']);
        $this->assertSame(2018, $skyward['year']);

        // Only the audiobook: no novel, the audiobook's own cover or the catalogue's.
        $this->assertTrue($starsight['in_library']);
        $this->assertNull($starsight['novel']);
        $this->assertSame([$audiobooks[$lib['starsightAudio']->id]], $starsight['audiobooks']);
        $this->assertNull($starsight['request_query']);
        // The refresh gave it the series' own name (it was "skyward "): one series, one name.
        $this->assertSame(['Skyward', 2], [$audiobooks[$lib['starsightAudio']->id]['series'], $audiobooks[$lib['starsightAudio']->id]['series_index']]);

        // Missing: what to search for.
        $this->assertFalse($sunreach['in_library']);
        $this->assertEquals(2.1, $sunreach['position']);
        $this->assertNull($sunreach['novel']);
        $this->assertSame([], $sunreach['audiobooks']);
        $this->assertSame('Sunreach Brandon Sanderson', $sunreach['request_query']);
        $this->assertSame('Defiant Brandon Sanderson', end($json['entries'])['request_query']);
        $this->assertStringStartsWith('https://', (string) end($json['entries'])['cover_url']);
    }

    public function test_the_api_without_catalogue_data_404_and_422(): void
    {
        Bus::fake();
        $book = $this->book('Hollow Crown', 'The Crowns', 1, 'Jane Doe');
        $abook = $this->audiobook('Second Crown', null, ['series' => 'The Crowns', 'series_index' => 2, 'author' => 'Jane Doe']);

        $json = $this->getJson('/api/v1/series?name=the%20crowns')->assertOk()->json('series');
        $this->assertSame(['The Crowns', 'Jane Doe', null, null, null, 2, null, null],
            [$json['name'], $json['author'], $json['description'], $json['books_count'], $json['completed'], $json['in_library'], $json['source'], $json['url']]);
        // Never checked against Hardcover: a search there for its name, labelled as one.
        $this->assertSame([['catalogue' => 'hardcover', 'label' => 'Search Hardcover', 'url' => 'https://hardcover.app/search?q=The%20Crowns', 'exact' => false, 'kind' => 'catalogue']], $json['catalogue_links']);
        $this->assertSame(['Hollow Crown', 'Second Crown'], array_column($json['entries'], 'title'));
        $this->assertSame($book->id, $json['entries'][0]['novel']['id']);
        $this->assertNull($json['entries'][1]['novel']);
        $this->assertSame($abook->id, $json['entries'][1]['audiobooks'][0]['id']);
        $this->assertEquals(2.0, $json['entries'][1]['position']);

        $this->getJson('/api/v1/series?name=Nothing')->assertNotFound()->assertJson(['message' => 'The library has no book or audiobook of that series.']);
        $this->getJson('/api/v1/series')->assertStatus(422)->assertJsonValidationErrors('name');

        // Sign-in on: any reader with a token; nobody without one.
        $this->enableSignIn();
        $reader = $this->makeReader();
        $this->asNobody()->getJson('/api/v1/series?name=The%20Crowns')->assertUnauthorized();
        $this->asToken($this->tokenFor($reader))->getJson('/api/v1/series?name=The%20Crowns')->assertOk()->assertJsonPath('series.in_library', 2);
    }

    public function test_the_audiobook_api_gives_the_effective_series(): void
    {
        $book = $this->book('Words of Radiance', 'The Stormlight Archive', 2);
        $a = $this->audiobook('Words of Radiance', $book->id);
        $own = $this->audiobook('Edgedancer', $book->id, ['series' => 'Stormlight Novellas', 'series_index' => 2.5]);

        $list = collect($this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
        $this->assertSame(['The Stormlight Archive', 2], [$list[$a->id]['series'], $list[$a->id]['series_index']]);
        // In its book's series, whatever Audible calls it.
        $this->assertSame(['The Stormlight Archive', 2], [$list[$own->id]['series'], $list[$own->id]['series_index']]);
        $lone = $this->audiobook('Edgedancer', null, ['series' => 'Stormlight Novellas', 'series_index' => 2.5]);
        // Without a book: its own.
        $loneJson = collect($this->getJson('/api/v1/audiobooks')->json('audiobooks'))->firstWhere('id', $lone->id);
        $this->assertSame(['Stormlight Novellas', 2.5], [$loneJson['series'], $loneJson['series_index']]);
        $detail = $this->getJson('/api/v1/audiobooks/' . $a->id)->assertOk()->json('audiobook');
        $this->assertSame('The Stormlight Archive', $detail['series']);
        $this->assertEquals(2.0, $detail['series_index']);
    }

    // --- Works the catalogue lists join the series --------------------------------

    /**
     * The owner's library: Starsight and Cytonic in "Skyward" (Calibre), each
     * with an audiobook of no series; the three Skyward Flight novellas as
     * books of no series, their audiobooks under Audible's names.
     */
    private function ownersSkyward(): array
    {
        $starsight = $this->book('Starsight', 'Skyward', 2);
        $cytonic = $this->book('Cytonic', 'Skyward', 3);
        $duo = 'Brandon Sanderson, Janci Patterson';
        $sunreach = $this->book('Sunreach', null, null, $duo);
        $redawn = $this->book('ReDawn', null, null, $duo);
        $evershore = $this->book('Evershore', null, null, $duo);

        return [
            'books' => compact('starsight', 'cytonic', 'sunreach', 'redawn', 'evershore'),
            'audiobooks' => [
                'starsight' => $this->audiobook('Starsight', $starsight->id),
                'cytonic' => $this->audiobook('Cytonic', $cytonic->id),
                'sunreach' => $this->audiobook('Sunreach', $sunreach->id, ['author' => $duo, 'series' => 'The Skyward Series', 'series_index' => 2.1]),
                'evershore' => $this->audiobook('Evershore', $evershore->id, ['author' => $duo, 'series' => 'The Skyward Series', 'series_index' => 3.1]),
                'redawn' => $this->audiobook('ReDawn', $redawn->id, ['author' => $duo, 'series' => 'Skyward Flight', 'series_index' => 2]),
            ],
        ];
    }

    public function test_the_novellas_the_catalogue_lists_join_skyward_with_their_audiobooks(): void
    {
        Bus::fake();
        $lib = $this->ownersSkyward();
        // Before: three series, the novellas missing from Skyward's.
        $this->assertSame(['skyward', 'skyward flight', 'the skyward series'], array_keys(SeriesCatalogue::libraryNames()));

        $this->refreshed();

        // The novellas' books are Skyward 2.1, 2.2, 3.1, from Hardcover; Calibre's two untouched.
        $books = Novel::whereIn('id', collect($lib['books'])->pluck('id'))->get()->keyBy('name');
        foreach (['Sunreach' => 2.1, 'ReDawn' => 2.2, 'Evershore' => 3.1] as $title => $index) {
            $this->assertSame(['Skyward', $index, 'hardcover'], [$books[$title]->series, (float) $books[$title]->series_index, $books[$title]->series_source], $title);
        }
        $this->assertSame(['Skyward', 'calibre'], [$books['Cytonic']->series, $books['Cytonic']->series_source]);
        // Written as the backfill writes: no updated_at.
        $this->assertEquals($lib['books']['sunreach']->updated_at, $books['Sunreach']->updated_at);
        // The audiobooks have books in the series now: their own series is left as it was.
        $this->assertSame('The Skyward Series', $lib['audiobooks']['sunreach']->fresh()->series);

        // The next sync drops Audible's two names: nothing uses them any more.
        $synced = SeriesCatalogue::sync();
        $this->assertSame(2, $synced['deleted']);
        $this->assertSame(['skyward'], BookSeriesInfo::pluck('key')->all());

        // The shelf: ONE Skyward tile of five audiobooks.
        $html = $this->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'ab-item-series'));
        $this->assertStringContainsString('5 audiobooks', $html);
        $this->assertStringNotContainsString('Skyward Flight', $html);
        $this->assertStringNotContainsString('The Skyward Series', $html);

        // The page: all five in the library, each with its Listen link; none to request.
        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        foreach (['Starsight', 'Sunreach', 'ReDawn', 'Cytonic', 'Evershore'] as $title) {
            $this->assertMatchesRegularExpression('#<li class="series-entry is-owned" data-entry\s+data-novel="' . $lib['books'][strtolower($title)]->id . '"#', $html, $title);
            $this->assertStringContainsString('href="' . e(route('audiobooks.show', $lib['audiobooks'][strtolower($title)]->id)) . '" class="series-work" data-work="audiobook"', $html, $title);
            $this->assertStringNotContainsString(e(route('requests.index', ['medium' => 'book', 'q' => "{$title} Brandon Sanderson"])), $html, $title);
        }
        $this->assertSame(5, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertSame(5, substr_count($html, 'data-work="audiobook"'));
    }

    public function test_the_page_and_the_api_count_the_listed_works_before_their_series_is_written(): void
    {
        Bus::fake();
        $lib = $this->ownersSkyward();
        $this->refreshed();
        // As if the novellas had not been adopted yet (the catalogue stored, the series not written).
        DB::table('novels')->whereIn('id', [$lib['books']['sunreach']->id, $lib['books']['redawn']->id, $lib['books']['evershore']->id])
            ->update(['series' => null, 'series_index' => null, 'series_source' => null]);

        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertSame(5, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertSame(5, substr_count($html, 'data-work="audiobook"'));

        $entries = collect($this->getJson('/api/v1/series?name=Skyward')->assertOk()->json('series.entries'))->keyBy('title');
        foreach (['Sunreach' => 2.1, 'ReDawn' => 2.2, 'Evershore' => 3.1] as $title => $position) {
            $this->assertTrue($entries[$title]['in_library'], $title);
            $this->assertSame($lib['books'][strtolower($title)]->id, $entries[$title]['novel']['id'], $title);
            $this->assertSame([$lib['audiobooks'][strtolower($title)]->id], array_column($entries[$title]['audiobooks'], 'id'), $title);
        }
        // Nothing was written by reading.
        $this->assertNull($lib['books']['sunreach']->fresh()->series);

        // A fixed number of statements, however many works the entries' titles bring in.
        $count = function () {
            $this->get(route('series.show', ['name' => 'Skyward']))->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('series.show', ['name' => 'Skyward']))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $before = $count();
        foreach (range(1, 6) as $i) {
            $b = $this->book("Sunreach {$i}", null, null, 'Someone Else');
            $this->audiobook("Evershore {$i}", $b->id, ['author' => 'Someone Else']);
        }
        $this->assertSame($before, $count());
        $this->assertLessThan(20, $before);
    }

    public function test_adoption_leaves_the_owners_and_calibres_series_and_sets_a_lone_audiobooks(): void
    {
        Bus::fake();
        $this->book('Skyward', 'Skyward', 1);
        // The owner said "no series"; Calibre filed it elsewhere: neither moves.
        $mine = $this->book('Sunreach', null, null, 'Brandon Sanderson, Janci Patterson');
        DB::table('novels')->where('id', $mine->id)->update(['series' => '', 'series_source' => 'manual']);
        $calibre = $this->book('ReDawn', 'Skyward Flight', 2, 'Brandon Sanderson, Janci Patterson');
        // The title's guess is weaker: it moves.
        $guess = $this->book('Evershore', 'Evershore', null, 'Brandon Sanderson, Janci Patterson');
        DB::table('novels')->where('id', $guess->id)->update(['series_source' => 'title']);
        // Someone else's "Defiant" stays out.
        $other = $this->book('Defiant', null, null, 'Jane Doe');
        // An audiobook without a book takes the series itself; so does one whose book keeps "no series".
        $lone = $this->audiobook('Starsight');
        $mineAudio = $this->audiobook('Sunreach', $mine->id, ['author' => 'Brandon Sanderson, Janci Patterson']);

        $this->refreshed();

        $this->assertSame(['', 'manual'], [$mine->fresh()->series, $mine->fresh()->series_source]);
        $this->assertSame(['Skyward Flight', 'calibre'], [$calibre->fresh()->series, $calibre->fresh()->series_source]);
        $this->assertSame(['Skyward', 3.1, 'hardcover'], [$guess->fresh()->series, (float) $guess->fresh()->series_index, $guess->fresh()->series_source]);
        $this->assertNull($other->fresh()->series);
        $this->assertSame(['Skyward', 2.0], [$lone->fresh()->series, (float) $lone->fresh()->series_index]);
        $this->assertSame(['Skyward', 2.1], [$mineAudio->fresh()->series, (float) $mineAudio->fresh()->series_index]);
    }

    public function test_a_series_hardcover_knows_under_another_name(): void
    {
        Bus::fake();
        $lib = $this->ownersSkyward();
        SeriesCatalogue::sync();
        $hit = ['data' => ['search' => ['results' => ['hits' => [['document' => [
            'title' => 'Sunreach', 'author_names' => ['Brandon Sanderson', 'Janci Patterson'],
            'featured_series' => ['position' => 2.1, 'series' => ['name' => 'Skyward']],
        ]]]]]]];
        $byName = fn(string $name) => $name === 'Skyward' ? self::skyward() : ['data' => ['series' => []]];

        // "The Skyward Series": Hardcover has no such series; Sunreach is in "Skyward", which the library has.
        $this->fakeHardcover(['data' => ['series' => []]], byName: $byName, search: $hit);
        $info = BookSeriesInfo::findByName('The Skyward Series');
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        // Four calls: the name, the series search (no hit of that name), Sunreach's series, "Skyward".
        Http::assertSentCount(4);

        // The catalogue went to Skyward's row and the novellas joined it; this row is checked and goes next sync.
        $skyward = BookSeriesInfo::findByName('Skyward');
        $this->assertSame(999, (int) $skyward->hardcover_id);
        $this->assertNotNull($info->fresh()->checked_at);
        $this->assertNull($info->fresh()->hardcover_id);
        $this->assertSame(['Skyward', 2.1], [$lib['books']['sunreach']->fresh()->series, (float) $lib['books']['sunreach']->fresh()->series_index]);
        SeriesCatalogue::sync();
        $this->assertSame(['skyward'], BookSeriesInfo::pluck('key')->all());
    }

    public function test_a_series_hardcover_knows_under_another_name_the_library_lacks_keeps_its_own(): void
    {
        Bus::fake();
        $book = $this->book('Sunreach', 'Sunreach Saga', 1, 'Brandon Sanderson, Janci Patterson');
        SeriesCatalogue::sync();
        $hit = ['data' => ['search' => ['results' => ['hits' => [['document' => [
            'title' => 'Sunreach', 'author_names' => ['Brandon Sanderson', 'Janci Patterson'],
            'featured_series' => ['position' => 2.1, 'series' => ['name' => 'Skyward']],
        ]]]]]]];
        $byName = fn(string $name) => $name === 'Skyward' ? self::skyward() : ['data' => ['series' => []]];
        $this->fakeHardcover(['data' => ['series' => []]], byName: $byName, search: $hit);

        $info = BookSeriesInfo::findByName('Sunreach Saga');
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        // This row keeps the library's name and stores the catalogue under it; Calibre's series stays.
        $this->assertSame(['Sunreach Saga', 999], [$info->name, (int) $info->hardcover_id]);
        $this->assertSame('Sunreach Saga', $book->fresh()->series);

        // Neither name known anywhere: checked, false, two calls more at most.
        $this->fakeHardcover(['data' => ['series' => []]]);
        $info->forceFill(['hardcover_id' => null])->save();
        $this->assertFalse(app(SeriesCatalogue::class)->refresh($info));
        Http::assertSentCount(3);
    }

    // --- A name in another case: the series search, never a case-insensitive filter ---

    /** Hardcover's "Star Force Universe" (its real search document's id and name), with no books. */
    private static function starForce(): array
    {
        return ['data' => ['series' => [[
            'id' => 208881, 'name' => 'Star Force Universe', 'slug' => 'star-force-universe-aer-ki-jyr', 'description' => null,
            'books_count' => 0, 'primary_books_count' => 0, 'is_completed' => null, 'author' => ['name' => 'Aer-ki Jyr'], 'book_series' => [],
        ]]]];
    }

    public function test_a_name_in_another_case_is_found_through_the_series_search(): void
    {
        $this->book('Star Force: Origin', 'Star force universe', 1, 'Aer-ki Jyr');
        SeriesCatalogue::sync();
        $info = BookSeriesInfo::findByName('Star force universe');
        $this->fakeHardcover(['data' => ['series' => []]], [
            ['id' => '1', 'name' => 'Star Force', 'books_count' => 3],
            ['id' => '208881', 'name' => 'Star Force Universe', 'books_count' => 0, 'primary_books_count' => 0, 'author_name' => 'Aer-ki Jyr', 'slug' => 'star-force-universe-aer-ki-jyr'],
            ['id' => '208881', 'name' => 'Star Force Universe'],
        ], self::starForce());

        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        $this->assertSame([208881, 'hardcover', 'Aer-ki Jyr'], [(int) $info->hardcover_id, $info->source, $info->author]);
        $this->assertNotNull($info->checked_at);
        // Three calls: the exact name, the series search, the hit of that name read by its id (once).
        Http::assertSentCount(3);
        Http::assertSent(fn(HttpRequest $r) => str_contains($r->data()['query'], 'query_type: "Series"') && $r->data()['variables']['q'] === 'Star force universe');
        Http::assertSent(fn(HttpRequest $r) => str_contains($r->data()['query'], '{id: {_in: $ids}}') && $r->data()['variables'] === ['ids' => [208881]]);
        $this->assertNoIlikeSent();
    }

    public function test_a_search_hit_of_another_series_is_not_taken(): void
    {
        $this->book('Skyward', 'skyward', 1);
        SeriesCatalogue::sync();
        $info = BookSeriesInfo::findByName('Skyward');
        // Searching "skyward" finds "Skyward Flight" only: not this series.
        $this->fakeHardcover(['data' => ['series' => []]], [['id' => '555', 'name' => 'Skyward Flight', 'books_count' => 3]], self::skyward());

        $this->assertSame([], app(SeriesCatalogue::class)->fetch('skyward'));
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->data()['query'], '_in: $ids'));

        $this->assertFalse(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        $this->assertNotNull($info->checked_at);
        $this->assertNull($info->source);
        $this->assertNull($info->hardcover_id);
        $this->assertNoIlikeSent();

        // The search failing is "could not be asked": nothing changes.
        $info->forceFill(['checked_at' => null])->save();
        $this->fakeHardcover(['data' => ['series' => []]], 403);
        $this->assertNull(app(SeriesCatalogue::class)->refresh($info));
        $this->assertNull($info->fresh()->checked_at);
    }

    public function test_the_command_counts_names_hardcover_lacks_as_not_known_and_goes_on(): void
    {
        $names = ['Alpha Saga', 'Beta Saga', 'Gamma Saga', 'Delta Saga', 'Epsilon Saga'];
        foreach ($names as $name) {
            $this->book("{$name} One", $name, 1, 'Jane Doe');
        }
        SeriesCatalogue::sync();
        // No exact name; the series search finds others' series only.
        $this->fakeHardcover(['data' => ['series' => []]], [['id' => '42', 'name' => 'Saga', 'books_count' => 12]]);

        $this->artisan('books:series-info', ['--limit' => 10])->assertSuccessful()
            ->expectsOutputToContain('Hardcover: 5 series asked, 0 found, 5 not known there, 0 could not be asked.')
            ->doesntExpectOutputToContain('stopping');
        $this->assertSame(0, BookSeriesInfo::whereNull('checked_at')->count());
        $this->assertNoIlikeSent();
    }

    // --- Gaps: the numbers no book holds ------------------------------------------

    public function test_a_series_without_a_catalogue_list_shows_its_gaps(): void
    {
        Bus::fake();
        foreach ([1, 2, 5] as $n) {
            $this->book("Star Force {$n}", 'Star Force Universe', $n, 'Aer-ki Jyr');
        }

        $html = $this->get(route('series.show', ['name' => 'Star Force Universe']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-gap='));
        $this->assertStringContainsString('<li class="series-entry is-gap" data-gap="3-4">', $html);
        $this->assertStringContainsString('<span class="series-entry-number mono-num">3–4</span>', $html);
        $this->assertStringContainsString('<h3 class="series-entry-title">Books 3–4</h3>', $html);
        $this->assertStringContainsString('<span class="series-entry-state">2 books not in the library</span>', $html);
        $look = e(route('requests.index', ['medium' => 'book', 'q' => 'Star Force Universe Aer-ki Jyr']));
        $this->assertStringContainsString('<a href="' . $look . '" class="btn btn-secondary btn-sm series-request" data-gap-search>Look for them<span class="visually-hidden">: books 3 to 4 of Star Force Universe</span></a>', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">2</span> not in your library</span>', $html);
        $this->assertStringContainsString("Gaps are worked out from the book numbers: no catalogue lists this series' books.", $html);
        $this->assertStringContainsString('id="seriesGapsNote"', $html);
        $this->assertStringNotContainsString("in Hardcover's list", $html);
        // Between book 2 and book 5; the books' own rows as before.
        $this->assertLessThan(strpos($html, 'data-gap="3-4"'), strpos($html, '>Star Force 2</a>'));
        $this->assertLessThan(strpos($html, '>Star Force 5</a>'), strpos($html, 'data-gap="3-4"'));
        $this->assertSame(3, substr_count($html, 'class="series-entry is-owned"'));

        $json = $this->getJson('/api/v1/series?name=Star%20Force%20Universe')->assertOk()->json('series');
        $this->assertSame([['from' => 3, 'to' => 4, 'count' => 2]], $json['missing_numbers']);
        $this->assertCount(3, $json['entries']);
        foreach ($json['entries'] as $entry) {
            $this->assertSame(['position', 'title', 'author', 'year', 'cover_url', 'in_library', 'novel', 'audiobooks', 'request_query'], array_keys($entry));
        }

        // One number missing, no author: "Book 2", Look for it, the number in the search.
        $this->book('Lone 1', 'Lone Gap', 1, null);
        $this->book('Lone 3', 'Lone Gap', 3, null);
        $html = $this->get(route('series.show', ['name' => 'Lone Gap']))->assertOk()->getContent();
        $this->assertStringContainsString('<li class="series-entry is-gap" data-gap="2-2">', $html);
        $this->assertStringContainsString('<h3 class="series-entry-title">Book 2</h3>', $html);
        $this->assertStringContainsString('<span class="series-entry-state">Not in the library</span>', $html);
        $this->assertStringContainsString('<a href="' . e(route('requests.index', ['medium' => 'book', 'q' => 'Lone Gap 2'])) . '" class="btn btn-secondary btn-sm series-request" data-gap-search>Look for it<span class="visually-hidden">: book 2 of Lone Gap</span></a>', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">1</span> not in your library</span>', $html);
    }

    public function test_a_series_with_every_number_has_no_gap(): void
    {
        Bus::fake();
        foreach ([1, 2, 3] as $n) {
            $this->book("Whole {$n}", 'Whole Saga', $n, 'Jane Doe');
        }

        $html = $this->get(route('series.show', ['name' => 'Whole Saga']))->assertOk()->getContent();
        $this->assertStringNotContainsString('is-gap', $html);
        $this->assertStringNotContainsString('data-gap-search', $html);
        $this->assertStringNotContainsString('id="seriesMissing"', $html);
        $this->assertStringNotContainsString('id="seriesGapsNote"', $html);

        $json = $this->getJson('/api/v1/series?name=Whole%20Saga')->assertOk()->json('series');
        $this->assertSame([], $json['missing_numbers']);
        $this->assertSame(['Whole 1', 'Whole 2', 'Whole 3'], array_column($json['entries'], 'title'));
    }

    public function test_the_catalogues_missing_books_are_not_gaps(): void
    {
        Bus::fake();
        $this->book('Listed One', 'Listed Saga', 1, 'Jane Doe');
        $this->book('Listed Five', 'Listed Saga', 5, 'Jane Doe');
        SeriesCatalogue::sync();
        $titles = [1 => 'Listed One', 2 => 'Listed Two', 3 => 'Listed Three', 4 => 'Listed Four', 5 => 'Listed Five'];
        $entries = [];
        foreach ($titles as $n => $title) {
            $entries[] = ['position' => (float) $n, 'title' => $title, 'authors' => ['Jane Doe'], 'year' => null, 'cover_url' => null,
                'hardcover_book_id' => 100 + $n, 'hardcover_slug' => 'listed-' . $n];
        }
        BookSeriesInfo::where('key', 'listed saga')->first()->forceFill(['entries' => $entries, 'checked_at' => now(), 'source' => 'hardcover'])->save();

        $html = $this->get(route('series.show', ['name' => 'Listed Saga']))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'class="series-entry is-missing"'));
        $this->assertSame(2, substr_count($html, 'class="series-entry is-owned"'));
        foreach (['Listed Two', 'Listed Three', 'Listed Four'] as $title) {
            $this->assertStringContainsString(e(route('requests.index', ['medium' => 'book', 'q' => "{$title} Jane Doe"])), $html, $title);
        }
        $this->assertStringNotContainsString('is-gap', $html);
        $this->assertStringNotContainsString('id="seriesGapsNote"', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">3</span> not in your library</span>', $html);
        $this->assertSame([], $this->getJson('/api/v1/series?name=Listed%20Saga')->assertOk()->json('series.missing_numbers'));

        // A library book past the list (7): 6 is a gap, and the note says the list was looked at.
        $this->book('Listed Seven', 'Listed Saga', 7, 'Jane Doe');
        $html = $this->get(route('series.show', ['name' => 'Listed Saga']))->assertOk()->getContent();
        $this->assertStringContainsString('<li class="series-entry is-gap" data-gap="6-6">', $html);
        $this->assertStringContainsString("A gap is a number no book has, in the library or in Hardcover's list, so its title is not known.", $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">4</span> not in your library</span>', $html);

        // Hardcover not set up: the note cannot speak of its list.
        config(['novarr.books.hardcover_token' => '']);
        $html = $this->get(route('series.show', ['name' => 'Listed Saga']))->assertOk()->getContent();
        $this->assertStringContainsString("Gaps are worked out from the book numbers: no catalogue lists this series' books.", $html);
    }

    // --- The owner's book list -----------------------------------------------------

    public function test_the_owner_gives_a_series_its_book_list(): void
    {
        Bus::fake();
        $this->book('Origin', 'Star Force Universe', 1, 'Aer-ki Jyr');
        $this->book('Exodus', 'Star Force Universe', 2, 'Aer-ki Jyr');
        $this->book('Fifth Book', 'Star Force Universe', 5, 'Aer-ki Jyr');
        $list = "1. Origin\n2. Exodus\n3. Third Book\n4. Fourth Book\n5. Fifth Book\n6. Sixth Book";

        $this->post(route('series.entries'), ['name' => 'star force universe', 'entries' => $list])
            ->assertRedirect(route('series.show', ['name' => 'Star Force Universe']))
            ->assertSessionHas('success', 'Book list saved: 6 books.');
        $info = BookSeriesInfo::findByName('Star Force Universe');
        $this->assertNotNull($info->entries_edited_at);
        // The list is the owner's by entries_edited_at alone: the row's source is not touched.
        $this->assertSame([6, null], [$info->books_count, $info->source]);
        // Stored as JSON: 3.0 reads back as 3, as the catalogue's positions do.
        $this->assertEquals(['position' => 3.0, 'title' => 'Third Book', 'authors' => ['Aer-ki Jyr'], 'year' => null, 'cover_url' => null], $info->entries[2]);
        $this->assertSame(['position', 'title', 'authors', 'year', 'cover_url'], array_keys($info->entries[2]));
        $this->assertCount(6, $info->entries);

        $html = $this->get(route('series.show', ['name' => 'Star Force Universe']))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertSame(3, substr_count($html, 'class="series-entry is-missing"'));
        foreach (['Third Book', 'Fourth Book', 'Sixth Book'] as $title) {
            $this->assertStringContainsString(e(route('requests.index', ['medium' => 'book', 'q' => "{$title} Aer-ki Jyr"])), $html, $title);
        }
        $this->assertStringNotContainsString('is-gap', $html);
        $this->assertStringNotContainsString('id="seriesGapsNote"', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">3</span> not in your library</span>', $html);
        $this->assertStringContainsString('<p class="series-source" id="seriesListSource">Book list by the owner</p>', $html);
        $this->assertStringContainsString('<details class="series-edit" id="seriesEditEntries">', $html);
        $this->assertStringContainsString('>' . e($list) . '</textarea>', $html);
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">3</span> of <span class="mono-num">6</span> in your library</span>', $html);

        // A reader: no form, and the route is the owner's.
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());
        $html = $this->get(route('series.show', ['name' => 'Star Force Universe']))->assertOk()->getContent();
        $this->assertStringNotContainsString('seriesEditEntries', $html);
        $this->assertStringContainsString('id="seriesListSource"', $html);
        $this->post(route('series.entries'), ['name' => 'Star Force Universe', 'entries' => '1. Vandal'])->assertForbidden();
        $this->assertCount(6, BookSeriesInfo::findByName('Star Force Universe')->entries);
    }

    public function test_a_refresh_keeps_the_owners_list_and_clearing_it_takes_hardcovers_again(): void
    {
        Bus::fake();
        $this->book('Skyward', 'Skyward', 1);
        $this->post(route('series.entries'), ['name' => 'Skyward', 'entries' => "1. Skyward\n3. Ghostly Tale"])->assertSessionHas('success', 'Book list saved: 2 books.');
        // The owner's list names no work: nothing joins the series by it.
        $other = $this->book('Ghostly Tale', null, null);

        $answer = self::skyward();
        $answer['data']['series'][0]['description'] = 'Hardcover says this.';
        $this->fakeHardcover($answer);
        $info = BookSeriesInfo::findByName('Skyward');
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        $this->assertSame(['Skyward', 'Ghostly Tale'], array_column($info->entries, 'title'));
        $this->assertSame(2, $info->books_count);
        $this->assertSame(['Hardcover says this.', 'Brandon Sanderson', 999], [$info->description, $info->author, (int) $info->hardcover_id]);
        $this->assertNotNull($info->entries_edited_at);
        $this->assertNull($other->fresh()->series);

        // Number 2 is a gap of the owner's list; with a Hardcover source both owner's words are named.
        BookSeriesInfo::where('id', $info->id)->update(['source' => 'hardcover', 'description_edited_at' => now()]);
        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        // The library's "Ghostly Tale" (no series) is not shown as the list's entry either.
        $this->assertSame(1, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertStringContainsString(e(route('requests.index', ['medium' => 'book', 'q' => 'Ghostly Tale Brandon Sanderson'])), $html);
        $this->assertStringContainsString('<li class="series-entry is-gap" data-gap="2-2">', $html);
        $this->assertStringContainsString('A gap is a number no book has, in the library or in the book list, so its title is not known.', $html);
        $this->assertStringContainsString('>Hardcover</a> · description by the owner · book list by the owner</p>', $html);
        $this->assertStringNotContainsString('id="seriesListSource"', $html);

        // Cleared: the owner's count goes too, and the next refresh stores Hardcover's list.
        $this->post(route('series.entries'), ['name' => 'Skyward', 'entries' => "  \n "])
            ->assertRedirect(route('series.show', ['name' => 'Skyward']))
            ->assertSessionHas('success', 'Book list cleared: the next refresh takes Hardcover\'s.');
        $info->refresh();
        $this->assertSame([null, null, null], [$info->entries, $info->entries_edited_at, $info->books_count]);
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        $this->assertSame(4, $info->books_count);
        $this->assertCount(8, $info->entries);

        // Clearing Hardcover's list (not the owner's) leaves its book count; without Hardcover the word is shorter.
        config(['novarr.books.hardcover_token' => '']);
        $this->post(route('series.entries'), ['name' => 'Skyward', 'entries' => ''])->assertSessionHas('success', 'Book list cleared.');
        $this->assertSame([null, 4], [$info->fresh()->entries, $info->fresh()->books_count]);
    }

    public function test_sync_keeps_a_row_with_the_owners_list_or_description_when_its_series_leaves(): void
    {
        $listed = $this->book('Listed', 'Listed Saga', 1);
        $described = $this->book('Described', 'Described Saga', 1);
        $plain = $this->book('Plain', 'Plain Saga', 1);
        SeriesCatalogue::sync();
        BookSeriesInfo::where('key', 'listed saga')->update(['entries' => json_encode([['position' => 1.0, 'title' => 'Listed', 'authors' => [], 'year' => null, 'cover_url' => null]]), 'entries_edited_at' => now()]);
        BookSeriesInfo::where('key', 'described saga')->update(['description' => 'Mine', 'description_edited_at' => now()]);
        foreach ([$listed, $described, $plain] as $book) {
            $book->update(['series' => null]);
        }

        $this->assertSame(1, SeriesCatalogue::sync()['deleted']);
        $this->assertSame(['described saga', 'listed saga'], BookSeriesInfo::orderBy('key')->pluck('key')->all());
    }
    // --- The series page's rows and its line ---------------------------------------

    public function test_an_entry_listed_twice_is_one_row_and_the_line_counts_it_once(): void
    {
        Bus::fake();
        $first = $this->book('Sunreach', null, null, 'Brandon Sanderson, Janci Patterson');
        $second = $this->book('Sunreach', null, null, 'Brandon Sanderson, Janci Patterson');
        $this->book('Skyward', 'Skyward', 1);
        $this->storedOrder('Skyward', [[1, 'Skyward'], [2, 'Starsight'], [2.1, 'Sunreach']]);
        BookSeriesInfo::where('key', 'skyward')->update(['entries' => json_encode([
            ['position' => 1, 'title' => 'Skyward', 'authors' => ['Brandon Sanderson'], 'year' => null, 'cover_url' => null],
            ['position' => 2, 'title' => 'Starsight', 'authors' => ['Brandon Sanderson'], 'year' => null, 'cover_url' => null],
            ['position' => 2.1, 'title' => 'Sunreach', 'authors' => ['Brandon Sanderson', 'Janci Patterson'], 'year' => null, 'cover_url' => null],
        ]), 'completed' => true, 'books_count' => 2]);

        // The API: both copies, as before (an entry takes one book; the other is listed on its own).
        $json = $this->getJson('/api/v1/series?name=Skyward')->assertOk()->json('series');
        $this->assertSame([1.0, 2.0, 2.1, 2.1], array_map('floatval', array_column($json['entries'], 'position')));
        $this->assertSame([3, 2], [$json['in_library'], $json['books_count']]);

        // The page: one 2.1 row with both books, counted once.
        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertSame(3, substr_count($html, 'data-entry'));
        $this->assertSame(1, substr_count($html, '<span class="series-entry-number mono-num" >2.1</span>'));
        $this->assertStringContainsString('href="' . route('novels.show', $first->id) . '" class="series-work" data-work="book"', $html);
        $this->assertStringContainsString('href="' . route('novels.show', $second->id) . '" class="series-work" data-work="book"', $html);
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">2</span> of <span class="mono-num">3</span> in your library</span>', $html);
        $this->assertStringContainsString('<span id="seriesMissing"><span class="mono-num">1</span> not in your library</span>', $html);
        $this->assertStringNotContainsString('<span class="mono-num">2</span> books', $html);
    }

    public function test_no_description_leaves_no_gap_above_the_source_line(): void
    {
        Bus::fake();
        $this->book('Skyward', 'Skyward', 1);
        $this->storedOrder('Skyward', [[1, 'Skyward']]);
        BookSeriesInfo::where('key', 'skyward')->update(['hardcover_slug' => 'skyward-brandon-sanderson']);

        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="seriesDescription"', $html);
        $this->assertMatchesRegularExpression('#<header class="page-head series-head\s+is-tight\s*">#', $html);
        $this->assertStringContainsString('id="seriesSource"', $html);

        BookSeriesInfo::where('key', 'skyward')->update(['description' => 'Spensa wants to fly.']);
        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertStringNotContainsString('is-tight', $html);
    }

    // --- The book page's series line ---------------------------------------------

    /** A stored catalogue reading order for $name: [position, title] pairs, by Brandon Sanderson. */
    private function storedOrder(string $name, array $entries): BookSeriesInfo
    {
        return BookSeriesInfo::create([
            'key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'source' => BookSeriesInfo::SOURCE_HARDCOVER, 'checked_at' => now(),
            'entries' => array_map(fn(array $e) => ['position' => $e[0], 'title' => $e[1], 'authors' => ['Brandon Sanderson'], 'year' => null, 'cover_url' => null], $entries),
        ]);
    }

    public function test_a_book_with_its_own_series_keeps_its_line(): void
    {
        $one = $this->book('Skyward', 'Skyward', 1);
        $two = $this->book('Starsight', 'Skyward', 2);
        // Another stored list naming it changes nothing: its own series wins.
        $this->storedOrder('Cytoverse', [[1, 'Starsight']]);

        $html = $this->get(route('novels.show', $two->id))->assertOk()->getContent();
        $this->assertStringContainsString('Book 2 of', $html);
        $this->assertStringContainsString('href="' . e(route('series.show', ['name' => 'Skyward'])) . '" class="nv-series-link">Skyward</a>', $html);
        $this->assertStringContainsString('href="' . route('novels.show', $one->id) . '" class="nv-series-step" rel="prev"', $html);
        $this->assertStringNotContainsString('Cytoverse', $html);
    }

    public function test_a_book_without_a_series_takes_the_one_stored_reading_order_that_lists_it(): void
    {
        $skyward = $this->book('Skyward', 'Skyward', 1);
        $cytonic = $this->book('Cytonic', 'Skyward', 3);
        $defiant = $this->book('Defiant');
        $this->storedOrder('Skyward', [[1, 'Skyward'], [2, 'Starsight'], [3, 'Cytonic'], [4, 'Defiant']]);

        $html = $this->get(route('novels.show', $defiant->id))->assertOk()->getContent();
        $this->assertStringContainsString('Book 4 of', $html);
        $this->assertStringContainsString('href="' . e(route('series.show', ['name' => 'Skyward'])) . '" class="nv-series-link">Skyward</a>', $html);
        // The neighbour in the library (3); none after it.
        $this->assertStringContainsString('href="' . route('novels.show', $cytonic->id) . '" class="nv-series-step" rel="prev"', $html);
        $this->assertStringNotContainsString('rel="next"', $html);
        // The series page it links to lists it.
        $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()
            ->assertSee('href="' . e(route('novels.show', $defiant->id)) . '"', false);
        $this->assertStringContainsString('href="' . route('novels.show', $skyward->id) . '"', $this->get(route('novels.show', $cytonic->id))->getContent());
        // Nothing was written by reading.
        $this->assertNull($defiant->fresh()->series);

        // The owner's own list adopts nothing (as on the series page): no line.
        BookSeriesInfo::where('key', 'skyward')->update(['entries_edited_at' => now()]);
        $this->get(route('novels.show', $defiant->id))->assertOk()->assertDontSee('nv-series-link', false);
    }

    public function test_a_book_no_list_or_two_lists_name_has_no_series_line(): void
    {
        $alone = $this->book('Warbreaker');
        $this->get(route('novels.show', $alone->id))->assertOk()->assertDontSee('nv-series', false);

        // Someone else's book of the same title is not listed.
        $this->storedOrder('Skyward', [[4, 'Defiant']]);
        $other = $this->book('Defiant', null, null, 'Jane Doe');
        $this->get(route('novels.show', $other->id))->assertOk()->assertDontSee('nv-series', false);

        // Two stored lists name it: no guess.
        $this->storedOrder('Cosmere', [[7, 'Warbreaker']]);
        $this->storedOrder('Warbreaker Duology', [[1, 'Warbreaker']]);
        $this->get(route('novels.show', $alone->id))->assertOk()->assertDontSee('nv-series', false);

        // The owner's "no series" stays so.
        $mine = $this->book('Defiant');
        DB::table('novels')->where('id', $mine->id)->update(['series' => '', 'series_source' => 'manual']);
        $this->get(route('novels.show', $mine->id))->assertOk()->assertDontSee('nv-series', false);
    }
}
