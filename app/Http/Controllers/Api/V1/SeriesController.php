<?php

namespace App\Http\Controllers\Api\V1;

use App\Audiobook;
use App\Audiobooks\ListeningProgress;
use App\Books\SeriesIndex;
use App\Books\SeriesPage;
use App\Http\Controllers\Controller;
use App\Services\CatalogueLinks;
use App\Support\CurrentReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/series?name=<series name> — one BOOK series as the series
 * page shows it (App\Books\SeriesPage, the same builder): what the
 * catalogue knows of it and its reading order, each entry with the
 * library's book (a novel summary, as GET /novels lists it) and
 * audiobooks (audiobook summaries, as GET /audiobooks lists them), or what
 * to search for to request it.
 *
 *   {series: {name, author, description, books_count, completed, in_library, source, url,
 *             entries: [{position, title, author, year, cover_url, in_library,
 *                        novel, audiobooks, request_query}],
 *             missing_numbers: [{from, to, count}],
 *             catalogue_links: [{catalogue, label, url, exact, kind}]}}
 *
 * missing_numbers: the whole numbers from 1 to the highest on the page no
 * entry holds, as runs (SeriesPage::gaps()); [] when none. Last,
 * catalogue_links: the series' own Hardcover page (the same address as
 * url), or a search there (exact false) when it has none
 * (App\Services\CatalogueLinks::forSeries()).
 *
 * 404 {message} when the library has no work of that series; 422 without a name.
 * A series never checked against the catalogue is queued for it (never asked here).
 *
 * GET /api/v1/series/authors[?author=<name>] — every BOOK series under its
 * authors, as the website's "Series by author" (App\Books\SeriesIndex, the
 * same builder and order):
 *
 *   {authors: [{key, name, initial, series: [{key, name, held, listed, known, works, theirs}]}],
 *    totals: {authors, series}, author, filtered}
 *
 * held / listed / known: the series page's "3 of 9" (known false: say
 * "3 books", nothing tells what the whole is); works: the library's works of
 * the series; theirs: how many of them the author is on (under works for a
 * co-written series: "1 by this author"). The series none of whose works
 * names anybody are last, under key "" ("Unknown author"). totals: the whole
 * library's, whatever was asked ("Unknown author" is not an author).
 * author: the name asked, null when none; filtered: authors holds only that
 * name's headings. A name nobody in the library has gives every author with
 * filtered false, as the page does.
 */
class SeriesController extends Controller
{
    public function show(Request $request, ListeningProgress $progress): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:255']);
        $series = SeriesPage::build((string) $data['name']);
        abort_if($series === null, 404, 'The library has no book or audiobook of that series.');
        SeriesPage::queueFirstRefresh($series['info'], $series['name']);

        return response()->json(['series' => static::present($series, $progress, app(CurrentReader::class)->id())]);
    }

    public function authors(Request $request): JsonResponse
    {
        $author = SeriesIndex::asked($request->query('author'));
        $index = SeriesIndex::byAuthor();
        $matching = $author !== null ? SeriesIndex::authorsMatching($index['authors'], $author) : [];

        return response()->json([
            'authors' => array_map(fn(array $a) => [
                'key' => $a['key'],
                'name' => $a['name'],
                'initial' => $a['initial'],
                'series' => array_map(fn(array $s) => [
                    'key' => $s['key'],
                    'name' => $s['name'],
                    'held' => (int) $s['held'],
                    'listed' => (int) $s['listed'],
                    'known' => (bool) $s['known'],
                    'works' => (int) $s['works'],
                    'theirs' => (int) $s['theirs'],
                ], $a['series']),
            ], $matching !== [] ? $matching : $index['authors']),
            'totals' => [
                // "Unknown author" is a heading, not an author.
                'authors' => count(array_filter($index['authors'], fn(array $a) => $a['key'] !== '')),
                'series' => $index['series'],
            ],
            'author' => $author,
            'filtered' => $matching !== [],
        ]);
    }

    /** The JSON of a SeriesPage::build() result for a reader. */
    public static function present(array $series, ListeningProgress $progress, int $userId): array
    {
        $context = Presenter::context();
        $audiobookIds = [];
        foreach ($series['entries'] as $entry) {
            foreach ($entry['audiobooks'] as $a) {
                $audiobookIds[] = (int) $a->id;
            }
        }
        $rows = $progress->forMany($userId, $audiobookIds);

        return [
            'name' => $series['name'],
            'author' => $series['author'],
            'description' => $series['description'],
            'books_count' => $series['books_count'],
            'completed' => $series['completed'],
            'in_library' => $series['in_library'],
            'source' => $series['source'],
            'url' => $series['url'],
            'entries' => array_map(fn(array $e) => [
                'position' => $e['position'],
                'title' => $e['title'],
                'author' => $e['author'],
                'year' => $e['year'],
                'cover_url' => $e['cover_url'],
                'in_library' => $e['in_library'],
                'novel' => $e['novel'] !== null ? Presenter::summary($e['novel'], $context) : null,
                'audiobooks' => array_map(fn(Audiobook $a) => AudiobookPresenter::summary($a, $rows[(int) $a->id] ?? null), $e['audiobooks']),
                'request_query' => $e['request_query'],
            ], $series['entries']),
            // The whole numbers no entry holds (SeriesPage::gaps()), as runs.
            'missing_numbers' => array_map(fn(array $g) => [
                'from' => (int) $g['from'],
                'to' => (int) $g['to'],
                'count' => (int) $g['count'],
            ], $series['gaps']),
            // Its Hardcover page, or a search there: what the website's series page links.
            'catalogue_links' => CatalogueLinks::forSeries($series['name'], $series['author'] ?? null, $series['info'] ?? null),
        ];
    }
}
