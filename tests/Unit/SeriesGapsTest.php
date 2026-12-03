<?php

namespace Tests\Unit;

use App\Books\SeriesCatalogue;
use App\Books\SeriesPage;
use PHPUnit\Framework\TestCase;

/**
 * The pure parts of a series page's gaps (SeriesPage::gaps(), withGaps():
 * the whole numbers no row holds, and where they sit among the rows) and of
 * the case-insensitive series look-up (SeriesCatalogue::sameNameIds()).
 */
class SeriesGapsTest extends TestCase
{
    /** Entries at those positions (null: unnumbered), titled by their position. */
    private static function entries(?float ...$positions): array
    {
        return array_map(fn(?float $p) => ['position' => $p, 'title' => $p === null ? 'Unnumbered' : 'Book ' . $p], $positions);
    }

    private static function gap(int $from, int $to): array
    {
        return ['from' => $from, 'to' => $to, 'count' => $to - $from + 1];
    }

    public function test_no_gap_when_every_number_up_to_the_highest_is_held(): void
    {
        $this->assertSame([], SeriesPage::gaps(self::entries(1, 2, 3)));
        $this->assertSame([], SeriesPage::gaps([]));
    }

    public function test_numbers_below_the_first_are_a_gap(): void
    {
        $this->assertSame([self::gap(1, 1)], SeriesPage::gaps(self::entries(2, 3)));
    }

    public function test_runs_of_missing_numbers(): void
    {
        $entries = self::entries(...[...range(1, 10), 27, 28, 30, 31, 49, 50, 51]);
        $this->assertSame([
            ['from' => 11, 'to' => 26, 'count' => 16],
            ['from' => 29, 'to' => 29, 'count' => 1],
            ['from' => 32, 'to' => 48, 'count' => 17],
        ], SeriesPage::gaps($entries));
    }

    public function test_novellas_and_unnumbered_rows_hold_no_number(): void
    {
        $this->assertSame([self::gap(2, 3)], SeriesPage::gaps(self::entries(0.5, 1, 2.5, 4)));
        $this->assertSame([], SeriesPage::gaps(self::entries(null, null)));
        $this->assertSame([self::gap(1, 1)], SeriesPage::gaps(self::entries(null, 2)));
        // Within 0.005 of a whole number is that number.
        $this->assertSame([], SeriesPage::gaps(self::entries(1.004, 1.996)));
        $this->assertSame([self::gap(2, 2)], SeriesPage::gaps(self::entries(1, 2.01, 3)));
    }

    public function test_every_entry_counts_in_the_library_or_not(): void
    {
        $entries = [
            ['position' => 1.0, 'in_library' => true],
            ['position' => 2.0, 'in_library' => false],
            ['position' => 3.0, 'in_library' => true],
        ];
        $this->assertSame([], SeriesPage::gaps($entries));
    }

    public function test_a_year_or_a_code_is_not_a_count(): void
    {
        $this->assertSame([], SeriesPage::gaps(self::entries(2019)));
        $this->assertSame([], SeriesPage::gaps(self::entries(1, 501)));
        $this->assertSame([self::gap(2, 499)], SeriesPage::gaps(self::entries(1, 500)));
    }

    public function test_each_gap_sits_before_the_first_entry_past_it(): void
    {
        $entries = self::entries(null, 1, 2, 2.5, 5, 7);
        $gaps = SeriesPage::gaps($entries);
        $this->assertSame([self::gap(3, 4), self::gap(6, 6)], $gaps);

        $rows = SeriesPage::withGaps($entries, $gaps);
        $shape = array_map(fn(array $r) => isset($r['gap']) ? 'gap ' . $r['gap']['from'] . '-' . $r['gap']['to'] : $r['entry']['title'], $rows);
        $this->assertSame(['Unnumbered', 'Book 1', 'Book 2', 'Book 2.5', 'gap 3-4', 'Book 5', 'gap 6-6', 'Book 7'], $shape);
        // The entries themselves, untouched and in their order.
        $this->assertSame($entries, array_values(array_map(fn(array $r) => $r['entry'], array_filter($rows, fn(array $r) => isset($r['entry'])))));
    }

