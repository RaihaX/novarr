<?php

namespace App\Http\Controllers;

use App\Novel;
use App\NovelChapter;
use App\Enums\NovelState;
use App\Http\Helpers\CacheHelper;
use App\ReadingList;
use App\Services\NovelHealth;
use App\Services\ReadingLists;
use App\Services\ReadState;
use App\Services\ResumePoint;
use App\Support\AuthMode;
use App\Support\CurrentReader;
use App\Support\SourceLabel;
use App\User;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

class HomeController extends Controller
{
    /** Reading pace for minutes-left; the reader uses the same figure (chapters/show WPM). */
    public const WPM = 230;

    /** How far back "New chapters" looks. */
    public const NEW_CHAPTER_DAYS = 7;

    /** Covers on Home's "Want to read" shelf (web and API); the page has them all. */
    public const WANT_TO_READ_SHELF = 12;

    /** Covers on Home's "Favourites" shelf (web); the page has them all. */
    public const FAVOURITES_SHELF = 12;

    /** Audiobooks on Home's Continue listening. */
    public const CONTINUE_LISTENING_SHELF = 6;

    /** Covers per category on Home's "summary of the categories". */
    public const CATEGORY_SHELF = 12;

    // Stateless (the reader is resolved per call), so safe to hold here even
    // though Octane keeps controller instances across requests.
    public function __construct(private ReadState $readState, private ResumePoint $resumePoint)
    {
    }

    /**
     * GET / — the "Now reading" home: the current book as a hero beside a
     * status card (needs attention, downloaded today, queued, scheduler), the
     * next six in-progress novels, and new chapters split into novels you are
     * reading and novels not started yet. The ops tables live on /activity
     * (ActivityController).
     */
    public function index(NovelHealth $health)
    {
        // Stall detection runs a few queries per pending novel — the scheduler
        // re-warms this every 5 minutes (see routes/console.php), so a page
        // hit should never pay for it. TTL is longer than the warm interval.
        // Library status (attention, downloads, scheduler) is the admin's:
        // a reader's Home never computes or carries it.
        $admin = \Illuminate\Support\Facades\Gate::allows('admin');
        $attention = $admin ? Cache::remember('dashboard_attention', 900, fn() => $health->needingAttention()) : [];
        $attentionIds = array_fill_keys(array_column($attention, 'id'), true);

        // Novels snoozed out of Needs attention stay visible as one muted
        // line (uncached: a snooze must show immediately).
        $snoozed = $admin ? $health->snoozed() : collect();

        // First item is the hero; the next six fill the Continue row.
        $continue = $this->continueShelf();
        $counts = $this->readingCounts(array_map(fn($item) => $item['novel']->id, $continue));

        $hero = isset($continue[0]) ? $this->hero($continue[0], $counts, $attentionIds) : null;

        $shelf = array_map(function (array $item) use ($counts) {
            $c = $counts[$item['novel']->id] ?? ['total' => 0, 'read' => 0, 'unread' => 0];
            $total = max((int) $item['novel']->last_toc_count, $c['total']);

            return $item + [
                'percent' => $total > 0 ? (int) min(100, round($c['read'] / $total * 100)) : 0,
                'unread' => $c['unread'],
                'manga' => $item['novel']->isManga(),
                'page_text' => $item['novel']->hasPages() ? self::pageText($item['next'], (bool) $item['resume']) : null,
            ];
        }, array_slice($continue, 1, 6));

        // New chapters, split by whether you have started the novel.
        $newReading = [];
        $newFresh = [];
        foreach ($this->newChapterGroups($continue) as $g) {
            if ($g['reading']) {
                $newReading[] = $g;
            } else {
                $newFresh[] = $g;
            }
        }

        // Every list of the reader in their order, one statement: the
        // built-in shelves and the categories summary are read from it.
        $lists = \App\Services\ReadingLists::inOrder($this->readState->userId());
        $categories = $this->categoryShelves($lists);
        $categoriesFirst = $categories !== [] || $lists->whereNull('kind')->isNotEmpty();

        return view('home', [
            'hero' => $hero,
            'shelf' => $shelf,
            // Both built-in lists' shelves, and which of them the reader took off Home.
            ...$this->builtInShelves($lists),
            'hidden_shelves' => static::hiddenShelves($lists),
            // The "Create your first category" card: until the reader has a
            // category, unless they hid it (the account is read only then).
            'category_prompt' => !$categoriesFirst && app(CurrentReader::class)->user()->showsCategoryPrompt(),
            // Categories first (docs/plans/categories-and-home.md): one row per
            // visible, non-empty category. Until the reader has a category
            // with a series in it, Home keeps its old layout (first run).
            'categories' => $categories,
            'categories_first' => $categoriesFirst,
            // Audiobooks the reader is part way through (Api\V1\AudiobookController::continueShelf()).
            'continue_listening' => \App\Http\Controllers\Api\V1\AudiobookController::continueShelf(
                app(\App\Audiobooks\ListeningProgress::class),
                $this->readState->userId(),
                self::CONTINUE_LISTENING_SHELF
            ),
            'new_reading' => $newReading,
            'new_fresh' => $newFresh,
            'strip' => $admin ? $this->statusStrip(count($attention)) : null,
            'attention' => $attention,
            'snoozed' => $snoozed,
        ]);
    }

