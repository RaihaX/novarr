<?php

namespace App\Http\Controllers\Api\V1;

use App\Audiobook;
use App\Audiobooks\ListeningProgress;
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
