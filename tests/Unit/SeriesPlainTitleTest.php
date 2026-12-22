<?php

namespace Tests\Unit;

use App\Books\SeriesPage;
use App\Novel;
use Tests\TestCase;

/**
 * Titles that carry their series' name (SeriesPage::plainTitle()): on the
 * series' page a work is matched by its own title. "Star Trek: Voyager" is
 * the live case: 41 books titled "Star Trek: Voyager - 012 - Bless the
 * Beasts" in the library's own order, Hardcover's list in another, with
 * most of its titles plain and a few led by the series' name.
 */
class SeriesPlainTitleTest extends TestCase
{
    private const VOYAGER = 'Star Trek: Voyager';

    public function test_the_series_name_in_front_of_a_title_is_taken_off(): void
    {
        $plain = fn(string $title, ?string $series = self::VOYAGER) => SeriesPage::plainTitle($title, $series);

        $this->assertSame('The Caretaker', $plain('Star Trek: Voyager - 001 - The Caretaker'));
        $this->assertSame('Homecoming', $plain('Star Trek: Voyager: Homecoming'));
        $this->assertSame('Captain Proton: Defender of the Earth', $plain('Star Trek: Voyager - 024 - Captain Proton: Defender of the Earth'));
        $this->assertSame('The Final Empire', $plain('Mistborn: The Final Empire', 'Mistborn'));
        $this->assertSame('The Final Empire', $plain('Mistborn 1: The Final Empire', 'Mistborn'));
        $this->assertSame('Witches Abroad', $plain('Discworld 12 - Witches Abroad', 'Discworld'));
        $this->assertSame("Abaddon's Gate", $plain("The Expanse \u{2013} Book 3: Abaddon's Gate", 'The Expanse'));
        // The series' name spelled without its punctuation.
        $this->assertSame('Homecoming', $plain('Star Trek Voyager: Homecoming'));
    }

    public function test_a_trailing_note_and_a_story_arc_are_taken_off_too(): void
    {
        $plain = fn(string $title) => SeriesPage::plainTitle($title, self::VOYAGER);

        $this->assertSame('The Garden', $plain('The Garden: Star Trek Voyager #11'));
        $this->assertSame('The Eternal Tide', $plain('Star Trek: Voyager - 041 - The Eternal Tide (Star Trek: Voyager)'));
        $this->assertSame('The Final Fury', $plain('Star Trek: Voyager - 009 - Invasion! 4 - The Final Fury'));
        $this->assertSame('Cloak And Dagger', $plain('Star Trek: Voyager - 025 - Dark Matters 1 - Cloak And Dagger'));
        $this->assertSame(
            'Her Klingon Soul: Star Trek Voyager: Day of Honor #3',
            $plain('Star Trek: Voyager: Day of Honor #3: Her Klingon Soul: Star Trek Voyager: Day of Honor #3'),
        );
        // An arc's number with no title after it stays.
        $this->assertSame('Spirit Walk 1', $plain('Star Trek: Voyager - 032 - Spirit Walk 1'));
    }

    public function test_a_title_that_only_starts_like_the_series_stays(): void
    {
        foreach ([
            ['Dune', 'Dune'],
            ['Dune Messiah', 'Dune'],
            ['Chapterhouse: Dune', 'Dune'],
            ['Dune: Part Two', 'Dune'],
            ['Spider-Man', 'Spider'],
            ['Summoner 2', 'Summoner'],
            ['Dungeon Defense - Volume 02', 'Dungeon Defense'],
            ['Dungeon Defense, Vol. 2', 'Dungeon Defense'],
            ['Skyward Flight: the Collection', 'Skyward'],
            ['Harry Potter and the Cursed Child', 'Harry Potter'],
            ['The Way of Kings', 'The Stormlight Archive'],
            ['Star Trek: Voyager: Homecoming', null],
            ['Star Trek: Voyager: Homecoming', ''],
        ] as [$title, $series]) {
            $this->assertSame($title, SeriesPage::plainTitle($title, $series), $title);
        }
    }

