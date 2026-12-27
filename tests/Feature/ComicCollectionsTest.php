<?php

namespace Tests\Feature;

use App\Books\BookLibrary;
use App\Books\CalibrePush;
use App\Books\SeriesCard;
use App\Http\Controllers\NovelController;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Collections in the Comics library: the owner puts comic series together on
 * the edit page (novels.series / series_index, source 'manual'), and they
 * share one card in the grid and one row in the table, opening the
 * library's own view of the collection. Everything about book series
 * (Series by author, the series page, the inference, Calibre) leaves them out.
 */
class ComicCollectionsTest extends TestCase
{
    use RefreshDatabase;

    private const BUFFY = 'Buffy the Vampire Slayer';

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
    }

    private function comic(string $name, ?string $collection = null, ?float $order = null): Novel
    {
        return Novel::create([
            'name' => $name,
            'author' => 'Joss Whedon',
            'medium' => Novel::MEDIUM_COMIC,
            'translator_url' => 'https://comics.test/' . $this->nextId++,
            'group_id' => 0,
            'status' => 1,
            'no_of_chapters' => 3,
            'series' => $collection,
            'series_index' => $order,
            'series_source' => $collection !== null ? 'manual' : null,
        ]);
    }

    private function book(string $name, ?string $series = null, ?float $index = null): Novel
    {
        return Novel::create([
            'name' => $name,
            'author' => 'Ada Wren',
            'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => BookLibrary::urlFor(sha1($name . $this->nextId++)),
            'group_id' => 0,
            'status' => 1,
            'no_of_chapters' => 3,
            'series' => $series,
            'series_index' => $index,
            'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    /** Two Buffy series (their names in the wrong order), one comic alone in its collection, one in none. */
    private function library(): array
    {
        return [
            'nine' => $this->comic('Buffy: Another Season', self::BUFFY, 9),
            'eight' => $this->comic('Buffy: The Long Way Home', self::BUFFY, 8),
            'alone' => $this->comic('Angel', 'Angelverse', 1),
            'none' => $this->comic('Saga'),
        ];
    }

    private function libraryHtml(array $query): string
    {
        return $this->get(route('novels.index', $query))->assertOk()->getContent();
    }

    private function collectionUrl(string $name): string
    {
        return e(route('novels.index', ['medium' => 'comic', 'series' => $name]));
    }

    // ------------------------------------------------------------------
    // Setting it
    // ------------------------------------------------------------------

    public function test_the_owner_sets_and_clears_a_comics_collection(): void
    {
        $comic = $this->comic('Buffy: The Long Way Home');

        $this->get(route('novels.edit', $comic->id))->assertOk()
            ->assertSee('Collection')->assertSee('Order in collection')
            ->assertSee('Comics of one collection share a tile in the Comics library, in this order.')
            ->assertDontSee('Number in series');

        $this->put(route('novels.update', $comic->id), ['name' => $comic->name, 'series' => ' ' . self::BUFFY . ' ', 'series_index' => '8.5'])->assertRedirect();
        $comic->refresh();
        $this->assertSame([self::BUFFY, 8.5, 'manual'], [$comic->series, $comic->series_index, $comic->series_source]);
        $this->get(route('novels.edit', $comic->id))->assertOk()
            ->assertSee('value="' . self::BUFFY . '"', false)->assertSee('value="8.5"', false);

        // Cleared: in no collection, whatever number was left.
        $this->put(route('novels.update', $comic->id), ['name' => $comic->name, 'series' => '', 'series_index' => '8.5'])->assertRedirect();
        $comic->refresh();
        $this->assertSame(['', null, 'manual'], [$comic->series, $comic->series_index, $comic->series_source]);

        // A form saved unchanged marks nothing.
        $other = $this->comic('Saga');
        $this->put(route('novels.update', $other->id), ['name' => 'Saga', 'series' => '', 'series_index' => ''])->assertRedirect();
        $this->assertNull($other->fresh()->series_source);
    }

    public function test_a_books_edit_page_keeps_its_wording_and_other_media_have_no_field(): void
    {
        $this->get(route('novels.edit', $this->book('A Lone Book')->id))->assertOk()
            ->assertSee('Number in series')->assertDontSee('Order in collection');

        $manga = $this->comic('A Manga');
        $manga->forceFill(['medium' => Novel::MEDIUM_MANGA])->save();
        $this->get(route('novels.edit', $manga->id))->assertOk()
            ->assertDontSee('Order in collection')->assertDontSee('name="series"', false);
        $this->put(route('novels.update', $manga->id), ['name' => 'A Manga', 'series' => 'Nope'])->assertRedirect();
        $this->assertNull($manga->fresh()->series);
    }

    // ------------------------------------------------------------------
    // The Comics library
    // ------------------------------------------------------------------

    public function test_a_collection_is_one_card_in_the_comics_grid(): void
    {
        $c = $this->library();

        $html = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'sort' => 'name']);

        $this->assertSame(1, substr_count($html, 'class="lib-tile lib-tile-series"'));
        $this->assertStringContainsString('2 SERIES', $html);
        $this->assertStringContainsString('title="' . self::BUFFY . ' — collection of 2 series"', $html);
        $this->assertStringContainsString('href="' . $this->collectionUrl(self::BUFFY) . '" class="lib-tile-link"', $html);
        $this->assertStringNotContainsString('data-id="' . $c['eight']->id . '"', $html);
        $this->assertStringNotContainsString('BOOKS', $html);
        // Sorted by name, the card goes by the collection's: Angel, Buffy…, Saga.
        $this->assertLessThan(strpos($html, 'title="' . self::BUFFY . '"'), strpos($html, 'title="Angel"'));
        $this->assertLessThan(strpos($html, 'title="Saga"'), strpos($html, 'title="' . self::BUFFY . '"'));

        // A comic alone in its collection is a plain tile, as is one in none.
        $this->assertSame(2, substr_count($html, 'class="lib-tile"'));
        $this->assertStringContainsString('data-id="' . $c['alone']->id . '"', $html);
        $this->assertStringNotContainsString('Angelverse', $html);
    }

    public function test_a_collection_is_one_row_in_the_comics_table(): void
    {
        $c = $this->library();

        $html = $this->libraryHtml(['medium' => 'comic', 'view' => 'table', 'sort' => 'name']);

        // One row in the table and one in the narrow screen's list.
        $this->assertSame(1, substr_count($html, '<tr class="lib-series-row"'));
        $this->assertSame(1, substr_count($html, 'class="novel-row lib-series-row"'));
        $this->assertStringContainsString('<span class="mono-num">2</span> series</span>', $html);
        $this->assertStringContainsString(self::BUFFY . ' · 2 series</div>', $html);
        $this->assertStringContainsString('Joss Whedon · collection</div>', $html);
        $this->assertStringContainsString('0 of 2 series finished', $html);
        $this->assertStringContainsString('href="' . $this->collectionUrl(self::BUFFY) . '" class="novel-name"', $html);
        $this->assertStringNotContainsString('value="' . $c['eight']->id . '"', $html);
        $this->assertStringNotContainsString(route('series.show'), $html);
    }

    public function test_the_collection_view_lists_its_comics_in_order(): void
    {
        $c = $this->library();
        $tenB = $this->comic('Buffy: B Side', self::BUFFY, 10);
        $tenA = $this->comic('Buffy: A Side', self::BUFFY, 10);
        $unnumbered = $this->comic('Buffy: Zeppo', self::BUFFY);
        // SeriesCard::compare(): unnumbered first, then by number, then by name.
        $expected = [$unnumbered->id, $c['eight']->id, $c['nine']->id, $tenA->id, $tenB->id];

        // Whatever the sort: a collection has its own order.
        $html = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'sort' => 'name', 'series' => self::BUFFY]);
        preg_match_all('/<li class="lib-tile" data-id="(\d+)"/', $html, $m);
        $this->assertSame($expected, array_map('intval', $m[1]));
        $this->assertStringContainsString('Collection:</span> ' . self::BUFFY, $html);
        $this->assertMatchesRegularExpression('#<span class="mono-num">5</span> series</span>#', $html);
        $this->assertStringContainsString('All comics', $html);
        $this->assertStringNotContainsString('libSeriesPageLink', $html);
        $this->assertStringNotContainsString('lib-tile-series"', $html);

        $table = $this->libraryHtml(['medium' => 'comic', 'view' => 'table', 'series' => self::BUFFY]);
        preg_match_all('#href="[^"]*/novels/(\d+)" class="novel-name"#', $table, $m);
        $this->assertSame($expected, array_map('intval', $m[1]));
    }

    public function test_a_collections_card_says_how_many_new_issues_its_comics_have(): void
    {
        $c = $this->library();
        $card = new SeriesCard(self::BUFFY, [$c['eight']->id, $c['nine']->id], $c['eight']);
        $reading = [
            $c['eight']->id => ['read' => 3, 'new' => 2, 'total' => 5, 'finished' => false],
            $c['nine']->id => ['read' => 1, 'new' => 1, 'total' => 4, 'finished' => false],
        ];

        $this->assertSame(3, $card->reading($reading)['new']);
        $this->assertSame(4, $card->reading($reading)['read']);

        // A book series' card never has any: a book gets no new chapters.
        $one = $this->book('Iron Sky', 'The Iron Sky Trilogy', 1);
        $two = $this->book('Iron Sea', 'The Iron Sky Trilogy', 2);
        $books = new SeriesCard('The Iron Sky Trilogy', [$one->id, $two->id], $one);
        $this->assertSame(0, $books->reading([$one->id => ['read' => 1, 'new' => 4, 'total' => 3, 'finished' => false]])['new']);
    }

    public function test_a_comic_goes_by_its_short_title_inside_its_collection(): void
    {
        $in = fn(string $name, string $collection = self::BUFFY) => SeriesCard::titleInCollection($name, $collection);

        $this->assertSame('Season 8', $in('Buffy the Vampire Slayer Season 8'));
        $this->assertSame('Season 11', $in('Buffy the Vampire Slayer: Season 11'));
        $this->assertSame('season 9', $in('BUFFY THE VAMPIRE SLAYER season 9'));
        $this->assertSame('#1', $in('Sherlock Holmes (1955) #1', 'Sherlock Holmes (1955)'));
        // A bare year says too little, and another name is left whole.
        $this->assertSame('Buffy the Vampire Slayer (2019)', $in('Buffy the Vampire Slayer (2019)'));
        $this->assertSame('Buffy: The Last Vampire Slayer (2023)', $in('Buffy: The Last Vampire Slayer (2023)'));
        $this->assertSame('Buffy the Vampire Slayers', $in('Buffy the Vampire Slayers'));
        $this->assertSame('Buffy the Vampire Slayer', $in('Buffy the Vampire Slayer'));
        $this->assertSame('Saga', $in('Saga', ''));

        // The collection's view shows it on the tile; the Comics library keeps the whole name.
        $this->comic('Buffy the Vampire Slayer Season 8', self::BUFFY, 1);
        $this->comic('Buffy the Vampire Slayer Season 9', self::BUFFY, 2);
        $view = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'series' => self::BUFFY]);
        $this->assertStringContainsString('title="Buffy the Vampire Slayer Season 8">Season 8</span>', $view);
        $search = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'search' => 'Season 8']);
        $this->assertStringContainsString('title="Buffy the Vampire Slayer Season 8">Buffy the Vampire Slayer Season 8</span>', $search);
    }

    public function test_a_card_stands_where_its_first_listed_comic_would(): void
    {
        $c = $this->library();
        $comics = collect($c);

        // In the order given (last read, say), with its own comics in collection order: the first is the cover.
        $cards = NovelController::seriesCards([$c['none']->id, $c['nine']->id, $c['alone']->id, $c['eight']->id], $comics, 'read');

        $this->assertSame([
            $c['none']->id,
            ['series' => self::BUFFY, 'ids' => [$c['eight']->id, $c['nine']->id]],
            $c['alone']->id,
        ], $cards);
    }

    public function test_a_search_lists_the_comics_themselves(): void
    {
        $c = $this->library();

        // By a comic's title, and by the collection's name.
        $html = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'search' => 'Long Way']);
        $this->assertStringContainsString('data-id="' . $c['eight']->id . '"', $html);
        $this->assertSame(1, substr_count($html, 'class="lib-tile"'));

        $html = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'search' => 'Vampire Slayer']);
        $this->assertSame(2, substr_count($html, 'class="lib-tile"'));
        $this->assertStringNotContainsString('lib-tile-series"', $html);
    }

    public function test_a_comics_page_links_to_its_collection(): void
    {
        $c = $this->library();

        $html = $this->get(route('novels.show', $c['eight']->id))->assertOk()->getContent();
        $this->assertStringContainsString('Part of the collection', $html);
        $this->assertStringContainsString('<a href="' . $this->collectionUrl(self::BUFFY) . '" class="nv-series-link">' . self::BUFFY . '</a>', $html);
        $this->assertStringNotContainsString('nv-series-step', $html);

        $this->get(route('novels.show', $c['none']->id))->assertOk()->assertDontSee('Part of the collection');
    }

    public function test_the_api_gives_a_comics_collection_and_order(): void
    {
        $c = $this->library();

        $novels = collect($this->getJson('/api/v1/novels?medium=comic')->assertOk()->json('novels'))->keyBy('id');

        $this->assertSame(self::BUFFY, $novels[$c['eight']->id]['series']);
        $this->assertEquals(8, $novels[$c['eight']->id]['series_index']);
        $this->assertNull($novels[$c['none']->id]['series']);
        $this->assertNull($novels[$c['none']->id]['series_index']);
    }

    // ------------------------------------------------------------------
    // Book series leave collections out
    // ------------------------------------------------------------------

    public function test_a_collection_is_no_book_series(): void
    {
        $c = $this->library();
        $this->book('A Lone Book');

        $this->get(route('series.authors'))->assertOk()->assertDontSee(self::BUFFY)->assertDontSee('Joss Whedon');
        $this->get(route('series.show', ['name' => self::BUFFY]))->assertNotFound();
        $this->getJson('/api/v1/series?name=' . rawurlencode(self::BUFFY))->assertNotFound();
        $this->assertStringNotContainsString(self::BUFFY, $this->getJson('/api/v1/series/authors')->assertOk()->getContent());

        // The nightly job guesses, clears and names nothing from comics.
        $this->artisan('books:series')->expectsOutputToContain('Inferred: 1 books, 0 assigned, 0 cleared')->assertSuccessful();
        $this->assertSame([self::BUFFY, 8.0, 'manual'], [$c['eight']->fresh()->series, $c['eight']->fresh()->series_index, $c['eight']->fresh()->series_source]);
        $this->assertArrayNotHasKey(\App\BookSeriesInfo::keyOf(self::BUFFY), \App\Books\SeriesCatalogue::libraryNames());
        $this->assertFalse(CalibrePush::applies($c['eight']));
    }

    public function test_a_book_series_and_a_collection_of_one_name_stay_apart(): void
    {
        $c = $this->library();
        $one = $this->book('Slayer', self::BUFFY, 1);
        $two = $this->book('Chosen', self::BUFFY, 2);
        $three = $this->book('Coda', self::BUFFY, 3);

        $books = $this->libraryHtml(['medium' => 'book', 'view' => 'grid', 'sort' => 'name']);
        $this->assertSame(1, substr_count($books, 'class="lib-tile lib-tile-series"'));
        $this->assertStringContainsString('3 BOOKS', $books);
        $this->assertStringContainsString('title="' . self::BUFFY . ' — series of 3 books"', $books);
        $this->assertStringContainsString('href="' . e(route('series.show', ['name' => self::BUFFY])) . '" class="lib-tile-link"', $books);

        $comics = $this->libraryHtml(['medium' => 'comic', 'view' => 'grid', 'sort' => 'name']);
        $this->assertSame(1, substr_count($comics, 'class="lib-tile lib-tile-series"'));
        $this->assertStringContainsString('2 SERIES', $comics);

        $ids = function (string $medium): array {
            preg_match_all('/<li class="lib-tile" data-id="(\d+)"/', $this->libraryHtml(['medium' => $medium, 'view' => 'grid', 'series' => self::BUFFY]), $m);

            return array_map('intval', $m[1]);
        };
        $this->assertSame([$one->id, $two->id, $three->id], $ids('book'));
        $this->assertSame([$c['eight']->id, $c['nine']->id], $ids('comic'));

        // The series page and its API have the books only.
        $this->get(route('series.show', ['name' => self::BUFFY]))->assertOk()->assertSee('Slayer')->assertDontSee('Long Way Home');
        $json = $this->getJson('/api/v1/series?name=' . rawurlencode(self::BUFFY))->assertOk();
        $this->assertSame(3, $json->json('series.in_library'));
        $this->assertStringNotContainsString('Long Way Home', $json->getContent());

        // A book's page counts its books only.
        $this->get(route('novels.show', $one->id))->assertOk()->assertSee('· 3 books');
    }
}
