<?php

namespace Tests\Unit;

use App\Books\SeriesCatalogue;
use Tests\TestCase;

/**
 * Hardcover's series reduced to one entry per book
 * (SeriesCatalogue::readingOrder()): split volumes, translations and
 * duplicates, against the live answer for "Dune" (saved in
 * tests/fixtures/hardcover/series-dune.json) and small hand-built lists.
 */
class SeriesReadingOrderTest extends TestCase
{
    /** The book_series rows of the first series named "Dune". */
    private static function dune(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/fixtures/hardcover/series-dune.json')), true)['data']['series'][0]['book_series'];
    }

    private static function row(?float $position, int $id, string $title, array $book = []): array
    {
        return ['position' => $position, 'book' => $book + [
            'id' => $id, 'title' => $title, 'slug' => 'book-' . $id, 'users_count' => 1,
            'contributions' => [['author' => ['name' => 'Ann Leckie']]],
        ]];
    }

    private static function work(string $title, string $author = 'Ann Leckie'): array
    {
        return ['titles' => [$title], 'authors' => [$author], 'series_index' => null];
    }

    /** @return list<array{?float, string}> */
    private static function listed(array $order): array
    {
        return array_map(fn(array $e) => [$e['position'], $e['title']], $order);
    }

    public function test_the_dune_answer_reduces_to_the_nine_books(): void
    {
        $order = SeriesCatalogue::readingOrder(self::dune(), []);

        $this->assertSame([
            [0.0, 'The Road to Dune'],
            [1.0, 'Dune'],
            [2.0, 'Dune Messiah'],
            [3.0, 'Children of Dune'],
            [4.0, 'God Emperor of Dune'],
            [5.0, 'Heretics of Dune'],
            [6.0, 'Chapterhouse: Dune'],
            [7.0, 'Hunters of Dune'],
            [8.0, 'Sandworms of Dune'],
        ], self::listed($order));
        $this->assertSame(312460, $order[1]['hardcover_book_id']);
        $this->assertSame(['Frank Herbert'], $order[1]['authors']);
        $this->assertSame(439865, $order[7]['hardcover_book_id']);
        $this->assertSame(['Brian Herbert', 'Kevin J. Anderson'], $order[7]['authors']);
        foreach (array_column($order, 'title') as $title) {
            foreach (['Part', '(1 of 2)', 'The Prophet', 'Arakis', 'Muad Dib'] as $gone) {
                $this->assertStringNotContainsString($gone, $title);
            }
        }
    }

    public function test_a_translator_is_not_an_author(): void
    {
        // "Arakis" is listed because the library has it, by its author alone.
        $order = SeriesCatalogue::readingOrder(self::dune(), [self::work('Arakis', 'Frank Herbert')]);

        $this->assertContains('Arakis', array_column($order, 'title'));
        foreach ($order as $entry) {
            $this->assertNotContains('Zoran Živković', $entry['authors']);
        }
    }

    public function test_a_split_part_stays_only_when_the_library_holds_that_very_part(): void
    {
        $with = SeriesCatalogue::readingOrder(self::dune(), [self::work('Dune: Part 1 of 2', 'Frank Herbert')]);
        $this->assertContains([1.1, 'Dune: Part 1 of 2'], self::listed($with));
        $this->assertNotContains(1.2, array_column($with, 'position'));

        $without = SeriesCatalogue::readingOrder(self::dune(), [self::work('Dune', 'Frank Herbert')]);
        $this->assertNotContains(1.1, array_column($without, 'position'));
        $this->assertContains([1.0, 'Dune'], self::listed($without));
    }

    public function test_a_real_novella_between_two_books_stays(): void
    {
        $order = SeriesCatalogue::readingOrder([
            self::row(1, 11, 'Main One'),
            self::row(1.5, 12, 'A Side Story'),
        ], []);

        $this->assertSame([[1.0, 'Main One'], [1.5, 'A Side Story']], self::listed($order));
    }

