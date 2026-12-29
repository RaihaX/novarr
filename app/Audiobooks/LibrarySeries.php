<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Books\AuthorNames;
use App\BookSeriesInfo;
use App\Novel;
use App\Services\DuplicateSeries;

/**
 * The name the library already uses for an audiobook's series, so that one
 * series is one tile. Lists group by the name as spelled
 * (BookSeriesInfo::keyOf()), and Audible and the files spell it their own
 * way: "The Expanse" beside the books' "Expanse", "Harry Potter (Narrated
 * by Stephen Fry)" beside "Harry Potter".
 *
 * Two names are one series only when they are equal without case,
 * punctuation and a leading "the" (DuplicateSeries::normalize()), a note
 * about the recording left out (clean()). Never when one merely contains the
 * other (TitleNaming::seriesAgree() is too loose here): "Star Wars: Thrawn"
 * and "Star Wars: The Thrawn Trilogy" are two series.
 */
class LibrarySeries
{
    /** What a bracketed note about the recording, not the series, starts with. */
    private const RECORDING_NOTE = '/^(?:(?:narrated|read|performed)\s+by\b|(?:un)?abridged\b|full[\s-]cast\b|dramati[sz]ed\b|graphic\s?audio\b|audio\s?books?\b|audio\s+editions?\b)/iu';

    /** A series name without trailing bracketed notes about the recording: "Harry Potter (Narrated by Stephen Fry)" is "Harry Potter". Pure. */
    public static function clean(string $series): string
    {
        $series = trim($series);
        while (($split = DuplicateSeries::splitNote($series)) !== null && preg_match(self::RECORDING_NOTE, $split['note'])) {
            $series = $split['title'];
        }

        return $series;
    }

    /**
     * $series as the library spells it for $audiobook, else cleaned.
     *
     * The books' spelling wins; without a book in the series, the
     * audiobooks' (this one's own included, so that two audiobooks settle on
     * one spelling and never swap). Of several, the most used, then the
     * oldest work's. Only works whose author does not contradict $author
     * count; when $author names nobody, only a name that is one author's in
     * the library.
     */
    public function spelling(Audiobook $audiobook, string $series, ?string $author): string
    {
        $series = self::clean($series);
        $key = DuplicateSeries::normalize($series);
        if ($key === '') {
            return $series;
        }
        $same = fn(array $row) => DuplicateSeries::normalize($row['series']) === $key;

        $books = Novel::query()->where('medium', Novel::MEDIUM_BOOK)->whereNotNull('series')->where('series', '!=', '')
            ->orderBy('id')->get(['id', 'series', 'author'])
            ->map(fn(Novel $n) => ['series' => trim((string) $n->series), 'author' => $n->author])->filter($same)->values()->all();
        // An audiobook whose book has a series is shown under the book's: its own name is not in use.
        $audiobooks = Audiobook::query()->with('novel')->whereNotNull('series')->where('series', '!=', '')
            ->whereKeyNot($audiobook->getKey())->get(['id', 'series', 'author', 'novel_id'])
            ->filter(fn(Audiobook $a) => trim((string) $a->novel?->series) === '')
            ->map(fn(Audiobook $a) => ['id' => (int) $a->id, 'series' => self::clean((string) $a->series), 'author' => $a->author])
            ->push(['id' => (int) $audiobook->getKey(), 'series' => $series, 'author' => $author])
            ->filter($same)->sortBy('id')->values()->all();

        $person = AudiobookEnricher::searchAuthor($author);
        foreach ([$books, $audiobooks] as $rows) {
            if ($person === null && !self::oneAuthor(array_column($rows, 'author'))) {
                return $series;
            }
            $rows = array_filter($rows, fn(array $row) => AuthorNames::compatible($person, AudiobookEnricher::searchAuthor($row['author'])));
            if ($rows !== []) {
                return self::mostUsed(array_column($rows, 'series'));
            }
        }

        return $series;
    }

    /**
     * Can $authors all be one author's works (every named one compatible
     * with every other)? Placeholders and publishers name nobody. Pure.
     *
     * @param  list<?string>  $authors
     */
    public static function oneAuthor(array $authors): bool
    {
        $people = array_values(array_unique(array_filter(array_map(fn($a) => AudiobookEnricher::searchAuthor($a), $authors))));
        foreach ($people as $i => $person) {
            foreach (array_slice($people, $i + 1) as $other) {
                if (!AuthorNames::compatible($person, $other)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** The spelling most of $names have (as lists group them, keyOf()); of equals, the first met. */
    private static function mostUsed(array $names): string
    {
        $counts = [];
        $spelled = [];
        foreach ($names as $name) {
            $key = 'k' . BookSeriesInfo::keyOf($name); // the prefix keeps "1632" a string
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            $spelled[$key] ??= $name;
        }

        return $spelled[array_search(max($counts), $counts, true)];
    }
}
