<?php

namespace App\Scraping;

use App\Console\Commands\ChapterScraper;
use App\Console\Commands\NovelScraper;
use App\Http\Helpers\CacheHelper;
use App\MangaAlternate;
use App\MangaAlternateSearch;
use App\Novel;
use App\NovelChapter;
use App\Services\Requests\RequestSearch;
use App\Services\SourceHealth;
use App\Sources\Source;
use App\Sources\SourceResolver;
use App\Sources\SuwayomiSource;
use Carbon\Carbon;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Re-homing a manga or comic whose series address died (`php artisan
 * manga:rehome`, hourly). A site that changes its series addresses (MangaFire:
 * /title/92kk8-naruto → /title/l33-narutoo) leaves the series' address
 * answering nothing: its table of contents comes back empty run after run.
 * Never a text novel or a book: two translations cannot be matched by
 * chapter number (MangaFallback's rule).
 *
 * 1. Candidates (candidatesQuery()): a manga or comic, not deleted, not
 *    completed (status 0, the TOC sweep's), not paused, whose TOC came back
 *    empty (NovelScraper::EMPTY_TOC_ISSUE, the last TOC issue: a shrink or a
 *    partial walk is not a dead address) at least
 *    novarr.manga.rehome_after_toc_failures runs in a row, and not looked up
 *    within novarr.manga.rehome_search_days (novels.rehome_checked_at).
 *
 * 2. Where it looks, in order: the series' own source (the same Suwayomi
 *    source / source key: a new address on the same site), then the other
 *    installed sources in MangaFallback's order (searchSources(), a mirror
 *    family's other members standing in when its best-placed member has no
 *    such series: standIns()). The titles, search queries, exact title rule,
 *    colored rule and comic year rule are MangaFallback's. Wanted titles: the
 *    Novarr name, novels.alternative_titles, the titles cached in
 *    manga_alternate_searches.source_titles, reader requests' titles, and the
 *    title the dead address still reports from the source's own database
 *    (SuwayomiSource::seriesTitles() is answered from Suwayomi's database,
 *    without the failing chapter fetch).
 *
 * 3. The gate (carriesChapters(), sameChapterList()): a candidate is taken
 *    only when its chapter list was fetched, is not empty and carries the
 *    series' chapters — it lists at least COVERAGE of the series' distinct
 *    numbered chapters (non-deleted rows, number > 0) and its highest number
 *    is not below the series' highest. Its title must match exactly, OR, on
 *    the series' OWN source only, it has the "same chapter list": the series
 *    has at least LIST_MIN_CHAPTERS numbered chapters, the candidate lists at
 *    least LIST_COVERAGE of them and the series has at least LIST_SHARE of
 *    the candidate's numbers — and exactly one hit of that source's search
 *    passes (two: none is taken). Of several exact hits that pass, the one
 *    whose count of numbers is closest to the series' is taken. Per series
 *    per run at most MAX_TOCS chapter lists are fetched on its own source,
 *    and at most MAX_TOCS more across all the other sources together (each
 *    one makes the site answer): the own site's other titles never use up
 *    the other sources' share. The first source in order with an accepted
 *    candidate wins.
 *
 * 4. The move (move()): translator_url and source_ref point at the new
 *    address; the old one is kept in novels.rehomed_from (rehomed_at,
 *    rehomed_note). The chapter rows are matched to the new list by chapter
 *    number (a chapter 0 only when each side has exactly one) and their url
 *    updated; then the list is synced as a TOC run would (new chapters
 *    added) with NovelScraper's $neverReset: a move never
 *    resets a downloaded chapter, never purges pages and never queues a
 *    re-download, whatever the series' size. Rows the new list does not have
 *    keep their url and state. TOC health is recorded healthy (the new list
 *    is the new baseline), the TOC fingerprint and full-walk marker are
 *    cleared (the next TOC run walks the whole list) and the series' manga
 *    fallback alternates are forgotten (the new home may be one of them).
 *
 * 5. Nothing found: rehome_checked_at is stamped and rehome_note says so
 *    ("Not found at a new address on MangaFire or on 7 other sources. Novarr
 *    looks again on 7 Dec 2026."; shown under the series' Needs attention
 *    row); nothing else changes. When the series' own source could not be
 *    asked at all (the server is down), nothing is stamped: the next run
 *    tries again. A dry run changes nothing and says what it would do.
 *
 * 6. One named source (`--novel= --source=`, by its name or its key; the own
 *    source, the others and the mirror stand-ins can be named): only that
 *    source is looked on, by the same gate, for at most MAX_TOCS chapter
 *    lists. When nothing is moved nothing is stamped: one source says
 *    nothing about the others.
 */
