<?php

namespace App\Books;

use App\BookSeriesInfo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Every BOOK series of the library under its authors: what "Series by
 * author" (/series/authors, SeriesController::authors()) shows. A series is
 * one the library has a work of (SeriesWorks::everySeries()); a row of the
 * table (BookSeriesInfo) without works is not listed.
 *
 * A book with several authors counts for each of them, so a series is
 * listed under every author who wrote or co-wrote one of its books in the
 * library; when only some of the library's books of that series are that
 * author's, the row says how many ("1 by this author"). Someone looks an
 * author up to find everything of theirs, and a heading "Michael Anderle, Ts
 * Paul" beside "Michael Anderle" would hide half of it. Only the library's
 * own works decide the people, never the catalogue's author on the row,
 * whose spelling may differ and would make a second heading with no books.
 * Spellings of one person (AuthorNames::listingKey()) share a heading, named
 * by the spelling most works use.
 *
 * Nothing here merges series: "Star Force" by Aer-Ki Jyr and "Starforce" by
 * B. V. Larson and David Vandyke have different keys, and each sits under its
 * own authors.
 *
 * A series' figures ("3 of 9") are the series page's own, by the same code
 * (SeriesPage::assemble(), libraryLine()). Matching the works to the
 * catalogue's list is slow for a long series, so the figures are stored: one
 * cache entry (CACHE_KEY) for the whole library, each series' with a
 * fingerprint of all they depend on (the row, and the works' titles,
 * authors, numbers and ids). A stored line counts only while its fingerprint
 * is the same, so nothing has to forget it when a book or a row changes; a
 * change to the matching rules themselves needs a new CACHE_KEY.
 *
 * Statements: three for the works, one for the rows without their lists, and
 * one per 500 series whose figures must be worked out (none on a warm page).
 * Reading an audiobook's shown title may add the one of
 * AudiobookLibrary::novelParts(), cached on its own.
 */
final class SeriesIndex
{
    public const CACHE_KEY = 'series_index_lines_v1';

    /** The heading of the series none of whose works names anybody. */
    public const UNKNOWN_AUTHOR = 'Unknown author';

    /** A row's columns but entries and description: the long ones, read only for a line to work out. */
    private const ROW = [
        'id', 'key', 'name', 'author', 'books_count', 'completed', 'source', 'hardcover_id', 'hardcover_slug',
        'checked_at', 'description_edited_at', 'entries_edited_at', 'created_at', 'updated_at',
    ];

    /**
     * Every series, by name.
     *
     * @return list<array{key: string, name: string, held: int, listed: int, known: bool, works: int,
     *                    people: array<string, array{name: string, works: int, spellings: array<string, int>}>}>
     *   held / listed: the page's "3 of 9 in your library"; known: the 9 means something (a catalogue or
     *   owner's list, or gaps in the numbers); works: SeriesWorks::units(); people: by
     *   AuthorNames::listingKey(), each with how many of the works they are on, and each spelling with how
     *   many use it
     */
    public static function series(): array
    {
        $library = SeriesWorks::everySeries();
        $infos = BookSeriesInfo::query()->select(self::ROW)->selectRaw('LENGTH(entries) as entries_length')->get()->keyBy('key');

        $rows = [];
        $prints = [];
        $listed = [];   // author field => its people: most books of a series have the same
        foreach ($library as $key => $works) {
            $info = $infos->get($key);
            $units = SeriesWorks::units($works['books'], $works['audiobooks']);
            $prints[$key] = static::fingerprint($info, $units);
            $rows[$key] = [
                'key' => (string) $key,
                'name' => (string) ($info?->name ?? SeriesPage::fallbackName($works)),
                'works' => count($units),
                'people' => static::people($units, $listed),
            ];
        }
        $lines = static::lines($library, $infos->all(), $prints);

        $series = [];
        foreach ($rows as $key => $row) {
            $series[] = [
                'key' => $row['key'],
                'name' => $row['name'],
                'held' => $lines[$key]['held'],
                'listed' => $lines[$key]['listed'],
                'known' => $lines[$key]['known'],
                'works' => $row['works'],
                'people' => $row['people'],
            ];
        }

        return static::byName($series);
    }

