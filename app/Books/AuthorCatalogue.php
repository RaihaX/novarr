<?php

namespace App\Books;

use App\BookAuthorCatalogue;
use App\BookSeriesInfo;
use App\Jobs\RunNovelCommand;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The library's authors and the BOOK series Hardcover lists for each, owned
 * or not (App\BookAuthorCatalogue, one row per author):
 *
 *   sync()      a row for every author of the books and audiobooks
 *               (AuthorWorks); rows of authors the library no longer has
 *               go, unless the owner linked or hid them
 *   refresh()   asks Hardcover for one author: which of its author records
 *               they are (pick(), unless the owner chose: linkBySlug(),
 *               confirm()), then their series, cleaned (clean())
 *
 * `books:author-catalogue` runs both nightly (oldest checked first); an
 * author never checked can have one look-up queued (queueFirstLookup()).
 * Hardcover failing never breaks anything: the row is left as it was. Its
 * answers are never cached (NO_CACHE): what is worth keeping is the row.
 */
class AuthorCatalogue
{
    /** Rows of each series' book_series asked for at most (SeriesCatalogue::ROWS for one series alone). */
    public const ROWS = 200;

    /** Series asked for in one call. */
    public const PAGE = 25;

    /** Calls for one author's series at most. */
    public const MAX_PAGES = 8;

    /** Hardcover's raw answers are not kept: a refresh gets today's, and the nightly run does not fill the cache. */
    private const NO_CACHE = 0;

    /** First look-ups queued an hour at most, over all authors; the nightly run asks about the rest. */
    public const FIRST_LOOKUPS_AN_HOUR = 30;

    /** What a run's list of rows holds: not the series (long), which refresh() reads one row at a time. */
    private const LISTED = ['id', 'key', 'name', 'checked_at'];

    /** Author search hits read. */
    public const HITS = 8;

    /** Hardcover author records taken for one person at most. */
    public const MAX_IDS = 3;

    /** Two series whose books (or titles) overlap this much (Jaccard index) are the same list. */
    public const SAME_LIST = 0.8;

    /**
     * A series is one hardly anyone has (`minor`, folded away on the page)
     * when the author's most read series has more than this many times its
     * readers: B. V. Larson's two Polish "Legion Nieśmiertelnych" lists, no
     * translator named, have 1 and 2 readers to Undying Mercenaries' 255,
     * where his least read series of its own has 6.
     */
    public const HARDLY_READ = 100;

    /**
     * A page of the series of those authors, most books first, each with
     * its reading order. Run against Hardcover on 2026-12-24 (saved, rows
     * trimmed, in tests/fixtures/hardcover/author-series-*.json): 7 series
     * and 157 rows in 0.4 s for Aer-ki Jyr, 17 and 107 for B. V. Larson.
     * A series without books (books_count 0) is an empty record there
     * ("Star Force Universe" and "Apex" of Aer-ki Jyr's): nothing to list.
     */
    public const QUERY_SERIES = 'query ($ids: [Int!], $limit: Int!, $offset: Int!) { series(where: {author_id: {_in: $ids}, books_count: {_gt: 0}, canonical_id: {_is_null: true}}, order_by: [{books_count: desc}, {id: asc}], limit: $limit, offset: $offset) { '
        . SeriesCatalogue::SERIES_FIELDS_START . self::ROWS . SeriesCatalogue::SERIES_FIELDS_END . ' } }';

    /** The author of a page address on Hardcover (run on 2026-12-24: tests/fixtures/hardcover/author-by-slug-aer-ki-jyr.json). */
    private const QUERY_BY_SLUG = 'query ($slug: String!) { authors(where: {slug: {_eq: $slug}}, limit: 3) { id name slug books_count } }';

    public function __construct(private Hardcover $hardcover)
    {
    }

    /** Hardcover is set up and the owner did not switch this off (novarr.books.author_catalogue). */
    public static function enabled(): bool
    {
        return Hardcover::enabled() && (bool) config('novarr.books.author_catalogue', true);
    }

    // ------------------------------------------------------------------
    // sync
    // ------------------------------------------------------------------

