<?php

namespace Tests\Unit;

use App\Audiobook;
use App\Books\SeriesCatalogue;
use App\Books\SeriesPage;
use App\Books\SeriesWorks;
use App\BookSeriesInfo;
use Tests\TestCase;

/**
 * The pure parts of the book series' metadata: the series key, the shown
 * name, an audiobook's effective series, Hardcover's series reduced to a
 * reading order (against the live answer for "Skyward", saved in
 * tests/fixtures/hardcover/series-skyward.json), which same-named series is
 * the library's, and how the library's works are matched to the entries.
 */
class SeriesCatalogueTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/series-skyward.json')), true)['data']['series'];
    }

    private static function work(string $title, string $author = 'Brandon Sanderson', ?float $index = null, bool $book = true): array
    {
        return ['novel' => $book ? new \App\Novel(['name' => $title]) : null, 'audiobooks' => [], 'titles' => [$title], 'authors' => [$author], 'series_index' => $index];
    }

    public function test_a_series_key_is_lower_case_trimmed_with_whitespace_collapsed(): void
    {
        $this->assertSame('skyward flight', BookSeriesInfo::keyOf('  Skyward   Flight '));
        $this->assertSame(BookSeriesInfo::keyOf('Skyward Flight'), BookSeriesInfo::keyOf("skyward\tflight"));
        $this->assertSame('élan vital', BookSeriesInfo::keyOf('ÉLAN Vital'));
        $this->assertSame('', BookSeriesInfo::keyOf(null));
        $this->assertSame('', BookSeriesInfo::keyOf('   '));
    }

    public function test_the_like_pattern_is_a_wide_net_on_both_databases(): void
    {
        $this->assertSame('%skyward%flight%', SeriesWorks::likePattern('skyward flight'));
        // LIKE's own characters and anything not ASCII: any one character.
        $this->assertSame('%100_%of_it%', SeriesWorks::likePattern('100% of_it'));
        $this->assertSame('%_lan%', SeriesWorks::likePattern('élan'));
    }

    public function test_the_name_shown_is_the_books_most_common_spelling_else_the_audiobooks(): void
    {
        $names = SeriesCatalogue::names(
            ['Skyward Flight' => 2, 'skyward flight' => 1, 'Mistborn' => 1],
            ['SKYWARD FLIGHT' => 9, 'The Stormlight Archive' => 2, 'Stormlight archive' => 1],
        );
        $this->assertSame([
            'skyward flight' => 'Skyward Flight',
            'mistborn' => 'Mistborn',
            'the stormlight archive' => 'The Stormlight Archive',
            'stormlight archive' => 'Stormlight archive',
        ], $names);
        $this->assertSame([], SeriesCatalogue::names(['' => 3, '  ' => 1], []));
    }

    public function test_an_audiobooks_series_is_its_books_else_its_own(): void
    {
        // In its book's series, whatever Audible calls it.
        $this->assertSame(['series' => 'Skyward', 'series_index' => 3.0], Audiobook::seriesOf('Skyward Flight', '2', 'Skyward', 3));
        $this->assertSame(['series' => 'Skyward', 'series_index' => 3.0], Audiobook::seriesOf('', 2, 'Skyward', 3));
        $this->assertSame(['series' => 'Skyward Flight', 'series_index' => 2.0], Audiobook::seriesOf('Skyward Flight', '2', null, null));
        $this->assertSame(['series' => 'Skyward', 'series_index' => null], Audiobook::seriesOf(null, null, ' Skyward ', null));
        // A book's '' is the owner's "no series".
        $this->assertSame(['series' => null, 'series_index' => null], Audiobook::seriesOf(null, 1, '', 1));
        $this->assertSame(['series' => 'Own', 'series_index' => 1.0], Audiobook::seriesOf('Own', 1, '', 4));
    }

    public function test_the_skyward_answer_reduces_to_the_real_reading_order(): void
    {
        $skyward = self::fixture()[0];
        $order = SeriesCatalogue::readingOrder($skyward['book_series'], []);

        $this->assertSame([
            [0.5, 'En Defensa del Elíseo'],
            [1.0, 'Skyward'],
            [2.0, 'Starsight'],
            [2.1, 'Sunreach'],
            [2.2, 'ReDawn'],
            [3.0, 'Cytonic'],
            [3.1, 'Evershore'],
            [3.2, 'Hyperthief'],
            [4.0, 'Defiant'],
        ], array_map(fn(array $e) => [$e['position'], $e['title']], $order));

        $skywardEntry = $order[1];
        $this->assertSame(['Brandon Sanderson'], $skywardEntry['authors']);
        $this->assertSame(2018, $skywardEntry['year']);
        $this->assertSame(427749, $skywardEntry['hardcover_book_id']);
        $this->assertSame('skyward', $skywardEntry['hardcover_slug']);
        $this->assertStringStartsWith('https://', (string) $skywardEntry['cover_url']);
        // No translation, no box set.
        $titles = array_column($order, 'title');
        foreach (['Sterrenvlucht', 'Estelar', 'Skyward 4-Book Boxed Set: Skyward; Starsight; Cytonic; Defiant', 'Skyward #4'] as $gone) {
            $this->assertNotContains($gone, $titles);
        }
    }

    public function test_the_librarys_edition_wins_its_position_and_a_box_set_it_has_stays(): void
    {
        $skyward = self::fixture()[0];
        $library = [
            ['titles' => ['Sterrenvlucht'], 'authors' => ['Brandon Sanderson'], 'series_index' => 1.0],
            ['titles' => ['Skyward Flight: The Collection: Sunreach / ReDawn / Evershore'], 'authors' => ['Brandon Sanderson'], 'series_index' => null],
        ];
        $order = SeriesCatalogue::readingOrder($skyward['book_series'], $library);
        $at = array_column(array_map(fn($e) => ['p' => (string) $e['position'], 't' => $e['title']], $order), 't', 'p');

        $this->assertSame('Sterrenvlucht', $at['1']);
        // The collection (a compilation, at 2.1) is the library's: it takes 2.1 over Sunreach.
        $this->assertSame('Skyward Flight: The Collection: Sunreach / ReDawn / Evershore', $at['2.1']);
    }

    public function test_an_entry_without_a_position_stays_only_when_the_library_has_it(): void
    {
        $bookSeries = [
            ['position' => null, 'book' => ['id' => 1, 'title' => 'Side Story', 'slug' => 'side', 'users_count' => 50, 'contributions' => [['author' => ['name' => 'Ann Leckie']]]]],
            ['position' => 1, 'book' => ['id' => 2, 'title' => 'Main One', 'slug' => 'main', 'users_count' => 5, 'contributions' => [['author' => ['name' => 'Ann Leckie']]]]],
        ];
        $this->assertSame(['Main One'], array_column(SeriesCatalogue::readingOrder($bookSeries, []), 'title'));

        $order = SeriesCatalogue::readingOrder($bookSeries, [['titles' => ['Side Story'], 'authors' => ['Ann Leckie'], 'series_index' => null]]);
        $this->assertSame(['Main One', 'Side Story'], array_column($order, 'title'));
        $this->assertNull($order[1]['position']);
    }

    public function test_the_series_by_the_librarys_author_is_chosen_else_none(): void
    {
        $three = self::fixture();

        $this->assertSame('skyward-brandon-sanderson', SeriesCatalogue::chooseSeries($three, ['Brandon Sanderson'])['slug']);
        $this->assertSame('skyward-brandon-sanderson', SeriesCatalogue::chooseSeries($three, ['Sanderson, Brandon'])['slug']);
        // "Joe     Henderson" on Hardcover.
        $this->assertSame('skyward', SeriesCatalogue::chooseSeries($three, ['Joe Henderson'])['slug']);
        $this->assertNull(SeriesCatalogue::chooseSeries($three, ['Stephen King']));
        // No author in the library: only a name no other series shares.
        $this->assertNull(SeriesCatalogue::chooseSeries($three, ['Unknown']));
        $this->assertSame('skyward-jeremy-dale', SeriesCatalogue::chooseSeries([$three[2]], [])['slug']);
    }

    public function test_the_catalogue_fields_of_a_series(): void
    {
        $values = SeriesCatalogue::seriesValues(array_merge(self::fixture()[1], ['description' => '<p>A comic.</p><p>Dragonflies.</p>']), []);

        $this->assertSame('Joe Henderson', $values['author']);
        $this->assertSame("A comic.\n\nDragonflies.", $values['description']);
        $this->assertSame(11, $values['books_count']);
        $this->assertNull($values['completed']);
        $this->assertSame(98550, $values['hardcover_id']);
        $this->assertSame('skyward', $values['hardcover_slug']);
    }

    public function test_works_are_matched_by_title_and_author_then_by_position(): void
    {
        $catalogue = [
            ['position' => 1.0, 'title' => 'Skyward', 'authors' => ['Brandon Sanderson']],
            ['position' => 2.0, 'title' => 'Starsight', 'authors' => ['Brandon Sanderson', 'Lee Garbett']],
            ['position' => 3.0, 'title' => 'Cytonic', 'authors' => ['Brandon Sanderson']],
            ['position' => 4.0, 'title' => 'Defiant', 'authors' => ['Brandon Sanderson']],
        ];
        $units = [
            self::work('Skyward'),
            self::work('Starsight (Skyward Book 2)'),
            self::work('Starsight', 'Brandon Sanderson', null, false),   // its audiobook, standalone
            self::work('Skyward Book Three', 'Brandon Sanderson', 3.0),  // no title match: its number
            self::work('Skyward', 'Somebody Else', 4.0),                 // another author: not "Skyward"
            self::work('Skyward'),                                       // a second copy: listed on its own
        ];
        [$assigned, $left] = SeriesPage::assign($catalogue, $units);

        $this->assertSame([0], $assigned[0]);
        $this->assertSame([1, 2], $assigned[1]);
        $this->assertSame([3], $assigned[2]);
        // Defiant: the other author's "Skyward" sits at 4, but someone else's book is never Defiant.
        $this->assertArrayNotHasKey(3, $assigned);
        $this->assertSame([4, 5], $left);

        // An author the entry does not name at all (unknown) does not contradict it.
        [$assigned] = SeriesPage::assign($catalogue, [self::work('Book Four', 'Unknown', 4.0)]);
        $this->assertSame([0], $assigned[3]);
    }

    public function test_which_works_join_a_series(): void
    {
        $entries = SeriesCatalogue::readingOrder(self::fixture()[0]['book_series'], []);
        $book = fn(int $id, string $title, ?string $series = null, ?string $source = null, ?string $author = 'Brandon Sanderson, Janci Patterson') =>
            ['id' => $id, 'titles' => [$title], 'author' => $author, 'series' => $series, 'series_source' => $source];

        $decided = SeriesCatalogue::adoptions($entries, [
            $book(1, 'Sunreach'),                                   // no series: joins at 2.1
            $book(2, 'ReDawn', 'Skyward Flight', 'hardcover'),      // a weaker source: joins at 2.2
            $book(3, 'Evershore', 'Evershore', 'title'),            // the title's series: joins at 3.1
            $book(4, 'Cytonic', 'Skyward Saga', 'calibre'),         // Calibre's: never
            $book(5, 'Hyperthief', '', 'manual'),                   // the owner's "no series": never
            $book(6, 'Defiant', null, null, 'Stephen King'),        // another author: not Defiant
            $book(7, 'Defiant', null, null, null),                  // no author known: not
            $book(8, 'Sterrenvlucht'),                              // a translation dropped by the reduction
            $book(9, 'Skyward (Unabridged)', null, 'inferred', 'Brandon Sanderson'),
        ], [
            ['id' => 10, 'titles' => ['Starsight'], 'author' => 'Brandon Sanderson', 'book_id' => null, 'book_series' => null],   // no book: joins
            ['id' => 11, 'titles' => ['Sunreach'], 'author' => 'Brandon Sanderson', 'book_id' => 1, 'book_series' => null],       // its book joins: nothing of its own
            ['id' => 12, 'titles' => ['Cytonic'], 'author' => 'Brandon Sanderson', 'book_id' => 4, 'book_series' => 'Skyward Saga'], // its book has a series: never
            ['id' => 13, 'titles' => ['Hyperthief'], 'author' => 'Brandon Sanderson', 'book_id' => 5, 'book_series' => ''],     // its book stays without: joins
            ['id' => 14, 'titles' => ['Mistborn'], 'author' => 'Brandon Sanderson', 'book_id' => null, 'book_series' => null],  // not an entry
        ]);

        $this->assertSame([1 => 2.1, 2 => 2.2, 3 => 3.1, 9 => 1.0], $decided['books']);
        $this->assertSame([10 => 2.0, 13 => 3.2], $decided['audiobooks']);
    }
}