    /**
     * The authors by name (as written, first name first), each with their
     * series; "Unknown author" last.
     *
     * @return array{series: int, authors: list<array{key: string, name: string, initial: string, anchor: string,
     *     series: list<array{key: string, name: string, held: int, listed: int, known: bool, works: int, theirs: int}>}>}
     *   series: how many the library has, each once; theirs: how many of the series' works the author is on
     */
    public static function byAuthor(): array
    {
        $all = static::series();
        $spellings = [];
        $seriesOf = [];
        $nobodys = [];
        foreach ($all as $series) {
            $people = $series['people'];
            unset($series['people']);
            if ($people === []) {
                $nobodys[] = $series + ['theirs' => $series['works']];
            }
            foreach ($people as $key => $person) {
                $seriesOf[$key][] = $series + ['theirs' => $person['works']];
                foreach ($person['spellings'] as $spelling => $n) {
                    $spellings[$key][$spelling] = ($spellings[$key][$spelling] ?? 0) + $n;
                }
            }
        }

        $authors = [];
        foreach ($seriesOf as $key => $series) {
            $name = static::mostUsed($spellings[$key]);
            $initial = strtoupper(substr(Str::ascii($name), 0, 1));
            $authors[] = [
                'key' => (string) $key,
                'name' => $name,
                'initial' => preg_match('/^[A-Z]$/', $initial) ? $initial : '#',
                'anchor' => 'author-' . str_replace(' ', '-', (string) $key),
                'series' => $series,
            ];
        }
        $authors = static::byName($authors);
        if ($nobodys !== []) {
            // Its anchor is nobody's: AuthorNames::listed() never gives a person named "Unknown".
            $authors[] = ['key' => '', 'name' => self::UNKNOWN_AUTHOR, 'initial' => '#', 'anchor' => 'author-unknown', 'series' => $nobodys];
        }

        return ['series' => count($all), 'authors' => $authors];
    }

    /**
     * The headings of byAuthor()['authors'] an author field leads to: those
     * of the people it names; when none has a heading, those that could be
     * them (AuthorNames::compatible(): the catalogue writes "J.R.R. Tolkien"
     * where the books say "John Ronald Reuel Tolkien"). Never "Unknown
     * author". Pure.
     *
     * @return list<array>  the matching author entries (same shape), in their order
     */
    public static function authorsMatching(array $authors, string $field): array
    {
        $keys = array_map([AuthorNames::class, 'listingKey'], AuthorNames::listed($field));
        if ($keys === []) {
            return [];
        }
        $named = array_filter($authors, fn(array $a) => in_array($a['key'], $keys, true));
        if ($named === []) {
            $named = array_filter($authors, fn(array $a) => $a['key'] !== '' && AuthorNames::compatible($field, $a['name']));
        }

        return array_values($named);
    }

    /** The columns rows() sorts by. */
    public const SORTS = ['author', 'series', 'held', 'total'];

