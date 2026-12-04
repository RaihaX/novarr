<?php

namespace Tests\Feature;

use App\Books\BookGenres;
use App\Books\HardcoverCharts;
use App\Jobs\FindRequestCandidates;
use App\Novel;
use App\NovelRequest;
use App\Scraping\Fetcher;
use App\Services\Discover;
use App\Services\Requests\RequestBrowse;
use App\Services\Requests\RequestSearch;
use App\Sources\BookCatalogueSource;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeFetcher;
use Tests\Support\FakeRequestSource;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Discover → Books by shelf and genre with a Hardcover token (App\Books\
 * HardcoverCharts): the charts' order and names, Trending now and New &
 * popular of a genre (Hardcover's GraphQL faked: books_trending, the rows
 * by ids and the rows by a where-expression), the fallback to Open Library,
 * requesting from these charts, the caches and `books:charts`.
 *
 * The fake's trending month: Mind Thriller (Thriller, Psychology), Dragon
 * Trend (Fantasy), Carl Crawl (Mystery fifth), Brain Book (Psychology,
 * Nonfiction), No Tags, Empty Tags, then 244 horror books: 250 ids, so
 * three calls of ids and three of rows. Its New & popular answer, whatever
 * the genre: New Dragon (Fantasy), Dragon Trend again, New History.
 */
class HardcoverChartsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $readerToken;

    /** Hardcover's (Open Library's) answers fail when true. */
    private bool $hardcoverDown = false;

    private bool $openLibraryDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        config([
            'novarr.books.sources' => ['google', 'openlibrary', 'hardcover'],
            'novarr.books.hardcover_token' => 'Bearer test-token',
            'novarr.books.hardcover_interval_ms' => 0,
        ]);
        $this->enableSignIn();
        $this->readerToken = $this->tokenFor($this->makeReader());
        $this->travelTo(now()->setDate(2026, 12, 4));
        $this->fake();
    }

    protected function tearDown(): void
    {
        FakeRequestSource::reset();
        parent::tearDown();
    }

    private static function tags(string ...$slugs): array
    {
        $count = 100;

        return array_map(function (string $slug) use (&$count) {
            $count -= 5;

            return ['tag' => ucfirst($slug), 'count' => $count, 'tagSlug' => $slug, 'category' => 'Genre'];
        }, $slugs);
    }

    private static function row(int $id, string $title, ?array $genres, int $year = 2026): array
    {
        $slug = strtolower(str_replace(' ', '-', $title));

        return [
            'id' => $id, 'title' => $title, 'subtitle' => null, 'slug' => $slug, 'release_year' => $year, 'release_date' => "{$year}-03-01",
            'description' => "About {$title}.", 'users_count' => 1000 - $id, 'rating' => 4.2,
            'image' => ['url' => "https://assets.hardcover.app/{$slug}.jpg"], 'contributions' => [['author' => ['name' => 'Writer ' . $id]]],
            'genres' => $genres,
        ];
    }

    /** @return array<int, array> the trending month's rows by id, in trending order */
    private static function trending(): array
    {
        $rows = [
            3 => self::row(3, 'Mind Thriller', self::tags('thriller', 'psychology', 'fiction')),
            1 => self::row(1, 'Dragon Trend', self::tags('fantasy', 'romance', 'fiction')),
            2 => self::row(2, 'Carl Crawl', self::tags('fantasy', 'science-fiction', 'litrpg', 'humor', 'mystery')),
            4 => self::row(4, 'Brain Book', self::tags('psychology', 'nonfiction', 'science')),
            5 => self::row(5, 'No Tags', null),
            6 => self::row(6, 'Empty Tags', []),
        ];
        for ($id = 100; $id < 344; $id++) {
            $rows[$id] = self::row($id, "Horror {$id}", self::tags('horror', 'fiction'), 2019);
        }

        return $rows;
    }

    private static function newRows(): array
    {
        return [
            self::row(10, 'New Dragon', self::tags('fantasy', 'fiction')),
            self::row(1, 'Dragon Trend', self::tags('fantasy', 'romance', 'fiction')),
            self::row(11, 'New History', self::tags('history', 'nonfiction')),
        ];
    }

    private function fake(): void
    {
        Http::fake(function (ClientRequest $r) {
            if ($this->openLibraryDown && str_contains($r->url(), 'openlibrary.org')) {
                return Http::response('down', 500);
            }
            if (str_contains($r->url(), 'openlibrary.org/search.json')) {
                return Http::response(['numFound' => 1, 'docs' => [['key' => '/works/OL5W', 'title' => 'Open Library ' . $r['sort'], 'author_name' => ['Old Writer'], 'first_publish_year' => 1990]]]);
            }
            if (str_contains($r->url(), 'openlibrary.org')) {
                return Http::response(['works' => []]);
            }
            if ($this->hardcoverDown) {
                return Http::response('down', 503);
            }
            $query = (string) $r['query'];
            $vars = (array) $r['variables'];
            if (str_contains($query, 'books_trending')) {
                $ids = array_slice(array_keys(self::trending()), (int) $vars['offset'], (int) $vars['limit']);

                return Http::response(['data' => ['books_trending' => ['ids' => $ids, 'error' => null]]]);
            }
            if (str_contains($query, 'books_bool_exp')) {
                return Http::response(['data' => ['books' => self::newRows()]]);
            }
            $all = self::trending();
            // In no particular order, as Hardcover answers.
            $rows = array_values(array_filter(array_map(fn($id) => $all[$id] ?? null, array_reverse((array) $vars['ids']))));

            return Http::response(['data' => ['books' => $rows]]);
        });
    }

    private function browse(array $query = [])
    {
        return $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?' . http_build_query(['medium' => 'book'] + $query));
    }

    /** @return list<ClientRequest> */
    private function hardcoverCalls(string $contains = ''): array
    {
        return Http::recorded(fn(ClientRequest $r) => str_contains($r->url(), 'api.hardcover.app') && str_contains((string) $r['query'], $contains))
            ->map(fn($pair) => $pair[0])->values()->all();
    }

    // ---- The charts offered -------------------------------------------------------

    public function test_with_hardcover_a_genre_leads_with_trending_now_and_new_and_popular(): void
    {
        $answer = $this->browse(['genre' => 'fiction:fantasy'])->assertOk();
        $this->assertSame([
            ['id' => 'trending', 'name' => 'Trending now'],
            ['id' => 'new', 'name' => 'New & popular'],
            ['id' => 'popular', 'name' => 'Most read'],
            ['id' => 'top', 'name' => 'Top rated'],
        ], $answer->json('lists'));
        $this->assertSame('trending', $answer->json('list'), 'the default is the first chart');
        $this->assertSame($answer->json('lists'), $answer->json('genres.lists'), 'the taxonomy says the same');
        // All books keeps its own lists.
        $this->assertSame(['popular', 'trending', 'classics', 'hardcover_trending', 'hardcover_popular'], array_column($this->browse()->assertOk()->json('lists'), 'id'));
        $this->assertSame('Trending now', $this->browse()->json('genres.lists.0.name'));
    }

    public function test_without_a_token_or_with_the_source_off_everything_is_as_before(): void
    {
        foreach ([['novarr.books.hardcover_token' => ''], ['novarr.books.sources' => ['google', 'openlibrary']]] as $off) {
            config($off);
            $this->assertFalse(HardcoverCharts::enabled());
            $answer = $this->browse(['genre' => 'fiction:fantasy', 'list' => 'trending'])->assertOk();
            $this->assertSame([
                ['id' => 'popular', 'name' => 'Most read'],
                ['id' => 'trending', 'name' => 'Reading now'],
                ['id' => 'top', 'name' => 'Top rated'],
                ['id' => 'new', 'name' => 'Recent'],
            ], $answer->json('lists'));
            $this->assertSame($answer->json('lists'), $answer->json('genres.lists'));
            $this->assertSame('Open Library currently_reading', $answer->json('results.0.title'));
            $this->assertSame('popular', $this->browse(['genre' => 'nonfiction'])->json('list'));
            $this->assertNull((new HardcoverCharts(app(\App\Books\Hardcover::class)))->page('fiction', 'trending', 1, 24));
            Cache::flush();
        }
        $this->assertSame([], $this->hardcoverCalls(), 'Hardcover is never asked');
        $this->artisan('books:charts')->expectsOutputToContain('Hardcover is not set up')->assertSuccessful();
    }

    // ---- The pages ------------------------------------------------------------------

    public function test_a_genres_trending_now_is_the_months_trending_books_of_it_filled_from_new_and_popular(): void
    {
        $source = new BookCatalogueSource();
        $page = $source->genrePage('fiction:fantasy', 'trending', 1);
        $this->assertSame(['Dragon Trend', 'Carl Crawl', 'New Dragon'], array_column($page['items'], 'name'), 'trending order, then New & popular without Dragon Trend twice');
        $this->assertFalse($page['has_more']);
        $this->assertSame(HardcoverCharts::PAGE_CACHE_MINUTES, $page['cache_minutes']);
        $item = $page['items'][0];
        $this->assertSame('https://hardcover.app/books/dragon-trend', $item['url']);
        $this->assertSame('Writer 1', $item['author']);
        $this->assertSame('https://assets.hardcover.app/dragon-trend.jpg', $item['cover']);
        $this->assertSame('2026', $item['status']);

        // The pool: three calls of 100 ids (offsets 0, 100, 200) and three of rows with their Genre tags.
        $ids = $this->hardcoverCalls('books_trending(duration: month');
        $this->assertSame([[100, 0], [100, 100], [100, 200]], array_map(fn($r) => [$r['variables']['limit'], $r['variables']['offset']], $ids));
        $rows = $this->hardcoverCalls('_in: $ids');
        $this->assertSame([100, 100, 50], array_map(fn($r) => count($r['variables']['ids']), $rows));
        $this->assertStringContainsString('genres: cached_tags(path: "Genre")', (string) $rows[0]['query']);
        $new = $this->hardcoverCalls('books_bool_exp');
        $this->assertCount(1, $new);
        $this->assertStringContainsString('order_by: {users_count: desc}', (string) $new[0]['query']);
        $this->assertSame(100, $new[0]['variables']['n']);
        $this->assertSame(HardcoverCharts::newWhere('fiction:fantasy', 2025, 2026), $new[0]['variables']['w']);

        // The pool is shared: another genre asks only for its own New & popular.
        $sent = count(Http::recorded());
        $this->assertSame(['Mind Thriller'], array_column($source->genrePage('fiction:thriller', 'trending', 1)['items'], 'name'));
        $this->assertCount($sent + 1, Http::recorded());
        $this->assertSame(['Brain Book', 'New History'], array_column($source->genrePage('nonfiction', 'trending', 1)['items'], 'name'), 'Mind Thriller is fiction');
        $this->assertSame(['Brain Book'], array_column($source->genrePage('nonfiction:psychology', 'trending', 1)['items'], 'name'));
        $this->assertSame([], app(HardcoverCharts::class)->ranked('fiction:mystery', 'trending'), 'Mystery fifth is not enough');
        // A genre Hardcover has no book for shows Open Library's chart, kept briefly, as when Hardcover fails.
        $mystery = $source->genrePage('fiction:mystery', 'trending', 1);
        $this->assertSame(['Open Library currently_reading'], array_column($mystery['items'], 'name'));
        $this->assertSame(HardcoverCharts::FALLBACK_MINUTES, $mystery['cache_minutes']);

        // Asked again: from the cached list, nothing sent.
        $sent = count(Http::recorded());
        $source->genrePage('fiction:fantasy', 'trending', 1);
        $source->genrePage('fiction:fantasy', 'new', 1);
        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_genres_new_and_popular_and_the_paging(): void
    {
        $source = new BookCatalogueSource();
        $this->assertSame(['New Dragon', 'Dragon Trend'], array_column($source->genrePage('fiction:fantasy', 'new', 1)['items'], 'name'));
        $this->assertSame(['New History'], array_column($source->genrePage('nonfiction:history', 'new', 1)['items'], 'name'));
        $this->assertSame([], $this->hardcoverCalls('books_trending'), 'New & popular needs no pool');

        // 244 horror books: pages of 24, the last one says so.
        $one = $source->genrePage('fiction:horror', 'trending', 1);
        $this->assertCount(24, $one['items']);
        $this->assertSame('Horror 100', $one['items'][0]['name']);
        $this->assertTrue($one['has_more']);
        $eleven = $source->genrePage('fiction:horror', 'trending', 11);
        $this->assertSame(['Horror 340', 'Horror 341', 'Horror 342', 'Horror 343'], array_column($eleven['items'], 'name'));
        $this->assertFalse($eleven['has_more']);

        // Through the API: RequestBrowse stops at its own MAX_PAGE.
        $ten = $this->browse(['genre' => 'fiction:horror', 'page' => 10])->assertOk();
        $this->assertSame('Horror 316', $ten->json('results.0.title'));
        $this->assertFalse($ten->json('has_more'));
        $this->assertTrue($this->browse(['genre' => 'fiction:horror', 'page' => 2])->json('has_more'));

        // Most read and Top rated stay Open Library's.
        $this->assertSame('Open Library readinglog', $this->browse(['genre' => 'fiction:horror', 'list' => 'popular'])->json('results.0.title'));
        $this->assertSame('Open Library rating', $this->browse(['genre' => 'fiction:horror', 'list' => 'top'])->json('results.0.title'));
    }

    public function test_the_browse_page_of_a_hardcover_chart_is_kept_briefly(): void
    {
        $this->browse(['genre' => 'fiction:fantasy'])->assertOk();
        $key = RequestBrowse::cacheKey('book', 'book-catalogue', 'trending', 1, 'fiction:fantasy');
        $this->assertTrue(Cache::has($key));
        $this->travel(HardcoverCharts::PAGE_CACHE_MINUTES + 1)->minutes();
        $this->assertFalse(Cache::has($key), 'gone after PAGE_CACHE_MINUTES');
        $this->assertTrue(Cache::has(HardcoverCharts::chartKey('fiction:fantasy', 'trending')), 'the ranked list stays');

        // Open Library's Most read is kept the usual time.
        $this->browse(['genre' => 'fiction:fantasy', 'list' => 'popular'])->assertOk();
        $this->travel(HardcoverCharts::PAGE_CACHE_MINUTES + 1)->minutes();
        $this->assertTrue(Cache::has(RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'fiction:fantasy')));
    }

    // ---- When Hardcover fails --------------------------------------------------------------

    public function test_when_hardcover_fails_the_chart_is_open_librarys_for_a_short_while(): void
    {
        $this->hardcoverDown = true;
        $answer = $this->browse(['genre' => 'fiction:fantasy'])->assertOk();
        $this->assertSame('trending', $answer->json('list'));
        $this->assertSame('Trending now', $answer->json('lists.0.name'), 'the chart keeps its name');
        $this->assertSame('Open Library currently_reading', $answer->json('results.0.title'), "today's Open Library chart of the same id");
        $this->assertSame('Open Library readinglog', $this->browse(['genre' => 'fiction:fantasy', 'list' => 'new'])->json('results.0.title'));
        $this->assertFalse(Cache::has(HardcoverCharts::chartKey('fiction:fantasy', 'trending')), 'no ranked list kept');

        // Hardcover is left alone a while: a second genre does not ask it again.
        $sent = count($this->hardcoverCalls());
        $this->browse(['genre' => 'fiction:horror'])->assertOk();
        $this->assertCount($sent, $this->hardcoverCalls());

        // The fallback page is kept FALLBACK_MINUTES; once Hardcover is back, its chart shows.
        $this->hardcoverDown = false;
        $this->assertSame('Open Library currently_reading', $this->browse(['genre' => 'fiction:fantasy'])->json('results.0.title'), 'still the cached fallback');
        $this->travel(max(HardcoverCharts::FALLBACK_MINUTES, HardcoverCharts::DOWN_MINUTES) + 1)->minutes();
        $this->assertSame('Dragon Trend', $this->browse(['genre' => 'fiction:fantasy'])->json('results.0.title'));
    }

    public function test_when_hardcover_and_open_library_both_fail_it_is_a_502(): void
    {
        $this->hardcoverDown = $this->openLibraryDown = true;
        $this->browse(['genre' => 'fiction'])->assertStatus(502)->assertJsonPath('code', 'browse_unavailable');
        $this->assertFalse(Cache::has(RequestBrowse::cacheKey('book', 'book-catalogue', 'trending', 1, 'fiction')));
    }

    public function test_unknown_genres_charts_and_pages_are_empty_and_ask_nothing(): void
    {
        $charts = app(HardcoverCharts::class);
        $empty = ['items' => [], 'has_more' => false];
        $this->assertSame($empty, $charts->page('poetry', 'trending', 1, 24));
        $this->assertSame($empty, $charts->page('fiction', 'popular', 1, 24));
        $this->assertSame($empty, $charts->page('fiction', 'classics', 1, 24));
        $this->assertSame($empty, $charts->page('fiction', 'new', 0, 24));
        $this->assertSame($empty, $charts->page('fiction', 'new', 51, 24));
        $this->assertSame($empty, (new BookCatalogueSource())->genrePage('poetry', 'trending', 1));
        Http::assertNothingSent();
    }

    // ---- Requesting from them -----------------------------------------------------------------

    public function test_a_book_is_requested_off_a_hardcover_genre_chart_and_the_library_is_left_out(): void
    {
        Bus::fake([FindRequestCandidates::class]);
        Novel::create(['name' => 'Dragon Trend', 'author' => 'Writer 1', 'group_id' => 1, 'translator_url' => 'upload://dragon', 'medium' => Novel::MEDIUM_BOOK]);

        $answer = $this->browse(['genre' => 'fiction:fantasy'])->assertOk();
        $this->assertSame(['Carl Crawl', 'New Dragon'], array_column($answer->json('results'), 'title'), 'Dragon Trend is in the library');
        $key = RequestSearch::groupKey('book', Discover::normalizeName('New Dragon') . '|' . Discover::normalizeName('Writer 10'));
        $this->assertSame($key, $answer->json('results.1.key'));

        // No list in the body would be All books' popular: not there.
        $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['medium' => 'book', 'list' => 'trending', 'key' => $key])
            ->assertStatus(410);

        $id = $this->asToken($this->readerToken)->postJson('/api/v1/requests', [
            'medium' => 'book', 'list' => 'trending', 'page' => 1, 'key' => $key, 'genre' => 'fiction:fantasy',
        ])->assertCreated()->json('request.id');
        $request = NovelRequest::findOrFail($id);
        $this->assertSame('New Dragon', $request->title);
        $this->assertSame('Writer 10', $request->author);
        $this->assertSame('About New Dragon.', $request->description);
        $this->assertSame('2026-03-01', $request->release_date?->toDateString());
        $candidate = $request->candidateList()[0];
        $this->assertSame(['book-catalogue', 'https://hardcover.app/books/new-dragon', 'https://assets.hardcover.app/new-dragon.jpg'], [$candidate['source'], $candidate['url'], $candidate['cover_url']]);

        // Off New & popular too, and the library's book is refused.
        $dragon = RequestSearch::groupKey('book', Discover::normalizeName('Dragon Trend') . '|' . Discover::normalizeName('Writer 1'));
        $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['medium' => 'book', 'list' => 'new', 'key' => $dragon, 'genre' => 'fiction:fantasy'])
            ->assertStatus(409)->assertJsonPath('code', 'in_library');
    }

    // ---- books:charts -------------------------------------------------------------------------

    public function test_the_command_rebuilds_the_pool_and_every_chart(): void
    {
        $this->artisan('books:charts')
            ->expectsOutputToContain('fiction:fantasy: rebuilt.')
            ->expectsOutputToContain('Trending pool: 250 books. Charts rebuilt for 23 shelves and genres.')
            ->assertSuccessful();
        $this->assertCount(3, $this->hardcoverCalls('books_trending'));
        $this->assertCount(3, $this->hardcoverCalls('_in: $ids'));
        $this->assertCount(count(BookGenres::all()), $this->hardcoverCalls('books_bool_exp'));
        foreach (BookGenres::all() as $genre) {
            $this->assertTrue(Cache::has(HardcoverCharts::chartKey($genre, 'trending')), $genre);
            $this->assertTrue(Cache::has(HardcoverCharts::chartKey($genre, 'new')), $genre);
        }

        // A reader's page is then a slice of the cached list: nothing sent.
        $sent = count(Http::recorded());
        $this->assertSame('Dragon Trend', $this->browse(['genre' => 'fiction:fantasy'])->json('results.0.title'));
        $this->assertCount($sent, Http::recorded());

        // Kept CACHE_HOURS, past the next nightly run.
        $this->travel(HardcoverCharts::CACHE_HOURS - 1)->hours();
        $this->assertTrue(Cache::has(HardcoverCharts::chartKey('fiction', 'trending')));
        $this->travel(2)->hours();
        $this->assertFalse(Cache::has(HardcoverCharts::chartKey('fiction', 'trending')));
    }

    public function test_a_failed_rebuild_keeps_the_cached_charts(): void
    {
        $this->artisan('books:charts')->assertSuccessful();
        $before = Cache::get(HardcoverCharts::chartKey('fiction:fantasy', 'trending'));
        $this->travel(2)->hours(); // past the raw answers' hour
        $this->hardcoverDown = true;
        $this->artisan('books:charts')->expectsOutputToContain('the cached charts stay')->assertFailed();
        $this->assertSame($before, Cache::get(HardcoverCharts::chartKey('fiction:fantasy', 'trending')));
    }

    public function test_the_command_runs_nightly_with_hardcover_on(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn($e) => $e->description === 'books_charts');
        $this->assertNotNull($event);
        $this->assertSame('30 5 * * *', $event->expression);
        $this->assertStringContainsString('books:charts', $event->command);
        $this->assertTrue($event->filtersPass($this->app));
        config(['novarr.books.hardcover_token' => '']);
        $this->assertFalse($event->filtersPass($this->app));
    }
}
