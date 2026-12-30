<?php

namespace Tests\Unit;

use App\Books\SplitEditions;
use Tests\TestCase;

/** Which titles and series are only a book sold in parts (SplitEditions), on titles Hardcover really lists. */
class SplitEditionsTest extends TestCase
{
    private static function series(string $name, array $titles): array
    {
        return ['name' => $name, 'entries' => array_map(fn(string $title) => ['title' => $title], $titles)];
    }

    private static function unit(string $title): array
    {
        return ['titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null];
    }

    public function test_a_parts_title_names_its_whole_book(): void
    {
        $this->assertSame('House of Earth and Blood', SplitEditions::wholeOf('House of Earth and Blood (Split Volume), Part 1 of 2'));
        $this->assertSame('A Court of Mist and Fury', SplitEditions::wholeOf('A Court of Mist and Fury (Split Edition), Part 2 of 2'));
        $this->assertSame('Crown of Midnight', SplitEditions::wholeOf('Crown of Midnight: Part 1'));
        $this->assertSame('The Way of Kings', SplitEditions::wholeOf('The Way of Kings, Part 2'));
        $this->assertNull(SplitEditions::wholeOf('House of Earth and Blood'));
        $this->assertNull(SplitEditions::wholeOf('White Sand, Vol. 1'));
        $this->assertNull(SplitEditions::wholeOf('Days of Future Past - Part 1: Past Tense'));
        $this->assertNull(SplitEditions::wholeOf('Elantris (1 of 3) [Dramatized Adaptation]'), 'a recording is another work');
    }

    public function test_a_series_name_that_says_split(): void
    {
        foreach (['Crescent City (Split Volumes)', 'Throne of Glass Spilt Editions', 'The Stormlight Archive (Split Volume Edition)',
            'Mockingjay: split edition', 'Harry Potter Korean Split-Volume'] as $name) {
            $this->assertTrue(SplitEditions::isSplitName($name), $name);
        }
        foreach (['Crescent City', 'Split', 'The Split Worlds'] as $name) {
            $this->assertFalse(SplitEditions::isSplitName($name), $name);
        }
    }

    public function test_a_split_series_is_an_edition_of_the_one_it_is_named_after_or_whose_book_can_be_had_whole(): void
    {
        $whole = self::series('Throne of Glass', ['Crown of Midnight', 'Heir of Fire']);
        $spilt = self::series('Throne of Glass Spilt Editions', ['Crown of Midnight: Part 1', 'Hæbets tårn']);
        $mocking = self::series('Mockingjay: split edition', ['Mockingjay: Part 1']);
        $hammer = self::series("Lucifer's Hammer (Split Volumes)", ["Lucifer's Hammer, Part 1 of 2", "Lucifer's Hammer, Part 2 of 2"]);

        $split = new SplitEditions([], [], [$whole, $spilt, $mocking, $hammer]);
        $this->assertFalse($split->isEdition($whole));
        $this->assertTrue($split->isEdition($spilt));
        $this->assertFalse($split->isEdition($mocking), 'nothing else lists Mockingjay here');
        $this->assertFalse($split->isEdition($hammer), 'its halves are all there is');

        $split = new SplitEditions([self::unit("Lucifer's Hammer")], ['Hunger Games'], [$mocking, $hammer, self::series('The Hunger Games', ['Mockingjay'])]);
        $this->assertTrue($split->isEdition($mocking));
        $this->assertTrue($split->isEdition($hammer), 'the library has it whole');

        $this->assertTrue((new SplitEditions([], ['Throne of Glass'], [$spilt]))->isEdition($spilt), 'named after a series of the library');
    }

    public function test_a_part_goes_only_when_its_whole_book_is_somewhere(): void
    {
        $realms = self::series('Ten Realms', ['The Fifth Realm', 'The Sixth Realm, Part 1', 'The Sixth Realm, Part 2']);

        $this->assertFalse((new SplitEditions([], [], [$realms]))->isPart('The Sixth Realm, Part 1'));
        $this->assertTrue((new SplitEditions([self::unit('The Sixth Realm')], [], [$realms]))->isPart('The Sixth Realm, Part 1'));
        $this->assertFalse((new SplitEditions([self::unit('The Sixth Realm')], [], [$realms]))->isPart('The Sixth Realm'));
        $this->assertFalse((new SplitEditions([self::unit('The Sixth Realm, Part 2')], [], [$realms]))->isPart('The Sixth Realm, Part 1'));
    }

    public function test_the_library_holds_a_part_or_the_whole_book(): void
    {
        $this->assertTrue(SplitEditions::isHeldPart(self::unit('Dune: Part 1 of 2')));
        $this->assertFalse(SplitEditions::isHeldPart(self::unit('Dune')));
        $this->assertFalse(SplitEditions::isHeldPart(null));
    }
}
