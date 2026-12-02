<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\Http\Controllers\Api\V1\AudiobookPresenter;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The audiobook shelf (/audiobooks) for one reader: search, filter chips
 * with their counts, sort and pagination, in one place.
 *
 * Libraries hold hundreds of audiobooks, not millions, so this works as the
 * Books library does (NovelController::sortLibraryIds()): one statement
 * reads the light columns of every audiobook (with its book's name and
 * author), one more reads the reader's progress rows, and the search,
 * filters, counts and sorts run in PHP. Only the page's audiobooks are then
 * loaded as models (AudiobookPresenter::load()). A fixed number of
 * statements, whatever the size of the library.
 *
 * Filters: all, listening (started, not finished), unstarted (no progress
 * or at 0, not finished), finished, and for the owner nobook (not linked
 * to a book). Sorts: see SORTS; every one is total (ties end on the id).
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
     * Search, count, filter and sort the whole shelf for a reader.
     *
     * @param  array{q?: string, filter?: string, sort?: string}  $options
     * @return array{
     *     ids: list<int>,
     *     counts: array<string, int>,
     *     filter: string,
     *     sort: string,
     *     q: string,
     *     library: int,
     *     nobook: int,
     *     unmatched: int,
     *     progress: array<int, object>
     * }
     *   ids: the filtered set in sort order; counts: each chip over the
     *   searched set; library: every audiobook; nobook / unmatched: the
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
            ->get([
                'a.id', 'a.title', 'a.original_title', 'a.author', 'a.narrator', 'a.series', 'a.series_index',
                'a.duration_ms', 'a.added_at', 'a.novel_id', 'a.status', 'n.id as book_id', 'n.name as book_name', 'n.author as book_author',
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
            $items[$id] = [
                'id' => $id,
                'row' => $row,
                'title' => Audiobook::shownTitle($bookId, $row->book_name, (string) $row->title),
                'author' => self::shownAuthor($bookId !== null ? $row->book_author : null, $row->author),
                'state' => self::state($p),
                'progress' => $p,
            ];
        }
        $library = count($items);

        // Search: title, original title, author, narrator, series, the book's name and author.
        if ($q !== '') {
            $items = array_filter($items, function (array $item) use ($q) {
                $r = $item['row'];
                foreach ([$r->title, $r->original_title, $r->author, $r->narrator, $r->series, $r->book_name, $r->book_author] as $field) {
                    if ($field !== null && mb_stripos((string) $field, $q) !== false) {
                        return true;
                    }
                }

                return false;
            });
        }

        // Every chip's count over the searched set.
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
            'counts' => $counts,
            'filter' => $filter,
            'sort' => $sort,
            'q' => $q,
            'library' => $library,
            'nobook' => $nobook,
            'unmatched' => $unmatched,
            'progress' => $progress,
        ];
    }

    /**
     * One page of a list() result: its audiobooks as models in order (book
     * and cover loaded: two statements), whether there is a next page, and
     * the filtered total.
     *
     * @return array{audiobooks: Collection<int, Audiobook>, has_more: bool, total: int}
     */
    public static function page(array $listed, int $page, int $perPage): array
    {
        $ids = array_slice($listed['ids'], (max(1, $page) - 1) * $perPage, $perPage);
        $models = $ids === [] ? new Collection() : AudiobookPresenter::load(Audiobook::whereIn('id', $ids)->get())->keyBy('id');
        $ordered = new Collection(array_values(array_filter(array_map(fn(int $id) => $models->get($id), $ids))));

        return [
            'audiobooks' => $ordered,
            'has_more' => count($listed['ids']) > max(1, $page) * $perPage,
            'total' => count($listed['ids']),
        ];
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
            'series' => function (array $a, array $b) use ($nullsLast, $byTitle) {
                $sa = trim((string) $a['row']->series);
                $sb = trim((string) $b['row']->series);

                return $nullsLast($sa !== '' ? $sa : null, $sb !== '' ? $sb : null, fn($x, $y) => strnatcasecmp($x, $y))
                    ?: $nullsLast($a['row']->series_index !== null ? (float) $a['row']->series_index : null, $b['row']->series_index !== null ? (float) $b['row']->series_index : null, fn($x, $y) => $x <=> $y)
                    ?: $byTitle($a, $b);
            },
            'length' => fn(array $a, array $b) => (int) $b['row']->duration_ms <=> (int) $a['row']->duration_ms ?: $byTitle($a, $b),
            'progress' => fn(array $a, array $b) => $nullsLast(self::percent($a), self::percent($b), fn($x, $y) => $y <=> $x) ?: $byTitle($a, $b),
            default => $byTitle,
        };
    }
}
