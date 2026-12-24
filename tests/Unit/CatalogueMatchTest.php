<?php

namespace Tests\Unit;

use App\Books\CatalogueMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * App\Books\CatalogueMatch: which of an author's works a book of
 * Hardcover's list is, by its title, strictly. A wrong "in the library"
 * hides a book the owner may want; a wrong "missing" only shows a button.
 */
class CatalogueMatchTest extends TestCase
{
    private const SERIES = ['Star Force', 'Mistborn', 'Lightbringer', 'Undying Mercenaries'];

    /** @return list<array> the library's works: the title, who wrote it, whether it is a book */
    private function units(): array
    {
        $unit = fn(string $title, array $authors = ['Ada Wren'], bool $book = true) => [
            'novel' => $book ? (object) ['id' => crc32($title)] : null, 'audiobooks' => [], 'titles' => [$title],
            'authors' => $authors, 'series_index' => null,
        ];

        return [
            $unit('Star Force: Inception'),
            $unit('Integration'),
            $unit('Dungeon Life 2'),
            $unit("Shadow's Edge"),
            $unit('The Black Prism: Book One of Lightbringer'),
            $unit('Star Force: Origin Series Box Set (1-4)'),
            $unit("Star Force: Mak'to'ran (3)"),
            $unit('Dust World'),
            $unit('Mistborn 1: The Final Empire'),
            $unit('Exile', ['Somebody Else']),
            $unit('Les Misérables & Other Stories'),
            $unit('Quiet Fields', ['Ada Wren'], false),
            $unit('Night Shift: Part Two'),
        ];
    }

    private function match(): CatalogueMatch
    {
        return new CatalogueMatch($this->units(), self::SERIES, ['Star Force: Integration', 'Star Force: Nemesis']);
    }

    public static function titles(): array
    {
        return [
            'the same title' => ['Dust World', 'Dust World'],
            'case, punctuation, an article' => ['the dust-world', 'Dust World'],
            'an apostrophe' => ['Shadows Edge', "Shadow's Edge"],
            'accents and an ampersand' => ['Les Miserables and Other Stories', 'Les Misérables & Other Stories'],
            'the series in front of theirs' => ['Star Force: Integration', 'Integration'],
            'the series in front of ours' => ['Inception', 'Star Force: Inception'],
            'a note in brackets' => ['Star Force: Inception (SF1)', 'Star Force: Inception'],
            'a note naming the series' => ['Black Prism (Lightbringer #1)', 'The Black Prism: Book One of Lightbringer'],
            'our subtitle' => ['The Black Prism', 'The Black Prism: Book One of Lightbringer'],
            'the series and its number in front' => ['The Final Empire', 'Mistborn 1: The Final Empire'],
            'a number in brackets is that number' => ["Mak'to'ran 3", "Star Force: Mak'to'ran (3)"],
            'the same box set' => ['Star Force: Origin Series Box Set (1-4)', 'Star Force: Origin Series Box Set (1-4)'],
            'an audiobook alone' => ['Quiet Fields', 'Quiet Fields'],

            'another book of the series' => ['Star Force: Nemesis', null],
            'the series is not its book' => ['Star Force', null],
            'another number' => ['Dungeon Life 3', null],
            'no number' => ['Dungeon Life', null],
            'one letter apart' => ['Rust World', null],
            'another box set' => ['Star Force: Origin Series Box Set (5-8)', null],
            'another number in the series' => ["Star Force: Mak'to'ran 2", null],
            'a part is not the whole' => ['Night Shift', null],
            'another part' => ['Night Shift: Part Three', null],
            'nothing' => ['', null],
        ];
    }

    #[DataProvider('titles')]
    public function test_a_title_is_a_work_of_the_library_or_none(string $theirs, ?string $ours): void
    {
        $found = $this->match()->find(['title' => $theirs, 'authors' => ['Ada Wren']]);

        $this->assertSame($ours, $found['titles'][0] ?? null);
    }

