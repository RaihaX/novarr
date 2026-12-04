<?php

namespace App\Services\Requests;

use App\Books\BookGenres;
use App\Novel;
use App\Services\Discover;
use App\Services\SourceHealth;
use App\Sources\BookCatalogueSource;
use App\Sources\PagedDiscover;
use App\Sources\Source;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The Requests page's Discover shelf (GET /api/v1/requests/browse): a
 * source's charts — popular, new & popular, top rated… — for readers to
 * request from, for every medium (books: Open Library's trending and
 * classics through BookCatalogueSource; novels: the first novel source
 * with a chart, NovelPing's popular / new). The source is the first of the medium's request-search
 * sources (RequestSearch::sources(): search order, hidden Discover sources
 * left out) that offers any of LISTS.
 *
 * A page is asked of the source directly (never Discover::page(), whose
 * covers are signed for the admin's Discover page), its items grouped as a
 * request search groups them (RequestSearch::group()), so a request made
 * from the shelf names a group key exactly like one made from a search
 * (Requests::createFromBrowse()). Each group also keeps the item's
 * alt_titles (FindRequestCandidates matches the other sources' results on
 * them).
 *
 * Pages are cached for novarr.requests.browse_cache_minutes per medium +
 * source + list + page; a cold page is fetched under a lock, so several
 * readers opening it at once make one set of source calls (a cold MangaDex
 * page is ~40 paced calls, ~9 s). requests:browse-warm refreshes page 1 of
 * every list. What depends on the reader (in_library, requested, signed
 * covers) is worked out when the page is presented (RequestPresenter).
 *
 * Books can also be browsed by shelf and genre (App\Books\BookGenres; the
 * optional `genre`, e.g. "fiction" or "fiction:fantasy"): the lists are then
 * the shelf charts (BookGenres::charts(): with a Hardcover token Trending
 * now and New & popular from Hardcover first, then Most read and Top rated;
 * without one Open Library's four), fetched through
 * BookCatalogueSource::genrePage() and cached under their own key. A page
 * of a Hardcover chart (or Open Library's shown in its place when Hardcover
 * failed) is kept only briefly (its `cache_minutes`): the chart's ranked
 * list is cached by App\Books\HardcoverCharts and rebuilt nightly
 * (`books:charts`), and the page should follow it. A genre that is
 * unknown, or given for another medium, is ignored: the answer is exactly
 * the one without it. The warm command leaves genre pages to be fetched
 * when first asked for (there are ninety-two of them).
 */
class RequestBrowse
{
    /**
     * List id => name, in shelf order. A source offers some of them
     * (Source::discoverLists()): MangaDex popular / trending / top, the
     * novel catch-all (NovelPing) popular / new, the book catalogue
     * (Open Library) popular / trending / classics, and Hardcover's
     * trending / popular when a Hardcover token is set.
     */
    public const LISTS = [
        'popular' => 'Popular', 'trending' => 'New & popular', 'new' => 'New', 'top' => 'Top rated', 'classics' => 'Classics',
        // Books, with a Hardcover token (App\Books\Hardcover::trending()).
        'hardcover_trending' => 'Trending on Hardcover', 'hardcover_popular' => 'Popular on Hardcover',
    ];

    /** A medium's own name for a list, where LISTS' would mislead. */
    public const LIST_NAMES = [
        Novel::MEDIUM_BOOK => ['popular' => 'Popular this week', 'trending' => 'Trending today'],
    ];

    /** The media the shelf is offered for (the Requests page's picker order). */
    public const MEDIA = [Novel::MEDIUM_BOOK, Novel::MEDIUM_NOVEL, Novel::MEDIUM_MANGA, Novel::MEDIUM_COMIC];

    /** The last page a reader may open. */
    public const MAX_PAGE = 10;

    /** Seconds a reader waits for another reader's fetch of the same page. */
    public const LOCK_WAIT_SECONDS = 20;

    /** Seconds the fetch lock lives (a cold page takes ~9 s). */
    public const LOCK_SECONDS = 120;

    /** alt_titles kept per group, and their length. */
    public const MAX_ALT_TITLES = 10;

    public function __construct(private RequestSearch $searches, private Discover $discover)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('novarr.requests.browse', true);
    }

    public static function cacheMinutes(): int
    {
        return max(1, (int) config('novarr.requests.browse_cache_minutes', 360));
    }

    /** A page's cache key; a genre page has its own (and a page without one keeps the key it always had). */
    public static function cacheKey(string $medium, string $sourceKey, string $list, int $page, ?string $genre = null): string
    {
        return 'request_browse_v1_' . sha1("{$medium}|{$sourceKey}|{$list}|{$page}" . ($genre !== null ? "|{$genre}" : ''));
    }

    /**
     * The genre a browse of $medium is for: the normalized flat form
     * (BookGenres::normalize()) when the medium's shelf is the book
     * catalogue, else null (no genre: an unknown value, another medium, or
     * a book source that cannot browse by genre).
     */
    public function genreFor(string $medium, mixed $genre): ?string
    {
        $genre = BookGenres::normalize($genre);
        if ($genre === null) {
            return null;
        }
        $chosen = $this->source($medium);

        return $chosen !== null ? $this->genreOf($medium, $chosen['source'], $genre) : null;
    }

    /** The shelves and genres a medium can be browsed by (BookGenres::taxonomy()), or null when it cannot. */
    public function genres(string $medium): ?array
    {
        $chosen = $this->source($medium);

        return $chosen !== null && static::browsesGenres($chosen['source']) ? BookGenres::taxonomy() : null;
    }

    private static function browsesGenres(Source $source): bool
    {
        return $source instanceof BookCatalogueSource;
    }

    /**
     * The source the shelf shows for a medium, or null (browse off, a medium
     * without a shelf, no source offering a list).
     *
     * @return ?array{key: string, source: Source}
     */
    public function source(string $medium): ?array
    {
        if (!static::enabled() || !in_array($medium, self::MEDIA, true)) {
            return null;
        }
        foreach ($this->searches->sources($this->discover, $medium) as $key => $source) {
            try {
                $offered = $source->discoverLists();
            } catch (\Throwable) {
                continue;
            }
            if (array_intersect(array_keys(self::LISTS), $offered) !== []) {
                return ['key' => (string) $key, 'source' => $source];
            }
        }

        return null;
    }

    /**
     * The lists the shelf offers for a medium, in LISTS order; [] when none.
     * With a book genre, the shelf charts (BookGenres::charts(): their order
     * and names depend on whether Hardcover is on) instead: Classics and the
     * all-books Hardcover lists are only offered for all books.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function lists(string $medium, ?string $genre = null): array
    {
        $chosen = $this->source($medium);
        if ($chosen === null) {
            return [];
        }

        return $this->genreOf($medium, $chosen['source'], $genre) !== null
            ? BookGenres::charts()
            : static::listsOf($chosen['source'], $medium);
    }

    /** genreFor() for a source already chosen (no second source lookup). */
    private function genreOf(string $medium, Source $source, ?string $genre): ?string
    {
        return $medium === Novel::MEDIUM_BOOK && static::browsesGenres($source) ? BookGenres::normalize($genre) : null;
    }

    /** @return array<int, array{id: string, name: string}> */
    private static function listsOf(Source $source, string $medium): array
    {
        try {
            $offered = $source->discoverLists();
        } catch (\Throwable) {
            return [];
        }
        $lists = [];
        foreach (self::LISTS as $id => $name) {
            if (in_array($id, $offered, true)) {
                $lists[] = ['id' => $id, 'name' => self::LIST_NAMES[$medium][$id] ?? $name];
            }
        }

        return $lists;
    }

    /**
     * One page of a list: its groups (RequestSearch::group()'s shape plus
     * alt_titles), whether a later page has items, and the source. Empty
     * for a list the source doesn't offer or a page out of 1..MAX_PAGE; null
     * when the source could not be reached (never cached).
     *
     * @return ?array{groups: array, has_more: bool, source: string, source_name: string}
     *
     * @throws LockTimeoutException another reader's fetch of the page took too long
     */
    public function page(string $medium, string $list, int $page, ?string $genre = null): ?array
    {
        $chosen = $this->source($medium);
        if ($chosen === null) {
            return ['groups' => [], 'has_more' => false, 'source' => '', 'source_name' => ''];
        }
        ['key' => $key, 'source' => $source] = $chosen;
        $genre = $this->genreOf($medium, $source, $genre);
        if (!$this->offers($source, $list, $genre) || $page < 1 || $page > self::MAX_PAGE) {
            return static::empty($source, $key);
        }

        $cacheKey = static::cacheKey($medium, $key, $list, $page, $genre);
        $fetch = fn() => $this->fetch($medium, $source, $key, $list, $page, $genre);

        try {
            $cached = static::valid(Cache::get($cacheKey));
            if ($cached !== null) {
                return $cached;
            }

            return Cache::lock($cacheKey . '_lock', self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, function () use ($cacheKey, $fetch) {
                // Another reader may have fetched it while this one waited.
                $cached = static::valid(Cache::get($cacheKey));
                if ($cached !== null) {
                    return $cached;
                }
                $result = $fetch();
                if ($result !== null) {
                    $this->store($cacheKey, $result);
                }

                return $result;
            });
        } catch (LockTimeoutException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // fetch() catches its own failures: this is the cache store.
            Log::warning('Request browse: cache store unavailable (' . $e->getMessage() . ') — fetching uncached');

            return $fetch();
        }
    }

    /**
     * Fetch a page afresh and replace its cache entry (requests:browse-warm).
     * False when it could not be fetched: the old entry stays.
     */
    public function refresh(string $medium, string $list, int $page = 1, ?string $genre = null): bool
    {
        $chosen = $this->source($medium);
        if ($chosen === null) {
            return false;
        }
        $genre = $this->genreOf($medium, $chosen['source'], $genre);
        if (!$this->offers($chosen['source'], $list, $genre) || $page < 1 || $page > self::MAX_PAGE) {
            return false;
        }
        $result = $this->fetch($medium, $chosen['source'], $chosen['key'], $list, $page, $genre);
        if ($result === null) {
            return false;
        }

        return $this->store(static::cacheKey($medium, $chosen['key'], $list, $page, $genre), $result);
    }

    /**
     * The group with this key on that page of the list (page() — fetched
     * when not cached); failing that, on any other page of the list already
     * cached (the reader's page may have been refreshed since they saw it).
     * Null when it is on none of them.
     *
     * @throws LockTimeoutException
     */
    public function find(string $medium, string $list, int $page, string $key, ?string $genre = null): ?array
    {
        if (!isset(self::LISTS[$list])) {
            return null;
        }
        $result = $this->page($medium, $list, $page, $genre);
        $found = static::groupIn($result['groups'] ?? [], $key);
        if ($found !== null) {
            return $found;
        }

        $chosen = $this->source($medium);
        if ($chosen === null) {
            return null;
        }
        $genre = $this->genreOf($medium, $chosen['source'], $genre);
        for ($other = 1; $other <= self::MAX_PAGE; $other++) {
            if ($other === $page) {
                continue;
            }
            try {
                $cached = static::valid(Cache::get(static::cacheKey($medium, $chosen['key'], $list, $other, $genre)));
            } catch (\Throwable) {
                return null;
            }
            $found = static::groupIn($cached['groups'] ?? [], $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private static function groupIn(array $groups, string $key): ?array
    {
        foreach ($groups as $group) {
            if (is_array($group) && ($group['key'] ?? null) === $key) {
                return $group;
            }
        }

        return null;
    }

    /** Whether the source offers the list: with a genre, one of the shelf charts. */
    private function offers(Source $source, string $list, ?string $genre = null): bool
    {
        if (!isset(self::LISTS[$list])) {
            return false;
        }
        if ($genre !== null) {
            return isset(BookGenres::CHARTS[$list]);
        }
        try {
            return in_array($list, $source->discoverLists(), true);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function empty(Source $source, string $key): array
    {
        return ['groups' => [], 'has_more' => false, 'source' => $key, 'source_name' => RequestSearch::label($source, $key)];
    }

    /** A cached page, or null when the entry is missing or not a page. */
    private static function valid(mixed $cached): ?array
    {
        return is_array($cached) && is_array($cached['groups'] ?? null) && is_bool($cached['has_more'] ?? null)
            && is_string($cached['source'] ?? null) && is_string($cached['source_name'] ?? null)
            ? $cached : null;
    }

    /**
     * Cache a page for cacheMinutes(), or for less when the source asked
     * (a page's `cache_minutes`: a Hardcover genre chart, or Open Library's
     * shown in its place, BookCatalogueSource::genrePage()).
     */
    private function store(string $cacheKey, array $result): bool
    {
        $minutes = static::cacheMinutes();
        if (is_int($result['cache_minutes'] ?? null) && $result['cache_minutes'] > 0) {
            $minutes = min($minutes, $result['cache_minutes']);
        }
        try {
            return Cache::put($cacheKey, $result, now()->addMinutes($minutes));
        } catch (\Throwable $e) {
            Log::warning('Request browse: page not cached: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Ask the source for one page and group it. Null when the source could
     * not be reached (answered null or threw). A page the source wants kept
     * briefly carries its `cache_minutes` (store()).
     */
    private function fetch(string $medium, Source $source, string $key, string $list, int $page, ?string $genre = null): ?array
    {
        $cacheMinutes = null;
        try {
            if ($genre !== null && $source instanceof BookCatalogueSource) {
                $answer = $source->genrePage($genre, $list, $page);
                $items = is_array($answer['items'] ?? null) ? $answer['items'] : null;
                $hasMore = (bool) ($answer['has_more'] ?? false);
                $cacheMinutes = is_int($answer['cache_minutes'] ?? null) ? $answer['cache_minutes'] : null;
            } elseif ($source instanceof PagedDiscover) {
                $answer = $source->discoverPage($list, null, $page);
                $items = is_array($answer['items'] ?? null) ? $answer['items'] : null;
                $hasMore = (bool) ($answer['has_more'] ?? false);
            } elseif ($page === 1) {
                $items = $source->discover($list);
                $hasMore = false;
            } else {
                return static::empty($source, $key);
            }
        } catch (\Throwable $e) {
            Log::warning("Request browse: {$key} {$list}" . ($genre !== null ? " ({$genre})" : '') . " page {$page} threw: " . $e->getMessage());
            $items = null;
            $hasMore = false;
        }
        SourceHealth::record(SourceHealth::keyForSource($source), SourceHealth::KIND_SEARCH, $items !== null, 'fetch_failed', "Request browse {$list} page {$page}: the source could not be reached.");
        if (!is_array($items)) {
            return null;
        }

        // Hits as RequestSearch::run() builds them (no relevance filter: there is no query).
        $name = RequestSearch::label($source, $key);
        $hits = [];
        $altTitles = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            // (A book chart's full release date rides along: RequestSearch::hitItem().)
            $hits[] = ['key' => $key, 'name' => $name, 'item' => RequestSearch::hitItem($item, $key)];
            $groupKey = RequestSearch::groupKey($medium, Discover::normalizeName((string) ($item['name'] ?? '')));
            foreach ((array) ($item['alt_titles'] ?? []) as $alt) {
                if (is_string($alt) && trim($alt) !== '') {
                    $altTitles[$groupKey][] = mb_substr(trim($alt), 0, 255);
                }
            }
        }

        $groups = array_map(function (array $group) use ($altTitles) {
            $group['alt_titles'] = array_slice(array_values(array_unique($altTitles[$group['key']] ?? [])), 0, self::MAX_ALT_TITLES);

            return $group;
        }, RequestSearch::group($hits, $medium, ''));

        return [
            'groups' => $groups,
            'has_more' => $hasMore && $page < self::MAX_PAGE,
            'source' => $key,
            'source_name' => $name,
        ] + ($cacheMinutes !== null ? ['cache_minutes' => $cacheMinutes] : []);
    }
}