class SeriesRehome
{
    /**
     * Chapter lists fetched per series per run: this many on its own source,
     * and this many more across all the other sources together.
     */
    public const MAX_TOCS = 5;

    /** A run stops starting new series after this long. */
    public const MAX_MINUTES = 15;

    /** Share of the series' numbered chapters a candidate must list. */
    public const COVERAGE = 0.95;

    /** "Same chapter list" (own source, any title): the series' numbered chapters needed. */
    public const LIST_MIN_CHAPTERS = 30;

    /** … the share of them the candidate lists … */
    public const LIST_COVERAGE = 0.98;

    /** … and the share of the candidate's numbers the series has. */
    public const LIST_SHARE = 0.80;

    private bool $dryRun = false;

    /** @var \Closure(string): void|null */
    private ?\Closure $output = null;

    private ?float $deadline = null;

    public function __construct(private MangaFallback $fallback)
    {
    }

    // ---- Configuration -------------------------------------------------------

    public static function enabled(): bool
    {
        return (bool) config('novarr.manga.rehome_enabled', true);
    }

    public static function afterTocFailures(): int
    {
        return max(1, (int) config('novarr.manga.rehome_after_toc_failures', 2));
    }

    public static function searchDays(): int
    {
        return max(1, (int) config('novarr.manga.rehome_search_days', 7));
    }

    // ---- Candidates ------------------------------------------------------------

    /**
     * Series whose address looks dead (see the class doc). $novelId limits
     * it to one; $ignoreWait also takes a series looked up recently (a run
     * for one series by hand).
     */
    public static function candidatesQuery(?int $novelId = null, bool $ignoreWait = false)
    {
        return Novel::query()->paged()
            ->where('status', 0)
            ->whereNull('paused_at')
            ->where('toc_failures', '>=', self::afterTocFailures())
            ->where('last_toc_issue', NovelScraper::EMPTY_TOC_ISSUE)
            ->when($novelId !== null, fn($q) => $q->where('id', $novelId))
            ->when(!$ignoreWait, fn($q) => $q->where(fn($w) => $w->whereNull('rehome_checked_at')
                ->orWhere('rehome_checked_at', '<=', Carbon::now()->subDays(self::searchDays()))))
            ->orderBy('id');
    }

    // ---- Run -------------------------------------------------------------------

    /**
     * One run over every candidate (or $novelId). Returns counts.
     *
     * @param  \Closure(string): void|null  $output  a line for the console
     * @param  string|null  $onlySource  look only on this source (its name or key); '' is none given
     * @return array{novels: int, moved: int, not_found: int}
     */
    public function run(?int $novelId = null, bool $dryRun = false, ?\Closure $output = null, ?string $onlySource = null): array
    {
        $this->dryRun = $dryRun;
        $this->output = $output;
        $onlySource = $onlySource === '' ? null : $onlySource;
        $this->deadline = microtime(true) + 60 * self::MAX_MINUTES;
        $stats = ['novels' => 0, 'moved' => 0, 'not_found' => 0];

        $novels = self::candidatesQuery($novelId, $novelId !== null)->get();
        if ($novels->isEmpty()) {
            $this->say($novelId !== null
                ? 'Nothing to do: the series is not a manga or comic whose chapter list has come back empty '
                    . self::afterTocFailures() . '+ runs in a row (or it is paused).'
                : 'Nothing to do: no manga or comic address looks dead.');

            return $stats;
        }

        foreach ($novels as $novel) {
            if (microtime(true) >= $this->deadline) {
                $this->note('Time budget used up; the rest waits for the next run.');
                break;
            }
            $stats['novels']++;
            $lock = $dryRun ? null : ChapterScraper::novelLock((int) $novel->id);
            if ($lock !== null && !$lock->get()) {
                $this->note("{$novel->name}: another download of this series is running; skipped.");
                continue;
            }
            try {
                $outcome = $this->processNovel($novel, $onlySource);
                if ($outcome === 'moved') {
                    $stats['moved']++;
                } elseif ($outcome === 'not_found') {
                    $stats['not_found']++;
                }
            } catch (\Throwable $e) {
                Log::error("Series re-home: {$novel->name} (ID {$novel->id}) failed: " . $e->getMessage());
                $this->say("  ✗ {$novel->name}: " . $e->getMessage());
            } finally {
                $lock?->release();
            }
        }

        if (!$dryRun && $stats['novels'] > 0) {
            Cache::forget('dashboard_attention');
        }

        return $stats;
    }

