<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Books\AuthorNames;
use App\Books\BookSeries;
use App\Books\TitleNaming;
use App\BookSeriesInfo;
use App\Novel;
use App\Services\DuplicateSeries;

/**
 * An audiobook named the library's way (App\Books\TitleNaming): the title
 * is the work's own ("Evershore"), the series and its number go to series
 * / series_index ("Skyward Flight", 3), as every list prints them
 * (BookSeries::label()).
 *
 *   - A changed title keeps what the files said in original_title, the
 *     first time only (a later rename never overwrites it), so Audible, the
 *     matcher and requests still find it by the long form.
 *   - No series yet: the title's series and number are taken.
 *   - No series yet and the title names none with a number: a series the
 *     LIBRARY already has (a book's, another audiobook's, a stored series
 *     list's) is recognised in the title, where TitleNaming reads a known
 *     series: "Dawnshard : The Stormlight Archive" becomes "Dawnshard" of
 *     The Stormlight Archive, spelled as the library spells it so the
 *     shelf groups them. Only when the library backs it up: the series'
 *     stored reading order (BookSeriesInfo::entries) lists the title, or
 *     the author is one of the series' (librarySeriesIn()). Its number,
 *     when the title gives none, is the list's for that title (3.5), else
 *     none.
 *   - A series already set (Audible's, the tags'): never overwritten; its
 *     missing number is taken from the title when the title's series agrees
 *     (TitleNaming::seriesAgree()) or the title named only a number.
 *   - Never a number without a series.
 *   - Never two audiobooks by one author under one title: when another
 *     audiobook by the same author already has the plain title
 *     (TitleNaming::collides()), nothing changes (the long title is kept:
 *     "Desire: A LitRPG Adventure (Volume 2)" beside volume 1, renamed).
 *     `library:titles` checks a whole run at once and passes $unique false.
 *
 * Runs on arrival (AudiobookImporter, after the Audible lookup and before
 * matching), after "Look up on Audible", in `audiobooks:enrich` and in
 * `library:titles`. Running it again changes nothing.
 */
class AudiobookNaming
{
    /**
     * What apply() would change: column => new value (empty when the
     * audiobook is already named the library's way, or when $unique and
     * the new title is another audiobook's by the same author). Saves
     * nothing.
     *
     * @return array<string, mixed>
     */
    public function plan(Audiobook $audiobook, bool $unique = true): array
    {
        $title = (string) $audiobook->title;
        $series = trim((string) $audiobook->series);
        $split = TitleNaming::split($title, $series !== '' ? $series : null);
        if ($series === '' && $split['series'] === null) {
            // The title names no series with a number: one the library already has?
            $split = $this->librarySeriesIn($audiobook, $title) ?? $split;
        }

        $changes = [];
        $plain = mb_substr($split['title'], 0, 255);
        if ($plain !== $title && $plain !== '') {
            $changes['title'] = $plain;
            if ($audiobook->original_title === null) {
                $changes['original_title'] = mb_substr($title, 0, 255);
            }
        }

        $index = BookSeries::index($split['series_index']);
        if ($series === '') {
            if ($split['series'] !== null) {
                $changes['series'] = mb_substr($split['series'], 0, 255);
                $changes['series_index'] = $index;
            }
        } elseif ($audiobook->series_index === null && $index !== null
            && ($split['series'] === null || TitleNaming::seriesAgree($split['series'], $series))) {
            $changes['series_index'] = $index;
        }

        if ($unique && isset($changes['title']) && $this->titleTaken($audiobook, $changes['title'])) {
            return [];
        }

        return $changes;
    }

