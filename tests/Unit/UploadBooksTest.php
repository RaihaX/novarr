<?php

namespace Tests\Unit;

use App\Audiobooks\UploadBooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How many audiobooks one upload holds (App\Audiobooks\UploadBooks): a
 * folder of several books' folders splits by folder when their albums
 * differ; discs of one book, untagged files, a file beside the folders and
 * one folder stay one book.
 */
class UploadBooksTest extends TestCase
{
    /** A file of the rule's input: [name, album, title]. */
    private static function f(string $name, ?string $album = null, ?string $title = null): array
    {
        return ['name' => $name, 'album' => $album, 'title' => $title];
    }

    /**
     * @param  list<array>  $audio
     * @param  list<array{folder: string, files: list<int>}>|null  $expected
     */
    #[DataProvider('uploads')]
    public function test_the_books_in_an_upload(array $audio, ?array $expected): void
    {
        $this->assertSame($expected, UploadBooks::groups($audio));
    }

    public static function uploads(): array
    {
        $f = fn(...$a) => self::f(...$a);

        return [
            'the Licanius trilogy: three books' => [[
                $f('Licanius Trilogy/An Echo of Things To Come [B074MJDNFC]/An Echo of Things To Come_ Licanius, Book 2 [B074MJDNFC].m4b', 'An Echo of Things to Come: Licanius, Book 2', 'An Echo of Things to Come'),
                $f('Licanius Trilogy/The Light of All That Falls [1774241676]/The Light of All That Falls_ Licanius, Book 3 [1774241676].m4b', 'The Light of All That Falls: Licanius, Book 3', 'The Light of All That Falls'),
                $f('Licanius Trilogy/The Shadow of What Was Lost [B00S5AAHLY]/The Shadow of What Was Lost_ Licanius, Book 1 [B00S5AAHLY].m4b', 'The Shadow of What Was Lost: Licanius, Book 1', 'The Shadow of What Was Lost'),
            ], [
                ['folder' => 'An Echo of Things To Come [B074MJDNFC]', 'files' => [0]],
                ['folder' => 'The Light of All That Falls [1774241676]', 'files' => [1]],
                ['folder' => 'The Shadow of What Was Lost [B00S5AAHLY]', 'files' => [2]],
            ]],
            'CD1 / CD2 folders of one album: one book' => [[
                $f('Mistborn/CD1/01.mp3', 'The Final Empire', 'Track 1'),
                $f('Mistborn/CD2/01.mp3', 'The Final Empire', 'Track 1'),
            ], null],
            'disc-like folder names, different albums: one book' => [[
                $f('Mistborn/Disc 1/01.mp3', 'The Final Empire One'),
                $f('Mistborn/Part-02/01.mp3', 'The Final Empire Two'),
            ], null],
            'side and pt folders count as discs too' => [[
                $f('Tape/Side 1/a.mp3', 'Alpha'),
                $f('Tape/pt.2/a.mp3', 'Beta'),
            ], null],
            '(Disc 1) / (Disc 2) album notes: one book' => [[
                $f('Mistborn/First Half/01.mp3', 'The Final Empire (Disc 1)'),
                $f('Mistborn/Second Half/01.mp3', 'The Final Empire (Disc 2)'),
            ], null],
            'other disc notes: - CD 2, Part 3, (1 of 2), Disk 01' => [[
                $f('Book/A/01.mp3', 'The Final Empire - CD 2'),
                $f('Book/B/01.mp3', 'The Final Empire, Part 3'),
                $f('Book/C/01.mp3', 'The Final Empire (1 of 2)'),
                $f('Book/D/01.mp3', 'The Final Empire Disk 01'),
            ], null],
            'a file beside the book folders: one book' => [[
                $f('Licanius/Book One/a.m4b', 'The Shadow of What Was Lost'),
                $f('Licanius/Book Two/b.m4b', 'An Echo of Things to Come'),
                $f('Licanius/intro.mp3', 'Licanius Intro'),
            ], null],
            'one folder: one book' => [[
                $f('Mistborn/01.mp3', 'The Final Empire'),
                $f('Mistborn/02.mp3', 'The Final Empire'),
            ], null],
            'one file: one book' => [[
                $f('Mistborn/The Final Empire.m4b', 'The Final Empire'),
            ], null],
            'no tags: one book' => [[
                $f('Series/Book One/a.m4b'),
                $f('Series/Book Two/b.m4b'),
            ], null],
            'one group untagged: one book' => [[
                $f('Series/Book One/a.m4b', 'Alpha'),
                $f('Series/Book Two/b.m4b', '   '),
            ], null],
            // One book in a folder per chapter: each file has its own title and no album.
            'title tags without albums: one book' => [[
                $f('Book/01/a.mp3', null, 'Chapter 1'),
                $f('Book/02/b.mp3', null, 'Chapter 2'),
            ], null],
            'two books, each with CD folders: two' => [[
                $f('Saga/Book Two/CD2/01.mp3', 'Well of Ascension (Disc 2)'),
                $f('Saga/Book One/CD2/01.mp3', 'The Final Empire (Disc 2)'),
                $f('Saga/Book One/CD1/10.mp3', 'The Final Empire (Disc 1)'),
                $f('Saga/Book One/CD1/2.mp3', 'The Final Empire (Disc 1)'),
                $f('Saga/Book Two/CD1/01.mp3', 'Well of Ascension (Disc 1)'),
            ], [
                ['folder' => 'Book One', 'files' => [3, 2, 1]],
                ['folder' => 'Book Two', 'files' => [4, 0]],
            ]],
            'the same album in two folders: one book' => [[
                $f('Mistborn/First/01.mp3', 'The Final Empire'),
                $f('Mistborn/Second/01.mp3', 'the final empire!'),
            ], null],
            'three levels of common folders' => [[
                $f('Audio/Fantasy/Sanderson/Elantris/01.mp3', 'Elantris'),
                $f('Audio/Fantasy/Sanderson/Warbreaker/01.mp3', 'Warbreaker'),
                $f('Audio/Fantasy/Sanderson/Elantris/02.mp3', 'Elantris'),
            ], [
                ['folder' => 'Elantris', 'files' => [0, 2]],
                ['folder' => 'Warbreaker', 'files' => [1]],
            ]],
            'no common folder at all: the top folders are the books' => [[
                $f('Elantris/01.mp3', 'Elantris'),
                $f('Warbreaker/01.mp3', 'Warbreaker'),
            ], [
                ['folder' => 'Elantris', 'files' => [0]],
                ['folder' => 'Warbreaker', 'files' => [1]],
            ]],
            'a word ending in "part" is no disc note' => [[
                $f('Series/A/01.mp3', 'Counterpart 1'),
                $f('Series/B/01.mp3', 'Counterpart 2'),
            ], [
                ['folder' => 'A', 'files' => [0]],
                ['folder' => 'B', 'files' => [1]],
            ]],
        ];
    }

