<?php

namespace Tests\Feature;

use App\Audiobooks\AudiobookMatcher;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The owner's match search (AudiobookMatcher::searchBooksDetailed()): word
 * by word over title, author and series, in any order, apostrophes and
 * accents read away, a prefix or one typo enough; the closest books when
 * none has every word; best first.
 */
class AudiobookBookSearchTest extends TestCase
{
    use RefreshDatabase;

    private function book(string $name, ?string $author = 'Brent Weeks', ?string $series = null, $index = null, string $medium = Novel::MEDIUM_BOOK): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1, 'series' => $series, 'series_index' => $index,
            'medium' => $medium, 'translator_url' => $medium === Novel::MEDIUM_BOOK ? 'book://library/' . sha1($name . $author) : 'https://example.test/' . sha1($name),
        ]);
    }

    /** @return list<string> the names found, in order */
    private function names(string $q, int $limit = 20): array
    {
        return AudiobookMatcher::searchBooks($q, $limit)->pluck('name')->all();
    }

    public function test_title_and_author_in_one_query_in_either_order(): void
    {
        $this->book('The Way of Shadows');
        $this->book('The Black Prism');
        $this->book('The Way of Kings', 'Brandon Sanderson');

        $this->assertSame(['The Way of Shadows'], $this->names('The Way of Shadows Brent weeks'));
        $this->assertSame(['The Way of Shadows'], $this->names('Brent Weeks the way of shadows'));
        $this->assertSame(['The Black Prism', 'The Way of Shadows'], $this->names('weeks'));

        $search = AudiobookMatcher::searchBooksDetailed('The Way of Shadows Brent weeks');
        $this->assertTrue($search['exact']);
        $this->assertTrue($search['books']->first()->relationLoaded('file'));
    }

    /** @return list<string> the names found with the Author box, in order */
    private function namesBy(string $q, ?string $author): array
    {
        return AudiobookMatcher::searchBooksDetailed($q, 20, $author)['books']->pluck('name')->all();
    }

    public function test_the_author_as_its_own_parameter(): void
    {
        $this->book('The Way of Shadows');
        $this->book('The Black Prism');
        $this->book('A Dance of Shadows', 'David Dalglish');
        $this->book('The Way of Kings', 'Brandon Sanderson');

        // The title's words and the author each in their own box.
        $search = AudiobookMatcher::searchBooksDetailed('The Way of Shadows', 20, 'Brent Weeks');
        $this->assertTrue($search['exact']);
        $this->assertSame(['The Way of Shadows'], $search['books']->pluck('name')->all());
        // The library's own rule (a shared name), the start of a name, a letter off, a second author.
        $this->assertSame(['The Way of Shadows'], $this->namesBy('way of shadows', 'Weeks, Brent'));
        $this->assertSame(['The Way of Shadows'], $this->namesBy('way of shadows', 'week'));
        $this->assertSame(['The Way of Kings'], $this->namesBy('way of kings', 'Sandersen'));
        $this->assertSame(['The Way of Shadows'], $this->namesBy('way of shadows', 'Brent Weeks/Paul Boehmer'));
        // No title: every book by the author.
        $this->assertSame(['The Black Prism', 'The Way of Shadows'], $this->namesBy('', 'Brent Weeks'));
        // No author: as before.
        $this->assertSame(['The Way of Shadows'], $this->namesBy('way of shadows', null));
        $this->assertSame(['The Way of Shadows'], $this->namesBy('way of shadows', '  '));
    }

    public function test_with_an_author_the_closest_leave_out_other_authors_books_that_share_a_word(): void
    {
        $this->book('The Black Prism');
        $this->book('The Burning White', 'Brent Weeks', 'Lightbringer', 5);
        $this->book('A Dance of Shadows', 'David Dalglish');
        $this->book('Hero in the Shadows', 'David Gemmell');
        $this->book('The Way of Kings', 'Brandon Sanderson');
        $this->book('Nameless Deeds', null);

        // The title alone: everything with "shadows" or "way" is "closest".
        $this->assertSame(['A Dance of Shadows', 'Hero in the Shadows', 'The Way of Kings'], $this->names('The Way of Shadows'));

        // With its author: none of those is by Brent Weeks, and none has every word.
        $search = AudiobookMatcher::searchBooksDetailed('The Way of Shadows', 20, 'Brent Weeks');
        $this->assertFalse($search['exact']);
        $this->assertSame([], $search['books']->all());

        // The same title by another author, or by none, is still offered: the library's author may be off.
        $search = AudiobookMatcher::searchBooksDetailed('A Dance of Shadows', 20, 'D. Dalglisch-Smith');
        $this->assertFalse($search['exact']);
        $this->assertSame(['A Dance of Shadows'], $search['books']->pluck('name')->all());
        $this->assertSame(['Nameless Deeds'], $this->namesBy('Nameless Deeds', 'Brent Weeks'));

        // The author's book under a longer title of the files: half its words, one in the title.
        $search = AudiobookMatcher::searchBooksDetailed('The Burning White Book Five of Lightbringer', 20, 'Brent Weeks');
        $this->assertSame(['The Burning White'], $search['books']->pluck('name')->all());
    }

    public function test_apostrophes_prefixes_typos_and_accents(): void
    {
        $this->book('Shadow’s Edge');
        $this->book("Beyond the Shadows");
        $this->book('The Way of Kings', 'Brandon Sanderson');
        $this->book('Words of Radiance', 'Brandon Sanderson');
        $this->book('Les Misérables', 'Victor Hugo');

        $this->assertSame(['Shadow’s Edge'], $this->names('Shadows Edge'));
        $this->assertSame(['Shadow’s Edge'], $this->names("shadow's edge"));
        // A prefix: "shad" is the start of "shadows".
        // (A title starting with it first.)
        $this->assertSame(['Shadow’s Edge', 'Beyond the Shadows'], $this->names('shad'));
        // One letter off in a word of 5 or more.
        $this->assertSame(['Words of Radiance'], $this->names('words of radience'));
        $this->assertSame(['The Way of Kings'], $this->names('sandersen kings'));
        // A word of fewer than 5 letters is never a typo: "kigs" is not "kings".
        $this->assertSame([], $this->names('kigs'));
        // Accents folded both ways.
        $this->assertSame(['Les Misérables'], $this->names('les miserables'));
        $this->assertSame(['Les Misérables'], $this->names('MISÉRABLES hugo'));
    }

    public function test_a_series_name_finds_its_books(): void
    {
        $this->book('Shadow’s Edge', 'Brent Weeks', 'The Night Angel Trilogy', 2);
        $this->book('The Way of Shadows', 'Brent Weeks', 'The Night Angel Trilogy', 1);
        $this->book('Beyond the Shadows', 'Brent Weeks', 'The Night Angel Trilogy', 3);
        $this->book('Angel Fire', 'Someone Else');

        $this->assertSame(['Beyond the Shadows', 'Shadow’s Edge', 'The Way of Shadows'], $this->names('night angel'));
    }

    public function test_the_exact_title_comes_before_a_longer_one(): void
    {
        $this->book('Dune Messiah', 'Frank Herbert');
        $this->book('Children of Dune', 'Frank Herbert');
        $this->book('Dune', 'Frank Herbert');
        $this->book('Arrakis: A Dune Companion', 'Someone Else');

        // The title itself, then titles starting with it, then those holding it, by title.
        $this->assertSame(['Dune', 'Dune Messiah', 'Arrakis: A Dune Companion', 'Children of Dune'], $this->names('dune'));
        // The title followed by its author: still the book itself first.
        $this->assertSame('Dune', $this->names('Dune Frank Herbert')[0]);
    }

    public function test_the_closest_when_no_book_has_every_word(): void
    {
        $this->book('The Way of Shadows');
        $this->book('Shadow’s Edge');
        $this->book('The Black Prism');

        $search = AudiobookMatcher::searchBooksDetailed('The Way of Shadows by Someone Unknown');
        $this->assertFalse($search['exact']);
        // Content words: way, shadows, someone, unknown (half: 2). Only "The Way of Shadows" has two.
        $this->assertSame(['The Way of Shadows'], $search['books']->pluck('name')->all());

        $search = AudiobookMatcher::searchBooksDetailed('shadows zzzz');
        $this->assertFalse($search['exact']);
        $this->assertSame(['Shadow’s Edge', 'The Way of Shadows'], $search['books']->pluck('name')->all());

        // Words only of the author do not make a closest match: one must be in the title.
        $this->assertSame([], AudiobookMatcher::searchBooks('weeks zzzz')->all());
    }

    public function test_stop_words_alone_find_nothing_in_the_fallback(): void
    {
        $this->book('Of Mice and Men', 'John Steinbeck');
        $this->book('A Game of Thrones', 'George R. R. Martin');

        // Every word found: a full match, as before.
        $this->assertSame(['Of Mice and Men'], $this->names('of and'));
        // No book has every word, and nothing but stop words is left: nothing.
        $search = AudiobookMatcher::searchBooksDetailed('the an by');
        $this->assertSame([], $search['books']->all());
        $this->assertFalse($search['exact']);
    }

    public function test_empty_or_punctuation_only_query_finds_nothing(): void
    {
        $this->book('Dune', 'Frank Herbert');

        $this->assertSame([], $this->names(''));
        $this->assertSame([], $this->names('  '));
        $this->assertSame([], $this->names('— ! ’'));
    }

    public function test_only_books_and_books_moved_to_novels(): void
    {
        $this->book('Cradle Book', 'Will Wight');
        $this->book('Cradle Novel', 'Will Wight', null, null, Novel::MEDIUM_NOVEL);
        $this->book('Cradle Manga', 'Will Wight', null, null, Novel::MEDIUM_MANGA);
        // A book moved to Novels keeps its book:// address.
        Novel::create(['name' => 'Cradle Moved', 'author' => 'Will Wight', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_NOVEL, 'translator_url' => 'book://library/moved']);

        $this->assertSame(['Cradle Book', 'Cradle Moved'], $this->names('cradle'));
    }

    public function test_the_limit_is_kept(): void
    {
        foreach (range(1, 8) as $i) {
            $this->book("Saga Volume {$i}", 'Ann Author');
        }

        $this->assertCount(3, AudiobookMatcher::searchBooks('saga', 3));
        $this->assertSame(['Saga Volume 1', 'Saga Volume 2'], $this->names('saga', 2));
        $this->assertCount(8, AudiobookMatcher::searchBooks('saga'));
    }
}
