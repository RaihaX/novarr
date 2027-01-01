<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Http\Controllers\Api\V1\AudiobookPresenter;
use App\Support\LibraryGenreIndex;
use App\Support\LibraryGenres;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The audiobook shelf (/audiobooks) for one reader: search, filter chips
 * with their counts, sort and pagination, in one place.
 *
 * Libraries hold hundreds of audiobooks, not millions, so this works as the
 * Books library does (NovelController::sortLibraryIds()): one statement
 * reads the light columns of every audiobook (with its book's name and
 * author), one more the reader's progress rows and one the books' tag names
 * (LibraryGenreIndex), and the search, filters, counts and sorts run in PHP. Only the page's audiobooks are then
 * loaded as models (AudiobookPresenter::load()). A fixed number of
 * statements, whatever the size of the library.
 *
 * Filters: all, listening (started, not finished), unstarted (no progress
 * or at 0, not finished), finished, and for the owner nobook (not linked
 * to a book). Behind the page's "Filters" control, each combined with the
 * chip, the search and each other (narrowing()): genre and fiction or
 * non-fiction (its book's), narrator and length. Sorts: see SORTS; every one is total (ties end on the id).
 *
 * Series: an audiobook's BOOK series is its book's, else its own
 * (Audiobook::seriesOf()); the Series sort and the "Series #N" labels use
 * it, and on the plain shelf (no search, chip or filter) a series of two or more
 * audiobooks is one tile (entries(), AudiobookSeriesCard).
 */
class AudiobookShelf
{
    public const FILTERS = ['all', 'listening', 'unstarted', 'finished', 'nobook'];

    /** Sort key => the select's label. */
    public const SORTS = [
        'title' => 'Title',
        'author' => 'Author',
        'added' => 'Recently added',
        'listened' => 'Recently listened',
        'series' => 'Series',
        'length' => 'Longest',
        'progress' => 'Progress',
    ];

    public const DEFAULT_SORT = 'title';

    private const HOUR_MS = 3_600_000;

    /** Length filter key => [label, from (hours, included), to (hours, not included; null: no end)]. */
    public const LENGTHS = [
        'under5' => ['Under 5 hours', 0, 5],
        '5to10' => ['5 to 10 hours', 5, 10],
        '10to20' => ['10 to 20 hours', 10, 20],
        'over20' => ['Over 20 hours', 20, null],
    ];

    /** The filters a reader may use: nobook is the owner's. */
    public static function filtersFor(bool $owner): array
    {
        return $owner ? self::FILTERS : array_values(array_diff(self::FILTERS, ['nobook']));
    }

    /** $filter if this reader may use it, else 'all'. */
    public static function normalFilter(?string $filter, bool $owner): string
    {
        return in_array($filter, self::filtersFor($owner), true) ? $filter : 'all';
    }

    /**
     * The narrators a stored value names: split on commas and semicolons
     * only ("A & B" stays one name), blanks dropped. Pure.
     *
     * @return list<string>
     */
    public static function narrators(?string $value): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string) $value) ?: []), fn(string $name) => $name !== ''));
    }

    /** The LENGTHS key of a duration; null for an unknown one (0). Pure. */
    public static function lengthOf(int $durationMs): ?string
    {
        if ($durationMs <= 0) {
            return null;
        }
        foreach (self::LENGTHS as $key => [, , $to]) {
            if ($to === null || $durationMs < $to * self::HOUR_MS) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Search, count, filter and sort the whole shelf for a reader.
     *
     * @param  array{q?: string, filter?: string, sort?: string, genre?: mixed, fiction?: string, narrator?: string, length?: string}  $options
     * @return array{
     *     ids: list<int>,
     *     counts: array<string, int>,
     *     filter: string,
     *     sort: string,
     *     q: string,
     *     library: int,
     *     nobook: int,
     *     unmatched: int,
     *     progress: array<int, object>,
     *     filters: array<string, string|list<string>>,
     *     offers: array{genres: array<string, int>, fiction: bool, narrators: array<string, int>, length: bool}
     * }
     *   ids: the filtered set in sort order; shelf: what entries() reads of
     *   each of them (id => title, series, series_index, duration_ms, state); counts: each chip over the
     *   searched and narrowed set; filters: the genre / fiction / narrator /
     *   length choices in effect; offers: what the Filters sheet offers, over
     *   the whole library (narrowing()); library: every audiobook; nobook / unmatched: the
     *   whole library's audiobooks without a book, and how many of those
     *   wait for the owner (status unmatched); progress: the reader's rows
     *   keyed by audiobook id.
     */
    public function list(int $userId, array $options, bool $owner): array
    {
        $q = trim((string) ($options['q'] ?? ''));
        $filter = self::normalFilter($options['filter'] ?? null, $owner);
        $sort = array_key_exists((string) ($options['sort'] ?? ''), self::SORTS) ? (string) $options['sort'] : self::DEFAULT_SORT;

        // 1. Every audiobook's light columns, with its (not deleted) book's name and author.
        $rows = DB::table('audiobooks as a')
            ->leftJoin('novels as n', function ($join) {
                $join->on('n.id', '=', 'a.novel_id')->whereNull('n.deleted_at');
            })
            ->whereNull('a.deleted_at')
            ->orderBy('a.id')
            ->get([
                'a.id', 'a.title', 'a.original_title', 'a.author', 'a.narrator', 'a.series', 'a.series_index',
                'a.duration_ms', 'a.added_at', 'a.novel_id', 'a.status', 'n.id as book_id', 'n.name as book_name', 'n.author as book_author',
                'n.series as book_series', 'n.series_index as book_series_index',
                'n.fiction_override as book_fiction_override',
            ]);

        // 2. The reader's progress rows (all of them: no id list to send).
        $progress = DB::table(ListeningProgress::TABLE)->where('user_id', $userId)->get()
            ->keyBy(fn($row) => (int) $row->audiobook_id)->all();

        // The shelf's view of each row: what is shown and what sorts.
        $items = [];
        $nobook = 0;
        $unmatched = 0;
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $bookId = $row->book_id !== null ? (int) $row->book_id : null;
            if ($row->novel_id === null) {
                $nobook++;
                if ($row->status === Audiobook::STATUS_UNMATCHED) {
                    $unmatched++;
                }
            }
            $p = $progress[$id] ?? null;
            // Its BOOK series: its book's, else its own (Audiobook::effectiveSeries()).
            $series = Audiobook::seriesOf($row->series, $row->series_index, $bookId !== null ? $row->book_series : null, $row->book_series_index);
            $items[$id] = [
                'id' => $id,
                'row' => $row,
                'title' => Audiobook::shownTitle($bookId, $row->book_name, (string) $row->title),
                'author' => self::shownAuthor($bookId !== null ? $row->book_author : null, $row->author),
                'state' => self::state($p),
                'progress' => $p,
                'series' => $series['series'],
                'series_index' => $series['series_index'],
                'book_id' => $bookId,
                'narrators' => self::narrators($row->narrator),
                'length' => self::lengthOf((int) $row->duration_ms),
            ];
        }
        $library = count($items);

        // The Filters sheet: what it offers (the whole library), and what is chosen of it.
        ['offers' => $offers, 'filters' => $filters, 'items' => $items] = self::narrowing($items, $options);

        // Search: title, original title, author, narrator, series (its book's or its own), the book's name and author.
        if ($q !== '') {
            $items = array_filter($items, function (array $item) use ($q) {
                $r = $item['row'];
                foreach ([$r->title, $r->original_title, $r->author, $r->narrator, $item['series'], $r->book_name, $r->book_author] as $field) {
                    if ($field !== null && mb_stripos((string) $field, $q) !== false) {
                        return true;
                    }
                }

                return false;
            });
        }

        // Every chip's count over the searched and narrowed set.
        $counts = array_fill_keys(self::filtersFor($owner), 0);
        foreach ($items as $item) {
            $counts['all']++;
            $counts[$item['state']]++;
            if ($owner && $item['row']->novel_id === null) {
                $counts['nobook']++;
            }
        }

        if ($filter !== 'all') {
            $items = array_filter($items, fn(array $item) => $filter === 'nobook' ? $item['row']->novel_id === null : $item['state'] === $filter);
        }

        $items = array_values($items);
        usort($items, self::comparator($sort));

        return [
            'ids' => array_map(fn(array $item) => $item['id'], $items),
            // What the series grouping reads of each listed audiobook (entries()).
            'shelf' => array_column(array_map(fn(array $item) => [
                'id' => $item['id'],
                'title' => $item['title'],
                'series' => $item['series'],
                'series_index' => $item['series_index'],
                'duration_ms' => (int) $item['row']->duration_ms,
                'state' => $item['state'],
            ], $items), null, 'id'),
            'counts' => $counts,
            'filter' => $filter,
            'sort' => $sort,
            'q' => $q,
            'library' => $library,
            'nobook' => $nobook,
            'unmatched' => $unmatched,
            'progress' => $progress,
            'filters' => $filters,
            'offers' => $offers,
        ];
    }

    /**
     * The filters behind the "Filters" control, over the whole library:
     * genre (?genre[]=: all of them must fit) and fiction or non-fiction,
     * both its book's; narrator (any of its names, without case); length
     * (LENGTHS). Each is offered only when some audiobook can answer it, and
     * a choice that is not offered is ignored; an audiobook whose answer is
     * unknown (no book, no narrator, no duration) matches no choice. One
     * statement (the books' tags), none when no audiobook has a book.
     *
     * @param  array<int, array>  $items  list()'s, by audiobook id
     * @return array{offers: array{genres: array<string, int>, fiction: bool, narrators: array<string, int>, length: bool}, filters: array<string, string|list<string>>, items: array<int, array>}
     */
    private static function narrowing(array $items, array $options): array
    {
        $overrides = [];
        foreach ($items as $item) {
            if ($item['book_id'] !== null) {
                $override = $item['row']->book_fiction_override;
                $overrides[$item['book_id']] = $override !== null ? (bool) $override : null;
            }
        }
        $index = $overrides !== [] ? LibraryGenreIndex::forAudiobooks($overrides) : null;
        $genresOf = fn(array $item) => $item['book_id'] !== null ? $index->genresOf($item['book_id']) : [];
        $fictionOf = fn(array $item) => $item['book_id'] !== null ? $index->fictionOf($item['book_id']) : null;

        // Each narrator once, without case; the first spelling is the one shown.
        $names = [];
        $held = [];
        foreach ($items as $item) {
            foreach (array_unique(array_map('mb_strtolower', $item['narrators'])) as $i => $key) {
                $names[$key] ??= $item['narrators'][$i];
                $held[$key] = ($held[$key] ?? 0) + 1;
            }
        }
        $narrators = [];
        foreach ($names as $key => $name) {
            $narrators[$name] = $held[$key];
        }
        uksort($narrators, fn($a, $b) => strnatcasecmp((string) $a, (string) $b));

        $offers = [
            'genres' => LibraryGenreIndex::countGenres(array_map($genresOf, $items)),
            'fiction' => $index !== null && $index->knowsFiction(),
            'narrators' => $narrators,
            'length' => array_filter($items, fn(array $item) => $item['length'] !== null) !== [],
        ];

        $filters = [];
        $genres = array_values(array_intersect(LibraryGenres::known($options['genre'] ?? null), array_keys($offers['genres'])));
        if ($genres !== []) {
            $filters['genre'] = $genres;
            $items = array_filter($items, fn(array $item) => array_diff($genres, $genresOf($item)) === []);
        }
        $fiction = ['fiction' => true, 'nonfiction' => false][(string) ($options['fiction'] ?? '')] ?? null;
        if ($offers['fiction'] && $fiction !== null) {
            $filters['fiction'] = $fiction ? 'fiction' : 'nonfiction';
            $items = array_filter($items, fn(array $item) => $fictionOf($item) === $fiction);
        }
        $narrator = mb_strtolower(trim((string) ($options['narrator'] ?? '')));
        if (isset($names[$narrator])) {
            $filters['narrator'] = $names[$narrator];
            $items = array_filter($items, fn(array $item) => in_array($narrator, array_map('mb_strtolower', $item['narrators']), true));
        }
        $length = (string) ($options['length'] ?? '');
        if ($offers['length'] && array_key_exists($length, self::LENGTHS)) {
            $filters['length'] = $length;
            $items = array_filter($items, fn(array $item) => $item['length'] === $length);
        }

        return ['offers' => $offers, 'filters' => $filters, 'items' => $items];
    }

    /**
     * One page of a list() result: its items in order (an audiobook, or an
     * AudiobookSeriesCard for a series grouped by entries()) with the models
     * loaded (book, cover and tags: a statement each, whatever the page holds),
     * whether there is a next page, and the filtered total (a series
     * counting as one item, as in the Books grid).
     *
     * @param  ?list<int|array{series: string, ids: list<int>}>  $entries  entries(); null: every audiobook on its own
     * @return array{audiobooks: Collection<int, Audiobook|AudiobookSeriesCard>, has_more: bool, total: int}
     */
    public static function page(array $listed, int $page, int $perPage, ?array $entries = null): array
    {
        $entries ??= $listed['ids'];
        $slice = array_slice($entries, (max(1, $page) - 1) * $perPage, $perPage);
        // A card loads its cover (its first audiobook) only.
        $ids = array_map(fn($entry) => is_array($entry) ? $entry['ids'][0] : $entry, $slice);
        // With the ebook request each waits on (the owner's "ebook asked for" note), in one query.
        $models = $ids === [] ? new Collection() : AudiobookPresenter::load(Audiobook::with('bookRequest')->whereIn('id', $ids)->get())->keyBy('id');

        $items = [];
        foreach ($slice as $entry) {
            if (!is_array($entry)) {
                if ($model = $models->get($entry)) {
                    $items[] = $model;
                }
                continue;
            }
            $cover = $models->get($entry['ids'][0]);
            if ($cover === null) {
                continue; // deleted between the two statements
            }
            $duration = 0;
            $finished = 0;
            foreach ($entry['ids'] as $id) {
                $duration += (int) ($listed['shelf'][$id]['duration_ms'] ?? 0);
                $finished += ($listed['shelf'][$id]['state'] ?? null) === 'finished' ? 1 : 0;
            }
            $items[] = new AudiobookSeriesCard($entry['series'], $entry['ids'], $cover, $duration, $finished);
        }

        return [
            'audiobooks' => new Collection($items),
            'has_more' => count($entries) > max(1, $page) * $perPage,
            'total' => count($entries),
        ];
    }

    /**
     * The shelf's items, grouped by BOOK series as the Books grid is
     * (NovelController::seriesCards()): a series with two or more listed
     * audiobooks (by the effective series' key, BookSeriesInfo::keyOf())
     * becomes one entry ['series' => name, 'ids' => its audiobooks in
     * series order (number, unnumbered last, then title), the first being
     * the cover], placed where its first audiobook came in the order;
     * sorted by title, it goes by the series' name. Every other audiobook
     * stays an id. Off while searching or filtering (part of a
     * series would be hidden inside a tile): then every id on its own.
     * PHP over list()'s rows: no statement.
     *
     * @return list<int|array{series: string, ids: list<int>}>
     */
    public static function entries(array $listed): array
    {
        if (($listed['q'] ?? '') !== '' || ($listed['filter'] ?? 'all') !== 'all' || ($listed['filters'] ?? []) !== []) {
            return $listed['ids'];
        }
        $shelf = $listed['shelf'];
        $members = [];
        foreach ($listed['ids'] as $id) {
            $key = \App\BookSeriesInfo::keyOf($shelf[$id]['series'] ?? null);
            if ($key !== '') {
                $members[$key][] = $id;
            }
        }
        $members = array_filter($members, fn(array $ids) => count($ids) >= 2);

        $entries = [];
        $placed = [];
        foreach ($listed['ids'] as $id) {
            $key = \App\BookSeriesInfo::keyOf($shelf[$id]['series'] ?? null);
            if (!isset($members[$key])) {
                $entries[] = $id;
                continue;
            }
            if (isset($placed[$key])) {
                continue;
            }
            $placed[$key] = true;
            $ids = $members[$key];
            usort($ids, fn(int $a, int $b) => self::seriesOrder($shelf[$a], $shelf[$b]));
            $entries[] = ['series' => (string) $shelf[$ids[0]]['series'], 'ids' => $ids];
        }

        if (($listed['sort'] ?? '') === 'title') {
            $name = fn($entry) => self::titleKey(is_array($entry) ? $entry['series'] : (string) $shelf[$entry]['title']);
            $id = fn($entry) => is_array($entry) ? $entry['ids'][0] : $entry;
            usort($entries, fn($a, $b) => strnatcasecmp($name($a), $name($b)) ?: $id($a) <=> $id($b));
        }

        return $entries;
    }

    /** Within a series: the number (unnumbered last), then the title, then the id. */
    private static function seriesOrder(array $a, array $b): int
    {
        $ai = $a['series_index'];
        $bi = $b['series_index'];
        if (($ai === null) !== ($bi === null)) {
            return $ai === null ? 1 : -1;
        }

        return ((float) $ai <=> (float) $bi) ?: strnatcasecmp(self::titleKey($a['title']), self::titleKey($b['title'])) ?: $a['id'] <=> $b['id'];
    }

    /** The displayAuthor() rule on joined rows: the book's author, else its own; null when blank. */
    private static function shownAuthor(?string $bookAuthor, ?string $own): ?string
    {
        $author = $bookAuthor !== null && trim($bookAuthor) !== '' ? $bookAuthor : $own;

        return $author !== null && trim($author) !== '' ? $author : null;
    }

    /** 'finished', 'listening' (past 0, not finished) or 'unstarted' (no row, or at 0). */
    private static function state(?object $p): string
    {
        if ($p === null) {
            return 'unstarted';
        }
        if ($p->finished_at !== null) {
            return 'finished';
        }

        return (int) $p->position_ms > 0 ? 'listening' : 'unstarted';
    }

    /** A title for sorting: lower case, a leading "The ", "A " or "An " left out. */
    private static function titleKey(string $title): string
    {
        $key = mb_strtolower(trim($title));

        return preg_replace('/^(the|an|a)\s+/u', '', $key) ?? $key;
    }

    /** Percent listened (finished = 100), or null when never started. */
    private static function percent(array $item): ?float
    {
        if ($item['state'] === 'finished') {
            return 100.0;
        }
        if ($item['state'] === 'unstarted') {
            return null;
        }
        $duration = (int) $item['row']->duration_ms;

        return $duration > 0 ? min(100.0, (int) $item['progress']->position_ms / $duration * 100) : 0.0;
    }

    /**
     * The comparator for a sort. Each ends on the title, then the id, so the
     * order never depends on the database's whims.
     */
    private static function comparator(string $sort): callable
    {
        $byTitle = fn(array $a, array $b) => strnatcasecmp(self::titleKey($a['title']), self::titleKey($b['title'])) ?: $a['id'] <=> $b['id'];
        // Nulls last, then $cmp on the two present keys.
        $nullsLast = fn($x, $y, callable $cmp) => ($x === null || $y === null) ? (($x === null) <=> ($y === null)) : $cmp($x, $y);

        return match ($sort) {
            'author' => fn(array $a, array $b) => $nullsLast($a['author'], $b['author'], fn($x, $y) => strnatcasecmp($x, $y)) ?: $byTitle($a, $b),
            // Newest first; the same moment: the later import first.
            'added' => fn(array $a, array $b) => $nullsLast($a['row']->added_at, $b['row']->added_at, fn($x, $y) => strcmp((string) $y, (string) $x)) ?: $b['id'] <=> $a['id'],
            'listened' => fn(array $a, array $b) => $nullsLast($a['progress']?->updated_at, $b['progress']?->updated_at, fn($x, $y) => strcmp((string) $y, (string) $x)) ?: $byTitle($a, $b),
            // By the effective series (its book's, else its own), then the number in it.
            'series' => fn(array $a, array $b) => $nullsLast($a['series'], $b['series'], fn($x, $y) => strnatcasecmp($x, $y))
                ?: $nullsLast($a['series_index'], $b['series_index'], fn($x, $y) => $x <=> $y)
                ?: $byTitle($a, $b),
            'length' => fn(array $a, array $b) => (int) $b['row']->duration_ms <=> (int) $a['row']->duration_ms ?: $byTitle($a, $b),
            'progress' => fn(array $a, array $b) => $nullsLast(self::percent($a), self::percent($b), fn($x, $y) => $y <=> $x) ?: $byTitle($a, $b),
            default => $byTitle,
        };
    }
}
