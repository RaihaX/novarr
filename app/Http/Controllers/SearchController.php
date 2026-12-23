<?php

namespace App\Http\Controllers;

use App\Novel;
use App\NovelChapter;
use App\Services\ChapterSearch;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;

class SearchController extends Controller
{

    /**
     * Command palette data (resources/js/palette.js): novels whose name or
     * author match every word of the query, plus — when the query reads as
     * "<novel words> <number>" (e.g. "ascending 142") — that chapter of each
     * matching novel. Commands and navigation are matched client-side.
     *
     * Shape: { novels: [{id, name, author, origin_label, url, progress}], chapters: [{id,
     * novel_id, novel, number, label, url, downloaded, read}] }, ≤ 8 each.
     */
    public function palette(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $empty = ['novels' => [], 'chapters' => []];

        if ($q === '' || mb_strlen($q) > 200) {
            return response()->json($empty);
        }

        $novels = $this->paletteNovels($q, 8);

        // "<novel words> <number>": the trailing number is a chapter number,
        // the words before it pick the novel(s).
        $chapters = collect();
        if (preg_match('/^(.+?)\s+(?:ch(?:apter)?\.?\s*)?#?(\d+(?:\.\d+)?)$/iu', $q, $m)) {
            $chapterNovels = $this->paletteNovels(trim($m[1]), 8);
            if ($chapterNovels->isNotEmpty()) {
                $names = $chapterNovels->pluck('name', 'id');
                $chapters = NovelChapter::whereIn('novel_id', $names->keys())
                    ->where('blacklist', 0)
                    ->where('chapter', $m[2])
                    ->orderBy('novel_id')
                    ->orderBy('book')
                    ->orderBy('id')
                    ->limit(8)
                    ->get(['id', 'novel_id', 'chapter', 'book', 'label', 'status']);
                app(\App\Services\ReadState::class)->load($chapters);
                $chapters = $chapters->map(fn($c) => [
                        'id' => $c->id,
                        'novel_id' => $c->novel_id,
                        'novel' => $names[$c->novel_id] ?? '',
                        'number' => $c->chapter + 0,
                        'label' => $c->label,
                        'url' => route('chapters.show', $c->id),
                        'downloaded' => (int) $c->status === 1,
                        'read' => $c->isRead(),
                    ])
                    ->values();
            }
        }

        // The reader's read chapters per novel (non-blacklisted).
        $reads = app(\App\Services\ReadState::class)->readCounts($novels->pluck('id')->all());

        return response()->json([
            'novels' => $novels->map(fn($n) => [
                'id' => $n->id,
                'name' => $n->name,
                'author' => $n->author,
                // novel | book | manga | comic: the palette's group ("Books", not "Web Novels").
                'medium' => $n->medium ?: Novel::MEDIUM_NOVEL,
                // "Translated · Korean" / "Original · English" / null.
                'origin_label' => $n->originLabel(),
                'url' => route('novels.show', $n->id),
                // Reading progress, 0–100 (read / non-blacklisted chapters).
                'progress' => $n->total_chapters_count > 0
                    ? (int) floor(($reads[$n->id]['read'] ?? 0) * 100 / $n->total_chapters_count)
                    : 0,
            ])->values(),
            'chapters' => $chapters,
        ]);
    }

    /**
     * Novels where every word (≤ 5) appears in the name or the author, with
     * names that start with the query ranked first.
     */
    private function paletteNovels(string $q, int $limit)
    {
        $words = array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 5);
        if (!$words) {
            return collect();
        }

        $query = Novel::query();
        foreach ($words as $word) {
            $like = '%' . self::escapeLike($word) . '%';
            $query->where(fn($w) => $w
                ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("author LIKE ? ESCAPE '!'", [$like]));
        }

