<?php

namespace Tests\Unit;

use App\Books\SeriesPage;
use App\Novel;
use Tests\TestCase;

/**
 * Whose numbers a series page shows (SeriesPage::followsLibraryNumbering()):
 * the catalogue's, or the library's when most of the matched works disagree
 * with the catalogue and the library has numbered works it does not list.
 * "Dune" is the live case: 17 books in story order in the library, nine in
 * Hardcover's list.
 */
class SeriesNumberingTest extends TestCase
{
    private const FRANK = 'Frank Herbert';
    private const SONS = 'Brian Herbert, Kevin J. Anderson';

    /** The library's Dune, title => author, numbered 1 to 17 in this order. */
    private const DUNE = [
        'The Butlerian Jihad' => self::SONS,
        'The Machine Crusade' => self::SONS,
        'The Battle of Corrin' => self::SONS,
        'House Atreides' => self::SONS,
        'House Harkonnen' => self::SONS,
        'House Corrino' => self::SONS,
        'Dune' => self::FRANK,
        'Paul of Dune' => self::SONS,
        'Dune Messiah' => self::FRANK,
        'The Winds of Dune' => self::SONS,
        'Children of Dune' => self::FRANK,
        'God Emperor of Dune' => self::FRANK,
        'Heretics of Dune' => self::FRANK,
        'Chapterhouse: Dune' => self::FRANK,
        'Hunters of Dune' => self::SONS,
        'Sandworms of Dune' => self::SONS,
        'The Road to Dune' => 'Frank Herbert, Brian Herbert, Kevin J. Anderson',
    ];

    private static function work(string $title, ?float $index = null, string $author = self::FRANK): array
    {
        return ['novel' => new Novel(['name' => $title]), 'audiobooks' => [], 'titles' => [$title], 'authors' => [$author], 'series_index' => $index];
    }

    private static function listed(?float $position, string $title, array $authors = [self::FRANK]): array
    {
        return ['position' => $position, 'title' => $title, 'authors' => $authors];
    }

    /** @return list<array> the library's Dune, without the titles given */
    private static function duneLibrary(string ...$without): array
    {
        $units = [];
        $number = 0;
        foreach (self::DUNE as $title => $author) {
            $number++;
            if (!in_array($title, $without, true)) {
                $units[] = self::work($title, (float) $number, $author);
            }
        }

        return $units;
    }

    /** @return list<array> Hardcover's Dune */
    private static function duneCatalogue(): array
    {
        $sons = ['Brian Herbert', 'Kevin J. Anderson'];

        return [
            self::listed(0, 'The Road to Dune', ['Kevin J. Herbert']),
            self::listed(1, 'Dune'),
            self::listed(2, 'Dune Messiah'),
            self::listed(3, 'Children of Dune'),
            self::listed(4, 'God Emperor of Dune'),
            self::listed(5, 'Heretics of Dune'),
            self::listed(6, 'Chapterhouse: Dune'),
            self::listed(7, 'Hunters of Dune', $sons),
            self::listed(8, 'Sandworms of Dune', $sons),
        ];
    }

    /** @return list<array{0: ?float, 1: string}> each row's position and title */
    private static function shape(array $entries): array
    {
        return array_map(fn(array $e) => [$e['position'], $e['title']], $entries);
    }

    public function test_dune_is_shown_by_the_librarys_numbers_with_every_book_once(): void
    {
        $entries = SeriesPage::entries(self::duneCatalogue(), self::duneLibrary());

        $this->assertSame(array_map(null, array_map('floatval', range(1, 17)), array_keys(self::DUNE)), self::shape($entries));
        $this->assertSame(array_fill(0, 17, true), array_column($entries, 'in_library'));
        $this->assertSame([], SeriesPage::gaps($entries));
    }

    public function test_a_listed_book_the_library_lacks_is_unnumbered_and_first(): void
    {
        $entries = SeriesPage::entries(self::duneCatalogue(), self::duneLibrary('God Emperor of Dune'));

        $this->assertCount(17, $entries);
        $this->assertSame([null, 'God Emperor of Dune'], self::shape($entries)[0]);
        $this->assertFalse($entries[0]['in_library']);
        $this->assertSame(array_fill(0, 16, true), array_column(array_slice($entries, 1), 'in_library'));
        $this->assertSame([['from' => 12, 'to' => 12, 'count' => 1]], SeriesPage::gaps($entries));
    }

