<?php

namespace Tests\Feature;

use App\Audiobook;
use App\BookSeriesInfo;
use App\Comics\ComicIdentity;
use App\Novel;
use App\NovelRequest;
use App\Support\CatalogueLink;
use App\Support\CurrentReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The catalogue links (App\Services\CatalogueLinks) as the series', the
 * audiobook's and the book series' pages print them: a new tab, no
 * referrer, a search named as one, and nothing linked twice. Which link an
 * item gets is CatalogueLinksTest's.
 */
class CatalogueLinkPagesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const LAN = 'http://192.168.1.37:4567/manga/12';

    private const ISBN = '9780306406157';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Cache::put('dashboard_attention', [], 900);
        config(['novarr.audiobooks.audible_region' => 'us']);
    }

    private function novel(string $medium, array $attrs = []): Novel
    {
        $novel = new Novel();
        $novel->forceFill($attrs + ['name' => 'Salt & Ash', 'author' => 'Ada Wren', 'status' => 0, 'group_id' => 1, 'medium' => $medium])->save();

        return $novel->fresh();
    }

    private function audiobook(array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => 'Salt & Ash', 'author' => 'Ada Wren', 'fingerprint' => sha1(uniqid('', true)), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 3_600_000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** The page as the owner and as a reader see it, each signed in. @return array{owner: string, reader: string} */
    private function pages(string $url): array
    {
        $owner = $this->enableSignIn();
        $reader = $this->makeReader();

        return [
            'owner' => $this->asSignedIn($owner)->get($url)->assertOk()->getContent(),
            'reader' => $this->asSignedIn($reader)->get($url)->assertOk()->getContent(),
        ];
    }

    /**
     * The attributes of every link on the page whose visible text is
     * "$label ↗", the addresses unescaped.
     *
     * @return list<array<string, string>>
     */
    private static function links(string $html, string $label): array
    {
        preg_match_all('#<a ([^>]*)>' . preg_quote($label, '#') . ' ↗<span class="visually-hidden"> \(opens in a new tab\)</span></a>#u', $html, $found);

        return array_map(function (string $attributes) {
            preg_match_all('/([a-z-]+)="([^"]*)"/', $attributes, $m);

            return array_combine($m[1], array_map(fn($v) => html_entity_decode($v, ENT_QUOTES), $m[2]));
        }, $found[1]);
    }

    /** One such link, in a new tab and without a referrer; returns its address. */
    private function assertLink(string $html, string $label, string $class = ''): string
    {
        $links = self::links($html, $label);
        $this->assertCount(1, $links, "one \"{$label}\" link");
        $this->assertSame('_blank', $links[0]['target']);
        $this->assertSame('noopener noreferrer', $links[0]['rel']);
        if ($class !== '') {
            $this->assertContains($class, explode(' ', $links[0]['class'] ?? ''));
        }

        return $links[0]['href'];
    }

    /** One such search link, for $text (its & escaped in the page and encoded in the query). */
    private function assertSearch(string $html, string $label, string $text, string $class = ''): void
    {
        $url = $this->assertLink($html, $label, $class);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertContains($text, $query);
        $this->assertStringContainsString('href="' . e($url) . '"', $html);
    }

    // --- Series, books and comics ---------------------------------------------------

    public function test_a_web_novel_links_its_trusted_novelupdates_page_for_everyone(): void
    {
        $source = 'https://novelfire.net/book/x';
        $page = 'https://www.novelupdates.com/series/x/';
        $novel = $this->novel(Novel::MEDIUM_NOVEL, ['translator_url' => $source, 'novelupdates_url' => $page, 'novelupdates_match_score' => 1]);

        $html = $this->pages(route('novels.show', $novel->id));
        foreach ($html as $one) {
            $this->assertSame($page, $this->assertLink($one, 'NovelUpdates', 'nv-meta-link'));
            $this->assertStringNotContainsString('Search NovelUpdates', $one);
        }
        // The source is the owner's link, once; a reader's page has no address of it.
        $this->assertSame(1, substr_count($html['owner'], 'href="' . $source . '"'));
        $this->assertStringNotContainsString($source, $html['reader']);
    }

    public function test_a_web_novel_without_a_match_gets_a_search(): void
    {
        // Added by hand, no source page: a search for the owner too.
        $manual = $this->novel(Novel::MEDIUM_NOVEL);
        foreach ($this->pages(route('novels.show', $manual->id)) as $html) {
            $this->assertSearch($html, 'Search NovelUpdates', 'Salt & Ash', 'nv-meta-link');
        }
    }

    public function test_a_web_novel_with_only_a_source_gets_a_search(): void
    {
        $source = 'https://novelfire.net/book/x';
        $novel = $this->novel(Novel::MEDIUM_NOVEL, ['translator_url' => $source]);
        $html = $this->pages(route('novels.show', $novel->id));
        $this->assertSearch($html['reader'], 'Search NovelUpdates', 'Salt & Ash');
        $this->assertStringNotContainsString($source, $html['reader']);
        // The owner has the source's page, once, and the same search: a source is not the catalogue.
        $this->assertSame(1, substr_count($html['owner'], 'href="' . $source . '"'));
        $this->assertSearch($html['owner'], 'Search NovelUpdates', 'Salt & Ash');
    }

    public function test_a_manga_on_a_local_address_gets_a_search_never_the_address(): void
    {
        $manga = $this->novel(Novel::MEDIUM_MANGA, ['translator_url' => self::LAN]);
        $html = $this->pages(route('novels.show', $manga->id));
        foreach ($html as $one) {
            $this->assertSearch($one, 'Search MangaUpdates', 'Salt & Ash', 'nv-meta-link');
        }
        $this->assertStringNotContainsString('192.168.1.37', $html['reader']);
        // The owner's source link (SourceLabelPagesTest) is the only one to it.
        $this->assertSame(1, substr_count($html['owner'], 'href="' . self::LAN . '"'));
    }

    public function test_an_identified_comic_links_comic_vine_once(): void
    {
        $comic = $this->novel(Novel::MEDIUM_COMIC, ['translator_url' => 'comic://a', 'comicvine_id' => 12, 'comicvine_status' => ComicIdentity::IDENTIFIED]);
        foreach ($this->pages(route('novels.show', $comic->id)) as $html) {
            $this->assertSame('https://comicvine.gamespot.com/volume/4050-12/', $this->assertLink($html, 'Comic Vine', 'nv-meta-link'));
            $this->assertSame(1, substr_count($html, 'href="https://comicvine.gamespot.com/'));
        }
    }

    public function test_a_comic_not_identified_gets_a_search(): void
    {
        $comic = $this->novel(Novel::MEDIUM_COMIC, [
            'translator_url' => 'comic://a', 'comicvine_status' => ComicIdentity::AMBIGUOUS,
            'comicvine_candidates' => [['id' => 99, 'name' => 'Salt & Ash', 'url' => 'https://comicvine.gamespot.com/salt-ash/4050-99/']],
        ]);
        $html = $this->pages(route('novels.show', $comic->id));
        foreach ($html as $one) {
            $this->assertSearch($one, 'Search Comic Vine', 'Salt & Ash', 'nv-meta-link');
            $this->assertSame([], self::links($one, 'Comic Vine'));
        }
        // The owner's picker links each candidate.
        $this->assertSame('https://comicvine.gamespot.com/salt-ash/4050-99/', $this->assertLink($html['owner'], 'On Comic Vine'));
    }

    public function test_a_book_links_a_search_or_its_files_isbn(): void
    {
        $book = $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt')]);
        $catalogue = CatalogueLink::name(CatalogueLink::defaultCatalogue(Novel::MEDIUM_BOOK));
        $html = $this->get(route('novels.show', $book->id))->assertOk()->getContent();
        $this->assertSearch($html, "Search {$catalogue}", 'Salt & Ash Ada Wren', 'nv-meta-link');

        NovelRequest::create([
            'user_id' => CurrentReader::ownerId(), 'medium' => Novel::MEDIUM_BOOK, 'title' => 'Salt & Ash', 'normalized_title' => 'salt ash',
            'status' => NovelRequest::STATUS_APPROVED, 'candidates' => [], 'novel_id' => $book->id, 'upload_meta' => ['sha1' => sha1('file'), 'isbn' => self::ISBN],
        ]);
        foreach ($this->pages(route('novels.show', $book->id)) as $html) {
            $this->assertSame('https://openlibrary.org/isbn/' . self::ISBN, $this->assertLink($html, 'Open Library', 'nv-meta-link'));
            $this->assertStringNotContainsString("Search {$catalogue}", $html);
        }
    }

    public function test_a_book_links_its_stored_isbn(): void
    {
        $book = $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt'), 'isbn' => self::ISBN]);
        foreach ($this->pages(route('novels.show', $book->id)) as $html) {
            $this->assertSame('https://openlibrary.org/isbn/' . self::ISBN, $this->assertLink($html, 'Open Library', 'nv-meta-link'));
        }
    }

    public function test_a_book_whose_isbn_open_library_does_not_have_links_a_search(): void
    {
        $book = $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt'), 'isbn' => self::ISBN, 'isbn_known' => false]);
        $catalogue = CatalogueLink::name(CatalogueLink::defaultCatalogue(Novel::MEDIUM_BOOK));
        foreach ($this->pages(route('novels.show', $book->id)) as $html) {
            $this->assertSearch($html, "Search {$catalogue}", 'Salt & Ash Ada Wren', 'nv-meta-link');
            $this->assertStringNotContainsString('openlibrary.org/isbn/', $html);
        }
    }

    // --- Audiobooks -------------------------------------------------------------------

    public function test_an_audiobook_links_audible_or_a_search_there(): void
    {
        $known = $this->audiobook(['asin' => 'B0ABCDEF12', 'audible_region' => 'uk']);
        $html = $this->get(route('audiobooks.show', $known->id))->assertOk()->getContent();
        $this->assertSame('https://www.audible.co.uk/pd/B0ABCDEF12?ipRedirectOverride=true', $this->assertLink($html, 'Audible', 'ab-series-link'));
        $this->assertStringNotContainsString('Search Audible', $html);

        $unknown = $this->audiobook();
        foreach ($this->pages(route('audiobooks.show', $unknown->id)) as $html) {
            $this->assertSearch($html, 'Search Audible', 'Salt & Ash Ada Wren', 'ab-series-link');
            $this->assertSame([], self::links($html, 'Audible'));
        }
    }

    // --- Book series ------------------------------------------------------------------

    public function test_a_book_series_without_a_hardcover_page_gets_a_search(): void
    {
        $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt'), 'series' => 'Tide & Stone', 'series_index' => 1]);
        $url = route('series.show', ['name' => 'Tide & Stone']);
        // A reader too, whose page has no description, no form and no list to show beside it.
        foreach ($this->pages($url) as $html) {
            $this->assertStringContainsString('<p class="series-source" id="seriesCatalogue">', $html);
            $this->assertSearch($html, 'Search Hardcover', 'Tide & Stone');
            $this->assertStringNotContainsString('id="seriesSource"', $html);
            $this->assertStringNotContainsString('id="seriesListSource"', $html);
        }
    }

    public function test_a_book_series_with_the_owners_list_shows_both_lines(): void
    {
        $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt'), 'series' => 'Tide & Stone', 'series_index' => 1]);
        $this->post(route('series.entries'), ['name' => 'Tide & Stone', 'entries' => "1. Salt & Ash\n2. Second Book"])->assertRedirect();
        $html = $this->get(route('series.show', ['name' => 'Tide & Stone']))->assertOk()->getContent();
        $this->assertStringContainsString('id="seriesListSource">Book list by the owner</p>', $html);
        $this->assertSearch($html, 'Search Hardcover', 'Tide & Stone');
    }

    public function test_a_book_series_from_hardcover_links_its_page_and_no_search(): void
    {
        $this->novel(Novel::MEDIUM_BOOK, ['translator_url' => 'book://library/' . sha1('salt'), 'series' => 'Tide & Stone', 'series_index' => 1]);
        \App\Books\SeriesCatalogue::sync();
        BookSeriesInfo::findByName('Tide & Stone')
            ->forceFill(['source' => BookSeriesInfo::SOURCE_HARDCOVER, 'hardcover_slug' => 'tide-stone', 'checked_at' => now()])->save();

        $html = $this->get(route('series.show', ['name' => 'Tide & Stone']))->assertOk()->getContent();
        $this->assertStringContainsString('From <a href="https://hardcover.app/series/tide-stone" rel="noopener noreferrer" target="_blank">Hardcover</a>', $html);
        $this->assertStringNotContainsString('id="seriesCatalogue"', $html);
        $this->assertStringNotContainsString('Search Hardcover', $html);
    }
}