    /** 'moved', 'not_found' or 'skipped' (nothing concluded: looked up again next run). */
    private function processNovel(Novel $novel, ?string $onlySource = null): string
    {
        $ours = self::numberKeys(NovelChapter::where('novel_id', $novel->id)->where('chapter', '>', 0)->pluck('chapter')->all());
        $this->note("{$novel->name}: its address answers no chapters ({$novel->toc_failures} runs); " . count($ours) . ' numbered chapters to match.');

        [$ownKey, $ownSource] = $this->ownSource($novel);
        $ownName = $ownSource !== null ? self::sourceName($ownSource, (string) $ownKey) : null;
        if ($ours === []) {
            // Nothing to check a candidate's chapters against.
            if ($onlySource !== null) {
                $this->say("  {$novel->name}: it has no numbered chapters to match a new address by.");

                return 'skipped';
            }

            return $this->notFound($novel, $ownName, 0, 'it has no numbered chapters to match a new address by');
        }

        // A named source is found before anything is asked about the series.
        $named = null;
        if ($onlySource !== null) {
            $named = $this->namedSource($novel, $onlySource, $ownKey, $ownSource);
            if ($named === null) {
                return 'skipped';
            }
        }

        $sourceTitles = $this->sourceTitles($novel);
        $wantedTitles = MangaFallback::wantedTitles($novel, $sourceTitles);
        $comic = $novel->isComic();
        $match = [
            'wanted' => MangaFallback::titleKeys($wantedTitles, $comic),
            'colored' => MangaFallback::isColored(implode(' ', $wantedTitles)),
            'comic' => $comic,
            'year' => $comic ? MangaFallback::comicYear($novel, $wantedTitles) : null,
            'queries' => MangaFallback::searchQueries($novel, $sourceTitles),
            'medium' => $comic ? Novel::MEDIUM_COMIC : Novel::MEDIUM_MANGA,
        ];
        $budget = self::MAX_TOCS;

        // Only the named source; nothing is stamped when it has no match.
        if ($named !== null) {
            [$key, $source] = $named;
            $own = $ownSource !== null && $key === (string) $ownKey;
            $found = $this->searchSource($novel, $key, $source, $own, $match, $ours, $budget);
            if (is_array($found)) {
                return $this->move($novel, $found, $ownName, $own);
            }
            if ($found === null) {
                $this->say("  {$novel->name}: nothing to move to on " . self::sourceName($source, $key) . '.');
            }

            return 'skipped';
        }

        // 1. The own source: a new address on the same site.
        $ownAsked = $ownSource === null;
        if ($ownSource !== null) {
            $found = $this->searchSource($novel, (string) $ownKey, $ownSource, true, $match, $ours, $budget);
            $ownAsked = $found !== false;
            if (is_array($found)) {
                return $this->move($novel, $found, $ownName, true);
            }
        }

        // 2. The other sources, MangaFallback's order (mirror stand-ins included),
        //    with chapter lists of their own: the own site may have used all of its.
        $budget = self::MAX_TOCS;
        $others = 0;
        $standIns = $this->fallback->standIns($novel);
        foreach ($this->fallback->searchSources($novel) as $key => $source) {
            if ($budget <= 0 || microtime(true) >= $this->deadline) {
                $this->note('  chapter-list budget (' . self::MAX_TOCS . ') or time used up; the other sources wait for the next look-up.');
                break;
            }
            $found = $this->searchSource($novel, (string) $key, $source, false, $match, $ours, $budget);
            if ($found !== false) {
                $others++;
            }
            if ($found === null) {
                foreach ($standIns[$key] ?? [] as $standInKey => $standIn) {
                    if ($budget <= 0) {
                        break;
                    }
                    $found = $this->searchSource($novel, (string) $standInKey, $standIn, false, $match, $ours, $budget);
                    if (is_array($found)) {
                        break;
                    }
                }
            }
            if (is_array($found)) {
                return $this->move($novel, $found, $ownName, false);
            }
        }

        if (!$ownAsked) {
            // The own source could not be searched (its server is down): nothing concluded.
            $this->note("  {$novel->name}: " . ($ownName ?? 'its source') . ' could not be searched; tried again next run.');

            return 'skipped';
        }

        return $this->notFound($novel, $ownName, $others);
    }

