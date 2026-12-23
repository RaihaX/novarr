<?php

namespace Tests\Feature;

use App\Audiobook;
use App\BookSeriesInfo;
use App\Novel;
use App\NovelRequest;
use App\Services\CatalogueLinks;
use App\Support\CurrentReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Which catalogue pages a library item, a request and a book series link to
 * (App\Services\CatalogueLinks): the record itself when something stored
 * identifies it, else one search; sources for the owner only; never an
 * address on the owner's network.
 */
class CatalogueLinksTest extends TestCase
{
    use RefreshDatabase;

    private const LAN = 'http://192.168.1.37:4567/manga/12';

    private const MANGADEX = 'https://mangadex.org/title/32d76d19-8a05-4db0-9fc2-e0b0648fe9d0';

    private const ISBN = '9780306406157';

    private const OTHER_ISBN = '9780140328721';

    protected function setUp(): void
    {
        parent::setUp();
        // Nothing here asks anyone anything.
        Http::preventStrayRequests();
        Queue::fake();
        config(['novarr.audiobooks.audible_region' => 'us']);
    }

    private function novel(string $medium, array $attrs = []): Novel
    {
        $novel = new Novel();
        $novel->forceFill($attrs + ['name' => 'A Title', 'author' => 'Ada Wren', 'status' => 0, 'group_id' => 1, 'medium' => $medium])->save();

        return $novel->fresh();
    }

    private function book(array $attrs = []): Novel
    {
        return $this->novel(Novel::MEDIUM_BOOK, $attrs + ['translator_url' => 'book://library/' . sha1(uniqid())]);
    }

    private function request(string $medium, array $attrs = []): NovelRequest
    {
        return NovelRequest::create($attrs + [
            'user_id' => CurrentReader::ownerId(), 'medium' => $medium, 'title' => 'A Title', 'normalized_title' => 'a title',
            'author' => 'Ada Wren', 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ])->fresh();
    }

