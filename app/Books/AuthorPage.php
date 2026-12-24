<?php

namespace App\Books;

use App\BookAuthorCatalogue;
use App\BookSeriesInfo;
use App\Novel;
use App\Services\Discover;
use App\Services\Requests\OwnerAdd;
use Illuminate\Database\Eloquent\Collection;

/**
 * One author's page (/series/authors?author=, and
 * GET /api/v1/authors/catalogue): the library's series of theirs, and the
 * series Hardcover lists for them that the library lacks
 * (BookAuthorCatalogue, kept by AuthorCatalogue), each book of those marked
 * in the library or not. Built here once, so the two cannot drift.
 *
 * A Hardcover series that is one of the library's has no card of its own:
 * the library's card stands for it. It is that library series, first hit
 * wins:
 *   1. whose row was linked to it (BookSeriesInfo::hardcover_id);
 *   2. of the same name (BookSeriesInfo::keyOf());
 *   3. that most of its books are in, when the library has every book it
 *      lists: such a card would say nothing new. A series with a book the
 *      library lacks keeps its card ("24 of 56"), for only the first two
 *      rules give the library's own series page that list: its missing
 *      books would show nowhere else. The library's series is told the
 *      Hardcover name only when the two are much the same: the books they
 *      share are at least half of each ("Wayward Trilogy" is no name for
 *      the twenty-five books of "Star Force Universe"), and no other
 *      Hardcover series shares it so.
 *
 * A Hardcover book is one of the library's by CatalogueMatch (its title,
 * strictly), over the author's works (AuthorWorks), in any series or none.
 * A box set (`compilation`) and a book without a place in the series are
 * listed only when the library has them: a set's books are listed one by
 * one, and neither is asked for unseen.
 * Hardcover keeps one real series as several records (Aer-ki Jyr's hundred
 * Origin novellas are three series, each with a part of them, box sets
 * among them): each links to the library's series by the rules above, so
 * only what the library lacks a good part of keeps a card.
 *
 * A fixed number of statements, whatever the number of series and books:
 * the works and the series lines (AuthorWorks, SeriesIndex), the author's
 * row, the series' rows, the series' books and the covers', and the
 * open requests (the owner only).
 */
final class AuthorPage
{
    /**
     * @param  string  $key  AuthorNames::listingKey()
     * @param  bool  $forOwner  fill the entries' `wanted`
     * @return ?array{
     *     key: string, name: string,
     *     catalogue: array{state: 'off'|'looking'|'none'|'hidden'|'found', name: ?string, url: ?string, checked_at: ?\Illuminate\Support\Carbon, linked_by_owner: bool},
     *     library: list<array>, more: list<array>, minor: list<array>
     * }
     *   null when the library has no work of theirs.
     *   library: SeriesIndex's line (key, name, held, listed, known, works, theirs) and in_library true,
     *   description, completed, novel (?Novel, for the cover), hardcover_name (?string, when it differs);
     *   more / minor: in_library false, hardcover_id, name, url, description, books_count, completed, years
     *   (?[from, to]), cover_url, held, missing, to_add (the missing ones with no open request, as far as
     *   $forOwner tells), entries: the stored ones and in_library, novel_id,
     *   request_query, wanted (null: no open request; true: wanted; false: an upload waiting for review)
     */
    public static function build(string $key, bool $forOwner = false): ?array
    {
        $author = AuthorWorks::index()[$key] ?? null;
        if ($author === null) {
            return null;
        }
        $name = (string) $author['name'];
        $row = BookAuthorCatalogue::forAuthor($name);
        $catalogue = static::catalogue($row);

        $library = static::libraryCards($key);
        $more = $minor = [];
        if ($catalogue['state'] === 'found') {
            $listed = $row->seriesList();
            $titles = array_merge([], ...array_map(fn(array $s) => array_column($s['entries'], 'title'), $listed));
            $match = new CatalogueMatch($author['units'], [...$author['series'], ...array_column($listed, 'name')], $titles);
            $wanted = $forOwner ? OwnerAdd::openTitles() : [];
            $cards = [];
            foreach ($listed as $series) {
                $units = $match->findAll($series['entries']);
                // A box set the library lacks is not listed (its books are, one by one), nor is a book without a place.
                $listed = array_filter($series['entries'], fn(array $entry, int $i) => $units[$i] !== null
                    || (empty($entry['compilation']) && ($entry['position'] ?? null) !== null), ARRAY_FILTER_USE_BOTH);
                if ($listed === []) {
                    continue;
                }
                $units = array_values(array_intersect_key($units, $listed));
                $series['entries'] = array_values($listed);
                $cards[] = [
                    'units' => $units,
                    'minor' => (bool) ($series['minor'] ?? false),
                    'card' => static::catalogueCard($series, $units, $wanted, $name),
                ];
            }
            $library = static::link($library, $cards);
            foreach ($cards as $c) {
                if ($c['linked']) {
                    continue;
                }
                if ($c['minor']) {
                    $minor[] = $c['card'];
                } else {
                    $more[] = $c['card'];
                }
            }
        }

        return [
            'key' => $key,
            'name' => $name,
            'catalogue' => $catalogue,
            'library' => array_map(fn(array $card) => array_diff_key($card, ['hardcover_id' => true]), $library),
            'more' => $more,
            'minor' => $minor,
        ];
    }

