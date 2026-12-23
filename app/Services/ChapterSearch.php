<?php

namespace App\Services;

use App\NovelChapter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Full-text search in downloaded chapters (label, then text): the one query
 * behind the website's /search and GET /api/v1/search, so both find the same
 * chapters in the same order with the same excerpts.
 */
class ChapterSearch
{
    /** Chapter hits per page. */
    public const PER_PAGE = 40;

    /** Characters a query needs (trimmed) before anything is searched. */
    public const MIN_LENGTH = 2;

    /** Characters of raw chapter HTML fetched around the match for a snippet. */
    private const EXCERPT_BEFORE = 80;
    private const EXCERPT_LENGTH = 300;

    /**
     * One page of chapters matching $q (trimmed, MIN_LENGTH or longer), in
     * the whole library or in one novel ($novelId, 0 = all). Chapters whose
     * novel is gone are left out of the hits.
     *
     * @param  array  $columns  chapter columns the caller shows (Eloquent select()); id and novel_id are needed
     * @return array{ids: int[], hits: Collection<int, array{chapter: NovelChapter, excerpt: string}>, has_more: bool}
     *         ids: the page's hits, plus one more when another page follows
     */
    public function page(string $q, int $novelId, int $page, array $columns = ['id', 'novel_id', 'chapter', 'book', 'label']): array
    {
        // Ids for this page (plus one, to know whether a next page exists):
        // label hits first, then text hits, each from its own index. No
        // COUNT(*): an exact total over a common word cost 15 s on production.
        $ids = self::mergeHitIds(
            self::labelHitsQuery($q, $novelId, $page * self::PER_PAGE + 1)->pluck('novel_chapters.id')->all(),
            self::contentHitsQuery($q, $novelId, $page * self::PER_PAGE + 1)->pluck('chapter_texts.novel_chapter_id')->all(),
            $page,
            self::PER_PAGE
        );
        $pageIds = array_slice($ids, 0, self::PER_PAGE);

        // Slim rows, no chapter bodies: the snippet is cut in SQL.
        $chapters = $pageIds === [] ? collect() : NovelChapter::with('novel:id,name')
            ->whereIn('id', $pageIds)
            ->select($columns)
            ->get()
            ->keyBy('id');
        $excerpts = $pageIds === [] ? collect() : self::snippetQuery($pageIds, self::needles($q))
            ->get()
            ->keyBy('novel_chapter_id');

        $hits = collect($pageIds)
            ->map(fn($id) => $chapters->get($id))
            ->filter(fn(?NovelChapter $c) => $c !== null && $c->novel !== null)
            ->map(function (NovelChapter $c) use ($q, $excerpts) {
                $row = $excerpts->get($c->id);

                return [
                    'chapter' => $c,
                    'excerpt' => $row ? self::cleanSnippet((string) $row->excerpt, (int) $row->excerpt_start, $q) : '',
                ];
            })
            ->values();

        return ['ids' => $ids, 'hits' => $hits, 'has_more' => count($ids) > self::PER_PAGE];
    }

    /**
     * Where $q appears in a cleaned excerpt, in order and never overlapping:
     * every occurrence of the whole query, else (FULLTEXT also finds chapters
     * with only some of the words) of its words as whole words, else of its
     * words anywhere. Empty when only the label matched. Offsets and lengths
     * are UTF-16 code units, how Kotlin and NSString index a string: an emoji
     * is 2.
     *
     * @return list<array{start: int, length: int}>
     */
    public static function matches(string $excerpt, string $q): array
    {
        $words = array_map(fn($w) => preg_quote($w, '/'), array_slice(self::needles($q), 1) ?: [$q]);
        // Longest first, so "sword" is not cut short by "sw".
        usort($words, fn($a, $b) => strlen($b) <=> strlen($a));
        $anyWord = implode('|', $words);

        foreach ([
            '/' . preg_quote($q, '/') . '/iu',
            '/(?<![\p{L}\p{N}])(?:' . $anyWord . ')(?![\p{L}\p{N}])/iu',
            '/' . $anyWord . '/iu',
        ] as $pattern) {
            if (preg_match_all($pattern, $excerpt, $found, PREG_OFFSET_CAPTURE)) {
                return array_map(fn(array $m) => [
                    // PCRE offsets are bytes.
                    'start' => self::utf16Length(substr($excerpt, 0, $m[1])),
                    'length' => self::utf16Length($m[0]),
                ], $found[0]);
            }
        }

        return [];
    }