    /**
     * Search one source for the series. The accepted candidate as ['url',
     * 'title', 'rows', 'source', 'key', 'how' (title | chapters)], null when
     * none passes, false when the source could not be asked.
     */
    private function searchSource(Novel $novel, string $key, Source $source, bool $own, array $match, array $ours, int &$budget): array|null|false
    {
        $exact = [];
        $others = [];
        $answered = false;
        foreach ($match['queries'] as $query) {
            $items = RequestSearch::ask($source, $key, $query);
            if ($items === null) {
                continue;
            }
            $answered = true;
            foreach ($items as $item) {
                $url = (string) ($item['url'] ?? '');
                $name = (string) ($item['name'] ?? '');
                if ($url === '' || isset($exact[$url]) || isset($others[$url]) || MangaFallback::isOwnSeries($novel, $source, $url)) {
                    continue;
                }
                if (MangaFallback::matchesTitles($item, $match['wanted'], $match['colored'], $match['comic'], $match['year'])) {
                    $exact[$url] = $name;
                } elseif ($own
                    && ($match['colored'] || !MangaFallback::isColored($name))
                    && (!$match['comic'] || MangaFallback::comicYearsAgree($match['year'], $name))) {
                    // Another title on the series' own site: only its chapter list can tell.
                    $others[$url] = $name;
                }
            }
        }
        $label = self::sourceName($source, $key);
        if (!$answered) {
            $this->note("  {$label}: could not be searched.");

            return false;
        }

        $passing = [];
        foreach (array_slice($exact, 0, MangaFallback::MAX_EXACT_TOCS, true) as $url => $title) {
            if ($budget <= 0) {
                break;
            }
            $rows = $this->chapterList($url, $title, $match['medium'], $budget);
            $theirs = self::numberKeys(array_column($rows ?? [], 'chapter'));
            if ($rows !== null && self::carriesChapters($ours, $theirs)) {
                $passing[] = ['url' => $url, 'title' => $title, 'rows' => $rows, 'numbers' => count($theirs)];
            } else {
                $this->note("  {$label}: \"{$title}\" " . ($rows === null ? 'lists no chapters' : 'does not carry the series\' chapters (' . self::coverageText($ours, $theirs) . ')') . '.');
            }
        }
        if ($passing !== []) {
            usort($passing, fn($a, $b) => abs($a['numbers'] - count($ours)) <=> abs($b['numbers'] - count($ours)));

            return $passing[0] + ['source' => $source, 'key' => $key, 'how' => 'title'];
        }

        if (!$own || count($ours) < self::LIST_MIN_CHAPTERS || $others === []) {
            if ($exact === [] && $others === []) {
                $this->note("  {$label}: no such series.");
            }

            return null;
        }

        // The own site under another title: the same chapter list, and only one hit with it.
        $passing = [];
        foreach ($others as $url => $title) {
            if ($budget <= 0) {
                break;
            }
            $rows = $this->chapterList($url, $title, $match['medium'], $budget);
            if ($rows !== null && self::sameChapterList($ours, self::numberKeys(array_column($rows, 'chapter')))) {
                $passing[] = ['url' => $url, 'title' => $title, 'rows' => $rows];
            }
        }
        if (count($passing) === 1) {
            return $passing[0] + ['source' => $source, 'key' => $key, 'how' => 'chapters'];
        }
        $this->note(count($passing) > 1
            ? "  {$label}: " . count($passing) . ' series there have the same chapter list (' . implode(', ', array_map(fn($p) => "\"{$p['title']}\"", $passing)) . '); none is taken.'
            : "  {$label}: no series there has the same chapter list.");

        return null;
    }