    public function test_voyagers_books_are_matched_by_their_own_titles(): void
    {
        // Hardcover's order, the library's titles and numbers (a cut of the live page).
        $catalogue = [
            self::listed(1, 'Caretaker', 'L. A. Graf'),
            self::listed(9, 'The Final Fury', 'Dafydd ab Hugh'),
            self::listed(10, 'Bless the Beasts', 'Karen Haber'),
            self::listed(11, 'The Garden: Star Trek Voyager #11', 'Melissa Scott'),
            self::listed(12, 'Chrysalis', 'David Niall Wilson'),
            self::listed(19, 'Cloak and Dagger', 'Christie Golden'),
            self::listed(22, 'Flashback', 'Diane Carey'),
            self::listed(26, 'Mosaic', 'Jeri Taylor'),
            self::listed(27, 'Star Trek: Voyager: Day of Honor #3: Her Klingon Soul: Star Trek Voyager: Day of Honor #3', 'Michael Jan Friedman'),
            self::listed(34, 'Star Trek: Voyager: Homecoming', 'Christie Golden'),
            self::listed(35, 'The Farther Shore', 'Christie Golden'),
            self::listed(39, 'Star Trek: Voyager: String Theory #2: Fusion: Voyager: String Theory #2: Fusion', 'Kirsten Beyer'),
        ];
        $library = [
            [1, 'The Caretaker', 'L. A. Graf'],
            [9, 'Invasion! 4 - The Final Fury', 'Dafydd Ab Hugh'],
            [10, 'Mosaic', 'Jeri Taylor'],
            [11, 'Flashback', 'Diane Carey'],
            [12, 'Bless the Beasts', 'Karen Haber'],
            [13, 'The Garden', 'Melissa Scott'],
            [14, 'Chrysalis', 'David Niall Wilson'],
            [16, 'Day of Honor 3 - Her Klingon Soul', 'Michael Jan Friedman'],
            [25, 'Dark Matters 1 - Cloak And Dagger', 'Christie Golden'],
            [30, 'Homecoming', 'Christie Golden'],
            [31, 'The Farther Shore', 'Christie Golden'],
            [36, 'String Theory 2 - Fusion', 'Kirsten Beyer'],
        ];
        $units = array_map(fn(array $b) => self::work(sprintf('Star Trek: Voyager - %03d - %s', $b[0], $b[1]), (float) $b[0], $b[2]), $library);

        // Without the series' name every book led by it resembles the three entries led by it.
        [$assigned, $left] = SeriesPage::assign($catalogue, $units);
        $this->assertNotSame([], $left);

        [$assigned, $left, $librarys] = SeriesPage::assign($catalogue, $units, self::VOYAGER);
        $this->assertSame([], $left);
        $this->assertFalse($librarys);
        // Each entry has the one work of its title: the units are in the catalogue's order but for these.
        $titleOf = fn(int $i) => preg_replace('/^.* - \d+ - /', '', $units[$assigned[$i][0]]['titles'][0]);
        $this->assertSame('The Caretaker', $titleOf(0));
        $this->assertSame('Invasion! 4 - The Final Fury', $titleOf(1));
        $this->assertSame('Bless the Beasts', $titleOf(2));
        $this->assertSame('The Garden', $titleOf(3));
        $this->assertSame('Chrysalis', $titleOf(4));
        $this->assertSame('Dark Matters 1 - Cloak And Dagger', $titleOf(5));
        $this->assertSame('Flashback', $titleOf(6));
        $this->assertSame('Mosaic', $titleOf(7));
        $this->assertSame('Day of Honor 3 - Her Klingon Soul', $titleOf(8));
        $this->assertSame('Homecoming', $titleOf(9));
        $this->assertSame('The Farther Shore', $titleOf(10));
        $this->assertSame('String Theory 2 - Fusion', $titleOf(11));

        // The page: the catalogue's rows and numbers, every one in the library, none twice.
        $rows = SeriesPage::entries($catalogue, $units, self::VOYAGER);
        $this->assertCount(12, $rows);
        $this->assertSame([1.0, 9.0, 10.0, 11.0, 12.0, 19.0, 22.0, 26.0, 27.0, 34.0, 35.0, 39.0], array_column($rows, 'position'));
        $this->assertSame(array_fill(0, 12, true), array_column($rows, 'in_library'));
        $this->assertSame('Bless the Beasts', $rows[2]['title']);
        // The titles shown are the catalogue's, as they are.
        $this->assertSame('Star Trek: Voyager: Homecoming', $rows[9]['title']);
    }