    public function test_a_dropped_part_leaves_its_position_to_a_real_novella(): void
    {
        $order = SeriesCatalogue::readingOrder([
            self::row(1, 11, 'Main One'),
            self::row(1.5, 12, 'Main One (1 of 2)', ['users_count' => 90]),
            self::row(1.5, 13, 'A Side Story', ['users_count' => 2]),
        ], []);

        $this->assertSame([[1.0, 'Main One'], [1.5, 'A Side Story']], self::listed($order));
    }

    public function test_duplicates_join_their_canonical_book_and_give_it_their_position(): void
    {
        $order = SeriesCatalogue::readingOrder([
            self::row(7, 21, 'De Jagers', ['canonical_id' => 20, 'users_count' => 3]),
            self::row(7, 22, 'Los Cazadores', ['canonical_id' => 20]),
            self::row(null, 20, 'The Hunters', ['users_count' => 500]),
        ], []);

        $this->assertSame([[7.0, 'The Hunters']], self::listed($order));
        $this->assertSame(20, $order[0]['hardcover_book_id']);
    }

    public function test_duplicates_of_a_book_that_is_not_listed_are_one_entry_and_not_the_translation(): void
    {
        $order = SeriesCatalogue::readingOrder([
            self::row(3, 31, 'Die Jäger', ['canonical_id' => 30, 'users_count' => 9, 'contributions' => [
                ['contribution' => 'Author', 'author' => ['name' => 'Ann Leckie']],
                ['contribution' => 'Translator', 'author' => ['name' => 'Someone Else']],
            ]]),
            self::row(2, 32, 'The Hunters', ['canonical_id' => 30]),
        ], []);

        // One vote each: the lowest position.
        $this->assertSame([[2.0, 'The Hunters']], self::listed($order));
    }

    public function test_an_unpositioned_work_is_not_listed_again_under_a_title_already_there(): void
    {
        $order = SeriesCatalogue::readingOrder([
            self::row(1, 41, 'Main One', ['users_count' => 50]),
            self::row(null, 42, 'Main One'),
            self::row(null, 43, 'Side Story'),
        ], [self::work('Main One'), self::work('Side Story')]);

        $this->assertSame([[1.0, 'Main One'], [null, 'Side Story']], self::listed($order));
    }

    public function test_a_part_title_is_told_from_a_whole_books(): void
    {
        foreach (['Dune: Part 1 of 2', 'Dune Messiah (2 of 2)', 'Dune: Parte I', 'Title Vol. 2', 'Title 1/2'] as $title) {
            $this->assertTrue(SeriesCatalogue::isPartTitle($title), $title);
        }
        foreach (['Sunreach', 'Dune Messiah', 'Part of Your World', '2001: A Space Odyssey'] as $title) {
            $this->assertFalse(SeriesCatalogue::isPartTitle($title), $title);
        }
    }

    public function test_the_query_asks_for_every_row_the_real_book_and_the_role(): void
    {
        $fields = (string) (new \ReflectionClassConstant(SeriesCatalogue::class, 'SERIES_FIELDS'))->getValue();

        $this->assertSame(500, SeriesCatalogue::ROWS);
        $this->assertStringContainsString('limit: 500)', $fields);
        $this->assertStringContainsString('compilation canonical_id image', $fields);
        $this->assertStringContainsString('contributions { contribution author { name } }', $fields);
    }

    public function test_the_librarys_dune_is_not_another_books_edition_under_a_dune_subtitle(): void
    {
        // "Dune: Ereticii Dunei" (Heretics of Dune) and "Dune 2" are "Dune" without their subtitle and number.
        $nine = self::listed(SeriesCatalogue::readingOrder(self::dune(), []));
        $libraries = [
            [self::work('Dune', 'Frank Herbert')],
            [self::work('Dune', 'Frank Herbert'), self::work('Dune Messiah', 'Frank Herbert')],
            array_map(fn(string $t) => self::work($t, 'Frank Herbert'), ['Dune', 'Dune Messiah', 'Children of Dune', 'God Emperor of Dune', 'Heretics of Dune', 'Chapterhouse: Dune']),
            [self::work('Dune Messiah', 'Frank Herbert')],
        ];
        foreach ($libraries as $library) {
            $order = SeriesCatalogue::readingOrder(self::dune(), $library);
            $this->assertSame($nine, self::listed($order));
            $this->assertSame([312460, 427393, 427314, 427363, 235277, 439821], array_column(array_slice($order, 1, 6), 'hardcover_book_id'));
        }
    }

