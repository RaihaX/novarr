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

        // "En Defensa del Elíseo" (0.5, the prequel in Spanish, 3 readers) is hardly read: not listed.
        $this->assertSame([
            [1.0, 'Skyward'],
            [2.0, 'Starsight'],
            [2.1, 'Sunreach'],
            [2.2, 'ReDawn'],
            [3.0, 'Cytonic'],
            [3.1, 'Evershore'],
            [3.2, 'Hyperthief'],
            [4.0, 'Defiant'],
        ], array_map(fn(array $e) => [$e['position'], $e['title']], $order));

        $skywardEntry = $order[0];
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

    public function test_among_same_named_series_the_one_most_of_the_librarys_works_are_by_is_chosen(): void
    {
        // Hardcover's order: most books first.
        $larson = ['id' => 3012, 'name' => 'Star Force', 'author' => ['name' => 'B.V. Larson'], 'book_series' => []];
        $jyr = ['id' => 242019, 'name' => 'Star Force', 'author' => ['name' => 'Aer-ki Jyr'], 'book_series' => []];
        $library = [...array_fill(0, 84, 'Aer-Ki Jyr'), 'B. V. Larson, David Vandyke'];

        // One stray book of Larson's among 84 of Aer-Ki Jyr's does not decide for them.
        $this->assertSame(242019, SeriesCatalogue::chooseSeries([$larson, $jyr], $library)['id']);
        $this->assertSame(242019, SeriesCatalogue::chooseSeries([$jyr, $larson], $library)['id']);
        // Each alone, by its own author only: never by the name.
        $this->assertSame(3012, SeriesCatalogue::chooseSeries([$larson, $jyr], ['B. V. Larson, David Vandyke'])['id']);
        $this->assertNull(SeriesCatalogue::chooseSeries([$larson], ['Aer-Ki Jyr', 'Aer-Ki Jyr']));
        // As many works by each: the first, which has the most books.
        $this->assertSame(3012, SeriesCatalogue::chooseSeries([$larson, $jyr], ['Aer-Ki Jyr', 'B.V. Larson'])['id']);
        // A series without an author of its own is by its books' authors.
        $shared = ['id' => 7, 'name' => 'Dune', 'author' => null, 'book_series' => [
            ['book' => ['id' => 1, 'title' => 'Dune', 'contributions' => [['author' => ['name' => 'Frank Herbert']]]]],
            ['book' => ['id' => 2, 'title' => 'House Atreides', 'contributions' => [['author' => ['name' => 'Brian Herbert']], ['author' => ['name' => 'Kevin J. Anderson']]]]],
        ]];
        $this->assertSame(7, SeriesCatalogue::chooseSeries([$shared], ['Kevin J. Anderson; Brian Herbert'])['id']);
        $this->assertNull(SeriesCatalogue::chooseSeries([$shared], ['Aer-Ki Jyr']));

        $units = [self::work('Inception', 'Aer-Ki Jyr'), ['authors' => ['B. V. Larson', 'David Vandyke']], ['authors' => []]];
        $this->assertSame(['Aer-Ki Jyr', 'B. V. Larson', 'David Vandyke'], SeriesCatalogue::authorsOf($units));
    }

    public function test_a_row_holds_another_authors_series_only_when_no_work_of_the_library_is_by_its_author(): void
    {
        $row = fn(array $values = []) => (new BookSeriesInfo())->forceFill($values + ['name' => 'Star Force', 'author' => 'B.V. Larson', 'source' => 'hardcover', 'hardcover_id' => 3012]);

        $this->assertTrue(SeriesCatalogue::isForeign($row(), ['Aer-Ki Jyr', 'Aer-Ki Jyr']));
        // One work by the author is enough: a series several authors wrote stays (Dune, Jason Bourne).
        $this->assertFalse(SeriesCatalogue::isForeign($row(), ['Aer-Ki Jyr', 'B. V. Larson, David Vandyke']));
        // Spellings of one person: initials, case, accents, the surname first.
        $this->assertFalse(SeriesCatalogue::isForeign($row(), ['Larson, B. V.']));
        $this->assertFalse(SeriesCatalogue::isForeign($row(['author' => 'Aer-ki Jyr']), ['Aer-Ki Jyr']));
        $this->assertFalse(SeriesCatalogue::isForeign($row(['author' => 'Fujino Omori']), ['Fujino Ōmori']));
        // Never a guess: a side that names nobody, a row without a catalogue series, the owner's own series.
        $this->assertFalse(SeriesCatalogue::isForeign($row(), []));
        $this->assertFalse(SeriesCatalogue::isForeign($row(), ['Unknown', '']));
        $this->assertFalse(SeriesCatalogue::isForeign($row(['author' => null]), ['Aer-Ki Jyr']));
        $this->assertFalse(SeriesCatalogue::isForeign($row(['hardcover_id' => null]), ['Aer-Ki Jyr']));
        $this->assertFalse(SeriesCatalogue::isForeign($row(['source' => 'manual']), ['Aer-Ki Jyr']));

        // Let go, the row keeps the owner's description and book list.
        $this->assertSame(['author', 'completed', 'hardcover_id', 'hardcover_slug', 'description', 'entries', 'books_count', 'source'], array_keys(SeriesCatalogue::unlinkedValues($row())));
        $this->assertSame(['author', 'completed', 'hardcover_id', 'hardcover_slug', 'source'],
            array_keys(SeriesCatalogue::unlinkedValues($row(['description_edited_at' => now(), 'entries_edited_at' => now()]))));
        $this->assertSame(['author', 'completed', 'hardcover_id', 'hardcover_slug', 'description', 'entries', 'books_count'], array_keys(SeriesCatalogue::unlinkedValues($row(['source' => 'manual']))));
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

    /** Hardcover's list of Asimov's Foundation held two entries: a Russian and a Turkish edition. */
    public function test_a_row_matched_by_number_only_shows_the_librarys_title(): void
    {
        $catalogue = [
            ['position' => 2, 'title' => 'Основание и Империя', 'authors' => ['Isaac Asimov', 'А. Ганько'], 'year' => 1952],
            ['position' => 4, 'title' => 'Galaksi Çöküyor', 'authors' => ['Isaac Asimov', 'Gönül Suveren'], 'year' => 1982],
            ['position' => 8, 'title' => 'Bir Kitap', 'authors' => ['Isaac Asimov']],
        ];
        $units = [
            self::work('Foundation', 'Isaac Asimov', 1.0),
            self::work('Foundation and Empire', 'Isaac Asimov', 2.0),
            self::work('Second Foundation', 'Isaac Asimov', 3.0),
            self::work("Foundation's Edge", 'Isaac Asimov', 4.0),
        ];
        $this->assertSame([0, 1], SeriesPage::assign($catalogue, $units)[3]);

        $entries = SeriesPage::entries($catalogue, $units, 'Foundation (Publication Order)');
        // A book the library lacks keeps the catalogue's title: there is no other.
        $this->assertSame(
            ['Foundation', 'Foundation and Empire', 'Second Foundation', "Foundation's Edge", 'Bir Kitap'],
            array_column($entries, 'title'),
        );
        $this->assertSame([null, 1952, null, 1982, null], array_column($entries, 'year'));

        // The owner's own list keeps the titles they gave.
        $this->assertSame('Galaksi Çöküyor', SeriesPage::entries($catalogue, $units, null, true, true)[3]['title']);
    }

    public function test_a_row_matched_by_number_only_shows_its_audiobooks_title_without_a_book(): void
    {
        $audiobook = new \App\Audiobook(['title' => 'The Desert Spear']);
        $audiobook->id = 7;
        $unit = ['novel' => null, 'audiobooks' => [$audiobook], 'titles' => ['The Desert Spear'], 'authors' => ['Peter V. Brett'], 'series_index' => 2.0];
        $catalogue = [['position' => 2, 'title' => 'Копье пустыни', 'authors' => ['Peter V. Brett']]];

        $this->assertSame(['The Desert Spear'], array_column(SeriesPage::entries($catalogue, [$unit], null, false), 'title'));
    }

    public function test_a_row_matched_by_title_keeps_the_catalogues_title(): void
    {
        $catalogue = [['position' => 2, 'title' => 'Starsight', 'authors' => ['Brandon Sanderson']]];
        $units = [self::work('Starsight (Skyward Book 2)', 'Brandon Sanderson', 2.0)];

        $this->assertSame([], SeriesPage::assign($catalogue, $units)[3]);
        $this->assertSame(['Starsight'], array_column(SeriesPage::entries($catalogue, $units), 'title'));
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

    public function test_among_same_titles_the_numbers_in_them_then_the_position_decide(): void
    {
        // BookLookup takes "Mak'to'ran (3)" and "Mak'to'ran 4" for the same title.
        $catalogue = [];
        foreach (range(1, 5) as $n) {
            $catalogue[] = ['position' => (float) (26 + $n), 'title' => "Star Force: Mak'to'ran {$n}", 'authors' => ['Aer-ki Jyr']];
        }
        $units = [
            self::work("Star Force: Mak'to'ran (1)", 'Aer-ki Jyr', 27.0),
            self::work("Star Force: Mak'to'ran (2)", 'Aer-ki Jyr', 28.0),
            self::work("Star Force: Mak'to'ran (3)", 'Aer-ki Jyr', 30.0),
            self::work("Star Force: Mak'to'ran (4)", 'Aer-ki Jyr', 31.0),
        ];
        [$assigned, $left] = SeriesPage::assign($catalogue, $units);
        // The numbers in the titles win over the numbers in the series (27, 28, 29, 30); 31 is missing.
        $this->assertSame([0 => [0], 1 => [1], 2 => [2], 3 => [3]], $assigned);
        $this->assertSame([], $left);
        $entries = SeriesPage::entries($catalogue, $units);
        $this->assertSame([false, false, false, false, true], array_map(fn(array $e) => $e['novel'] === null, $entries));
        $this->assertSame("Star Force: Mak'to'ran 5", $entries[4]['title']);

        // Numbers that differ ([1, 4] is not [1]): the work's own position decides.
        $catalogue = [];
        foreach (range(1, 3) as $n) {
            $catalogue[] = ['position' => (float) $n, 'title' => "Origin Series {$n}", 'authors' => ['Aer-ki Jyr']];
        }
        [$assigned, $left] = SeriesPage::assign($catalogue, [
            self::work('Origin Series Box Set (1-4)', 'Aer-ki Jyr', 1.0),
            self::work('Origin Series Box Set (5-8)', 'Aer-ki Jyr', 2.0),
            self::work('Origin Series Box Set (9-12)', 'Aer-ki Jyr', 3.0),
        ]);
        $this->assertSame([0 => [0], 1 => [1], 2 => [2]], $assigned);
        $this->assertSame([], $left);
    }

    /**
     * A series whose every title starts the same ("Star Force: …") is one
     * title to BookLookup (it compares titles without their subtitle):
     * the whole titles decide, so a volume is not taken for another
     * sub-series' book with the same number in its title.
     */
    public function test_a_shared_series_prefix_does_not_send_a_volume_to_another_sub_series(): void
    {
        $catalogue = [];
        foreach (range(1, 3) as $n) {
            $catalogue[] = ['position' => (float) $n, 'title' => "Star Force: Origin Series {$n}", 'authors' => ['Aer-ki Jyr']];
        }
        $catalogue[] = ['position' => 26.0, 'title' => 'Star Force: Earth Evacuation', 'authors' => ['Aer-ki Jyr']];
        foreach (range(1, 5) as $n) {
            $catalogue[] = ['position' => (float) (26 + $n), 'title' => "Star Force: Mak'to'ran {$n}", 'authors' => ['Aer-ki Jyr']];
        }
        $catalogue[] = ['position' => 49.0, 'title' => 'Star Force: Instinct', 'authors' => ['Aer-ki Jyr']];
        $units = [
            self::work('Star Force: Origin Series Box Set (1-4)', 'Aer-Ki Jyr', 1.0),
            self::work('Star Force: Origin Series Box Set (5-8)', 'Aer-Ki Jyr', 2.0),
            self::work('Star Force: Origin Series Box Set (9-12)', 'Aer-Ki Jyr', 3.0),
            self::work("Star Force: Mak'to'ran (1)", 'Aer-Ki Jyr', 27.0),
            self::work("Star Force: Mak'to'ran (2)", 'Aer-Ki Jyr', 28.0),
            self::work("Star Force: Mak'to'ran (3)", 'Aer-Ki Jyr', 30.0),
            self::work("Star Force: Mak'to'ran (4)", 'Aer-Ki Jyr', 31.0),
            self::work('Star Force: Instinct', 'Aer-Ki Jyr', 49.0),
        ];
        $entries = SeriesPage::entries($catalogue, $units);
        $held = [];
        foreach ($entries as $e) {
            $held[$e['title']] = $e['novel']?->name;
        }
        $this->assertSame([
            'Star Force: Origin Series 1' => 'Star Force: Origin Series Box Set (1-4)',
            'Star Force: Origin Series 2' => 'Star Force: Origin Series Box Set (5-8)',
            'Star Force: Origin Series 3' => 'Star Force: Origin Series Box Set (9-12)',
            'Star Force: Earth Evacuation' => null,
            "Star Force: Mak'to'ran 1" => "Star Force: Mak'to'ran (1)",
            "Star Force: Mak'to'ran 2" => "Star Force: Mak'to'ran (2)",
            "Star Force: Mak'to'ran 3" => "Star Force: Mak'to'ran (3)",
            "Star Force: Mak'to'ran 4" => "Star Force: Mak'to'ran (4)",
            "Star Force: Mak'to'ran 5" => null,
            'Star Force: Instinct' => 'Star Force: Instinct',
        ], $held);
        $this->assertSame('star force mak to ran 3', SeriesPage::titleWords("Star Force: Mak'to'ran (3)"));
    }

    public function test_the_very_same_title_still_wins_over_the_position(): void
    {
        $catalogue = [
            ['position' => 1.0, 'title' => 'Skyward', 'authors' => ['Brandon Sanderson']],
            ['position' => 2.0, 'title' => 'Skyward 2', 'authors' => ['Brandon Sanderson']],
        ];
        [$assigned] = SeriesPage::assign($catalogue, [self::work('Skyward', 'Brandon Sanderson', 2.0)]);
        $this->assertSame([0 => [0]], $assigned);
        $this->assertSame([3, 29], SeriesPage::titleNumbers("Mak'to'ran 3 (SF29)"));
        $this->assertSame([1, 4], SeriesPage::titleNumbers('Box Set (1-4)'));
        $this->assertSame([], SeriesPage::titleNumbers('Skyward'));
    }
}
