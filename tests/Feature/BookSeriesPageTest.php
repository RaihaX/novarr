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

    /** Hardcover answers $eq to the exact-name query and $ilike to the retry (a status code: that failure). */
    private function fakeHardcover(array|int $eq, array|int $ilike = ['data' => ['series' => []]], ?callable $byName = null, array $search = ['data' => ['search' => ['results' => ['hits' => []]]]]): void
    {
        // A fresh fake each time (stubs would add up), and no day's cache of the last answers.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Cache::flush();
        Cache::put('dashboard_attention', [], 900);
        Http::fake(['api.hardcover.app/*' => function (HttpRequest $request) use ($eq, $ilike, $byName, $search) {
            $query = (string) ($request->data()['query'] ?? '');
            if (str_contains($query, 'search(')) {
                return Http::response($search);
            }
            // $byName: the answer for a series name (the _eq query), when given.
            if ($byName !== null && !str_contains($query, '_ilike')) {
                return Http::response($byName((string) ($request->data()['variables']['name'] ?? '')));
            }
            $answer = str_contains($query, '_ilike') ? $ilike : $eq;

            return is_int($answer) ? Http::response('nope', $answer) : Http::response($answer);
        }]);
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
        $this->assertSame(['En Defensa del Elíseo', 'Skyward', 'Starsight', 'Sunreach', 'ReDawn', 'Cytonic', 'Evershore', 'Hyperthief', 'Defiant'],
            array_column($info->entries, 'title'));
        Http::assertSent(fn(HttpRequest $r) => $r->data()['variables'] === ['name' => 'Skyward'] && str_contains($r->data()['query'], '{_eq: $name}'));
    }

    public function test_refresh_tries_ignoring_case_marks_unknown_series_checked_and_leaves_a_failure_alone(): void
    {
        $this->book('Skyward', 'skyward', 1);
        SeriesCatalogue::sync();
        $info = BookSeriesInfo::findByName('Skyward');

        // _eq finds nothing for "skyward"; _ilike finds it.
        $this->fakeHardcover(['data' => ['series' => []]], self::skyward());
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $this->assertSame(4, $info->fresh()->books_count);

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
        $this->assertMatchesRegularExpression('#<span class="mono-num">3</span> in your library#', $html);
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
        $this->assertStringContainsString('<p class="series-author mb-0">Brandon Sanderson</p>', $html);
        $this->assertMatchesRegularExpression('#<span class="mono-num">4</span> books</span>#', $html);
        $this->assertStringContainsString('<span>Complete</span>', $html);
        $this->assertMatchesRegularExpression('#<span class="mono-num">3</span> in your library#', $html);
        $this->assertStringContainsString('Spensa wants to fly.', $html);
        $this->assertStringContainsString('From <a href="https://hardcover.app/series/skyward-brandon-sanderson"', $html);

        // Nine entries in order; Starsight is the library's audiobook; Defiant is missing.
        $this->assertSame(9, substr_count($html, 'data-entry'));
        $this->assertSame(3, substr_count($html, 'class="series-entry is-owned"'));
        $this->assertSame(6, substr_count($html, 'class="series-entry is-missing"'));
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

        $this->assertSame(['name', 'author', 'description', 'books_count', 'completed', 'in_library', 'source', 'url', 'entries'], array_keys($json));
        $this->assertSame(['Skyward', 'Brandon Sanderson', null, 4, true, 3, 'hardcover', 'https://hardcover.app/series/skyward-brandon-sanderson'],
            [$json['name'], $json['author'], $json['description'], $json['books_count'], $json['completed'], $json['in_library'], $json['source'], $json['url']]);
        $this->assertCount(9, $json['entries']);
        $keys = ['position', 'title', 'author', 'year', 'cover_url', 'in_library', 'novel', 'audiobooks', 'request_query'];
        foreach ($json['entries'] as $entry) {
            $this->assertSame($keys, array_keys($entry));
        }
        [$elysium, $skyward, $starsight] = $json['entries'];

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
        $this->assertFalse($elysium['in_library']);
        $this->assertEquals(0.5, $elysium['position']);
        $this->assertNull($elysium['novel']);
        $this->assertSame([], $elysium['audiobooks']);
        $this->assertSame('En Defensa del Elíseo Brandon Sanderson', $elysium['request_query']);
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
        $this->fakeHardcover(['data' => ['series' => []]], ['data' => ['series' => []]], $byName, $hit);
        $info = BookSeriesInfo::findByName('The Skyward Series');
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        // Four calls: the name, ignoring case, Sunreach's series, "Skyward".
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
        $this->fakeHardcover(['data' => ['series' => []]], ['data' => ['series' => []]], $byName, $hit);

        $info = BookSeriesInfo::findByName('Sunreach Saga');
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($info));
        $info->refresh();
        // This row keeps the library's name and stores the catalogue under it; Calibre's series stays.
        $this->assertSame(['Sunreach Saga', 999], [$info->name, (int) $info->hardcover_id]);
        $this->assertSame('Sunreach Saga', $book->fresh()->series);

        // Neither name known anywhere: checked, false, two calls more at most.
        $this->fakeHardcover(['data' => ['series' => []]], ['data' => ['series' => []]], null, ['data' => ['search' => ['results' => ['hits' => []]]]]);
        $info->forceFill(['hardcover_id' => null])->save();
        $this->assertFalse(app(SeriesCatalogue::class)->refresh($info));
        Http::assertSentCount(3);
    }
}