    public function test_never_a_work_of_somebody_else(): void
    {
        $match = $this->match();

        $this->assertNull($match->find(['title' => 'Exile', 'authors' => ['Ada Wren']]));
        $this->assertSame('Exile', $match->find(['title' => 'Exile', 'authors' => ['Somebody Else']])['titles'][0]);
        // Nobody named: the title decides.
        $this->assertSame('Exile', $match->find(['title' => 'Exile', 'authors' => []])['titles'][0]);
    }

    public function test_what_leads_several_titles_is_a_series_though_nobody_names_it(): void
    {
        $unit = fn(string $title) => ['novel' => (object) ['id' => 1], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null];

        // Two of ours are led by "Foo Saga": it is no title of either.
        $match = new CatalogueMatch([$unit('Foo Saga: Alpha'), $unit('Foo Saga: Beta')], []);
        $this->assertSame('Foo Saga: Alpha', $match->find(['title' => 'Alpha'])['titles'][0]);
        $this->assertNull($match->find(['title' => 'Foo Saga']));
        $this->assertNull($match->find(['title' => 'Foo Saga: Gamma']));

        // One of ours and one of theirs are: the same.
        $match = new CatalogueMatch([$unit('Foo Saga: Alpha')], [], ['Foo Saga: Gamma']);
        $this->assertNull($match->find(['title' => 'Foo Saga: Gamma']));

        // Alone, what stands before the colon is the title and the rest its subtitle.
        $match = new CatalogueMatch([$unit('Alpha: A Foo Saga Novel')], []);
        $this->assertSame('Alpha: A Foo Saga Novel', $match->find(['title' => 'Alpha'])['titles'][0]);
    }

    public function test_a_note_after_a_series_name_is_the_title(): void
    {
        $unit = fn(string $title, int $id) => ['novel' => (object) ['id' => $id], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null];
        $units = [
            $unit('Star Force: Wayward Trilogy (Evasion)', 1),
            $unit('Star Force: Wayward Trilogy (Lost Destiny)', 2),
            $unit('Star Force: Inception (SF1)', 3),
        ];
        $match = new CatalogueMatch($units, ['Star Force'], ['Evasion', 'Lost Destiny', 'Persistent Ravage']);
        $id = fn(string $title) => $match->find(['title' => $title, 'authors' => ['Ada Wren']])['novel']->id ?? null;

        $this->assertSame(1, $id('Evasion'));
        $this->assertSame(2, $id('Lost Destiny'));
        $this->assertSame(2, $id('Wayward Trilogy (Lost Destiny)'));
        $this->assertNull($id('Persistent Ravage'));
        // What they share is neither's.
        $this->assertNull($id('Wayward Trilogy'));
        $this->assertNull($id('Star Force: Wayward Trilogy'));
        // A note that is no title: dropped, never a title.
        $this->assertSame(3, $id('Inception'));
        $this->assertNull($id('SF1'));
    }

    public function test_a_form_of_several_works_is_the_one_whose_title_it_is_or_nobodys(): void
    {
        $unit = fn(string $title, int $id) => ['novel' => (object) ['id' => $id], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null];
        $match = new CatalogueMatch([
            $unit('Dune', 1), $unit('Dune (Deluxe Edition)', 2),
            $unit('Sea: Exile', 3), $unit('Fire: Exile', 4),
            $unit('Tide', 5), $unit('Tide', 6),
        ], ['Sea', 'Fire']);
        $id = fn(string $title) => $match->find(['title' => $title, 'authors' => ['Ada Wren']])['novel']->id ?? null;

        $this->assertSame(1, $id('Dune'));
        $this->assertSame(2, $id('Dune (Deluxe Edition)'));
        $this->assertNull($id('Exile'));
        $this->assertSame(4, $id('Fire: Exile'));
        // Two copies of one book are one work.
        $this->assertSame(5, $id('Tide'));
    }

    public function test_a_book_is_preferred_to_an_audiobook_of_the_same_title(): void
    {
        $unit = fn(bool $book) => ['novel' => $book ? (object) ['id' => 5] : null, 'audiobooks' => [], 'titles' => ['Tide'], 'authors' => ['Ada Wren'], 'series_index' => null];
        $match = new CatalogueMatch([$unit(false), $unit(true)], []);

        $this->assertNotNull($match->find(['title' => 'Tide'])['novel']);
    }
}
