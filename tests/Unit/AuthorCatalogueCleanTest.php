<?php

namespace Tests\Unit;

use App\Books\AuthorCatalogue;
use App\Books\SeriesCatalogue;
use Tests\TestCase;

/**
 * An author's series from Hardcover's raw ones (AuthorCatalogue::clean()),
 * rule by rule, on small series in Hardcover's shape (as in
 * tests/fixtures/hardcover/series-skyward.json).
 */
class AuthorCatalogueCleanTest extends TestCase
{
    /** One book_series row. */
    private static function row(int $id, string $title, ?float $position, array $book = []): array
    {
        return ['position' => $position, 'details' => (string) $position, 'featured' => true, 'book' => $book + [
            'id' => $id, 'title' => $title, 'slug' => 'book-' . $id, 'release_year' => 2010, 'users_count' => 100, 'compilation' => false,
            'canonical_id' => null, 'image' => null, 'contributions' => [['contribution' => null, 'author' => ['name' => 'Ada Wren']]],
        ]];
    }

    private static function series(int $id, string $name, array $rows, array $more = []): array
    {
        return $more + [
            'id' => $id, 'name' => $name, 'slug' => 'series-' . $id, 'description' => null, 'books_count' => count($rows),
            'primary_books_count' => count($rows), 'is_completed' => false, 'author' => ['name' => 'Ada Wren'], 'book_series' => $rows,
        ];
    }

    /** Rows of books $from … $to, each its own title and position. */
    private static function books(int $from, int $to, array $book = []): array
    {
        $words = ['Amber', 'Birch', 'Cedar', 'Dune', 'Ember', 'Fjord', 'Grove', 'Heath', 'Islet', 'Juniper', 'Kelp', 'Lagoon'];

        return array_map(fn(int $i) => self::row($i, $words[$i - 1] . ' Rising', $i - $from + 1, $book), range($from, $to));
    }

