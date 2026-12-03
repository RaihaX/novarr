<?php

namespace App\Books;

use App\Audiobook;
use App\BookSeriesInfo;
use App\Novel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The library's BOOK series and what the catalogue knows of them
 * (App\BookSeriesInfo, one row per series):
 *
 *   sync()      a row for every series name the books and audiobooks use
 *               (keyed by BookSeriesInfo::keyOf()); rows of series no work
 *               uses any more go, unless the owner made or edited them
 *   refresh()   asks Hardcover for one series: author, description, how
 *               many main books (primary_books_count), complete or not,
 *               and the reading order (readingOrder())
 *
 * `books:series-info` runs both nightly (a few dozen series a night,
 * oldest checked first); a series page opened before its series was ever
 * checked queues a refresh of that one (SeriesPage::queueFirstRefresh()).
 * Hardcover failing never breaks anything: the row is left as it was.
 */
class SeriesCatalogue
{
    /** Days before a checked series is asked again. */
    public const STALE_DAYS = 30;

    /** The fields read of a series and its reading order (verified against the live API). */
    private const SERIES_FIELDS = 'id name slug description books_count primary_books_count is_completed author { name }
    book_series(order_by: {position: asc}, limit: 60) { position details featured
      book { id title slug release_year users_count compilation image { url } contributions { author { name } } } }';

    /** The series of exactly that name (`_eq`: case-sensitive), most books first. */
    private const QUERY_BY_NAME = 'query ($name: String!) { series(where: {name: {_eq: $name}}, order_by: {books_count: desc}, limit: 3) { '
        . self::SERIES_FIELDS . ' } }';

    /**
     * The series of those ids (the series search's hits), most books first.
     * Hardcover refuses case-insensitive filters (a 403): a name in another
     * case is found through the series search instead (fetch()).
     */
    private const QUERY_BY_IDS = 'query ($ids: [Int!]) { series(where: {id: {_in: $ids}}, order_by: {books_count: desc}, limit: 3) { '
        . self::SERIES_FIELDS . ' } }';

    /** Series search hits of the same name taken at most (one by-id query reads them). */
    private const SEARCH_IDS = 3;

    public function __construct(private Hardcover $hardcover)
    {
    }

    // ------------------------------------------------------------------
    // sync
    // ------------------------------------------------------------------

    /**
     * Make the table match the library's series names: two grouped
     * statements over books and audiobooks, one over the table, then only
     * the rows that change.
     *
     * @return array{series: int, created: int, renamed: int, deleted: int}
     */
    public static function sync(): array
    {
        $names = static::libraryNames();
        $counts = ['series' => count($names), 'created' => 0, 'renamed' => 0, 'deleted' => 0];

        $rows = BookSeriesInfo::query()->get(['id', 'key', 'name', 'source', 'description_edited_at', 'entries_edited_at'])->keyBy('key');
        $now = now();
        $insert = [];
        foreach ($names as $key => $name) {
            $row = $rows->get($key);
            if ($row === null) {
                $insert[] = ['key' => $key, 'name' => $name, 'created_at' => $now, 'updated_at' => $now];
                $counts['created']++;
            } elseif ($row->name !== $name) {
                $row->forceFill(['name' => $name])->save();
                $counts['renamed']++;
            }
        }
        foreach (array_chunk($insert, 200) as $chunk) {
            BookSeriesInfo::insert($chunk);
        }

        $gone = $rows->filter(fn(BookSeriesInfo $row) => !isset($names[$row->key]) && !$row->isKept())->pluck('id')->all();
        foreach (array_chunk($gone, 500) as $chunk) {
            $counts['deleted'] += BookSeriesInfo::whereIn('id', $chunk)->delete();
        }

        return $counts;
    }