    public function test_no_work_is_matched_by_its_number_under_the_librarys_numbering(): void
    {
        $catalogue = [...self::duneCatalogue(), self::listed(4, 'Some Other Book', ['Brian Herbert', 'Kevin J. Anderson'])];
        $units = self::duneLibrary();
        [$assigned, $left, $librarys] = SeriesPage::assign($catalogue, $units);

        $this->assertTrue($librarys);
        $this->assertArrayNotHasKey(9, $assigned);
        // House Atreides, the library's number 4.
        $this->assertContains(3, $left);

        $rows = array_column(SeriesPage::entries($catalogue, $units), null, 'title');
        $this->assertFalse($rows['Some Other Book']['in_library']);
        $this->assertNull($rows['Some Other Book']['position']);
        $this->assertSame(4.0, $rows['House Atreides']['position']);
    }

    public function test_the_catalogues_numbers_win_when_most_works_agree(): void
    {
        $catalogue = [self::listed(1, 'Dune'), self::listed(2, 'Dune Messiah'), self::listed(3, 'Children of Dune'), self::listed(4, 'Heretics of Dune')];
        $units = [
            self::work('Dune', 1.0), self::work('Dune Messiah', 2.0), self::work('Children of Dune', 3.0),
            self::work('Heretics of Dune', 5.0), self::work('Paul of Dune', 6.0),
        ];

        $this->assertFalse(SeriesPage::assign($catalogue, $units)[2]);
        $this->assertSame([
            [1.0, 'Dune'], [2.0, 'Dune Messiah'], [3.0, 'Children of Dune'], [4.0, 'Heretics of Dune'], [6.0, 'Paul of Dune'],
        ], self::shape(SeriesPage::entries($catalogue, $units)));
    }

    public function test_the_catalogues_numbers_win_when_no_work_is_left_over(): void
    {
        $catalogue = array_slice(self::duneCatalogue(), 1, 6);
        $units = array_values(array_filter(self::duneLibrary(), fn(array $u) => $u['authors'] === [self::FRANK]));
        $this->assertCount(6, $units);

        [$assigned, $left, $librarys] = SeriesPage::assign($catalogue, $units);
        $this->assertCount(6, $assigned);
        $this->assertSame([], $left);
        $this->assertFalse($librarys);
        $this->assertSame([1.0, 2.0, 3.0, 4.0, 5.0, 6.0], array_column(SeriesPage::entries($catalogue, $units), 'position'));
    }

    public function test_the_catalogues_numbers_win_over_a_single_disagreement(): void
    {
        $catalogue = [self::listed(8, 'Dune')];
        $units = [self::work('Dune', 1.0), self::work('Paul of Dune', 2.0)];

        $this->assertFalse(SeriesPage::assign($catalogue, $units)[2]);
        $this->assertSame([[2.0, 'Paul of Dune'], [8.0, 'Dune']], self::shape(SeriesPage::entries($catalogue, $units)));
    }

    public function test_a_work_or_an_entry_without_a_number_counts_on_neither_side(): void
    {
        $catalogue = [self::listed(1, 'Dune'), self::listed(2, 'Dune Messiah'), self::listed(null, 'Children of Dune'), self::listed(4, 'Heretics of Dune')];
        $spare = self::work('Paul of Dune', 8.0);

        // One disagreement: the unnumbered work and the unnumbered entry are not a second.
        $units = [self::work('Dune', 7.0), self::work('Dune Messiah'), self::work('Children of Dune', 11.0), $spare];
        $this->assertFalse(SeriesPage::assign($catalogue, $units)[2]);

        // Two disagreements: nor do they stand against them.
        $units = [self::work('Dune', 7.0), self::work('Dune Messiah'), self::work('Children of Dune', 11.0), self::work('Heretics of Dune', 13.0), $spare];
        $this->assertTrue(SeriesPage::assign($catalogue, $units)[2]);
        // Each row has its work's number, also where the catalogue has none; Dune Messiah's work has none.
        $this->assertSame([
            [null, 'Dune Messiah'], [7.0, 'Dune'], [8.0, 'Paul of Dune'], [11.0, 'Children of Dune'], [13.0, 'Heretics of Dune'],
        ], self::shape(SeriesPage::entries($catalogue, $units)));
    }

