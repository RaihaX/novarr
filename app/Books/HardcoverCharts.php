<?php

namespace App\Books;

use App\Sources\PagedDiscover;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The Trending now and New & popular charts of a book shelf or genre
 * (App\Books\BookGenres::HARDCOVER_CHARTS) from Hardcover (App\Books\
 * Hardcover), when a token is set and the source is on (enabled()).
 * Open Library's counts are all-time, so its charts of a genre were the
 * same classics every month; Hardcover's are what its readers finish and
 * tag now.
 *
 *   - New & popular: the books released since BookGenres::recentSince()
 *     and already out (released()) that carry one of the genre's Genre
 *     tags, the most read first
 *     (users_count; one call of 100), kept when they are in the genre
 *     (inGenre()), in Hardcover's order.
 *   - Trending now: the month's POOL_SIZE most finished books
 *     (books_trending, three calls of 100 ids, then their rows with their
 *     Genre tags, three more), shared by every genre (the "pool"), kept in
 *     trending order when they are in the genre; then filled from the
 *     genre's New & popular (books not already there), so a niche genre is
 *     never a three-item page.
 *
 * Is a book in a genre? Only its first TOP_GENRES Genre tags count (a
 * book carries a long tail of weak tags: "Dungeon Crawler Carl" has
 * Mystery fifth). A fiction genre (or All fiction) needs one of its tags
 * there; a non-fiction one needs one of its tags AND none that marks
 * fiction (NOT_NONFICTION: a thriller tagged Psychology is not
 * non-fiction).
 *
 * Speed: Hardcover::query() spaces calls a second apart, so a cold pool
 * costs about six seconds. Each genre chart's ranked items, and the pool
 * (each book's item and Genre slugs, nothing else), are kept CACHE_HOURS:
 * a page is a slice of a cached list, with no filtering and no re-reading
 * of Hardcover's large raw answers (themselves kept only RAW_CACHE_SECONDS,
 * so the nightly rebuild sees fresh ones). `books:charts` rebuilds the
 * pool and every chart nightly, so readers rarely meet a cold list; a cold
 * one is built when first asked for. While Hardcover fails, it is not
 * asked again for DOWN_MINUTES (the caller shows Open Library's chart).
 *
 * Every failure is null (logged), never thrown: BookCatalogueSource::
 * genrePage() then falls back to Open Library's chart of the same id.
 */
class HardcoverCharts
{
    /** The chart ids Hardcover answers (the other two stay Open Library's). */
    public const CHARTS = ['trending', 'new'];

    /** A book's Genre tags that count for inGenre(), most given first. */
    public const TOP_GENRES = 3;

    /**
     * Genre tags that make a book fiction whatever else it carries: with
     * one among its first TOP_GENRES it is in no non-fiction genre ("The
     * Metamorphosis" is Classics, Philosophy; a thriller is tagged
     * Psychology). Not All fiction's own list: Crime and Mystery are left
     * out, because memoirs and true crime carry them too.
     */
    public const NOT_NONFICTION = [
        'fiction', 'literature-fiction', 'literary-fiction', 'classics', 'dystopian', 'fantasy', 'science-fiction',
        'thriller', 'thriller-suspense', 'romance', 'horror', 'historical-fiction', 'young-adult',
    ];

    /** The month's most trending books asked for the pool. */
    public const POOL_SIZE = 300;

    /** books_trending's window for Trending now. */
    public const DURATION = 'month';

    /** Books asked of Hardcover for a genre's New & popular (one call). */
    public const NEW_LIMIT = 100;

    /** Hours a chart's ranked list (and the pool) is kept; past the nightly rebuild, so it never runs out first. */
    public const CACHE_HOURS = 26;

    /** Seconds Hardcover's raw answers are kept (CatalogueHttp): a retry within the hour asks nothing twice. */
    public const RAW_CACHE_SECONDS = 3600;

    /**
     * Minutes RequestBrowse keeps a page of these charts: a page is a cheap
     * slice of the cached list, so a short life lets a rebuilt list show
     * soon. A page that fell back to Open Library is kept FALLBACK_MINUTES.
     */
    public const PAGE_CACHE_MINUTES = 30;

    public const FALLBACK_MINUTES = 10;

    /** Minutes Hardcover is left alone after a failure (readers get Open Library meanwhile). */
    public const DOWN_MINUTES = 10;

    /** Genre slugs kept per book in the pool (only the first TOP_GENRES count; the rest lets TOP_GENRES be tuned without a rebuild). */
    private const KEPT_SLUGS = 10;

    /** Seconds the pool's build lock lives, and a reader waits for another's build. */
    private const LOCK_SECONDS = 120;

    private const LOCK_WAIT_SECONDS = 30;

    private const PREFIX = 'hardcover_charts_v1_';

    public function __construct(private Hardcover $hardcover)
    {
    }

    /** Whether the charts come from Hardcover: a token set and the source switched on. */
    public static function enabled(): bool
    {
        return BookLookup::sourceEnabled('hardcover');
    }

    /** Whether Hardcover answers this chart id (when enabled()). */
    public static function offers(string $chart): bool
    {
        return in_array($chart, self::CHARTS, true);
    }

    /**
     * One page of a genre's chart: a slice of its ranked list. Empty for an
     * unknown genre or chart or a page out of range; null when Hardcover is
     * off, could not be asked or has no book for the genre (the caller
     * falls back).
     *
     * @return ?array{items: list<array>, has_more: bool}
     */
    public function page(string $genre, string $chart, int $page, int $perPage): ?array
    {
        if (!static::enabled()) {
            return null;
        }
        if (!static::offers($chart) || BookGenres::hardcoverSlugs($genre) === null || $page < 1 || $page > PagedDiscover::MAX_PAGE || $perPage < 1) {
            return ['items' => [], 'has_more' => false];
        }
        $items = $this->ranked($genre, $chart);

        // No book at all (a genre tag Hardcover renamed, say) is no chart to show: as a failure, the caller falls back.
        return $items === null || $items === [] ? null : static::slice($items, $page, $perPage);
    }

    /**
     * A genre chart's ranked items: cached, else built (and cached); null
     * when Hardcover could not be asked.
     *
     * @return ?list<array>
     */
    public function ranked(string $genre, string $chart): ?array
    {
        if (!static::offers($chart) || BookGenres::hardcoverSlugs($genre) === null) {
            return null;
        }
        $key = static::chartKey($genre, $chart);
        $cached = static::get($key);
        if ($cached !== null) {
            return $cached;
        }
        if (static::isDown()) {
            return null;
        }
        $items = $chart === 'new' ? $this->fetchNew($genre) : $this->buildTrending($genre, $this->pool());
        if ($items === null) {
            return null;
        }
        static::put($key, $items);

        return $items;
    }

    /**
     * The shared trending pool: cached, else fetched under a lock (readers
     * of several genres at once make one set of calls). Null when Hardcover
     * could not be asked, or another reader's build took too long.
     *
     * @return ?list<array{item: array, genres: list<string>}>
     */
    public function pool(): ?array
    {
        $cached = static::get(self::PREFIX . 'pool');
        if ($cached !== null) {
            return $cached;
        }
        $build = function () {
            $cached = static::get(self::PREFIX . 'pool');
            if ($cached !== null) {
                return $cached;
            }
            $pool = $this->fetchPool();
            if ($pool !== null) {
                static::put(self::PREFIX . 'pool', $pool);
            }

            return $pool;
        };
        try {
            $lock = Cache::lock(self::PREFIX . 'pool_lock', self::LOCK_SECONDS);
        } catch (\Throwable) {
            // A store without locks: build unguarded.
            return $build();
        }
        try {
            return $lock->block(self::LOCK_WAIT_SECONDS, $build);
        } catch (LockTimeoutException) {
            Log::info('Hardcover charts: the trending pool is still being built by another request');

            return null;
        }
    }

    /**
     * Fetch the pool afresh and every genre's two charts, and replace their
     * cached lists (books:charts). A chart that could not be fetched keeps
     * its cached list; nothing is replaced when the pool could not be.
     *
     * @param  ?callable(string $genre, bool $ok): void  $progress
     * @return array{pool: ?int, built: int, failed: list<string>}
     */
    public function rebuild(?callable $progress = null): array
    {
        $pool = $this->fetchPool();
        if ($pool === null) {
            return ['pool' => null, 'built' => 0, 'failed' => BookGenres::all()];
        }
        static::put(self::PREFIX . 'pool', $pool);
        Cache::forget(self::PREFIX . 'down');
        $built = 0;
        $failed = [];
        foreach (BookGenres::all() as $genre) {
            $new = $this->fetchNew($genre);
            if ($new !== null) {
                static::put(static::chartKey($genre, 'new'), $new);
                static::put(static::chartKey($genre, 'trending'), static::fill(static::rank($pool, $genre), $new));
                $built++;
            } else {
                $failed[] = $genre;
            }
            if ($progress !== null) {
                $progress($genre, $new !== null);
            }
        }

        return ['pool' => count($pool), 'built' => $built, 'failed' => $failed];
    }

    // ---- The pure parts --------------------------------------------------------------

    /**
     * Whether a book is in a genre, from its Genre tags (Hardcover's
     * `genres`: a list of {tag, tagSlug, count…}, null, [] or a JSON string
     * of the list; or the pool's slugs): only its first TOP_GENRES count. A
     * fiction genre or All fiction: one of its slugs is among them. A
     * non-fiction genre or All non-fiction: one of its slugs is, and none of
     * NOT_NONFICTION. False for an unknown genre.
     */
    public static function inGenre(mixed $genres, string $genre): bool
    {
        $slugs = BookGenres::hardcoverSlugs($genre);
        if ($slugs === null) {
            return false;
        }
        $top = array_slice(static::genreSlugs($genres), 0, self::TOP_GENRES);
        if (array_intersect($top, $slugs) === []) {
            return false;
        }

        return BookGenres::shelfOf($genre) !== BookGenres::NONFICTION
            || array_intersect($top, self::NOT_NONFICTION) === [];
    }

    /**
     * A book's Genre tag slugs, the most given first (by `count` when the
     * tags carry one; Hardcover already sends them so). A tag without a
     * slug is slugged from its name.
     *
     * @return list<string>
     */
    public static function genreSlugs(mixed $genres): array
    {
        if (is_string($genres)) {
            $genres = json_decode($genres, true);
        }
        if (!is_array($genres)) {
            return [];
        }
        $tags = [];
        foreach (array_values($genres) as $i => $tag) {
            if (is_string($tag)) {
                $slug = $tag;
                $count = null;
            } elseif (is_array($tag)) {
                $slug = (string) ($tag['tagSlug'] ?? '');
                if (trim($slug) === '') {
                    $slug = Str::slug((string) ($tag['tag'] ?? ''));
                }
                $count = is_numeric($tag['count'] ?? null) ? (int) $tag['count'] : null;
            } else {
                continue;
            }
            $slug = strtolower(trim($slug));
            if ($slug !== '') {
                $tags[] = ['slug' => $slug, 'count' => $count, 'i' => $i];
            }
        }
        // Most given first; ties (or no counts) keep Hardcover's order.
        usort($tags, fn($a, $b) => [$b['count'] ?? -1, $a['i']] <=> [$a['count'] ?? -1, $b['i']]);

        return array_values(array_unique(array_column($tags, 'slug')));
    }

    /**
     * `books` rows (with `genres`) as pool entries: the Discover item and
     * the Genre slugs; rows without a title or slug are dropped.
     *
     * @param  iterable<array>  $rows
     * @return list<array{item: array, genres: list<string>}>
     */
    public static function entries(iterable $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($item = Hardcover::discoverItem($row)) !== null) {
                $entries[] = ['item' => $item, 'genres' => array_slice(static::genreSlugs($row['genres'] ?? null), 0, self::KEPT_SLUGS)];
            }
        }

        return $entries;
    }

    /**
     * The items of the entries in a genre, in their order, each book once
     * (by its Hardcover URL).
     *
     * @param  list<array{item: array, genres: list<string>}>  $entries
     * @return list<array>
     */
    public static function rank(array $entries, string $genre): array
    {
        $items = [];
        $seen = [];
        foreach ($entries as $entry) {
            $item = $entry['item'] ?? null;
            $url = is_array($item) ? (string) ($item['url'] ?? '') : '';
            if ($url === '' || isset($seen[$url]) || !static::inGenre($entry['genres'] ?? [], $genre)) {
                continue;
            }
            $seen[$url] = true;
            $items[] = $item;
        }

        return $items;
    }

    /**
     * $first, then the items of $more it does not have (by URL), in $more's order.
     *
     * @return list<array>
     */
    public static function fill(array $first, array $more): array
    {
        $seen = [];
        foreach ($first as $item) {
            $seen[(string) ($item['url'] ?? '')] = true;
        }
        foreach ($more as $item) {
            $url = (string) ($item['url'] ?? '');
            if ($url !== '' && !isset($seen[$url])) {
                $seen[$url] = true;
                $first[] = $item;
            }
        }

        return array_values($first);
    }

    /**
     * The rows already out on $today (Y-m-d): one with a release date after
     * it is dropped (announced, not yet readable); one without a date stays.
     *
     * @param  iterable<array>  $rows
     * @return list<array>
     */
    public static function released(iterable $rows, string $today): array
    {
        $out = [];
        foreach ($rows as $row) {
            $date = is_array($row) && is_string($row['release_date'] ?? null) ? substr($row['release_date'], 0, 10) : null;
            if (is_array($row) && ($date === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date <= $today)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Page $page of a ranked list, $perPage a page; has_more while a later
     * page has items and is within PagedDiscover::MAX_PAGE.
     *
     * @return array{items: list<array>, has_more: bool}
     */
    public static function slice(array $items, int $page, int $perPage): array
    {
        if ($page < 1 || $perPage < 1 || $page > PagedDiscover::MAX_PAGE) {
            return ['items' => [], 'has_more' => false];
        }
        $offset = ($page - 1) * $perPage;

        return [
            'items' => array_values(array_slice($items, $offset, $perPage)),
            'has_more' => count($items) > $offset + $perPage && $page < PagedDiscover::MAX_PAGE,
        ];
    }

    /**
     * The books_bool_exp of a genre's New & popular: released since
     * $since (and, with $until, no later than that year: a book announced
     * for next year is saved by many readers and can be read by none) and
     * carrying one of the genre's Genre tags. Null for an unknown genre.
     */
    public static function newWhere(string $genre, int $since, ?int $until = null): ?array
    {
        $slugs = BookGenres::hardcoverSlugs($genre);
        if ($slugs === null) {
            return null;
        }

        return ['_and' => [
            ['release_year' => ['_gte' => $since] + ($until !== null ? ['_lte' => $until] : [])],
            ['_or' => array_map(fn(string $slug) => ['cached_tags' => ['_contains' => ['Genre' => [['tagSlug' => $slug]]]]], $slugs)],
        ]];
    }

    // ---- Hardcover --------------------------------------------------------------

    /**
     * The pool, fetched: the month's POOL_SIZE most trending ids (calls of
     * Hardcover::TRENDING_MAX) and their rows, in trending order. Null when
     * any call failed (a partial pool would be kept a day).
     *
     * @return ?list<array{item: array, genres: list<string>}>
     */
    private function fetchPool(): ?array
    {
        $ids = [];
        for ($offset = 0; $offset < self::POOL_SIZE; $offset += Hardcover::TRENDING_MAX) {
            $batch = $this->hardcover->trendingIds(self::DURATION, min(Hardcover::TRENDING_MAX, self::POOL_SIZE - $offset), $offset, self::RAW_CACHE_SECONDS);
            if ($batch === null) {
                Log::info("Hardcover charts: books_trending ({$offset}) could not be read");
                static::markDown();

                return null;
            }
            array_push($ids, ...$batch);
            if (count($batch) < Hardcover::TRENDING_MAX) {
                break;
            }
        }
        $ids = array_values(array_unique($ids));
        $rows = [];
        foreach (array_chunk($ids, Hardcover::TRENDING_MAX) as $chunk) {
            $byId = $this->hardcover->booksByIds($chunk, true, self::RAW_CACHE_SECONDS);
            if ($byId === null) {
                Log::info('Hardcover charts: the trending books could not be read');
                static::markDown();

                return null;
            }
            $rows += $byId;
        }
        $ranked = [];
        foreach ($ids as $id) {
            if (isset($rows[$id])) {
                $ranked[] = $rows[$id];
            }
        }

        return static::entries($ranked);
    }

    /**
     * A genre's New & popular, fetched (one call); null when it failed.
     *
     * @return ?list<array>
     */
    private function fetchNew(string $genre): ?array
    {
        $where = static::newWhere($genre, BookGenres::recentSince(), (int) now()->year);
        if ($where === null) {
            return null;
        }
        $rows = $this->hardcover->booksWhere($where, self::NEW_LIMIT, true, self::RAW_CACHE_SECONDS);
        if ($rows === null) {
            Log::info("Hardcover charts: New & popular of {$genre} could not be read");
            static::markDown();

            return null;
        }

        return static::rank(static::entries(static::released($rows, now()->toDateString())), $genre);
    }

    /** @return ?list<array> Trending now of a genre from the pool, filled from its New & popular */
    private function buildTrending(string $genre, ?array $pool): ?array
    {
        if ($pool === null) {
            return null;
        }
        $new = $this->ranked($genre, 'new');

        return $new === null ? null : static::fill(static::rank($pool, $genre), $new);
    }

    // ---- The cache --------------------------------------------------------------

    public static function chartKey(string $genre, string $chart): string
    {
        return self::PREFIX . $chart . '_' . $genre;
    }

    /** A cached list, or null when missing (or the store is down). */
    private static function get(string $key): ?array
    {
        try {
            $hit = Cache::get($key);
        } catch (\Throwable) {
            return null;
        }

        return is_array($hit) ? $hit : null;
    }

    private static function put(string $key, array $value): void
    {
        try {
            Cache::put($key, $value, now()->addHours(self::CACHE_HOURS));
        } catch (\Throwable $e) {
            Log::warning('Hardcover charts: not cached: ' . $e->getMessage());
        }
    }

    private static function isDown(): bool
    {
        try {
            return Cache::has(self::PREFIX . 'down');
        } catch (\Throwable) {
            return false;
        }
    }

    private static function markDown(): void
    {
        try {
            Cache::put(self::PREFIX . 'down', true, now()->addMinutes(self::DOWN_MINUTES));
        } catch (\Throwable) {
            // Asked again next time.
        }
    }
}