    /**
     * The keys of the authors a field names that the library has works of,
     * in the field's order; when it has none, those of the series list's
     * authors who could be them (SeriesIndex::authorsMatching(): another
     * spelling). [] when nobody.
     *
     * @return list<string>
     */
    public static function keysFor(string $field): array
    {
        $index = AuthorWorks::index();
        $keys = array_map([AuthorNames::class, 'listingKey'], AuthorNames::listed($field));
        $found = array_values(array_filter($keys, fn(string $key) => isset($index[$key])));
        if ($found !== [] || $keys === []) {
            return $found;
        }
        $matching = array_map(fn(array $a) => (string) $a['key'], SeriesIndex::authorsMatching(SeriesIndex::byAuthor()['authors'], $field));

        return array_values(array_filter($matching, fn(string $key) => isset($index[$key])));
    }

    /** The card of a Hardcover series the library lacks, or null when the page has none. Pure. */
    public static function card(array $page, int $hardcoverId): ?array
    {
        foreach ([...$page['more'], ...$page['minor']] as $card) {
            if ($card['hardcover_id'] === $hardcoverId) {
                return $card;
            }
        }

        return null;
    }

    /**
     * What "Add all" adds of a card built for the owner: its books the
     * library lacks that have no open request, in the series' order. Pure.
     *
     * @return list<array{title: string, author: string, cover_url: ?string}>
     */
    public static function toAdd(array $card, string $authorName): array
    {
        $books = [];
        foreach ($card['entries'] as $entry) {
            if (!$entry['in_library'] && $entry['wanted'] === null) {
                $books[] = [
                    'title' => $entry['title'],
                    'author' => $entry['authors'][0] ?? $authorName,
                    'cover_url' => $entry['cover_url'],
                ];
            }
        }

        return $books;
    }

    /** What the page says of the author's row. */
    private static function catalogue(?BookAuthorCatalogue $row): array
    {
        $state = match (true) {
            !AuthorCatalogue::enabled() => 'off',
            $row?->hidden_by_owner_at !== null => 'hidden',
            $row === null || $row->checked_at === null => 'looking',
            $row->seriesList() === [] => 'none',
            default => 'found',
        };

        return [
            'state' => $state,
            'name' => $row?->hardcover_name,
            'url' => $row?->hardcoverUrl(),
            'checked_at' => $row?->checked_at,
            'linked_by_owner' => $row?->linked_by_owner_at !== null,
        ];
    }

