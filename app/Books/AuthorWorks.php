<?php

namespace App\Books;

use App\Audiobook;
use App\Novel;

/**
 * The library's works per author: what AuthorCatalogue asks Hardcover about
 * (a row per author) and matches its answer with.
 *
 * An author is every person (AuthorNames::listed()) a book or an audiobook
 * names, with or without a series; a co-written work counts for each of its
 * authors. Spellings of one person (AuthorNames::listingKey()) are one
 * author, named by the spelling most of their works use.
 *
 * Statements: those of SeriesWorks::everyWork(), whatever the size of the
 * library, and the one of AudiobookLibrary::novelParts() (cached on its own).
 */
final class AuthorWorks
{
    /** The container's name for the memo: scoped, so a request or a queued job never sees another's. */
    private const MEMO = 'book_author_works';

    /**
     * Every author of the library, worked out once per request (or job).
     *
     * @return array<string, array{name: string, units: list<array>, series: list<string>}>
     *   by AuthorNames::listingKey() (PHP makes "1632" an int); units: SeriesWorks::units() of the author's
     *   works; series: the names of those works' series, as written
     */
    public static function index(): array
    {
        app()->scopedIf(self::MEMO, fn() => new \ArrayObject());
        $memo = app(self::MEMO);
        if (!isset($memo['index'])) {
            $memo['index'] = static::build();
        }

        return $memo['index'];
    }

    /**
     * One author's entry of index(), or null.
     *
     * @return ?array{name: string, units: list<array>, series: list<string>}
     */
    public static function of(string $name): ?array
    {
        return static::index()[AuthorNames::listingKey($name)] ?? null;
    }

    /** Read the library again at the next call. */
    public static function forget(): void
    {
        app()->forgetInstance(self::MEMO);
    }

    private static function build(): array
    {
        $works = SeriesWorks::everyWork();
        $listed = [];   // author field => key => person: many works have the same field
        $people = function (?string $field) use (&$listed): array {
            $field = (string) $field;
            if (!isset($listed[$field])) {
                $listed[$field] = [];
                foreach (AuthorNames::listed($field) as $person) {
                    $listed[$field][AuthorNames::listingKey($person)] = $person;
                }
            }

            return $listed[$field];
        };

        $mine = [];
        foreach ($works['books'] as $book) {
            foreach ($people($book->author) as $key => $person) {
                $mine[$key]['books'][] = $book;
            }
        }
        foreach ($works['audiobooks'] as $a) {
            foreach ($people($a->displayAuthor()) as $key => $person) {
                $mine[$key]['audiobooks'][] = $a;
            }
        }

        $index = [];
        foreach ($mine as $key => $theirs) {
            $books = collect($theirs['books'] ?? []);
            $audiobooks = collect($theirs['audiobooks'] ?? []);
            $units = SeriesWorks::units($books, $audiobooks);
            $index[$key] = [
                'name' => static::spelling($units, $key, $people),
                'units' => $units,
                'series' => $books->map(fn(Novel $n) => trim((string) $n->series))
                    ->concat($audiobooks->map(fn(Audiobook $a) => (string) $a->effectiveSeries()['series']))
                    ->filter(fn(string $s) => $s !== '')->unique()->values()->all(),
            ];
        }

        return $index;
    }

    /** The spelling of an author most of their works use (ties: the first met). */
    private static function spelling(array $units, int|string $key, callable $people): string
    {
        $counts = [];
        foreach ($units as $unit) {
            $here = [];
            foreach ($unit['authors'] as $field) {
                $person = $people($field)[$key] ?? null;
                if ($person !== null) {
                    $here[$person] = true;
                }
            }
            foreach (array_keys($here) as $person) {
                $counts[$person] = ($counts[$person] ?? 0) + 1;
            }
        }

        return (string) array_search(max($counts), $counts, true);
    }
}