    public function test_a_gap_before_the_first_number_follows_the_unnumbered_entries(): void
    {
        $entries = self::entries(null, null, 3);
        $rows = SeriesPage::withGaps($entries, SeriesPage::gaps($entries));
        $this->assertSame(['Unnumbered', 'Unnumbered', 'gap 1-2', 'Book 3'],
            array_map(fn(array $r) => isset($r['gap']) ? 'gap ' . $r['gap']['from'] . '-' . $r['gap']['to'] : $r['entry']['title'], $rows));
        $this->assertSame([['entry' => $entries[0]]], SeriesPage::withGaps([$entries[0]], []));
    }

    /** A page row (SeriesPage::entries()'s shape); a work is an object with an id. */
    private static function row(?float $position, string $title, ?int $novel = null, array $audiobooks = []): array
    {
        $inLibrary = $novel !== null || $audiobooks !== [];

        return [
            'position' => $position, 'title' => $title, 'authors' => [], 'author' => null, 'year' => null,
            'cover_url' => null, 'catalogue_cover_url' => null, 'in_library' => $inLibrary,
            'novel' => $novel !== null ? (object) ['id' => $novel] : null,
            'audiobooks' => array_map(fn(int $id) => (object) ['id' => $id], $audiobooks),
            'request_query' => $inLibrary ? null : $title, 'catalogue' => true,
        ];
    }

    public function test_an_entry_listed_twice_is_one_row(): void
    {
        $rows = SeriesPage::collapsed([
            self::row(1, 'Skyward', 1),
            self::row(2.1, 'Sunreach', 2, [10]),
            self::row(2.1, 'SUNREACH!', 3, [10, 11]),   // the same title by titleWords(): one row
            self::row(2.1, 'Sunreach: The Graphic Novel'), // another title at the same number: its own row
            self::row(3, 'Cytonic'),
            self::row(3, 'Cytonic', 4),                 // the catalogue's missing entry and the library's book
            self::row(null, 'Extra'),
            self::row(null, 'Extra'),                   // unnumbered: never merged
        ]);

        $this->assertSame(['Skyward', 'Sunreach', 'Sunreach: The Graphic Novel', 'Cytonic', 'Extra', 'Extra'], array_column($rows, 'title'));
        $this->assertSame(2, $rows[1]['novel']->id);
        $this->assertSame([3], array_map(fn($n) => $n->id, $rows[1]['more_novels']));
        $this->assertSame([10, 11], array_map(fn($a) => $a->id, $rows[1]['audiobooks']));
        // The missing entry takes the book: in the library, nothing to request.
        $this->assertSame(4, $rows[3]['novel']->id);
        $this->assertTrue($rows[3]['in_library']);
        $this->assertNull($rows[3]['request_query']);
        $this->assertSame([], $rows[0]['more_novels']);

        // "<held> of <listed>": one per row, and each number of a gap is listed and not held.
        $this->assertSame(['held' => 3, 'listed' => 6], SeriesPage::libraryLine($rows, []));
        $this->assertSame(['held' => 3, 'listed' => 9], SeriesPage::libraryLine($rows, [['from' => 4, 'to' => 6, 'count' => 3]]));
    }

    public function test_the_series_search_hits_of_the_same_name(): void
    {
        $hits = [
            ['id' => '1', 'name' => 'Star Force'],
            ['id' => '208881', 'name' => 'Star Force Universe'],
            ['id' => '208881', 'name' => 'STAR  FORCE universe'],
            ['id' => 'abc', 'name' => 'Star Force Universe'],
            ['name' => 'Star Force Universe'],
            ['id' => 7, 'name' => ' star force universe '],
            ['id' => '8', 'name' => 'Star Force Universe'],
            ['id' => '9', 'name' => 'Star Force Universe'],
        ];
        $this->assertSame([208881, 7, 8], SeriesCatalogue::sameNameIds($hits, 'Star force Universe'));
        $this->assertSame([], SeriesCatalogue::sameNameIds([['id' => '2', 'name' => 'Skyward Flight']], 'Skyward'));
    }
}