    private static function unit(string $title): array
    {
        return ['titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null];
    }

    /** @return list<int> the kept series' ids, in order */
    private static function ids(array $series, array $units = [], array $linked = []): array
    {
        return array_column(AuthorCatalogue::clean($series, $units, $linked), 'hardcover_id');
    }

    public function test_a_kept_series_has_the_stored_shape(): void
    {
        $raw = self::series(5, 'The  Long Sky', self::books(1, 2), ['description' => 'About <b>sky</b>.', 'is_completed' => true]);

        $this->assertSame([[
            'hardcover_id' => 5, 'name' => 'The Long Sky', 'slug' => 'series-5', 'author' => 'Ada Wren', 'description' => 'About sky.',
            'books_count' => 2, 'completed' => true, 'readers' => 100, 'minor' => false,
            'entries' => SeriesCatalogue::seriesValues($raw, [])['entries'],
        ]], AuthorCatalogue::clean([$raw], []));
        $this->assertSame([], AuthorCatalogue::clean([], []));
    }

    public function test_a_series_without_an_id_a_name_or_entries_is_dropped(): void
    {
        $this->assertSame([4], self::ids([
            self::series(1, ' ', self::books(1, 2)),
            self::series(0, 'No id', self::books(1, 2)),
            self::series(2, 'Empty', []),
            self::series(3, 'Only a box set', [self::row(9, 'The Box', 1, ['compilation' => true])]),
            self::series(4, 'Real', self::books(1, 2)),
        ]));
    }

    public function test_a_series_of_translations_or_editions_only_is_dropped_unless_the_library_has_one(): void
    {
        $translator = ['contributions' => [['contribution' => null, 'author' => ['name' => 'Ada Wren']], ['contribution' => 'Translator', 'author' => ['name' => 'Bo Finch']]]];
        $translated = self::series(1, 'Der lange Himmel', self::books(1, 2, $translator));
        $editions = self::series(2, 'Long Sky [Dramatized]', [self::row(3, 'Cedar Rising', 1, ['canonical_id' => 70]), self::row(4, 'Dune Rising', 2, ['canonical_id' => 71])]);
        $mixed = self::series(3, 'Mixed', [self::row(5, 'Ember Rising', 1, ['canonical_id' => 72]), self::row(6, 'Fjord Rising', 2)]);
        $both = self::series(4, 'An edition and a translation', [self::row(7, 'Grove Rising', 1, ['canonical_id' => 73]), self::row(8, 'Heath Rising', 2, $translator)]);

        $this->assertSame([3], self::ids([$translated, $editions, $mixed, $both]));
        $this->assertSame([2, 3], self::ids([$translated, $editions, $mixed, $both], [self::unit('Dune Rising')]));
        $this->assertSame([1, 3], self::ids([$translated, $editions, $mixed, $both], [self::unit('Amber Rising')]));
    }

    public function test_the_librarys_works_are_the_hardcover_authors_under_whatever_name(): void
    {
        // The library knows the author by a pen name Hardcover's books do not carry.
        $translator = ['contributions' => [['contribution' => null, 'author' => ['name' => 'Ada Wren']], ['contribution' => 'Translator', 'author' => ['name' => 'Bo Finch']]]];
        $translated = self::series(1, 'Der lange Himmel', self::books(1, 2, $translator));
        $units = [['titles' => ['Amber Rising'], 'authors' => ['Zed Quill'], 'series_index' => null]];

        $this->assertSame([], self::ids([$translated], $units), 'by the names alone it is nobody the library has');
        $this->assertSame([1], self::ids([$translated], AuthorCatalogue::unitsUnder($units, 'Ada Wren')));

        // Each work that names an author names the Hardcover one too, once; a work that names nobody stays so.
        $this->assertSame([['authors' => ['Zed Quill', 'Ada Wren']], ['authors' => ['Ada Wren']], ['authors' => []]],
            AuthorCatalogue::unitsUnder([['authors' => ['Zed Quill']], ['authors' => ['Ada Wren']], ['authors' => []]], ' Ada Wren '));
        $this->assertSame($units, AuthorCatalogue::unitsUnder($units, null));
        $this->assertSame($units, AuthorCatalogue::unitsUnder($units, ' '));
    }

    public function test_a_hardcover_book_is_the_authors_by_the_records_name(): void
    {
        $this->assertTrue(AuthorCatalogue::isUnder(['Cixin Liu'], 'Cixin Liu'));
        $this->assertTrue(AuthorCatalogue::isUnder(['Bo Finch', 'Christopher G. Nuttall'], 'Christopher Nuttall'));
        // A translator of the same surname is somebody else, and so is anybody when the record has no name.
        $this->assertFalse(AuthorCatalogue::isUnder(['Ken Liu'], 'Cixin Liu'));
        $this->assertFalse(AuthorCatalogue::isUnder(['Baoshu'], 'Cixin Liu'));
        $this->assertFalse(AuthorCatalogue::isUnder([], 'Cixin Liu'));
        $this->assertFalse(AuthorCatalogue::isUnder(['Cixin Liu'], null));
        $this->assertFalse(AuthorCatalogue::isUnder(['Various'], 'Various'));
    }

    public function test_of_two_near_duplicates_the_linked_one_is_kept_else_the_bigger(): void
    {
        $small = self::series(1, 'Long Sky', self::books(1, 4), []);
        $big = self::series(2, 'The Long Sky Saga', self::books(1, 5));

        $this->assertSame([2], self::ids([$small, $big]));
        $this->assertSame([1], self::ids([$small, $big], [], [1, 999]));
    }

    public function test_equal_duplicates_go_by_readers_then_the_lower_id(): void
    {
        $one = self::series(1, 'Long Sky', self::books(1, 3));
        $two = self::series(2, 'Sky, Long', self::books(1, 3));
        $read = self::series(3, 'Long Sky Books', self::books(1, 3, ['users_count' => 900]));

        $this->assertSame([1], self::ids([$two, $one]));
        $this->assertSame([3], self::ids([$one, $two, $read]));
    }

    public function test_duplicates_are_seen_by_their_canonical_books_or_by_their_titles(): void
    {
        $original = self::series(1, 'Long Sky', self::books(1, 3));
        // Other records of the same books, retitled; one of its own keeps it from being an edition series.
        $copy = self::series(2, 'Long Sky Trilogy', [
            self::row(31, 'Umber', 1, ['canonical_id' => 1]), self::row(32, 'Vale', 2, ['canonical_id' => 2]), self::row(3, 'Wold', 3),
        ]);
        // The same titles on unrelated records.
        $titles = self::series(3, 'Sky', [self::row(41, 'Amber rising!', 1), self::row(42, 'Birch Rising', 2), self::row(43, 'Cedar Rising', 3)]);

        $this->assertSame([1], self::ids([$original, $copy]));
        $this->assertSame([1], self::ids([$original, $titles]));
    }

    public function test_a_big_series_that_contains_a_small_one_keeps_both(): void
    {
        $this->assertEqualsCanonicalizing([1, 2], self::ids([
            self::series(1, 'Sky Universe', self::books(1, 9)),
            self::series(2, 'Long Sky', self::books(1, 3)),
        ]));
    }

    public function test_the_same_name_with_a_work_in_common_is_one_series(): void
    {
        $long = self::series(1, 'Long Sky', self::books(1, 6));
        $short = self::series(2, 'long  sky', self::books(6, 7));

        $this->assertSame([1], self::ids([$long, $short]));
    }

    public function test_records_of_one_name_without_a_work_in_common_share_a_card(): void
    {
        // Hardcover keeps "Liu Cixin Graphic Novels" as two records, of six books and of one: one series to a reader.
        $long = self::series(1, 'Long Sky', self::books(1, 6), ['description' => 'The long one.']);
        $other = self::series(3, 'long  sky', [self::row(10, 'Juniper Rising', 2, ['users_count' => 900]), self::row(11, 'Kelp Rising', 9)]);
        $apart = self::series(4, 'Long Sky Stories', self::books(12, 12));

        $kept = AuthorCatalogue::clean([$other, $apart, $long], []);
        $this->assertEqualsCanonicalizing([1, 4], array_column($kept, 'hardcover_id'));
        $one = array_values(array_filter($kept, fn(array $s) => $s['hardcover_id'] === 1))[0];
        // The bigger record's card, with the other's books in their places after its own.
        $this->assertSame(['name' => 'Long Sky', 'slug' => 'series-1', 'description' => 'The long one.', 'books_count' => 8, 'readers' => 900],
            array_intersect_key($one, ['name' => 1, 'slug' => 1, 'description' => 1, 'books_count' => 1, 'readers' => 1]));
        $this->assertSame(
            ['Amber Rising', 'Birch Rising', 'Juniper Rising', 'Cedar Rising', 'Dune Rising', 'Ember Rising', 'Fjord Rising', 'Kelp Rising'],
            array_column($one['entries'], 'title'),
        );
        $this->assertSame([1.0, 2.0, 2.0, 3.0, 4.0, 5.0, 6.0, 9.0], array_map('floatval', array_column($one['entries'], 'position')));
    }

    public function test_a_hardly_read_series_is_minor_and_last_the_others_by_readers_then_name(): void
    {
        $by = fn(int $id, string $name, int $from, int $readers) => self::series($id, $name, self::books($from, $from + 1, ['users_count' => $readers]));
        $kept = AuthorCatalogue::clean([
            $by(1, 'Minor', 1, 39), $by(2, 'Zephyr', 3, 40), $by(3, 'Aster', 5, 40), $by(4, 'Famous', 7, 4000), $by(5, 'Barely', 9, 0),
        ], []);

        // 40 readers × 100 is not less than 4,000; 39 × 100 is.
        $this->assertSame([4, 3, 2, 1, 5], array_column($kept, 'hardcover_id'));
        $this->assertSame([false, false, false, true, true], array_column($kept, 'minor'));
        $this->assertSame([4000, 40, 40, 39, 0], array_column($kept, 'readers'));
    }

    public function test_nobodys_readers_make_nothing_minor(): void
    {
        $this->assertFalse(AuthorCatalogue::clean([self::series(1, 'New', self::books(1, 2, ['users_count' => 0]))], [])[0]['minor']);
    }

    // --- Hardcover's real answers (run on 2026-12-24, rows trimmed, nothing else changed) ---

    /** @return list<array> the `series` of a saved answer to AuthorCatalogue::QUERY_SERIES */
    private static function answer(string $file): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/' . $file)), true)['data']['series'];
    }

