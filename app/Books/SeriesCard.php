<?php

namespace App\Books;

use App\Novel;

/**
 * One card of the Books grid (or one row of the Books table) standing for a
 * series' books (NovelController::index): named after the series, shown
 * with the cover of its first book (lowest series_index), opening the
 * series page (SeriesController, App\Books\SeriesPage).
 *
 * The Comics library uses the same card for a collection: comic series the
 * owner put together (novels.series on medium 'comic', set on the edit
 * page). It counts "series", not books, and opens the library's own view of
 * the collection: the series page is for books only.
 */
final class SeriesCard
{
    /**
     * @param  int[]  $ids  the series' books (a collection's comics) shown by this card, in series order
     */
    public function __construct(
        public readonly string $name,
        public readonly array $ids,
        public readonly Novel $cover,
    ) {
    }

    public function count(): int
    {
        return count($this->ids);
    }

    /** A collection of comics rather than a series of books. */
    public function isCollection(): bool
    {
        return $this->cover->isComic();
    }

    /** What the card stands for: "series" (books) or "collection" (comics). */
    public function kind(): string
    {
        return $this->isCollection() ? 'collection' : 'series';
    }

    /** What it counts, after a number: "books", or "series" for a collection (a card has two or more). */
    public function unit(): string
    {
        return $this->isCollection() ? 'series' : 'books';
    }

    /** The series page; for a collection, the Comics library showing only its comics. */
    public function url(): string
    {
        if ($this->isCollection()) {
            return route('novels.index', ['medium' => Novel::MEDIUM_COMIC, 'series' => $this->name]);
        }

        return route('series.show', ['name' => $this->name]);
    }

    /**
     * The card's reading figures from the Library's per-book index: chapters
     * read and total over its books, finished when every book is, and how
     * many books are finished. 'new' is a collection's: the issues that
     * arrived since the reader last read each of its comics, added up (a
     * book gets no new chapters, so a series' is 0).
     *
     * @return array{read: int, new: int, total: int, percent: int, finished: bool, books_finished: int}
     */
    public function reading(array $reading): array
    {
        $read = $total = $booksFinished = $new = 0;
        foreach ($this->ids as $id) {
            $r = $reading[$id] ?? null;
            $read += (int) ($r['read'] ?? 0);
            $new += (int) ($r['new'] ?? 0);
            $total += (int) ($r['total'] ?? 0);
            $booksFinished += !empty($r['finished']) ? 1 : 0;
        }

        return [
            'read' => $read,
            'new' => $this->isCollection() ? $new : 0,
            'total' => $total,
            'percent' => $total > 0 ? (int) min(100, floor($read / $total * 100)) : 0,
            'finished' => $booksFinished === count($this->ids),
            'books_finished' => $booksFinished,
        ];
    }

    /**
     * A comic's title inside its collection's own view, where the
     * collection is already named: "Buffy the Vampire Slayer Season 8" in
     * "Buffy the Vampire Slayer" is "Season 8". Only what follows the
     * collection's name after a space, colon, dash or comma, and only when
     * that says something by itself: a bare "(2019)" keeps the whole name,
     * as does a name that doesn't start with the collection's. The apps'
     * collection screens use the same rule. Pure.
     */
    public static function titleInCollection(string $name, string $collection): string
    {
        $name = trim($name);
        $collection = trim($collection);
        if ($collection === '' || mb_stripos($name, $collection) !== 0) {
            return $name;
        }
        $after = mb_substr($name, mb_strlen($collection));
        $rest = preg_replace('/^[\s:,\-\x{2013}\x{2014}]+/u', '', $after) ?? $after;
        if ($rest === $after || $rest === '' || $rest[0] === '(' || !preg_match('/[\p{L}\p{N}]/u', $rest)) {
            return $name;
        }

        return $rest;
    }

    /**
     * Series order: number first (unnumbered before numbered, as the
     * database sorts NULLs), then name, then id. The same order lists a
     * series' books and picks a book page's previous / next.
     */
    public static function compare(Novel $a, Novel $b): int
    {
        $ai = $a->series_index;
        $bi = $b->series_index;
        if (($ai === null) !== ($bi === null)) {
            return $ai === null ? -1 : 1;
        }

        return [(float) $ai, mb_strtolower((string) $a->name), (int) $a->id] <=> [(float) $bi, mb_strtolower((string) $b->name), (int) $b->id];
    }
}