    public function test_the_common_folder_and_names_without_it(): void
    {
        $this->assertSame('Licanius Trilogy', UploadBooks::commonFolder(['Licanius Trilogy/A/x.m4b', 'Licanius Trilogy/B/y.m4b']));
        $this->assertSame('a/b/c', UploadBooks::commonFolder(['a/b/c/d/x.mp3', 'a/b/c/e/y.mp3']));
        $this->assertSame('', UploadBooks::commonFolder(['x.mp3', 'A/y.mp3']));
        $this->assertSame('A', UploadBooks::commonFolder(['A/x.mp3']));
        $this->assertSame('', UploadBooks::commonFolder([]));
        $this->assertSame('A/x.m4b', UploadBooks::withoutFolder('Licanius Trilogy/A/x.m4b', 'Licanius Trilogy'));
        $this->assertSame('cover.jpg', UploadBooks::withoutFolder('cover.jpg', 'Licanius Trilogy'));
        $this->assertSame('A/x.m4b', UploadBooks::withoutFolder('A/x.m4b', ''));
    }

    public function test_the_book_key_drops_disc_notes(): void
    {
        $key = UploadBooks::bookKey('The Final Empire');
        foreach (['The Final Empire (Disc 1)', 'The Final Empire - CD 2', 'The Final Empire, Part 3', 'The Final Empire (1 of 2)', 'The Final Empire Disk 01', 'The Final Empire [Part 2 of 3]', 'The Final Empire: CD2'] as $album) {
            $this->assertSame($key, UploadBooks::bookKey($album), $album);
        }
        $this->assertSame('', UploadBooks::bookKey(null));
        $this->assertSame('', UploadBooks::bookKey('Disc 1'));
        $this->assertNotSame(UploadBooks::bookKey('Book 1'), UploadBooks::bookKey('Book 2'));
    }
}