    /**
     * The current reader's Continue items (hero first, then the shelf),
     * cached briefly per reader: a download makes every reader's stale, a
     * read only the reader's (CacheHelper).
     */
    public function continueShelf(): array
    {
        $userId = $this->readState->userId();

        return CacheHelper::rememberForReader(
            CacheHelper::dashboardContinueKey($userId),
            CacheHelper::epoch(),
            60,
            fn() => $this->continueReading(8, $userId)
        );
    }

    /**
     * Home's "New chapters" groups (newChapters(), cached), each flagged
     * `reading`. A novel that is also on the Continue shelf ($continue, from
     * continueReading()) takes the shelf's chapter (fresher than the
     * expires-only New chapters cache; both come from ResumePoint), so the
     * two never disagree; its cover comes from the shelf's already-loaded
     * novel (no extra query).
     */
    public function newChapterGroups(array $continue): array
    {
        $onShelf = [];
        foreach ($continue as $item) {
            $onShelf[$item['novel']->id] = $item;
        }

        // Per reader (the `reading` flag and read-from are theirs); expires only.
        $userId = $this->readState->userId();
        $out = [];
        foreach (Cache::remember(CacheHelper::dashboardNewChaptersKey($userId), 60, fn() => $this->newChapters(10, $userId)) as $g) {
            // ?? false: an entry cached by the previous release has no flag.
            $g['reading'] = (bool) ($g['reading'] ?? false);
            if ($g['reading'] && ($item = $onShelf[$g['novel_id']] ?? null)) {
                $g['read_from_id'] = $item['next']->id;
                $g['read_from'] = (float) $item['next']->chapter;
                $g['novel'] = $item['novel'];
            }
            $out[] = $g;
        }

        return $out;
    }

