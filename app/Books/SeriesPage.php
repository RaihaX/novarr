<?php

namespace App\Books;

use App\Audiobook;
use App\BookSeriesInfo;
use App\Http\Controllers\Api\V1\Presenter;
use App\Jobs\RunNovelCommand;
use App\Novel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One BOOK series as the series page (/series?name=) and GET /api/v1/series
 * show it: built here once, so the two cannot drift.
 *
 * The entries are the catalogue's reading order (BookSeriesInfo::entries,
 * from SeriesCatalogue::readingOrder()) with the library's works put in
 * their place, and every work of the library that the catalogue does not
 * list merged in by its own number: nothing the library has is hidden.
 *
 * A work (SeriesWorks::units(): a book with its audiobooks, or an
 * audiobook alone) is a catalogue entry when:
 *   1. its title and author are the entry's (BookLookup's rules, also by a
 *      book's other names and an audiobook's files' title); the best match
 *      when several entries would do (BookLookup compares titles without
 *      their subtitle and numbers, so every "Star Force: …" is the same
 *      title to it): the most similar title, +1 for the very same words
 *      (titleWords(): case and punctuation aside), up to +0.2 for how alike
 *      the whole titles are, +0.5 when both hold numbers and the same ones
 *      in the same order (titleNumbers(): "Mak'to'ran (3)" is "Mak'to'ran
 *      3", not "Mak'to'ran 4"), +0.25 when the work's number in the series
 *      is the entry's position; ties: the first entry. A title the series'
 *      name leads is compared without it (plainTitle(): the library's
 *      "Star Trek: Voyager - 012 - Bless the Beasts" is the catalogue's
 *      "Bless the Beasts"), and authors that share a person are the same
 *      (an author field may name several). The works with the best
 *      matches have their entries first: "Forever Free" is "Forever Free"
 *      before "Forever Peace", which resembles it, could be;
 *  1b. else, for an entry no work matched, it is the only work with the
 *      entry's whole title, word for word, and the two name an author of
 *      the same surname (sameWholeTitle(): Hardcover's "The Road to Dune"
 *      is by a "Kevin J. Herbert");
 *   2. else, for an entry no work matched by title, its number in the
 *      series is the entry's position and its authors do not contradict
 *      the entry's (AuthorNames::compatible()).
 * An entry takes one book (a second one is listed on its own) and any
 * number of audiobooks.
 *
 * A row matched by number only (rule 2) shows the library's title, not the
 * entry's: Hardcover's list may hold only a translation there ("Galaksi
 * Çöküyor" for the library's "Foundation's Edge"). Not when the library's
 * only puts more in front of it ("Star Trek: Voyager - 001 - Caretaker" is
 * shown as "Caretaker": numberedTitle()). An entry of the owner's own list
 * (SeriesList) keeps the title the owner gave it.
 *
 * A row the catalogue lists is numbered by the catalogue, unless the page
 * follows the library's numbering (followsLibraryNumbering()): the works
 * matched by title and numbered differently from their entries are at
 * least two, and more than those numbered the same together with those
 * rule 2 would place at their own number, and the library has numbered
 * works the catalogue does not list. "Dune" in the
 * library is 17 books in story order (Dune is 7, Dune Messiah 9), while the
 * catalogue lists nine from 0 to 8 (Dune is 1, Dune Messiah 2): on one page
 * the two numberings would put two books at 1 and leave 7 and 9 as gaps.
 * There a catalogue row takes the number of the work it holds, a row the
 * library lacks has none, and rule 2 is not used: the library's number 4
 * (House Atreides) is not the catalogue's (God Emperor of Dune).
 *
 * The catalogue's series is the library's only while one of the library's
 * works is by its author (SeriesCatalogue::isForeign()): B.V. Larson's
 * "Star Force" on the row of Aer-Ki Jyr's is left out of the page, which
 * then shows the library's own books and author until the row is asked
 * again.
 *
 * Entries are in series order, by the number each row has on the page:
 * unnumbered first, then the number, then the catalogue's rows in its order
 * before the library's own.
 *
 * Gaps (gaps()) are the whole numbers from 1 to the highest number on the
 * page that no row holds, in the library or in the catalogue's list, as
 * runs ("Books 11–26"): what lies between when the catalogue has no list
 * or a short one. Novellas (2.5) and unnumbered rows hold no number; past
 * 500 a "number" is a year or a code and nothing is worked out.
 */
final class SeriesPage
{
    /**
     * The series, or null when the library has no work of it.
     *
     * @return ?array{
     *     key: string, name: string, info: ?BookSeriesInfo, author: ?string, description: ?string,
     *     books_count: ?int, completed: ?bool, source: ?string, url: ?string, in_library: int,
     *     entries: list<array>, gaps: list<array{from: int, to: int, count: int}>,
     *     books: \Illuminate\Support\Collection, audiobooks: \Illuminate\Support\Collection
     * }
     *   each entry: {position: ?float, title: string, authors: list<string>, author: ?string, year: ?int,
     *   cover_url: ?string (the library's own cover, absolute, else the catalogue's), catalogue_cover_url: ?string,
     *   in_library: bool, novel: ?Novel, audiobooks: list<Audiobook>, request_query: ?string, catalogue: bool}
     */
    public static function build(string $name): ?array
    {
        $key = BookSeriesInfo::keyOf($name);
        if ($key === '') {
            return null;
        }
        $works = SeriesWorks::load($key);
        if ($works['books']->isEmpty() && $works['audiobooks']->isEmpty()) {
            return null;
        }

        return static::assemble($key, $works, BookSeriesInfo::where('key', $key)->first());
    }

    /**
     * build() from works and a row already loaded. $light (the series index,
     * SeriesIndex): no cover addresses (the rows carry no cover) and no
     * works brought in by the catalogue's list (withListedWorks():
     * statements per series; the nightly job files those works under the
     * series, so the difference lasts until its next run).
     *
     * @param  array{books: \Illuminate\Support\Collection, audiobooks: \Illuminate\Support\Collection}  $works  SeriesWorks::load()'s
     * @return array  build()'s
     */
    public static function assemble(string $key, array $works, ?BookSeriesInfo $info, bool $light = false): array
    {
        // A catalogue series none of the library's works is by (another author's of the same name, stored
        // before a name stopped being enough) is not shown: the row is read as never asked, here only, so
        // the page lists the library's own books and its first-visit refresh (queueFirstRefresh()) puts
        // the row right.
        if ($info !== null && SeriesCatalogue::isForeign($info, SeriesCatalogue::authorsOf(SeriesWorks::units($works['books'], $works['audiobooks'])))) {
            $info = (clone $info)->forceFill(SeriesCatalogue::unlinkedValues($info) + ['checked_at' => null]);
        }
        // The owner's list (SeriesList) brings no work in: the nightly job adopts by Hardcover's only.
        if (!$light && $info !== null && is_array($info->entries) && $info->entries !== [] && !$info->hasOwnersList()) {
            $works = static::withListedWorks($works, (string) $info->name, $info->entries);
        }
        $units = SeriesWorks::units($works['books'], $works['audiobooks']);
        // The name: the table's (the books' most common spelling), else the works' own.
        $shown = $info?->name ?? static::fallbackName($works);
        $entries = static::entries(is_array($info?->entries) ? $info->entries : [], $units, (string) $shown, !$light, (bool) $info?->hasOwnersList());

        return [
            'key' => $key,
            'name' => $shown,
            'info' => $info,
            'author' => $info?->author ?: static::commonAuthor($units),
            'description' => $info?->description ?: null,
            'books_count' => $info?->books_count,
            'completed' => $info?->completed,
            'source' => $info?->source,
            'url' => $info?->hardcoverUrl(),
            'in_library' => count(array_filter($entries, fn(array $e) => $e['in_library'])),
            'entries' => $entries,
            'gaps' => static::gaps($entries),
            'books' => $works['books'],
            'audiobooks' => $works['audiobooks'],
        ];
    }

    /**
     * A book with no series of its own that one stored reading order lists
     * (the nightly job would adopt it, and build() already shows it there):
     * that series for the book page's "Book 4 of Skyward" line. The same
     * rule build() brings works in by (SeriesCatalogue::adoptions()), over
     * every row with a catalogue list (never the owner's: build() adopts by
     * Hardcover's only). Null when the book has a series, when no list or
     * more than one lists it (never a guess), or when it is not on the page.
     * One statement when nothing lists it; build()'s when one does.
     *
     * @return ?array{name: string, position: ?float, books: \Illuminate\Support\Collection}
     *   books: the library's books on the page in its order (id, name), the book among them
     */
    public static function listedSeriesOf(Novel $book): ?array
    {
        $source = (string) $book->series_source;
        if (trim((string) $book->series) !== '' || !$book->isBook()
            || ($source !== '' && !in_array($source, SeriesCatalogue::ADOPTABLE_SOURCES, true))) {
            return null;
        }
        $row = [
            'id' => (int) $book->id,
            'titles' => array_values(array_filter([(string) $book->name, ...array_map('strval', (array) ($book->alternative_titles ?? []))])),
            'author' => $book->author,
            'series' => $book->series,
            'series_source' => $book->series_source,
        ];

        $found = [];
        $infos = BookSeriesInfo::whereNotNull('entries')->whereNull('entries_edited_at')->get(['id', 'name', 'entries']);
        foreach ($infos as $info) {
            if (!is_array($info->entries) || $info->entries === []) {
                continue;
            }
            $decided = SeriesCatalogue::adoptions($info->entries, [$row], []);
            if (array_key_exists((int) $book->id, $decided['books'])) {
                $found[] = $info;
            }
        }
        if (count($found) !== 1) {
            return null;
        }

        $page = static::build((string) $found[0]->name);
        $books = collect();
        $position = null;
        $here = false;
        foreach ($page['entries'] ?? [] as $entry) {
            if ($entry['novel'] === null) {
                continue;
            }
            $books->push($entry['novel']);
            if ((int) $entry['novel']->id === (int) $book->id) {
                [$position, $here] = [$entry['position'], true];
            }
        }

        return $here ? ['name' => (string) $page['name'], 'position' => $position, 'books' => $books] : null;
    }

    /**
     * The works the catalogue's entries name that the nightly job would
     * bring into the series (SeriesCatalogue::adoptions()), added as if it
     * had: shown in the library at once, before their series is rewritten.
     * Their series and number are set in memory only. Five statements at
     * most (SeriesCatalogue::candidateWorks()).
     */
    private static function withListedWorks(array $works, string $name, array $entries): array
    {
        $candidates = SeriesCatalogue::candidateWorks(array_map(fn($e) => (string) ($e['title'] ?? ''), $entries));
        $decided = SeriesCatalogue::adoptions($entries, $candidates['books'], $candidates['audiobooks']);

        $books = $works['books'];
        foreach ($decided['books'] as $id => $position) {
            if (!isset($books[$id])) {
                $book = $candidates['novels'][$id];
                $book->setAttribute('series', $name);
                $book->setAttribute('series_index', $position);
                $books[$id] = $book;
            }
        }
        $audiobooks = $works['audiobooks']->keyBy('id');
        foreach ($candidates['audiobook_models'] as $a) {
            $id = (int) $a->id;
            if (isset($audiobooks[$id])) {
                continue;
            }
            if (array_key_exists($id, $decided['audiobooks'])) {
                $a->setAttribute('series', $name);
                $a->setAttribute('series_index', $decided['audiobooks'][$id]);
                $audiobooks[$id] = $a;
            } elseif ($a->novel_id !== null && array_key_exists((int) $a->novel_id, $decided['books'])) {
                $audiobooks[$id] = $a; // through its book
            }
        }

        return [
            'books' => $books->sort([SeriesCard::class, 'compare'])->keyBy('id'),
            'audiobooks' => $audiobooks->values(),
        ];
    }

    /**
     * The catalogue's entries with the library's works matched in, and the
     * works it does not list added: the page's rows in series order. A
     * catalogue row has the catalogue's position, or, when the page follows
     * the library's numbering, that of the first of its works with a number
     * (Dune is 7, not 1) and none when there is no such work. Its authors,
     * year and catalogue cover are the catalogue's either way; so is its
     * title, unless its works were matched by their number only: then it is
     * numberedTitle()'s (not on the owner's list: $ownersList).
     *
     * @param  list<array>  $catalogue  BookSeriesInfo::entries
     * @param  list<array>  $units  SeriesWorks::units()
     * @param  ?string  $series  the series' name: titles are matched without it (plainTitle())
     * @param  bool  $covers  false: the library's covers are not looked up (cover_url is the catalogue's)
     * @param  bool  $ownersList  the catalogue's entries are the owner's own list (its titles are kept)
     * @return list<array>
     */
    public static function entries(array $catalogue, array $units, ?string $series = null, bool $covers = true, bool $ownersList = false): array
    {
        $catalogue = array_values(array_filter($catalogue, fn($e) => is_array($e) && trim((string) ($e['title'] ?? '')) !== ''));
        [$assigned, $left, $librarysNumbers, $byNumber] = static::assign($catalogue, $units, $series);

        $entries = [];
        foreach ($catalogue as $i => $c) {
            $authors = array_values(array_filter(array_map('strval', (array) ($c['authors'] ?? []))));
            $works = array_map(fn(int $u) => $units[$u], $assigned[$i] ?? []);
            $position = BookSeries::index($c['position'] ?? null);
            if ($librarysNumbers) {
                $position = null;
                foreach ($works as $work) {
                    $position ??= $work['series_index'];
                }
            }
            $entries[] = static::entry(
                $position,
                !$ownersList && in_array($i, $byNumber, true) ? static::numberedTitle(static::unitTitle($works), trim((string) $c['title'])) : trim((string) $c['title']),
                $authors,
                is_numeric($c['year'] ?? null) ? (int) $c['year'] : null,
                is_string($c['cover_url'] ?? null) ? $c['cover_url'] : null,
                $works,
                true,
                $covers,
            );
        }
        foreach ($left as $u) {
            $unit = $units[$u];
            $first = $unit['audiobooks'][0] ?? null;
            $entries[] = static::entry($unit['series_index'], static::unitTitle([$unit]), $unit['authors'], $first?->year ? (int) $first->year : null, null, [$unit], false, $covers);
        }

        // Series order (SeriesCard::compare's): unnumbered first, then the number, then the title. Stable.
        $order = array_keys($entries);
        usort($order, function (int $x, int $y) use ($entries) {
            $a = $entries[$x]['position'];
            $b = $entries[$y]['position'];
            if (($a === null) !== ($b === null)) {
                return $a === null ? -1 : 1;
            }

            return [(float) $a, $x] <=> [(float) $b, $y];
        });

        return array_map(fn(int $i) => $entries[$i], $order);
    }

    /**
     * The library's title of a row's works: its book's, else its first audiobook's.
     *
     * @param  non-empty-list<array>  $units
     */
    private static function unitTitle(array $units): string
    {
        foreach ($units as $unit) {
            if ($unit['novel'] !== null) {
                return (string) $unit['novel']->name;
            }
        }

        return (string) $units[0]['audiobooks'][0]->displayTitle();
    }

    /**
     * The title of a row matched by number only: the library's, unless it
     * ends in the catalogue's whole title, which is then the same without
     * what a library files it under. Pure.
     */
    private static function numberedTitle(string $ours, string $catalogues): string
    {
        $theirs = static::titleWords($catalogues);

        return $theirs !== '' && str_ends_with(' ' . static::titleWords($ours), ' ' . $theirs) ? $catalogues : $ours;
    }

    /**
     * The series page's rows: an entry listed twice (the same position and
     * the same title by titleWords(), e.g. the catalogue's entry and a
     * second copy of its book that entries() lists on its own) as one row.
     * The first keeps its place and takes the other's audiobooks; a second
     * book goes to more_novels (still shown, never hidden). The page only:
     * the API lists entries() as they are. Pure.
     *
     * @param  list<array>  $entries  entries() in series order
     * @return list<array>  the same rows, each with more_novels: list<Novel>
     */
    public static function collapsed(array $entries): array
    {
        $rows = [];
        $at = [];
        foreach ($entries as $entry) {
            $entry['more_novels'] ??= [];
            $key = $entry['position'] === null ? null : BookSeries::formatIndex($entry['position']) . '|' . static::titleWords((string) $entry['title']);
            if ($key === null || !isset($at[$key])) {
                if ($key !== null) {
                    $at[$key] = count($rows);
                }
                $rows[] = $entry;
                continue;
            }
            $row = &$rows[$at[$key]];
            if ($entry['novel'] !== null) {
                if ($row['novel'] === null) {
                    $row['novel'] = $entry['novel'];
                    $row['cover_url'] = $entry['cover_url'];
                } elseif ((int) $row['novel']->id !== (int) $entry['novel']->id) {
                    $row['more_novels'][] = $entry['novel'];
                }
            }
            $ids = array_map(fn($a) => (int) $a->id, $row['audiobooks']);
            foreach ($entry['audiobooks'] as $a) {
                if (!in_array((int) $a->id, $ids, true)) {
                    $row['audiobooks'][] = $a;
                }
            }
            $row['year'] ??= $entry['year'];
            $row['catalogue'] = $row['catalogue'] || $entry['catalogue'];
            $row['in_library'] = $row['in_library'] || $entry['in_library'];
            if ($row['in_library']) {
                $row['request_query'] = null;
            }
            unset($row);
        }

        return $rows;
    }

    /**
     * The page's "<held> of <listed> in your library": listed is every book
     * the reading order shows (a row each, and each number of a gap), held
     * the rows the library has (one each, however many copies or
     * audiobooks). Pure.
     *
     * @param  list<array{in_library: bool}>  $rows  collapsed()'s
     * @param  list<array{count: int}>  $gaps  gaps()'s
     * @return array{held: int, listed: int}
     */
    public static function libraryLine(array $rows, array $gaps): array
    {
        return [
            'held' => count(array_filter($rows, fn(array $r) => $r['in_library'])),
            'listed' => count($rows) + array_sum(array_map(fn(array $g) => (int) $g['count'], $gaps)),
        ];
    }

    /** A number above this is a year or a code, not a count: no gaps are worked out. */
    public const MAX_GAP_NUMBER = 500;

    /**
     * The whole numbers of the series no row holds, as runs, ascending: in
     * 1..the highest number held, each maximal run of numbers no entry's
     * position is (within 0.005). Every entry counts, in the library or
     * not; novellas (2.5) and unnumbered entries hold nothing. [] when no
     * number is held or the highest is past MAX_GAP_NUMBER. Pure.
     *
     * @param  list<array{position: ?float}>  $entries
     * @return list<array{from: int, to: int, count: int}>
     */
    public static function gaps(array $entries): array
    {
        $held = [];
        foreach ($entries as $entry) {
            $position = $entry['position'] ?? null;
            if (!is_int($position) && !is_float($position)) {
                continue;
            }
            $n = (int) round($position);
            if ($n >= 1 && abs($position - $n) <= 0.005) {
                $held[$n] = true;
            }
        }
        if ($held === []) {
            return [];
        }
        $top = max(array_keys($held));
        if ($top > self::MAX_GAP_NUMBER) {
            return [];
        }

        $gaps = [];
        $from = null;
        for ($n = 1; $n <= $top; $n++) {
            if (!isset($held[$n])) {
                $from ??= $n;
                continue;
            }
            if ($from !== null) {
                $gaps[] = ['from' => $from, 'to' => $n - 1, 'count' => $n - $from];
                $from = null;
            }
        }

        return $gaps;
    }

    /**
     * The page's rows in order: ['entry' => …] for each entry (in their
     * order) and ['gap' => …] for each gap, placed just before the first
     * entry numbered past the gap's end (unnumbered entries come first and
     * never follow a gap). Pure.
     *
     * @param  list<array>  $entries  in series order (entries())
     * @param  list<array{from: int, to: int, count: int}>  $gaps  gaps()'s
     * @return list<array{entry: array}|array{gap: array{from: int, to: int, count: int}}>
     */
    public static function withGaps(array $entries, array $gaps): array
    {
        $rows = [];
        $g = 0;
        foreach ($entries as $entry) {
            $position = $entry['position'] ?? null;
            if (is_int($position) || is_float($position)) {
                while (isset($gaps[$g]) && $position > $gaps[$g]['to']) {
                    $rows[] = ['gap' => $gaps[$g++]];
                }
            }
            $rows[] = ['entry' => $entry];
        }
        // Never by gaps()'s construction; kept so no gap is lost.
        while (isset($gaps[$g])) {
            $rows[] = ['gap' => $gaps[$g++]];
        }

        return $rows;
    }

    /**
     * Which works are which catalogue entries (the class comment's rules),
     * and whether the page follows the library's numbering, decided once
     * the titles are matched: the positions are then not comparable, and no
     * work is matched by its number. Pure.
     *
     * @param  list<array{title: string, authors?: list<string>, position?: mixed}>  $catalogue
     * @param  list<array{novel: ?Novel, titles: list<string>, authors: list<string>, series_index: ?float}>  $units
     * @return array{0: array<int, list<int>>, 1: list<int>, 2: bool, 3: list<int>}
     *   entry index => unit indexes; the units left over; follows the library's numbering;
     *   the entries whose works were matched by their number only (rule 2)
     */
    public static function assign(array $catalogue, array $units, ?string $series = null): array
    {
        $assigned = [];
        $hasBook = [];
        $left = [];
        $unlisted = [];   // the left-over units no entry's title is (a second copy of a listed book is not one)
        $plain = [];      // per entry: its title without the series' name
        // 1. By title and author: each unit to its most similar entry. A title the series' name leads is
        //    compared without it (plainTitle()); any other also with the entry's title as it is, so that
        //    "Supreme Magus" still is "Supreme Magus: A New Life".
        $bestOf = [];
        $scoreOf = [];
        foreach ($units as $u => $unit) {
            $best = null;
            $bestScore = -1.0;
            foreach ($catalogue as $i => $c) {
                $whole = trim((string) $c['title']);
                $plain[$i] ??= static::plainTitle($whole, $series);
                $authors = array_values(array_map('strval', (array) ($c['authors'] ?? [])));
                $position = BookSeries::index($c['position'] ?? null);
                $atPosition = $position !== null && $unit['series_index'] !== null && abs($unit['series_index'] - $position) <= 0.001;
                foreach ($unit['titles'] as $ours) {
                    $ourPlain = static::plainTitle($ours, $series);
                    $pairs = [[$ourPlain, $plain[$i]]];
                    if ($ourPlain === trim($ours) && $plain[$i] !== $whole) {
                        $pairs[] = [$ourPlain, $whole];
                    }
                    foreach ($pairs as [$ours, $title]) {
                        if (!static::sameTitleAndAuthor($ours, $unit['authors'], $title, $authors)) {
                            continue;
                        }
                        $ourNumbers = static::titleNumbers($ours);
                        $ourWords = static::titleWords($ours);
                        $theirWords = static::titleWords($title);
                        similar_text($ourWords, $theirWords, $alike);
                        $score = BookLookup::similarity($ours, $title) + ($ourWords === $theirWords ? 1 : 0)
                            + 0.2 * $alike / 100
                            + ($ourNumbers !== [] && $ourNumbers === static::titleNumbers($title) ? 0.5 : 0)
                            + ($atPosition ? 0.25 : 0);
                        if ($score > $bestScore) {
                            [$best, $bestScore] = [$i, $score];
                        }
                    }
                }
            }
            [$bestOf[$u], $scoreOf[$u]] = [$best, $bestScore];
        }
        // The best matches first: "Insurrection" has its entry before "Resurrection", which resembles it.
        $order = array_keys($units);
        usort($order, fn(int $x, int $y) => [$scoreOf[$y], $x] <=> [$scoreOf[$x], $y]);
        foreach ($order as $u) {
            $unit = $units[$u];
            $best = $bestOf[$u];
            if ($best !== null && !($unit['novel'] !== null && isset($hasBook[$best]))) {
                $assigned[$best][] = $u;
                if ($unit['novel'] !== null) {
                    $hasBook[$best] = true;
                }
                continue;
            }
            $left[] = $u;
            if ($best === null) {
                $unlisted[] = $u;
            }
        }
        // As the units came: an entry's works, and the works left over.
        $assigned = array_map(function (array $us) {
            sort($us);

            return $us;
        }, $assigned);
        sort($left);
        sort($unlisted);
        // 1b. The same whole title where the catalogue's record names another author of the same surname.
        foreach (static::sameWholeTitle($catalogue, $units, $assigned, $unlisted, $series) as $i => $u) {
            $assigned[$i][] = $u;
            $hasBook[$i] = $units[$u]['novel'] !== null;
            $left = array_values(array_diff($left, [$u]));
            $unlisted = array_values(array_diff($unlisted, [$u]));
        }
        $byTitle = [$assigned, $left];
        $atTheirNumber = 0;
        $byNumber = [];
        // 2. An entry no title matched: the work at its position.
        foreach ($catalogue as $i => $c) {
            $position = BookSeries::index($c['position'] ?? null);
            if (isset($assigned[$i]) || $position === null) {
                continue;
            }
            foreach ($left as $k => $u) {
                $unit = $units[$u];
                if ($unit['series_index'] === null || abs($unit['series_index'] - $position) > 0.001) {
                    continue;
                }
                // Someone else's book numbered 4 is never "Defiant".
                if (!AuthorNames::compatible(implode('; ', $unit['authors']), implode('; ', array_map('strval', (array) ($c['authors'] ?? []))))) {
                    continue;
                }
                if ($unit['novel'] !== null && !empty($hasBook[$i])) {
                    continue;
                }
                $assigned[$i][] = $u;
                $byNumber[$i] = $i;
                $hasBook[$i] = !empty($hasBook[$i]) || $unit['novel'] !== null;
                unset($left[$k]);
                $atTheirNumber++;
            }
        }
        // The library's numbering: the works are matched by title only, rule 2 is undone.
        if (static::followsLibraryNumbering($catalogue, $units, $byTitle[0], $unlisted, $atTheirNumber)) {
            return [$byTitle[0], $byTitle[1], true, []];
        }

        return [$assigned, array_values($left), false, array_values($byNumber)];
    }

    /**
     * Rule 1b: the entries no work matched whose whole title, word for word
     * (titleWords()), is a title of exactly one unlisted work, when no other
     * entry has that title and the two name an author of the same surname.
     * Hardcover's record of "The Road to Dune" names a "Kevin J. Herbert"
     * (Frank Herbert, Brian Herbert and Kevin J. Anderson wrote it): the
     * same book. "Exile" by Kevin Emerson is not Glynn Stewart's "Exile".
     * Pure.
     *
     * @param  list<array{title: string, authors?: list<string>}>  $catalogue
     * @param  list<array{titles: list<string>, authors: list<string>}>  $units
     * @param  array<int, list<int>>  $assigned  entry index => unit indexes, by title and author
     * @param  list<int>  $unlisted  the units no entry's title is
     * @return array<int, int>  entry index => unit index
     */
    public static function sameWholeTitle(array $catalogue, array $units, array $assigned, array $unlisted, ?string $series = null): array
    {
        $wordsOf = fn(string $title) => static::titleWords(static::plainTitle($title, $series));
        $entriesOf = [];
        foreach ($catalogue as $i => $c) {
            $entriesOf[$wordsOf((string) ($c['title'] ?? ''))][] = $i;
        }
        $surnames = fn(array $authors) => array_column(AuthorNames::people(implode('; ', array_map('strval', $authors))), 'surname');

        $found = [];
        $taken = [];
        foreach ($entriesOf as $words => $entries) {
            if ($words === '' || count($entries) !== 1 || isset($assigned[$entries[0]])) {
                continue;
            }
            $works = array_values(array_filter($unlisted, fn(int $u) => !isset($taken[$u])
                && in_array($words, array_map($wordsOf, $units[$u]['titles']), true)));
            if (count($works) !== 1) {
                continue;
            }
            $theirs = $surnames((array) ($catalogue[$entries[0]]['authors'] ?? []));
            if (array_intersect($surnames($units[$works[0]]['authors']), $theirs) === []) {
                continue;
            }
            $found[$entries[0]] = $works[0];
            $taken[$works[0]] = true;
        }

        return $found;
    }

    /**
     * Whether the page takes the library's numbers over the catalogue's,
     * from the works matched by title and author: at least two are numbered
     * differently from their entry (Dune is the library's 7 and the
     * catalogue's 1), they are more than those numbered the same, and a work
     * the catalogue does not list has a number (House Atreides, 4), so the
     * two numberings would be mixed on one page. A work or an entry without
     * a number counts on neither side; a second copy of a listed book is not
     * a work the catalogue does not list.
     *
     * A work rule 2 would put on an entry at its own number counts as
     * numbered the same: the library's "Star Trek: Voyager - 001 - The
     * Caretaker" is the catalogue's "Caretaker" (1) though the titles do not
     * match, and with some thirty like it three books numbered differently
     * do not make the library's numbering another one. Pure.
     *
     * @param  list<array{position?: mixed}>  $catalogue
     * @param  list<array{series_index: ?float}>  $units
     * @param  array<int, list<int>>  $assigned  entry index => unit indexes, by title and author
     * @param  list<int>  $unlisted  the units no entry's title is
     * @param  int  $atTheirNumber  the works rule 2 would put on an entry at their own number
     */
    public static function followsLibraryNumbering(array $catalogue, array $units, array $assigned, array $unlisted, int $atTheirNumber = 0): bool
    {
        $same = 0;
        $different = 0;
        foreach ($assigned as $i => $works) {
            $position = BookSeries::index($catalogue[$i]['position'] ?? null);
            if ($position === null) {
                continue;
            }
            foreach ($works as $u) {
                $number = $units[$u]['series_index'];
                if ($number === null) {
                    continue;
                }
                abs($number - $position) > 0.001 ? $different++ : $same++;
            }
        }
        if ($different < 2 || $different <= $same + $atTheirNumber) {
            return false;
        }
        foreach ($unlisted as $u) {
            if ($units[$u]['series_index'] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The title a work is matched by on its series' page: without the
     * series' name. A library often files a long series under titles that
     * start with it, "Star Trek: Voyager - 012 - Bless the Beasts", and a
     * catalogue lists some the same way ("Star Trek: Voyager: Homecoming")
     * next to plain ones ("Bless the Beasts"). Left as they are, the first
     * is none of the catalogue's titles, and all that start with the name
     * resemble each other more than anything else (BookLookup::cleanTitle()
     * keeps what stands before the first ": ").
     *
     * Taken off: a trailing note naming the series (TitleNaming::split():
     * "The Garden: Star Trek Voyager #11" is "The Garden"); the series'
     * name in front when a separator follows it (": ", " - "), with or
     * without the work's number ("Mistborn 1: The Final Empire"); and then
     * a story arc with its number ("Invasion! 4 - The Final Fury" is "The
     * Final Fury"). Never when a title's first words are the series' name
     * without a separator ("Dune Messiah" of Dune), and never when what is
     * left names no work ("Dungeon Defense - Volume 02", "Dune: Part Two").
     * For matching only: the page shows the titles as they are. Pure.
     */
    public static function plainTitle(string $title, ?string $series): string
    {
        $title = trim($title);
        $words = static::titleWords((string) $series);
        if ($title === '' || $words === '') {
            return $title;
        }
        // A note naming the series, trailing or leading: TitleNaming's rules.
        $plain = TitleNaming::split($title, $series)['title'];
        // A title split down to its lead ("Mage Tank 5: A LitRPG Adventure") stays whole here.
        $plain = static::namesNoWork($plain) || TitleNaming::isTagline(mb_substr($title, mb_strlen($plain))) ? $title : $plain;

        // The series' name in front, then a separator, with or without the work's number.
        $name = implode('[^\p{L}\p{N}]+', array_map(fn(string $w) => preg_quote($w, '/'), explode(' ', $words)));
        $number = '(?:(?:#|(?:book|bk|vol|volume|no)\b\.?)\s*)?\d{1,3}(?:\.\d+)?';
        $numbered = '(?:\s*:\s*|\s+[-\x{2013}\x{2014}]\s+|\s*,\s*|\s+)' . $number . '\s*(?::|[-\x{2013}\x{2014}])\s+';
        $bare = '\s*:\s+|\s+[-\x{2013}\x{2014}]\s+';
        if (!preg_match('/^[^\p{L}\p{N}]*' . $name . '(?:' . $numbered . '|' . $bare . ')(?<rest>\S.*)$/iu', $plain, $m)
            || static::namesNoWork($m['rest'])) {
            return $plain;
        }
        $rest = trim($m['rest']);
        // A story arc with its number in front of the title: "Invasion! 4 - The Final Fury".
        if (preg_match('/^[^:]{2,40}?\s*(?:#|\bno\.?\s*|\bbook\s+)?\d{1,3}\s*(?::|\s[-\x{2013}\x{2014}])\s+(?<rest>\S.*)$/iu', $rest, $arc)
            && !static::namesNoWork($arc['rest'])) {
            $rest = trim($arc['rest']);
        }

        return $rest;
    }

    /**
     * BookLookup's test, and the same title with authors that share a
     * person: an author field naming several ("L. A. Graf, Michael Piller,
     * Jeri Taylor, Rick Berman") is one name to BookLookup, whose surname
     * is the last one's.
     */
    private static function sameTitleAndAuthor(string $ours, array $ourAuthors, string $title, array $authors): bool
    {
        if (BookLookup::sameTitleAndAuthor($ours, $ourAuthors, $title, $authors)) {
            return true;
        }

        return BookLookup::similarity($ours, $title) >= BookLookup::MIN_TITLE_SIMILARITY
            && AuthorNames::compatible(implode('; ', array_map('strval', $ourAuthors)), implode('; ', $authors));
    }

    /**
     * What follows a series' name and is no title of a work: only a number
     * in the series or a part ("Volume 02", "Part Two", "1 of 2", "3"), or
     * a description ("A LitRPG Adventure", "An Epic Fantasy Saga"). Number
     * words alone are a title: "Seven of Nine".
     */
    public static function namesNoWork(string $text): bool
    {
        $words = static::titleWords($text);
        if ($words === '') {
            return true;
        }
        if (preg_match('/\b(?:litrpg|gamelit)\b/u', $words)
            || preg_match('/^an?\s.*\b(?:novel|novella|story|tale|adventure|saga|series|trilogy|fantasy|epic|romance|thriller|mystery|book)$/u', $words)) {
            return true;
        }
        $marker = '(?:part|book|bk|volume|vol|no|number|episode|novella|story)';
        $figure = '(?:[0-9]+|[ivxlc]+)';
        $word = '(?:one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve)';
        $left = trim((string) preg_replace('/\b(?:' . $marker . '|' . $figure . '|' . $word . '|of|and|the)\b/u', ' ', $words));
        if ($left !== '') {
            return false;
        }

        return !str_contains($words, ' ') || preg_match('/\b(?:' . $marker . '|' . $figure . ')\b/u', $words) === 1;
    }

    /**
     * The numbers in a title, every run of digits as an integer, in order:
     * "Box Set (1-4)" is [1, 4], "Mak'to'ran 3 (SF29)" [3, 29]. Pure.
     *
     * @return list<int>
     */
    public static function titleNumbers(string $title): array
    {
        preg_match_all('/\d+/', $title, $m);

        return array_map('intval', $m[0]);
    }

    /**
     * A whole title as its words: lower case, anything that is not a letter
     * or a digit a space ("Star Force: Mak'to'ran (3)" and "Star Force:
     * Mak'to'ran 3" are both "star force mak to ran 3"). Nothing is cut
     * away, unlike BookLookup's cleaned title. Pure.
     */
    public static function titleWords(string $title): string
    {
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($title)) ?? '');
    }

    /**
     * Queue the first look-up of a series whose page opened before it was
     * ever checked (checked_at null): never in the page's request. Once per
     * series an hour, whatever the number of readers opening it.
     */
    public static function queueFirstRefresh(?BookSeriesInfo $info, string $name): void
    {
        if (($info !== null && $info->checked_at !== null) || !Hardcover::enabled()) {
            return;
        }
        static::queueRefresh($name, 3600, 'first');
    }

    /**
     * Queue `books:series-info --series=<name>` (the owner's "Refresh from
     * Hardcover", a page's first visit: $why). False when the same series
     * was queued for the same reason in the last $seconds.
     */
    public static function queueRefresh(string $name, int $seconds = 60, string $why = 'owner'): bool
    {
        $key = BookSeriesInfo::keyOf($name);
        try {
            // The first visit's and the owner's are held apart: the owner's click is never "already queued" by a visit.
            if (!Cache::add("series_info_queued:{$why}:" . sha1($key), true, $seconds)) {
                return false;
            }
            Bus::dispatch((new RunNovelCommand('books:series-info', ['--series' => $name], uniqid('cmd_', true)))->onQueue('commands'));
        } catch (\Throwable $e) {
            // The page never fails over it: the nightly run asks anyway.
            Log::warning("Queueing the series info of \"{$name}\" failed: " . $e->getMessage());

            return false;
        }

        return true;
    }

    /** One page row. Without $covers the library's works are never asked for theirs. */
    private static function entry(?float $position, string $title, array $authors, ?int $year, ?string $catalogueCover, array $units, bool $catalogue, bool $covers = true): array
    {
        $novel = null;
        $audiobooks = [];
        foreach ($units as $unit) {
            $novel ??= $unit['novel'];
            foreach ($unit['audiobooks'] as $a) {
                $audiobooks[(int) $a->id] = $a;
            }
        }
        $audiobooks = array_values($audiobooks);
        $inLibrary = $novel !== null || $audiobooks !== [];
        $author = $authors[0] ?? null;
        // The library's own cover (the book's, else an audiobook's), else the catalogue's.
        $own = null;
        if ($covers) {
            $own = $novel?->coverUrl('md');
            foreach ($audiobooks as $a) {
                $own ??= $a->coverUrl('md');
            }
        }

        return [
            'position' => $position,
            'title' => $title,
            'authors' => $authors,
            'author' => $author,
            'year' => $year,
            'cover_url' => $own !== null ? Presenter::url($own) : $catalogueCover,
            'catalogue_cover_url' => $catalogueCover,
            'in_library' => $inLibrary,
            'novel' => $novel,
            'audiobooks' => $audiobooks,
            'request_query' => $inLibrary ? null : trim($title . ' ' . (string) $author),
            'catalogue' => $catalogue,
        ];
    }

    /** The author most of the library's works name (ties: the first), or null. */
    private static function commonAuthor(array $units): ?string
    {
        $counts = [];
        foreach ($units as $unit) {
            if (($first = $unit['authors'][0] ?? null) !== null) {
                $counts[$first] = ($counts[$first] ?? 0) + 1;
            }
        }
        if ($counts === []) {
            return null;
        }
        $max = max($counts);

        return (string) array_key_first(array_filter($counts, fn($n) => $n === $max));
    }

    /** No row yet: the name its books use most, else its audiobooks. */
    public static function fallbackName(array $works): string
    {
        $books = [];
        foreach ($works['books'] as $book) {
            $books[(string) $book->series] = ($books[(string) $book->series] ?? 0) + 1;
        }
        $audiobooks = [];
        foreach ($works['audiobooks'] as $a) {
            if (($s = $a->effectiveSeries()['series']) !== null) {
                $audiobooks[$s] = ($audiobooks[$s] ?? 0) + 1;
            }
        }

        return (string) (array_values(SeriesCatalogue::names($books, $audiobooks))[0] ?? '');
    }
}