    /**
     * byAuthor()['authors'] as the page's table shows them: a row per author
     * and series. Ties, in either direction, are by author, then series, both
     * in the page's own order. Last whatever the direction: "Unknown author"
     * when sorted by author, and the series whose total is not known when
     * sorted by total. Pure.
     *
     * @param  list<array>  $authors
     * @param  string  $sort  one of SORTS
     * @param  string  $dir  asc or desc
     * @return list<array{author: array{key: string, name: string, anchor: string}, series: array}>
     *   series: as in byAuthor()
     */
    public static function rows(array $authors, string $sort, string $dir): array
    {
        $rows = [];
        foreach (array_values($authors) as $a => $author) {
            foreach (array_values($author['series']) as $s => $series) {
                $rows[] = [
                    'at' => [$a, $s],
                    'folded' => $sort === 'series' ? static::natural($series['name']) : '',
                    'author' => ['key' => $author['key'], 'name' => $author['name'], 'anchor' => $author['anchor']],
                    'series' => $series,
                ];
            }
        }

        $last = fn(array $row) => match ($sort) {
            'author' => $row['author']['key'] === '',
            'total' => !$row['series']['known'],
            default => false,
        };
        $compare = fn(array $x, array $y) => match ($sort) {
            'series' => strnatcasecmp($x['folded'], $y['folded']),
            'held' => $x['series']['held'] <=> $y['series']['held'],
            // Two unknown totals are equal: what is listed then is only what is held.
            'total' => $x['series']['known'] && $y['series']['known'] ? $x['series']['listed'] <=> $y['series']['listed'] : 0,
            default => $x['at'][0] <=> $y['at'][0],
        };
        $sign = $dir === 'desc' ? -1 : 1;
        usort($rows, fn(array $x, array $y) => ($last($x) <=> $last($y)) ?: $sign * $compare($x, $y) ?: $x['at'] <=> $y['at']);

        return array_map(fn(array $row) => ['author' => $row['author'], 'series' => $row['series']], $rows);
    }

    /**
     * The author a request asks for (?author= of the page and of the API):
     * trimmed; null when it is not a name (not a string, empty, not UTF-8,
     * over 255 characters), which reads as not asked. Pure.
     */
    public static function asked(mixed $author): ?string
    {
        $author = is_string($author) && mb_check_encoding($author, 'UTF-8') ? trim($author) : '';

        return $author !== '' && mb_strlen($author) <= 255 ? $author : null;
    }

    /** Drop the stored lines (they are worked out again at the next call). */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** A name as the page's find box compares it: lower case, accents folded. Pure. */
    public static function fold(string $name): string
    {
        return strtolower(Str::ascii($name));
    }

    /**
     * Each series' figures: the stored ones whose fingerprint still holds,
     * the others worked out and stored (with the series no longer in the
     * library left out).
     *
     * @param  array<string, array>  $library  SeriesWorks::everySeries()
     * @param  array<string, BookSeriesInfo>  $infos  the light rows by key
     * @param  array<string, string>  $prints  each series' fingerprint
     * @return array<string, array{fp: string, held: int, listed: int, known: bool}>
     */
    private static function lines(array $library, array $infos, array $prints): array
    {
        $warned = false;
        $warn = function (\Throwable $e) use (&$warned) {
            // The page never fails over it: the figures are worked out each time until the cache is back.
            if (!$warned) {
                Log::warning('The series index\'s stored figures cannot be used: ' . $e->getMessage());
            }
            $warned = true;
        };

        $stored = [];
        try {
            $stored = Cache::get(self::CACHE_KEY);
            $stored = is_array($stored) ? $stored : [];
        } catch (\Throwable $e) {
            $warn($e);
        }

        $lines = [];
        $stale = [];
        foreach ($prints as $key => $print) {
            if (($stored[$key]['fp'] ?? null) === $print) {
                $lines[$key] = $stored[$key];
            } else {
                $stale[] = $key;
            }
        }

        foreach (array_chunk($stale, 500) as $keys) {
            $ids = array_values(array_filter(array_map(fn($key) => isset($infos[$key]) ? (int) $infos[$key]->id : null, $keys)));
            $full = $ids === [] ? collect() : BookSeriesInfo::whereIn('id', $ids)->get()->keyBy('id');
            foreach ($keys as $key) {
                $info = isset($infos[$key]) ? $full->get((int) $infos[$key]->id) : null;
                $lines[$key] = ['fp' => $prints[$key]] + static::line((string) $key, $library[$key], $info);
            }
        }

        if ($stale !== [] || array_diff_key($stored, $lines) !== []) {
            try {
                Cache::forever(self::CACHE_KEY, $lines);
            } catch (\Throwable $e) {
                $warn($e);
            }
        }

        return $lines;
    }

