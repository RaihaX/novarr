<?php

namespace App\Services;

use App\ApiToken;
use App\Audiobook;
use App\Audiobooks\ListeningProgress;
use App\Audiobooks\ListeningTime;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\NovelChapter;
use App\ReadingPosition;
use App\Support\CurrentReader;
use App\Support\DeviceDescription;
use App\Support\StatsMath;
use App\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Paginator as SimplePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What every account reads, for the admin's Readers pages (Tautulli-style):
 * who is reading right now, each reader's figures, what is popular, the
 * reading history (collapsed into sessions) and one reader's devices.
 *
 * Five media, in this order (MEDIA): web novels, books, manga, comics
 * (novels.medium, the unit is a chapter — an issue for comics) and
 * audiobooks (the unit is time listened). Every figure is split by medium
 * and every page can be narrowed to one (?medium=, normaliseMedium()).
 *
 * Everything is derived from existing tables, no schema of its own:
 *  - "activity" = chapter_reads rows with read_at set and bulk = false, on
 *    chapters that are not soft-deleted — the same rule as /stats
 *    (App\Services\ReaderStats). All-time totals include bulk rows;
 *  - "listening" = listening_activity rows (App\Audiobooks\ListeningTime:
 *    seconds per reader, day, hour and audiobook, in the app timezone like
 *    every other day here) of audiobooks that are not soft-deleted. Every
 *    listening duration here is real time (`seconds`: the time spent
 *    listening, so an hour at 1.8x covers 1.8 hours of the book), as on
 *    /stats; the book time beside it (audio_seconds) is not shown. A day
 *    with any listening (ReaderStats::STREAK_LISTEN_SECONDS) or any
 *    reading (App\Services\ReadingActivity: part of a chapter or a
 *    re-read too) is an active day (streaks, "active today"), as on
 *    /stats; for streaks,
 *    activity before StatsMath::STREAK_GRACE_HOURS (4 am) also counts for
 *    the day before (late-night grace);
 *  - "listening now" = an audiobook_progress row written in the last
 *    NOW_MINUTES; a "listening session" = a reader's consecutive hour
 *    buckets of one audiobook (listeningSessions()). Listening has no
 *    device or address per session (only the hourly seconds are kept);
 *  - "reading now" = a reading_positions row written in the last
 *    NOW_MINUTES (a little in the future counts too: clocks drift), whose
 *    chapter still exists; one per reader, their newest;
 *  - a "session" = a reader's consecutive reads of one series on one device
 *    with gaps of at most SESSION_GAP_MINUTES (sessions());
 *  - where a read came from: chapter_reads.ip / device / client / public,
 *    stamped when the chapter is marked read (App\Support\ReadingClient;
 *    empty on reads from before they were recorded), and the same on the
 *    reading position (device_name for the device). The address is cleared
 *    after novarr.auth_log_days by novarr:prune-auth-log.
 *
 * Every chapter_reads query is constrained by user_id (whereIn over the
 * accounts) plus a read_at range or IS NOT NULL, so the (user_id, read_at)
 * index serves it, and every listening_activity query by user_id (its
 * primary key's first column); the dashboard is a fixed number of grouped
 * queries whatever the number of readers or media (grouped by medium, not
 * run once per medium). Days use the app timezone and DATE(), as /stats
 * does (portable: sqlite and MariaDB).
 *
 * Highlights (bookmarks) are private to each reader and never read here.
 * Stateless (no current reader, no request): Octane-safe.
 */
class ReaderActivity
{
    /** A position this recent (minutes) means the reader is reading now. */
    public const NOW_MINUTES = 10;

    /** Reads of one series further apart than this (minutes) are separate sessions. */
    public const SESSION_GAP_MINUTES = 30;

    /** The dashboard's aggregates are cached this long (seconds). */
    public const CACHE_SECONDS = 60;

    /** Days in the dashboard's window (chart, 30-day figures, most popular). */
    public const WINDOW_DAYS = 30;

    /** Days of reads looked at for streaks (a longer streak counts as this long). */
    public const STREAK_DAYS = 400;

    public const POPULAR_LIMIT = 10;

    /** Recent activity: this many sessions, collapsed from at most RECENT_ROWS reads. */
    public const RECENT_SESSIONS = 15;

    public const RECENT_ROWS = 300;

    public const HISTORY_PER_PAGE = 100;

    /** Colours of the chart's series (CSS classes reader-series-1…N), cycled. */
    public const SERIES_COLOURS = 6;

    /** The audiobook "medium" (not a novels.medium value). */
    public const AUDIOBOOK = 'audiobook';

    /** Every medium, in the order the pages list them. */
    public const MEDIA = [Novel::MEDIUM_NOVEL, Novel::MEDIUM_BOOK, Novel::MEDIUM_MANGA, Novel::MEDIUM_COMIC, self::AUDIOBOOK];

    /** The media counted in chapters (issues for comics). */
    public const READING_MEDIA = [Novel::MEDIUM_NOVEL, Novel::MEDIUM_BOOK, Novel::MEDIUM_MANGA, Novel::MEDIUM_COMIC];

    /** Columns of a history row (historyQuery()), what sessions() reads. */
    private const ROW_COLUMNS = [
        'cr.user_id', 'cr.novel_id', 'cr.novel_chapter_id as chapter_id', 'cr.read_at', 'cr.bulk', 'cr.manual',
        'c.chapter', 'c.book', 'c.number', 'c.part', 'c.label', 'n.name as novel_name', 'n.medium',
        'cr.ip', 'cr.device', 'cr.client', 'cr.public',
    ];

    /** Columns of a listening history row (listenHistoryQuery()), what listeningSessions() reads. */
    private const LISTEN_COLUMNS = [
        'la.user_id', 'la.audiobook_id', 'la.day', 'la.hour', 'la.seconds',
        'a.title', 'a.novel_id', 'bn.name as book_name', 'p.updated_at as progress_at',
    ];

    // ---------------------------------------------------------------------
    // Media
    // ---------------------------------------------------------------------

    /** A ?medium= value: one of MEDIA, else null (= every medium). */
    public static function normaliseMedium(mixed $value): ?string
    {
        return is_string($value) && in_array($value, self::MEDIA, true) ? $value : null;
    }

    /** The medium's name, as /stats and the navigation say it ("Web novels", "Audiobooks"). */
    public static function mediumLabel(string $medium): string
    {
        return ReaderStats::MEDIUM_LABELS[$medium] ?? ucfirst($medium);
    }

    /** The reading medium of a novels.medium value (anything unknown is a web novel, as on /stats). */
    public static function mediumOf(?string $medium): string
    {
        return in_array($medium, [Novel::MEDIUM_MANGA, Novel::MEDIUM_BOOK, Novel::MEDIUM_COMIC], true) ? $medium : Novel::MEDIUM_NOVEL;
    }

    /** "chapter" / "chapters" / "issue" / "issues" for $n of a reading medium. */
    public static function unit(string $medium, int $n): string
    {
        $word = $medium === Novel::MEDIUM_COMIC ? 'issue' : 'chapter';

        return $n === 1 ? $word : $word . 's';
    }

    /** A figure in the medium's unit: time listened for audiobooks ("3 h 20 min"), else the count. */
    public static function figure(?string $medium, int $value): string
    {
        return $medium === self::AUDIOBOOK ? StatsMath::duration($value) : number_format($value);
    }

    /** CSS tone of a medium (the /stats legend dots: is-novel … is-audio). */
    public static function mediumTone(string $medium): string
    {
        return $medium === self::AUDIOBOOK ? 'is-audio' : 'is-' . $medium;
    }

    /**
     * Every account: the owner first, then by name (and id). Disabled
     * accounts included (the views mark them "Turned off").
     *
     * @return Collection<int, User>
     */
    public function accounts(): Collection
    {
        return User::query()
            ->orderByRaw('id = ? DESC', [CurrentReader::ownerId()])
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }

    /** CSS series class number (1…SERIES_COLOURS) of the account at $index in accounts(). */
    public static function seriesClass(int $index): string
    {
        return 'reader-series-' . (($index % self::SERIES_COLOURS) + 1);
    }

    // ---------------------------------------------------------------------
    // Reading now
    // ---------------------------------------------------------------------

    /**
     * Who is reading right now: at most one entry per reader (their newest
     * position), newest first. Each entry:
     *   user_id, user (User|null when $users is given), novel (Novel, cover
     *   relation loaded), chapter (NovelChapter), number (display chapter
     *   number, '' when none), progress (?int 0–100), device_name (?string),
     *   client (?string), ip (?string), public (bool), at (Carbon), minutes
     *   (int, never negative).
     * Three queries (positions, novels, chapters).
     *
     * @param  int[]|null  $userIds  limit to these readers (null = everyone)
     * @param  string|null  $medium  only this reading medium (audiobooks: nothing)
     * @return Collection<int, object>
     */
    public function readingNow(?array $userIds = null, ?string $medium = null): Collection
    {
        if ($userIds === [] || $medium === self::AUDIOBOOK) {
            return collect();
        }
        $since = now()->subMinutes(self::NOW_MINUTES);

        $positions = ReadingPosition::query()
            ->join('novel_chapters as c', 'c.id', '=', 'reading_positions.novel_chapter_id')
            ->whereColumn('c.novel_id', 'reading_positions.novel_id')
            ->whereNull('c.deleted_at')
            ->join('novels as n', 'n.id', '=', 'reading_positions.novel_id')
            ->whereNull('n.deleted_at')
            ->when($medium !== null, fn($q) => self::whereMedium($q, $medium))
            ->when($userIds !== null, fn($q) => $q->whereIn('reading_positions.user_id', $userIds))
            ->where('reading_positions.recorded_at', '>=', $since)
            ->orderByDesc('reading_positions.recorded_at')
            ->orderByDesc('reading_positions.id')
            ->get(['reading_positions.*'])
            ->unique('user_id')
            ->values();
        if ($positions->isEmpty()) {
            return collect();
        }

        $novels = Novel::with('file')->whereIn('id', $positions->pluck('novel_id')->unique())->get()->keyBy('id');
        $chapters = NovelChapter::whereIn('id', $positions->pluck('novel_chapter_id')->unique())
            ->get(['id', 'novel_id', 'chapter', 'book', 'number', 'part', 'label'])
            ->keyBy('id');

        return $positions->map(function (ReadingPosition $p) use ($novels, $chapters) {
            $novel = $novels->get($p->novel_id);
            $chapter = $chapters->get($p->novel_chapter_id);
            if ($novel === null || $chapter === null) {
                return null;
            }
            $at = $p->recorded_at;

            return (object) [
                'user_id' => (int) $p->user_id,
                'novel' => $novel,
                'chapter' => $chapter,
                'number' => $chapter->displayNumber(),
                'progress' => $p->progress === null ? null : (int) $p->progress,
                'device_name' => $p->device_name,
                'client' => $p->client,
                'ip' => $p->ip,
                'public' => (bool) $p->public,
                'at' => $at,
                // A position written slightly in the future is "now".
                'minutes' => max(0, (int) floor($at->diffInSeconds(now(), false) / 60)),
                'medium' => self::mediumOf($novel->medium),
            ];
        })->filter()->values();
    }

    /**
     * Who is listening right now: an audiobook_progress row written in the
     * last NOW_MINUTES, one per reader (their newest), newest first. Each:
     *   user_id, audiobook (Audiobook, novel.file loaded for the cover),
     *   title, position_ms, progress (?int 0–100), device_name, client, ip
     *   (?string), public (false: not recorded for listening), at (Carbon),
     *   minutes (int), medium 'audiobook'.
     * Two queries (progress rows, audiobooks).
     *
     * @param  int[]|null  $userIds  limit to these readers (null = everyone)
     * @param  string|null  $medium  a reading medium: nothing
     * @return Collection<int, object>
     */
    public function listeningNow(?array $userIds = null, ?string $medium = null): Collection
    {
        if ($userIds === [] || ($medium !== null && $medium !== self::AUDIOBOOK)) {
            return collect();
        }

        $rows = DB::table(ListeningProgress::TABLE . ' as p')
            ->join('audiobooks as a', 'a.id', '=', 'p.audiobook_id')
            ->whereNull('a.deleted_at')
            ->when($userIds !== null, fn($q) => $q->whereIn('p.user_id', $userIds))
            ->where('p.updated_at', '>=', now()->subMinutes(self::NOW_MINUTES))
            ->orderByDesc('p.updated_at')
            ->orderBy('p.audiobook_id')
            ->get(['p.user_id', 'p.audiobook_id', 'p.position_ms', 'p.device', 'p.client', 'p.ip', 'p.updated_at'])
            ->unique('user_id')
            ->values();
        if ($rows->isEmpty()) {
            return collect();
        }
        $books = Audiobook::with('novel.file')->whereIn('id', $rows->pluck('audiobook_id')->unique())->get()->keyBy('id');

        return $rows->map(function ($row) use ($books) {
            $book = $books->get($row->audiobook_id);
            if ($book === null) {
                return null;
            }
            $at = Carbon::parse($row->updated_at);
            $duration = (int) $book->duration_ms;

            return (object) [
                'user_id' => (int) $row->user_id,
                'audiobook' => $book,
                'title' => $book->displayTitle(),
                'position_ms' => (int) $row->position_ms,
                'progress' => $duration > 0 ? (int) min(100, round($row->position_ms / $duration * 100)) : null,
                'device_name' => $row->device !== null && $row->device !== '' ? (string) $row->device : null,
                'client' => $row->client !== null && $row->client !== '' ? (string) $row->client : null,
                'ip' => $row->ip !== null && $row->ip !== '' ? (string) $row->ip : null,
                'public' => false,
                'at' => $at,
                'minutes' => max(0, (int) floor($at->diffInSeconds(now(), false) / 60)),
                'medium' => self::AUDIOBOOK,
            ];
        })->filter()->values();
    }

    // ---------------------------------------------------------------------
    // Dashboard aggregates
    // ---------------------------------------------------------------------

    /**
     * The dashboard's figures for $userIds (default: every account) in the
     * $medium view (null = every medium; see normaliseMedium()), cached
     * CACHE_SECONDS under CacheHelper::readerActivityKey($medium) when for
     * everyone. Plain arrays only (cache-safe):
     *
     *   window_days  int
     *   medium       ?string  the view
     *   tiles        {active_today, accounts, today, week, month, listen_today, listen_week, listen_month}
     *                reading in chapters + issues (the view's reading media), listening in seconds
     *   media        [medium => {today, week, month, total, readers}] the view's media in MEDIA order;
     *                chapters / issues, seconds for audiobooks; readers = distinct accounts active in the window
     *   daily        list of {date 'Y-m-d', label 'j M', total, by: [user_id => chapters],
     *                listen_total, listen: [user_id => seconds]} oldest first
     *   readers      [user_id => {today, week, month, total, listen_today, listen_week, listen_month,
     *                listen_total, month_by_medium: [medium => n] (reading media used in the window),
     *                streak, last: ?{kind 'read'|'listen', medium, novel_id, novel_name, chapter_id,
     *                number, label, at 'Y-m-d H:i:s', device ?string, audiobook_id (listen)}}]
     *   popular      list of {novel_id, name, medium, readers, chapters, last_read 'Y-m-d H:i:s'} (top POPULAR_LIMIT)
     *   popular_listened  list of {audiobook_id, novel_id ?int, title, listeners, seconds, last_listened 'Y-m-d H:i:s'}
     *
     * A fixed number of grouped queries whatever the number of readers or
     * media: five on reading (per day × medium, all-time × medium, newest
     * read ×2, popular; plus one for readers who only opened chapters) and
     * four on listening (per day, all-time, newest, popular), each set only
     * when the view has that kind.
     *
     * @param  int[]|null  $userIds
     */
    public function overview(?array $userIds = null, ?string $medium = null): array
    {
        $medium = self::normaliseMedium($medium);
        if ($userIds !== null) {
            return $this->buildOverview(array_values(array_map('intval', $userIds)), $medium);
        }

        return Cache::remember(CacheHelper::readerActivityKey($medium), self::CACHE_SECONDS, fn() => $this->buildOverview(
            User::query()->pluck('id')->map(fn($id) => (int) $id)->all(),
            $medium
        ));
    }

    private function buildOverview(array $ids, ?string $medium): array
    {
        $days = self::WINDOW_DAYS;
        $today = now()->toDateString();
        $weekFrom = now()->subDays(6)->toDateString();
        $monthFrom = now()->subDays($days - 1)->toDateString();
        $streakFrom = now()->subDays(self::STREAK_DAYS - 1)->startOfDay();
        $reading = $medium !== self::AUDIOBOOK;
        $listening = $medium === null || $medium === self::AUDIOBOOK;
        $viewMedia = $medium === null ? self::MEDIA : [$medium];
        $audio = self::AUDIOBOOK;

        $readers = [];
        foreach ($ids as $id) {
            $readers[$id] = [
                'today' => 0, 'week' => 0, 'month' => 0, 'total' => 0,
                'listen_today' => 0, 'listen_week' => 0, 'listen_month' => 0, 'listen_total' => 0,
                'month_by_medium' => [], 'streak' => 0, 'last' => null,
            ];
        }
        $media = [];
        $mediaReaders = [];   // medium => [user_id => true], active in the window
        foreach ($viewMedia as $m) {
            $media[$m] = ['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0, 'readers' => 0];
            $mediaReaders[$m] = [];
        }
        $dates = [];       // user_id => [Y-m-d => true]: active days (streaks)
        $byDay = [];       // Y-m-d => [user_id => chapters]
        $listenByDay = []; // Y-m-d => [user_id => seconds]
        $popular = collect();
        $popularListened = collect();

        if ($reading && $ids !== []) {
            // 1. Activity per reader, day and medium over the streak window —
            // feeds the day / week / month figures, the chart, the media
            // and the streaks at once.
            $perDay = $this->withMedium($this->activityRows($ids, $streakFrom), $medium)
                ->selectRaw('cr.user_id, DATE(cr.read_at) as d, n.medium as medium, COUNT(*) as chapters')
                ->groupBy('cr.user_id', 'd', 'n.medium')
                ->get();

            foreach ($perDay as $row) {
                $uid = (int) $row->user_id;
                $d = (string) $row->d;
                $n = (int) $row->chapters;
                $m = self::mediumOf($row->medium);
                if (!isset($readers[$uid], $media[$m])) {
                    continue;
                }
                $dates[$uid][$d] = true;
                // ">= day" like /stats: a read stamped a little in the future is today's.
                if ($d >= $today) {
                    $readers[$uid]['today'] += $n;
                    $media[$m]['today'] += $n;
                }
                if ($d >= $weekFrom) {
                    $readers[$uid]['week'] += $n;
                    $media[$m]['week'] += $n;
                }
                if ($d >= $monthFrom) {
                    $readers[$uid]['month'] += $n;
                    $readers[$uid]['month_by_medium'][$m] = ($readers[$uid]['month_by_medium'][$m] ?? 0) + $n;
                    $media[$m]['month'] += $n;
                    $mediaReaders[$m][$uid] = true;
                    $key = $d > $today ? $today : $d;
                    $byDay[$key][$uid] = ($byDay[$key][$uid] ?? 0) + $n;
                }
            }

            // 2. All-time chapters per reader and medium (bulk marks included).
            $totals = $this->withMedium($this->readRows($ids), $medium)
                ->selectRaw('cr.user_id, n.medium as medium, COUNT(*) as chapters')
                ->groupBy('cr.user_id', 'n.medium')
                ->get();
            foreach ($totals as $row) {
                $uid = (int) $row->user_id;
                $m = self::mediumOf($row->medium);
                if (isset($readers[$uid], $media[$m])) {
                    $readers[$uid]['total'] += (int) $row->chapters;
                    $media[$m]['total'] += (int) $row->chapters;
                }
            }

            // 3 + 4. Each reader's newest activity read (the newest time per
            // reader, then the row(s) at that time; ties → lowest chapter id).
            // Series that were deleted are left out, as in the history.
            $newest = self::whereMedium($this->activityRows($ids)
                ->join('novels as n', 'n.id', '=', 'cr.novel_id')
                ->whereNull('n.deleted_at'), $medium)
                ->selectRaw('cr.user_id, MAX(cr.read_at) as last_at')
                ->groupBy('cr.user_id');
            $lastRows = self::whereMedium($this->activityRows($ids)
                ->joinSub($newest, 'l', fn($j) => $j->on('l.user_id', '=', 'cr.user_id')->on('l.last_at', '=', 'cr.read_at'))
                ->join('novels as n', 'n.id', '=', 'cr.novel_id')
                ->whereNull('n.deleted_at'), $medium)
                ->orderBy('c.id')
                ->get(['cr.user_id', 'cr.novel_id', 'cr.read_at', 'c.id as chapter_id', 'c.chapter', 'c.book', 'c.number', 'c.part', 'c.label', 'n.name as novel_name', 'n.medium', 'cr.device', 'cr.client']);
            foreach ($lastRows as $row) {
                $uid = (int) $row->user_id;
                if (!isset($readers[$uid]) || $readers[$uid]['last'] !== null) {
                    continue;
                }
                $readers[$uid]['last'] = [
                    'kind' => 'read',
                    'medium' => self::mediumOf($row->medium),
                    'novel_id' => (int) $row->novel_id,
                    'novel_name' => (string) $row->novel_name,
                    'chapter_id' => (int) $row->chapter_id,
                    'number' => self::chapterNumber($row),
                    'label' => (string) $row->label,
                    'at' => Carbon::parse($row->read_at)->format('Y-m-d H:i:s'),
                    'device' => self::deviceLabel($row),
                ];
            }

            // A reader who has opened chapters but finished none yet: the
            // newest chapter opened, with how far in (instead of "—").
            $unfinished = array_keys(array_filter($readers, fn($r) => $r['last'] === null));
            if ($unfinished !== []) {
                $opened = self::whereMedium(DB::table('chapter_reads as cr')
                    ->join('novel_chapters as c', 'c.id', '=', 'cr.novel_chapter_id')
                    ->join('novels as n', 'n.id', '=', 'cr.novel_id')
                    ->whereIn('cr.user_id', $unfinished)
                    ->whereNotNull('cr.progress_at')
                    ->whereNull('c.deleted_at')
                    ->whereNull('n.deleted_at'), $medium)
                    ->orderByDesc('cr.progress_at')
                    ->get(['cr.user_id', 'cr.novel_id', 'cr.progress', 'cr.progress_at', 'c.id as chapter_id', 'c.chapter', 'c.book', 'c.number', 'c.part', 'c.label', 'n.name as novel_name', 'n.medium', 'cr.device', 'cr.client']);
                foreach ($opened as $row) {
                    $uid = (int) $row->user_id;
                    if ($readers[$uid]['last'] !== null) {
                        continue;
                    }
                    $readers[$uid]['last'] = [
                        'kind' => 'read',
                        'medium' => self::mediumOf($row->medium),
                        'novel_id' => (int) $row->novel_id,
                        'novel_name' => (string) $row->novel_name,
                        'chapter_id' => (int) $row->chapter_id,
                        'number' => self::chapterNumber($row),
                        'label' => (string) $row->label,
                        'at' => Carbon::parse($row->progress_at)->format('Y-m-d H:i:s'),
                        'device' => self::deviceLabel($row),
                        'opened' => true,
                        'progress' => $row->progress !== null ? (int) $row->progress : null,
                    ];
                }
            }

            // 5. Most read in the window: distinct readers, then chapters.
            $popular = self::whereMedium($this->activityRows($ids, now()->subDays($days - 1)->startOfDay())
                ->join('novels as n', 'n.id', '=', 'cr.novel_id')
                ->whereNull('n.deleted_at'), $medium)
                ->groupBy('cr.novel_id', 'n.name', 'n.medium')
                ->selectRaw('cr.novel_id, n.name, n.medium, COUNT(DISTINCT cr.user_id) as readers, COUNT(*) as chapters, MAX(cr.read_at) as last_read')
                ->orderByDesc('readers')
                ->orderByDesc('chapters')
                ->orderBy('n.name')
                ->limit(self::POPULAR_LIMIT)
                ->get();
        }

        if ($listening && $ids !== []) {
            // 6. Listening per reader and day over the streak window.
            $perDayListen = $this->listenRows($ids, $streakFrom->toDateString())
                ->selectRaw('la.user_id, la.day as d, SUM(la.seconds) as seconds')
                ->groupBy('la.user_id', 'la.day')
                ->get();
            foreach ($perDayListen as $row) {
                $uid = (int) $row->user_id;
                $d = substr((string) $row->d, 0, 10);
                $s = (int) $row->seconds;
                if (!isset($readers[$uid]) || $s <= 0) {
                    continue;
                }
                if ($s >= ReaderStats::STREAK_LISTEN_SECONDS) {
                    $dates[$uid][$d] = true;
                }
                if ($d >= $today) {
                    $readers[$uid]['listen_today'] += $s;
                    $media[$audio]['today'] += $s;
                }
                if ($d >= $weekFrom) {
                    $readers[$uid]['listen_week'] += $s;
                    $media[$audio]['week'] += $s;
                }
                if ($d >= $monthFrom) {
                    $readers[$uid]['listen_month'] += $s;
                    $media[$audio]['month'] += $s;
                    $mediaReaders[$audio][$uid] = true;
                    $key = $d > $today ? $today : $d;
                    $listenByDay[$key][$uid] = ($listenByDay[$key][$uid] ?? 0) + $s;
                }
            }

            // 7. All-time listening per reader.
            $listenTotals = $this->listenRows($ids)
                ->selectRaw('la.user_id, SUM(la.seconds) as seconds')
                ->groupBy('la.user_id')
                ->pluck('seconds', 'user_id');
            foreach ($listenTotals as $uid => $s) {
                if (isset($readers[(int) $uid])) {
                    $readers[(int) $uid]['listen_total'] = (int) $s;
                    $media[$audio]['total'] += (int) $s;
                }
            }

            // 8. Each listener's newest hour (their newest day, then its
            // latest hour); it is their last activity when newer than their
            // last read.
            $newestDay = $this->listenRows($ids)
                ->selectRaw('la.user_id, MAX(la.day) as last_day')
                ->groupBy('la.user_id');
            $lastListens = $this->listenRows($ids)
                ->joinSub($newestDay, 'l', fn($j) => $j->on('l.user_id', '=', 'la.user_id')->on('l.last_day', '=', 'la.day'))
                ->leftJoin('novels as bn', 'bn.id', '=', 'a.novel_id')
                ->leftJoin(ListeningProgress::TABLE . ' as p', fn($j) => $j->on('p.user_id', '=', 'la.user_id')->on('p.audiobook_id', '=', 'la.audiobook_id'))
                ->orderByDesc('la.hour')
                ->orderBy('la.audiobook_id')
                ->get(['la.user_id', 'la.audiobook_id', 'la.day', 'la.hour', 'a.title', 'a.novel_id', 'bn.name as book_name', 'p.updated_at as progress_at', 'p.device', 'p.client']);
            $seen = [];
            foreach ($lastListens as $row) {
                $uid = (int) $row->user_id;
                if (!isset($readers[$uid]) || isset($seen[$uid])) {
                    continue;
                }
                $seen[$uid] = true;
                $at = self::bucketEnd((string) $row->day, (int) $row->hour, $row->progress_at)->format('Y-m-d H:i:s');
                $current = $readers[$uid]['last'];
                if ($current !== null && $current['at'] >= $at) {
                    continue;
                }
                $readers[$uid]['last'] = [
                    'kind' => 'listen',
                    'medium' => $audio,
                    'audiobook_id' => (int) $row->audiobook_id,
                    'novel_id' => $row->novel_id === null ? null : (int) $row->novel_id,
                    'novel_name' => self::bookTitle($row),
                    'chapter_id' => null,
                    'number' => '',
                    'label' => '',
                    'at' => $at,
                    'device' => self::deviceLabel($row),
                ];
            }

            // 9. Most listened in the window: distinct listeners, then time.
            $popularListened = $this->listenRows($ids, $monthFrom)
                ->leftJoin('novels as bn', 'bn.id', '=', 'a.novel_id')
                ->leftJoin(ListeningProgress::TABLE . ' as p', fn($j) => $j->on('p.user_id', '=', 'la.user_id')->on('p.audiobook_id', '=', 'la.audiobook_id'))
                ->groupBy('la.audiobook_id', 'a.title', 'a.novel_id', 'bn.name')
                ->selectRaw('la.audiobook_id, a.title, a.novel_id, bn.name as book_name, COUNT(DISTINCT la.user_id) as listeners, SUM(la.seconds) as seconds, MAX(la.day) as last_day, MAX(p.updated_at) as progress_at')
                ->orderByDesc('listeners')
                ->orderByDesc('seconds')
                ->orderBy('a.title')
                ->limit(self::POPULAR_LIMIT)
                ->get();
        }

        // Late-night grace, as /stats (StatsMath::STREAK_GRACE_HOURS): a read
        // or a minute of listening before 4 am also keeps the previous day's
        // streak. Streaks only; the day figures above stay on the clock.
        $early = [];
        if ($reading && $ids !== []) {
            $earlyReads = $this->withMedium($this->activityRows($ids, $streakFrom), $medium)
                ->whereTime('cr.read_at', '<', StatsMath::graceTime())
                ->selectRaw('DISTINCT cr.user_id, DATE(cr.read_at) as d')
                ->get();
            foreach ($earlyReads as $row) {
                $early[(int) $row->user_id][] = (string) $row->d;
            }
        }
        if ($listening && $ids !== []) {
            $earlyListens = $this->listenRows($ids, $streakFrom->toDateString())
                ->where('la.hour', '<', StatsMath::STREAK_GRACE_HOURS)
                ->selectRaw('la.user_id, la.day as d')
                ->groupBy('la.user_id', 'la.day')
                ->havingRaw('SUM(la.seconds) >= ?', [ReaderStats::STREAK_LISTEN_SECONDS])
                ->get();
            foreach ($earlyListens as $row) {
                $early[(int) $row->user_id][] = substr((string) $row->d, 0, 10);
            }
        }
        // Any reading, not only finished chapters (ReadingActivity: part of
        // a chapter, a re-read), is an active day for streaks, as on /stats.
        $readToday = [];
        if ($reading && $ids !== []) {
            $readingDays = self::whereMedium(ReadingActivity::rows($ids, $streakFrom->toDateString())
                ->join('novels as n', 'n.id', '=', 'ra.novel_id')
                ->whereNull('n.deleted_at'), $medium)
                ->selectRaw('ra.user_id, ra.day as d, MIN(ra.hour) as first_hour')
                ->groupBy('ra.user_id', 'ra.day')
                ->get();
            foreach ($readingDays as $row) {
                $uid = (int) $row->user_id;
                $d = substr((string) $row->d, 0, 10);
                if (!isset($readers[$uid])) {
                    continue;
                }
                $dates[$uid][$d] = true;
                if ((int) $row->first_hour < StatsMath::STREAK_GRACE_HOURS) {
                    $early[$uid][] = $d;
                }
                if ($d >= $today) {
                    $readToday[$uid] = true;
                }
            }
        }
        foreach ($early as $uid => $earlyDays) {
            if (!isset($readers[$uid])) {
                continue;
            }
            foreach (StatsMath::graceDays($earlyDays) as $d) {
                $dates[$uid][$d] = true;
            }
        }

        // Streak: consecutive active days ending today (or yesterday, while
        // today is still untouched) — as /stats counts it.
        foreach ($dates as $uid => $set) {
            $readers[$uid]['streak'] = StatsMath::streaks(array_map('strval', array_keys($set)), $today)['current'];
        }

        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = now()->subDays($i);
            $by = $byDay[$day->toDateString()] ?? [];
            $listen = $listenByDay[$day->toDateString()] ?? [];
            $daily[] = [
                'date' => $day->toDateString(),
                'label' => $day->format('j M'),
                'total' => array_sum($by),
                'by' => $by,
                'listen_total' => array_sum($listen),
                'listen' => $listen,
            ];
        }

        foreach ($mediaReaders as $m => $set) {
            $media[$m]['readers'] = count($set);
        }

        $sum = fn(string $key) => array_sum(array_column($readers, $key));

        return [
            'window_days' => $days,
            'medium' => $medium,
            'tiles' => [
                'active_today' => count(array_filter($readers, fn($r, $uid) => $r['today'] > 0 || isset($readToday[$uid]) || $r['listen_today'] >= ReaderStats::STREAK_LISTEN_SECONDS, ARRAY_FILTER_USE_BOTH)),
                'accounts' => count($readers),
                'today' => $sum('today'),
                'week' => $sum('week'),
                'month' => $sum('month'),
                'listen_today' => $sum('listen_today'),
                'listen_week' => $sum('listen_week'),
                'listen_month' => $sum('listen_month'),
            ],
            'media' => $media,
            'daily' => $daily,
            'readers' => $readers,
            'popular' => $popular->map(fn($r) => [
                'novel_id' => (int) $r->novel_id,
                'name' => (string) $r->name,
                'medium' => self::mediumOf($r->medium),
                'readers' => (int) $r->readers,
                'chapters' => (int) $r->chapters,
                'last_read' => Carbon::parse($r->last_read)->format('Y-m-d H:i:s'),
            ])->all(),
            'popular_listened' => $popularListened->map(function ($r) {
                // The newest progress write when it is on the newest day listened; else that day's end.
                $lastDay = substr((string) $r->last_day, 0, 10);
                $at = $r->progress_at !== null && substr((string) $r->progress_at, 0, 10) >= $lastDay
                    ? Carbon::parse($r->progress_at)
                    : Carbon::parse($lastDay)->endOfDay()->min(now());

                return [
                    'audiobook_id' => (int) $r->audiobook_id,
                    'novel_id' => $r->novel_id === null ? null : (int) $r->novel_id,
                    'title' => self::bookTitle($r),
                    'listeners' => (int) $r->listeners,
                    'seconds' => (int) $r->seconds,
                    'last_listened' => $at->format('Y-m-d H:i:s'),
                ];
            })->all(),
        ];
    }

    // ---------------------------------------------------------------------
    // History and sessions
    // ---------------------------------------------------------------------

    /**
     * The newest $limit sessions of $userIds (default: every account) in
     * the $medium view, reading and listening together, newest first:
     * collapsed from their newest RECENT_ROWS activity reads and newest
     * RECENT_ROWS listening hours.
     *
     * @param  int[]|null  $userIds
     * @return list<array>  see sessions() and listeningSessions()
     */
    public function recentSessions(?array $userIds = null, int $limit = self::RECENT_SESSIONS, ?string $medium = null): array
    {
        $ids = $userIds ?? User::query()->pluck('id')->map(fn($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }
        $medium = self::normaliseMedium($medium);
        $reads = $medium === self::AUDIOBOOK ? [] : $this->historyQuery($ids, null, false, $medium)->limit(self::RECENT_ROWS)->get()->all();
        $listens = $medium === null || $medium === self::AUDIOBOOK
            ? $this->listenHistoryQuery($ids, null)->limit(self::RECENT_ROWS)->get()->all()
            : [];

        return array_slice(self::sessionsOf(array_merge($reads, $listens)), 0, $limit);
    }

    /**
     * One page of raw history rows (HISTORY_PER_PAGE, newest first), for
     * /readers/history; the caller collapses the page with sessionsOf().
     * $bulk = true also includes chapters marked read in bulk; $ip keeps
     * the reads stamped with exactly that address (listening has none, so
     * it is left out then); $novelId keeps that series' reads and the
     * listening of its audiobook; $medium keeps one medium.
     *
     * Reads and listening hours are two tables: with only one of them in
     * play the page is one indexed range read; with both, the newest
     * page × HISTORY_PER_PAGE + 1 rows of each are merged by time (each
     * side one indexed read), so a page is always the true newest-first
     * mix of both.
     *
     * @param  int[]  $userIds
     */
    public function historyPage(array $userIds, ?int $novelId, bool $bulk, ?string $ip = null, ?string $medium = null): Paginator
    {
        $medium = self::normaliseMedium($medium);
        $withReads = $medium !== self::AUDIOBOOK;
        $withListens = ($medium === null || $medium === self::AUDIOBOOK) && $ip === null;

        $reads = fn() => $this->historyQuery($userIds, $novelId, $bulk, $medium)
            ->when($ip !== null, fn($q) => $q->where('cr.ip', $ip));
        if (!$withListens) {
            return $reads()->simplePaginate(self::HISTORY_PER_PAGE)->withQueryString();
        }
        $listens = fn() => $this->listenHistoryQuery($userIds, $novelId);
        if (!$withReads) {
            return $listens()->simplePaginate(self::HISTORY_PER_PAGE)->withQueryString();
        }

        $page = max(1, SimplePaginator::resolveCurrentPage());
        $per = self::HISTORY_PER_PAGE;
        $need = $page * $per + 1;
        $rows = array_merge($reads()->limit($need)->get()->all(), $listens()->limit($need)->get()->all());
        // Newest first by time; a listening hour sorts by its start, after
        // the reads within that hour.
        $keyed = array_map(fn($row) => [self::rowTime($row), isset($row->seconds) ? 0 : 1, $row], $rows);
        usort($keyed, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $slice = array_column(array_slice($keyed, ($page - 1) * $per, $per + 1), 2);

        return (new SimplePaginator($slice, $per, $page, [
            'path' => SimplePaginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();
    }

    /**
     * Read rows (read_at set, chapter not soft-deleted, series exists) of
     * $userIds, newest first, with what sessions() needs; one reading
     * medium when $medium is one.
     *
     * @param  int[]  $userIds
     */
    private function historyQuery(array $userIds, ?int $novelId, bool $bulk, ?string $medium = null): Builder
    {
        return self::whereMedium(($bulk ? $this->readRows($userIds) : $this->activityRows($userIds))
            ->join('novels as n', 'n.id', '=', 'cr.novel_id')
            ->whereNull('n.deleted_at'), $medium === self::AUDIOBOOK ? null : $medium)
            ->when($novelId !== null, fn($q) => $q->where('cr.novel_id', $novelId))
            ->orderByDesc('cr.read_at')
            ->orderByDesc('cr.novel_chapter_id')
            ->select(self::ROW_COLUMNS);
    }

    /**
     * Listening hours (listening_activity, audiobook not soft-deleted) of
     * $userIds, newest first, with what listeningSessions() needs; only the
     * audiobook of series $novelId when given.
     *
     * @param  int[]  $userIds
     */
    private function listenHistoryQuery(array $userIds, ?int $novelId): Builder
    {
        return $this->listenRows($userIds)
            ->leftJoin('novels as bn', 'bn.id', '=', 'a.novel_id')
            ->leftJoin(ListeningProgress::TABLE . ' as p', fn($j) => $j->on('p.user_id', '=', 'la.user_id')->on('p.audiobook_id', '=', 'la.audiobook_id'))
            ->when($novelId !== null, fn($q) => $q->where('a.novel_id', $novelId))
            ->orderByDesc('la.day')
            ->orderByDesc('la.hour')
            ->orderBy('la.user_id')
            ->orderBy('la.audiobook_id')
            ->select(self::LISTEN_COLUMNS);
    }

    /** Unix time of a history row: a read's read_at, a listening hour's start. */
    private static function rowTime(object $row): int
    {
        return isset($row->seconds)
            ? self::bucketStart((string) $row->day, (int) $row->hour)->getTimestamp()
            : Carbon::parse($row->read_at)->getTimestamp();
    }

    /**
     * Rows from historyPage() / the history queries — reads and listening
     * hours mixed — collapsed into sessions (sessions() and
     * listeningSessions()), newest first by when each ended.
     *
     * @param  iterable<object|array>  $rows
     * @return list<array>
     */
    public static function sessionsOf(iterable $rows): array
    {
        $reads = [];
        $listens = [];
        foreach ($rows as $row) {
            $o = (object) $row;
            if (isset($o->seconds, $o->audiobook_id)) {
                $listens[] = $o;
            } else {
                $reads[] = $o;
            }
        }
        $all = array_merge(self::sessions($reads), self::listeningSessions($listens));
        // Stable: reads keep their order among themselves on equal times.
        $keyed = array_map(fn($s, $i) => [$s['ended_at']->getTimestamp(), -$i, $s], $all, array_keys($all));
        usort($keyed, fn($a, $b) => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        return array_column($keyed, 2);
    }

    /**
     * Collapse listening hours (newest first) into sessions — a pure
     * function. A reader's hour buckets of one audiobook that follow each
     * other (10:00 and 11:00, also across midnight) are one session; a gap
     * of an hour or more starts another. Other readers or other audiobooks
     * in between do not split it.
     *
     * Each row (array or object): user_id, audiobook_id, day ('Y-m-d'),
     * hour (0–23), seconds, and optionally title, book_name (the matched
     * book's name, shown instead of the title), novel_id, progress_at (the
     * reader's newest progress write in that audiobook: the session's end
     * when it falls in the session's last hour). Each session, newest first:
     *   kind 'listen', medium 'audiobook', user_id, audiobook_id, novel_id
     *   (?int), title, seconds, hours (buckets), started_at, ended_at
     *   (Carbon: the first hour's start; the progress write or the last
     *   hour's end, never later than now)
     *
     * @param  iterable<array|object>  $rows
     * @return list<array>
     */
    public static function listeningSessions(iterable $rows): array
    {
        $sessions = [];
        $open = []; // "user:audiobook" => index of its oldest-so-far session
        foreach ($rows as $row) {
            $row = (object) $row;
            $day = substr((string) $row->day, 0, 10);
            $hour = (int) $row->hour;
            $index = self::hourIndex($day, $hour);
            $key = (int) $row->user_id . ':' . (int) $row->audiobook_id;

            $i = $open[$key] ?? null;
            if ($i !== null && $sessions[$i]['first_hour'] - 1 === $index) {
                $sessions[$i]['seconds'] += (int) $row->seconds;
                $sessions[$i]['hours']++;
                $sessions[$i]['first_hour'] = $index;
                $sessions[$i]['started_at'] = self::bucketStart($day, $hour);
                continue;
            }

            $sessions[] = [
                'kind' => 'listen',
                'medium' => self::AUDIOBOOK,
                'user_id' => (int) $row->user_id,
                'audiobook_id' => (int) $row->audiobook_id,
                'novel_id' => isset($row->novel_id) ? (int) $row->novel_id : null,
                'title' => self::bookTitle($row),
                'seconds' => (int) $row->seconds,
                'hours' => 1,
                'first_hour' => $index,
                'started_at' => self::bucketStart($day, $hour),
                'ended_at' => self::bucketEnd($day, $hour, $row->progress_at ?? null),
            ];
            $open[$key] = count($sessions) - 1;
        }

        return array_map(function ($s) {
            unset($s['first_hour']);

            return $s;
        }, $sessions);
    }

    /**
     * Collapse reads (newest first) into sessions — a pure function.
     *
     * A reader's consecutive reads of the same series whose read_at gaps
     * are at most SESSION_GAP_MINUTES are one session. "Consecutive" is
     * within that reader's own reads: another reader's reads in between
     * (two people reading at once) do not split it; the reader's read of
     * another series, a longer gap, or a change of how the rows were
     * marked (bulk / by hand) does, and so does a change of device (label
     * = device ?? client: the phone, then the Kindle, is two sessions).
     *
     * Each row (array or object): user_id, novel_id, chapter_id, read_at
     * (Carbon or string) and optionally novel_name, label, display_number
     * (else derived from the chapter / book / number / part columns), bulk,
     * manual, ip, device, client, public, medium (novels.medium). Each
     * session, newest first:
     *   kind 'read', medium (mediumOf()), user_id, novel_id, novel_name, chapters (count),
     *   first {id, number, label} (the earliest read), last {…} (the newest),
     *   started_at, ended_at (Carbon), bulk, manual (bool),
     *   label (device ?? client), device, client (?string, the newest
     *   read's), public (bool: any read on the public address), ip (the
     *   newest read's address that has one), ips (distinct addresses,
     *   newest first)
     *
     * @param  iterable<array|object>  $rows
     * @return list<array>
     */
    public static function sessions(iterable $rows): array
    {
        $sessions = [];
        $open = []; // user_id => index into $sessions of their newest-built (oldest so far) session
        $gap = self::SESSION_GAP_MINUTES * 60;

        foreach ($rows as $row) {
            $row = (object) $row;
            $uid = (int) $row->user_id;
            $at = $row->read_at instanceof CarbonInterface ? Carbon::instance($row->read_at) : Carbon::parse($row->read_at);
            $chapter = [
                'id' => (int) $row->chapter_id,
                'number' => isset($row->display_number) ? (string) $row->display_number : self::chapterNumber($row),
                'label' => (string) ($row->label ?? ''),
            ];
            $bulk = (bool) ($row->bulk ?? false);
            $manual = (bool) ($row->manual ?? false);
            $label = self::deviceLabel($row);
            $ip = isset($row->ip) && $row->ip !== '' ? (string) $row->ip : null;
            $public = (bool) ($row->public ?? false);

            $i = $open[$uid] ?? null;
            if ($i !== null) {
                $s = &$sessions[$i];
                if ($s['novel_id'] === (int) $row->novel_id
                    && $s['bulk'] === $bulk
                    && $s['manual'] === $manual
                    && $s['label'] === $label
                    && $s['started_at']->getTimestamp() - $at->getTimestamp() <= $gap) {
                    $s['chapters']++;
                    $s['first'] = $chapter;
                    $s['started_at'] = $at;
                    $s['public'] = $s['public'] || $public;
                    if ($ip !== null && !in_array($ip, $s['ips'], true)) {
                        $s['ips'][] = $ip;
                    }
                    $s['ip'] ??= $ip;
                    unset($s);
                    continue;
                }
                unset($s);
            }

            $sessions[] = [
                'kind' => 'read',
                'medium' => self::mediumOf($row->medium ?? null),
                'user_id' => $uid,
                'novel_id' => (int) $row->novel_id,
                'novel_name' => (string) ($row->novel_name ?? ''),
                'chapters' => 1,
                'first' => $chapter,
                'last' => $chapter,
                'started_at' => $at,
                'ended_at' => $at,
                'bulk' => $bulk,
                'manual' => $manual,
                'label' => $label,
                'device' => isset($row->device) && $row->device !== '' ? (string) $row->device : null,
                'client' => isset($row->client) && $row->client !== '' ? (string) $row->client : null,
                'public' => $public,
                'ip' => $ip,
                'ips' => $ip === null ? [] : [$ip],
            ];
            $open[$uid] = count($sessions) - 1;
        }

        return $sessions;
    }

    /**
     * "Chapter 12" / "Chapters 12–31 (20 chapters)" for a session from
     * sessions() ("Issue 3" / "Issues 3–5 (3 issues)" for a comic);
     * "Listened 1 h 20 min" for one from listeningSessions().
     */
    public static function sessionChapters(array $session): string
    {
        if (($session['kind'] ?? 'read') === 'listen') {
            return 'Listened ' . StatsMath::duration((int) $session['seconds']);
        }
        $medium = $session['medium'] ?? Novel::MEDIUM_NOVEL;
        $one = ucfirst(self::unit($medium, 1));
        $first = $session['first']['number'] !== '' ? $session['first']['number'] : $session['first']['label'];
        if ($session['chapters'] === 1) {
            return $session['first']['number'] !== '' ? $one . ' ' . $first : ($first !== '' ? $first : 'A ' . self::unit($medium, 1));
        }
        $last = $session['last']['number'] !== '' ? $session['last']['number'] : $session['last']['label'];
        $many = self::unit($medium, 2);

        return ucfirst($many) . " {$first}–{$last} ({$session['chapters']} {$many})";
    }

    // ---------------------------------------------------------------------
    // One reader
    // ---------------------------------------------------------------------

    /**
     * $userId's newest $limit reading positions whose chapter still exists
     * and audiobook positions (audiobook not deleted), newest first:
     * {kind 'read'|'listen', medium, novel_id, novel_name, chapter_id,
     * number, label, progress, device_name, client, ip, public, at}; an
     * audiobook's also audiobook_id, position_ms, finished (bool), and its
     * title in novel_name. Two queries.
     *
     * @return Collection<int, object>
     */
    public function inProgress(int $userId, int $limit = 20): Collection
    {
        $books = DB::table(ListeningProgress::TABLE . ' as p')
            ->join('audiobooks as a', 'a.id', '=', 'p.audiobook_id')
            ->whereNull('a.deleted_at')
            ->leftJoin('novels as bn', 'bn.id', '=', 'a.novel_id')
            ->where('p.user_id', $userId)
            ->orderByDesc('p.updated_at')
            ->limit($limit)
            ->get(['p.audiobook_id', 'p.position_ms', 'p.finished_at', 'p.device', 'p.client', 'p.ip', 'p.updated_at', 'a.title', 'a.novel_id', 'a.duration_ms', 'bn.name as book_name'])
            ->map(fn($r) => (object) [
                'kind' => 'listen',
                'medium' => self::AUDIOBOOK,
                'audiobook_id' => (int) $r->audiobook_id,
                'novel_id' => $r->novel_id === null ? null : (int) $r->novel_id,
                'novel_name' => self::bookTitle($r),
                'chapter_id' => null,
                'number' => '',
                'label' => '',
                'position_ms' => (int) $r->position_ms,
                'finished' => $r->finished_at !== null,
                'progress' => $r->finished_at !== null ? 100 : ((int) $r->duration_ms > 0 ? (int) min(100, round($r->position_ms / $r->duration_ms * 100)) : null),
                'device_name' => $r->device !== null && $r->device !== '' ? (string) $r->device : null,
                'client' => $r->client !== null && $r->client !== '' ? (string) $r->client : null,
                'ip' => $r->ip !== null && $r->ip !== '' ? (string) $r->ip : null,
                'public' => false,
                'at' => $r->updated_at ? Carbon::parse($r->updated_at) : null,
            ]);

        $reads = ReadingPosition::query()
            ->join('novel_chapters as c', 'c.id', '=', 'reading_positions.novel_chapter_id')
            ->whereNull('c.deleted_at')
            ->join('novels as n', 'n.id', '=', 'reading_positions.novel_id')
            ->whereNull('n.deleted_at')
            ->where('reading_positions.user_id', $userId)
            ->orderByRaw('COALESCE(reading_positions.recorded_at, reading_positions.updated_at) DESC')
            ->orderByDesc('reading_positions.id')
            ->limit($limit)
            ->toBase()
            ->get([
                'reading_positions.novel_id', 'n.name as novel_name', 'n.medium', 'c.id as chapter_id', 'c.chapter', 'c.book', 'c.number', 'c.part', 'c.label',
                'reading_positions.progress', 'reading_positions.device_name', 'reading_positions.recorded_at', 'reading_positions.updated_at',
                'reading_positions.client', 'reading_positions.ip', 'reading_positions.public',
            ])
            ->map(fn($r) => (object) [
                'kind' => 'read',
                'medium' => self::mediumOf($r->medium),
                'novel_id' => (int) $r->novel_id,
                'novel_name' => (string) $r->novel_name,
                'chapter_id' => (int) $r->chapter_id,
                'number' => self::chapterNumber($r),
                'label' => (string) $r->label,
                'progress' => $r->progress === null ? null : (int) $r->progress,
                'device_name' => $r->device_name,
                'client' => $r->client,
                'ip' => $r->ip,
                'public' => (bool) $r->public,
                'at' => ($r->recorded_at ?? $r->updated_at) ? Carbon::parse($r->recorded_at ?? $r->updated_at) : null,
            ]);

        return $reads->concat($books)
            ->sortByDesc(fn($p) => $p->at?->getTimestamp() ?? 0)
            ->take($limit)
            ->values();
    }

    /**
     * $user's devices, read-only: live app tokens {name, last_used_at} and
     * live browsers {device, ip, last_active_at, public}. The admin sees the
     * browsers' addresses here (as on the sign-in history); apps have none
     * stored.
     *
     * @return array{apps: Collection, browsers: Collection}
     */
    public function devices(User $user): array
    {
        $apps = ApiToken::where('user_id', $user->id)
            ->where('kind', ApiToken::KIND_APP)
            ->whereNull('revoked_at')
            ->orderByDesc('last_used_at')->orderByDesc('id')
            ->get(['id', 'name', 'last_used_at', 'created_at']);

        $browsers = DB::table('browser_sessions')
            ->where('user_id', $user->id)
            ->where('last_active_at', '>=', BrowserSessions::liveSince())
            ->orderByDesc('last_active_at')->orderByDesc('id')
            ->get(['user_agent', 'ip', 'public', 'last_active_at'])
            ->map(fn($row) => (object) [
                'device' => DeviceDescription::from($row->user_agent),
                'ip' => $row->ip,
                'last_active_at' => $row->last_active_at ? Carbon::parse($row->last_active_at) : null,
                'public' => (bool) $row->public,
            ]);

        return ['apps' => $apps, 'browsers' => $browsers];
    }

    /**
     * The addresses $userId read from in the last WINDOW_DAYS, newest first:
     * {ip, public, chapters, last_at (Carbon)} per (address, public), over
     * their read rows that carry one (bulk marks included: they came from
     * somewhere too). One grouped query on (user_id, read_at).
     *
     * @return Collection<int, object>
     */
    public function addresses(int $userId, int $limit = 10): Collection
    {
        return $this->readRows([$userId], now()->subDays(self::WINDOW_DAYS - 1)->startOfDay())
            ->whereNotNull('cr.ip')
            ->groupBy('cr.ip', 'cr.public')
            ->selectRaw('cr.ip, cr.public, COUNT(*) as chapters, MAX(cr.read_at) as last_at')
            ->orderByDesc('last_at')
            ->orderBy('cr.ip')
            ->limit($limit)
            ->get()
            ->map(fn($r) => (object) [
                'ip' => (string) $r->ip,
                'public' => (bool) $r->public,
                'chapters' => (int) $r->chapters,
                'last_at' => Carbon::parse($r->last_at),
            ]);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** The device a read or position is shown as: its declared device, else the client description; null when neither. */
    public static function deviceLabel(object|array $row): ?string
    {
        $row = (object) $row;
        foreach (['device', 'device_name', 'client'] as $key) {
            if (isset($row->{$key}) && trim((string) $row->{$key}) !== '') {
                return (string) $row->{$key};
            }
        }

        return null;
    }

    /** Display chapter number ("12", "Vol 2 · 3") of a row with chapter / book / number / part; '' when none. */
    public static function chapterNumber(object|array $row): string
    {
        $row = (object) $row;

        return (new NovelChapter())->forceFill([
            'chapter' => $row->chapter ?? 0,
            'book' => $row->book ?? 0,
            'number' => $row->number ?? null,
            'part' => $row->part ?? 0,
        ])->displayNumber();
    }

    /**
     * Read rows of $userIds (read_at set, bulk included) on chapters that are
     * not soft-deleted, joined as `c`; from $since when given.
     *
     * @param  int[]  $userIds
     */
    private function readRows(array $userIds, ?CarbonInterface $since = null): Builder
    {
        return DB::table(ReadState::TABLE . ' as cr')
            ->join('novel_chapters as c', 'c.id', '=', 'cr.novel_chapter_id')
            ->whereIn('cr.user_id', $userIds)
            ->when($since !== null, fn($q) => $q->where('cr.read_at', '>=', $since), fn($q) => $q->whereNotNull('cr.read_at'))
            ->whereNull('c.deleted_at');
    }

    /** readRows() without bulk marks: reading activity. */
    private function activityRows(array $userIds, ?CarbonInterface $since = null): Builder
    {
        return $this->readRows($userIds, $since)->where('cr.bulk', false);
    }

    /** A chapter_reads query (`cr`) joined to its series as `n` (for its medium), kept to $medium when given. */
    private function withMedium(Builder $query, ?string $medium): Builder
    {
        return self::whereMedium($query->join('novels as n', 'n.id', '=', 'cr.novel_id'), $medium);
    }

    /**
     * Keep a query that has the series joined as `n` to one reading medium
     * (null or audiobook: unchanged). A web novel is anything that is not a
     * book, manga or comic, as mediumOf() reads it.
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     * @param  T  $query
     * @return T
     */
    private static function whereMedium($query, ?string $medium)
    {
        if ($medium === null || $medium === self::AUDIOBOOK) {
            return $query;
        }
        if ($medium === Novel::MEDIUM_NOVEL) {
            return $query->where(fn($q) => $q->whereNull('n.medium')
                ->orWhereNotIn('n.medium', [Novel::MEDIUM_MANGA, Novel::MEDIUM_BOOK, Novel::MEDIUM_COMIC]));
        }

        return $query->where('n.medium', $medium);
    }

    /**
     * Listening hours (listening_activity as `la`, joined to its audiobook as
     * `a`, not soft-deleted) of $userIds; from $fromDay ('Y-m-d') when given.
     *
     * @param  int[]  $userIds
     */
    private function listenRows(array $userIds, ?string $fromDay = null): Builder
    {
        return DB::table(ListeningTime::TABLE . ' as la')
            ->join('audiobooks as a', 'a.id', '=', 'la.audiobook_id')
            ->whereIn('la.user_id', $userIds)
            ->when($fromDay !== null, fn($q) => $q->where('la.day', '>=', $fromDay))
            ->whereNull('a.deleted_at');
    }

    /**
     * An audiobook row's title: its matched book's name (book_name) when it
     * is that book's only audiobook, else its own (title); the rule of
     * App\Audiobook::displayTitle().
     */
    private static function bookTitle(object $row): string
    {
        $novelId = isset($row->novel_id) && $row->novel_id !== null ? (int) $row->novel_id : null;

        return Audiobook::shownTitle($novelId, isset($row->book_name) ? (string) $row->book_name : null, (string) ($row->title ?? ''));
    }

    /** The start of a listening hour bucket (app timezone, as ListeningTime writes them). */
    private static function bucketStart(string $day, int $hour): Carbon
    {
        return Carbon::parse(substr($day, 0, 10) . sprintf(' %02d:00:00', $hour));
    }

    /**
     * When a listening hour ended: the reader's progress write in that
     * audiobook ($progressAt) when it falls in the hour, else the hour's
     * last second — never later than now (the current hour is still going).
     */
    private static function bucketEnd(string $day, int $hour, mixed $progressAt = null): Carbon
    {
        $start = self::bucketStart($day, $hour);
        $end = $start->copy()->addHour()->subSecond();
        if ($progressAt !== null && $progressAt !== '') {
            $at = Carbon::parse($progressAt);
            if ($at->greaterThanOrEqualTo($start) && $at->lessThanOrEqualTo($end)) {
                return $at;
            }
        }

        return $end->min(now());
    }

    /** Wall-clock hour number of a bucket (consecutive hours differ by one, whatever DST does). */
    private static function hourIndex(string $day, int $hour): int
    {
        return intdiv((new \DateTimeImmutable(substr($day, 0, 10), new \DateTimeZone('UTC')))->getTimestamp(), 86400) * 24 + $hour;
    }
}
