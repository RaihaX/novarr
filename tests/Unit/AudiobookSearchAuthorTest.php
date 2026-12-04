<?php

namespace Tests\Unit;

use App\Audiobooks\AudiobookEnricher;
use App\Books\BookLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AudiobookEnricher::searchAuthor() (the author an Audible search uses),
 * repairTitle() (a title without its track number) and
 * BookLookup::sameAuthor(). Pure.
 */
class AudiobookSearchAuthorTest extends TestCase
{
    public static function authors(): array
    {
        return [
            'a person' => ['Brandon Sanderson', 'Brandon Sanderson'],
            'trimmed' => ['  Brandon Sanderson ', 'Brandon Sanderson'],
            'a bracketed note' => ['Michael J. Sullivan (Rise and Fall)', 'Michael J. Sullivan'],
            'a square-bracketed note' => ['Megan Whalen Turner [Queen\'s Thief]', 'Megan Whalen Turner'],
            'two notes' => ['Brent Weeks (Lightbringer) [Dramatized]', 'Brent Weeks'],
            'a publisher' => ['GraphicAudio', null],
            'a publisher spelled apart' => ['Graphic Audio', null],
            'a placeholder' => ['Various Artists', null],
            'a placeholder in capitals' => ['VARIOUS', null],
            'punctuation ignored' => ['N/A', null],
            'an ampersand' => ['Simon & Schuster Audio', null],
            'a publisher with a note' => ['Recorded Books (2019)', null],
            'nothing' => ['', null],
            'null' => [null, null],
            'only a note' => ['(unknown)', null],
            'a publisher inside a name is kept' => ['Audible Smith', 'Audible Smith'],
            // GraphicAudio's releases: the publisher outside, the author in the brackets.
            'the author in a publisher\'s brackets' => ['GraphicAudio [Michael J.Sullivan]', 'Michael J.Sullivan'],
            'spelled apart, in round brackets' => ['Graphic Audio (Michael J. Sullivan)', 'Michael J. Sullivan'],
            'a publisher with a note about the release' => ['GraphicAudio [Dramatized Adaptation]', null],
            'a publisher with a cast note' => ['GraphicAudio (Full Cast)', null],
            'a publisher with one word' => ['GraphicAudio [Sullivan]', null],
            'a publisher in a publisher\'s brackets' => ['GraphicAudio [Recorded Books]', null],
            'the person outside wins' => ['Michael J. Sullivan [GraphicAudio]', 'Michael J. Sullivan'],
        ];
    }

    #[DataProvider('authors')]
    public function test_the_search_author(?string $author, ?string $expected): void
    {
        $this->assertSame($expected, AudiobookEnricher::searchAuthor($author));
    }

    public static function titles(): array
    {
        return [
            'a track number' => ['02 Farilane', 'Farilane'],
            'a track number and a dash' => ['01 - The Black Prism', 'The Black Prism'],
            'a track number and a dot' => ['3. Oathbringer', 'Oathbringer'],
            'a trailing number' => ['Skyward 01', 'Skyward'],
            'both' => ['01 Black Prism 01', 'Black Prism'],
            'nothing to remove' => ['Farilane', null],
            'a year is not a track number' => ['1984', null],
            'a number in the middle' => ['Catch 22 Again', null],
            'too few letters left' => ['01 X', null],
        ];
    }

    #[DataProvider('titles')]
    public function test_a_title_without_its_track_number(string $title, ?string $expected): void
    {
        $this->assertSame($expected, AudiobookEnricher::repairTitle($title));
    }

    public function test_the_same_author_needs_someone_on_both_sides(): void
    {
        $this->assertTrue(BookLookup::sameAuthor(['Brandon Sanderson'], ['Brandon Sanderson']));
        $this->assertTrue(BookLookup::sameAuthor(['Mary Shelley'], ['Mary Wollstonecraft Shelley']), 'the same surname');
        $this->assertTrue(BookLookup::sameAuthor(['Someone', 'Claudia Gray'], ['Claudia Gray']), 'one pair is enough');
        $this->assertFalse(BookLookup::sameAuthor(['Brandon Sanderson'], ['Brent Weeks']));
        $this->assertFalse(BookLookup::sameAuthor([], ['Brent Weeks']));
        $this->assertFalse(BookLookup::sameAuthor(['Brent Weeks'], []));
        // sameTitleAndAuthor() keeps its rule: an author missing on one side does not count against it.
        $this->assertTrue(BookLookup::sameTitleAndAuthor('The Black Prism', [], 'The Black Prism', ['Brent Weeks']));
        $this->assertFalse(BookLookup::sameTitleAndAuthor('The Black Prism', ['Someone Else'], 'The Black Prism', ['Brent Weeks']));
    }
}
