<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Novel;
use App\Services\ChapterSearch;
use App\Services\ReadState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/search?q=&novel_id=&page= — full-text search in downloaded
 * chapters for the native apps: the website's /search (App\Services\
 * ChapterSearch) without its list of series. → 200 {query, page, has_more,
 * results: [{chapter, novel, excerpt, matches: [{start, length}]}]}.
 */
class SearchController extends Controller
{
    /** The command palette's limit; the web page itself has none. */
    public const MAX_LENGTH = 200;

    /** Each page reads every hit before it, so the depth is bounded. */
    public const MAX_PAGE = 1000;

    public function index(Request $request, ChapterSearch $search, ReadState $readState): JsonResponse
    {
        $data = $request->validate([
            'q' => [
                'bail', 'required', 'string',
                // Bytes that are not UTF-8 would fail in the query and the excerpt.
                fn($attribute, $value, $fail) => mb_check_encoding($value, 'UTF-8') ?: $fail('The :attribute must be valid UTF-8 text.'),
                'min:' . ChapterSearch::MIN_LENGTH, 'max:' . self::MAX_LENGTH,
            ],
            'novel_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1|max:' . self::MAX_PAGE,
        ]);
        $q = trim($data['q']);
        $page = (int) ($data['page'] ?? 1);

        $found = $search->page($q, (int) ($data['novel_id'] ?? 0), $page, ['novel_id', ...Presenter::chapterColumns()]);
        $chapters = $found['hits']->pluck('chapter');
        $readState->load($chapters);
        $novels = Presenter::loadNovels($chapters->pluck('novel_id')->unique()->values()->all());

        return response()->json([
            'query' => $q,
            'page' => $page,
            'has_more' => $found['has_more'],
            'results' => $found['hits']->map(fn(array $hit) => [
                'chapter' => ['novel_id' => (int) $hit['chapter']->novel_id] + Presenter::chapterSummary($hit['chapter']),
                'novel' => static::novel($novels->get($hit['chapter']->novel_id)),
                'excerpt' => $hit['excerpt'],
                'matches' => ChapterSearch::matches($hit['excerpt'], $q),
            ])->all(),
        ]);
    }

    /** The summary's fields a result row shows. */
    private static function novel(Novel $novel): array
    {
        return [
            'id' => (int) $novel->id,
            'name' => $novel->name,
            'author' => $novel->author ?: null,
            'medium' => (string) ($novel->medium ?: Novel::MEDIUM_NOVEL),
            'cover_url' => Presenter::url($novel->coverUrl('md')),
        ];
    }
}
