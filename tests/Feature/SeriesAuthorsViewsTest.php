<?php

namespace Tests\Feature;

use App\Books\SeriesIndex;
use App\BookSeriesInfo;
use App\File;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The two views of "Series by author" (/series/authors): the switch and what
 * remembers it, the table's sorting (App\Books\SeriesIndex::rows()), the
 * grid's cards and covers, the letter bar in each, and the statements both
 * take. What is listed, and its figures: SeriesByAuthorTest.
 */
class SeriesAuthorsViewsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        config(['novarr.books.hardcover_token' => '']);
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $series, ?float $index, ?string $author): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    /** A series' row with a catalogue list of $total books, the first ones titled as given. */
    private function listed(string $name, string $author, array $titles, int $total): void
    {
        $entries = [];
        for ($i = 0; $i < $total; $i++) {
            $entries[] = [
                'position' => (float) ($i + 1), 'title' => $titles[$i] ?? "{$name} Unheld {$i}", 'authors' => [$author], 'year' => 2010,
                'cover_url' => null, 'hardcover_book_id' => 1000 + $i, 'hardcover_slug' => 'book-' . $i,
            ];
        }
        BookSeriesInfo::create([
            'key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'author' => $author, 'source' => BookSeriesInfo::SOURCE_HARDCOVER,
            'hardcover_id' => 77, 'hardcover_slug' => 'a-series', 'checked_at' => now(), 'entries' => $entries,
        ]);
    }

    private function cover(Novel $novel, string $path): void
    {
        File::forceCreate(['file_name' => basename($path), 'file_path' => $path, 'file_type' => Novel::class, 'file_id' => $novel->id]);
    }

    /** Four series of three authors and one of nobody: held 2/1/1/1/3, totals 5/10/–/2/–. */
    private function library(): void
    {
        $this->book('Tide', 'Sea 10', 1, 'Ada Wren');
        $this->book('Ebb', 'Sea 10', 2, 'Ada Wren');
        $this->listed('Sea 10', 'Ada Wren', ['Tide', 'Ebb'], 5);
        $this->book('Reed', 'sea 2', 1, 'Bo Lark');
        $this->listed('sea 2', 'Bo Lark', ['Reed'], 10);
        $this->book('Oak', 'Émber', 1, 'Bo Lark');
        $this->book('Ash', 'Dusk', 1, 'Cy Finch');
        $this->listed('Dusk', 'Cy Finch', ['Ash'], 2);
        foreach ([1, 2, 3] as $n) {
            $this->book("Lost {$n}", 'Marsh', $n, null);
        }
    }

    private function html(array $query = []): string
    {
        return $this->get(route('series.authors', $query))->assertOk()->assertViewIs('series.authors')->getContent();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
    }

    /** "author / series" of each row shown, by the names the find box reads. */
    private function order(array $query): array
    {
        preg_match_all('/<tr\b[^>]*data-author="([^"]*)" data-series="([^"]*)"/', $this->html(['view' => 'table'] + $query), $m);

        return array_map(fn(string $a, string $s) => "{$a} / {$s}", $m[1], $m[2]);
    }

    /** The grid's cards: anchor => html. */
    private function cards(array $query = []): array
    {
        preg_match_all('/<article class="series-author-card[^"]*" id="([^"]+)".*?<\/article>/s', $this->html(['view' => 'grid'] + $query), $m);

        return array_combine($m[1], $m[0]);
    }

    private function letters(array $query): array
    {
        preg_match('/<nav[^>]*id="seriesAuthorsLetters".*?<\/nav>/s', $this->html($query), $nav);
        preg_match_all('/<a href="([^"]*)">([^<]*)<\/a>/', $nav[0], $m);

        return array_combine($m[2], array_map('html_entity_decode', $m[1]));
    }

    // --- The switch ----------------------------------------------------------

    public function test_the_table_is_the_default_and_the_choice_is_remembered(): void
    {
        $this->library();

        $html = $this->html();
        $this->assertStringContainsString('class="series-authors" data-view="table"', $html);
        $this->assertStringContainsString('series-authors-table', $html);
        $this->assertStringNotContainsString('series-author-card', $html);
        $this->assertMatchesRegularExpression('/data-view-choice="table"[^>]*aria-current="true"/', $html);
        $this->assertDoesNotMatchRegularExpression('/data-view-choice="grid"[^>]*aria-current/', $html);

        foreach ([['view' => 'grid'], [], ['view' => 'nonsense'], ['view' => ['table']], ['author' => 'Nobody Here']] as $query) {
            $html = $this->html($query);
            $this->assertStringContainsString('class="series-authors" data-view="grid"', $html);
            $this->assertStringContainsString('series-author-card', $html);
            $this->assertStringNotContainsString('series-authors-table', $html);
            $this->assertMatchesRegularExpression('/data-view-choice="grid"[^>]*aria-current="true"/', $html);
        }
        $this->assertStringContainsString('data-view="table"', $this->html(['view' => 'table']));
        $this->assertStringContainsString('data-view="table"', $this->html());
    }

    public function test_the_choice_is_not_the_books_librarys(): void
    {
        $this->library();

        $this->get(route('novels.index', ['medium' => 'book', 'view' => 'grid']))->assertOk()->assertSessionHas('library_view', 'grid');
        $this->get(route('series.authors'))->assertViewHas('view', 'table')->assertSessionHas('library_view', 'grid');
        $this->get(route('series.authors', ['view' => 'grid']))->assertSessionHas('series_authors_view', 'grid');
        $this->get(route('novels.index', ['medium' => 'book', 'view' => 'table']))->assertOk()->assertSessionHas('series_authors_view', 'grid');
        $this->get(route('series.authors', ['view' => 'grid']))->assertSessionHas('library_view', 'table');
    }

    public function test_the_switch_keeps_the_sort(): void
    {
        $this->library();

        preg_match('/<a href="([^"]*)" data-view-choice="grid"/', $this->html(['view' => 'table', 'sort' => 'held', 'dir' => 'desc']), $m);
        parse_str((string) parse_url(html_entity_decode($m[1]), PHP_URL_QUERY), $query);
        $this->assertEquals(['view' => 'grid', 'sort' => 'held', 'dir' => 'desc'], $query);
    }

    public function test_an_empty_library_has_no_switch(): void
    {
        foreach (['table', 'grid'] as $view) {
            $html = $this->html(['view' => $view]);
            $this->assertStringContainsString('No book series in your library yet.', $html);
            $this->assertStringNotContainsString('data-view-choice="', $html);
        }
    }

    // --- The table's order ---------------------------------------------------

    public function test_each_column_sorts_both_ways(): void
    {
        $this->library();
        [$ada, $ember, $sea2, $cy, $nobody] = ['ada wren / sea 10', 'bo lark / ember', 'bo lark / sea 2', 'cy finch / dusk', 'unknown author / marsh'];

        $this->assertSame([$ada, $ember, $sea2, $cy, $nobody], $this->order(['sort' => 'author', 'dir' => 'asc']));
        $this->assertSame([$cy, $ember, $sea2, $ada, $nobody], $this->order(['sort' => 'author', 'dir' => 'desc']));
        $this->assertSame([$cy, $ember, $nobody, $sea2, $ada], $this->order(['sort' => 'series', 'dir' => 'asc']));
        $this->assertSame([$ada, $sea2, $nobody, $ember, $cy], $this->order(['sort' => 'series', 'dir' => 'desc']));
        // Ties by author, then series, in either direction.
        $this->assertSame([$ember, $sea2, $cy, $ada, $nobody], $this->order(['sort' => 'held', 'dir' => 'asc']));
        $this->assertSame([$nobody, $ada, $ember, $sea2, $cy], $this->order(['sort' => 'held', 'dir' => 'desc']));
        // The totals nobody knows are last, in either direction.
        $this->assertSame([$cy, $ada, $sea2, $ember, $nobody], $this->order(['sort' => 'total', 'dir' => 'asc']));
        $this->assertSame([$sea2, $ada, $cy, $ember, $nobody], $this->order(['sort' => 'total', 'dir' => 'desc']));
    }

    public function test_a_wrong_sort_or_direction_is_the_default(): void
    {
        $this->library();
        $default = $this->order([]);

        foreach ([['sort' => 'nonsense'], ['sort' => ['held']], ['dir' => 'sideways'], ['dir' => ['desc']], ['sort' => 'nonsense', 'dir' => '']] as $query) {
            $this->assertSame($default, $this->order($query));
            $this->assertMatchesRegularExpression('/class="col-author"\s+aria-sort="ascending"/', $this->html($query));
        }
        $this->assertSame($this->order(['sort' => 'held', 'dir' => 'asc']), $this->order(['sort' => 'held', 'dir' => 'sideways']));
    }

    public function test_the_headers_are_links_and_say_the_order(): void
    {
        $this->library();
        $html = $this->html(['view' => 'table', 'sort' => 'held', 'dir' => 'asc']);

        $this->assertSame(1, substr_count($html, 'aria-sort='));
        $this->assertMatchesRegularExpression('/class="col-held"\s+aria-sort="ascending"/', $html);
        $this->assertMatchesRegularExpression('/class="col-held"\s+aria-sort="descending"/', $this->html(['sort' => 'held', 'dir' => 'desc']));
        preg_match_all('/<th scope="col" class="col-(\w+)"[^>]*><a href="([^"]+)">/', $html, $m);
        $links = [];
        foreach ($m[1] as $i => $column) {
            parse_str((string) parse_url(html_entity_decode($m[2][$i]), PHP_URL_QUERY), $query);
            $links[$column] = [$query['view'], $query['sort'], $query['dir']];
        }
        $this->assertSame([
            'author' => ['table', 'author', 'asc'], 'series' => ['table', 'series', 'asc'],
            'held' => ['table', 'held', 'desc'], 'total' => ['table', 'total', 'asc'],
        ], $links);
    }

    public function test_rows_of_no_authors(): void
    {
        $this->assertSame([], SeriesIndex::rows([], 'total', 'desc'));
    }

    // --- The letter bar ------------------------------------------------------

    public function test_a_letter_jumps_or_sorts_by_author_first(): void
    {
        $this->library();
        $here = ['A' => '#author-ada-wren', 'B' => '#author-bo-lark', 'C' => '#author-cy-finch', '#' => '#author-unknown'];

        $this->assertSame($here, $this->letters(['view' => 'table']));
        $this->assertSame($here, $this->letters(['view' => 'grid']));
        $this->assertSame($here, $this->letters(['view' => 'grid', 'sort' => 'held', 'dir' => 'desc']));
        foreach ([['sort' => 'held', 'dir' => 'asc'], ['sort' => 'author', 'dir' => 'desc']] as $sorted) {
            foreach ($this->letters(['view' => 'table'] + $sorted) as $letter => $href) {
                $this->assertStringEndsWith($here[$letter], $href);
                parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
                $this->assertEquals(['view' => 'table', 'sort' => 'author', 'dir' => 'asc'], $query);
            }
        }
        // One anchor per author, on the first of their rows, in any order.
        $html = $this->html(['view' => 'table', 'sort' => 'series', 'dir' => 'desc']);
        $this->assertSame(1, substr_count($html, 'id="author-bo-lark"'));
        $this->assertMatchesRegularExpression('/id="author-bo-lark"[^>]*data-series="sea 2"/', $html);
    }

    // --- The grid ------------------------------------------------------------

    public function test_the_cards(): void
    {
        foreach (['Alder', 'Birch', 'Cedar', 'Dogwood', 'Élm'] as $series) {
            $this->book("Of {$series}", $series, 1, 'Ada Wren');
        }
        $this->book('Of Birch, Too', 'Birch', 2, 'Ada Wren, Bo Lark');
        $this->book('Lost', 'Marsh', 1, null);

        $cards = $this->cards();
        $this->assertSame(['author-ada-wren', 'author-bo-lark', 'author-unknown'], array_keys($cards));
        $this->assertSame('Ada Wren 5 series 6 books in the library Alder Birch Cedar +2 more', $this->text(preg_replace('/<div class="series-card-cover">.*?(?=<div class="series-card-body">)/s', '', $cards['author-ada-wren'])));
        $this->assertStringContainsString('href="' . e(route('series.authors', ['author' => 'Ada Wren'])) . '"', $cards['author-ada-wren']);
        $this->assertStringContainsString('href="' . e(route('series.show', ['name' => 'Cedar'])) . '"', $cards['author-ada-wren']);
        $this->assertStringNotContainsString(e(route('series.show', ['name' => 'Dogwood'])), $cards['author-ada-wren']);
        // The find box finds every series of theirs, the ones not shown too.
        $this->assertStringContainsString('data-author="ada wren" data-series="alder birch cedar dogwood elm"', $cards['author-ada-wren']);
        $this->assertStringContainsString('data-names="Dogwood Élm"', $cards['author-ada-wren']);
        // Only the books that are theirs.
        $this->assertStringContainsString('1 series 1 book in the library', $this->text($cards['author-bo-lark']));
        $this->assertStringNotContainsString('more', $this->text($cards['author-bo-lark']));
        $this->assertStringContainsString('Unknown author', $this->text($cards['author-unknown']));
        $this->assertStringNotContainsString('?author=', $cards['author-unknown']);
    }

    public function test_a_card_has_the_cover_of_the_first_series_first_book(): void
    {
        $second = $this->book('Second', 'Alder', 2, 'Ada Wren');
        $first = $this->book('First', 'Alder', 1, 'Ada Wren');
        $other = $this->book('Other', 'Birch', 1, 'Ada Wren');
        foreach (['second' => $second, 'first' => $first, 'other' => $other] as $name => $novel) {
            $this->cover($novel, "public/{$name}.jpg");
        }
        $this->book('No File', 'Cedar', 1, 'Bo Lark');
        \App\Audiobook::create([
            'title' => 'Heard', 'author' => 'Cy Finch', 'series' => 'Dogwood', 'series_index' => 1, 'fingerprint' => sha1('heard'),
            'status' => \App\Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1000, 'size_bytes' => 1, 'added_at' => now(),
        ]);

        $cards = $this->cards();
        $this->assertMatchesRegularExpression('/<img src="[^"]*first\.jpg"[^>]*loading="lazy"/s', $cards['author-ada-wren']);
        $this->assertSame(1, substr_count($cards['author-ada-wren'], '<img'));
        // A book without a cover file has the drawn cover; a series without a book, the brand mark.
        $this->assertStringContainsString('cover-type', $cards['author-bo-lark']);
        $this->assertStringNotContainsString('<img', $cards['author-bo-lark']);
        $this->assertStringContainsString('series-entry-nocover', $cards['author-cy-finch']);
        $this->assertStringNotContainsString('first.jpg', $this->html(['view' => 'table']));
    }

    // --- Statements ----------------------------------------------------------

    public function test_neither_views_statements_grow_with_the_authors(): void
    {
        $fill = function (int $from, int $to) {
            for ($i = $from; $i <= $to; $i++) {
                $this->cover($this->book("Tide {$i}", "Series {$i}", 1, "Author {$i}"), "public/{$i}.jpg");
                $this->book("Ebb {$i}", "Other {$i}", 1, "Author {$i}");
            }
        };
        $measure = function (): array {
            $counts = [];
            foreach (['table', 'grid'] as $view) {
                // The first visit works the series' figures out and stores them.
                $this->html(['view' => $view]);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->html(['view' => $view]);
                $counts[$view] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }

            return $counts;
        };

        $fill(1, 3);
        $few = $measure();
        $fill(4, 30);
        $many = $measure();

        $this->assertCount(30, $this->cards());
        $this->assertSame($few, $many);
        $this->assertSame(2, $many['grid'] - $many['table'], 'the first books, and their covers');
    }
}