    public function test_the_rule_on_its_own(): void
    {
        $catalogue = array_map(fn(int $n) => ['position' => $n], range(1, 4));
        $follows = function (array $numbers, array $assigned, array $left) use ($catalogue): bool {
            return SeriesPage::followsLibraryNumbering($catalogue, array_map(fn(?float $n) => ['series_index' => $n], $numbers), $assigned, $left);
        };

        // Two differ, one agrees, a numbered work is left over.
        $this->assertTrue($follows([7.0, 9.0, 3.0, 4.0], [0 => [0], 1 => [1], 2 => [2]], [3]));
        // Only one differs.
        $this->assertFalse($follows([7.0, 4.0], [0 => [0]], [1]));
        // As many agree as differ.
        $this->assertFalse($follows([7.0, 9.0, 3.0, 4.0, 5.0], [0 => [0], 1 => [1], 2 => [2], 3 => [3]], [4]));
        // Within 0.001 is the same number.
        $this->assertFalse($follows([1.0005, 2.0005, 5.0], [0 => [0], 1 => [1]], [2]));
        // Nothing left over, or nothing with a number.
        $this->assertFalse($follows([7.0, 9.0], [0 => [0], 1 => [1]], []));
        $this->assertFalse($follows([7.0, 9.0, null], [0 => [0], 1 => [1]], [2]));
        // Nothing matched.
        $this->assertFalse($follows([7.0, 9.0], [], [0, 1]));
    }

    public function test_the_same_whole_title_by_an_author_of_the_same_surname_is_the_same_book(): void
    {
        // Hardcover's record of "The Road to Dune" names a "Kevin J. Herbert".
        $catalogue = [self::listed(0, 'The Road to Dune', ['Kevin J. Herbert']), self::listed(1, 'Dune')];
        $units = [self::work('Dune', 1.0), self::work('The Road to Dune', 17.0, 'Frank Herbert, Brian Herbert, Kevin J. Anderson')];
        [$assigned, $left] = SeriesPage::assign($catalogue, $units);
        $this->assertSame([1 => [0], 0 => [1]], $assigned);
        $this->assertSame([], $left);

        // Another family name: another book of the same title ("Exile").
        $catalogue = [self::listed(1, 'Exile', ['Kevin Emerson']), self::listed(2, 'Refuge', ['Kevin Emerson'])];
        $this->assertSame([], SeriesPage::sameWholeTitle($catalogue, [self::work('Exile', 5.0, 'Glynn Stewart')], [], [0]));
        // The whole title, not the short one; and never when two entries or two works share it.
        $this->assertSame([], SeriesPage::sameWholeTitle([self::listed(1, 'Dune: The Graphic Novel', ['Kevin J. Herbert'])], [self::work('Dune', 1.0)], [], [0]));
        $twice = [self::listed(1, 'Dune', ['Kevin J. Herbert']), self::listed(2, 'Dune', ['Kevin J. Herbert'])];
        $this->assertSame([], SeriesPage::sameWholeTitle($twice, [self::work('Dune', 1.0)], [], [0]));
        $one = [self::listed(1, 'Dune', ['Kevin J. Herbert'])];
        $this->assertSame([], SeriesPage::sameWholeTitle($one, [self::work('Dune', 1.0), self::work('Dune', 2.0)], [], [0, 1]));
        $this->assertSame([0 => 0], SeriesPage::sameWholeTitle($one, [self::work('Dune', 1.0)], [], [0]));
        // An entry a work already matched takes no other.
        $this->assertSame([], SeriesPage::sameWholeTitle($one, [self::work('Dune', 1.0)], [0 => [5]], [0]));
    }

