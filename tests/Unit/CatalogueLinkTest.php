<?php

namespace Tests\Unit;

use App\Books\BookLookup;
use App\Support\CatalogueLink;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The catalogues' names and addresses (App\Support\CatalogueLink): an exact
 * page from an id, a stored address named by its host, and the searches.
 */
class CatalogueLinkTest extends TestCase
{
    private const UUID = '32d76d19-8a05-4db0-9fc2-e0b0648fe9d0';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'novarr.audiobooks.audible_region' => 'us',
            'novarr.books.itunes_country' => 'AU',
            'novarr.books.sources' => BookLookup::SOURCES,
            'novarr.books.hardcover_token' => '',
        ]);
    }

    private static function exact(string $catalogue, string $label, string $url, string $kind = 'catalogue'): array
    {
        return ['catalogue' => $catalogue, 'label' => $label, 'url' => $url, 'exact' => true, 'kind' => $kind];
    }

    // --- page() ---------------------------------------------------------------

    public static function pages(): array
    {
        $cases = [
            'novelupdates' => ['novel', 'novelupdates', 'a-novel-2', 'NovelUpdates', 'https://www.novelupdates.com/series/a-novel-2/'],
            'mangadex' => ['manga', 'mangadex', self::UUID, 'MangaDex', 'https://mangadex.org/title/' . self::UUID, 'source'],
            'mangadex, upper case' => ['manga', 'mangadex', strtoupper(self::UUID), 'MangaDex', 'https://mangadex.org/title/' . self::UUID, 'source'],
            'comicvine' => ['comic', 'comicvine', 4711, 'Comic Vine', 'https://comicvine.gamespot.com/volume/4050-4711/'],
            'hardcover series' => ['series', 'hardcover', 'skyward', 'Hardcover', 'https://hardcover.app/series/skyward'],
            'audible, home store' => ['audiobook', 'audible', 'B0ABCDEF12', 'Audible', 'https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=true'],
        ];
        foreach (['book', 'comic', 'audiobook'] as $medium) {
            $cases += [
                "{$medium}: work" => [$medium, 'openlibrary', 'OL45804W', 'Open Library', 'https://openlibrary.org/works/OL45804W'],
                "{$medium}: edition" => [$medium, 'openlibrary', 'OL7353617M', 'Open Library', 'https://openlibrary.org/books/OL7353617M'],
                "{$medium}: ISBN-13" => [$medium, 'openlibrary', 'isbn:978-0-306-40615-7', 'Open Library', 'https://openlibrary.org/isbn/9780306406157'],
                "{$medium}: ISBN-10" => [$medium, 'openlibrary', 'isbn:0 8044 2957 x', 'Open Library', 'https://openlibrary.org/isbn/080442957X'],
                "{$medium}: google" => [$medium, 'google', 'zyTC_AlF-J8', 'Google Books', 'https://books.google.com/books?id=zyTC_AlF-J8'],
                "{$medium}: hardcover" => [$medium, 'hardcover', 'the-final-empire', 'Hardcover', 'https://hardcover.app/books/the-final-empire'],
                "{$medium}: itunes" => [$medium, 'itunes', '361920862', 'Apple Books', 'https://books.apple.com/au/book/id361920862'],
            ];
        }

        return $cases;
    }

    #[DataProvider('pages')]
    public function test_an_id_is_its_catalogues_page(string $medium, string $catalogue, string|int $id, string $label, string $url, string $kind = 'catalogue'): void
    {
        $this->assertSame(self::exact($catalogue, $label, $url, $kind), CatalogueLink::page($medium, $catalogue, $id));
    }

    public function test_an_audible_page_is_in_the_store_its_asin_is_from(): void
    {
        $url = fn(?string $region) => CatalogueLink::page('audiobook', 'audible', 'B0ABCDEF12', ['region' => $region])['url'];
        $this->assertSame('https://www.audible.co.uk/pd/B0ABCDEF12?ipRedirectOverride=true', $url('uk'));
        $this->assertSame('https://www.audible.co.jp/pd/B0ABCDEF12?ipRedirectOverride=true', $url('jp'));
        config(['novarr.audiobooks.audible_region' => 'au']);
        $this->assertSame('https://www.audible.com.au/pd/B0ABCDEF12?ipRedirectOverride=true', $url(null));
        $this->assertSame('https://www.audible.com.au/pd/B0ABCDEF12?ipRedirectOverride=true', $url('nowhere'));
    }

    public function test_an_id_that_is_not_one_has_no_page(): void
    {
        foreach ([
            ['novel', 'novelupdates', ['', null, 'A Novel', 'a/../b', "a-novel\n"]],
            ['manga', 'mangadex', ['', null, '12', self::UUID . '0', self::UUID . "\n"]],
            ['comic', 'comicvine', ['', null, 0, -3, '0', '4050-12', '12a', "12\n"]],
            ['book', 'openlibrary', ['', null, 'OL45804', 'OL1A', 'ol1w', "OL1W\n", '9780306406157', 'isbn:', 'isbn:9780306406158', 'isbn:123']],
            ['book', 'google', ['', null, 'a b', 'a&b=c', "abc\n"]],
            ['book', 'hardcover', ['', null, 'The Book', 'a/b', 'a?b']],
            ['series', 'hardcover', ['', null, 'The Series', 'a/b']],
            ['book', 'itunes', ['', null, 'id12', '1.5', "12\n"]],
            ['audiobook', 'audible', ['', null, 'b0abcdef12', 'B0ABCDEF1', 'B0ABCDEF123', "B0ABCDEF12\n"]],
        ] as [$medium, $catalogue, $ids]) {
            foreach ($ids as $id) {
                $this->assertNull(CatalogueLink::page($medium, $catalogue, $id), "{$medium} {$catalogue} " . json_encode($id));
            }
        }
    }

    public function test_a_catalogue_has_pages_only_for_its_own_media(): void
    {
        $ids = [
            'novelupdates' => ['a-novel', ['novel']],
            'mangadex' => [self::UUID, ['manga']],
            'comicvine' => ['12', ['comic']],
            'openlibrary' => ['OL1W', ['book', 'comic', 'audiobook']],
            'google' => ['abc', ['book', 'comic', 'audiobook']],
            'hardcover' => ['a-book', ['book', 'comic', 'audiobook', 'series']],
            'itunes' => ['12', ['book', 'comic', 'audiobook']],
            'audible' => ['B0ABCDEF12', ['audiobook']],
            // Known by name only: no page is built for them.
            'mangaupdates' => ['12', []],
            'goodreads' => ['12', []],
            'amazon' => ['B0ABCDEF12', []],
            'nowhere' => ['12', []],
        ];
        foreach ($ids as $catalogue => [$id, $media]) {
            foreach (['novel', 'manga', 'book', 'comic', 'audiobook', 'series', ''] as $medium) {
                $this->assertSame(in_array($medium, $media, true), CatalogueLink::page($medium, $catalogue, $id) !== null, "{$medium} {$catalogue}");
            }
        }
    }

    // --- fromUrl() --------------------------------------------------------------

    public static function addresses(): array
    {
        $cases = [];
        foreach ([
            ['comicvine', 'Comic Vine', ['https://comicvine.gamespot.com/a-comic/4050-12/', 'https://www.comicvine.gamespot.com/a-comic/4050-12/']],
            ['openlibrary', 'Open Library', ['https://openlibrary.org/works/OL1W', 'http://www.openlibrary.org/works/OL1W/A_Book']],
            ['google', 'Google Books', ['https://books.google.com/books?id=abc', 'https://books.google.com.au/books?id=abc', 'https://books.google.co.uk/books?id=abc',
                'https://play.google.com/store/books/details?id=abc', 'https://www.google.com/books/edition/_/abc?gbpv=0', 'https://www.google.de/books/edition/_/abc']],
            ['hardcover', 'Hardcover', ['https://hardcover.app/books/a-book', 'https://HARDCOVER.app./books/a-book']],
            ['itunes', 'Apple Books', ['https://books.apple.com/us/book/a-book/id12?uo=4', 'https://itunes.apple.com/us/book/id12']],
            ['audible', 'Audible', array_map(fn($tld) => "https://www.audible.{$tld}/series/A/B0ABCDEF12", ['com', 'ca', 'co.uk', 'com.au', 'de', 'fr', 'it', 'es', 'in', 'co.jp'])],
            ['mangaupdates', 'MangaUpdates', ['https://www.mangaupdates.com/series/abc/a-manga', 'https://mangaupdates.com/series/abc']],
            ['novelupdates', 'NovelUpdates', ['https://www.novelupdates.com/series/a-novel/', 'https://novelupdates.com/series/a-novel/']],
            ['goodreads', 'Goodreads', ['https://www.goodreads.com/book/show/12-a-book']],
            ['amazon', 'Amazon', ['https://www.amazon.com/dp/B0ABCDEF12', 'https://smile.amazon.com/dp/B0ABCDEF12', 'https://amazon.co.uk/dp/B0ABCDEF12', 'https://www.amazon.com.au/dp/B0ABCDEF12', 'https://www.amazon.co.jp/dp/B0ABCDEF12']],
        ] as [$catalogue, $label, $urls]) {
            foreach ($urls as $url) {
                $cases[$url] = [$url, $catalogue, $label];
            }
        }
        $cases['mangadex'] = ['https://mangadex.org/title/' . self::UUID, 'mangadex', 'MangaDex', 'source'];

        return $cases;
    }

    #[DataProvider('addresses')]
    public function test_a_stored_address_is_named_by_its_host_and_kept(string $url, string $catalogue, string $label, string $kind = 'catalogue'): void
    {
        $this->assertSame(self::exact($catalogue, $label, $url, $kind), CatalogueLink::fromUrl($url));
    }

    public function test_any_other_public_site_is_a_source_named_by_its_host(): void
    {
        foreach ([
            'https://www.novelfire.net/book/x' => 'novelfire.net',
            // Look-alikes, and Google pages that are not books.
            'https://amazon.example.org/dp/B0ABCDEF12' => 'amazon.example.org',
            'https://notgoodreads.com/book/1' => 'notgoodreads.com',
            'https://hardcover.app.example.org/books/a' => 'hardcover.app.example.org',
            'https://audible.example.org/pd/B0ABCDEF12' => 'audible.example.org',
            'https://play.google.com/store/apps/details?id=x' => 'play.google.com',
            'https://www.google.com/search?q=x' => 'google.com',
        ] as $url => $label) {
            $this->assertSame(self::exact('source', $label, $url, 'source'), CatalogueLink::fromUrl($url));
        }
    }

    public function test_a_local_or_unusable_address_is_no_link(): void
    {
        foreach ([
            null, '', '   ', 'book://library/abc', 'comic://a', 'javascript:alert(1)', 'ftp://openlibrary.org/x', 'openlibrary.org/works/OL1W', 'https://', 'https:///works',
            'http://192.168.1.37:4567/manga/12', 'http://[fd00::1a2b]:4567/manga/12', 'http://localhost:4567/manga/12', 'http://suwayomi:4567/manga/12', 'http://nas./manga/12',
            // Two hosts, depending on who reads it.
            'https://evil.example\\@www.audible.com/pd/B0ABCDEF12', 'https://www.audible.com@evil.example/', "https://openlibrary.org/\nx", 'https://openlibrary.org/a b',
        ] as $url) {
            $this->assertNull(CatalogueLink::fromUrl($url), json_encode($url));
        }
    }

    public function test_an_audible_product_page_is_told_to_stay_in_its_store(): void
    {
        $url = fn(string $url) => CatalogueLink::fromUrl($url)['url'];
        $this->assertSame('https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=true', $url('https://www.audible.com/pd/B0ABCDEF12'));
        $this->assertSame('https://www.audible.de/pd/A-Book/B0ABCDEF12?ref=a%20b&ipRedirectOverride=true#reviews', $url('https://www.audible.de/pd/A-Book/B0ABCDEF12?ref=a%20b#reviews'));
        $this->assertSame('https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=false&x=1', $url('https://www.audible.com/pd/B0ABCDEF12?ipRedirectOverride=false&x=1'));
        $this->assertSame('https://www.audible.com/series/B0ABCDEF12', $url('https://www.audible.com/series/B0ABCDEF12'), 'only a product page');
    }

    // --- search() ---------------------------------------------------------------

    /** @return array{0: string, 1: array}  the address without its query, and the query read back */
    private function read(array $link): array
    {
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);

        return [strtok($link['url'], '?'), $query];
    }

    public function test_the_search_of_every_catalogue(): void
    {
        $title = 'Dungeon & Co: 100% "Real" é';
        $both = $title . ' Terry Pratchett';
        foreach ([
            ['novelupdates', 'Search NovelUpdates', 'https://www.novelupdates.com/series-finder/', ['sf' => '1', 'sh' => $title]],
            ['mangaupdates', 'Search MangaUpdates', 'https://www.mangaupdates.com/site/search/result', ['search' => $title]],
            ['mangadex', 'Search MangaDex', 'https://mangadex.org/search', ['q' => $title], 'source'],
            ['comicvine', 'Search Comic Vine', 'https://comicvine.gamespot.com/search/', ['i' => 'volume', 'q' => $title]],
            ['openlibrary', 'Search Open Library', 'https://openlibrary.org/search', ['q' => $both]],
            ['hardcover', 'Search Hardcover', 'https://hardcover.app/search', ['q' => $both]],
            ['google', 'Search Google Books', 'https://www.google.com/search', ['tbm' => 'bks', 'q' => $both]],
            ['audible', 'Search Audible', 'https://www.audible.com/search', ['keywords' => $both, 'ipRedirectOverride' => 'true']],
        ] as $case) {
            [$catalogue, $label, $page, $query] = $case;
            $link = CatalogueLink::search('book', " {$title} ", 'Terry Pratchett & Neil Gaiman', $catalogue);
            $this->assertSame([$catalogue, $label, false, $case[4] ?? 'catalogue'], [$link['catalogue'], $link['label'], $link['exact'], $link['kind']]);
            $this->assertSame([$page, $query], $this->read($link), $catalogue);
        }
        config(['novarr.audiobooks.audible_region' => 'uk']);
        $this->assertStringStartsWith('https://www.audible.co.uk/search?', CatalogueLink::search('audiobook', 'A Book')['url']);
    }

    public function test_only_the_first_author_is_searched_for(): void
    {
        foreach ([
            'Terry Pratchett, Neil Gaiman' => 'T Terry Pratchett', 'Terry Pratchett and Neil Gaiman' => 'T Terry Pratchett',
            'Alexander Sand' => 'T Alexander Sand', ' ' => 'T', '' => 'T', ', B' => 'T',
        ] as $author => $query) {
            $this->assertSame($query, $this->read(CatalogueLink::search('book', 'T', $author, 'openlibrary'))[1]['q'], "'{$author}'");
        }
        $this->assertSame('Skyward', $this->read(CatalogueLink::search(CatalogueLink::SERIES, 'Skyward', 'Brandon Sanderson'))[1]['q'], 'a book series: its name only');
    }

    public function test_no_search_without_a_title_or_a_search_page(): void
    {
        $this->assertNull(CatalogueLink::search('novel', '  ', 'Someone'));
        foreach (['itunes', 'goodreads', 'amazon', 'nowhere'] as $catalogue) {
            $this->assertNull(CatalogueLink::search('book', 'A Book', null, $catalogue), $catalogue);
        }
    }

    // --- defaultCatalogue(), name() ---------------------------------------------

    public function test_each_mediums_catalogue(): void
    {
        foreach (['novel' => 'novelupdates', 'manga' => 'mangaupdates', 'comic' => 'comicvine', 'audiobook' => 'audible', 'series' => 'hardcover'] as $medium => $catalogue) {
            $this->assertSame($catalogue, CatalogueLink::defaultCatalogue($medium));
            $this->assertSame($catalogue, CatalogueLink::search($medium, 'A Title')['catalogue']);
        }

        // A book's: Hardcover with a token, else Open Library, else Google Books.
        $this->assertSame('openlibrary', CatalogueLink::defaultCatalogue('book'), 'no token');
        config(['novarr.books.hardcover_token' => 'test-token']);
        $this->assertSame('hardcover', CatalogueLink::defaultCatalogue('book'));
        config(['novarr.books.sources' => ['google', 'itunes']]);
        $this->assertSame('google', CatalogueLink::defaultCatalogue('book'));
        config(['novarr.books.sources' => ['itunes']]);
        $this->assertSame('openlibrary', CatalogueLink::defaultCatalogue('book'), 'none that can be searched');
    }

    public function test_names(): void
    {
        $this->assertSame('Comic Vine', CatalogueLink::name('comicvine'));
        foreach (BookLookup::SOURCE_NAMES as $key => $name) {
            $this->assertSame($name, CatalogueLink::name($key));
        }
        $this->assertNull(CatalogueLink::name('nowhere'));
    }
}