    /**
     * Library-wide counts, cached briefly (NovelController forgets the key on
     * writes). Shared by Home's status card and the Activity page.
     *
     * @return array{active:int, completed:int, pending:int, downloaded_today:int, today:int}
     */
    public static function stats(): array
    {
        return Cache::remember('dashboard_stats', 60, function () {
            // Active / completed per library (Novels, Manga): Activity links
            // each figure to the library that lists exactly those series.
            $byMedium = [];
            foreach ([Novel::MEDIUM_NOVEL, Novel::MEDIUM_MANGA] as $medium) {
                $byMedium[$medium] = ['active' => 0, 'completed' => 0];
            }
            $rows = Novel::query()
                ->selectRaw('medium, SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) as active,
                    SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as completed')
                ->groupBy('medium')
                ->toBase()
                ->get();
            foreach ($rows as $row) {
                $medium = $row->medium === Novel::MEDIUM_MANGA ? Novel::MEDIUM_MANGA : Novel::MEDIUM_NOVEL;
                $byMedium[$medium]['active'] += (int) $row->active;
                $byMedium[$medium]['completed'] += (int) $row->completed;
            }

            // Rolling 24 hours (Activity's "/ 24H" chip) and since local
            // midnight (the strip's "chapters today") in one pass: midnight
            // today always falls inside the last 24 hours.
            $downloads = NovelChapter::where('status', 1)
                ->where('download_date', '>=', now()->subDay())
                ->selectRaw('COUNT(*) as downloaded_today,
                    SUM(CASE WHEN download_date >= ? THEN 1 ELSE 0 END) as today', [today()])
                ->toBase()
                ->first();

            return [
                'active' => array_sum(array_column($byMedium, 'active')),
                'completed' => array_sum(array_column($byMedium, 'completed')),
                'by_medium' => $byMedium,
                'pending' => NovelChapter::where('status', 0)->where('blacklist', 0)->count(),
                'downloaded_today' => (int) ($downloads->downloaded_today ?? 0),
                'today' => (int) ($downloads->today ?? 0),
            ];
        });
    }

    /**
     * The status card's numbers: scheduler heartbeat (read-only — the same cache key
     * and 3-minute staleness rule as SystemHealthController), queue depth,
     * attention count and chapters downloaded today.
     */
    private function statusStrip(int $attentionCount): array
    {
        $lastRun = Cache::get('scheduler_last_run');
        $lastRunAt = $lastRun ? Carbon::parse($lastRun) : null;

        // "Queue" means what it means on Activity: chapters waiting to be
        // downloaded. Background jobs on the worker queue are a different,
        // usually empty, number — shown only when something is running.
        try {
            $jobs = array_sum(array_map(fn($queue) => (int) Queue::size($queue), \App\Services\BackgroundHealth::queues()));
        } catch (\Throwable $e) {
            report($e);
            $jobs = null; // backend unreachable: shown as "—", not as an empty queue
        }

        $stats = static::stats();

        return [
            'scheduler_last_run' => $lastRunAt,
            'scheduler_ok' => $lastRunAt !== null && !$lastRunAt->lt(now()->subMinutes(3)),
            'queue' => (int) ($stats['pending'] ?? 0),
            'jobs' => $jobs,
            'attention' => $attentionCount,
            'today' => $stats['today'] ?? 0,
        ];
    }

    /**
     * Per-novel chapter counts for the hero and the Continue row: total
     * (non-blacklisted) and downloaded in one grouped query, the reader's
     * read counts in another (ReadState::readCounts()); unread = downloaded
     * minus downloaded-and-read.
     *
     * @param  int[]  $novelIds
     * @return array<int, array{total:int, read:int, unread:int}>
     */
    private function readingCounts(array $novelIds): array
    {
        if ($novelIds === []) {
            return [];
        }

        $reads = $this->readState->readCounts($novelIds);

        return NovelChapter::whereIn('novel_id', $novelIds)
            ->where('blacklist', 0)
            ->selectRaw('novel_id, COUNT(*) as total,
                SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as downloaded')
            ->groupBy('novel_id')
            ->get()
            ->mapWithKeys(fn($row) => [(int) $row->novel_id => [
                'total' => (int) $row->total,
                'read' => $reads[(int) $row->novel_id]['read'] ?? 0,
                'unread' => (int) $row->downloaded - ($reads[(int) $row->novel_id]['read_downloaded'] ?? 0),
            ]])
            ->all();
    }

    /**
     * Everything the hero renders for the current book: position in the
     * novel (ranked like the reader's kicker), minutes left in the chapter
     * (words / WPM, scaled by the reader's synced position — the reader's own
     * formula), and the novel's status word.
     */
    private function hero(array $item, array $counts, array $attentionIds): array
    {
        $novel = $item['novel'];
        // The cached item carries a slim column set; the position query needs
        // book/sort_key, and minutes-left the stored word count.
        $chapter = NovelChapter::leftJoin('chapter_texts', 'chapter_texts.novel_chapter_id', '=', 'novel_chapters.id')
            ->whereKey($item['next']->id)
            ->first([
                'novel_chapters.id', 'novel_chapters.novel_id', 'novel_chapters.chapter', 'novel_chapters.book',
                'novel_chapters.sort_key', 'novel_chapters.label', 'novel_chapters.page_count',
                'chapter_texts.word_count', 'chapter_texts.novel_chapter_id as text_id',
            ]) ?? $item['next'];
        if ($item['resume']) {
            // A resumed item carries the reader's state (continueReading()).
            $chapter->setReadState($item['next']->readState());
        }

        $rows = $counts[$novel->id]['total'] ?? 0;
        $total = max((int) $novel->last_toc_count, $rows);
        $index = NovelChapter::where('novel_id', $novel->id)
            ->where('blacklist', 0)
            ->relativeTo($chapter, '<=')
            ->count();

        $chapterPct = $item['resume'] ? (int) max(0, min(100, (int) $chapter->readProgress())) : 0;

        $words = (int) $chapter->word_count;
        if ($chapter->word_count === null && $chapter->text_id !== null) {
            // Not backfilled yet (chapters:word-counts): count the body.
            $words = \App\ChapterText::countWords(
                \App\ChapterText::whereKey($chapter->id)->value('content')
            );
        }
        $remaining = $words * (1 - $chapterPct / 100);
        $minutesLeft = $words > 0 ? max(1, (int) round($remaining / self::WPM)) : null;

        // Book progress: chapters behind this one plus the part of this one read.
        $bookPct = $total > 0
            ? (int) min(100, round((max(0, $index - 1) + $chapterPct / 100) / $total * 100))
            : 0;

        return [
            'novel' => $novel,
            'chapter' => $chapter,
            'resume' => (bool) $item['resume'],
            'index' => $index,
            'total' => $total,
            // Chapters after this one ("79 to go").
            'to_go' => max(0, $total - $index),
            'source' => SourceLabel::forNovel($novel),
            'chapter_percent' => $chapterPct,
            'book_percent' => $bookPct,
            'minutes_left' => $minutesLeft,
            'state' => NovelState::forNovel($novel, isset($attentionIds[$novel->id])),
            // Manga: where in the chapter, in pages ("Page 12 of 34").
            'manga' => $novel->isManga(),
            'page_text' => $novel->hasPages() ? self::pageText($chapter, (bool) $item['resume']) : null,
        ];
    }

    /**
     * A manga chapter's resume page — the manga reader's own mapping
     * (resources/js/manga-reader/logic.js percentToPage): progress 1–99 of
     * N pages is page max(1, min(N, round(progress / 100 × N))). Null when
     * there is no page count or nothing in progress.
     */
    public static function mangaPage($progress, $pageCount): ?int
    {
        $n = (int) $pageCount;
        $p = $progress === null ? null : (int) $progress;
        if ($n < 1 || $p === null || $p < 1 || $p > 99) {
            return null;
        }

        return max(1, min($n, (int) round($p / 100 * $n)));
    }

    /**
     * Continue-card text for a manga chapter: "Page 12 of 34" while in
     * progress, "34 pages" for one not started; null without a page count.
     */
    public static function pageText($chapter, bool $resume): ?string
    {
        $n = (int) ($chapter->page_count ?? 0);
        if ($n < 1) {
            return null;
        }
        $page = $resume ? self::mangaPage($chapter->readProgress(), $n) : null;

        return $page !== null
            ? 'Page ' . number_format($page) . ' of ' . number_format($n)
            : number_format($n) . ' ' . ($n === 1 ? 'page' : 'pages');
    }

    /**
     * Chapters indexed in the last NEW_CHAPTER_DAYS days, grouped by novel
     * (newest activity first): range, downloaded/queued split, whether any is
     * an author's note, whether you have started the novel, and where to read
     * from.
     *
     * Where to read from: in a novel you are reading, its resume point
     * (App\Services\ResumePoint — the same chapter Continue opens on every
     * device; none when caught up); in one you have not started, its first
     * downloaded real chapter (numbered 1 or later, not an author's note), so
     * "Start" never opens a chapter 0 notice when a chapter 1 is there. Both
     * kinds share ResumePoint's target statement (one member per novel); the
     * fallback query only runs for a not-started novel with no such chapter
     * downloaded.
     *
     * Statements: the grouped window aggregate, the novels (with an EXISTS
     * probe on chapter_reads (user_id, novel_id, read_at) for "started"),
     * ResumePoint's anchors and targets, and rarely the fallback.
     */
    private function newChapters(int $limit = 10, ?int $userId = null): array
    {
        $userId = $this->readState->userId($userId);

        $groups = NovelChapter::where('blacklist', 0)
            ->where('created_at', '>=', now()->subDays(self::NEW_CHAPTER_DAYS))
            ->selectRaw('novel_id, COUNT(*) as total,
                SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as downloaded,
                SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END) as notes,
                MIN(chapter) as first_chapter, MAX(chapter) as last_chapter,
                MAX(created_at) as latest', [NovelChapter::KIND_NOTE])
            ->groupBy('novel_id')
            ->orderByDesc('latest')
            ->limit($limit)
            ->get();

        if ($groups->isEmpty()) {
            return [];
        }

        // "Started" = the reader has read any chapter: a correlated EXISTS
        // per novel (at most $limit) that stops at its first row, folded into
        // the novels query.
        $novels = Novel::whereIn('id', $groups->pluck('novel_id')->all())
            ->select(['id', 'name', 'translator_url', 'source_ref', 'medium'])
            ->selectSub($this->readState->startedNovelSubquery($userId), 'is_reading')
            ->get()
            ->keyBy('id');

        $readingSet = $novels->filter(fn($n) => (bool) $n->is_reading)->map(fn() => true)->all();
        $columns = ['id', 'novel_id', 'chapter', 'kind'];

        // A not-started novel's "Start" prefers a real chapter.
        $points = $this->resumePoint->forNovels($novels->keys()->all(), $columns, $userId, false, fn($q) => self::realChapter($q));
        $readFrom = collect();
        foreach ($points as $novelId => $point) {
            if ($point['kind'] !== ResumePoint::START) {
                // Any reading activity (an app's part-read chapter included) is "reading".
                $readingSet[$novelId] = true;
            }
            if ($point['chapter'] !== null) {
                $readFrom->put($novelId, $point['chapter']);
            }
        }

        // Not started, and no real chapter downloaded yet (only a chapter 0
        // or a note): fall back to the first downloaded chapter.
        $unresolved = array_values(array_diff($novels->keys()->all(), array_keys($points)));
        if ($unresolved !== []) {
            $readFrom = $readFrom->union(NovelHealth::firstPerNovel($unresolved, fn($q) => $q
                ->where('status', 1)->where('blacklist', 0)
                ->select($columns)
                ->ordered()));
        }

        $out = [];
        foreach ($groups as $g) {
            $novel = $novels->get($g->novel_id);
            if (!$novel) {
                continue;
            }

            $first = $readFrom->get($novel->id);

            $out[] = [
                'novel_id' => $novel->id,
                'name' => $novel->name,
                // A comic's rows say "Issues 3 to 5" (LibraryMedium::unit()).
                'medium' => $novel->medium,
                'source' => SourceLabel::forNovel($novel),
                'reading' => isset($readingSet[$novel->id]),
                'total' => (int) $g->total,
                'downloaded' => (int) $g->downloaded,
                'queued' => (int) $g->total - (int) $g->downloaded,
                'notes' => (int) $g->notes,
                'first' => (float) $g->first_chapter,
                'last' => (float) $g->last_chapter,
                'read_from_id' => $first?->id,
                'read_from' => $first ? (float) $first->chapter : null,
            ];
        }

        return $out;
    }

    /**
     * Constrain to "real" chapters, where a not-started novel's "Start"
     * should open: numbered 1 or later and not an author's note.
     */
    private static function realChapter($query): void
    {
        $query->where('chapter', '>=', 1)
            ->where(fn($k) => $k->whereNull('kind')->orWhere('kind', '!=', NovelChapter::KIND_NOTE));
    }

    /**
     * GET /continue — the PWA "Continue Reading" shortcut. 302s to the same
     * resume point the dashboard's first Continue-reading card links to (the
     * most recently read novel's ResumePoint), or to the dashboard when
     * there is nothing to continue.
     */
    /**
     * GET /want-to-read — the reader's whole "Want to read" (the built-in
     * reading list), every medium, newest first, each marked Started once
     * the reader has begun it.
     */
    public function wantToRead()
    {
        return view('want-to-read', ['want_to_read' => $this->wantToReadShelf()]);
    }

    /**
     * The reader's "Want to read" with its novels (and covers), newest
     * first: the first $limit (null: all) and how many there are.
     *
     * @return array{count:int, items: list<array{novel: Novel, added_at: ?string, started: bool}>}
     */
    public function wantToReadShelf(?int $limit = null): array
    {
        return $this->builtInShelf(\App\ReadingList::KIND_WANT_TO_READ, $limit);
    }

    /**
     * GET /favourites — the reader's whole "Favourites" (the second built-in
     * reading list, the heart), every medium, newest first.
     */
    public function favourites()
    {
        return view('favourites', ['favourites' => $this->favouritesShelf()]);
    }

    /** The reader's "Favourites" with its novels (and covers), newest first: as wantToReadShelf(). */
    public function favouritesShelf(?int $limit = null): array
    {
        return $this->builtInShelf(\App\ReadingList::KIND_FAVOURITES, $limit);
    }

    /**
     * A built-in reading list of $kind with its novels (and covers), newest
     * first: the first $limit (null: all) and how many there are.
     *
     * @return array{count:int, items: list<array{novel: Novel, added_at: ?string, started: bool}>}
     */
    private function builtInShelf(string $kind, ?int $limit = null): array
    {
        return $this->withNovels(\App\Services\ReadingLists::itemsOfKind($this->readState->userId(), $kind, null, $limit));
    }

    /**
     * Home's two built-in shelves: ['favourites' => …, 'want_to_read' => …]
     * as favouritesShelf() / wantToReadShelf() with Home's limits, from the
     * reader's lists already read (ReadingLists::inOrder(); an unused one,
     * or one hidden on Home, costs nothing more and is empty).
     */
    private function builtInShelves($lists): array
    {
        $userId = $this->readState->userId();
        $byKind = $lists->whereNotNull('kind')->reject(fn(ReadingList $l) => (bool) $l->hidden_on_home)->keyBy('kind');
        $shelf = fn(string $kind, int $limit) => $this->withNovels(
            \App\Services\ReadingLists::itemsOfList($userId, $byKind->get($kind), null, $limit)
        );

        return [
            'want_to_read' => $shelf(\App\ReadingList::KIND_WANT_TO_READ, self::WANT_TO_READ_SHELF),
            'favourites' => $shelf(\App\ReadingList::KIND_FAVOURITES, self::FAVOURITES_SHELF),
        ];
    }

    /**
     * The built-in lists the reader took off Home (hidden_on_home), as a set
     * of kinds; one they never used is shown.
     *
     * @return array<string, true>
     */
    private static function hiddenShelves($lists): array
    {
        return $lists->whereNotNull('kind')
            ->filter(fn(ReadingList $l) => (bool) $l->hidden_on_home)
            ->mapWithKeys(fn(ReadingList $l) => [$l->kind => true])
            ->all();
    }

    /**
     * What $user has on Home, for the "Home" card (Account; Settings while
     * sign-in is off): the category suggestion and both built-in shelves.
     *
     * @return array{category_prompt: bool, want_to_read: bool, favourites: bool}
     */
    public static function preferences(User $user): array
    {
        $hidden = static::hiddenShelves(collect(ReadingLists::builtInListsOrNull((int) $user->id))->filter());

        return [
            'category_prompt' => $user->showsCategoryPrompt(),
            'want_to_read' => !isset($hidden[ReadingList::KIND_WANT_TO_READ]),
            'favourites' => !isset($hidden[ReadingList::KIND_FAVOURITES]),
        ];
    }

    /**
     * POST /home/preferences {category_prompt, want_to_read, favourites}: the
     * "Home" card's Save, each on = shown (an unticked box is not sent: off).
     * Works with sign-in off too (the owner), unlike the Account page. A
     * built-in list is made only to hide it: one never used is shown anyway.
     */
    public function updatePreferences(Request $request, CurrentReader $reader): RedirectResponse
    {
        $request->validate([
            'category_prompt' => 'nullable|boolean',
            'want_to_read' => 'nullable|boolean',
            'favourites' => 'nullable|boolean',
        ]);

        $user = $reader->user();
        $user->setCategoryPrompt($request->boolean('category_prompt'));
        foreach ([ReadingList::KIND_WANT_TO_READ, ReadingList::KIND_FAVOURITES] as $kind) {
            $show = $request->boolean($kind);
            $list = $show ? ReadingLists::builtInOrNull((int) $user->id, $kind) : ReadingLists::builtIn((int) $user->id, $kind);
            if ($list !== null) {
                ReadingLists::setHiddenOnHome($list, !$show);
            }
        }

        // The page with the card when the browser does not say where it was.
        return redirect()->back(302, [], route(AuthMode::required() ? 'account' : 'settings.index'))
            ->withFragment('home')
            ->with('status', 'Your Home choices are saved.');
    }

    /**
     * Home's categories: [{id, name, kind, count, items: [Novel]}] for each
     * category shown on Home (not hidden_on_home) that holds a series, in
     * the reader's order, newest CATEGORY_SHELF series each. Four
     * statements at most (counts, the newest per list, the novels and
     * their covers); none without categories.
     */
    private function categoryShelves($lists): array
    {
        $visible = $lists->reject(fn(\App\ReadingList $l) => (bool) $l->hidden_on_home)->values();
        $shelves = \App\Services\ReadingLists::shelves($visible, self::CATEGORY_SHELF);
        $ids = [];
        foreach ($shelves as $shelf) {
            array_push($ids, ...$shelf['novel_ids']);
        }
        $ids = array_values(array_unique($ids));
        $novels = $ids === [] ? collect() : Novel::with('file')->whereIn('id', $ids)->get()->keyBy('id');

        $out = [];
        foreach ($visible as $list) {
            $shelf = $shelves[(int) $list->id] ?? ['count' => 0, 'novel_ids' => []];
            $items = array_values(array_filter(array_map(fn(int $id) => $novels->get($id), $shelf['novel_ids'])));
            if ($shelf['count'] === 0 || $items === []) {
                continue;
            }
            $out[] = ['id' => (int) $list->id, 'name' => (string) $list->name, 'kind' => $list->kind, 'count' => $shelf['count'], 'items' => $items];
        }

        return $out;
    }

    /** A built-in shelf's items with their novels (and covers); gone ones dropped. */
    private function withNovels(array $shelf): array
    {
        $ids = array_column($shelf['items'], 'novel_id');
        $novels = $ids === [] ? collect() : Novel::with('file')->whereIn('id', $ids)->get()->keyBy('id');

        $items = [];
        foreach ($shelf['items'] as $item) {
            if ($novel = $novels->get($item['novel_id'])) {
                $items[] = ['novel' => $novel] + $item;
            }
        }

        return ['count' => $shelf['count'], 'items' => $items];
    }

    public function continue()
    {
        $first = $this->continueReading(8)[0] ?? null;

        return $first
            ? redirect()->route('chapters.show', $first['next']->id)
            : redirect()->route('home');
    }

    /**
     * Novels the reader (default: the current one) is partway through:
     * most recent reading activity first, each with its resume point
     * (App\Services\ResumePoint: the unfinished chapter last read, else the
     * first unread downloaded chapter after it). Skips novels they have
     * caught up on. A resumed item's chapter carries the reader's state
     * (NovelChapter::readState()).
     *
     * Statements: the candidates, the novels (+ covers), ResumePoint's
     * anchors and — unless every candidate resumes — its targets.
     */
    public function continueReading(int $limit = 8, ?int $userId = null): array
    {
        $userId = $this->readState->userId($userId);

        // Candidate novels, most recent activity first (ordered novel_id =>
        // last activity): ResumePoint's activity — a read mark or a position
        // on a chapter not read yet (the apps and the manga reader mark read
        // only at the end) — hand marks included: a series the reader only
        // marked ("Mark to here" after reading it elsewhere) is still one
        // they are following; ResumePoint then opens its first unread
        // chapter. The reader's chapter_reads rows (primary key prefix
        // user_id), each chapter by primary key.
        $activity = ResumePoint::activitySql('cr', withManual: true);
        $recent = $this->readState->join(
            NovelChapter::where('status', 1)->where('blacklist', 0),
            [],
            $userId,
            'inner'
        )
            ->whereRaw("({$activity}) IS NOT NULL")
            ->select('cr.novel_id as novel_id')
            ->selectRaw("MAX({$activity}) as last_read")
            ->groupBy('cr.novel_id')
            ->orderByDesc('last_read')
            ->limit($limit * 2) // over-fetch; some may be caught up
            ->toBase()
            ->pluck('last_read', 'novel_id');

        if ($recent->isEmpty()) {
            return [];
        }

        // Resolve every candidate novel (with its cover) in one query, with
        // only the columns the hero/shelf/state badge read — this lands in the
        // dashboard_continue cache, so no description/json.
        $novelIds = $recent->keys()->all();
        $novels = Novel::with('file')
            ->whereIn('id', $novelIds)
            ->get(['id', 'name', 'author', 'status', 'paused_at', 'last_toc_count', 'translator_url', 'source_ref', 'medium', 'origin', 'origin_language', 'origin_source', 'origin_confidence'])
            ->keyBy('id');

        // page_count lets the cards say "Page 12 of 34" for a manga.
        $points = $this->resumePoint->forNovels($novelIds, ['id', 'novel_id', 'chapter', 'book', 'label', 'page_count'], $userId);

        $items = [];
        foreach ($recent as $novelId => $lastRead) {
            $novel = $novels->get($novelId);
            $point = $points[(int) $novelId] ?? null;
            if (!$novel || $point === null || $point['chapter'] === null) {
                continue; // caught up — nothing to continue
            }

            $items[] = ['novel' => $novel, 'next' => $point['chapter'], 'resume' => $point['kind'] === ResumePoint::RESUME];

            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }
}
