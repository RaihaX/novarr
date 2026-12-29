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
 *     none. A publisher as author ("Graphic Audio LLC.") is enough when
 *     the title leads with the series and a number ("A Court of Thorns and
 *     Roses 4: …").
 *   - Still none: the shorthand of release names, for a series the library
 *     has (releaseTitle()): "Onyx Storm (Empyrean 03) by Rebecca Yarros
 *     2025 m4b", "HP 02 Harry Potter and the Chamber of Secrets".
 *   - Every series is spelled as the library spells it (LibrarySeries), so
 *     one series is one tile: "The Expanse" becomes the books' "Expanse",
 *     "Harry Potter (Narrated by Stephen Fry)" becomes "Harry Potter".
 *     Left alone when the audiobook's book has a series: that one is shown.
 *   - A series already set (Audible's, the tags') is never replaced by
 *     another series, only respelled; its missing number is taken from the
 *     title when the title's series agrees (TitleNaming::seriesAgree()) or
 *     the title named only a number.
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
    public function __construct(private LibrarySeries $library)
    {
    }

    /**
     * What apply() would change: column => new value (empty when the
     * audiobook is already named the library's way, or when $unique and
     * the new title is another audiobook's by the same author; then only
     * a respelled series is left). Saves nothing.
     *
     * @return array<string, mixed>
     */
    public function plan(Audiobook $audiobook, bool $unique = true): array
    {
        $title = (string) $audiobook->title;
        $series = trim((string) $audiobook->series);
        $shownByBook = trim((string) $audiobook->novel?->series) !== '';
        $respelled = [];
        if ($series !== '' && !$shownByBook) {
            $spelling = $this->library->spelling($audiobook, $series, $audiobook->author);
            // Lists group without case and spacing: such a difference splits nothing.
            if (BookSeriesInfo::keyOf($spelling) !== BookSeriesInfo::keyOf($series)) {
                $respelled = ['series' => mb_substr($spelling, 0, 255)];
                $series = $spelling;
            }
        }
        $split = TitleNaming::split($title, $series !== '' ? $series : null);
        if ($series === '' && $split['series'] === null) {
            // The title names no series with a number: one the library already has?
            $split = $this->librarySeriesIn($audiobook, $title) ?? $this->releaseTitle($audiobook, $title) ?? $split;
        }
        if ($series === '' && $split['series'] !== null && !$shownByBook) {
            $split['series'] = $this->library->spelling($audiobook, $split['series'], $split['author'] ?? $audiobook->author);
        }

        $changes = $respelled;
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
            return $respelled;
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

        // Per normalised name the title contains: its spelling (the first met), every spelling, its works' authors.
        $candidates = [];
        foreach ($this->seriesRows($audiobook) as $row) {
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
            $authors = array_merge($candidate['authors'], $listed['authors']);
            if (!$listed['found'] && !self::authorAmong($audiobook->author, $authors)
                && !(self::leadsWithNumber($title, $candidate['name'])
                    && AudiobookEnricher::searchAuthor($audiobook->author) === null && LibrarySeries::oneAuthor($authors))) {
                continue;
            }

            return ['title' => $split['title'], 'series' => $candidate['name'], 'series_index' => $split['series_index'] ?? $listed['number']];
        }

        return null;
    }

    /**
     * The series $audiobook may be in, each with an author of it: its
     * book's only, when that has one; else every book's, every other
     * audiobook's and every stored list's.
     *
     * @return list<array{series: string, author: ?string}>
     */
    private function seriesRows(Audiobook $audiobook): array
    {
        $bookSeries = trim((string) $audiobook->novel?->series);
        if ($bookSeries !== '') {
            return [['series' => $bookSeries, 'author' => $audiobook->author]];
        }
        $filled = fn($query) => $query->whereNotNull('series')->where('series', '!=', '');

        return array_merge(
            $filled(Novel::query()->where('medium', Novel::MEDIUM_BOOK))->get(['series', 'author'])->toArray(),
            $filled(Audiobook::query()->whereKeyNot($audiobook->getKey()))->get(['series', 'author'])->toArray(),
            BookSeriesInfo::query()->get(['name as series', 'author'])->toArray(),
        );
    }

    /** Does $title start with the series $name (two words or more) and a number, then a separator: "A Court of Thorns and Roses 4: …"? */
    private static function leadsWithNumber(string $title, string $name): bool
    {
        return preg_match('/^(.+?)[\s,]+(?:(?:book|bk|vol|volume)\.?\s*|#\s*)?\d{1,3}(?:\.\d+)?(?::\s|\s+[-–]\s)/iu', $title, $m)
            && preg_match('/\S\s+\S/u', trim($name))
            && DuplicateSeries::normalize($m[1]) === DuplicateSeries::normalize($name);
    }

    /**
     * $title read as the shorthand of release names, for a series the
     * library has, or null:
     *
     *   - "Onyx Storm (Empyrean 03) by Rebecca Yarros 2025 m4b": the series
     *     and a number in brackets, then at most "by" an author, a year and
     *     formats. The author (the audiobook's, else the one after "by",
     *     and the two may not contradict) is one of the series', or the
     *     series has a work of that title.
     *   - "HP 02 Harry Potter and the Chamber of Secrets": the initials of
     *     the series' name (two words or more) and a number. Initials say
     *     little, so the author must be one of the series', and what follows
     *     must start with the series' name or be a work of it, and not one
     *     with another number.
     *
     * Null too when more than one series fits.
     *
     * @return ?array{title: string, series: string, series_index: ?float, author: ?string}
     */
    private function releaseTitle(Audiobook $audiobook, string $title): ?array
    {
        $author = AudiobookEnricher::searchAuthor($audiobook->author);
        $number = '(?<num>\d{1,3}(?:\.\d+)?)';
        $initials = null;
        if (preg_match('/^(?<title>.+?)\s*[(\[](?<series>[^()\[\]]*\p{L}[^()\[\]]*?)[\s,#]+(?:(?:book|bk|vol|volume)\.?\s*|#\s*)?' . $number . '\s*[)\]](?<tail>.*)$/iu', $title, $m)) {
            $tail = preg_replace('/(?:\s+[(\[]?(?:(?:19|20)\d{2}|m4b|m4a|mp3|aac|flac|unabridged|audiobook)[)\]]?)+$/iu', '', $m['tail']) ?? $m['tail'];
            if (trim($tail) !== '') {
                $by = preg_match('/^\s*by\s+(\S.*)$/iu', $tail, $t) ? AudiobookEnricher::searchAuthor($t[1]) : null;
                if ($by === null || !AuthorNames::compatible($author, $by)) {
                    return null;
                }
                $author ??= $by;
            }
        } elseif (preg_match('/^(?<series>\p{Lu}{2,8})\s*#?' . $number . '\s*[-–:.]?\s+(?<title>\p{L}.+)$/u', $title, $m)) {
            $initials = mb_strtolower($m['series']);
        } else {
            return null;
        }
        $plain = trim($m['title']);
        $index = (float) $m['num'];

        $candidates = [];
        foreach ($this->seriesRows($audiobook) as $row) {
            $name = trim((string) $row['series']);
            $key = DuplicateSeries::normalize($name);
            if ($key === '' || ($initials === null ? $key !== DuplicateSeries::normalize($m['series']) : !in_array($initials, self::initials($name), true))) {
                continue;
            }
            $candidates[$key] ??= ['name' => $name, 'spellings' => [], 'authors' => []];
            $candidates[$key]['spellings'][$name] = true;
            $candidates[$key]['authors'][] = (string) ($row['author'] ?? '');
        }

        $found = [];
        foreach ($candidates as $key => $candidate) {
            $listed = $this->listed(array_map('strval', array_keys($candidate['spellings'])), $plain);
            $byAuthor = self::authorAmong($author, array_merge($candidate['authors'], $listed['authors']));
            $fits = $initials === null
                ? $byAuthor || $listed['found']
                : $byAuthor && ($listed['found'] || str_starts_with(DuplicateSeries::normalize($plain), (string) $key))
                    && ($listed['number'] === null || $listed['number'] === $index);
            if ($fits) {
                $found[] = ['title' => $plain, 'series' => $candidate['name'], 'series_index' => $index, 'author' => $author];
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The initials a series name of two words or more goes by, lower case,
     * with and without a leading "The": "tsa" and "sa" for The Stormlight
     * Archive.
     *
     * @return list<string>
     */
    private static function initials(string $name): array
    {
        $of = function (string $name): ?string {
            $words = preg_split('/[^\p{L}\p{N}]+/u', str_replace(["'", "\u{2019}"], '', mb_strtolower($name)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            return count($words) >= 2 ? implode('', array_map(fn(string $w) => mb_substr($w, 0, 1), $words)) : null;
        };

        return array_values(array_filter([$of($name), $of(preg_replace('/^the\s+/iu', '', $name) ?? $name)]));
    }

    /**
     * What the stored reading orders (BookSeriesInfo::entries) of a series,
     * under any of its $spellings, and the library's books in it say of the
     * work titled $title: found (titles compared normalised), its number
     * there, and the authors the lists name.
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
        if (!$out['found'] && $key !== '') {
            foreach (Novel::query()->where('medium', Novel::MEDIUM_BOOK)->whereIn('series', $spellings)->get(['name', 'series_index']) as $book) {
                if (DuplicateSeries::normalize((string) $book->name) === $key) {
                    $out['found'] = true;
                    $out['number'] = BookSeries::index($book->series_index);
                    break;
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
