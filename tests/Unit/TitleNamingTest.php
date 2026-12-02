<?php

namespace Tests\Unit;

use App\Books\TitleNaming;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The library's naming (App\Books\TitleNaming::split()): a series note
 * written into a title comes off it, and what it named is returned as the
 * series and number; everything else stays a title.
 */
class TitleNamingTest extends TestCase
{
    /** [title, known series, expected title, series, index]; '=' = the title unchanged. */
    public static function titles(): array
    {
        return [
            // The required table.
            'colon, novella' => ['Evershore: Skyward Flight: Novella 3', null, 'Evershore', 'Skyward Flight', 3.0],
            'colon, comma book' => ['ReDawn: Skyward Flight, Book 2', null, 'ReDawn', 'Skyward Flight', 2.0],
            'colon, known series' => ['Sunreach: Skyward Flight: Novella 1', 'Skyward Flight', 'Sunreach', 'Skyward Flight', 1.0],
            'brackets, novella' => ['Sunreach (Skyward Flight: Novella 1)', null, 'Sunreach', 'Skyward Flight', 1.0],
            'brackets, series book' => ["Return of the Thief (Queen's Thief Book 6)", null, 'Return of the Thief', "Queen's Thief", 6.0],
            'brackets, bare book' => ['Return of the Thief (Book 6)', null, 'Return of the Thief', null, 6.0],
            'colon, series book' => ['The Final Empire: Mistborn, Book 1', null, 'The Final Empire', 'Mistborn', 1.0],
            'brackets, hash' => ['The Final Empire (Mistborn #1)', null, 'The Final Empire', 'Mistborn', 1.0],
            'brackets, comma number' => ['The Way of Kings (The Stormlight Archive, 1)', null, 'The Way of Kings', 'The Stormlight Archive', 1.0],
            'colon, number word' => ['The Way of Kings: The Stormlight Archive, Book One', null, 'The Way of Kings', 'The Stormlight Archive', 1.0],
            'a series novel, known' => ['The Final Empire: A Mistborn Novel', 'Mistborn', 'The Final Empire', 'Mistborn', null],
            'a series novel, unknown' => ['The Final Empire: A Mistborn Novel', null, '=', null, null],
            'leading number, known' => ['Mistborn 1: The Final Empire', 'Mistborn', 'The Final Empire', 'Mistborn', 1.0],
            'leading book, known' => ['Mistborn, Book 1: The Final Empire', 'Mistborn', 'The Final Empire', 'Mistborn', 1.0],
            'leading dash, known' => ['Skyward Flight 03 - Evershore', 'Skyward Flight', 'Evershore', 'Skyward Flight', 3.0],
            'leading number, unknown' => ['Mistborn 1: The Final Empire', null, '=', null, null],
            'a novel, colon' => ['Project Hail Mary: A Novel', null, 'Project Hail Mary', null, null],
            'a novel, brackets' => ['Project Hail Mary (A Novel)', null, 'Project Hail Mary', null, null],
            'litrpg subtitle' => ['Desire: A LitRPG Adventure', null, '=', null, null],
            'volume in the title' => ['Shadow Slave Vol. 3', null, '=', null, null],
            'part two subtitle' => ['Dune: Part Two', null, '=', null, null],
            'a year' => ['Harry Potter and the Deathly Hallows (2007)', null, '=', null, null],
            'plain' => ['Scion', null, '=', null, null],
            'number in the title' => ['Blade Runner 2049', null, '=', null, null],
            'one of two' => ['A Court of Thorns and Roses (1 of 2)', null, '=', null, null],
            'part one of two' => ['A Court of Thorns and Roses (Part 1 of 2)', null, '=', null, null],
            'subtitle' => ['Mistborn: Secret History', null, '=', null, null],
            'another subtitle' => ['Reborn: Demon Core', null, '=', null, null],
            'collection' => ['Skyward Flight: the Collection', null, '=', null, null],
            'year in the title' => ['2001: A Space Odyssey', null, '=', null, null],
            'hyphen in the title' => ['Catch-22', null, '=', null, null],
            'nothing before the note' => ['(Book 2)', null, '=', null, null],

            // Separators.
            'spaced hyphen' => ['Evershore - Skyward Flight, Book 3', null, 'Evershore', 'Skyward Flight', 3.0],
            'en dash' => ['Evershore – Skyward Flight #3', null, 'Evershore', 'Skyward Flight', 3.0],
            'square brackets' => ['Dune [Dune Chronicles #1]', null, 'Dune', 'Dune Chronicles', 1.0],
            'vol with a dot' => ['Gardens of the Moon (Malazan Vol. 1)', null, 'Gardens of the Moon', 'Malazan', 1.0],
            'roman numeral' => ['The Hobbit (Middle-earth, Part II)', null, 'The Hobbit', 'Middle-earth', 2.0],
            'half' => ['Edgedancer (The Stormlight Archive #2.5)', null, 'Edgedancer', 'The Stormlight Archive', 2.5],
            'hash in brackets' => ['Edgedancer (#2.5)', null, 'Edgedancer', null, 2.5],
            'known series in brackets' => ['Edgedancer (Stormlight Archive)', 'The Stormlight Archive', 'Edgedancer', 'The Stormlight Archive', null],
            'known series named in note with a number' => ['Edgedancer: Tales of the Stormlight Archive No. 2', 'Stormlight Archive', 'Edgedancer', 'Stormlight Archive', 2.0],
            // A title that begins with its known series keeps it: what follows is no title by itself.
            'leading series alone, known' => ['Mistborn: Secret History', 'Mistborn', '=', null, null],
            'collection of a known series' => ['Skyward Flight: the Collection', 'Skyward Flight', '=', null, null],
            'collection of a known series, dash' => ['Skyward Flight - The Collection', 'Skyward Flight', '=', null, null],
            'whitespace collapsed' => ['  Scion   of   Ash  ', null, 'Scion of Ash', null, null],
            'unspaced hyphen is no separator' => ['Spider-Man: Book 2', null, '=', null, null],

            // Guards.
            'a year after a comma' => ['Title (Series, 2019)', null, '=', null, null],
            'nothing left' => ['A (Book 2)', null, '=', null, null],
            'disagreeing series still stripped' => ['Evershore: Skyward Flight: Novella 3', 'Cosmere', 'Evershore', 'Skyward Flight', 3.0],
            'bare marker after colon is a title' => ['Shadow Slave: Volume 3', null, '=', null, null],
            'a novel is no series' => ['Dune: A Novel', 'Dune Chronicles', 'Dune', null, null],
            'unknown leading series' => ['Skyward Flight 03 - Evershore', null, '=', null, null],
            'leading other series' => ['Mistborn 1: The Final Empire', 'Stormlight', '=', null, null],
        ];
    }

    #[DataProvider('titles')]
    public function testSplit(string $title, ?string $known, string $plain, ?string $series, ?float $index): void
    {
        $expected = $plain === '='
            ? ['title' => trim(preg_replace('/\s+/u', ' ', $title)), 'series' => null, 'series_index' => null]
            : ['title' => $plain, 'series' => $series, 'series_index' => $index];

        $this->assertSame($expected, TitleNaming::split($title, $known));
    }

    public function testSeriesAgree(): void
    {
        $this->assertTrue(TitleNaming::seriesAgree('The Stormlight Archive', 'Stormlight Archive'));
        $this->assertTrue(TitleNaming::seriesAgree('Cosmere: Mistborn', 'Mistborn'));
        $this->assertFalse(TitleNaming::seriesAgree('Skyward Flight', 'Cosmere'));
        $this->assertFalse(TitleNaming::seriesAgree(null, ''));
    }
}