    /**
     * Make the table match the library's authors, read afresh: one
     * statement over the table besides AuthorWorks', then only the rows
     * that change.
     *
     * @return array{authors: int, created: int, deleted: int}
     */
    public static function sync(): array
    {
        AuthorWorks::forget();
        $names = [];
        foreach (AuthorWorks::index() as $author) {
            $names[BookAuthorCatalogue::keyOf($author['name'])] ??= mb_substr($author['name'], 0, 255);
        }
        $counts = ['authors' => count($names), 'created' => 0, 'deleted' => 0];

        $rows = BookAuthorCatalogue::query()->get(['id', 'key', 'name', 'linked_by_owner_at', 'hidden_by_owner_at'])->keyBy('key');
        $now = now();
        $insert = [];
        foreach ($names as $key => $name) {
            $row = $rows->get($key);
            if ($row === null) {
                $insert[] = ['key' => (string) $key, 'name' => $name, 'created_at' => $now, 'updated_at' => $now];
            } elseif ($row->name !== $name) {
                $row->forceFill(['name' => $name])->save();
            }
        }
        foreach (array_chunk($insert, 200) as $chunk) {
            // Ignoring: MariaDB may hold two keys PHP tells apart for the same (its collation), and one such
            // author must not keep all the others out.
            $counts['created'] += BookAuthorCatalogue::query()->insertOrIgnore($chunk);
        }

        $gone = $rows->filter(fn(BookAuthorCatalogue $row) => !isset($names[$row->key])
            && $row->linked_by_owner_at === null && $row->hidden_by_owner_at === null)->pluck('id')->all();
        foreach (array_chunk($gone, 500) as $chunk) {
            $counts['deleted'] += BookAuthorCatalogue::whereIn('id', $chunk)->delete();
        }

        return $counts;
    }

