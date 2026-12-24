<?php

namespace App\Books;

use App\Audiobook;
use App\BookSeriesInfo;
use App\Http\Controllers\Api\V1\AudiobookPresenter;
use App\Http\Controllers\Api\V1\Presenter;
use App\Novel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The library's works of one BOOK series, by its key
 * (BookSeriesInfo::keyOf()): its books (novels.series) and its audiobooks
 * (an audiobook's effective series, Audiobook::effectiveSeries(), or one of
 * the series' books' audiobooks), and the same as "units": one per book
 * with its audiobooks, one per audiobook the library has without its book
 * in the series. The series page (SeriesPage) and the catalogue's reading
 * order (SeriesCatalogue) both read the series through here; the list of
 * every series by author (SeriesIndex) reads them all at once
 * (everySeries()): the same works per series, in light rows.
 *
 * Statements of load(): one light pass over the books with a series (narrowed in SQL
 * by a LIKE on the key's words, then compared by key in PHP), three for the
 * books' rows (Presenter::loadNovels(): novels, covers, tags), one for the
 * audiobooks, and two for the books and covers of those whose book is not
 * one of the series' (none when every one is). A fixed number, whatever the
 * size of the series. everySeries() and everyWork() (AuthorWorks: the works
 * of every author, with or without a series): three, whatever the size of
 * the library.
 */
final class SeriesWorks
{
    /**
     * @return array{books: Collection<int, Novel>, audiobooks: Collection<int, Audiobook>}
     *   books keyed by id in series order (SeriesCard::compare); audiobooks
     *   in listening order, with novel.file loaded
     */
    public static function load(string $key): array
    {
        $empty = ['books' => collect(), 'audiobooks' => collect()];
        if ($key === '') {
            return $empty;
        }
        $like = static::likePattern($key);

        $bookIds = Novel::books()->where('series', 'like', $like)->get(['id', 'series'])
            ->filter(fn(Novel $n) => BookSeriesInfo::keyOf($n->series) === $key)
            ->map(fn(Novel $n) => (int) $n->id)->values()->all();
        $books = $bookIds === [] ? collect() : Presenter::loadNovels($bookIds, ['alternative_titles'])
            ->sort([SeriesCard::class, 'compare'])->keyBy('id');

        $audiobooks = Audiobook::query()
            ->where(fn($q) => $q->where('series', 'like', $like)->when($bookIds !== [], fn($q) => $q->orWhereIn('novel_id', $bookIds)))
            ->listeningOrder()
            ->get();
        // Their books: the series' own rows when they are among them (no second load).
        foreach ($audiobooks as $a) {
            if ($a->novel_id !== null && isset($books[(int) $a->novel_id])) {
                $a->setRelation('novel', $books[(int) $a->novel_id]);
            }
        }
        $audiobooks = AudiobookPresenter::load($audiobooks)
            ->filter(fn(Audiobook $a) => isset($books[(int) $a->novel_id]) && $a->novel !== null
                || BookSeriesInfo::keyOf($a->effectiveSeries()['series']) === $key)
            ->values();

        return ['books' => $books, 'audiobooks' => $audiobooks];
    }

    /** What everySeries() reads of a book: enough for its order, titles, authors and number. */
    private const LIGHT_BOOK = ['id', 'name', 'author', 'series', 'series_index', 'alternative_titles', 'medium'];

    /**
     * The works of EVERY series, light (no covers, tags or files), in three
     * statements: the books with a series, the audiobooks, and the books of
     * the audiobooks whose book is not one of the first (skipped when there
     * is none). Every audiobook has its `novel` loaded (possibly null), so
     * effectiveSeries(), displayAuthor() and displayTitle() load nothing.
     *
     * @return array<string, array{books: Collection<int, Novel>, audiobooks: Collection<int, Audiobook>}>
     *   by series key (BookSeriesInfo::keyOf(); PHP makes "1632" an int); the same works load($key) gives for each key
     */
    public static function everySeries(): array
    {
        ['books' => $books, 'audiobooks' => $audiobooks, 'others' => $others]
            = static::light(Novel::books()->whereNotNull('series')->where('series', '!=', ''));

        $byKey = [];
        foreach ($books as $book) {
            $key = BookSeriesInfo::keyOf($book->series);
            if ($key !== '') {
                $byKey[$key]['books'][] = $book;
            }
        }
        foreach ($audiobooks as $a) {
            $key = BookSeriesInfo::keyOf($a->effectiveSeries()['series']);
            if ($key === '') {
                continue;
            }
            // In the series only through a book that is not one of the library's Books (moved to Web
            // Novels, say): load() finds such an audiobook by its own series alone, and so does this,
            // or the list would link to a page that does not exist.
            $through = $others[(int) $a->novel_id] ?? null;
            if ($through !== null && trim((string) $through->series) !== '' && !static::nets($key, (string) $a->series)) {
                continue;
            }
            $byKey[$key]['audiobooks'][] = $a;
        }

        return array_map(fn(array $works) => [
            'books' => collect($works['books'] ?? [])->sort([SeriesCard::class, 'compare'])->keyBy('id'),
            'audiobooks' => collect($works['audiobooks'] ?? []),
        ], $byKey);
    }

    /**
     * Every book and audiobook of the library, with or without a series, in
     * the same light rows and at most as many statements as everySeries().
     *
     * @return array{books: Collection<int, Novel>, audiobooks: Collection<int, Audiobook>}
     *   books by id, oldest first; audiobooks in listening order with `novel` loaded (possibly null)
     */
    public static function everyWork(): array
    {
        $works = static::light(Novel::books()->orderBy('id'));

        return ['books' => $works['books'], 'audiobooks' => $works['audiobooks']];
    }

    /**
     * The books of a query and every audiobook, light, each audiobook with
     * its `novel` set: one of those books, else one of `others` (the books
     * of the remaining audiobooks: a third statement, skipped when there is
     * none), else null.
     *
     * @return array{books: Collection<int, Novel>, audiobooks: Collection<int, Audiobook>, others: Collection<int, Novel>}
     */
    private static function light(Builder $query): array
    {
        $books = $query->get(self::LIGHT_BOOK)->keyBy('id');
        $audiobooks = Audiobook::query()->listeningOrder()
            ->get(['id', 'novel_id', 'title', 'original_title', 'author', 'series', 'series_index', 'year']);
        $otherIds = $audiobooks->pluck('novel_id')->filter(fn($id) => $id !== null && !isset($books[(int) $id]))->unique()->values()->all();
        // Soft-deleted books are not found, so read as none, as the relation does.
        $others = $otherIds === [] ? collect() : Novel::query()->whereIntegerInRaw('id', $otherIds)->get(self::LIGHT_BOOK)->keyBy('id');
        foreach ($audiobooks as $a) {
            $a->setRelation('novel', $books[(int) $a->novel_id] ?? $others[(int) $a->novel_id] ?? null);
        }

        return ['books' => $books, 'audiobooks' => $audiobooks, 'others' => $others];
    }

    /** Whether a series name is one load($key)'s LIKE (likePattern()) finds. Pure. */
    private static function nets(string $key, string $name): bool
    {
        $pattern = strtr(preg_quote(static::likePattern($key), '/'), ['%' => '.*', '_' => '.']);

        return preg_match('/^' . $pattern . '$/isu', $name) === 1;
    }

    /**
     * A LIKE pattern every spelling of the key matches: its words in order
     * with anything between them. A character LIKE treats specially (%, _,
     * \) or might compare by case on SQLite (anything not ASCII) becomes
     * `_`, any one character: no escaping, which the two databases do
     * differently. A wider net, never a narrower one: the exact comparison
     * by key follows in PHP. Pure.
     */
    public static function likePattern(string $key): string
    {
        $words = array_map(fn(string $w) => preg_replace('/[%_\\\\]|[^\x00-\x7F]/u', '_', $w) ?? $w, explode(' ', $key));

        return '%' . implode('%', $words) . '%';
    }

    /**
     * The works as units, in series order: a book with its audiobooks (its
     * own, and one the library has standalone with the book's title and
     * author, unless the two are numbered differently in the series), then
     * each other audiobook on its own. Each unit says what
     * it is matched to a catalogue entry by: its titles (a book's name and
     * other names, its audiobooks' titles and the files' titles), authors
     * and number in the series.
     *
     * @param  Collection<int, Novel>  $books
     * @param  Collection<int, Audiobook>  $audiobooks
     * @return list<array{novel: ?Novel, audiobooks: list<Audiobook>, titles: list<string>, authors: list<string>, series_index: ?float}>
     */
    public static function units(Collection $books, Collection $audiobooks): array
    {
        $units = [];
        $byBook = [];
        $own = [];   // per unit: the book's own titles, authors and number, whatever its audiobooks add later
        foreach ($books as $book) {
            $titles = [(string) $book->name];
            foreach ((array) ($book->alternative_titles ?? []) as $alt) {
                $titles[] = (string) $alt;
            }
            $byBook[(int) $book->id] = count($units);
            $units[] = [
                'novel' => $book,
                'audiobooks' => [],
                'titles' => $titles,
                'authors' => static::names([$book->author]),
                'series_index' => BookSeries::index($book->series_index),
            ];
            $own[] = $units[count($units) - 1];
        }

        $loose = [];
        foreach ($audiobooks as $a) {
            $i = $a->novel !== null ? ($byBook[(int) $a->novel_id] ?? null) : null;
            if ($i === null) {
                // Not through its book: the same title and author as one of the series' books? The book's
                // own titles only: the files' titles of its audiobooks often carry the series' name
                // ("Legends of the First Empire 1: Age of Myth (1 of 2)"), which every other audiobook
                // of the series resembles. And never a book with another number in the series.
                $number = $a->effectiveSeries()['series_index'];
                foreach ($own as $j => $unit) {
                    if ($number !== null && $unit['series_index'] !== null && abs($number - $unit['series_index']) > 0.001) {
                        continue;
                    }
                    if (static::sameWork(static::audiobookTitles($a), static::names([$a->displayAuthor()]), $unit)) {
                        $i = $j;
                        break;
                    }
                }
            }
            if ($i === null) {
                $loose[] = $a;
                continue;
            }
            $units[$i]['audiobooks'][] = $a;
            $units[$i]['titles'] = array_merge($units[$i]['titles'], static::audiobookTitles($a));
            $units[$i]['authors'] = static::names([...$units[$i]['authors'], $a->displayAuthor()]);
        }
        foreach ($loose as $a) {
            $units[] = [
                'novel' => null,
                'audiobooks' => [$a],
                'titles' => static::audiobookTitles($a),
                'authors' => static::names([$a->displayAuthor()]),
                'series_index' => $a->effectiveSeries()['series_index'],
            ];
        }
        foreach ($units as &$unit) {
            $unit['titles'] = array_values(array_unique(array_filter(array_map('trim', $unit['titles']), fn($t) => $t !== '')));
        }

        return $units;
    }

    /** The light form of units() that SeriesCatalogue::readingOrder() reads. */
    public static function matchable(array $units): array
    {
        return array_map(fn(array $u) => ['titles' => $u['titles'], 'authors' => $u['authors'], 'series_index' => $u['series_index']], $units);
    }

    /**
     * Whether a work (titles + authors) is one of a unit's: the same title
     * and author by BookLookup's rules. Pure.
     */
    public static function sameWork(array $titles, array $authors, array $unit): bool
    {
        foreach ($titles as $title) {
            foreach ($unit['titles'] as $theirs) {
                if (BookLookup::sameTitleAndAuthor($title, $authors, $theirs, $unit['authors'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> an audiobook's title, shown title and the files' title */
    private static function audiobookTitles(Audiobook $a): array
    {
        return array_values(array_unique(array_filter([(string) $a->title, $a->displayTitle(), (string) $a->original_title], fn($t) => trim($t) !== '')));
    }

    /** @return list<string> the non-empty, distinct names */
    private static function names(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(fn($n) => trim((string) $n), $names), fn($n) => $n !== '')));
    }
}