    /** A candidate's chapter list (counted against $budget); null when it could not be had or is empty. */
    private function chapterList(string $url, string $title, string $medium, int &$budget): ?array
    {
        $budget--;
        try {
            $source = SourceResolver::forUrl($url);
        } catch (\Throwable $e) {
            return null;
        }

        return $this->fallback->fetchToc($source, $url, $title, $medium);
    }

    /**
     * Move the series to its new address (see the class doc, 4.). Dry run:
     * only says so.
     */
    private function move(Novel $novel, array $found, ?string $ownName, bool $own): string
    {
        $from = $ownName ?? 'its old source';
        $to = $own ? "{$from} (new address)" : self::sourceName($found['source'], $found['key']);
        $how = $found['how'] === 'title' ? 'same title' : 'same chapter list';
        $line = "{$novel->name}: " . ($this->dryRun ? 'would move' : 'moved') . " from {$novel->translator_url} ({$from}) to {$found['url']} ({$to}: \"{$found['title']}\", "
            . count($found['rows']) . " chapters, {$how})";
        if ($this->dryRun) {
            $this->say("  {$line}");

            return 'moved';
        }

        $old = (string) $novel->translator_url;
        $now = Carbon::now();
        // The Suwayomi source behind the new address (the download lane); none for a direct source.
        $ref = $found['source'] instanceof SuwayomiSource
            ? ($found['source']->sourceId() ?? ($own ? $novel->source_ref : null))
            : null;
        $scraper = new NovelScraper();
        $scraper->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        $relinked = 0;
        $counts = null;
        DB::transaction(function () use ($novel, $found, $old, $now, $ref, $from, $to, $scraper, &$relinked, &$counts) {
            $novel->forceFill([
                'translator_url' => $found['url'],
                'source_ref' => $ref,
                'rehomed_from' => $old,
                'rehomed_at' => $now,
                'rehomed_note' => mb_substr("Moved from {$from} to {$to} on " . MangaFallback::dateText($now), 0, 255),
                'rehome_checked_at' => $now,
                'rehome_note' => null,
                // The next TOC run walks the whole new list; the new list is the new baseline.
                'toc_fingerprint' => null,
                'toc_full_walk_at' => null,
                'last_toc_count' => null,
            ])->saveQuietly();

            $relinked = self::relinkChapters($novel, $found['rows']);
            // New chapters the new address has are added; nothing is ever reset.
            $counts = $scraper->syncTableOfContents($novel, $found['rows'], false, true);
            $scraper->recordTocHealth($novel, count($found['rows']) - (int) $counts['skipped']);
        });

        // The fallback searches afresh: the new home may be one of its alternates.
        MangaAlternate::where('novel_id', $novel->id)->delete();
        MangaAlternateSearch::where('novel_id', $novel->id)->delete();
        CacheHelper::clearNovelCache((int) $novel->id);

        $this->say("  ✓ {$line}; {$relinked} chapter rows moved to the new address, {$counts['created']} new.");
        Log::info("Series re-home: {$line}; {$relinked} chapter rows relinked, {$counts['created']} new, none reset.");

        return 'moved';
    }