    /**
     * Every series name in the library: key => the name to show. Two
     * grouped statements (books by series; audiobooks by their own series
     * and their book's).
     *
     * @return array<string, string>
     */
    public static function libraryNames(): array
    {
        $books = [];
        foreach (Novel::books()->whereNotNull('series')->where('series', '!=', '')
            ->groupBy('series')->selectRaw('series, COUNT(*) as n')->toBase()->get() as $row) {
            $books[(string) $row->series] = (int) $row->n;
        }

        $audiobooks = [];
        $rows = DB::table('audiobooks as a')
            ->leftJoin('novels as n', function ($join) {
                $join->on('n.id', '=', 'a.novel_id')->whereNull('n.deleted_at');
            })
            ->whereNull('a.deleted_at')
            ->groupBy('a.series', 'n.series')
            ->selectRaw('a.series as own, n.series as book, COUNT(*) as n')
            ->get();
        foreach ($rows as $row) {
            $series = Audiobook::seriesOf($row->own, null, $row->book, null)['series'];
            if ($series !== null) {
                $audiobooks[$series] = ($audiobooks[$series] ?? 0) + (int) $row->n;
            }
        }

        return static::names($books, $audiobooks);
    }

    /**
     * Spellings with their counts => key => the name shown: the spelling
     * most books use, else most audiobooks (ties: the first in natural
     * order, so it never flips between runs). Pure.
     *
     * @param  array<string, int>  $books
     * @param  array<string, int>  $audiobooks
     * @return array<string, string>
     */
    public static function names(array $books, array $audiobooks): array
    {
        $byKey = [];
        foreach ([1_000_000 => $books, 1 => $audiobooks] as $weight => $spellings) {
            foreach ($spellings as $spelling => $n) {
                $spelling = trim((string) $spelling);
                $key = BookSeriesInfo::keyOf($spelling);
                if ($key === '') {
                    continue;
                }
                // A book's vote outweighs any number of audiobooks'.
                $byKey[$key][$spelling] = ($byKey[$key][$spelling] ?? 0) + $n * $weight;
            }
        }
        $out = [];
        foreach ($byKey as $key => $spellings) {
            uksort($spellings, fn($a, $b) => ($spellings[$b] <=> $spellings[$a]) ?: strnatcmp($a, $b));
            $out[$key] = mb_substr((string) array_key_first($spellings), 0, 255);
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // refresh
    // ------------------------------------------------------------------

    /**
     * Ask Hardcover about one series and store what it says. True: found
     * and stored; false: Hardcover does not know it (checked_at set, the
     * rest untouched); null: Hardcover could not be asked (no token, down,
     * refusing): nothing changes, checked_at stays as it was.
     *
     * Found, the library's works that are entries of its reading order join
     * the series (adopt()), also those filed under no series or another
     * name.
     *
     * When nothing on Hardcover has the library's name (Audible's "The
     * Skyward Series"), Hardcover is asked which series one of its works is
     * in (seriesFor(): the first book, else the first audiobook) and that
     * series is fetched: two calls more, only on such a miss. When the
     * library already has a row by that name, the catalogue goes to that
     * row and the works join it (this row then goes at the next sync());
     * otherwise this row keeps the library's name and takes the catalogue.
     */
    public function refresh(BookSeriesInfo $info): ?bool
    {
        if (!Hardcover::enabled()) {
            return null;
        }
        try {
            $works = SeriesWorks::load((string) $info->key);
            $units = SeriesWorks::units($works['books'], $works['audiobooks']);
            $authors = [];
            foreach ($units as $unit) {
                array_push($authors, ...$unit['authors']);
            }
            $found = $this->fetch((string) $info->name);
            if ($found === null) {
                return null;
            }
            $series = static::chooseSeries($found, $authors);
            $target = $info;
            if ($series === null && $found === []) {
                $other = $this->seriesOfAWork($works);
                if ($other === null) {
                    return null;
                }
                if ($other !== '' && BookSeriesInfo::keyOf($other) !== $info->key) {
                    $alsoFound = $this->fetch($other, false);
                    if ($alsoFound === null) {
                        return null;
                    }
                    $series = static::chooseSeries($alsoFound, $authors);
                    $row = $series !== null ? BookSeriesInfo::findByName((string) ($series['name'] ?? $other)) : null;
                    if ($row !== null && $row->id !== $info->id) {
                        $target = $row;
                        $theirs = SeriesWorks::load((string) $row->key);
                        $units = array_merge($units, SeriesWorks::units($theirs['books'], $theirs['audiobooks']));
                    }
                }
            }
            if ($series === null) {
                $info->forceFill(['checked_at' => now()])->save();

                return false;
            }
            $this->store($target, $series, $units);
            if ($target->id !== $info->id) {
                $info->forceFill(['checked_at' => now()])->save();
            }
        } catch (\Throwable $e) {
            Log::warning("Series info for \"{$info->name}\" failed: " . $e->getMessage());

            return null;
        }

        return true;
    }

    /**
     * Store a Hardcover series on a row (its reading order reduced with the
     * library's works: those of the series and those its entries name), then
     * adopt the works its entries name. A row with the owner's book list
     * (BookSeriesInfo::hasOwnersList()) keeps its entries and books_count;
     * the works still join by Hardcover's list, as without one.
     */
    private function store(BookSeriesInfo $info, array $series, array $units): void
    {
        $titles = [];
        foreach ((array) ($series['book_series'] ?? []) as $item) {
            $titles[] = (string) ($item['book']['title'] ?? '');
        }
        $candidates = static::candidateWorks($titles);
        $library = array_merge(
            SeriesWorks::matchable($units),
            array_map(fn(array $r) => ['titles' => $r['titles'], 'authors' => array_filter([$r['author']]), 'series_index' => null],
                [...$candidates['books'], ...$candidates['audiobooks']]),
        );

        $values = ['checked_at' => now()];
        $manual = $info->source === BookSeriesInfo::SOURCE_MANUAL;
        $fromHardcover = static::seriesValues($series, $library);
        // The works join by Hardcover's list, never by the owner's (SeriesList: it moves no work).
        $adoptFrom = $info->hasOwnersList() ? $fromHardcover['entries'] : null;
        foreach ($fromHardcover as $field => $value) {
            // The owner's own series keeps what the owner gave it; an edited description is kept,
            // and so are the owner's book list and the book count that came with it.
            if ($field === 'description' && $info->description_edited_at !== null) {
                continue;
            }
            if (in_array($field, ['entries', 'books_count'], true) && $info->hasOwnersList()) {
                continue;
            }
            if ($manual && $info->{$field} !== null && $info->{$field} !== '') {
                continue;
            }
            $values[$field] = $value;
        }
        $values['source'] = $manual ? BookSeriesInfo::SOURCE_MANUAL : BookSeriesInfo::SOURCE_HARDCOVER;
        $info->forceFill($values)->save();

        static::adopt((string) $info->name, $adoptFrom ?? (is_array($info->entries) ? $info->entries : []), $candidates);
    }

    /**
     * Hardcover's series name for one of the works (the first book in series
     * order, else the first audiobook): '' when it knows none, null when it
     * could not be asked. One call.
     */
    private function seriesOfAWork(array $works): ?string
    {
        $book = $works['books']->first();
        $audiobook = $works['audiobooks']->first();
        [$title, $author] = match (true) {
            $book !== null => [(string) $book->name, $book->author],
            $audiobook !== null => [$audiobook->displayTitle(), $audiobook->displayAuthor()],
            default => ['', null],
        };
        if (trim($title) === '') {
            return '';
        }
        $found = $this->hardcover->seriesFor($title, $author);

        return $found === null ? null : trim((string) ($found['series'] ?? ''));
    }

    // ------------------------------------------------------------------
    // adopt: works the catalogue lists join the series
    // ------------------------------------------------------------------

    /** Series sources weaker than Hardcover's (BookSeries' order): a match may replace them. */
    public const ADOPTABLE_SOURCES = [BookSeries::INFERRED, BookSeries::TITLE, BookSeries::HARDCOVER];

    /**
     * The library's works whose title may be one of $titles: books (with
     * cover and tags, as Presenter::loadNovels() loads them) and audiobooks
     * (with their book and its cover), narrowed in SQL by a LIKE per title
     * (SeriesWorks::likePattern()), compared exactly later. Each also as a
     * row for adoptions(). Five statements at most, whatever the count.
     *
     * @return array{books: list<array>, audiobooks: list<array>, novels: \Illuminate\Support\Collection, audiobook_models: \Illuminate\Support\Collection}
     */
    public static function candidateWorks(array $titles): array
    {
        $patterns = [];
        foreach ($titles as $title) {
            $key = BookSeriesInfo::keyOf(BookLookup::cleanTitle((string) $title));
            if (mb_strlen($key) >= 3) {
                $patterns[SeriesWorks::likePattern($key)] = true;
            }
        }
        $patterns = array_keys($patterns);
        if ($patterns === []) {
            return ['books' => [], 'audiobooks' => [], 'novels' => collect(), 'audiobook_models' => collect()];
        }

        $novels = Novel::books()
            ->with(['file', 'tags' => fn($q) => $q->select('tags.id', 'tags.name')->orderBy('tags.name')])
            ->select(array_merge(\App\Http\Controllers\Api\V1\Presenter::SUMMARY_COLUMNS, ['alternative_titles', 'series_source']))
            ->where(function ($q) use ($patterns) {
                foreach ($patterns as $p) {
                    $q->orWhere('name', 'like', $p)->orWhere('alternative_titles', 'like', $p);
                }
            })
            ->orderBy('id')
            ->get()
            ->keyBy('id');
        $bookIds = $novels->keys()->map(fn($id) => (int) $id)->all();

        $audiobooks = Audiobook::query()
            ->where(function ($q) use ($patterns, $bookIds) {
                foreach ($patterns as $p) {
                    $q->orWhere('title', 'like', $p)->orWhere('original_title', 'like', $p);
                }
                if ($bookIds !== []) {
                    $q->orWhereIn('novel_id', $bookIds);
                }
            })
            ->listeningOrder()
            ->get();
        foreach ($audiobooks as $a) {
            if ($a->novel_id !== null && isset($novels[(int) $a->novel_id])) {
                $a->setRelation('novel', $novels[(int) $a->novel_id]);
            }
        }
        $audiobooks = \App\Http\Controllers\Api\V1\AudiobookPresenter::load($audiobooks);

        return [
            'books' => $novels->map(fn(Novel $n) => [
                'id' => (int) $n->id,
                'titles' => array_values(array_filter([(string) $n->name, ...array_map('strval', (array) ($n->alternative_titles ?? []))])),
                'author' => $n->author,
                'series' => $n->series,
                'series_source' => $n->series_source,
            ])->values()->all(),
            'audiobooks' => $audiobooks->map(fn(Audiobook $a) => [
                'id' => (int) $a->id,
                'titles' => array_values(array_unique(array_filter([(string) $a->title, (string) $a->original_title, $a->displayTitle()]))),
                'author' => $a->displayAuthor(),
                'book_id' => $a->novel !== null ? (int) $a->novel_id : null,
                'book_series' => $a->novel?->series,
            ])->values()->all(),
            'novels' => $novels,
            'audiobook_models' => $audiobooks,
        ];
    }

    /**
     * Which works join a series, and at which position (pure):
     *   - a work is an entry when one of its titles is the entry's
     *     (BookLookup::sameTitleAndAuthor()'s title rule) and its author is
     *     known and compatible with the entry's authors
     *     (AuthorNames::compatible()); the most similar entry wins;
     *   - a book joins when it has no series or one from a source weaker
     *     than Hardcover's (ADOPTABLE_SOURCES); never one from the ePub,
     *     Calibre or the owner (the owner's "no series" '' included);
     *   - an audiobook joins (its own series set) when it has no book, or
     *     its book has no series and does not join.
     *
     * @param  list<array>  $entries  the reduced reading order (BookSeriesInfo::entries)
     * @param  list<array{id: int, titles: list<string>, author: ?string, series: ?string, series_source: ?string}>  $books
     * @param  list<array{id: int, titles: list<string>, author: ?string, book_id: ?int, book_series: ?string}>  $audiobooks
     * @return array{books: array<int, ?float>, audiobooks: array<int, ?float>}  id => position
     */
    public static function adoptions(array $entries, array $books, array $audiobooks): array
    {
        $out = ['books' => [], 'audiobooks' => []];
        foreach ($books as $book) {
            // No source (no series), or a weaker one; the owner's "no series" ('') has the owner's source.
            $source = (string) ($book['series_source'] ?? '');
            if ($source !== '' && !in_array($source, self::ADOPTABLE_SOURCES, true)) {
                continue;
            }
            $i = static::entryOf($book['titles'], $book['author'], $entries);
            if ($i !== null) {
                $out['books'][(int) $book['id']] = BookSeries::index($entries[$i]['position'] ?? null);
            }
        }
        foreach ($audiobooks as $a) {
            $bookId = $a['book_id'] ?? null;
            if ($bookId !== null && (array_key_exists((int) $bookId, $out['books']) || trim((string) ($a['book_series'] ?? '')) !== '')) {
                continue; // in its book's series
            }
            $i = static::entryOf($a['titles'], $a['author'], $entries);
            if ($i !== null) {
                $out['audiobooks'][(int) $a['id']] = BookSeries::index($entries[$i]['position'] ?? null);
            }
        }

        return $out;
    }

    /** The entry a work is (title + compatible known author), the most similar; null for none. Pure. */
    public static function entryOf(array $titles, ?string $author, array $entries): ?int
    {
        if (AuthorNames::people((string) $author) === []) {
            return null;
        }
        $best = null;
        $bestScore = -1.0;
        foreach ($entries as $i => $entry) {
            $title = trim((string) ($entry['title'] ?? ''));
            $theirs = array_values(array_filter(array_map('strval', (array) ($entry['authors'] ?? []))));
            if ($title === '' || $theirs === [] || !AuthorNames::compatible((string) $author, implode('; ', $theirs))) {
                continue;
            }
            foreach ($titles as $ours) {
                if (!BookLookup::sameTitleAndAuthor((string) $ours, [], $title, [])) {
                    continue;
                }
                $score = BookLookup::similarity((string) $ours, $title) + (mb_strtolower(trim((string) $ours)) === mb_strtolower($title) ? 1 : 0);
                if ($score > $bestScore) {
                    [$best, $bestScore] = [$i, $score];
                }
            }
        }

        return $best;
    }

    /**
     * Write adoptions() for a series named $name: a book gets the series,
     * the entry's position and series_source 'hardcover' (no updated_at, as
     * BookSeries::backfillFromHardcover() writes); an audiobook its own
     * series and number. Only what changes is written.
     *
     * @return array{books: int, audiobooks: int}
     */
    public static function adopt(string $name, array $entries, array $candidates): array
    {
        $decided = static::adoptions($entries, $candidates['books'], $candidates['audiobooks']);
        $counts = ['books' => 0, 'audiobooks' => 0];
        foreach ($decided['books'] as $id => $position) {
            $book = $candidates['novels'][$id];
            if ($book->series === $name && BookSeries::index($book->series_index) === $position && $book->series_source === BookSeries::HARDCOVER) {
                continue;
            }
            DB::table('novels')->where('id', $id)->update(['series' => $name, 'series_index' => $position, 'series_source' => BookSeries::HARDCOVER]);
            $counts['books']++;
        }
        foreach ($decided['audiobooks'] as $id => $position) {
            $a = $candidates['audiobook_models']->firstWhere('id', $id);
            if ($a !== null && $a->series === $name && BookSeries::index($a->series_index) === $position) {
                continue;
            }
            DB::table('audiobooks')->where('id', $id)->update(['series' => $name, 'series_index' => $position]);
            $counts['audiobooks']++;
        }
        if ($counts['audiobooks'] > 0) {
            \App\Audiobooks\AudiobookLibrary::forgetNovelMap();
        }

        return $counts;
    }

    /**
     * The series of that name on Hardcover (up to three, most books
     * first): the exact name (`_eq`), else (unless !$ignoringCase) the same
     * name ignoring case and spacing (BookSeriesInfo::keyOf()), found
     * through Hardcover's series search (Hardcover::searchSeries(): the
     * hits of that name, up to three, read by id in one more query; the
     * API refuses case-insensitive filters). [] when none, null when
     * Hardcover could not be asked.
     *
     * @return ?list<array>
     */
    public function fetch(string $name, bool $ignoringCase = true): ?array
    {
        $name = trim($name);
        if ($name === '') {
            return [];
        }
        $data = $this->hardcover->query(self::QUERY_BY_NAME, ['name' => $name]);
        if ($data === null) {
            return null;
        }
        $series = array_values(array_filter((array) ($data['series'] ?? []), 'is_array'));
        if ($series !== [] || !$ignoringCase) {
            return $series;
        }

        $hits = $this->hardcover->searchSeries($name);
        if ($hits === null) {
            return null;
        }
        $ids = static::sameNameIds($hits, $name);
        if ($ids === []) {
            return [];
        }
        $data = $this->hardcover->query(self::QUERY_BY_IDS, ['ids' => $ids]);
        if ($data === null) {
            return null;
        }

        return array_values(array_filter((array) ($data['series'] ?? []), 'is_array'));
    }

    /**
     * The ids of the series search hits named $name (BookSeriesInfo::keyOf():
     * case and spacing aside), in search order, each once, at most
     * SEARCH_IDS. Pure.
     *
     * @param  list<array>  $hits  Hardcover::searchSeries()'s documents
     * @return list<int>
     */
    public static function sameNameIds(array $hits, string $name): array
    {
        $key = BookSeriesInfo::keyOf($name);
        $ids = [];
        foreach ($hits as $doc) {
            $id = $doc['id'] ?? null;
            // "208881": a string of digits; never a negative or fractional one.
            if (!is_numeric($id) || (int) $id <= 0 || (string) (int) $id !== trim((string) $id)) {
                continue;
            }
            if (BookSeriesInfo::keyOf((string) ($doc['name'] ?? '')) !== $key || in_array((int) $id, $ids, true)) {
                continue;
            }
            $ids[] = (int) $id;
            if (count($ids) >= self::SEARCH_IDS) {
                break;
            }
        }

        return $ids;
    }

    /**
     * Which of the same-named series is the library's: the first (most
     * books) whose author is one of the library's works' authors
     * (AuthorNames::compatible(); the series' own author, else its books').
     * When the library's works name no author, only a name no other
     * series shares is taken. Null: none of them. Pure.
     *
     * @param  list<array>  $series  Hardcover's, most books first
     * @param  list<string>  $libraryAuthors
     */
    public static function chooseSeries(array $series, array $libraryAuthors): ?array
    {
        $known = array_values(array_filter($libraryAuthors, fn($a) => AuthorNames::people((string) $a) !== []));
        if ($known === []) {
            return count($series) === 1 ? $series[0] : null;
        }
        foreach ($series as $s) {
            foreach (static::seriesAuthors($s) as $theirs) {
                if (AuthorNames::people($theirs) === []) {
                    continue;
                }
                foreach ($known as $ours) {
                    if (AuthorNames::compatible($ours, $theirs)) {
                        return $s;
                    }
                }
            }
        }

        return null;
    }

    /**
     * The row's catalogue fields from a Hardcover series (and the library's
     * works, for the reading order). Pure.
     *
     * @param  list<array{titles: list<string>, authors: list<string>, series_index: ?float}>  $library
     */
    public static function seriesValues(array $series, array $library): array
    {
        $description = trim((string) ($series['description'] ?? ''));
        $description = $description !== '' ? Epub::plainDescription($description) : '';
        $count = $series['primary_books_count'] ?? null;

        return [
            'author' => static::squash($series['author']['name'] ?? null),
            'description' => $description !== '' ? $description : null,
            'books_count' => is_numeric($count) && (int) $count > 0 ? (int) $count : null,
            'completed' => is_bool($series['is_completed'] ?? null) ? $series['is_completed'] : null,
            'entries' => static::readingOrder((array) ($series['book_series'] ?? []), $library),
            'hardcover_id' => is_numeric($series['id'] ?? null) ? (int) $series['id'] : null,
            'hardcover_slug' => ($slug = trim((string) ($series['slug'] ?? ''))) !== '' ? mb_substr($slug, 0, 255) : null,
        ];
    }

    /**
     * Hardcover's book_series as a reading order. Hardcover lists every
     * edition at its position (translations, box sets: seven books at
     * "1" for Skyward), so:
     *   - a compilation (box set) is dropped unless the library has it;
     *   - an entry without a position is dropped unless the library has it;
     *   - per position one book: the one the library has (same title and
     *     author: SeriesWorks::sameWork()), else the one most Hardcover
     *     readers have (users_count; ties: Hardcover's order);
     *   - novellas (0.5, 2.1 …) stay, in position order; unpositioned
     *     ones the library has come last.
     * Pure.
     *
     * @param  list<array>  $bookSeries  Hardcover's, in position order
     * @param  list<array{titles: list<string>, authors: list<string>, series_index: ?float}>  $library
     * @return list<array{position: ?float, title: string, authors: list<string>, year: ?int, cover_url: ?string, hardcover_book_id: int, hardcover_slug: string}>
     */
    public static function readingOrder(array $bookSeries, array $library): array
    {
        $byPosition = [];
        $loose = [];
        foreach (array_values($bookSeries) as $order => $item) {
            $book = is_array($item) ? ($item['book'] ?? null) : null;
            $title = is_array($book) ? trim((string) ($book['title'] ?? '')) : '';
            if ($title === '' || !is_numeric($book['id'] ?? null)) {
                continue;
            }
            $authors = array_values(array_map([static::class, 'squash'], Hardcover::authors($book)));
            $has = false;
            foreach ($library as $work) {
                if (SeriesWorks::sameWork([$title], $authors, $work)) {
                    $has = true;
                    break;
                }
            }
            $position = BookSeries::index($item['position'] ?? null);
            if ((!empty($book['compilation']) || $position === null) && !$has) {
                continue;
            }
            $year = $book['release_year'] ?? null;
            $entry = [
                'position' => $position,
                'title' => $title,
                'authors' => $authors,
                'year' => is_numeric($year) && (int) $year > 0 ? (int) $year : null,
                'cover_url' => Hardcover::image($book),
                'hardcover_book_id' => (int) $book['id'],
                'hardcover_slug' => trim((string) ($book['slug'] ?? '')),
            ];
            $rank = [$has ? 1 : 0, (int) ($book['users_count'] ?? 0), -$order];
            if ($position === null) {
                $loose[] = $entry;
                continue;
            }
            $at = BookSeries::formatIndex($position);
            if (!isset($byPosition[$at]) || $rank > $byPosition[$at]['rank']) {
                $byPosition[$at] = ['rank' => $rank, 'entry' => $entry];
            }
        }

        $entries = array_map(fn(array $p) => $p['entry'], array_values($byPosition));
        usort($entries, fn(array $a, array $b) => $a['position'] <=> $b['position']);

        return array_merge($entries, $loose);
    }

    /**
     * Rows due a check, oldest first: never checked, then checked more
     * than STALE_DAYS ago.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, BookSeriesInfo>
     */
    public static function due(int $limit)
    {
        return BookSeriesInfo::query()
            ->where(fn($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', now()->subDays(self::STALE_DAYS)))
            ->orderByRaw('CASE WHEN checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('checked_at')
            ->orderBy('id')
            ->limit(max(0, $limit))
            ->get();
    }

    /** @return list<string> a Hardcover series' author, else its books' authors */
    private static function seriesAuthors(array $series): array
    {
        $own = static::squash($series['author']['name'] ?? null);
        if ($own !== null) {
            return [$own];
        }
        $names = [];
        foreach ((array) ($series['book_series'] ?? []) as $item) {
            foreach (Hardcover::authors((array) ($item['book'] ?? [])) as $name) {
                $names[static::squash($name)] = true;
            }
        }

        return array_keys(array_filter($names, fn($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));
    }

    /** A name with its whitespace collapsed ("Joe     Henderson"); null when blank. */
    private static function squash(?string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name) ?? (string) $name);

        return $name !== '' ? mb_substr($name, 0, 255) : null;
    }
}
