<?php

namespace Tests\Unit;

use App\Novel;
use App\Services\DuplicateSeries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A book's trailing series note (DuplicateSeries::splitNote(),
 * isSeriesNote() and match()'s series-note pass): "Return of the Thief
 * (Queen's Thief Book 6)" is the library's "Return of the Thief" when the
 * note is a series note for it and the authors do not contradict; books
 * only, one side only, never similarity.
 */
class DuplicateSeriesNoteTest extends TestCase
{
    use RefreshDatabase;

    // --- splitNote() ---------------------------------------------------------

    public static function notes(): array
    {
        return [
            'round brackets' => ["Return of the Thief (Queen's Thief Book 6)", ['title' => 'Return of the Thief', 'note' => "Queen's Thief Book 6"]],
            'square brackets' => ['Dune [Dune #1]', ['title' => 'Dune', 'note' => 'Dune #1']],
            'spaces around' => ['  The Way of Kings  ( The Stormlight Archive, 1 )  ', ['title' => 'The Way of Kings', 'note' => 'The Stormlight Archive, 1']],
            'only the last one' => ['Title (One) (Book 2)', ['title' => 'Title (One)', 'note' => 'Book 2']],
            'no note' => ['Return of the Thief', null],
            'not at the end' => ['Title (Book 2): A Subtitle', null],
            'empty note' => ['Title ()', null],
            'nothing before it' => ['(Book 2)', null],
            'curly braces are not a note' => ['Title {Book 2}', null],
        ];
    }

    #[DataProvider('notes')]
    public function testSplitNote(string $title, ?array $expected): void
    {
        $this->assertSame($expected, DuplicateSeries::splitNote($title));
    }

    // --- isSeriesNote() ------------------------------------------------------

    public static function seriesNotes(): array
    {
        return [
            'book n' => ["Queen's Thief Book 6", null, true],
            'bk.' => ['Bk. 2', null, true],
            'volume' => ['Volume 3', null, true],
            'vol' => ['Vol 1', null, true],
            'part' => ['Part 2', null, true],
            'hash' => ['#1', null, true],
            'series hash' => ['Dune #1', null, true],
            'trailing comma number' => ['The Stormlight Archive, 1', null, true],
            'decimal position' => ['Book 2.5', null, true],
            'series name' => ['Tales of the Frostborn Short Story', 'Frostborn', true],
            'series name, the and case' => ['the QUEENS thief', "The Queen's Thief", true],
            'a novel' => ['A Novel', null, true],
            'a novel, case' => ['a novel', null, true],
            'a year' => ['2019', null, false],
            'a year with a series' => ['2019', 'Frostborn', false],
            'another series' => ['Tales of the Frostborn', 'Mistborn', false],
            'series too short' => ['Tales of the Ox', 'Ox', false],
            'no number, no series' => ['Collector\'s Edition', null, false],
            'a novel of something' => ['A Novel of the Frostborn', null, false],
            'bookshop is not book' => ['Bookshop 2', null, false],
            'empty' => ['  ', 'Frostborn', false],
        ];
    }

    #[DataProvider('seriesNotes')]
    public function testIsSeriesNote(string $note, ?string $series, bool $expected): void
    {
        $this->assertSame($expected, DuplicateSeries::isSeriesNote($note, $series));
    }

    // --- match() -------------------------------------------------------------

    private function book(string $name, ?string $author = 'Megan Whalen Turner', ?string $series = null, string $medium = Novel::MEDIUM_BOOK): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'series' => $series, 'status' => 1, 'group_id' => 1,
            'medium' => $medium, 'translator_url' => 'book://library/' . sha1($name . uniqid()),
        ]);
    }

    private function match(?string $medium, string $title, ?string $author = null): ?array
    {
        $duplicates = app(DuplicateSeries::class);

        return $duplicates->match($duplicates->index(), $medium, [$title], null, $author);
    }

    public function testACatalogueTitleWithASeriesNoteIsTheBareLibraryBook(): void
    {
        $book = $this->book('Return of the Thief', series: "The Queen's Thief");

        $this->assertSame(['id' => $book->id, 'by' => DuplicateSeries::BY_TITLE],
            $this->match(Novel::MEDIUM_BOOK, "Return of the Thief (Queen's Thief Book 6)", 'Megan Whalen Turner'));
        $this->assertSame($book->id, $this->match(Novel::MEDIUM_BOOK, 'Return of the Thief [Book 6]', 'M. W. Turner')['id'] ?? null);
    }

    public function testABareTitleIsTheLibraryBookWithASeriesNote(): void
    {
        $book = $this->book("Return of the Thief (Queen's Thief Book 6)");

        $this->assertSame(['id' => $book->id, 'by' => DuplicateSeries::BY_TITLE],
            $this->match(Novel::MEDIUM_BOOK, 'Return of the Thief', 'Megan Whalen Turner'));
    }

    public function testAContradictingAuthorStaysApart(): void
    {
        $this->book('Return of the Thief');
        $this->book('The Way of Kings (The Stormlight Archive, 1)', 'Brandon Sanderson');

        $this->assertNull($this->match(Novel::MEDIUM_BOOK, "Return of the Thief (Queen's Thief Book 6)", 'Stephen King'));
        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'The Way of Kings', 'Stephen King'));
    }

    public function testAnUnknownAuthorOnEitherSideMatches(): void
    {
        $bare = $this->book('Return of the Thief', null);
        $noted = $this->book('The Way of Kings (The Stormlight Archive, 1)', 'Brandon Sanderson');

        $this->assertSame($bare->id, $this->match(Novel::MEDIUM_BOOK, "Return of the Thief (Queen's Thief Book 6)", 'Megan Whalen Turner')['id'] ?? null);
        $this->assertSame($noted->id, $this->match(Novel::MEDIUM_BOOK, 'The Way of Kings', null)['id'] ?? null);
        $this->assertSame($noted->id, $this->match(Novel::MEDIUM_BOOK, 'The Way of Kings', 'Unknown')['id'] ?? null);
    }

    public function testAYearIsNotASeriesNote(): void
    {
        $this->book('Title', 'Ann Author');
        $this->book('Other (2019)', 'Ann Author');

        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'Title (2019)', 'Ann Author'));
        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'Other', 'Ann Author'));
    }

    public function testTwoDifferentNotesStayApart(): void
    {
        $this->book('X (Book 1)', 'Ann Author');

        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'X (Book 2)', 'Ann Author'));
        // The same note is the exact title, as ever.
        $this->assertNotNull($this->match(Novel::MEDIUM_BOOK, 'X (Book 1)', 'Ann Author'));
    }

    public function testOtherMediaAndANullMediumDoNotUseIt(): void
    {
        $this->book('Solo Leveling', 'Chugong', medium: Novel::MEDIUM_MANGA);
        $this->book('Shadow Slave', 'Guiltythree', medium: Novel::MEDIUM_NOVEL);
        $this->book('Return of the Thief');

        $this->assertNull($this->match(Novel::MEDIUM_MANGA, 'Solo Leveling (Book 2)', 'Chugong'));
        $this->assertNull($this->match(Novel::MEDIUM_NOVEL, 'Shadow Slave (Book 1)', 'Guiltythree'));
        $this->assertNull($this->match(Novel::MEDIUM_COMIC, 'Return of the Thief (Book 6)'));
        $this->assertNull($this->match(null, 'Return of the Thief (Book 6)'));
        // A manga's numbered title never reaches a book of that name either.
        $this->assertNull($this->match(Novel::MEDIUM_MANGA, 'Return of the Thief (Book 6)'));
    }

    public function testANoteNamingTheSeries(): void
    {
        $book = $this->book('The Lost Tower', 'Jonathan Moeller', 'Frostborn');
        $this->book('The Iron Gate', 'Jonathan Moeller', 'Ironborn');

        $this->assertSame($book->id, $this->match(Novel::MEDIUM_BOOK, 'The Lost Tower (Tales of the Frostborn Short Story)', 'Jonathan Moeller')['id'] ?? null);
        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'The Iron Gate (Tales of the Frostborn Short Story)', 'Jonathan Moeller'),
            'another series named, no number');
    }

    public function testANovelNote(): void
    {
        $bare = $this->book('Piranesi', 'Susanna Clarke');
        $noted = $this->book('Circe (A Novel)', 'Madeline Miller');

        $this->assertSame($bare->id, $this->match(Novel::MEDIUM_BOOK, 'Piranesi (A Novel)', 'Susanna Clarke')['id'] ?? null);
        $this->assertSame($noted->id, $this->match(Novel::MEDIUM_BOOK, 'Circe', 'Madeline Miller')['id'] ?? null);
    }

    public function testTheLowestQualifyingIdWins(): void
    {
        $this->book('Return of the Thief', 'Someone Else');
        $first = $this->book('Return of the Thief', 'Megan Whalen Turner');
        $this->book('Return of the Thief', 'Megan Whalen Turner');

        $this->assertSame($first->id, $this->match(Novel::MEDIUM_BOOK, 'Return of the Thief (Book 6)', 'Megan Whalen Turner')['id'] ?? null,
            'the other author is skipped, then the lowest id');
    }

    public function testTheExactTitleStillComesFirst(): void
    {
        $noted = $this->book('Return of the Thief (Book 6)');
        $exact = $this->book('Return of the Thief');

        $this->assertSame($exact->id, $this->match(Novel::MEDIUM_BOOK, 'Return of the Thief')['id'] ?? null);
        $this->assertSame($noted->id, $this->match(Novel::MEDIUM_BOOK, 'Return of the Thief (Book 6)')['id'] ?? null);
    }

    public function testAPublicationTagIsNotASeriesNote(): void
    {
        $book = $this->book('Dune (Novel)', 'Frank Herbert');

        // "Dune (Novel)" is plain "Dune" (TAGS), so a numbered note still reaches it.
        $this->assertSame($book->id, $this->match(Novel::MEDIUM_BOOK, 'Dune (Dune #1)', 'Frank Herbert')['id'] ?? null);
        $this->assertSame($book->id, $this->match(Novel::MEDIUM_BOOK, 'Dune', 'Frank Herbert')['id'] ?? null);
    }

    public function testRemovedBooksNeverMatch(): void
    {
        $this->book('Return of the Thief')->delete();

        $this->assertNull($this->match(Novel::MEDIUM_BOOK, 'Return of the Thief (Book 6)'));
    }
}