    /**
     * Point the series' numbered chapter rows at the new list's chapter of
     * the same number (each new chapter once, rows by id); a chapter 0 only
     * when each side has exactly one. Only the url changes: status, pages
     * and page_count stay as they are. Rows the new list does not have keep
     * their url. Returns the rows changed.
     */
    public static function relinkChapters(Novel $novel, array $rows): int
    {
        $byNumber = [];
        foreach ($rows as $row) {
            $raw = $row['chapter'] ?? null;
            if (is_numeric($raw) && (float) $raw > 0 && !empty($row['url'])) {
                $byNumber[self::numberKey((float) $raw)] ??= (string) $row['url'];
            }
        }

        // Number 0 (a prologue, a oneshot) names nothing on its own: matched
        // only when each side has exactly one such chapter.
        $zeros = array_values(array_filter($rows, fn($row) => is_numeric($row['chapter'] ?? null) && (float) $row['chapter'] == 0.0 && !empty($row['url'])));
        $ourZeros = NovelChapter::where('novel_id', $novel->id)->where('chapter', 0)->limit(2)->pluck('id');
        $zeroUrl = count($zeros) === 1 && $ourZeros->count() === 1 ? (string) $zeros[0]['url'] : null;

        $used = [];
        $changed = 0;
        $chapters = NovelChapter::where('novel_id', $novel->id)->where('chapter', $zeroUrl !== null ? '>=' : '>', 0)->orderBy('id')->toBase()->get(['id', 'chapter', 'url']);
        foreach ($chapters as $chapter) {
            $url = (float) $chapter->chapter == 0.0 ? $zeroUrl : ($byNumber[self::numberKey((float) $chapter->chapter)] ?? null);
            if ($url === null || isset($used[$url])) {
                continue;
            }
            $used[$url] = true;
            if ((string) $chapter->url !== $url) {
                // A plain column update: no model event, nothing else touched.
                NovelChapter::query()->toBase()->where('id', $chapter->id)->update(['url' => $url]);
                $changed++;
            }
        }

        return $changed;
    }

    /** Nothing found: stamp the look-up and say so (dry run: only say so). */
    private function notFound(Novel $novel, ?string $ownName, int $others, ?string $why = null): string
    {
        $next = Carbon::now()->addDays(self::searchDays());
        $message = $why !== null
            ? 'Not looked up at a new address: ' . $why . '. Novarr looks again on ' . MangaFallback::dateText($next) . '.'
            : self::notFoundMessage($ownName, $others, $next);
        if ($this->dryRun) {
            $this->say("  {$novel->name}: nothing to move to. {$message}");

            return 'not_found';
        }

        $novel->forceFill(['rehome_checked_at' => Carbon::now(), 'rehome_note' => mb_substr($message, 0, 255)])->saveQuietly();
        $this->note("  {$novel->name}: {$message}");

        return 'not_found';
    }

    /**
     * "Not found at a new address on MangaFire or on 7 other sources. Novarr
     * looks again on 7 Dec 2026." Pure but for the app timezone.
     */
    public static function notFoundMessage(?string $ownName, int $others, Carbon $next): string
    {
        $othersText = $others === 1 ? '1 other source' : "{$others} other sources";
        $where = match (true) {
            $ownName !== null && $others > 0 => "on {$ownName} or on {$othersText}",
            $ownName !== null => "on {$ownName}",
            default => "on {$othersText}",
        };

        return "Not found at a new address {$where}. Novarr looks again on " . MangaFallback::dateText($next) . '.';
    }

    // ---- The gate (pure) ----------------------------------------------------------

    /** Distinct chapter numbers > 0 as comparable keys. Pure. */
    public static function numberKeys(array $numbers): array
    {
        $keys = [];
        foreach ($numbers as $n) {
            if (is_numeric($n) && (float) $n > 0) {
                $keys[self::numberKey((float) $n)] = true;
            }
        }

        return array_keys($keys);
    }

    private static function numberKey(float $n): string
    {
        return number_format($n, 3, '.', '');
    }

    /** Does a candidate's list ($theirs) carry the series' chapters ($ours)? Keys from numberKeys(). Pure. */
    public static function carriesChapters(array $ours, array $theirs): bool
    {
        if ($ours === [] || $theirs === []) {
            return false;
        }
        $shared = count(array_intersect($ours, $theirs));

        return $shared >= self::COVERAGE * count($ours)
            && max(array_map('floatval', $theirs)) >= max(array_map('floatval', $ours)) - MangaFallback::NUMBER_EPSILON;
    }

    /** The "same chapter list" rule (any title, own source only): see the class doc. Pure. */
    public static function sameChapterList(array $ours, array $theirs): bool
    {
        if (count($ours) < self::LIST_MIN_CHAPTERS || !self::carriesChapters($ours, $theirs)) {
            return false;
        }
        $shared = count(array_intersect($ours, $theirs));

        return $shared >= self::LIST_COVERAGE * count($ours) && $shared >= self::LIST_SHARE * count($theirs);
    }