    /**
     * $title read with a series the library already has: the split
     * (TitleNaming::split() with that series known) when the title names
     * one, else null. A title with no separator and no brackets has no
     * place for a series note, so nothing is read then.
     *
     * An audiobook whose book is in a series can only be in that one. For
     * any other, every series of a book, of another audiobook or of a
     * stored series list is tried, the longest name first ("Skyward
     * Flight" before "Skyward"), and the library must back the match up:
     * the series' stored reading order lists the plain title, or the
     * author is one of the series' (of a work in it here, or on its
     * list). Without that "Star Wars: Lost Stars" would become "Star Wars"
     * of an unrelated series named The Lost Stars. Of two spellings of one
     * name the first met wins (a book's, then an audiobook's, then a
     * list's), since the shelf groups by the name as spelled.
     *
     * @return ?array{title: string, series: string, series_index: ?float}
     */
    private function librarySeriesIn(Audiobook $audiobook, string $title): ?array
    {
        if (!preg_match('/:\s|\s[-–]\s|[\)\]]\s*$/u', $title)) {
            return null;
        }
        $whole = DuplicateSeries::normalize($title);

        $bookSeries = trim((string) $audiobook->novel?->series);
        if ($bookSeries !== '') {
            $rows = [['series' => $bookSeries, 'author' => $audiobook->author]];
        } else {
            $filled = fn($query) => $query->whereNotNull('series')->where('series', '!=', '');
            $rows = array_merge(
                $filled(Novel::query()->where('medium', Novel::MEDIUM_BOOK))->get(['series', 'author'])->toArray(),
                $filled(Audiobook::query()->whereKeyNot($audiobook->getKey()))->get(['series', 'author'])->toArray(),
                BookSeriesInfo::query()->get(['name as series', 'author'])->toArray(),
            );
        }

        // Per normalised name the title contains: its spelling (the first met), every spelling, its works' authors.
        $candidates = [];
        foreach ($rows as $row) {
            $name = trim((string) $row['series']);
            $key = DuplicateSeries::normalize($name);
            if ($key === '' || $key === $whole || !str_contains($whole, $key)) {
                continue;
            }
            $candidates[$key] ??= ['name' => $name, 'spellings' => [], 'authors' => []];
            $candidates[$key]['spellings'][$name] = true;
            $candidates[$key]['authors'][] = (string) ($row['author'] ?? '');
        }
        uksort($candidates, fn(string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($candidates as $candidate) {
            $split = TitleNaming::split($title, $candidate['name']);
            if ($split['series'] === null || !TitleNaming::seriesAgree($split['series'], $candidate['name'])) {
                continue;
            }
            $listed = $this->listed(array_keys($candidate['spellings']), $split['title']);
            if (!$listed['found'] && !self::authorAmong($audiobook->author, array_merge($candidate['authors'], $listed['authors']))) {
                continue;
            }

            return ['title' => $split['title'], 'series' => $candidate['name'], 'series_index' => $split['series_index'] ?? $listed['number']];
        }

        return null;
    }

    /**
     * What the stored reading orders (BookSeriesInfo::entries) of a series,
     * under any of its $spellings, say of the work titled $title: found
     * (it is on a list, titles compared normalised), its number there, and
     * the authors the lists name.
     *
     * @param  list<string>  $spellings
     * @return array{found: bool, number: ?float, authors: list<string>}
     */
    private function listed(array $spellings, string $title): array
    {
        $out = ['found' => false, 'number' => null, 'authors' => []];
        $key = DuplicateSeries::normalize($title);
        foreach (BookSeriesInfo::query()->whereIn('key', array_map([BookSeriesInfo::class, 'keyOf'], $spellings))->get() as $info) {
            $out['authors'][] = (string) $info->author;
            foreach ((array) $info->entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $out['authors'][] = implode(', ', array_map('strval', (array) ($entry['authors'] ?? [])));
                if (!$out['found'] && $key !== '' && DuplicateSeries::normalize((string) ($entry['title'] ?? '')) === $key) {
                    $out['found'] = true;
                    $out['number'] = BookSeries::index($entry['position'] ?? null);
                }
            }
        }

        return $out;
    }

    /** Is $author a named person who is one of $authors' people (AuthorNames::compatible(), both sides known)? */
    private static function authorAmong(?string $author, array $authors): bool
    {
        if (AuthorNames::people((string) $author) === []) {
            return false;
        }
        foreach (array_unique($authors) as $other) {
            if (AuthorNames::people((string) $other) !== [] && AuthorNames::compatible($author, $other)) {
                return true;
            }
        }

        return false;
    }

    /** Has another audiobook by $audiobook's author the title $title already? */
    public function titleTaken(Audiobook $audiobook, string $title): bool
    {
        return Audiobook::query()
            ->whereKeyNot($audiobook->getKey())
            ->whereRaw('LOWER(TRIM(title)) = ?', [TitleNaming::titleKey($title)])
            ->get(['id', 'title', 'author'])
            ->contains(fn(Audiobook $other) => TitleNaming::collides($title, $audiobook->author, (string) $other->title, $other->author));
    }

    /**
     * Name $audiobook the library's way and save it when anything changed
     * (as AudiobookEnricher::enrich() saves what it fills).
     *
     * @return list<string> the columns changed (title, original_title, series, series_index)
     */
    public function apply(Audiobook $audiobook): array
    {
        $changes = $this->plan($audiobook);
        if ($changes === []) {
            return [];
        }
        $audiobook->forceFill($changes)->save();

        return array_keys($changes);
    }
}