        return $query
            ->withCount([
                'chapters as total_chapters_count' => fn($c) => $c->where('blacklist', 0),
            ])
            ->orderByRaw("CASE WHEN name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [self::escapeLike($q) . '%'])
            ->orderBy('name')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'author', 'medium', 'origin', 'origin_language']);
    }

    /**
     * Unified search: library novels whose title/author match (the same thing
     * the navbar suggests), then downloaded chapters whose label or text match.
     */
    public function index(Request $request, ChapterSearch $search)
    {
        $q = trim($request->query('q', ''));
        $novelId = (int) $request->query('novel', 0);
        $novelFilter = $novelId ? Novel::find($novelId, ['id', 'name']) : null;
        $results = collect();
        $paginator = null;
        $novels = collect();
        $novelsTotal = 0;
        // ?series=all lists every matching series (up to SERIES_ALL), not the first few.
        $allSeries = $request->query('series') === 'all';

        if (mb_strlen($q) >= ChapterSearch::MIN_LENGTH) {
            // Novels by title or author — skipped when already scoped to one
            // novel, and only on the first page of chapter results.
            if (!$novelId && (int) $request->query('page', 1) <= 1) {
                $like = '%' . self::escapeLike($q) . '%';
                $matching = Novel::where(fn($w) => $w
                        ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("author LIKE ? ESCAPE '!'", [$like]));
                $novelsTotal = (clone $matching)->count();
                $novels = $matching
                    ->withCount(['chapters as downloaded_chapters_count' => fn($c) => $c->where('status', 1)->where('blacklist', 0)])
                    ->orderBy('name')
                    ->orderBy('id')
                    ->limit($allSeries ? self::SERIES_ALL : self::SERIES_FIRST)
                    ->get(['id', 'name', 'author', 'status', 'paused_at', 'medium']);
            }

            $page = max(1, (int) $request->query('page', 1));

            $found = $search->page($q, $novelId, $page);

            // The ids are one past the page when another follows, which is how the paginator knows.
            $paginator = (new Paginator($found['ids'], self::PER_PAGE, $page, [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]))->withQueryString();
            $results = $found['hits']->map(fn(array $hit) => [
                'novel' => $hit['chapter']->novel,
                'chapter' => $hit['chapter'],
                'snippet' => $hit['excerpt'],
            ]);
            $paginator->setCollection($results);
        }

        return view('search.index', [
            'q' => $q,
            'results' => $results,
            'grouped' => $results->groupBy(fn($r) => $r['novel']->name),
            'paginator' => $paginator,
            'novelFilter' => $novelFilter,
            'novels' => $novels,
            'novelsTotal' => $novelsTotal,
            'allSeries' => $allSeries,
        ]);
    }

    /** Chapter hits per page. */
    public const PER_PAGE = ChapterSearch::PER_PAGE;

    /** Series listed at first, and at most with "Show all" (?series=all). */
    public const SERIES_FIRST = 10;
    public const SERIES_ALL = 200;

    // The query and snippet pieces, in App\Services\ChapterSearch (shared with the API).

    public static function labelHitsQuery(string $q, int $novelId, int $limit, ?string $connection = null)
    {
        return ChapterSearch::labelHitsQuery($q, $novelId, $limit, $connection);
    }

    public static function contentHitsQuery(string $q, int $novelId, int $limit, ?string $connection = null)
    {
        return ChapterSearch::contentHitsQuery($q, $novelId, $limit, $connection);
    }

    public static function mergeHitIds(array $labelIds, array $contentIds, int $page, int $perPage): array
    {
        return ChapterSearch::mergeHitIds($labelIds, $contentIds, $page, $perPage);
    }

    public static function needles(string $q): array
    {
        return ChapterSearch::needles($q);
    }

    public static function snippetQuery(array $ids, array $needles, ?string $connection = null)
    {
        return ChapterSearch::snippetQuery($ids, $needles, $connection);
    }

    public static function cleanSnippet(string $html, int $start, string $q): string
    {
        return ChapterSearch::cleanSnippet($html, $start, $q);
    }

    public static function escapeLike(string $q): string
    {
        return ChapterSearch::escapeLike($q);
    }
}
