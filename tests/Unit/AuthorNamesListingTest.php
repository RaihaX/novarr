<?php

namespace Tests\Unit;

use App\Books\AuthorNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** App\Books\AuthorNames::listed() (the people of an author field, for headings) and listingKey(). Pure. */
class AuthorNamesListingTest extends TestCase
{
    public static function fields(): array
    {
        return [
            'one person' => ['Brandon Sanderson', ['Brandon Sanderson']],
            'Calibre\'s list' => ['Michael Anderle, Ts Paul', ['Michael Anderle', 'Ts Paul']],
            'initials in a list' => ['B. V. Larson, David Vandyke', ['B. V. Larson', 'David Vandyke']],
            'three of one word each' => ['Ada, Bo, Cy', ['Ada', 'Bo', 'Cy']],
            'surname first' => ['King, Stephen', ['Stephen King']],
            'surname first, initials' => ['Tolkien, J.R.R.', ['J.R.R. Tolkien']],
            'surname first, spaced initials' => ['Tolkien, J. R. R.', ['J. R. R. Tolkien']],
            'a hyphenated surname first' => ['Smith-Jones, Anna', ['Anna Smith-Jones']],
            'one word, then a full name' => ['Pirateaba, Ada Wren', ['Pirateaba', 'Ada Wren']],
            'surname first, twice' => ['King, Stephen; Straub, Peter', ['Stephen King', 'Peter Straub']],
            'a suffix after a comma' => ['Martin Luther King, Jr.', ['Martin Luther King Jr.']],
            'a suffix, then another person' => ['Martin Luther King, Jr., Ada Wren', ['Martin Luther King Jr.', 'Ada Wren']],
            'a suffix alone' => ['Jr., Ada Wren', ['Ada Wren']],
            'every separator' => ['Ada Wren & Bo Lark; Cy Finch / Di Heron and Ed Swift', ['Ada Wren', 'Bo Lark', 'Cy Finch', 'Di Heron', 'Ed Swift']],
            'and inside a name' => ['Andy Sandover', ['Andy Sandover']],
            'an entity' => ['Ada Wren &amp; Bo Lark', ['Ada Wren', 'Bo Lark']],
            'a bracketed role' => ['Stephen Fry (Narrator), J.K. Rowling [Editor]', ['Stephen Fry', 'J.K. Rowling']],
            'inner whitespace' => ["  Ada \t  Wren ", ['Ada Wren']],
            'the same person twice' => ['B.V. Larson, BV Larson, Ada Wren', ['B.V. Larson', 'Ada Wren']],
            'an unknown among them' => ['Ada Wren; Various', ['Ada Wren']],
            'nobody' => ['Various Authors', []],
            'n/a' => ['N/A', []],
            'only punctuation' => ['—, ,', []],
            'a name in another script' => ['刘慈欣, Ken Liu', ['刘慈欣', 'Ken Liu']],
            'two names in another script' => ['刘慈欣; 村上 春樹', ['刘慈欣', '村上 春樹']],
            'empty' => ['  ', []],
            'null' => [null, []],
        ];
    }

    #[DataProvider('fields')]
    public function test_the_people_a_field_names(?string $field, array $expected): void
    {
        $this->assertSame($expected, AuthorNames::listed($field));
    }

    public static function keys(): array
    {
        return [
            ['Aer-Ki Jyr', 'aer ki jyr'],
            ['Aer-ki Jyr', 'aer ki jyr'],
            ['B.V. Larson', 'bv larson'],
            ['B. V. Larson', 'bv larson'],
            ['BV Larson', 'bv larson'],
            ['Ts Paul', 'ts paul'],
            ['TS Paul', 'ts paul'],
            ['T.S. Paul', 'ts paul'],
            ['Stanisław Lem', 'stanislaw lem'],
            ['Martin Luther King Jr.', 'martin luther king'],
            ['Martin Luther King', 'martin luther king'],
            ['Kevin J. Anderson', 'kevin j anderson'],
            ['John Smith', 'john smith'],
            ['J. Smith', 'j smith'],
            ['Jr.', 'jr'],
            // A title page in capitals: two or three capitals are not read as initials here.
            ['AER-KI JYR', 'aer ki jyr'],
            ['URSULA K. LE GUIN', 'ursula k le guin'],
            ['Ursula K. Le Guin', 'ursula k le guin'],
            ['TOM CLANCY', 'tom clancy'],
            // No Latin reading: the name itself.
            ['刘慈欣', '刘慈欣'],
            ['村上  春樹', '村上 春樹'],
            ['Лев Толстой', 'lev tolstoi'],
            ['—', ''],
            ['', ''],
        ];
    }

    #[DataProvider('keys')]
    public function test_the_key_spellings_share(string $person, string $key): void
    {
        $this->assertSame($key, AuthorNames::listingKey($person));
    }
}