    private static function coverageText(array $ours, array $theirs): string
    {
        $shared = count(array_intersect($ours, $theirs));
        $max = $theirs === [] ? '-' : MangaFallback::numberText(max(array_map('floatval', $theirs)));

        return "{$shared} of " . count($ours) . " numbers, up to {$max}";
    }

    // ---- Sources -------------------------------------------------------------------

    /**
     * The series' own source as [key, Source] (the Discover entry of its
     * Suwayomi source, or the registered source), [key, null] when it has
     * none that can search. Overridable for tests.
     *
     * @return array{0: ?string, 1: ?Source}
     */
    protected function ownSource(Novel $novel): array
    {
        try {
            $key = SourceHealth::keyForNovel($novel);
            $source = SourceResolver::get($key);
        } catch (\Throwable $e) {
            Log::info("Series re-home: the own source of {$novel->name} could not be had: " . $e->getMessage());

            return [null, null];
        }
        if ($source === null || !in_array('search', $source->discoverLists(), true)) {
            return [$key, null];
        }

        return [$key, $source];
    }

    /**
     * The source called $wanted (its key, or its name in any case) as
     * [key, Source]: the own source first, then the other sources in order,
     * then the mirror stand-ins. Null when none is; says which there are.
     *
     * @return array{0: string, 1: Source}|null
     */
    private function namedSource(Novel $novel, string $wanted, ?string $ownKey, ?Source $ownSource): ?array
    {
        $sources = $ownSource !== null ? [(string) $ownKey => $ownSource] : [];
        $sources += $this->fallback->searchSources($novel);
        foreach ($this->fallback->standIns($novel) as $members) {
            $sources += $members;
        }

        $wantedText = trim($wanted);
        $names = [];
        foreach ($sources as $key => $source) {
            $name = self::sourceName($source, (string) $key);
            if ((string) $key === $wantedText || mb_strtolower(trim($name)) === mb_strtolower($wantedText)) {
                return [(string) $key, $source];
            }
            $names[] = $name;
        }
        $this->say("  {$novel->name}: no installed source is called \"{$wanted}\". Installed: " . implode(', ', $names) . '.');

        return null;
    }

    /**
     * The titles the series is known by besides its name: the title its own
     * source still reports for the dead address (from the source's database,
     * no chapter fetch), the fallback's cached source titles, and
     * novels.alternative_titles. The first is what MangaFallback::searchQueries()
     * searches beside the name.
     */
    private function sourceTitles(Novel $novel): array
    {
        $titles = (array) ($this->fallback->ownSourceTitles($novel) ?? []);
        $cached = MangaAlternateSearch::where('novel_id', $novel->id)->value('source_titles');
        $cached = is_string($cached) ? json_decode($cached, true) : $cached;
        $titles = array_merge($titles, is_array($cached) ? $cached : [], (array) ($novel->alternative_titles ?? []));

        return array_values(array_unique(array_filter(array_map(fn($t) => is_scalar($t) ? trim((string) $t) : '', $titles), fn($t) => $t !== '')));
    }

    /** "MangaFire": a Suwayomi entry's own name, else the Discover label without its medium. */
    private static function sourceName(Source $source, string $key): string
    {
        if ($source instanceof SuwayomiSource && $source->sourceName() !== null) {
            return $source->sourceName();
        }

        return MangaFallback::displayName($source, $key);
    }

    // ---- Views -------------------------------------------------------------------

    /**
     * The move's line for the series page and the Health notes, or null
     * when the series was never moved.
     */
    public static function movedNote(Novel $novel): ?string
    {
        return $novel->rehomed_at !== null && filled($novel->rehomed_note) ? (string) $novel->rehomed_note : null;
    }

    // ---- Output --------------------------------------------------------------------

    private function say(string $line): void
    {
        if ($this->output !== null) {
            ($this->output)($line);
        }
    }

    private function note(string $line): void
    {
        Log::info('Series re-home: ' . trim($line));
        $this->say($line);
    }
}