    public function test_the_same_whole_title_is_found_under_the_series_name(): void
    {
        // Rule 1b: the catalogue's record names another author of the same surname.
        $catalogue = [self::listed(17, 'The Road to Dune', 'Kevin J. Herbert')];
        $units = [self::work('Dune: The Road to Dune', 17.0, 'Frank Herbert')];

        $this->assertSame([], SeriesPage::sameWholeTitle($catalogue, $units, [], [0]));
        $this->assertSame([0 => 0], SeriesPage::sameWholeTitle($catalogue, $units, [], [0], 'Dune'));
    }

    public function test_what_follows_the_name_must_be_a_title(): void
    {
        // A description after the number is no title; number words alone are one.
        $this->assertSame('Defiance of the Fall 2: A LitRPG Adventure', SeriesPage::plainTitle('Defiance of the Fall 2: A LitRPG Adventure', 'Defiance of the Fall'));
        $this->assertSame('Mage Errant: An Epic Fantasy Saga', SeriesPage::plainTitle('Mage Errant: An Epic Fantasy Saga', 'Mage Errant'));
        $this->assertSame('Dune: 1 of 2', SeriesPage::plainTitle('Dune: 1 of 2', 'Dune'));
        $this->assertSame('Dune: IV', SeriesPage::plainTitle('Dune: IV', 'Dune'));
        $this->assertSame('Seven of Nine', SeriesPage::plainTitle('Star Trek: Voyager - 020 - Seven of Nine', self::VOYAGER));
        $this->assertSame('A New Life', SeriesPage::plainTitle('Supreme Magus: A New Life', 'Supreme Magus'));
    }

    public function test_a_title_without_the_series_name_is_still_the_entrys_whole_title(): void
    {
        // The library's "Supreme Magus" is the catalogue's "Supreme Magus: A New Life", as before.
        $catalogue = [self::listed(1, 'Supreme Magus: A New Life', 'Legion20'), self::listed(2, 'Supreme Magus: Volume 2', 'Legion20')];
        [$assigned, $left] = SeriesPage::assign($catalogue, [self::work('Supreme Magus', 1.0, 'Legion20')], 'Supreme Magus');
        $this->assertSame([0 => [0]], $assigned);
        $this->assertSame([], $left);
    }

    public function test_the_best_match_has_its_entry_before_a_lookalike(): void
    {
        // "Forever Peace" resembles "Forever Free" and comes first in the library.
        $catalogue = [self::listed(1, 'The Forever War', 'Joe Haldeman'), self::listed(2, 'Forever Free', 'Joe Haldeman')];
        $units = [
            self::work('The Forever War', 1.0, 'Joe Haldeman'),
            self::work('Forever Peace', 2.0, 'Joe Haldeman'),
            self::work('Forever Free', 3.0, 'Joe Haldeman'),
        ];
        [$assigned, $left] = SeriesPage::assign($catalogue, $units);
        $this->assertSame([0 => [0], 1 => [2]], $assigned);
        $this->assertSame([1], $left);
    }

    public function test_an_author_field_naming_several_people_shares_a_person(): void
    {
        $catalogue = [self::listed(5, 'Caretaker', 'L. A. Graf'), self::listed(6, 'Caretaker Two', 'Someone Else')];
        $catalogue[0]['authors'][] = 'Michael Piller';
        $units = [self::work('Star Trek: Voyager - 001 - The Caretaker', 1.0, 'L. A. Graf, Michael Piller, Jeri Taylor, Rick Berman')];

        $this->assertSame([0 => [0]], SeriesPage::assign($catalogue, $units, self::VOYAGER)[0]);
        // Another author's book of that title is not it.
        $units[0]['authors'] = ['Jane Doe'];
        $this->assertSame([], SeriesPage::assign($catalogue, $units, self::VOYAGER)[0]);
    }

    private static function work(string $title, ?float $index, string $author): array
    {
        return ['novel' => new Novel(['name' => $title]), 'audiobooks' => [], 'titles' => [$title], 'authors' => [$author], 'series_index' => $index];
    }

    private static function listed(float $position, string $title, string $author): array
    {
        return ['position' => $position, 'title' => $title, 'authors' => [$author]];
    }
}