    private function audiobook(array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => 'A Title', 'author' => 'Ada Wren', 'fingerprint' => sha1(uniqid()), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(),
        ])->fresh();
    }

    /** @param  string[]  $urls */
    private static function candidates(array $urls): array
    {
        return array_map(fn(string $url) => ['source' => 'x', 'source_name' => 'X', 'url' => $url, 'title' => 'A Title'], $urls);
    }

    /** The links are these exact pages: [label => url], in order. */
    private function assertExact(array $expected, array $links): void
    {
        $this->assertSame($expected, array_column($links, 'url', 'label'));
        $this->assertSame([], array_filter($links, fn($l) => !$l['exact']));
        $this->assertTrue(array_is_list($links));
    }

    /** The sources' own pages, then the catalogue's search: what the owner has when no catalogue page is known. */
    private function assertSourcesThenSearch(array $sources, string $label, string $text, array $links): void
    {
        $this->assertTrue(array_is_list($links));
        $this->assertExact($sources, array_slice($links, 0, -1));
        $this->assertSame(array_fill(0, count($sources), 'source'), array_column(array_slice($links, 0, -1), 'kind'));
        $this->assertSearch($label, $text, array_slice($links, -1));
    }

    private function assertSearch(string $label, string $text, array $links): void
    {
        $this->assertCount(1, $links);
        $this->assertSame([$label, false, 'catalogue'], [$links[0]['label'], $links[0]['exact'], $links[0]['kind']]);
        parse_str((string) parse_url($links[0]['url'], PHP_URL_QUERY), $query);
        $this->assertContains($text, $query);
    }

    // --- Library items ------------------------------------------------------------

    public function test_a_novel_links_its_trusted_novelupdates_page_and_its_source_for_the_owner(): void
    {
        $attrs = ['translator_url' => 'https://novelfire.net/book/x', 'novelupdates_url' => 'https://www.novelupdates.com/series/x/'];
        $sure = $this->novel(Novel::MEDIUM_NOVEL, $attrs + ['novelupdates_match_score' => 1]);
        $this->assertExact(['NovelUpdates' => $attrs['novelupdates_url'], 'novelfire.net' => $attrs['translator_url']], CatalogueLinks::forNovel($sure, true));
        $this->assertExact(['NovelUpdates' => $attrs['novelupdates_url']], CatalogueLinks::forNovel($sure, false));

        // A weak match is not shown as the record.
        $weak = $this->novel(Novel::MEDIUM_NOVEL, $attrs + ['novelupdates_match_score' => 0.1]);
        $this->assertSourcesThenSearch(['novelfire.net' => $attrs['translator_url']], 'Search NovelUpdates', 'A Title', CatalogueLinks::forNovel($weak, true));
        $this->assertSearch('Search NovelUpdates', 'A Title', CatalogueLinks::forNovel($weak, false));
    }

    public function test_a_manga_links_mangadex_for_the_owner_and_never_a_local_address(): void
    {
        $manga = $this->novel(Novel::MEDIUM_MANGA, ['translator_url' => self::MANGADEX]);
        // MangaDex is where it is read, not a catalogue: the owner has its page, and the catalogue's search as well.
        $this->assertSourcesThenSearch(['MangaDex' => self::MANGADEX], 'Search MangaUpdates', 'A Title', CatalogueLinks::forNovel($manga, true));
        $this->assertSearch('Search MangaUpdates', 'A Title', CatalogueLinks::forNovel($manga, false));

        $local = $this->novel(Novel::MEDIUM_MANGA, ['translator_url' => self::LAN]);
        foreach ([true, false] as $owner) {
            $this->assertSearch('Search MangaUpdates', 'A Title', CatalogueLinks::forNovel($local, $owner));
        }
    }

    public function test_a_comic_links_its_comic_vine_run(): void
    {
        $page = 'https://comicvine.gamespot.com/a-title/4050-12/';
        $candidates = fn(string $url) => [['id' => 99, 'url' => 'https://comicvine.gamespot.com/other/4050-99/'], ['id' => 12, 'url' => $url]];
        $comic = $this->novel(Novel::MEDIUM_COMIC, ['translator_url' => 'comic://a', 'comicvine_id' => 12, 'comicvine_candidates' => $candidates($page)]);
        $this->assertExact(['Comic Vine' => $page], CatalogueLinks::forNovel($comic, false));

        // No address stored, or one that is not Comic Vine's: built from the id.
        $built = ['Comic Vine' => 'https://comicvine.gamespot.com/volume/4050-12/'];
        $comic->comicvine_candidates = null;
        $this->assertExact($built, CatalogueLinks::forNovel($comic, false));
        $comic->comicvine_candidates = $candidates(self::LAN);
        $this->assertExact($built, CatalogueLinks::forNovel($comic, true));

        // Not identified (candidates to choose from are not the record).
        $comic->comicvine_id = null;
        $comic->comicvine_candidates = $candidates($page);
        $this->assertSearch('Search Comic Vine', 'A Title', CatalogueLinks::forNovel($comic, true));
    }

    public function test_a_book_links_its_isbn_from_the_newest_request_that_has_one(): void
    {
        $book = $this->book();
        $this->assertSearch('Search Open Library', 'A Title Ada Wren', CatalogueLinks::forNovel($book, true));

        $add = fn(array $meta, int $days, string $medium = 'book') => $this->request($medium, ['novel_id' => $book->id, 'upload_meta' => $meta])
            ->forceFill(['created_at' => now()->subDays($days)])->save();
        $add(['sha1' => 'a', 'isbn' => self::ISBN], 5);
        $add(['sha1' => 'b', 'isbn' => self::OTHER_ISBN], 9);
        $add(['sha1' => 'c', 'isbn' => '123'], 1);
        $add(['sha1' => 'd'], 0);
        $add(['isbn' => self::OTHER_ISBN], 0, NovelRequest::MEDIUM_AUDIOBOOK);
        $this->assertExact(['Open Library' => 'https://openlibrary.org/isbn/' . self::ISBN], CatalogueLinks::forNovel($book, false));
        $this->assertSearch('Search Open Library', 'A Title Ada Wren', CatalogueLinks::forNovel($book, true, false));

        // One query for a library file, none for anything else.
        $novel = $this->novel(Novel::MEDIUM_NOVEL, ['translator_url' => 'https://novelfire.net/book/x']);
        DB::enableQueryLog();
        CatalogueLinks::forNovel($novel, true);
        $this->assertCount(0, DB::getQueryLog());
        CatalogueLinks::forNovel($book, true);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function test_a_books_stored_isbn_comes_before_its_requests(): void
    {
        $exact = fn(string $isbn) => ['Open Library' => 'https://openlibrary.org/isbn/' . $isbn];
        $book = $this->book(['isbn' => self::ISBN]);
        $request = $this->request('book', ['novel_id' => $book->id, 'upload_meta' => ['sha1' => 'a', 'isbn' => self::OTHER_ISBN]]);

        DB::enableQueryLog();
        $this->assertExact($exact(self::ISBN), CatalogueLinks::forNovel($book, false));
        $this->assertExact($exact(self::ISBN), CatalogueLinks::forNovel($book, false, false));
        $this->assertCount(0, DB::getQueryLog(), 'the requests are not read');
        DB::disableQueryLog();

        // None stored: the request's, then a search.
        $book->forceFill(['isbn' => null])->save();
        $this->assertExact($exact(self::OTHER_ISBN), CatalogueLinks::forNovel($book, false));
        $request->delete();
        $this->assertSearch('Search Open Library', 'A Title Ada Wren', CatalogueLinks::forNovel($book, false));
    }

    public function test_a_request_links_the_stored_isbn_of_the_book_it_became(): void
    {
        $book = $this->book(['isbn' => self::ISBN]);
        $request = $this->request('book', ['novel_id' => $book->id, 'status' => NovelRequest::STATUS_APPROVED]);
        $expected = ['Open Library' => 'https://openlibrary.org/isbn/' . self::ISBN];
        $this->assertExact($expected, CatalogueLinks::forRequest($request, false));
        $this->assertExact($expected, CatalogueLinks::forRequests([$request], false)[$request->id]);
    }

    public function test_an_isbn_open_library_does_not_have_gets_the_search(): void
    {
        $page = 'https://openlibrary.org/isbn/' . self::ISBN;
        foreach ([null, true] as $known) {
            $this->assertExact(['Open Library' => $page], CatalogueLinks::forNovel($this->book(['isbn' => self::ISBN, 'isbn_known' => $known]), false));
        }

        // The request that added it names the same ISBN: no way back to the missing page.
        $book = $this->book(['isbn' => self::ISBN, 'isbn_known' => false]);
        $upload = $this->request('book', [
            'novel_id' => $book->id, 'status' => NovelRequest::STATUS_APPROVED, 'upload_meta' => ['sha1' => 'a', 'isbn' => self::ISBN],
        ]);
        $picked = $this->request('book', [
            'novel_id' => $book->id, 'status' => NovelRequest::STATUS_APPROVED, 'candidates' => self::candidates([$page, 'https://hardcover.app/books/a-title']),
        ]);
        foreach ([true, false] as $owner) {
            $this->assertSearch('Search Open Library', 'A Title Ada Wren', CatalogueLinks::forNovel($book, $owner));
            $this->assertSearch('Search Open Library', 'A Title Ada Wren', CatalogueLinks::forRequest($upload, $owner));
            $links = CatalogueLinks::forRequests([$upload, $picked], $owner);
            $this->assertSearch('Search Open Library', 'A Title Ada Wren', $links[$upload->id]);
            $this->assertExact(['Hardcover' => 'https://hardcover.app/books/a-title'], $links[$picked->id]);
        }

        // Only that page is left out: another edition the request names stays.
        $other = $this->request('book', [
            'novel_id' => $book->id, 'status' => NovelRequest::STATUS_APPROVED, 'upload_meta' => ['sha1' => 'b', 'isbn' => self::OTHER_ISBN],
        ]);
        $this->assertExact(['Open Library' => 'https://openlibrary.org/isbn/' . self::OTHER_ISBN], CatalogueLinks::forRequest($other, false));
    }

    public function test_a_book_moved_to_novels_links_where_it_was_published(): void
    {
        $moved = $this->novel(Novel::MEDIUM_NOVEL, ['translator_url' => 'book://library/' . sha1('m'), 'web_source_url' => 'https://www.royalroad.com/fiction/1']);
        $this->assertSourcesThenSearch(['royalroad.com' => 'https://www.royalroad.com/fiction/1'], 'Search NovelUpdates', 'A Title', CatalogueLinks::forNovel($moved, true));
        $this->assertSearch('Search NovelUpdates', 'A Title', CatalogueLinks::forNovel($moved, false));
    }

    public function test_a_novel_loaded_without_the_columns_still_answers(): void
    {
        $id = $this->novel(Novel::MEDIUM_NOVEL, ['translator_url' => 'https://novelfire.net/book/x'])->id;
        $this->assertSearch('Search NovelUpdates', 'A Title', CatalogueLinks::forNovel(Novel::whereKey($id)->first(['id', 'name', 'medium']), true));
        $this->assertSame([], CatalogueLinks::forNovel(new Novel(), true), 'no title: nothing to search for');
    }

    public function test_an_audiobook_links_its_page_in_its_own_store(): void
    {
        $this->assertExact(['Audible' => 'https://www.audible.co.uk/pd/B0ABCDEF12?ipRedirectOverride=true'],
            CatalogueLinks::forAudiobook($this->audiobook(['asin' => 'B0ABCDEF12', 'audible_region' => 'uk'])));
        $this->assertExact(['Audible' => 'https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=true'],
            CatalogueLinks::forAudiobook($this->audiobook(['asin' => 'B0ABCDEF12'])));
        $this->assertSearch('Search Audible', 'A Title Ada Wren', CatalogueLinks::forAudiobook($this->audiobook()));
    }

    // --- Requests -----------------------------------------------------------------

    public function test_a_request_links_the_records_it_was_made_from(): void
    {
        $vine = 'https://comicvine.gamespot.com/a-title/4050-12/';
        $this->assertExact(['Comic Vine' => $vine], CatalogueLinks::forRequest($this->request('comic', ['candidates' => self::candidates([$vine])]), false));

        // One per catalogue or site, no local one, the catalogue before the sources, four in all; a reader's without the sources.
        $many = $this->request('comic', ['candidates' => self::candidates([
            self::LAN, 'https://a.example/1', 'https://a.example/2', 'https://b.example/1', 'https://c.example/1', 'https://d.example/1', $vine,
            'https://comicvine.gamespot.com/other/4050-99/',
        ])]);
        $this->assertExact(['Comic Vine' => $vine, 'a.example' => 'https://a.example/1', 'b.example' => 'https://b.example/1', 'c.example' => 'https://c.example/1'],
            CatalogueLinks::forRequest($many, true));
        $this->assertExact(['Comic Vine' => $vine], CatalogueLinks::forRequest($many, false));

        $book = $this->request('book', ['candidates' => self::candidates(['https://openlibrary.org/works/OL1W'])]);
        $this->assertExact(['Open Library' => 'https://openlibrary.org/works/OL1W'], CatalogueLinks::forRequest($book, false));
    }

    public function test_a_request_nothing_identifies_gets_a_search(): void
    {
        $local = $this->request('manga', ['candidates' => self::candidates([self::LAN])]);
        $this->assertSearch('Search MangaUpdates', 'A Title', CatalogueLinks::forRequest($local, true));

        // Free text: a link to any other site stays the row's own "Link:" line, for the owner too.
        $text = $this->request('novel', ['link' => 'https://novelfire.net/book/x']);
        $this->assertSearch('Search NovelUpdates', 'A Title', CatalogueLinks::forRequest($text, true));
        $pasted = $this->request('book', ['link' => 'https://www.goodreads.com/book/show/12']);
        $this->assertExact(['Goodreads' => 'https://www.goodreads.com/book/show/12'], CatalogueLinks::forRequest($pasted, false));

        // Broken candidates are no reason to fail.
        $broken = $this->request('novel', ['candidates' => [['source' => 'x'], ['url' => null], ['url' => ['x']], 'junk']]);
        $this->assertSearch('Search NovelUpdates', 'A Title', CatalogueLinks::forRequest($broken, true));
    }

    public function test_an_uploaded_book_links_its_isbn_not_its_suggestions(): void
    {
        $upload = fn(array $meta) => CatalogueLinks::forRequest($this->request('book', [
            'candidates' => self::candidates(['https://openlibrary.org/works/OL1W']), 'upload_meta' => $meta + ['sha1' => sha1('file')],
        ]), true);
        $isbn = fn(string $isbn) => ['Open Library' => 'https://openlibrary.org/isbn/' . $isbn];

        $this->assertExact($isbn(self::ISBN), $upload(['isbn' => self::ISBN, 'requested' => ['isbn' => self::OTHER_ISBN]]));
        $this->assertExact($isbn(self::OTHER_ISBN), $upload(['isbn' => 'nonsense', 'requested' => ['isbn' => self::OTHER_ISBN]]));
        $this->assertSearch('Search Open Library', 'A Title Ada Wren', $upload(['isbn' => null]));
    }

    public function test_an_audiobook_request_links_audible_before_and_after_it_is_here(): void
    {
        $asked = $this->request(NovelRequest::MEDIUM_AUDIOBOOK, ['link' => 'https://www.audible.com/pd/B0ABCDEF12']);
        $this->assertExact(['Audible' => 'https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=true'], CatalogueLinks::forRequest($asked, false));

        // A pasted front page or search is not a record: the search of the medium's own catalogue instead.
        foreach (['https://www.audible.com/', 'https://www.audible.com/search?keywords=a+title', 'https://www.goodreads.com/search?q=a+title', 'https://www.amazon.com/s?k=a+title'] as $pasted) {
            $this->assertSearch('Search Audible', 'A Title Ada Wren', CatalogueLinks::forRequest($this->request(NovelRequest::MEDIUM_AUDIOBOOK, ['link' => $pasted]), true));
        }
        $goodreads = $this->request(Novel::MEDIUM_BOOK, ['link' => 'https://www.goodreads.com/book/show/44767458-dune']);
        $this->assertExact(['Goodreads' => 'https://www.goodreads.com/book/show/44767458-dune'], CatalogueLinks::forRequest($goodreads, false));

        $audiobook = $this->audiobook(['asin' => 'B0ZZZZZZ99', 'audible_region' => 'uk']);
        $done = $this->request(NovelRequest::MEDIUM_AUDIOBOOK, [
            'candidates' => self::candidates(['https://hardcover.app/books/a-title']), 'audiobook_id' => $audiobook->id, 'status' => NovelRequest::STATUS_APPROVED,
        ]);
        $expected = ['Hardcover' => 'https://hardcover.app/books/a-title', 'Audible' => 'https://www.audible.co.uk/pd/B0ZZZZZZ99?ipRedirectOverride=true'];
        $this->assertExact($expected, CatalogueLinks::forRequest($done, false));
        $this->assertExact($expected, CatalogueLinks::forRequest($done, false, null, $audiobook));

        // A removed audiobook is none.
        $audiobook->delete();
        $this->assertExact(['Hardcover' => $expected['Hardcover']], CatalogueLinks::forRequest($done, false));
    }

    public function test_a_request_links_what_it_became(): void
    {
        $comic = $this->novel(Novel::MEDIUM_COMIC, ['translator_url' => 'comic://a', 'comicvine_id' => 12]);
        $request = $this->request('comic', ['novel_id' => $comic->id, 'status' => NovelRequest::STATUS_APPROVED]);
        $expected = ['Comic Vine' => 'https://comicvine.gamespot.com/volume/4050-12/'];
        $this->assertExact($expected, CatalogueLinks::forRequest($request, false));
        $this->assertExact($expected, CatalogueLinks::forRequest($request, false, $comic));
    }

    public function test_a_page_of_requests_takes_two_queries_whatever_its_length(): void
    {
        $page = function (int $count): array {
            $requests = [];
            for ($i = 0; $i < $count; $i++) {
                $novel = $this->novel(Novel::MEDIUM_COMIC, ['translator_url' => "comic://{$count}-{$i}", 'comicvine_id' => 12]);
                $requests[] = $this->request('comic', ['novel_id' => $novel->id]);
                $requests[] = $this->request('book', ['novel_id' => $this->book()->id]);
                $requests[] = $this->request(NovelRequest::MEDIUM_AUDIOBOOK, ['audiobook_id' => $this->audiobook(['asin' => 'B0ABCDEF12'])->id]);
                // Its audiobook is gone: not looked for one by one.
                $gone = $this->audiobook(['asin' => 'B0ABCDEF12']);
                $requests[] = $this->request(NovelRequest::MEDIUM_AUDIOBOOK, ['audiobook_id' => $gone->id]);
                $gone->delete();
            }

            return $requests;
        };
        foreach ([1, 4] as $count) {
            $requests = $page($count);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $links = CatalogueLinks::forRequests($requests, true);
            $this->assertCount(2, DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertSame(array_map(fn($r) => $r->id, $requests), array_keys($links));
            $this->assertSame(['Comic Vine', 'Search Open Library', 'Audible', 'Search Audible'],
                array_map(fn($r) => $links[$r->id][0]['label'], array_slice($requests, 0, 4)));
            foreach ($requests as $request) {
                $this->assertSame(CatalogueLinks::forRequest($request, true), $links[$request->id], 'as one by one');
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        CatalogueLinks::forRequests([$this->request('novel')], true);
        $selects = array_filter(DB::getQueryLog(), fn($q) => preg_match('/from .(novels|audiobooks)./', $q['query']));
        $this->assertCount(0, $selects, 'nothing in the library: nothing read');
        DB::disableQueryLog();
        $this->assertSame([], CatalogueLinks::forRequests([], true));
    }

    // --- Book series ----------------------------------------------------------------

    public function test_a_book_series_links_hardcover_or_a_search_for_its_name(): void
    {
        $this->assertExact(['Hardcover' => 'https://hardcover.app/series/skyward'],
            CatalogueLinks::forSeries('Skyward', 'Brandon Sanderson', new BookSeriesInfo(['hardcover_slug' => 'skyward'])));
        foreach ([null, new BookSeriesInfo()] as $info) {
            $this->assertSearch('Search Hardcover', 'Skyward', CatalogueLinks::forSeries('Skyward', 'Brandon Sanderson', $info));
        }
        $this->assertSame([], CatalogueLinks::forSeries(' ', null, null));
    }
}
