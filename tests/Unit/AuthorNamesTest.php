<?php

namespace Tests\Unit;

use App\Books\AuthorNames;
use App\Books\BookLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** App\Books\AuthorNames::compatible() (does an author contradict another?) and BookLookup::fullDate(). Pure. */
class AuthorNamesTest extends TestCase
{
    public static function compatible(): array
    {
        return [
            'the same' => ['Brandon Sanderson', 'Brandon Sanderson'],
            'case and accents' => ['GABRIEL GARCÍA MÁRQUEZ', 'gabriel garcia marquez'],
            'initials with dots' => ['J. R. R. Tolkien', 'JRR Tolkien'],
            'surname first' => ['Tolkien, J.R.R.', 'J. R. R. Tolkien'],
            'an initial and a name' => ['J. Tolkien', 'John Ronald Reuel Tolkien'],
            'a name cut short' => ['Rob Jordan', 'Robert Jordan'],
            'no given name' => ['Tolkien', 'J.R.R. Tolkien'],
            'one of a list' => ['Brandon Sanderson, Janci Patterson', 'Janci Patterson'],
            'lists with & and "and"' => ['Terry Pratchett & Neil Gaiman', 'Neil Gaiman and Terry Pratchett'],
            'a semicolon list' => ['Ada Wren; Bo Lark', 'Bo Lark'],
            'surname first in a list' => ['Sanderson, Brandon', 'Brandon Sanderson'],
            'a suffix' => ['Martin Luther King Jr.', 'Martin Luther King'],
            'a bracketed role' => ['Stephen Fry (Narrator), J.K. Rowling', 'Joanne Rowling'],
            'empty' => ['', 'Ada Wren'],
            'null' => [null, 'Ada Wren'],
            'both empty' => [null, '  '],
            'unknown' => ['Unknown', 'Ada Wren'],
            'various' => ['Various Authors', 'Ada Wren'],
            'only punctuation' => ['—', 'Ada Wren'],
        ];
    }

    #[DataProvider('compatible')]
    public function test_compatible_authors(?string $a, ?string $b): void
    {
        $this->assertTrue(AuthorNames::compatible($a, $b));
        $this->assertTrue(AuthorNames::compatible($b, $a), 'either way round');
    }

    public static function contradicting(): array
    {
        return [
            'another surname' => ['Ada Wren', 'Bo Lark'],
            'the same first name' => ['Stephen King', 'Stephen Fry'],
            'another first name' => ['John Smith', 'Jane Smith'],
            'another initial' => ['J. Smith', 'K. Smith'],
            'lists with nobody in common' => ['Terry Pratchett, Neil Gaiman', 'Brandon Sanderson & Robert Jordan'],
        ];
    }

    #[DataProvider('contradicting')]
    public function test_contradicting_authors(string $a, string $b): void
    {
        $this->assertFalse(AuthorNames::compatible($a, $b));
        $this->assertFalse(AuthorNames::compatible($b, $a), 'either way round');
    }

    public static function dates(): array
    {
        return [
            ['2027-03-12', '2027-03-12'],
            ['2027-3-5', '2027-03-05'],
            ['2027-03-12T07:00:00Z', '2027-03-12'],
            ['2027-03-12 00:00:00', '2027-03-12'],
            ['March 12, 2027', '2027-03-12'],
            ['Mar 12, 2027', '2027-03-12'],
            ['12 March 2027', '2027-03-12'],
            ['12 Mar 2027', '2027-03-12'],
            ['March 12th, 2027', '2027-03-12'],
            ['2027', null],
            ['2027-03', null],
            ['March 2027', null],
            ['2027-02-30', null],
            ['February 30, 2027', null],
            ['soon', null],
            ['', null],
            [null, null],
        ];
    }

    #[DataProvider('dates')]
    public function test_only_a_full_date_is_a_release_date(?string $date, ?string $expected): void
    {
        $this->assertSame($expected, BookLookup::fullDate($date));
    }
}