    public function test_a_library_work_with_no_row_of_its_whole_title_is_still_the_row_of_its_short_title(): void
    {
        $rows = [self::row(1, 1, 'Main One: A Novel'), self::row(1, 2, 'Main One (Deluxe)', ['users_count' => 50])];
        // "Main One" is both rows by the short title: both are the library's, the most read wins.
        $order = SeriesCatalogue::readingOrder($rows, [self::work('Main One')]);
        $this->assertSame([[1.0, 'Main One (Deluxe)']], self::listed($order));
        // With a row of its whole title, only that one is the library's.
        $rows[] = self::row(1, 3, 'Main One');
        $order = SeriesCatalogue::readingOrder($rows, [self::work('Main One')]);
        $this->assertSame([[1.0, 'Main One']], self::listed($order));
    }

    public function test_a_roman_numeral_stands_apart_from_the_word_before_it(): void
    {
        $this->assertTrue(SeriesCatalogue::isPartTitle('Dune: Parte II'));
        $this->assertTrue(SeriesCatalogue::isPartTitle('Dune, Vol. IV'));
        foreach (['Bandit', 'Partim', 'The Volcli', 'Dune: Part of the Legend'] as $title) {
            $this->assertFalse(SeriesCatalogue::isPartTitle($title), $title);
        }
    }

    public function test_a_part_whose_title_begins_with_a_main_books_is_a_part_of_it(): void
    {
        $rows = [
            self::row(1, 1, 'The Way of Kings', ['users_count' => 1000]),
            self::row(1.1, 2, 'The Way of Kings, Part 1', ['users_count' => 500]),
            self::row(1.2, 3, 'The Way of Kings (2 of 5) [Dramatized Adaptation]', ['users_count' => 30]),
            self::row(2, 4, 'A Storm of Swords', ['users_count' => 900]),
            self::row(2.1, 5, 'A Storm of Swords, Part 1: Steel and Snow', ['users_count' => 300]),
            self::row(2.2, 6, 'A Storm of Swords: Part 2 Blood and Gold', ['users_count' => 300]),
            // No main book's title, and no part marker: both stay.
            self::row(2.3, 7, 'Kings Abroad, Part 1', ['users_count' => 300]),
            self::row(2.5, 8, 'The Way of Kings Prime', ['users_count' => 200]),
        ];
        $this->assertSame([
            [1.0, 'The Way of Kings'], [2.0, 'A Storm of Swords'], [2.3, 'Kings Abroad, Part 1'], [2.5, 'The Way of Kings Prime'],
        ], self::listed(SeriesCatalogue::readingOrder($rows, [])));

        // The library's own part stays.
        $order = SeriesCatalogue::readingOrder($rows, [self::work('The Way of Kings, Part 1')]);
        $this->assertContains([1.1, 'The Way of Kings, Part 1'], self::listed($order));
    }

    public function test_an_edition_between_two_books_that_hardly_anyone_has_is_not_listed(): void
    {
        $rows = [
            self::row(1, 1, 'Main One', ['users_count' => 12000]),
            self::row(1.1, 2, 'Le Premier', ['users_count' => 29]),     // under 1 in 400
            self::row(1.5, 3, 'A Side Story', ['users_count' => 30]),   // 1 in 400: stays
            self::row(2, 4, 'Main Two', ['users_count' => 2]),          // a whole number is never emptied
        ];
        $this->assertSame([[1.0, 'Main One'], [1.5, 'A Side Story'], [2.0, 'Main Two']], self::listed(SeriesCatalogue::readingOrder($rows, [])));
        // The library's own stays, however few have it.
        $order = SeriesCatalogue::readingOrder($rows, [self::work('Le Premier')]);
        $this->assertContains([1.1, 'Le Premier'], self::listed($order));
        // A series nobody has marked on Hardcover loses nothing.
        $quiet = [self::row(1, 1, 'Main One', ['users_count' => 0]), self::row(1.5, 2, 'A Side Story', ['users_count' => 0])];
        $this->assertCount(2, SeriesCatalogue::readingOrder($quiet, []));
    }
}