    public function test_aer_ki_jyrs_real_series_are_kept_with_tidy_titles(): void
    {
        $kept = array_column(AuthorCatalogue::clean(self::answer('author-series-aer-ki-jyr.json'), []), null, 'name');

        // Hardcover keeps the Origin novellas as three series, each with a part of them: none is another's copy.
        $names = array_keys($kept);
        sort($names);
        $this->assertSame([
            'Star Force', 'Star Force: Phase 1 - The Origin Series', 'Star Force: Phase 1, The Origin Series', 'Star Force: Phase 2',
            'Star Force: Phase 3, Gauntlet Wars', 'Starship Fleet Commander', 'Wayward Trilogy',
        ], $names);
        $this->assertSame(['Wayward Trilogy'], array_keys(array_filter(array_column($kept, 'minor', 'name'))));

        // "Star Force: Earth Evacuation:" and "Star Force: Uriti Tamer: (SF53)", as Hardcover has them.
        $titles = array_column($kept['Star Force: Phase 2']['entries'], 'title', 'position');
        $this->assertSame('Star Force: Earth Evacuation', $titles[1]);
        $this->assertSame('Star Force: Uriti Tamer (SF53)', $titles[28]);
        $this->assertSame("Star Force: Mak'to'ran", $titles[3]);
        $this->assertSame("Star Force: Mak'to'ran", $titles[6]);
        foreach ($kept as $series) {
            foreach ($series['entries'] as $entry) {
                $this->assertDoesNotMatchRegularExpression('/:\s*$|:\s*\(/', $entry['title']);
            }
        }
        // One entry per place though Hardcover has two records of "The Admiral" and of "Ice Queen".
        $positions = array_column($kept['Star Force: Phase 2']['entries'], 'position');
        $this->assertSame($positions, array_values(array_unique($positions)));

        // Without the library, no box set is listed (SeriesCatalogue's rule); the singles are.
        $origin = $kept['Star Force: Phase 1 - The Origin Series']['entries'];
        $this->assertSame([], array_filter(array_column($origin, 'compilation')));
        $this->assertContains('Star Force: Trailblazer', array_column($origin, 'title'));
    }