    /**
     * One series' figures, as its page works them out.
     *
     * @return array{held: int, listed: int, known: bool}
     */
    private static function line(string $key, array $works, ?BookSeriesInfo $info): array
    {
        $page = SeriesPage::assemble($key, $works, $info, true);
        $line = SeriesPage::libraryLine(SeriesPage::collapsed($page['entries']), $page['gaps']);

        return $line + ['known' => !empty($page['info']?->entries) || $line['listed'] > $line['held']];
    }

    /** All line() depends on, short. The list itself is told by its length and the row's updated_at. Pure. */
    private static function fingerprint(?BookSeriesInfo $info, array $units): string
    {
        return md5((string) json_encode([
            $info === null ? null : [
                (int) $info->id, $info->updated_at?->getTimestamp(),
                $info->entries_length === null ? null : (int) $info->entries_length,
                $info->books_count, $info->hardcover_id, $info->source, $info->author,
                $info->entries_edited_at?->getTimestamp(), $info->name,
            ],
            SeriesWorks::matchable($units),
            array_map(fn(array $u) => [$u['novel'] !== null ? (int) $u['novel']->id : null, array_map(fn($a) => (int) $a->id, $u['audiobooks'])], $units),
        ], JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The people the works name.
     *
     * @param  list<array{authors: list<string>}>  $units
     * @param  array<string, array<string, string>>  $listed  author field => key => name, kept between series
     * @return array<string, array{name: string, works: int, spellings: array<string, int>}>
     */
    private static function people(array $units, array &$listed): array
    {
        $works = [];
        $spellings = [];
        foreach ($units as $unit) {
            $here = [];
            foreach ($unit['authors'] as $field) {
                if (!isset($listed[$field])) {
                    $listed[$field] = [];
                    foreach (AuthorNames::listed($field) as $person) {
                        $listed[$field][AuthorNames::listingKey($person)] = $person;
                    }
                }
                foreach ($listed[$field] as $key => $person) {
                    $here[$key][$person] = true;
                }
            }
            foreach ($here as $key => $names) {
                $works[$key] = ($works[$key] ?? 0) + 1;
                foreach (array_keys($names) as $name) {
                    $spellings[$key][$name] = ($spellings[$key][$name] ?? 0) + 1;
                }
            }
        }
        $people = [];
        foreach ($works as $key => $n) {
            $people[$key] = ['name' => static::mostUsed($spellings[$key]), 'works' => $n, 'spellings' => $spellings[$key]];
        }

        return $people;
    }

    /** The spelling most works use (ties: the first in natural order, so it never flips). */
    private static function mostUsed(array $spellings): string
    {
        uksort($spellings, fn($a, $b) => ($spellings[$b] <=> $spellings[$a]) ?: strnatcmp((string) $a, (string) $b));

        return (string) array_key_first($spellings);
    }

    /** A name as strnatcasecmp() is to compare it, accents aside. */
    private static function natural(string $name): string
    {
        // PHP's natural order skips spaces, which would put "Anna Bee" before "Ann Zed": a space is a
        // character before every letter here.
        return str_replace(' ', "\x01", Str::ascii($name));
    }

    /** Rows in the natural order of their names, accents and case aside. */
    private static function byName(array $rows): array
    {
        $folded = array_map(fn(array $row) => static::natural($row['name']), $rows);
        $order = array_keys($rows);
        usort($order, fn(int $x, int $y) => strnatcasecmp($folded[$x], $folded[$y])
            ?: strcmp($rows[$x]['name'], $rows[$y]['name'])
            ?: strcmp($rows[$x]['key'], $rows[$y]['key']));

        return array_map(fn(int $i) => $rows[$i], $order);
    }
}
