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
            // A bare number names no series: only with a known one is it taken off.
            'brackets, bare book' => ['Return of the Thief (Book 6)', null, '=', null, null],
            'brackets, bare book, known' => ['Return of the Thief (Book 6)', "Queen's Thief", 'Return of the Thief', null, 6.0],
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
            'roman numeral' => ['The Hobbit (Middle-earth, Book II)', null, 'The Hobbit', 'Middle-earth', 2.0],
            'a part is no place in a series' => ['The Hobbit (Middle-earth, Part II)', null, '=', null, null],
            'half' => ['Edgedancer (The Stormlight Archive #2.5)', null, 'Edgedancer', 'The Stormlight Archive', 2.5],
            'hash in brackets' => ['Edgedancer (#2.5)', null, '=', null, null],
            'hash in brackets, known' => ['Edgedancer (#2.5)', 'The Stormlight Archive', 'Edgedancer', null, 2.5],
            'known series in brackets' => ['Edgedancer (Stormlight Archive)', 'The Stormlight Archive', 'Edgedancer', 'The Stormlight Archive', null],
            'known series named in note with a number' => ['Edgedancer: Tales of the Stormlight Archive No. 2', 'Stormlight Archive', 'Edgedancer', 'Stormlight Archive', 2.0],
            // A title that begins with its known series keeps it: what follows is no title by itself.
            'leading series alone, known' => ['Mistborn: Secret History', 'Mistborn', '=', null, null],
            'collection of a known series' => ['Skyward Flight: the Collection', 'Skyward Flight', '=', null, null],
            'collection of a known series, dash' => ['Skyward Flight - The Collection', 'Skyward Flight', '=', null, null],
            'whitespace collapsed' => ['  Scion   of   Ash  ', null, 'Scion of Ash', null, null],
            'unspaced hyphen is no separator' => ['Spider-Man: Book 2', null, '=', null, null],

            // A genre tagline is no name: every book of the series would have the same one.
            'tagline after the lead' => ['Mage Tank 5: A LitRPG Adventure', 'Mage Tank', 'Mage Tank 5', 'Mage Tank', 5.0],
            'tagline after the lead, dash' => ['Mage Tank, Book 5 - A Progression Fantasy', 'Mage Tank', 'Mage Tank, Book 5', 'Mage Tank', 5.0],
            'tagline after the lead, doubled' => ['Mage Tank 5: A LitRPG Adventure: A LitRPG Adventure', 'Mage Tank', 'Mage Tank 5', 'Mage Tank', 5.0],
            'tagline after the lead, a note too' => ['Mage Tank 5: A LitRPG Adventure (Mage Tank Book 5)', 'Mage Tank', 'Mage Tank 5', 'Mage Tank', 5.0],
            'a novel after the lead' => ['Mage Tank 5: A Novel', 'Mage Tank', 'Mage Tank 5', 'Mage Tank', 5.0],
            'the lead alone' => ['Mage Tank 5', 'Mage Tank', '=', null, null],
            'tagline, no number' => ['Mage Tank: A LitRPG Adventure', 'Mage Tank', '=', null, null],
            'tagline, no series known' => ['Mage Tank 5: A LitRPG Adventure', null, '=', null, null],
            'tagline of a titled book' => ['The Antventure Begins: A LitRPG Adventure', 'Chrysalis', '=', null, null],
            'a title that ends like a tagline' => ["Mage Tank 5: A Knight's Tale", 'Mage Tank', "A Knight's Tale", 'Mage Tank', 5.0],
            'a title before a tagline' => ['Mage Tank 5: Iron Dungeon: A LitRPG Adventure', 'Mage Tank', 'Iron Dungeon: A LitRPG Adventure', 'Mage Tank', 5.0],

            // Guards.
            'a year after a comma' => ['Title (Series, 2019)', null, '=', null, null],
            'nothing left' => ['A (Book 2)', null, '=', null, null],
            'disagreeing series still stripped' => ['Evershore: Skyward Flight: Novella 3', 'Cosmere', 'Evershore', 'Skyward Flight', 3.0],
            'bare marker after colon is a title' => ['Shadow Slave: Volume 3', null, '=', null, null],
            'a novel is no series' => ['Dune: A Novel', 'Dune Chronicles', 'Dune', null, null],
            'unknown leading series' => ['Skyward Flight 03 - Evershore', null, '=', null, null],
            'leading other series' => ['Mistborn 1: The Final Empire', 'Stormlight', '=', null, null],

            // The first dry run on the real library: these are named.
            'known series tail' => ['Butcher & Blackbird: The Ruinous Love Trilogy', 'The Ruinous Love Trilogy', 'Butcher & Blackbird', 'The Ruinous Love Trilogy', null],
            'an exile novella' => ['Ashen Stars: An Exile Novella', 'Exile', 'Ashen Stars', 'Exile', null],
            'colon kept, bracket off' => ['Operation: Bug Spray (Argonauts Book 9)', 'Argonauts', 'Operation: Bug Spray', 'Argonauts', 9.0],
            'colon bare book after a series' => ['Genesis: War Mage: Book One', 'War Mage Chronicles', 'Genesis', 'War Mage', 1.0],
            'two-word known series tail' => ['REV: REV Warriors', 'REV Warriors', 'REV', 'REV Warriors', null],
            'other series with a book' => ['Desperate Defense: The First Terran Interstellar War Book 1', 'Founding of the Federation', 'Desperate Defense', 'The First Terran Interstellar War', 1.0],
            'known series book in brackets' => ['Ascendancy Redemption (Ascendancy Legacy Book 6)', 'Ascendancy Legacy', 'Ascendancy Redemption', 'Ascendancy Legacy', 6.0],
            'other series comma hash' => ['Fleet Academy (Moon Wreck, #4)', 'The Slaver Wars', 'Fleet Academy', 'Moon Wreck', 4.0],
            'leading series volume' => ['Videssos Cycle, Volume One: The Misplaced Legion / an Emperor for the Legion', 'The Videssos Cycle', 'The Misplaced Legion / an Emperor for the Legion', 'The Videssos Cycle', 1.0],
            'colon book two' => ['Orphan Brigade: The Sim War: Book Two', 'Sim War', 'Orphan Brigade', 'Sim War', 2.0],
            'one-word series in brackets' => ["Joshua's Walls: Sequel to Mike's War (Jesse's)", "Jesse's", "Joshua's Walls: Sequel to Mike's War", "Jesse's", null],
            'leading series number' => ['A Martial Odyssey 2: The Celestial Realm', 'A Martial Odyssey', 'The Celestial Realm', 'A Martial Odyssey', 2.0],
            'known series with a colon in brackets' => ['Star Trek: Voyager - 041 - The Eternal Tide (Star Trek: Voyager)', 'Star Trek: Voyager', 'Star Trek: Voyager - 041 - The Eternal Tide', 'Star Trek: Voyager', null],
            'misspelt series hash' => ['Great Kings War (Lord Kalvin #2)', 'Kalvan', 'Great Kings War', 'Lord Kalvin', 2.0],
            'three-word series book' => ['Explosive Arsenal (Full Metal Superhero Book 6)', 'Full Metal Superhero', 'Explosive Arsenal', 'Full Metal Superhero', 6.0],
            'comma book: the last part is the series' => ['Gonji: Red Blade From the East: The Deathwind Trilogy, Book One', 'Gonji: The Deathwind Trilogy', 'Gonji: Red Blade From the East', 'The Deathwind Trilogy', 1.0],
            'comma book three: the last part is the series' => ['Gonji: Deathwind of Vedun: The Deathwind Trilogy, Book Three', 'Gonji: The Deathwind Trilogy', 'Gonji: Deathwind of Vedun', 'The Deathwind Trilogy', 3.0],
            'comma book, three parts, unknown' => ['Gonji: Red Blade From the East: The Deathwind Trilogy, Book One', null, 'Gonji: Red Blade From the East', 'The Deathwind Trilogy', 1.0],

            // The first dry run on the real library: these stay exactly as they are.
            'one-word known series after a colon' => ['Chapterhouse: Dune', 'Dune', '=', null, null],
            'a bundle' => ["Sorcerer's Ring Bundle (Books 4, 5, 6) (also 1, 2, 3 / 7, 8, 9 / 10, 11, 12 / 13, 14, 15)", "The Sorcerer's Ring", '=', null, null],
            'a bundle, plural' => ['Mistborn Trilogy (Books 1, 2, 3)', null, '=', null, null],
            'a bundle, range' => ['The Expanse Collection (Books 1-3)', 'The Expanse', '=', null, null],
            'a bundle, to' => ['The Expanse Collection (Book 1 to 3)', 'The Expanse', '=', null, null],
            'a bundle, series range' => ['Omnibus (The Expanse 1-3)', 'The Expanse', '=', null, null],
            'part one' => ['To Green Angel Tower (Part 1)', 'Memory, Sorrow, and Thorn', '=', null, null],
            'part two' => ['To Green Angel Tower (Part 2)', 'Memory, Sorrow, and Thorn', '=', null, null],
            'part of the series' => ['To Green Angel Tower (Memory, Sorrow, and Thorn Part 1)', 'Memory, Sorrow, and Thorn', '=', null, null],
            'part one after a colon' => ['A Court of Thorns and Roses: Part 1', null, '=', null, null],
            'part one after a colon, known' => ['A Court of Thorns and Roses: Part 1', 'A Court of Thorns and Roses', '=', null, null],
            'one of two, known' => ['A Court of Thorns and Roses (1 of 2)', 'A Court of Thorns and Roses', '=', null, null],
            'bare book, left is the series' => ['Dragonvein (Book One)', 'Dragonvein', 'Dragonvein (Book One)', null, 1.0],
            'bare book two, left is the series' => ['Dragonvein (Book Two)', 'Dragonvein', 'Dragonvein (Book Two)', null, 2.0],
            'bare book after a colon, left is the series' => ['Dragonvein: Book 2', 'Dragonvein', 'Dragonvein: Book 2', null, 2.0],
            'bare book, no series known' => ['Dragonvein (Book One)', null, '=', null, null],
            'bare volume, known' => ['Desire: A LitRPG Adventure (Volume 1)', 'Desire', 'Desire: A LitRPG Adventure', null, 1.0],
            'bare volume two, known' => ['Desire: A LitRPG Adventure (Volume 2)', 'Desire', 'Desire: A LitRPG Adventure', null, 2.0],
            'bare book after a colon, known' => ['Exodus: Empires at War: Book 1', 'Exodus: Empires at War', 'Exodus', 'Empires at War', 1.0],
            'bare book two after a colon, known' => ['Exodus: Empires at War: Book 2', 'Exodus: Empires at War', 'Exodus', 'Empires at War', 2.0],
            'bare volume after a colon, unknown' => ['Desire: Volume 1', null, '=', null, null],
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

    public function testIsTagline(): void
    {
        foreach (['A LitRPG Adventure', 'A LitRPG Series', 'a Lit-RPG novel', 'A GameLit Adventure', 'A LitRPG/GameLit Adventure', 'A Progression Fantasy',
            'An Epic Fantasy Adventure', 'A Cultivation Novel', 'A Post-Apocalyptic LitRPG', 'An Isekai LitRPG Adventure', 'A Dark Fantasy Romance', 'A Sci-Fi Thriller',
            'A System Apocalypse LitRPG Adventure', 'A LitRPG Adventure: A LitRPG Adventure'] as $tagline) {
            $this->assertTrue(TitleNaming::isTagline($tagline), $tagline);
        }
        // A title, a publication note, a name in it, no article, or nothing that is a genre.
        foreach (["A Knight's Tale", 'A Christmas Story', 'An Epic Tale', 'An Unexpected Adventure', 'A Dark Story', 'A Novel', 'A Mistborn Fantasy', 'LitRPG Adventure',
            'The Fantasy Saga', 'A Fantasy of Mirrors', 'A Court of Mist and Fury', 'A', ''] as $title) {
            $this->assertFalse(TitleNaming::isTagline($title), $title);
        }
    }

    public function testSeriesAgree(): void
    {
        $this->assertTrue(TitleNaming::seriesAgree('The Stormlight Archive', 'Stormlight Archive'));
        $this->assertTrue(TitleNaming::seriesAgree('Cosmere: Mistborn', 'Mistborn'));
        $this->assertFalse(TitleNaming::seriesAgree('Skyward Flight', 'Cosmere'));
        $this->assertFalse(TitleNaming::seriesAgree(null, ''));
    }
}
