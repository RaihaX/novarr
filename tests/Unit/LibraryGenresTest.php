<?php

namespace Tests\Unit;

use App\Support\LibraryGenres;
use PHPUnit\Framework\TestCase;

/**
 * Tags to genres, and whether a book is fiction (App\Support\LibraryGenres).
 */
class LibraryGenresTest extends TestCase
{
    public function test_many_spellings_are_one_genre(): void
    {
        foreach (['Sci-Fi', 'Scifi', 'SCI FI', 'Science Fiction', ' science-fiction '] as $tag) {
            $this->assertSame(['Science fiction'], LibraryGenres::forTags([$tag]), $tag);
        }
        $this->assertSame(['Science fiction'], LibraryGenres::forTags(['Sci-Fi', 'Science Fiction']));
    }

    public function test_one_tag_can_be_several_genres_in_display_order(): void
    {
        $this->assertSame(['Fantasy', 'Science fiction'], LibraryGenres::forTags(['Science Fiction & Fantasy']));
        $this->assertSame(['Fantasy', 'Cultivation & martial arts'], LibraryGenres::forTags(['Xuanhuan']));
        $this->assertSame(['Fantasy', 'Romance', 'Drama'], LibraryGenres::forTags(['Drama', 'Romance', 'Fantasy']));
    }

    public function test_most_tags_are_no_genre(): void
    {
        $this->assertSame([], LibraryGenres::forTags(['Captain Janeway', '', '  ', 'Staff Picks']));
        $this->assertSame([], LibraryGenres::forTags([]));
        $this->assertSame([], LibraryGenres::forTags([], true));
    }

    public function test_young_adult_is_not_adult_and_true_crime_is_not_a_crime_novel(): void
    {
        $this->assertSame(['Young adult'], LibraryGenres::forTags(['Young Adult']));
        $this->assertSame(['True crime'], LibraryGenres::forTags(['True Crime'], true));
    }

    public function test_fiction_is_worked_out_from_the_tags(): void
    {
        $this->assertTrue(LibraryGenres::fiction(['Fantasy']));
        $this->assertTrue(LibraryGenres::fiction(['General Fiction']));
        $this->assertTrue(LibraryGenres::fiction(['Politics', 'Fantasy']), 'a theme beside a fiction genre');
        $this->assertFalse(LibraryGenres::fiction(['Politics']), 'a subject by itself');
        $this->assertFalse(LibraryGenres::fiction(['Biography & Autobiography']));
        foreach (['Non-Fiction', 'Nonfiction', 'non fiction'] as $tag) {
            $this->assertFalse(LibraryGenres::fiction([$tag, 'Fantasy']), $tag);
        }
        $this->assertNull(LibraryGenres::fiction([]));
        $this->assertNull(LibraryGenres::fiction(['Captain Janeway']));
    }

    public function test_tags_that_disagree_settle_nothing(): void
    {
        $tags = ['General Nonfiction For Kids', 'Fiction For Kids'];
        $this->assertNull(LibraryGenres::fiction($tags));
        $this->assertSame([], LibraryGenres::forTags($tags, true));
    }

    public function test_alternative_history_is_not_history(): void
    {
        $this->assertSame(['Historical'], LibraryGenres::forTags(['Alternative History'], true));
        $this->assertTrue(LibraryGenres::fiction(['Alternative History']));
    }

    public function test_the_owners_correction_wins(): void
    {
        $this->assertFalse(LibraryGenres::fiction(['Fantasy'], false));
        $this->assertTrue(LibraryGenres::fiction(['Non-Fiction'], true));
        $this->assertTrue(LibraryGenres::fiction([], true));
        // …and decides which genres apply.
        $this->assertSame(['History'], LibraryGenres::forTags(['Fantasy', 'History'], true, false));
        $this->assertSame(['Fantasy'], LibraryGenres::forTags(['Fantasy', 'History'], true, true));
    }

    public function test_non_fiction_genres_are_only_for_non_fiction_books(): void
    {
        $this->assertSame(['Biography & memoir', 'History'], LibraryGenres::forTags(['History', 'Memoir'], true));
        $this->assertSame(['Romance'], LibraryGenres::forTags(['Romance', 'History'], true));
        // Web novels, manga and comics never have one.
        $this->assertSame([], LibraryGenres::forTags(['History', 'Memoir']));
        $this->assertSame([], LibraryGenres::forTags(['History'], false, false));
    }

    public function test_known_keeps_the_known_names_once_in_display_order(): void
    {
        $this->assertSame(['Fantasy', 'Romance', 'History'], LibraryGenres::known(['history', 'Romance', ' FANTASY ', 'Romance', 'Nope', ['x'], null]));
        $this->assertSame(['Horror'], LibraryGenres::known('Horror'));
        $this->assertSame([], LibraryGenres::known(null));
        $this->assertSame(array_unique(LibraryGenres::names()), LibraryGenres::names());
    }
}