    public function test_a_second_copy_of_a_listed_book_is_not_a_work_the_catalogue_lacks(): void
    {
        // Two matched works numbered differently, and the only work left over is a second copy of "Dune".
        $catalogue = [self::listed(1, 'Dune'), self::listed(2, 'Dune Messiah')];
        $units = [self::work('Dune', 7.0), self::work('Dune Messiah', 9.0), self::work('Dune', 7.0)];
        [$assigned, $left, $librarys] = SeriesPage::assign($catalogue, $units);
        $this->assertSame([2], $left);
        $this->assertFalse($librarys);
        // The catalogue's numbers; the second copy is listed on its own, by its own number, as before.
        $this->assertSame([1.0, 2.0, 7.0], array_column(SeriesPage::entries($catalogue, $units), 'position'));
    }

    public function test_hardcovers_dune_and_the_librarys_seventeen_books_are_one_clean_list(): void
    {
        // The live answer through the catalogue's reduction, then the page: what the Dune page shows.
        $rows = json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/series-dune.json')), true)['data']['series'][0]['book_series'];
        $units = self::duneLibrary();
        $catalogue = \App\Books\SeriesCatalogue::readingOrder($rows, \App\Books\SeriesWorks::matchable($units));
        $entries = SeriesPage::collapsed(SeriesPage::entries($catalogue, $units));

        $this->assertSame(array_map(fn(int $n, string $title) => [(float) $n, $title, true], range(1, 17), array_keys(self::DUNE)),
            array_map(fn(array $e) => [$e['position'], $e['title'], $e['in_library']], $entries));
        $this->assertSame([], SeriesPage::gaps($entries));
        $this->assertSame(['held' => 17, 'listed' => 17], SeriesPage::libraryLine($entries, []));
    }

    public function test_works_that_sit_at_their_own_number_count_as_numbered_the_same(): void
    {
        // Star Trek: Voyager: the library's titles carry the series and the number, so the catalogue's
        // are matched by position, and three books the library numbers otherwise are no other numbering.
        $author = 'L.A. Graf';
        $catalogue = [];
        $units = [];
        foreach (['Caretaker', 'The Escape', 'Ragnarok', 'Violations', 'Incident at Arbuk', 'The Murdered Sun', 'Ghost of a Chance', 'Cybersong'] as $n => $title) {
            $catalogue[] = self::listed($n + 1, $title, [$author]);
            if ($title !== 'The Murdered Sun') {
                $units[] = self::work(sprintf('Star Trek: Voyager - %03d - %s', $n + 1, $title), (float) ($n + 1), $author);
            }
        }
        foreach ([[34, 'Homecoming', 6.0], [27, 'Mosaic', 10.0], [39, 'Pathways', 19.0]] as [$position, $title, $number]) {
            $catalogue[] = self::listed($position, $title, [$author]);
            $units[] = self::work($title, $number, $author);
        }
        $units[] = self::work('Star Trek: Voyager - 020 - Seven of Nine', 20.0, $author);

        [$assigned, $left, $librarys] = SeriesPage::assign($catalogue, $units);
        $this->assertFalse($librarys);
        // Seven by their number, three by their title; the 20th is on its own.
        $this->assertCount(10, $assigned);
        $this->assertSame([10], $left);
        $shape = array_map(fn(array $e) => [$e['position'], $e['title'], $e['in_library']], SeriesPage::entries($catalogue, $units));
        $this->assertContains([1.0, 'Caretaker', true], $shape);
        $this->assertContains([6.0, 'The Murdered Sun', false], $shape);
        $this->assertContains([34.0, 'Homecoming', true], $shape);

        // On its own: two differ, none the same; five at their own number outweigh them, one does not.
        $this->assertFalse(SeriesPage::followsLibraryNumbering([self::listed(1, 'A'), self::listed(2, 'B')], [self::work('A', 7.0), self::work('B', 9.0), self::work('C', 3.0)], [[0], [1]], [2], 5));
        $this->assertTrue(SeriesPage::followsLibraryNumbering([self::listed(1, 'A'), self::listed(2, 'B')], [self::work('A', 7.0), self::work('B', 9.0), self::work('C', 3.0)], [[0], [1]], [2], 1));
    }
}
