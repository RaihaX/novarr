<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\Books\SeriesIndex;
use App\Books\SeriesPage;
use App\Books\SeriesWorks;
use App\BookSeriesInfo;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * "Series by author" (/series/authors): every BOOK series under its authors
 * (App\Books\SeriesIndex), the works it reads all at once
 * (App\Books\SeriesWorks::everySeries()), its stored figures and the links
 * to it. Sign-in is off (every call is the owner) unless a test turns it on.
 */
class SeriesByAuthorTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        config(['novarr.books.hardcover_token' => '']);
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $series, ?float $index, ?string $author, string $medium = Novel::MEDIUM_BOOK): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => $medium, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    private function audiobook(string $title, ?Novel $book = null, array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => $title, 'novel_id' => $book?->id, 'author' => 'Ada Wren', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 3_600_000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** A series' row with a catalogue list of these titles, numbered from 1. */
    private function row(string $name, string $author, array $titles): BookSeriesInfo
    {
        return BookSeriesInfo::create([
            'key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'author' => $author, 'source' => BookSeriesInfo::SOURCE_HARDCOVER,
            'hardcover_id' => 77, 'hardcover_slug' => 'a-series', 'checked_at' => now(), 'entries' => $this->entries($author, $titles),
        ]);
    }

    private function entries(string $author, array $titles): array
    {
        return array_map(fn(int $i) => [
            'position' => (float) ($i + 1), 'title' => $titles[$i], 'authors' => [$author], 'year' => 2010, 'cover_url' => null,
            'hardcover_book_id' => 1000 + $i, 'hardcover_slug' => 'book-' . $i,
        ], array_keys($titles));
    }

    /** heading name => [series name => its line], as the index has them. */
    private function headings(): array
    {
        $out = [];
        foreach (SeriesIndex::byAuthor()['authors'] as $author) {
            $out[$author['name']] = array_column($author['series'], null, 'name');
        }

        return $out;
    }

    /** The page's text, whitespace collapsed. */
    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    /** The table's rows, in order: [author, series cell, in library, total]. */
    private function rows(array $query = []): array
    {
        $html = $this->get(route('series.authors', $query))->assertOk()->getContent();
        preg_match('/<tbody>(.*?)<\/tbody>/s', $html, $body);
        preg_match_all('/<tr\b.*?<\/tr>/s', $body[1], $rows);

        return array_map(function (string $row) {
            preg_match_all('/<td\b.*?<\/td>/s', $row, $cells);

            return array_map(fn(string $cell) => $this->text($cell), $cells[0]);
        }, $rows[0]);
    }

    /** The anchors of the table, in order: one per author, on their first row. */
    private function anchors(): array
    {
        preg_match_all('/<tr class="[^"]*" id="([^"]+)"/', $this->get(route('series.authors'))->assertOk()->getContent(), $m);

        return $m[1];
    }

    /** The authors whose page ?author= opens: key => the page's text. */
    private function authorPages(string $author): array
    {
        $html = $this->get(route('series.authors', ['author' => $author]))->assertOk()->assertViewIs('series.author')->getContent();
        preg_match_all('/<section class="series-author-page" data-author-page="([^"]+)"/', $html, $m, PREG_OFFSET_CAPTURE);
        $pages = [];
        foreach ($m[1] as $i => [$key]) {
            $from = $m[0][$i][1];
            $pages[$key] = $this->text(substr($html, $from, ($m[0][$i + 1][1] ?? strlen($html)) - $from));
        }

        return $pages;
    }

    private function statements(callable $do): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $do();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    }

    // --- The works -----------------------------------------------------------

    public function test_every_series_has_the_works_the_series_page_loads(): void
    {
        $this->book('Tide', 'Books Only', 2, 'Ada Wren');
        $this->book('Ebb', 'Books Only', 1, 'Ada Wren');
        $this->book('Loose', null, null, 'Ada Wren');
        $linked = $this->book('Ember', 'With Audio', 1, 'Bo Lark');
        $this->audiobook('Ember', $linked);
        $this->audiobook('Alone Two', null, ['series' => 'Audio Only', 'series_index' => 2]);
        $this->audiobook('Alone One', null, ['series' => 'Audio Only', 'series_index' => 1]);
        // Its book has no series: its own counts.
        $this->audiobook('Plain', $this->book('Plain', null, null, 'Cy Finch'), ['series' => 'Named By Audio', 'series_index' => 3]);
        // Its book's series wins over its own.
        $this->audiobook('Ember, Again', $linked, ['series' => 'Another Name', 'series_index' => 9]);
        // Two spellings of one name.
        $this->book('First', 'The  Long Road', 1, 'Di Heron');
        $this->book('Second', 'the long road', 2, 'Di Heron');
        $this->audiobook('Third', null, ['series' => 'THE LONG ROAD', 'series_index' => 3]);
        // A name PHP reads as a number, and one with LIKE's own characters.
        $this->book('Ring', '1632', 1, 'Ed Swift');
        $this->book('Half', '50% Écho_s', 1, 'Ed Swift');
        // A book that is gone, and one that moved to Web Novels with its series.
        $gone = $this->book('Gone', 'Gone Series', 1, 'Ed Swift');
        $this->audiobook('Gone', $gone, ['series' => 'Kept By Audio']);
        $gone->delete();
        $moved = $this->book('Moved', 'Moved Series', 1, 'Ed Swift', Novel::MEDIUM_NOVEL);
        $this->audiobook('Moved', $moved);
        $this->audiobook('Moved, Named', $moved, ['series' => 'Moved Series']);

        $every = SeriesWorks::everySeries();

        $keys = ['books only', 'with audio', 'audio only', 'named by audio', 'the long road', '1632', '50% écho_s', 'kept by audio', 'moved series'];
        $this->assertEqualsCanonicalizing($keys, array_map('strval', array_keys($every)));
        foreach ([...$keys, 'another name', 'gone series'] as $key) {
            $loaded = SeriesWorks::load($key);
            foreach (['books', 'audiobooks'] as $kind) {
                $ids = fn($works) => $works->map(fn($w) => (int) $w->id)->values()->all();
                $this->assertSame($ids($loaded[$kind]), $ids($every[$key][$kind] ?? collect()), "{$key}: {$kind}");
            }
        }
        $this->assertSame([(int) $linked->id], $every['with audio']['books']->keys()->all());
        $this->assertSame($every['with audio']['books'][$linked->id], $every['with audio']['audiobooks'][0]->novel);
    }

    public function test_the_works_of_every_series_take_three_statements(): void
    {
        $this->book('Tide', 'One', 1, 'Ada Wren');
        $this->audiobook('Plain', $this->book('Plain', null, null, 'Cy Finch'), ['series' => 'Two']);

        $this->assertSame(3, $this->statements(function () {
            foreach (SeriesWorks::everySeries() as $works) {
                foreach ($works['audiobooks'] as $a) {
                    $a->effectiveSeries();
                    $a->displayAuthor();
                }
            }
        }));
    }

    // --- The page ------------------------------------------------------------

    public function test_authors_are_in_order_each_with_their_series(): void
    {
        $this->book('Tide', 'Sea', 1, 'zoe Young');
        $this->book('Ember', 'Fire', 1, 'Émile Lark');
        $this->book('Ash', 'Fire', 2, 'Émile Lark');
        $this->book('Oak', 'Bark', 1, 'Émile Lark');
        $this->book('Reed', 'Marsh', 1, 'Ada Wren');
        $this->row('Sea', 'zoe Young', ['Tide', 'Ebb', 'Flow']);

        $this->assertSame(['Ada Wren', 'Émile Lark', 'zoe Young'], array_keys($this->headings()));
        $this->assertSame(['author-ada-wren', 'author-emile-lark', 'author-zoe-young'], $this->anchors());
        $this->assertSame([
            ['Ada Wren', 'Marsh', '1', '—not known'],
            ['Émile Lark', 'Bark', '1', '—not known'],
            ['Émile Lark', 'Fire', '2', '—not known'],
            ['zoe Young', 'Sea', '1', '3'],
        ], $this->rows());

        $html = $this->get(route('series.authors'))->assertOk()->getContent();
        $this->assertStringContainsString('4 series · 3 authors', $this->text($html));
        $this->assertStringContainsString('<a href="#author-emile-lark">E</a>', $html);
        $this->assertStringContainsString(e(route('series.show', ['name' => 'Sea'])), $html);
        $this->assertStringContainsString('id="seriesAuthorsFind"', $html);
    }

    public function test_names_are_in_natural_order_a_space_before_a_letter(): void
    {
        foreach (['Book 10', 'Book 2', 'Bookend', 'book 1'] as $series) {
            $this->book("Of {$series}", $series, 1, 'Anna Bee');
        }
        $this->book('Reed', 'Marsh', 1, 'Ann Zed');

        $headings = array_map('array_keys', $this->headings());
        $this->assertSame(['Ann Zed' => ['Marsh'], 'Anna Bee' => ['book 1', 'Book 2', 'Book 10', 'Bookend']], $headings);
    }

    public function test_the_letter_bar_ends_with_the_names_that_start_with_no_letter(): void
    {
        $this->book('Tide', 'Sea', 1, '3 Wise Monkeys');
        $this->book('Ember', 'Fire', 1, 'Bo Lark');

        $html = $this->get(route('series.authors'))->assertOk()->getContent();
        preg_match('/<nav[^>]*id="seriesAuthorsLetters".*?<\/nav>/s', $html, $nav);
        $this->assertSame('B #', $this->text($nav[0]));
    }

    public function test_every_line_is_the_series_pages_own(): void
    {
        $this->book('Tide', 'Listed', 1, 'Ada Wren');
        $this->book('Flow', 'Listed', 3, 'Ada Wren');
        $this->row('Listed', 'Ada Wren', ['Tide', 'Ebb', 'Flow', 'Swell']);
        foreach ([1 => 'Oak', 2 => 'Ash', 5 => 'Elm'] as $n => $title) {
            $this->book($title, 'Gaps', $n, 'Bo Lark');
        }
        $this->book('Reed', 'Copies', 1, 'Cy Finch');
        $this->book('Reed', 'Copies', 1, 'Cy Finch');
        $this->book('Rush', 'Copies', 2, 'Cy Finch');

        $series = array_column(SeriesIndex::series(), null, 'name');
        $this->assertSame(['Copies', 'Gaps', 'Listed'], array_keys($series));
        foreach ($series as $name => $line) {
            $page = SeriesPage::build($name);
            $this->assertSame(
                SeriesPage::libraryLine(SeriesPage::collapsed($page['entries']), $page['gaps']),
                ['held' => $line['held'], 'listed' => $line['listed']],
                $name,
            );
        }
        $this->assertSame([2, 4, true], [$series['Listed']['held'], $series['Listed']['listed'], $series['Listed']['known']]);
        $this->assertSame([3, 5, true], [$series['Gaps']['held'], $series['Gaps']['listed'], $series['Gaps']['known']]);
        $this->assertSame([2, 2, false], [$series['Copies']['held'], $series['Copies']['listed'], $series['Copies']['known']]);
    }

    public function test_a_complete_series_is_marked(): void
    {
        $this->book('Tide', 'Whole', 1, 'Ada Wren');
        $this->row('Whole', 'Ada Wren', ['Tide']);
        $this->book('Ember', 'Part', 1, 'Ada Wren');

        $html = $this->get(route('series.authors'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/is-complete[^>]*data-series="whole"/', $html);
        $this->assertDoesNotMatchRegularExpression('/is-complete[^>]*data-series="part"/', $html);
    }

    public function test_same_named_series_stay_under_their_own_authors(): void
    {
        $this->book('Inception', 'Star Force', 1, 'Aer-Ki Jyr');
        $this->book('Demon Star', 'Starforce', 12, 'B. V. Larson, David Vandyke');

        $headings = array_map('array_keys', $this->headings());
        $this->assertSame([
            'Aer-Ki Jyr' => ['Star Force'],
            'B. V. Larson' => ['Starforce'],
            'David Vandyke' => ['Starforce'],
        ], $headings);
        $this->assertSame(2, SeriesIndex::byAuthor()['series']);
    }

    public function test_spellings_of_one_author_share_a_heading(): void
    {
        $this->book('Inception', 'Star Force', 1, 'Aer-ki Jyr');
        $this->book('Integration', 'Star Force', 2, 'Aer-Ki Jyr');
        $this->book('Gemini', 'Star Force', 3, 'Aer-Ki Jyr');
        $this->book('Reboot', 'Another', 1, 'Aer-ki Jyr');
        $this->book('Restart', 'A Third', 1, 'Aer-Ki Jyr');
        // A title page in capitals is the same person, not a heading of its own.
        $this->book('Trailblazer', 'Star Force', 4, 'AER-KI JYR');
        $this->row('Star Force', 'Aer-ki Jyr', ['Inception', 'Integration']);

        $headings = $this->headings();
        $this->assertSame(['Aer-Ki Jyr'], array_keys($headings));
        $this->assertSame(['A Third', 'Another', 'Star Force'], array_keys($headings['Aer-Ki Jyr']));
        $this->assertSame(4, $headings['Aer-Ki Jyr']['Star Force']['theirs']);
        $this->assertSame(['Aer-Ki Jyr'], array_values(array_unique(array_column($this->rows(), 0))));
        $this->assertSame(['author-aer-ki-jyr'], $this->anchors());
    }

    public function test_a_co_written_series_is_under_every_author(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Michael Anderle');
        $this->book('Two', 'Federal Witch', 2, 'Michael Anderle');
        $this->book('Three', 'Federal Witch', 3, 'Michael Anderle, Ts Paul');

        $this->assertSame(['author-michael-anderle', 'author-ts-paul'], $this->anchors());
        $this->assertSame([
            ['Michael Anderle', 'Federal Witch', '3', '—not known'],
            ['Ts Paul', 'Federal Witch · 1 by this author', '3', '—not known'],
        ], $this->rows());
    }

    public function test_a_series_naming_nobody_is_last_under_unknown_author(): void
    {
        $this->book('One', 'Orphans', 1, null);
        $this->book('Two', 'Mixed Bag', 1, 'Various');
        $this->book('Three', 'Known', 1, 'Zoe Young');

        $authors = SeriesIndex::byAuthor()['authors'];
        $last = end($authors);
        $this->assertSame(['', 'Unknown author', '#', 'author-unknown'], [$last['key'], $last['name'], $last['initial'], $last['anchor']]);
        $this->assertSame(['Mixed Bag', 'Orphans'], array_column($last['series'], 'name'));
        $this->assertSame(1, $last['series'][0]['theirs']);

        $this->assertSame([
            ['Zoe Young', 'Known', '1', '—not known'],
            ['Unknown author', 'Mixed Bag', '1', '—not known'],
            ['Unknown author', 'Orphans', '1', '—not known'],
        ], $this->rows());
        $this->assertSame(['author-zoe-young', 'author-unknown'], $this->anchors());
        $this->assertStringContainsString('3 series · 1 author', $this->text($this->get(route('series.authors'))->getContent()));
    }

    public function test_an_audiobook_only_series_is_under_the_audiobooks_author(): void
    {
        $this->audiobook('Sunreach', null, ['series' => 'Flight', 'series_index' => 1, 'author' => 'Janci Patterson']);

        $this->assertSame(['Janci Patterson' => ['Flight']], array_map('array_keys', $this->headings()));
    }

    public function test_one_authors_series(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Michael Anderle, Ts Paul');
        $this->book('Two', 'Elsewhere', 1, 'Bo Lark');

        $pages = $this->authorPages('TS PAUL');
        $this->assertSame(['ts paul'], array_keys($pages));
        $this->assertStringContainsString('Federal Witch', $pages['ts paul']);
        $this->assertStringNotContainsString('Elsewhere', $pages['ts paul']);
        $this->assertSame(['michael anderle', 'ts paul'], array_keys($this->authorPages('Michael Anderle, Ts Paul')));
        $html = $this->get(route('series.authors', ['author' => 'ts paul']))->assertOk()->getContent();
        $this->assertStringContainsString('id="seriesAuthorsAll"', $html);
        $this->assertStringContainsString('<span>Ts Paul</span>', $html);
        $this->assertStringNotContainsString('id="seriesAuthorsFind"', $html);
        $this->assertStringNotContainsString('id="seriesAuthorsLetters"', $html);
        // The library's totals are not shown as one author's.
        $this->assertStringNotContainsString('id="seriesAuthorsTotals"', $html);
    }

    public function test_an_author_with_no_series_shows_everybody_and_says_so(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Ts Paul');
        $this->book('Two', 'Orphans', 1, null);

        foreach (['Nobody <Here>', 'Unknown author', 'Various'] as $asked) {
            $this->get(route('series.authors', ['author' => $asked]))->assertOk()
                ->assertViewIs('series.authors')->assertViewHas('notFound', true)
                ->assertSee("No series by “{$asked}” in your library.")
                ->assertSee('id="author-ts-paul"', false)->assertSee('id="author-unknown"', false);
        }
        // Not a name: read as not asked.
        foreach ([['author' => ['x']], ['author' => '  '], ['author' => str_repeat('a', 256)]] as $query) {
            $this->get(route('series.authors', $query))->assertOk()->assertViewHas('author', null)->assertViewHas('notFound', false);
        }
    }

    public function test_the_catalogues_spelling_of_an_author_finds_the_librarys(): void
    {
        $this->book('The Two Towers', 'The Lord of the Rings', 2, 'John Ronald Reuel Tolkien');
        $this->book('Two', 'Elsewhere', 1, 'Bo Lark');
        $this->book('Three', 'Orphans', 1, null);

        $this->assertSame(['john ronald reuel tolkien'], array_keys($this->authorPages('J.R.R. Tolkien')));
    }

    public function test_the_links_to_it(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Michael Anderle, Ts Paul');
        $this->book('Two', 'Mixed Bag', 1, 'Various');

        $html = $this->get(route('series.show', ['name' => 'Federal Witch']))->assertOk()->getContent();
        preg_match('/<p class="series-author mb-0" id="seriesAuthor">.*?<\/p>/s', $html, $line);
        $this->assertSame('Michael Anderle, Ts Paul', $this->text($line[0]));
        foreach (['Michael Anderle', 'Ts Paul'] as $person) {
            $this->assertStringContainsString('href="' . e(route('series.authors', ['author' => $person])) . '"', $line[0]);
        }
        $this->assertStringContainsString('<a href="' . route('series.authors') . '">Series</a>', $html);

        $html = $this->get(route('series.show', ['name' => 'Mixed Bag']))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="series-author mb-0" id="seriesAuthor">Various</p>', $html);

        $this->get(route('novels.index', ['medium' => 'book']))->assertOk()->assertSee('id="seriesByAuthorLink"', false);
        $this->get(route('novels.index', ['medium' => 'novel']))->assertOk()->assertDontSee('id="seriesByAuthorLink"', false);
    }

    public function test_an_empty_library(): void
    {
        $this->book('Loose', null, null, 'Ada Wren');

        $this->get(route('series.authors'))->assertOk()
            ->assertSee('No book series in your library yet.')
            ->assertDontSee('id="seriesAuthorsList"', false)->assertDontSee('id="seriesAuthorsFind"', false);
        $this->assertSame(['series' => 0, 'authors' => []], SeriesIndex::byAuthor());
    }

    // --- Who may open it -----------------------------------------------------

    public function test_a_reader_opens_it_and_a_visitor_signs_in_first(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Ts Paul');
        $this->enableSignIn();

        $this->asSignedIn($this->makeReader())->get(route('series.authors'))->assertOk()->assertSee('Federal Witch');

        $page = $this->asNobody()->get(route('series.show', ['name' => 'Federal Witch']));
        $index = $this->asNobody()->get(route('series.authors'));
        $this->assertSame($page->getStatusCode(), $index->getStatusCode());
        $index->assertRedirect($page->headers->get('Location'));
    }

    // --- The apps' API (GET /api/v1/series/authors) ---------------------------

    public function test_the_api_lists_the_authors_as_the_page_does(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren');
        $this->book('Ebb', 'Sea', 2, 'Ada Wren, Bo Lark');
        $this->row('Sea', 'Ada Wren', ['Tide', 'Ebb', 'Flow']);
        $this->book('Ember', 'Fire', 1, 'Bo Lark');
        $this->book('Lost', 'Orphans', 1, null);

        $json = $this->getJson('/api/v1/series/authors')->assertOk()->json();

        $this->assertSame(['authors', 'totals', 'author', 'filtered'], array_keys($json));
        $this->assertSame(['authors' => 2, 'series' => 3], $json['totals']);
        $this->assertNull($json['author']);
        $this->assertFalse($json['filtered']);
        $this->assertSame([
            ['key' => 'ada wren', 'name' => 'Ada Wren', 'initial' => 'A', 'series' => [
                ['key' => 'sea', 'name' => 'Sea', 'held' => 2, 'listed' => 3, 'known' => true, 'works' => 2, 'theirs' => 2],
            ]],
            ['key' => 'bo lark', 'name' => 'Bo Lark', 'initial' => 'B', 'series' => [
                ['key' => 'fire', 'name' => 'Fire', 'held' => 1, 'listed' => 1, 'known' => false, 'works' => 1, 'theirs' => 1],
                ['key' => 'sea', 'name' => 'Sea', 'held' => 2, 'listed' => 3, 'known' => true, 'works' => 2, 'theirs' => 1],
            ]],
            ['key' => '', 'name' => 'Unknown author', 'initial' => '#', 'series' => [
                ['key' => 'orphans', 'name' => 'Orphans', 'held' => 1, 'listed' => 1, 'known' => false, 'works' => 1, 'theirs' => 1],
            ]],
        ], $json['authors']);
        // The same people and series, in the same order, as the page's own builder.
        $index = SeriesIndex::byAuthor();
        $this->assertSame(array_column($index['authors'], 'key'), array_column($json['authors'], 'key'));
        foreach ($index['authors'] as $i => $author) {
            $this->assertSame(
                array_map(fn(array $s) => array_intersect_key($s, array_flip(['key', 'name', 'held', 'listed', 'known', 'works', 'theirs'])), $author['series']),
                $json['authors'][$i]['series']
            );
        }
    }

    public function test_the_api_gives_one_authors_series(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Michael Anderle, Ts Paul');
        $this->book('The Two Towers', 'The Lord of the Rings', 2, 'John Ronald Reuel Tolkien');
        $this->book('Three', 'Orphans', 1, null);
        $names = fn(array $json) => array_column($json['authors'], 'name');

        $json = $this->getJson('/api/v1/series/authors?' . http_build_query(['author' => ' TS PAUL ']))->assertOk()->json();
        $this->assertSame(['Ts Paul'], $names($json));
        $this->assertSame('TS PAUL', $json['author']);
        $this->assertTrue($json['filtered']);
        // The library's totals, not one author's.
        $this->assertSame(['authors' => 3, 'series' => 3], $json['totals']);

        // Each person of a field naming several; the catalogue's spelling of a name.
        $this->assertSame(['Michael Anderle', 'Ts Paul'], $names($this->getJson('/api/v1/series/authors?' . http_build_query(['author' => 'Michael Anderle, Ts Paul']))->json()));
        $this->assertSame(['John Ronald Reuel Tolkien'], $names($this->getJson('/api/v1/series/authors?' . http_build_query(['author' => 'J.R.R. Tolkien']))->json()));

        // A name nobody in the library has: everybody, and it says so.
        foreach (['Nobody Here', 'Unknown author'] as $asked) {
            $json = $this->getJson('/api/v1/series/authors?' . http_build_query(['author' => $asked]))->assertOk()->json();
            $this->assertSame($asked, $json['author']);
            $this->assertFalse($json['filtered']);
            $this->assertCount(4, $json['authors']);
        }
        // Not a name: read as not asked.
        foreach ([['author' => ['x']], ['author' => '  '], ['author' => str_repeat('a', 256)]] as $query) {
            $json = $this->getJson('/api/v1/series/authors?' . http_build_query($query))->assertOk()->json();
            $this->assertNull($json['author']);
            $this->assertFalse($json['filtered']);
            $this->assertCount(4, $json['authors']);
        }
    }

    public function test_the_api_answers_a_conditional_get_with_304_until_the_list_changes(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren');
        $first = $this->getJson('/api/v1/series/authors')->assertOk();
        $etag = $first->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->getJson('/api/v1/series/authors', ['If-None-Match' => $etag])->assertStatus(304);

        // Another book in another series: the list is another one, and it is sent.
        $this->book('Granite', 'Mountain', 1, 'Ada Wren');
        \App\Books\SeriesIndex::forget();
        $this->getJson('/api/v1/series/authors', ['If-None-Match' => $etag])->assertOk()->assertJsonPath('authors.0.name', 'Ada Wren');
    }

    public function test_the_api_of_an_empty_library(): void
    {
        $this->book('Alone', null, null, 'Ada Wren');

        $this->getJson('/api/v1/series/authors')->assertOk()
            ->assertExactJson(['authors' => [], 'totals' => ['authors' => 0, 'series' => 0], 'author' => null, 'filtered' => false]);
    }

    public function test_a_reader_calls_the_api_and_a_visitor_does_not(): void
    {
        $this->book('One', 'Federal Witch', 1, 'Ts Paul');
        $reader = $this->makeReader();
        $this->enableSignIn();

        $this->asNobody()->getJson('/api/v1/series/authors')->assertUnauthorized();
        $this->asToken($this->tokenFor($reader))->getJson('/api/v1/series/authors')->assertOk()
            ->assertJsonPath('authors.0.name', 'Ts Paul')->assertJsonPath('authors.0.series.0.name', 'Federal Witch');
    }

    public function test_the_apis_statements_do_not_grow_with_the_library(): void
    {
        $measure = function (): array {
            SeriesIndex::forget();
            AudiobookLibrary::forgetNovelMap();
            $cold = $this->statements(fn() => $this->getJson('/api/v1/series/authors')->assertOk());

            return [$cold, $this->statements(fn() => $this->getJson('/api/v1/series/authors?author=Author%202')->assertOk()->assertJsonPath('filtered', true))];
        };

        // The settings are read once, by the first request of all.
        $this->getJson('/api/v1/series/authors')->assertOk();
        $this->manySeries(1, 3);
        $few = $measure();
        $this->manySeries(4, 40);
        $many = $measure();

        $this->assertSame(4, $many[1], 'warm: three for the works, one for the rows, as the page');
        $this->getJson('/api/v1/series/authors')->assertJsonPath('totals', ['authors' => 41, 'series' => 40]);
        $this->assertSame($few, $many);
        $this->assertLessThanOrEqual($many[0], $many[1]);
    }

    // --- Statements and the stored figures -----------------------------------

    /** Series $from to $to, each with a list, two books, an audiobook of one and one with a book outside any series. */
    private function manySeries(int $from, int $to): void
    {
        for ($i = $from; $i <= $to; $i++) {
            $book = $this->book("Tide {$i}", "Series {$i}", 1, "Author {$i}");
            $this->book("Ebb {$i}", "Series {$i}", 2, "Author {$i}, Ada Wren");
            $this->audiobook("Tide {$i}", $book);
            $this->audiobook("Loose {$i}", $this->book("Loose {$i}", null, null, "Author {$i}"), ['series' => "Series {$i}", 'series_index' => 3]);
            $this->row("Series {$i}", "Author {$i}", ["Tide {$i}", "Ebb {$i}", "Flow {$i}"]);
        }
    }

    public function test_the_statements_do_not_grow_with_the_library(): void
    {
        $measure = function (): array {
            SeriesIndex::forget();
            AudiobookLibrary::forgetNovelMap();
            $cold = $this->statements(fn() => SeriesIndex::byAuthor());

            return [$cold, $this->statements(fn() => SeriesIndex::byAuthor())];
        };

        $this->manySeries(1, 3);
        $few = $measure();
        $this->manySeries(4, 40);
        $many = $measure();

        $this->assertSame(40, SeriesIndex::byAuthor()['series']);
        $this->assertSame($few, $many);
        $this->assertSame(4, $many[1], 'warm: three for the works, one for the rows');
        $this->assertLessThanOrEqual($many[0], $many[1]);
    }

    public function test_the_stored_figures_follow_the_library(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren');
        $row = $this->row('Sea', 'Ada Wren', ['Tide', 'Ebb', 'Flow']);
        $lone = $this->book('Ember', 'Fire', 1, 'Ada Wren');
        $line = function (string $name): ?array {
            $series = array_column(SeriesIndex::series(), null, 'name')[$name] ?? null;

            return $series === null ? null : [$series['held'], $series['listed']];
        };

        $this->assertSame([1, 3], $line('Sea'));
        $stored = Cache::get(SeriesIndex::CACHE_KEY);
        $this->assertEqualsCanonicalizing(['sea', 'fire'], array_keys($stored));

        $this->book('Ebb', 'Sea', 2, 'Ada Wren');
        $this->assertSame([2, 3], $line('Sea'));
        $this->assertSame($stored['fire'], Cache::get(SeriesIndex::CACHE_KEY)['fire']);

        $row->update(['entries' => $this->entries('Ada Wren', ['Tide', 'Ebb', 'Flow', 'Swell', 'Surge'])]);
        $this->assertSame([2, 5], $line('Sea'));

        $lone->delete();
        $this->assertNull($line('Fire'));
        $this->assertSame(['sea'], array_keys(Cache::get(SeriesIndex::CACHE_KEY)));
    }

    public function test_a_stored_line_is_used_while_nothing_changed(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren');
        SeriesIndex::series();
        $stored = Cache::get(SeriesIndex::CACHE_KEY);
        $stored['sea']['held'] = 42;
        Cache::forever(SeriesIndex::CACHE_KEY, $stored);

        $this->assertSame(42, SeriesIndex::series()[0]['held']);
        SeriesIndex::forget();
        $this->assertSame(1, SeriesIndex::series()[0]['held']);
    }

    public function test_the_page_opens_without_the_cache(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren');
        Cache::shouldReceive('get')->with(SeriesIndex::CACHE_KEY)->andThrow(new \RuntimeException('down'));
        Cache::shouldReceive('forever')->with(SeriesIndex::CACHE_KEY, \Mockery::any())->andThrow(new \RuntimeException('down'));
        Log::shouldReceive('warning')->once();

        $this->assertSame(1, SeriesIndex::series()[0]['held']);
    }
}