    private static function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Whether the default (or named) connection searches with FULLTEXT. */
    private static function usesFullText(?string $connection = null): bool
    {
        return in_array(DB::connection($connection)->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Ids of readable chapters (downloaded, not blacklisted, not deleted,
     * optionally in one novel) whose label matches, at most $limit.
     * MySQL/MariaDB, whole library: MATCH(label) on ftx_chapter_label;
     * within one novel, and on other drivers, a literal LIKE in reading order.
     */
    public static function labelHitsQuery(string $q, int $novelId, int $limit, ?string $connection = null)
    {
        $fullText = self::usesFullText($connection) && !$novelId;

        return NovelChapter::on($connection)
            ->select('novel_chapters.id')
            ->where('novel_chapters.status', 1)
            ->where('novel_chapters.blacklist', 0)
            ->when($novelId, fn($w) => $w->where('novel_chapters.novel_id', $novelId))
            ->when($fullText,
                fn($w) => $w->whereFullText('novel_chapters.label', $q),
                fn($w) => $w->whereRaw("novel_chapters.label LIKE ? ESCAPE '!'", ['%' . self::escapeLike($q) . '%'])
                    ->orderBy('novel_chapters.novel_id')->orderBy('novel_chapters.book')
                    ->orderBy('novel_chapters.chapter')->orderBy('novel_chapters.id'))
            ->limit($limit);
    }

    /**
     * Ids of readable chapters whose text matches, at most $limit. Driven
     * from chapter_texts (MATCH(content) on ftx_chapter_text) and joined to
     * novel_chapters so the chapter filters, including the novel scope, are
     * applied before the LIMIT: one novel's hits are never cut off by
     * another's.
     */
    public static function contentHitsQuery(string $q, int $novelId, int $limit, ?string $connection = null)
    {
        // Within one novel the FULLTEXT index is the wrong driver: it walks
        // every match in the library looking for this novel's (17 s on
        // production for a small novel with few hits). A LIKE over just that
        // novel's chapters is bounded by the novel's size (about 0.1 s
        // typically, 2 s for a 7,600-chapter novel with no match).
        $fullText = self::usesFullText($connection) && !$novelId;

        return DB::connection($connection)->table('chapter_texts')
            ->join('novel_chapters', 'novel_chapters.id', '=', 'chapter_texts.novel_chapter_id')
            ->select('chapter_texts.novel_chapter_id')
            ->where('novel_chapters.status', 1)
            ->where('novel_chapters.blacklist', 0)
            ->whereNull('novel_chapters.deleted_at')
            ->when($novelId, fn($w) => $w->where('novel_chapters.novel_id', $novelId))
            ->when($fullText,
                fn($w) => $w->whereFullText('chapter_texts.content', $q),
                fn($w) => $w->whereRaw("chapter_texts.content LIKE ? ESCAPE '!'", ['%' . self::escapeLike($q) . '%'])
                    ->orderBy('novel_chapters.novel_id')->orderBy('novel_chapters.book')
                    ->orderBy('novel_chapters.chapter')->orderBy('novel_chapters.id'))
            ->limit($limit);
    }

    /**
     * The ids for one page plus one more when a next page exists: label
     * hits first, then text hits, duplicates dropped (first position wins).
     *
     * @param  int[]  $labelIds
     * @param  int[]  $contentIds
     * @return int[]
     */
    public static function mergeHitIds(array $labelIds, array $contentIds, int $page, int $perPage): array
    {
        $merged = array_values(array_unique(array_map('intval', array_merge($labelIds, $contentIds))));

        return array_slice($merged, (max(1, $page) - 1) * $perPage, $perPage + 1);
    }

    /**
     * What a snippet is centred on, in order of preference: the whole query,
     * then each of its words (≤ 5). FULLTEXT can match a word the literal
     * phrase never appears as, so the first word found wins.
     *
     * @return string[]
     */
    public static function needles(string $q): array
    {
        $words = array_slice(preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY), 0, 5);

        return array_values(array_unique(array_filter([$q, ...$words], fn($w) => $w !== '')));
    }

    /**
     * A raw-HTML excerpt per chapter: EXCERPT_LENGTH characters starting
     * EXCERPT_BEFORE before the first needle found, or the start of the text
     * when none is (LOCATE/INSTR return 0, COALESCE falls through to 1).
     * Selects novel_chapter_id, excerpt and excerpt_start (1-based).
     *
     * @param  int[]  $ids
     * @param  string[]  $needles
     */
    public static function snippetQuery(array $ids, array $needles, ?string $connection = null)
    {
        $fullText = self::usesFullText($connection);
        // MySQL/MariaDB LOCATE follows the column's (case-insensitive)
        // collation; SQLite's INSTR is case-sensitive, so compare lowered.
        $locate = $fullText ? 'NULLIF(LOCATE(?, content), 0)' : 'NULLIF(INSTR(LOWER(content), LOWER(?)), 0)';
        $greatest = $fullText ? 'GREATEST' : 'MAX';
        $start = sprintf('%s(COALESCE(%s, 1) - %d, 1)',
            $greatest,
            implode(', ', array_fill(0, count($needles), $locate)),
            self::EXCERPT_BEFORE);
        $substr = $fullText ? 'SUBSTRING' : 'SUBSTR';

        return DB::connection($connection)->table('chapter_texts')
            ->select('novel_chapter_id')
            ->selectRaw("{$substr}(content, {$start}, " . self::EXCERPT_LENGTH . ') as excerpt', $needles)
            ->selectRaw("{$start} as excerpt_start", $needles)
            ->whereIn('novel_chapter_id', $ids);
    }

    /**
     * A short plain-text snippet from a raw-HTML excerpt that began at
     * character $start of the chapter: tag fragments cut by the excerpt
     * edges are dropped, tags stripped, entities decoded (the stored text
     * is already HTML, so "&#039;" must become "'" before the view escapes
     * it once), whitespace collapsed, and the text trimmed to about 200
     * characters around the first match. Plain text only; the view escapes it.
     */
    public static function cleanSnippet(string $html, int $start, string $q): string
    {
        if ($start > 1) {
            // Started inside a tag ("lass=\"x\">text") or an entity ("quot;").
            $html = preg_replace(['/^[^<>]*>/', '/^[a-z0-9#]{1,10};/i'], '', $html, 1);
        }
        // Ends inside an entity ("&am"); an unclosed "<p cla" goes with strip_tags.
        $html = preg_replace('/&[a-z0-9#]{0,10}$/i', '', $html);

        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
        if ($text === '') {
            return '';
        }

        $pos = false;
        foreach (self::needles($q) as $needle) {
            if (($pos = mb_stripos($text, $needle)) !== false) {
                break;
            }
        }
        $lead = $start > 1 ? '… ' : '';
        if ($pos === false) {
            return $lead . Str::limit($text, 160);
        }

        $from = max(0, $pos - 60);

        return ($lead !== '' || $from > 0 ? '… ' : '') . mb_substr($text, $from, 200) . ' …';
    }

    /**
     * Literal LIKE: "100%" must match the text "100%", not everything.
     * "!" is the escape character because MariaDB and SQLite disagree on how
     * a backslash must be written inside ESCAPE '…' (a backslash broke search
     * on production with a syntax error).
     */
    public static function escapeLike(string $q): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
    }
}