    /** The library's series of the author, with hardcover_id (their row's) for link(). */
    private static function libraryCards(string $key): array
    {
        $lines = [];
        foreach (SeriesIndex::byAuthor()['authors'] as $author) {
            if ((string) $author['key'] === $key) {
                $lines = $author['series'];
                break;
            }
        }
        if ($lines === []) {
            return [];
        }
        $keys = array_column($lines, 'key');
        $infos = BookSeriesInfo::whereIn('key', $keys)->get(['id', 'key', 'description', 'completed', 'hardcover_id'])->keyBy('key');
        $novels = static::firstBooks($keys);

        return array_map(function (array $line) use ($infos, $novels) {
            $info = $infos->get($line['key']);

            return $line + [
                'in_library' => true,
                'description' => $info?->description ?: null,
                'completed' => $info?->completed,
                'novel' => $novels[$line['key']] ?? null,
                'hardcover_name' => null,
                'hardcover_id' => $info?->hardcover_id,
            ];
        }, $lines);
    }

    /**
     * Each series' first book by its number (one without a number only when
     * none has one), with its cover loaded, for the cover alone: only the
     * columns read here are on it. Two statements, whatever the number of
     * series. The grid of "Series by author" uses it too.
     *
     * @param  list<string>  $keys
     * @return array<array-key, Novel>  by series key
     */
    public static function firstBooks(array $keys): array
    {
        $wanted = array_flip($keys);
        $first = [];
        $books = Novel::books()->whereNotNull('series')->where('series', '!=', '')->get(['id', 'name', 'author', 'series', 'series_index']);
        foreach ($books as $book) {
            $key = BookSeriesInfo::keyOf($book->series);
            if (!isset($wanted[$key])) {
                continue;
            }
            $held = $first[$key] ?? null;
            $numbered = $book->series_index !== null;
            $heldNumbered = $held !== null && $held->series_index !== null;
            if ($held === null || ($numbered === $heldNumbered ? SeriesCard::compare($book, $held) < 0 : $numbered)) {
                $first[$key] = $book;
            }
        }
        (new Collection(array_values($first)))->load('file');

        return $first;
    }

    /**
     * @param  array  $series  a stored one (BookAuthorCatalogue::seriesList())
     * @param  list<?array>  $units  its entries' library works, in their order
     * @param  array<array-key, bool>  $wanted  OwnerAdd::openTitles()
     */
    private static function catalogueCard(array $series, array $units, array $wanted, string $authorName): array
    {
        $entries = [];
        foreach ($series['entries'] as $i => $entry) {
            $unit = $units[$i];
            $entries[] = array_diff_key($entry, ['compilation' => true]) + [
                'in_library' => $unit !== null,
                'novel_id' => $unit !== null && $unit['novel'] !== null ? (int) $unit['novel']->id : null,
                'request_query' => $unit !== null ? null : trim($entry['title'] . ' ' . ($entry['authors'][0] ?? $authorName)),
                'wanted' => $unit !== null ? null : ($wanted[Discover::normalizeName($entry['title'])] ?? null),
            ];
        }
        $years = array_filter(array_column($entries, 'year'), fn($year) => $year !== null);
        $held = count(array_filter($entries, fn(array $e) => $e['in_library']));
        $slug = trim((string) ($series['slug'] ?? ''));

        return [
            'in_library' => false,
            'hardcover_id' => (int) $series['hardcover_id'],
            'name' => (string) $series['name'],
            'url' => $slug !== '' ? BookSeriesInfo::HARDCOVER_SERIES_URL . rawurlencode($slug) : null,
            'description' => $series['description'] ?? null,
            'books_count' => $series['books_count'] ?? count($entries),
            'completed' => $series['completed'] ?? null,
            'years' => $years === [] ? null : [min($years), max($years)],
            'cover_url' => array_values(array_filter(array_column($entries, 'cover_url')))[0] ?? null,
            'held' => $held,
            'missing' => count($entries) - $held,
            'to_add' => count(array_filter($entries, fn(array $e) => !$e['in_library'] && $e['wanted'] === null)),
            'entries' => $entries,
        ];
    }

