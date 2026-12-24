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

    // --- From Hardcover's real lists (tests/fixtures/hardcover/author-series-aer-ki-jyr.json) ---

    /** @return \Closure(string): ?int  the id of the library's work a title is */
    private function ids(array $titles, array $series, array $theirs = []): \Closure
    {
        $units = array_map(fn(string $title, int $i) => [
            'novel' => (object) ['id' => $i + 1], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null,
        ], $titles, array_keys($titles));
        $match = new CatalogueMatch($units, $series, $theirs);

        return fn(string $title) => $match->find(['title' => $title, 'authors' => ['Ada Wren']])['novel']->id ?? null;
    }

    public function test_a_series_named_after_a_later_colon_is_no_part_of_the_title(): void
    {
        $id = $this->ids([
            'Star Force: Wayward Trilogy (Evasion)', 'Star Force: Wayward Trilogy (Persistent Ravage)', 'Blood World', 'Star Force: Earth Evacuation',
        ], ['Star Force', 'Wayward Trilogy', 'Undying Mercenaries']);

        $this->assertSame(1, $id('Star Force: Evasion: Wayward Trilogy 2'));
        $this->assertSame(2, $id('Star Force: Persistent Ravage: Wayward Trilogy 3'));
        $this->assertSame(3, $id('Blood World: Undying Mercenaries, Book 8'));
        // A colon left hanging, as Hardcover's record has it.
        $this->assertSame(4, $id('Star Force: Earth Evacuation:'));
        // Nothing but series' names is no title.
        $this->assertNull($id('Star Force: Wayward Trilogy 2'));
        $this->assertNull($id('Star Force: Lost Destiny: Wayward Trilogy 1'));
    }

    public function test_a_collection_is_its_range_and_its_name_whatever_it_calls_itself(): void
    {
        $id = $this->ids([
            'Star Force: Origin Series Box Set (1-4)', 'Star Force: Origin Series Box Set (13-16)', 'Star Force: Origin', 'Dune Omnibus: Books 1–3',
        ], ['Star Force']);

        $this->assertSame(1, $id('Star Force: Origin Series 1-4'));
        $this->assertSame(1, $id('Star Force: Origin Series Box Set #1-4'));
        $this->assertSame(2, $id('Star Force: Origin Box Set #13-16'));
        $this->assertSame(4, $id('Dune 1-3'));
        // Another range is another set; a set is not the book of that name, nor the book a set.
        $this->assertNull($id('Star Force: Origin Series 5-8'));
        $this->assertNull($id('Star Force: Origin Series 1-8'));
        $this->assertNull($id('Star Force: Origin Series'));
        $this->assertSame(3, $id('Star Force: Origin'));
        $this->assertNull($id('Star Force: Other Series 1-4'));
        $this->assertNull($id('Dune 4-6'));
    }

    public function test_the_nth_entry_of_a_title_is_the_part_the_library_numbers_n(): void
    {
        $titles = ["Star Force: Mak'to'ran (1)", "Star Force: Mak'to'ran (2)", "Star Force: Mak'to'ran (3)", 'Star Force: The Admiral (1)', 'Second Only (2)', 'Dune', 'Dune (2)'];
        $units = array_map(fn(string $title, int $i) => [
            'novel' => (object) ['id' => $i + 1], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null,
        ], $titles, array_keys($titles));
        $match = new CatalogueMatch($units, ['Star Force']);
        $entry = fn(string $title, array $authors = ['Ada Wren']) => ['title' => $title, 'authors' => $authors];
        $ids = fn(array $entries) => array_map(fn(?array $unit) => $unit['novel']->id ?? null, $match->findAll($entries));

        // Hardcover lists the one title once per part: four of them, the library has three.
        $this->assertSame([1, 2, 3, null, 4], $ids([
            $entry("Star Force: Mak'to'ran"), $entry("Star Force: Mak'to'ran"), $entry("Star Force: Mak'to'ran"), $entry("Star Force: Mak'to'ran"),
            $entry('Star Force: The Admiral'),
        ]));
        // Each list counts from its own first; the series in front or not.
        $this->assertSame([1, 4, 2], $ids([$entry("Mak'to'ran"), $entry('The Admiral'), $entry("Mak'to'ran")]));
        // The library's part 2 alone is not the first entry of that title; a title of its own is found as ever.
        $this->assertSame([null, 5, 6, 6], $ids([$entry('Second Only'), $entry('Second Only'), $entry('Dune'), $entry('Dune')]));
        // Never somebody else's, and never by one entry alone.
        $this->assertSame([null], $ids([$entry("Star Force: Mak'to'ran", ['Somebody Else'])]));
        $this->assertNull($match->find($entry("Star Force: Mak'to'ran")));
    }

    // --- From the review of 2026-12-24 ---------------------------------------

    public static function strangers(): array
    {
        return [
            'a book number after another series' => ['Lightbringer: Book 2', 'Galactic Empire: Book 2'],
            'a bare number' => ['Dungeon Life: 2', 'Other Series: 2'],
            'a volume' => ['Foo Saga: Volume 1', 'Bar Saga: Volume 1'],
            'a description' => ['Foo Saga: A LitRPG Adventure', 'Bar Saga: A LitRPG Adventure'],
            'a bare set' => ['Undying Mercenaries: Box Set 1-3', 'Star Force: Box Set 1-3'],
            'a part in a note' => ['Foo Saga (Book 2)', 'Bar Saga (Book 2)'],
            'a part after a second colon' => ['Star Force: Foo Saga: Book 2', 'Star Force: Bar Saga: Book 2'],
        ];
    }

    #[DataProvider('strangers')]
    public function test_what_follows_a_series_name_is_a_title_only_when_it_names_a_work(string $ours, string $theirs): void
    {
        $series = ['Lightbringer', 'Galactic Empire', 'Dungeon Life', 'Other Series', 'Foo Saga', 'Bar Saga', 'Undying Mercenaries', 'Star Force'];
        $id = $this->ids([$ours], $series, [$theirs]);

        $this->assertNull($id($theirs));
        // The book itself is found as ever.
        $this->assertSame(1, $id($ours));
    }

    public function test_a_series_and_a_number_are_that_book_however_written(): void
    {
        $id = $this->ids(['Dungeon Life: Volume 1', 'Dungeon Life 2', 'Lone Star, Book 3', 'Dune: Part 1'], ['Dungeon Life']);

        $this->assertSame(1, $id('Dungeon Life 1'));
        $this->assertSame(1, $id('Dungeon Life, Book 1'));
        $this->assertSame(1, $id('Dungeon Life: Vol. 1'));
        $this->assertSame(2, $id('Dungeon Life: Volume 2'));
        $this->assertSame(2, $id('Dungeon Life (Book 2)'));
        $this->assertSame(3, $id('Lone Star 3'));
        // Another number is another book; another series is another series; a part is no book's number.
        $this->assertNull($id('Dungeon Life 3'));
        $this->assertNull($id('Dungeon Life: Volume 11'));
        $this->assertNull($id('Dungeon Death 1'));
        $this->assertNull($id('Dune 1'));
        $this->assertNull($id('Dungeon Life'));
    }

    public function test_a_subtitle_or_a_note_that_makes_another_work_stays_in_the_title(): void
    {
        $id = $this->ids(['Dune: The Graphic Novel', 'Tide (Manga)', 'Ember: Abridged', 'Harbour: A Novel of the Sea'], []);

        $this->assertNull($id('Dune'));
        $this->assertNull($id('Tide'));
        $this->assertNull($id('Ember'));
        $this->assertSame(1, $id('Dune: The Graphic Novel'));
        $this->assertSame(2, $id('Tide (Manga)'));
        // A plain subtitle is still only a subtitle.
        $this->assertSame(4, $id('Harbour'));

        // And the other way: the book is not its graphic novel.
        $id = $this->ids(['Dune', 'Tide'], []);
        $this->assertNull($id('Dune: The Graphic Novel'));
        $this->assertNull($id('Tide [Dramatized Adaptation]'));
        $this->assertSame(1, $id('Dune (Deluxe Edition)'));
    }

    public function test_a_set_of_the_library_holds_the_books_at_its_numbers(): void
    {
        $unit = fn(string $title, int $id, ?string $series = null) => [
            'novel' => (object) ['id' => $id, 'series' => $series], 'audiobooks' => [], 'titles' => [$title], 'authors' => ['Ada Wren'], 'series_index' => null,
        ];
        $match = new CatalogueMatch([
            $unit('Dungeon Life Omnibus (1-3)', 1),
            $unit('The Collected Voyages: Books 4–6', 2, 'Sea Roads'),
            $unit('Dungeon Life 9', 3),
        ], ['Dungeon Life', 'Sea Roads']);
        $set = fn(string $series, mixed $position) => $match->setHolding($series, $position)['novel']->id ?? null;

        $this->assertSame([1, 1, 1], [$set('Dungeon Life', 1.0), $set('Dungeon Life', 2), $set('The Dungeon Life Series', 3.0)]);
        // Filed under the series, whatever the set is called.
        $this->assertSame(2, $set('Sea Roads', 5.0));
        // Outside the range, between two books, without a place, another series.
        $this->assertNull($set('Dungeon Life', 4.0));
        $this->assertNull($set('Dungeon Life', 2.5));
        $this->assertNull($set('Dungeon Life', null));
        $this->assertNull($set('Dungeon Death', 2.0));
        $this->assertNull($set('Sea Roads', 2.0));
    }
}
