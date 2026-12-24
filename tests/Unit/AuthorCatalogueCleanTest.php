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
        $other = self::series(3, 'Long Sky', self::books(10, 12));

        $this->assertEqualsCanonicalizing([1, 3], self::ids([$long, $short, $other]));
    }

    public function test_a_hardly_read_series_is_minor_and_last_the_others_by_readers_then_name(): void
    {
        $by = fn(int $id, string $name, int $from, int $readers) => self::series($id, $name, self::books($from, $from + 1, ['users_count' => $readers]));
        $kept = AuthorCatalogue::clean([
            $by(1, 'Minor', 1, 9), $by(2, 'Zephyr', 3, 10), $by(3, 'Aster', 5, 10), $by(4, 'Famous', 7, 4000), $by(5, 'Barely', 9, 0),
        ], []);

        // 10 readers × 400 is not less than 4,000; 9 × 400 is.
        $this->assertSame([4, 3, 2, 1, 5], array_column($kept, 'hardcover_id'));
        $this->assertSame([false, false, false, true, true], array_column($kept, 'minor'));
        $this->assertSame([4000, 10, 10, 9, 0], array_column($kept, 'readers'));
    }

    public function test_nobodys_readers_make_nothing_minor(): void
    {
        $this->assertFalse(AuthorCatalogue::clean([self::series(1, 'New', self::books(1, 2, ['users_count' => 0]))], [])[0]['minor']);
    }
}
