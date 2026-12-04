<?php

namespace Tests\Feature;

use App\Books\BookGenres;
use App\Jobs\FindRequestCandidates;
use App\NovelRequest;
use App\Scraping\Fetcher;
use App\Services\Discover;
use App\Services\Requests\RequestBrowse;
use App\Services\Requests\RequestSearch;
use App\Sources\BookCatalogueSource;
use App\User;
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
 * Discover → Books by shelf and genre (App\Books\BookGenres): the Open
 * Library search each shelf, genre and chart asks, the browse API's
 * `genre` (lists, taxonomy, cache, requesting off a genre page) and that a
 * browse without it is unchanged. Open Library is faked.
 */
class BookGenresTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $readerToken;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        $this->enableSignIn();
        $this->readerToken = $this->tokenFor($this->makeReader());
    }

    protected function tearDown(): void
    {
        FakeRequestSource::reset();
        parent::tearDown();
    }

    /**
     * Open Library: the trending / classics charts, and a search that answers
     * one work named after the query asked (so pages of different genres
     * can be told apart) out of 100 found.
     */
    private function fakeOpenLibrary(): void
    {
        Http::fake([
            'openlibrary.org/trending/*' => Http::response(['works' => [['key' => '/works/OL1W', 'title' => 'Chart Book', 'author_name' => ['A. Writer']]]]),
            'openlibrary.org/subjects/*' => Http::response(['work_count' => 1, 'works' => [['key' => '/works/OL2W', 'title' => 'Classic Book', 'authors' => [['name' => 'Old Writer']]]]]),
            'openlibrary.org/search.json*' => function (ClientRequest $request) {
                $q = (string) $request['q'];

                return Http::response(['numFound' => 100, 'docs' => [
                    ['key' => '/works/OL' . abs(crc32($q . $request['sort'])) . 'W', 'title' => 'Book for ' . $q . ' by ' . $request['sort'], 'author_name' => ['Genre Writer'], 'cover_i' => 7, 'first_publish_year' => 2020],
                    ['key' => '/books/OL9M', 'title' => 'Not a work'],
                ]]);
            },
        ]);
    }

    private function browse(array $query = [])
    {
        return $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?' . http_build_query(['medium' => 'book'] + $query));
    }

    /** @return array<int, ClientRequest> the search.json requests sent */
    private function searches(): array
    {
        return Http::recorded(fn(ClientRequest $request) => str_contains($request->url(), '/search.json'))->map(fn($pair) => $pair[0])->values()->all();
    }

    // ---- The taxonomy -----------------------------------------------------------

    public function test_normalize_accepts_shelves_and_genres_and_nothing_else(): void
    {
        $this->assertSame('fiction', BookGenres::normalize('fiction'));
        $this->assertSame('nonfiction', BookGenres::normalize(' NonFiction '));
        $this->assertSame('fiction:fantasy', BookGenres::normalize('fiction:fantasy'));
        $this->assertSame('nonfiction:true-crime', BookGenres::normalize('nonfiction:true-crime'));
        foreach ([null, '', 'poetry', 'fiction:', 'fiction:history', 'nonfiction:fantasy', 'fiction:fantasy:extra', ['fiction'], 3, str_repeat('a', 200)] as $bad) {
            $this->assertNull(BookGenres::normalize($bad), json_encode($bad));
        }
    }

    public function test_every_genre_has_a_unique_id_a_name_and_a_query_bound_to_its_shelf(): void
    {
        foreach (BookGenres::SHELVES as $shelf => $def) {
            $ids = array_column($def['genres'], 'id');
            $this->assertSame($ids, array_values(array_unique($ids)));
            foreach ($def['genres'] as $genre) {
                $this->assertNotSame('', $genre['name']);
                $flat = $shelf . ':' . $genre['id'];
                $this->assertSame($flat, BookGenres::normalize($flat));
                // Subject tags are noisy: a fiction genre is always fiction, a non-fiction one never.
                $shelf === BookGenres::FICTION
                    ? $this->assertStringContainsString('subject:fiction ', $genre['query'] . ' ')
                    : $this->assertStringContainsString('-subject:fiction', $genre['query']);
            }
        }
        $this->assertSame('Fantasy', BookGenres::name('fiction:fantasy'));
        $this->assertSame('All non-fiction', BookGenres::name('nonfiction'));
    }

    public function test_each_chart_asks_its_sort_and_recent_covers_this_year_and_last(): void
    {
        $this->assertSame(['q' => 'subject:fiction', 'sort' => 'readinglog'], BookGenres::search('fiction', 'popular'));
        $this->assertSame('currently_reading', BookGenres::search('fiction', 'trending')['sort']);
        $this->assertSame('rating', BookGenres::search('fiction', 'top')['sort']);
        $this->assertSame(['q' => 'subject:"self-help" -subject:fiction first_publish_year:[2030 TO 2031]', 'sort' => 'readinglog'], BookGenres::search('nonfiction:self-help', 'new', 2031));
        // The year is today's, not a constant.
        $this->travelTo(now()->setDate(2041, 3, 1));
        $this->assertStringEndsWith('first_publish_year:[2040 TO 2041]', BookGenres::search('fiction:fantasy', 'new')['q']);
        $this->assertNull(BookGenres::search('fiction', 'classics'));
        $this->assertNull(BookGenres::search('poetry', 'popular'));
    }

    // ---- The source ---------------------------------------------------------------

    public function test_a_genre_page_asks_open_library_search_with_the_genre_chart_and_page(): void
    {
        $this->fakeOpenLibrary();
        $this->travelTo(now()->setDate(2026, 12, 3));
        $source = new BookCatalogueSource();

        $page = $source->genrePage('fiction:fantasy', 'popular', 2);
        $this->assertSame(['Book for subject:fiction subject:"fantasy fiction" by readinglog'], array_column($page['items'], 'name'), 'a non-work hit is dropped');
        $this->assertSame('https://covers.openlibrary.org/b/id/7-M.jpg', $page['items'][0]['cover']);
        $this->assertSame('Genre Writer', $page['items'][0]['author']);
        $this->assertSame('2020', $page['items'][0]['status']);
        $this->assertTrue($page['has_more'], '48 of 100');
        Http::assertSent(fn($r) => str_starts_with($r->url(), 'https://openlibrary.org/search.json?')
            && $r['q'] === 'subject:fiction subject:"fantasy fiction"' && $r['sort'] === 'readinglog'
            && $r['limit'] == 24 && $r['page'] == 2 && $r['fields'] === 'key,title,author_name,first_publish_year,cover_i');

        $source->genrePage('nonfiction', 'trending', 1);
        Http::assertSent(fn($r) => $r['q'] === 'subject:nonfiction -subject:fiction' && $r['sort'] === 'currently_reading');
        $source->genrePage('fiction', 'top', 1);
        Http::assertSent(fn($r) => $r['q'] === 'subject:fiction' && $r['sort'] === 'rating');
        $source->genrePage('nonfiction:history', 'new', 1);
        Http::assertSent(fn($r) => $r['q'] === 'subject:"world history" -subject:fiction -subject:"political science" first_publish_year:[2025 TO 2026]' && $r['sort'] === 'readinglog');

        // The last page by numFound (100 = pages 1–5 of 24).
        $this->assertFalse($source->genrePage('fiction', 'popular', 5)['has_more']);

        // Unknown genre or chart, or out of range: empty, and Open Library is not asked.
        $sent = count(Http::recorded());
        $this->assertSame(['items' => [], 'has_more' => false], $source->genrePage('poetry', 'popular', 1));
        $this->assertSame(['items' => [], 'has_more' => false], $source->genrePage('fiction', 'classics', 1));
        $this->assertSame(['items' => [], 'has_more' => false], $source->genrePage('fiction', 'popular', 0));
        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_genre_page_is_null_when_open_library_is_unreachable(): void
    {
        Http::fake(['openlibrary.org/*' => Http::response('down', 503)]);
        $this->assertNull((new BookCatalogueSource())->genrePage('fiction', 'popular', 1));
        Http::fake(fn() => throw new \Illuminate\Http\Client\ConnectionException('timed out'));
        $this->assertNull((new BookCatalogueSource())->genrePage('fiction', 'popular', 1));
    }

    // ---- The browse API -----------------------------------------------------------

    public function test_without_a_genre_the_book_shelf_is_as_before_plus_the_taxonomy_at_the_end(): void
    {
        $this->fakeOpenLibrary();
        $response = $this->browse()->assertOk();
        $this->assertSame(['medium', 'lists', 'list', 'source_name', 'page', 'has_more', 'results', 'audiobook_requests', 'genre', 'genres'], array_keys($response->json()));
        $this->assertSame([
            ['id' => 'popular', 'name' => 'Popular this week'],
            ['id' => 'trending', 'name' => 'Trending today'],
            ['id' => 'classics', 'name' => 'Classics'],
        ], $response->json('lists'));
        $this->assertSame('popular', $response->json('list'));
        $this->assertSame(['Chart Book'], array_column($response->json('results'), 'title'));
        $this->assertNull($response->json('genre'));
        $this->assertSame([], $this->searches(), 'Open Library search is not asked');

        // The taxonomy: shelves, genres (the flat id to send back) and the shelf charts.
        $genres = $response->json('genres');
        $this->assertSame(['fiction', 'nonfiction'], array_column($genres['shelves'], 'id'));
        $this->assertSame(['Fiction', 'All fiction'], [$genres['shelves'][0]['name'], $genres['shelves'][0]['all_name']]);
        $this->assertSame(['id' => 'fiction:fantasy', 'name' => 'Fantasy'], $genres['shelves'][0]['genres'][0]);
        $this->assertCount(10, $genres['shelves'][0]['genres']);
        $this->assertCount(11, $genres['shelves'][1]['genres']);
        $this->assertSame(['id' => 'nonfiction:biography', 'name' => 'Biography & memoir'], $genres['shelves'][1]['genres'][0]);
        $this->assertSame([
            ['id' => 'popular', 'name' => 'Most read'],
            ['id' => 'trending', 'name' => 'Reading now'],
            ['id' => 'top', 'name' => 'Top rated'],
            ['id' => 'new', 'name' => 'Recent'],
        ], $genres['lists']);
    }

    public function test_a_shelf_or_genre_offers_the_four_charts_and_never_classics_or_hardcover(): void
    {
        config(['novarr.books.sources' => ['google', 'openlibrary', 'hardcover'], 'novarr.books.hardcover_token' => 'Bearer test-token']);
        $this->fakeOpenLibrary();

        // All books: Hardcover's charts are offered (a token is set).
        $this->assertSame(['popular', 'trending', 'classics', 'hardcover_trending', 'hardcover_popular'], array_column($this->browse()->assertOk()->json('lists'), 'id'));

        foreach (['fiction', 'nonfiction:science'] as $genre) {
            $response = $this->browse(['genre' => $genre])->assertOk();
            // With the token, Hardcover's two charts lead (HardcoverChartsTest); the ids are the same four.
            $this->assertSame(['trending', 'new', 'popular', 'top'], array_column($response->json('lists'), 'id'), $genre);
            $this->assertSame('trending', $response->json('list'));
            $this->assertSame($genre, $response->json('genre'));
            $this->browse(['genre' => $genre, 'list' => 'classics'])->assertStatus(422);
            $this->browse(['genre' => $genre, 'list' => 'hardcover_trending'])->assertStatus(422);
        }
        // And the shelf charts are not offered without one.
        $this->browse(['list' => 'top'])->assertStatus(422);

        $top = $this->browse(['genre' => 'fiction:horror', 'list' => 'top', 'page' => 2])->assertOk();
        $this->assertSame(2, $top->json('page'));
        $this->assertTrue($top->json('has_more'));
        $this->assertSame('Book for subject:fiction subject:horror -subject:romance -subject:"young adult fiction" by rating', $top->json('results.0.title'));
        Http::assertSent(fn($r) => str_contains($r->url(), '/search.json') && $r['sort'] === 'rating' && $r['page'] == 2);
    }

    public function test_an_unknown_genre_or_a_genre_for_another_medium_is_ignored(): void
    {
        $this->fakeOpenLibrary();
        $plain = $this->browse()->assertOk()->json();
        foreach (['poetry', 'fiction:history', 'fiction:', ''] as $bad) {
            $this->assertSame($plain, $this->browse(['genre' => $bad])->assertOk()->json(), $bad);
        }
        $this->assertSame($plain, $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?medium=book&genre[]=fiction')->assertOk()->json());
        $this->assertSame([], $this->searches());

        // Another medium: no genre and no taxonomy (manga has no shelf here at all).
        $manga = $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?medium=manga&genre=fiction')->assertOk();
        $this->assertArrayNotHasKey('genres', $manga->json());
        $this->assertArrayNotHasKey('genre', $manga->json());
    }

    public function test_all_books_a_shelf_and_a_genre_are_cached_apart(): void
    {
        $this->fakeOpenLibrary();
        $all = $this->browse()->assertOk()->json('results.0.title');
        $fiction = $this->browse(['genre' => 'fiction'])->assertOk()->json('results.0.title');
        $fantasy = $this->browse(['genre' => 'fiction:fantasy'])->assertOk()->json('results.0.title');
        $this->assertSame('Chart Book', $all);
        $this->assertSame('Book for subject:fiction by readinglog', $fiction);
        $this->assertSame('Book for subject:fiction subject:"fantasy fiction" by readinglog', $fantasy);

        $this->assertNotSame(RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1), RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'fiction'));
        $this->assertNotSame(RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'fiction'), RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'fiction:fantasy'));
        // A page without a genre keeps the key it always had (no cold cache on deploy).
        $this->assertSame('request_browse_v1_' . sha1('book|book-catalogue|popular|1'), RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1));
        $this->assertTrue(Cache::has(RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'fiction:fantasy')));

        // Asked again: from the cache, each its own.
        $sent = count(Http::recorded());
        $this->assertSame($all, $this->browse()->json('results.0.title'));
        $this->assertSame($fiction, $this->browse(['genre' => 'fiction'])->json('results.0.title'));
        $this->assertSame($fantasy, $this->browse(['genre' => 'fiction:fantasy'])->json('results.0.title'));
        $this->assertCount($sent, Http::recorded());

        // refresh() replaces a genre page's entry, and only that one.
        $this->assertTrue(app(RequestBrowse::class)->refresh('book', 'popular', 1, 'fiction:fantasy'));
        $this->assertCount($sent + 1, Http::recorded());
        $this->assertFalse(app(RequestBrowse::class)->refresh('book', 'classics', 1, 'fiction'), 'not a shelf chart');
    }

    public function test_a_genre_page_that_cannot_be_reached_is_a_502_and_not_cached(): void
    {
        Http::fake(['openlibrary.org/search.json*' => Http::response('down', 500), 'openlibrary.org/*' => Http::response(['works' => []])]);
        $this->browse(['genre' => 'nonfiction'])->assertStatus(502)->assertJsonPath('code', 'browse_unavailable');
        $this->assertFalse(Cache::has(RequestBrowse::cacheKey('book', 'book-catalogue', 'popular', 1, 'nonfiction')));
    }

    public function test_a_book_is_requested_off_a_genre_page_and_found_on_another_cached_page(): void
    {
        Bus::fake([FindRequestCandidates::class]);
        $this->fakeOpenLibrary();
        $title = 'Book for subject:fiction subject:"historical fiction" by readinglog';
        $key = RequestSearch::groupKey('book', Discover::normalizeName($title) . '|' . Discover::normalizeName('Genre Writer'));
        $this->browse(['genre' => 'fiction:historical-fiction'])->assertOk()->assertJsonPath('results.0.key', $key);

        // The same key without the genre is not on the all-books chart.
        $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['medium' => 'book', 'list' => 'popular', 'key' => $key])
            ->assertStatus(410)->assertJsonPath('code', 'browse_expired');

        // Named with its genre, on page 3 (the reader's page): found on the cached page 1.
        $sent = count(Http::recorded());
        $made = app(RequestBrowse::class)->find('book', 'popular', 1, $key, 'fiction:historical-fiction');
        $this->assertSame($title, $made['title']);
        $this->assertCount($sent, Http::recorded(), 'page 1 was cached');

        $id = $this->asToken($this->readerToken)->postJson('/api/v1/requests', [
            'medium' => 'book', 'list' => 'popular', 'page' => 3, 'key' => $key, 'genre' => 'fiction:historical-fiction',
        ])->assertCreated()->json('request.id');
        $request = NovelRequest::findOrFail($id);
        $this->assertSame($title, $request->title);
        $this->assertSame('Genre Writer', $request->author);
        $this->assertSame([['source' => 'book-catalogue', 'source_name' => 'Book catalogues', 'url' => $request->candidateList()[0]['url'],
            'title' => $title, 'cover_url' => 'https://covers.openlibrary.org/b/id/7-M.jpg', 'chapters' => null, 'status' => '2020']], $request->candidateList());

        // An unknown genre in the body is no genre (the all-books chart: not there).
        $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['medium' => 'book', 'list' => 'popular', 'key' => $key, 'genre' => 'poetry'])
            ->assertStatus(410);
    }
}