    /**
     * Mark each Hardcover card with whether a library series is it (the
     * class comment's rules), and give that series' card the Hardcover name
     * when it differs: that of the link by the first rule; by the third,
     * only a name the class comment's measure allows.
     *
     * @param  list<array>  $library  libraryCards()
     * @param  list<array{units: list<?array>, card: array}>  $cards  each gets `linked`
     * @return list<array>  $library with hardcover_name filled
     */
    private static function link(array $library, array &$cards): array
    {
        $byId = [];
        $byKey = [];
        foreach ($library as $i => $line) {
            if ($line['hardcover_id'] !== null) {
                $byId[(int) $line['hardcover_id']] ??= $i;
            }
            $byKey[$line['key']] = $i;
        }

        $ruleOf = [];
        $byBooks = [];   // per library series: how many cards only shared books link to it
        foreach ($cards as &$c) {
            $card = $c['card'];
            $rule = 1;
            $named = false;
            $i = $byId[$card['hardcover_id']] ?? null;
            if ($i === null) {
                $rule = 2;
                $i = $byKey[BookSeriesInfo::keyOf($card['name'])] ?? null;
            }
            if ($i === null) {
                $rule = 3;
                [$i, $shared] = in_array(null, $c['units'], true) ? [null, 0] : static::sharing($c['units'], $byKey);
                $named = $i !== null && $shared * 2 >= count($c['units']) && $shared * 2 >= (int) $library[$i]['works'];
            }
            $c['linked'] = $i !== null;
            if ($i === null || ($rule === 3 && !$named)) {
                continue;
            }
            if ($rule === 3) {
                $byBooks[$i] = ($byBooks[$i] ?? 0) + 1;
            }
            if ($rule < ($ruleOf[$i] ?? 4)) {
                $ruleOf[$i] = $rule;
                $library[$i]['hardcover_name'] = BookSeriesInfo::keyOf($card['name']) !== $library[$i]['key'] ? $card['name'] : null;
            }
        }
        unset($c);
        foreach ($ruleOf as $i => $rule) {
            if ($rule === 3 && $byBooks[$i] > 1) {
                $library[$i]['hardcover_name'] = null;
            }
        }

        return $library;
    }

    /**
     * Rule 3: the library series most of the entries' works are in (ties:
     * the page's first; null when none is in a series), and how many of
     * that series' works they are. Pure.
     *
     * @param  list<?array>  $units  one per entry
     * @param  array<array-key, int>  $byKey  series key => index on the page
     * @return array{0: ?int, 1: int}
     */
    private static function sharing(array $units, array $byKey): array
    {
        $works = [];   // per series: its works among the entries', each once (two entries can be one book)
        foreach ($units as $unit) {
            $i = $unit !== null ? ($byKey[static::seriesKey($unit)] ?? null) : null;
            if ($i !== null) {
                $works[$i][$unit['novel'] !== null ? 'b' . $unit['novel']->id : 'a' . ($unit['audiobooks'][0]->id ?? '')] = true;
            }
        }
        if ($works === []) {
            return [null, 0];
        }
        $shared = array_map('count', $works);
        ksort($shared);
        $most = max($shared);

        return [array_search($most, $shared, true), $most];
    }

    /** The key of the series a work is in: its book's, else its audiobooks'; '' for none. */
    private static function seriesKey(array $unit): string
    {
        $key = BookSeriesInfo::keyOf($unit['novel']?->series);
        foreach ($unit['audiobooks'] as $a) {
            if ($key !== '') {
                break;
            }
            $key = BookSeriesInfo::keyOf($a->effectiveSeries()['series']);
        }

        return $key;
    }
}