    /**
     * The row of one author, made when the library has the author but no row
     * yet; null for an author of neither. No other row is touched (sync()
     * is the nightly run's).
     */
    public static function rowFor(string $name): ?BookAuthorCatalogue
    {
        $row = BookAuthorCatalogue::forAuthor($name);
        $author = $row === null ? AuthorWorks::of($name) : null;
        if ($author === null) {
            return $row;
        }
        // Ignoring: another run may have made it just now.
        BookAuthorCatalogue::query()->insertOrIgnore([
            'key' => BookAuthorCatalogue::keyOf($author['name']), 'name' => mb_substr($author['name'], 0, 255),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return BookAuthorCatalogue::forAuthor($author['name']);
    }

    /**
     * Rows due a check: never checked, then checked more than
     * SeriesCatalogue::STALE_DAYS ago, oldest first; never one the owner hid.
     * Only their LISTED columns.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, BookAuthorCatalogue>
     */
    public static function due(int $limit)
    {
        return static::inOrder()
            ->where(fn($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subDays(SeriesCatalogue::STALE_DAYS)))
            ->limit(max(0, $limit))
            ->get(self::LISTED);
    }

    /**
     * Every row but the hidden ones, in due()'s order
     * (`books:author-catalogue --all`). Only their LISTED columns.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, BookAuthorCatalogue>
     */
    public static function all()
    {
        return static::inOrder()->get(self::LISTED);
    }

    private static function inOrder()
    {
        return BookAuthorCatalogue::query()
            ->whereNull('hidden_by_owner_at')
            // By when it was last asked, answered or not: an author Hardcover keeps failing on (too big an
            // answer, say) goes to the back, so the same few never hold up every night's run.
            ->orderByRaw('CASE WHEN COALESCE(tried_at, checked_at) IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw('COALESCE(tried_at, checked_at)')
            ->orderBy('id');
    }

    // ------------------------------------------------------------------
    // pick: which Hardcover author records are this author
    // ------------------------------------------------------------------

    /**
     * Which of the author search's hits are the library's author:
     *   - a candidate is a hit that names one person, this one
     *     (isCandidate());
     *   - the best candidate is the one with evidence (one of the library's
     *     series or titles is among its own), then the library's very name
     *     (without evidence, a bigger "John Smith" is a stranger to "J.
     *     Smith"), then the most books, then the lower id;
     *   - the other candidates with at least one book and the best one's name
     *     (listingKey), or that name but for middle names
     *     (sameButForMiddleNames()), are the same person and are taken too,
     *     MAX_IDS in all: those with the most books, and always the best one;
     *   - the main record, whose name and slug are shown, is the one of them
     *     with the most books.
     * Without evidence on any record taken the pick is a guess by name.
     * Pure.
     *
     * @param  list<array>  $hits  Hardcover::searchAuthors()'s documents
     * @param  array{series?: list<string>, titles?: list<string>}  $evidence  the library's series names and book titles of this author
     * @return array{ids: list<int>, name: string, slug: ?string, evidence: bool}  ids: the main record's first; [] for none
     */
    public static function pick(array $hits, string $name, array $evidence = []): array
    {
        $key = AuthorNames::listingKey($name);
        $candidates = [];
        foreach ($hits as $hit) {
            $id = $hit['id'] ?? null;
            if (!is_numeric($id) || (int) $id <= 0 || !static::isCandidate((string) ($hit['name'] ?? ''), $name)) {
                continue;
            }
            $theirKey = AuthorNames::listingKey(AuthorNames::listed((string) $hit['name'])[0]);
            $books = (int) ($hit['books_count'] ?? 0);
            $found = static::hasEvidence($hit, $evidence);
            $candidates[(int) $id] ??= [
                'id' => (int) $id,
                'hit' => $hit,
                'key' => $theirKey,
                'books' => $books,
                'evidence' => $found,
                'rank' => [$found ? 1 : 0, $theirKey === $key ? 1 : 0, $books, -(int) $id],
            ];
        }
        if ($candidates === []) {
            return ['ids' => [], 'name' => '', 'slug' => null, 'evidence' => false];
        }
        usort($candidates, fn(array $a, array $b) => $b['rank'] <=> $a['rank']);

        $best = array_shift($candidates);
        $same = array_filter($candidates, fn(array $c) => $c['books'] > 0
            && ($c['key'] === $best['key'] || static::sameButForMiddleNames($c['key'], $best['key'])));
        // Most books first (a stable sort: ties stay in the order above).
        $mostBooks = fn(array $a, array $b) => $b['books'] <=> $a['books'];
        usort($same, $mostBooks);
        $taken = [$best, ...array_slice($same, 0, self::MAX_IDS - 1)];
        usort($taken, $mostBooks);
        $slug = trim((string) ($taken[0]['hit']['slug'] ?? ''));

        return [
            'ids' => array_column($taken, 'id'),
            'name' => static::squash((string) $taken[0]['hit']['name']),
            'slug' => $slug !== '' ? mb_substr($slug, 0, 255) : null,
            'evidence' => in_array(true, array_column($taken, 'evidence'), true),
        ];
    }

    /**
     * Whether two names are the same but for middle names or initials: the
     * same first word and the same last one of two or more
     * (AuthorNames::listingKey()'s words). "Christopher Nuttall" and
     * "Christopher G. Nuttall" are; "J. Smith" and "John Smith" are not, nor
     * is a one-word name anybody. Middle names that both give must agree,
     * one for one, in full or as an initial: "Ada Marie Wren" is "Ada M.
     * Wren" and never "Ada Lee Wren". Pure.
     */
    public static function sameButForMiddleNames(string $a, string $b): bool
    {
        $a = explode(' ', AuthorNames::listingKey($a));
        $b = explode(' ', AuthorNames::listingKey($b));
        if (count($a) < 2 || count($b) < 2 || $a[0] !== $b[0] || end($a) !== end($b)) {
            return false;
        }
        $mine = array_slice($a, 1, -1);
        $theirs = array_slice($b, 1, -1);
        if ($mine === [] || $theirs === []) {
            return true;
        }
        if (count($mine) !== count($theirs)) {
            return false;
        }
        foreach ($mine as $i => $word) {
            $other = $theirs[$i];
            $initial = (mb_strlen($word) === 1 && str_starts_with($other, $word)) || (mb_strlen($other) === 1 && str_starts_with($word, $other));
            if ($word !== $other && !$initial) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a hit's name is one person and that person is $name: the same
     * listingKey, or the same person by AuthorNames::compatible() ("Christopher
     * Nuttall", "Christopher G. Nuttall"), or two words turned round ("Liu
     * Cixin", "Cixin Liu"). compatible() takes a surname alone for anybody of
     * that surname ("Zoras" for "Georgios Th ZORAS"), so it is asked only
     * when both names have more than one word. Pure.
     */
    private static function isCandidate(string $theirs, string $name): bool
    {
        // Several people, or a book's "title by author", in one record.
        if (preg_match('/[&|]| and | by /iu', $theirs) === 1) {
            return false;
        }
        $people = AuthorNames::listed($theirs);
        $ourKey = AuthorNames::listingKey($name);
        if (count($people) !== 1 || $ourKey === '') {
            return false;
        }
        $theirKey = AuthorNames::listingKey($people[0]);
        if ($theirKey === $ourKey) {
            return true;
        }
        $ourWords = explode(' ', $ourKey);
        $theirWords = explode(' ', $theirKey);
        if (count($ourWords) < 2 || count($theirWords) < 2) {
            return false;
        }

        return AuthorNames::compatible($people[0], $name)
            || (count($ourWords) === 2 && $theirWords === array_reverse($ourWords));
    }

    /** Whether a hit has one of the library's series (BookSeriesInfo::keyOf()) or titles (SeriesPage::titleWords()). Pure. */
    private static function hasEvidence(array $hit, array $evidence): bool
    {
        $share = fn(callable $as, mixed $theirs, mixed $ours) => array_intersect(
            static::keys($as, (array) $theirs),
            static::keys($as, (array) $ours),
        ) !== [];

        return $share([BookSeriesInfo::class, 'keyOf'], $hit['series_names'] ?? [], $evidence['series'] ?? [])
            || $share([SeriesPage::class, 'titleWords'], $hit['books'] ?? [], $evidence['titles'] ?? []);
    }

    /** @return list<string> each text through $as, the empty ones left out */
    private static function keys(callable $as, array $texts): array
    {
        return array_values(array_filter(array_map(fn($t) => is_scalar($t) ? $as((string) $t) : '', $texts), fn(string $k) => $k !== ''));
    }

    // ------------------------------------------------------------------
    // refresh
    // ------------------------------------------------------------------

    /**
     * Ask Hardcover about one author and store what it says. True: found,
     * with at least one series kept; false: Hardcover knows no such author,
     * or no series of theirs (stored as such, checked_at set); null:
     * Hardcover could not be asked: the row stays as it was, but for when
     * it was last tried (tried_at: due()'s order). Null too when the owner
     * linked, confirmed or unlinked the author while Hardcover was being
     * asked: this answer is about the old link, so none of it is stored.
     *
     * One call for the author (none when the owner chose the record), one
     * per PAGE series.
     */
    public function refresh(BookAuthorCatalogue $row): ?bool
    {
        if (!static::enabled()) {
            return null;
        }
        try {
            // As it is now: the owner may have linked the author since a long run loaded its rows.
            $row->refresh();
            $row->forceFill(['tried_at' => now()])->save();
            $works = AuthorWorks::of((string) $row->name) ?? ['units' => [], 'series' => []];
            $link = static::linkOf($row);
            $author = $row->linked_by_owner_at !== null
                ? ['ids' => array_map('intval', (array) $row->hardcover_ids), 'name' => $row->hardcover_name, 'slug' => $row->hardcover_slug, 'evidence' => true]
                : $this->find((string) $row->name, $works);
            if ($author === null) {
                return null;
            }
            $raw = $author['ids'] === [] ? [] : $this->fetchSeries($author['ids']);
            if ($raw === null) {
                return null;
            }
            $linked = $raw === [] ? [] : BookSeriesInfo::whereNotNull('hardcover_id')->pluck('hardcover_id')->all();
            $found = $author['ids'] !== [];
            // The library's works are that Hardcover author's, however the two spell the name.
            $series = static::clean($raw, static::unitsUnder(SeriesWorks::matchable($works['units']), $found ? $author['name'] : null), $linked);
            $stored = static::storeUnlessRelinked($row, $link, [
                'hardcover_ids' => $found ? $author['ids'] : null,
                'hardcover_name' => $found ? $author['name'] : null,
                'hardcover_slug' => $found ? $author['slug'] : null,
                'uncertain' => $found && !$author['evidence'],
                'series' => $series,
                'checked_at' => now(),
            ]);
            if (!$stored) {
                return null;
            }
        } catch (\Throwable $e) {
            Log::warning("Author catalogue for \"{$row->name}\" failed: " . $e->getMessage());

            return null;
        }

        return $series !== [];
    }

    /**
     * The owner's say on who the author is, as stored: when they said so and
     * which records; null without one.
     *
     * @return ?array{at: string, ids: list<int>}
     */
    private static function linkOf(BookAuthorCatalogue $row): ?array
    {
        return $row->linked_by_owner_at === null ? null : [
            'at' => $row->linked_by_owner_at->toDateTimeString(),
            'ids' => array_map('intval', (array) $row->hardcover_ids),
        ];
    }

    /**
     * Save $values, unless the owner's link is no longer $link (linkOf()) or
     * the row is gone: compared and saved with the row locked, so nothing
     * the owner does falls in between. False: nothing saved.
     */
    private static function storeUnlessRelinked(BookAuthorCatalogue $row, ?array $link, array $values): bool
    {
        return DB::transaction(function () use ($row, $link, $values) {
            $now = BookAuthorCatalogue::query()->lockForUpdate()->find($row->id);
            if ($now === null || static::linkOf($now) !== $link) {
                return false;
            }
            $now->forceFill($values)->save();
            $row->setRawAttributes($now->getAttributes(), true);

            return true;
        });
    }

    /**
     * The author's records on Hardcover (pick()); null when it could not be
     * asked.
     *
     * @return ?array{ids: list<int>, name: string, slug: ?string, evidence: bool}
     */
    private function find(string $name, array $works): ?array
    {
        $hits = $this->hardcover->searchAuthors($name, self::HITS, self::NO_CACHE);
        if ($hits === null) {
            return null;
        }

        return static::pick($hits, $name, [
            'series' => $works['series'],
            'titles' => array_merge([], ...array_column($works['units'], 'titles')),
        ]);
    }

    /**
     * Every series of those author records, page by page (MAX_PAGES at
     * most); null when any page could not be read: half a list is not stored.
     *
     * @param  list<int>  $ids
     * @return ?list<array>
     */
    private function fetchSeries(array $ids): ?array
    {
        $series = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->hardcover->query(self::QUERY_SERIES, ['ids' => $ids, 'limit' => self::PAGE, 'offset' => $page * self::PAGE], self::NO_CACHE);
            $rows = $data['series'] ?? null;
            if (!is_array($rows)) {
                return null;
            }
            array_push($series, ...array_values(array_filter($rows, 'is_array')));
            if (count($rows) < self::PAGE) {
                break;
            }
        }

        return $series;
    }

    // ------------------------------------------------------------------
    // the author's two names: the library's and Hardcover's
    // ------------------------------------------------------------------

    /**
     * An author's works of the library, as the works of their Hardcover
     * record too. Hardcover may spell the person another way ("Cixin Liu"
     * for the library's "Liu Cixin") or know them under another name
     * altogether (a pen name the owner linked), and a book is only taken
     * for one of the library's when the authors agree: without this every
     * held book of such an author reads as missing. The row says who the
     * Hardcover author is, so each work that names an author names that
     * one too. A book by somebody else (the fourth of "Remembrance of
     * Earth's Past" is Baoshu's) still agrees with none of them. Pure.
     *
     * @param  list<array>  $units  SeriesWorks::units(), or matchable()
     */
    public static function unitsUnder(array $units, ?string $hardcoverName): array
    {
        $name = trim((string) $hardcoverName);
        if ($name === '') {
            return $units;
        }

        return array_map(function (array $unit) use ($name) {
            $authors = array_values(array_map('strval', (array) ($unit['authors'] ?? [])));
            if ($authors !== [] && !in_array($name, $authors, true)) {
                $unit['authors'] = [...$authors, $name];
            }

            return $unit;
        }, $units);
    }

    /** Whether one of a Hardcover book's authors is the author's Hardcover record (by its name: the stored books carry no ids). Pure. */
    public static function isUnder(array $entryAuthors, ?string $hardcoverName): bool
    {
        $name = trim((string) $hardcoverName);
        if ($name === '' || AuthorNames::people($name) === []) {
            return false;
        }
        foreach ($entryAuthors as $author) {
            if (AuthorNames::people((string) $author) !== [] && AuthorNames::compatible($name, (string) $author)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The other name of each author Hardcover knows under another one than
     * the library: [listing key of either name => the other name]. What a
     * book asked for under Hardcover's spelling is checked against the
     * library with (App\Services\Requests\Requests). One query.
     *
     * @return array<string, list<string>>
     */
    public static function otherNames(): array
    {
        $names = [];
        $rows = BookAuthorCatalogue::whereNotNull('hardcover_name')->whereNotNull('hardcover_ids')->get(['key', 'name', 'hardcover_name']);
        foreach ($rows as $row) {
            $theirs = BookAuthorCatalogue::keyOf((string) $row->hardcover_name);
            if ($theirs === '' || $theirs === (string) $row->key) {
                continue;
            }
            $names[(string) $row->key][] = (string) $row->hardcover_name;
            $names[$theirs][] = (string) $row->name;
        }

        return $names;
    }

    // ------------------------------------------------------------------
    // clean: Hardcover's series as a list worth showing
    // ------------------------------------------------------------------

    /**
     * An author's series from Hardcover's raw ones: without the nameless
     * and empty ones, those that are only editions (isEditionSeries()) and
     * the second copies of a list (withoutDuplicates()), each with its
     * readers and whether hardly anyone reads it (withMinor()), in order
     * (ordered()). Pure.
     *
     * @param  list<array>  $series  Hardcover's, all pages
     * @param  list<array{titles: list<string>, authors: list<string>, series_index: ?float}>  $units  the author's works in the library
     * @param  list<int>  $linkedIds  the Hardcover series the library's own series rows hold
     * @return list<array{hardcover_id: int, name: string, slug: ?string, author: ?string, description: ?string,
     *     books_count: ?int, completed: ?bool, readers: int, minor: bool, entries: list<array>}>
     */
    public static function clean(array $series, array $units, array $linkedIds = []): array
    {
        $kept = [];
        foreach ($series as $one) {
            if (!static::isNamed($one)) {
                continue;
            }
            $values = SeriesCatalogue::seriesValues($one, $units);
            if ($values['entries'] === [] || static::isEditionSeries($one, $values['entries'], $units)) {
                continue;
            }
            $kept[] = [
                'raw' => $one,
                'series' => [
                    'hardcover_id' => $values['hardcover_id'],
                    'name' => static::squash((string) $one['name']),
                    'slug' => $values['hardcover_slug'],
                    'author' => $values['author'],
                    'description' => $values['description'],
                    'books_count' => $values['books_count'],
                    'completed' => $values['completed'],
                    'readers' => static::readers($one),
                    'minor' => false,
                    'entries' => static::entries($one, $values['entries']),
                ],
            ];
        }

        return static::ordered(static::withMinor(static::withoutDuplicates($kept, $linkedIds)));
    }

    /**
     * A series' entries as they are stored: the title tidied (tidy()), and
     * `compilation` true on a box set (absent otherwise), which the page
     * lists only when the library has it (AuthorPage): what Hardcover
     * marks as one, and what calls itself one ("Star Force: Origin Series
     * Box Set" is not marked).
     */
    private static function entries(array $one, array $entries): array
    {
        $sets = [];
        foreach (static::books($one) as $book) {
            if (!empty($book['compilation'])) {
                $sets[(int) $book['id']] = true;
            }
        }

        $isSet = fn(array $entry) => isset($sets[(int) ($entry['hardcover_book_id'] ?? 0)])
            || preg_match('/\b(?:box(?:ed)?[ -]?set|omnibus)\b/iu', (string) $entry['title']) === 1;

        return array_map(fn(array $entry) => array_replace($entry, ['title' => static::tidy((string) $entry['title'])])
            + ($isSet($entry) ? ['compilation' => true] : []), $entries);
    }

    /**
     * A title without what Hardcover's records leave hanging: "Star Force:
     * Earth Evacuation:" and "Star Force: Uriti Tamer: (SF53)" are "Star
     * Force: Earth Evacuation" and "Star Force: Uriti Tamer (SF53)".
     */
    public static function tidy(string $title): string
    {
        $tidy = rtrim(static::squash((string) preg_replace('/\s*:\s*(?=[\(\[])/u', ' ', $title)), ' :');

        return $tidy !== '' ? $tidy : static::squash($title);
    }

    /** Whether a series has an id and a name. */
    private static function isNamed(array $one): bool
    {
        return is_numeric($one['id'] ?? null) && (int) $one['id'] > 0 && static::squash((string) ($one['name'] ?? '')) !== '';
    }

    /** @return list<array> the books of a series' rows */
    private static function books(array $one): array
    {
        $books = array_map(fn($item) => is_array($item) ? ($item['book'] ?? null) : null, (array) ($one['book_series'] ?? []));

        return array_values(array_filter($books, fn($book) => is_array($book) && is_numeric($book['id'] ?? null)));
    }

    /**
     * Whether a series is only another edition of one listed elsewhere: all
     * of its books are duplicates or editions (canonical_id) or
     * translations. Not when the library has one of its entries.
     */
    private static function isEditionSeries(array $one, array $entries, array $units): bool
    {
        foreach (static::books($one) as $book) {
            if (static::canonicalId($book) === null && !SeriesCatalogue::isTranslation($book)) {
                return false;
            }
        }
        foreach ($entries as $entry) {
            foreach ($units as $unit) {
                if (SeriesWorks::sameWork([$entry['title']], $entry['authors'], $unit)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** The real book a duplicate or an edition stands for; null for a book of its own. */
    private static function canonicalId(array $book): ?int
    {
        $id = $book['canonical_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * One of each group of series that are the same list (isSameList()): the
     * one the library's own series is linked to, else the one with more
     * entries, else more readers, else the lower id. Taken in that order,
     * each compared with those already kept, so a series only goes for one
     * it is itself the same as.
     *
     * A series of a kept one's name that shares nothing with it is another
     * record of that series (Hardcover has "Liu Cixin Graphic Novels" twice,
     * of six books and of one): its books join the kept one's (merged()),
     * so the page has one card of the name.
     *
     * @param  list<array{raw: array, series: array}>  $rows
     * @return list<array>  the kept series
     */
    private static function withoutDuplicates(array $rows, array $linkedIds): array
    {
        $linked = array_fill_keys(array_map('intval', $linkedIds), true);
        $rank = fn(array $s) => [isset($linked[$s['hardcover_id']]) ? 1 : 0, count($s['entries']), $s['readers'], -$s['hardcover_id']];
        usort($rows, fn(array $a, array $b) => $rank($b['series']) <=> $rank($a['series']));

        $kept = [];
        foreach ($rows as $row) {
            $print = static::contents($row['raw'], $row['series']);
            foreach ($kept as $other) {
                if (static::isSameList($print, $other['print'])) {
                    continue 2;
                }
            }
            foreach ($kept as $i => $other) {
                if ($print['key'] !== '' && $print['key'] === $other['print']['key']) {
                    $kept[$i] = [
                        'print' => ['key' => $print['key'], 'works' => $other['print']['works'] + $print['works'], 'titles' => $other['print']['titles'] + $print['titles']],
                        'series' => static::merged($other['series'], $row['series']),
                    ];

                    continue 2;
                }
            }
            $kept[] = ['print' => $print, 'series' => $row['series']];
        }

        return array_column($kept, 'series');
    }

    /**
     * A series with another record of it folded in: its own name, address
     * and description, the other's books after its own at each place (the
     * two number their books apart, so a place can hold one of each), the
     * books of both counted and the readers of the more read one.
     */
    private static function merged(array $series, array $other): array
    {
        $entries = [...$series['entries'], ...$other['entries']];
        $order = array_keys($entries);
        $place = fn(int $i) => is_numeric($entries[$i]['position'] ?? null) ? (float) $entries[$i]['position'] : INF;
        usort($order, fn(int $a, int $b) => [$place($a), $a] <=> [$place($b), $b]);
        $count = fn(array $s) => $s['books_count'] ?? count($s['entries']);

        return array_replace($series, [
            'description' => $series['description'] ?? $other['description'],
            'books_count' => $count($series) + $count($other),
            'completed' => $series['completed'] ?? $other['completed'],
            'readers' => max($series['readers'], $other['readers']),
            'entries' => array_map(fn(int $i) => $entries[$i], $order),
        ]);
    }

    /**
     * What isSameList() compares: the name's key, the works' ids and the
     * entries' titles, the last two as sets.
     *
     * @return array{key: string, works: array<int, true>, titles: array<string, true>}
     */
    private static function contents(array $one, array $series): array
    {
        return [
            'key' => BookSeriesInfo::keyOf($series['name']),
            'works' => array_fill_keys(array_map(fn(array $book) => static::canonicalId($book) ?? (int) $book['id'], static::books($one)), true),
            'titles' => array_fill_keys(static::keys([SeriesPage::class, 'titleWords'], array_column($series['entries'], 'title')), true),
        ];
    }

    /**
     * Whether two series are the same list: nearly the same works or titles
     * (SAME_LIST), or the same name with a work or title in common. A big
     * series that contains a small one is not the same list.
     */
    private static function isSameList(array $a, array $b): bool
    {
        if (static::jaccard($a['works'], $b['works']) >= self::SAME_LIST || static::jaccard($a['titles'], $b['titles']) >= self::SAME_LIST) {
            return true;
        }

        return $a['key'] === $b['key']
            && (array_intersect_key($a['works'], $b['works']) !== [] || array_intersect_key($a['titles'], $b['titles']) !== []);
    }

    /** How much two sets (by key) overlap: shared over all, 0 to 1 (0 for two empty ones). */
    private static function jaccard(array $a, array $b): float
    {
        $all = count($a + $b);

        return $all === 0 ? 0.0 : count(array_intersect_key($a, $b)) / $all;
    }

    /** The readers of a series: those of its most read book. */
    private static function readers(array $one): int
    {
        return max([0, ...array_map(fn(array $book) => (int) ($book['users_count'] ?? 0), static::books($one))]);
    }

    /**
     * Mark the series hardly anyone reads (`minor`): the author's most read
     * one has more than HARDLY_READ times its readers.
     */
    private static function withMinor(array $series): array
    {
        $most = max([0, ...array_column($series, 'readers')]);

        return array_map(fn(array $s) => array_replace($s, ['minor' => $s['readers'] * self::HARDLY_READ < $most]), $series);
    }

    /** The minor ones last, then the most readers first, then by name. */
    private static function ordered(array $series): array
    {
        usort($series, fn(array $a, array $b) => ($a['minor'] <=> $b['minor'])
            ?: ($b['readers'] <=> $a['readers'])
            ?: strnatcasecmp($a['name'], $b['name'])
            ?: ($a['hardcover_id'] <=> $b['hardcover_id']));

        return $series;
    }

    // ------------------------------------------------------------------
    // The owner's correction
    // ------------------------------------------------------------------

    /**
     * Link an author to the Hardcover author the owner names: the address
     * of its page (what follows the slug is ignored) or its slug. True:
     * linked, and due a check (the caller queues it); false: not such an
     * address (nothing asked), or no author there; null: Hardcover could
     * not be asked.
     */
    public function linkBySlug(BookAuthorCatalogue $row, string $address): ?bool
    {
        $slug = static::slugOf($address);
        if ($slug === null) {
            return false;
        }
        $authors = $this->hardcover->query(self::QUERY_BY_SLUG, ['slug' => $slug], self::NO_CACHE)['authors'] ?? null;
        if (!is_array($authors)) {
            return null;
        }
        $author = collect($authors)->first(fn($a) => is_array($a) && is_numeric($a['id'] ?? null) && (int) $a['id'] > 0);
        if ($author === null) {
            return false;
        }
        // As it is now: a look-up may have stored its own pick while Hardcover was asked, and what is saved is what differs.
        $row->refresh();
        $row->forceFill([
            'hardcover_ids' => [(int) $author['id']],
            'hardcover_name' => static::squash((string) ($author['name'] ?? '')) ?: null,
            'hardcover_slug' => mb_substr((string) ($author['slug'] ?? $slug), 0, 255),
            'linked_by_owner_at' => now(),
            'uncertain' => false,
            'checked_at' => null,
            'tried_at' => null,
        ])->save();

        return true;
    }

    /**
     * The owner says the author picked is the right one: theirs from now on,
     * as if linked, with the list as it is (Hardcover is not asked). False,
     * and nothing changed, when no author was picked.
     */
    public function confirm(BookAuthorCatalogue $row): bool
    {
        if (!$row->isKnown()) {
            return false;
        }
        $row->forceFill(['linked_by_owner_at' => now(), 'uncertain' => false])->save();

        return true;
    }

    /** Back to the search's own pick: nothing known until the next check. */
    public function unlink(BookAuthorCatalogue $row): void
    {
        $row->forceFill([
            'linked_by_owner_at' => null, 'hardcover_ids' => null, 'hardcover_name' => null, 'hardcover_slug' => null,
            'uncertain' => false, 'series' => null, 'checked_at' => null, 'tried_at' => null,
        ])->save();
    }

    /** The slug of an author page's address, or a bare slug, lower case; null for anything else. Pure. */
    private static function slugOf(string $address): ?string
    {
        $address = strtolower(trim($address));
        if (str_starts_with($address, BookAuthorCatalogue::HARDCOVER_AUTHOR_URL)) {
            $address = preg_split('~[/?#]~', substr($address, strlen(BookAuthorCatalogue::HARDCOVER_AUTHOR_URL)))[0];
        }

        return preg_match('/^[a-z0-9-]+$/D', $address) === 1 ? $address : null;
    }

    // ------------------------------------------------------------------
    // Queueing one author
    // ------------------------------------------------------------------

    /**
     * Queue the first look-up of an author never checked (no row yet, or
     * checked_at null) and not hidden by the owner: never in a page's
     * request. Once per author an hour, whatever the number of readers, and
     * FIRST_LOOKUPS_AN_HOUR over all authors (each hour of the clock). False
     * when nothing was queued.
     */
    public static function queueFirstLookup(string $name): bool
    {
        try {
            $row = static::enabled() ? BookAuthorCatalogue::forAuthor($name) : null;
            // Checked already, or hidden by the owner (the nightly run leaves those alone too).
            if (!static::enabled() || $row?->checked_at !== null || $row?->hidden_by_owner_at !== null) {
                return false;
            }
            // The hour is in the key: a counter that outlived its hour could not hold up the next one.
            $counter = 'author_catalogue_first_lookups:' . now()->format('YmdH');
            Cache::add($counter, 0, 3600);
            $queued = Cache::increment($counter) <= self::FIRST_LOOKUPS_AN_HOUR && static::queueRefresh($name, 3600, 'first');
            if (!$queued) {
                Cache::decrement($counter);   // it took no place
            }

            return $queued;
        } catch (\Throwable $e) {
            Log::warning("Queueing the author catalogue of \"{$name}\" failed: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Queue `books:author-catalogue --author=<name>` (the owner's refresh,
     * a first look-up: $why). False when the same author was queued for the
     * same reason in the last $seconds.
     */
    public static function queueRefresh(string $name, int $seconds = 60, string $why = 'owner'): bool
    {
        $key = AuthorNames::listingKey($name);
        if ($key === '') {
            return false;
        }
        try {
            // The first look-up's and the owner's are held apart: the owner's click is never "already queued" by a visit.
            if (!Cache::add("author_catalogue_queued:{$why}:" . sha1($key), true, $seconds)) {
                return false;
            }
            Bus::dispatch((new RunNovelCommand('books:author-catalogue', ['--author' => $name], uniqid('cmd_', true)))->onQueue('commands'));
        } catch (\Throwable $e) {
            // Nothing fails over it: the nightly run asks anyway.
            Log::warning("Queueing the author catalogue of \"{$name}\" failed: " . $e->getMessage());

            return false;
        }

        return true;
    }

    /** A name with its whitespace collapsed ("Michael  Chatfield"), cut to the column. */
    private static function squash(string $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), 0, 255);
    }
}