    public function test_a_box_set_the_library_may_have_is_stored_as_one(): void
    {
        // SeriesWorks::sameWork() is lenient about what follows a colon, so the sets are kept for AuthorPage to judge strictly.
        $units = [['titles' => ['Star Force: Origin Series Box Set (1-4)'], 'authors' => ['Aer-Ki Jyr'], 'series_index' => 1.0]];
        $kept = array_column(AuthorCatalogue::clean(self::answer('author-series-aer-ki-jyr.json'), $units), null, 'name');

        $entries = $kept['Star Force: Phase 1 - The Origin Series']['entries'];
        $sets = array_column(array_filter($entries, fn(array $e) => !empty($e['compilation'])), 'title');
        $this->assertContains('Star Force: Origin Series 1-4', $sets);
        $this->assertContains('Star Force: Origin Series 41-44', $sets);
        foreach ($entries as $entry) {
            $this->assertSame(str_contains($entry['title'], 'Origin Series') || str_contains($entry['title'], 'Box Set'), !empty($entry['compilation']), $entry['title']);
        }
        // Not marked by Hardcover, but it says what it is.
        $unmarked = array_column($kept['Star Force: Phase 1, The Origin Series']['entries'], null, 'title');
        $this->assertTrue($unmarked['Star Force: Origin Series Box Set']['compilation'] ?? false);
    }

    public function test_b_v_larsons_real_series_lose_their_copies_and_fold_the_translations_away(): void
    {
        $raw = self::answer('author-series-b-v-larson.json');
        $kept = AuthorCatalogue::clean($raw, []);
        $names = array_column($kept, 'name');

        $this->assertCount(17, $raw);
        // "Imperium series" is "Imperium Series" again; the two one-book "Haven Series #n" have no place for their book.
        $this->assertSame([], array_values(array_intersect($names, ['Imperium series', 'Haven Series #1', 'Haven Series #3'])));
        $this->assertContains('Imperium Series', $names);
        $this->assertContains('Imperium: Mech', $names);
        // The Polish lists name no translator; hardly anyone has them (1 and 2 readers to 255).
        $minor = array_keys(array_filter(array_column($kept, 'minor', 'name')));
        sort($minor);
        $this->assertSame(['Haven', 'Legion Niesmiertelnych', 'Legion Nieśmiertelnych'], $minor);
        $this->assertSame(['Undying Mercenaries', 'Star Force', 'Lost Colonies Trilogy'], array_slice($names, 0, 3));
        // An edition of a book (canonical_id) is not a second entry.
        $mercenaries = array_column($kept, null, 'name')['Undying Mercenaries'];
        $this->assertSame(['Blood World'], array_values(preg_grep('/^Blood World/', array_column($mercenaries['entries'], 'title'))));
    }
}
