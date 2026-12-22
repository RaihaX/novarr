<?php

namespace App\Services;

use App\ChapterRead;
use App\Http\Helpers\CacheHelper;
use App\NovelChapter;
use App\Support\CurrentReader;
use App\Support\ReadingClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Per-reader read state: whether a chapter is read (and when), how far in it
 * the reader is (0–100) and when that position was written. The only place
 * that reads or writes chapter_reads; everything else asks here or uses the
 * query helpers below.
 *
 * Every method takes an optional user id and otherwise uses the current
 * reader (App\Support\CurrentReader), resolved per call — never kept on the
 * instance, which controllers hold across requests under Octane.
 *
 * Where a read came from (App\Support\ReadingClient: ip, device, client,
 * public) is stamped on a row exactly when a write newly sets its read_at —
 * the read event. A chapter already read keeps its stamp, as it keeps its
 * date; marking unread clears it. Without a client (console, old call
 * sites) the columns stay empty. An offline replay gets the address of the
 * request that delivered it, not of the device's earlier network: accepted.
 *
 * Writes forget the reader's own derived caches (CacheHelper::
 * clearReaderCache()) under the same conditions the single-user code cleared
 * them, so a read never invalidates another reader's caches.
 */
class ReadState
{
    public const TABLE = 'chapter_reads';

    /** A position at or past this (0–100) counts as finishing the chapter (recordProgress()). */
    public const FINISHED_PROGRESS = 98;

    /** Prefix of the columns join() selects, turned back into state by attachJoined(). */
    private const JOINED_PREFIX = 'cr_';

    private const JOINED_COLUMNS = ['novel_chapter_id', 'read_at', 'progress', 'progress_at'];

    /** Chapter ids per whereIn() when loading state (well under SQLite's bound-variable limit). */
    private const LOAD_CHUNK = 1000;

    public function userId(?int $userId = null): int
    {
        return $userId ?? app(CurrentReader::class)->id();
    }

    // ---------------------------------------------------------------------
    // Reading one chapter's / a list's state
    // ---------------------------------------------------------------------

    /** The reader's state of $chapter (null = never touched), also attached to it. */
    public function get(NovelChapter $chapter, ?int $userId = null): ?ChapterRead
    {
        $state = ChapterRead::where('user_id', $this->userId($userId))
            ->where('novel_chapter_id', $chapter->id)
            ->first();
        $chapter->setReadState($state);

        return $state;
    }

    /**
     * Attach the reader's state to every chapter in $chapters (models with
     * an id): one primary-key lookup per LOAD_CHUNK chapters, or — when the
     * caller knows they all belong to $novelId — one (user_id, novel_id)
     * range read.
     *
     * @param  iterable<NovelChapter>  $chapters
     */
    public function load(iterable $chapters, ?int $userId = null, ?int $novelId = null): void
    {
        $list = [];
        foreach ($chapters as $chapter) {
            $list[] = $chapter;
        }
        if ($list === []) {
            return;
        }
        $userId = $this->userId($userId);

        if ($novelId !== null) {
            $rows = ChapterRead::where('user_id', $userId)->where('novel_id', $novelId)->get()->keyBy('novel_chapter_id');
        } else {
            $rows = collect();
            foreach (array_chunk(array_map(fn($c) => (int) $c->id, $list), self::LOAD_CHUNK) as $ids) {
                $rows = $rows->union(ChapterRead::where('user_id', $userId)->whereIn('novel_chapter_id', $ids)->get()->keyBy('novel_chapter_id'));
            }
        }

        foreach ($list as $chapter) {
            $chapter->setReadState($rows->get((int) $chapter->id));
        }
    }

    /**
     * Join the reader's chapter_reads row to a NovelChapter query as `cr`
     * (left: chapters without one stay; inner: only touched chapters) and
     * select $columns (novel_chapters columns, qualified here) plus the
     * row's columns as cr_*, for filters / ordering on read state and for
     * attachJoined(). The join is on the primary key (user_id,
     * novel_chapter_id). Qualify novel_chapters columns in other clauses of
     * such a query that chapter_reads shares (novel_id).
     *
     * @param  string[]  $columns
     */
    public function join(Builder $query, array $columns, ?int $userId = null, string $type = 'left'): Builder
    {
        $userId = $this->userId($userId);
        $query->join(self::TABLE . ' as cr', function ($j) use ($userId) {
            $j->on('cr.novel_chapter_id', '=', 'novel_chapters.id')->where('cr.user_id', '=', $userId);
        }, null, null, $type);

        $query->select(array_map(fn($c) => str_contains($c, '.') ? $c : "novel_chapters.{$c}", $columns));
        foreach (self::JOINED_COLUMNS as $column) {
            $query->addSelect("cr.{$column} as " . self::JOINED_PREFIX . $column);
        }

        return $query;
    }

    /**
     * Turn the cr_* columns of chapters fetched through join() into their
     * attached state, and drop them from the attributes (so they are never
     * saved, serialised or cached as columns).
     *
     * @param  iterable<NovelChapter>  $chapters
     */
    public function attachJoined(iterable $chapters): void
    {
        foreach ($chapters as $chapter) {
            $attributes = $chapter->getAttributes();
            $row = [];
            foreach (self::JOINED_COLUMNS as $column) {
                $row[$column] = $attributes[self::JOINED_PREFIX . $column] ?? null;
                unset($attributes[self::JOINED_PREFIX . $column]);
            }
            $chapter->setRawAttributes($attributes, true);

            $state = null;
            if ($row['novel_chapter_id'] !== null) {
                $state = (new ChapterRead())->setRawAttributes($row + [
                    'novel_id' => $attributes['novel_id'] ?? null,
                ], true);
            }
            $chapter->setReadState($state);
        }
    }

    /**
     * Keep chapters the reader has read: an EXISTS probe on chapter_reads'
     * primary key per chapter. Works on any query over novel_chapters.
     */
    public function whereRead(Builder|QueryBuilder $query, ?int $userId = null): Builder|QueryBuilder
    {
        return $query->whereExists($this->readProbe($this->userId($userId)));
    }

    /**
     * Keep chapters the reader has not read (no row, or a row with no
     * read_at): a NOT EXISTS probe on chapter_reads' primary key. Over a
     * novel's downloaded chapters in reading order it is served by
     * novel_chapters.idx_reading_order, stopping at the first unread.
     */
    public function whereUnread(Builder|QueryBuilder $query, ?int $userId = null): Builder|QueryBuilder
    {
        return $query->whereNotExists($this->readProbe($this->userId($userId)));
    }

    private function readProbe(int $userId): \Closure
    {
        return fn($q) => $q->from(self::TABLE . ' as rp')
            ->selectRaw('1')
            ->where('rp.user_id', $userId)
            ->whereColumn('rp.novel_chapter_id', 'novel_chapters.id')
            ->whereNotNull('rp.read_at');
    }

    /**
     * Correlated EXISTS for a query over novels: has the reader read any
     * (not soft-deleted) chapter of `novels.id`? Index (user_id, novel_id,
     * read_at), stopping at the first row.
     */
    public function startedNovelSubquery(?int $userId = null): QueryBuilder
    {
        return DB::table(self::TABLE . ' as sr')
            ->join('novel_chapters as sc', 'sc.id', '=', 'sr.novel_chapter_id')
            ->selectRaw('1')
            ->where('sr.user_id', $this->userId($userId))
            ->whereColumn('sr.novel_id', 'novels.id')
            ->whereNotNull('sr.read_at')
            ->whereNull('sc.deleted_at')
            ->limit(1);
    }

    // ---------------------------------------------------------------------
    // Writes
    // ---------------------------------------------------------------------

    /**
     * Opening a downloaded chapter: mark it read now unless it already is
     * (its in-chapter position is left alone) — read, not marked by hand
     * (manual = false), unless it was opened as a look-up ($lookup: from
     * Highlights or search), which must not move Continue. Returns whether
     * it was marked. $client is stamped on the row when it is marked.
     */
    public function markOpened(NovelChapter $chapter, ?int $userId = null, bool $lookup = false, ?ReadingClient $client = null): bool
    {
        $userId = $this->userId($userId);
        $values = ['read_at' => now(), 'bulk' => false, 'manual' => $lookup] + ReadingClient::columnsOf($client);

        $marked = $this->markIfUnread($chapter, $userId, $values);

        $this->get($chapter, $userId);
        if ($marked) {
            CacheHelper::clearReaderCache($userId, [(int) $chapter->novel_id]);
        }

        return $marked;
    }

    /**
     * An explicit mark read / unread. It also settles the in-chapter
     * position — done (100) when read, forgotten when unread — and its time
     * supersedes positions recorded before $recordedAt. A chapter already
     * read keeps its original date (and with it its bulk and manual flags);
     * a newly marked one is dated $recordedAt (an offline mark counts on the
     * day it was made, not delivered) and is a single read (bulk = false) marked by hand
     * (manual = true: not reading activity, see ResumePoint). Unread clears
     * both. $client is stamped on a newly marked row (an already read one
     * keeps its stamp); unread clears the stamp.
     *
     * A mark older than the stored position time is stale (an offline mark
     * delivered after the reader went on elsewhere): the row stays exactly
     * as it is, and is returned like that.
     */
    public function setRead(NovelChapter $chapter, bool $read, CarbonInterface $recordedAt, ?int $userId = null, ?ReadingClient $client = null): ?ChapterRead
    {
        $userId = $this->userId($userId);

        if ($read) {
            // A chapter marked read by hand, one at a time: reading that day.
            ReadingActivity::record($userId, (int) $chapter->novel_id, $recordedAt);
        }
        $position = ['progress' => $read ? 100 : null, 'progress_at' => $recordedAt];
        $mark = [
            'read_at' => $read ? $recordedAt : null,
            'bulk' => false,
            'manual' => $read,
        ] + ReadingClient::columnsOf($read ? $client : null);

        if ($this->putIfNotNewer($chapter, $userId, $recordedAt, $position + $mark, $read ? $position : $position + $mark)) {
            CacheHelper::clearReaderCache($userId, [(int) $chapter->novel_id]);
        }

        return $this->get($chapter, $userId);
    }

    /**
     * A reader position write: $progress (0–100, null = none sent) recorded
     * at $at, and optionally "mark it read" ($markRead; only a downloaded,
     * unread chapter is marked, dated $at: an offline read counts on the day
     * it happened). A position older than the
     * stored one is ignored (offline replays carry their own time); the
     * read mark still applies. Returns whether the position was stale. The
     * age check is part of the write itself (putIfNotNewer()), so of two
     * simultaneous writes the older one never wins.
     *
     * A stored position is reading there, so the row stops being a hand
     * mark (manual = false). A read mark without a stored position is
     * reading too, except on a $lookup (a chapter opened from Highlights or
     * search to check a passage): that mark is manual, not activity, so it
     * does not move Continue (ResumePoint). $client is stamped on the row
     * when this call marks it read.
     *
     * A position of FINISHED_PROGRESS or more is a finished chapter: it
     * marks the chapter read as if $markRead were set, so a client that lost
     * or never sent its read flag (Android before 1.17 moving on with Next
     * chapter) still ends up read. Look-ups never store a position, so they
     * pass $progress = null and are unaffected. $finishMarksRead = false
     * turns that off (the web reader, which decides the mark itself).
     *
     * A position below 1 % on a chapter read more than
     * ResumePoint::LOOKED_AGAIN_AFTER_SECONDS before $at is a look at a
     * finished chapter: it is not stored (nor its time), as if none were sent.
     */
    public function recordProgress(NovelChapter $chapter, ?int $progress, bool $markRead, CarbonInterface $at, ?int $userId = null, bool $lookup = false, ?ReadingClient $client = null, bool $finishMarksRead = true): bool
    {
        $userId = $this->userId($userId);
        $current = $this->get($chapter, $userId);
        // Any position or read mark is reading that day (the streak), even
        // part of a chapter, a re-read or a look-up (ReadingActivity).
        ReadingActivity::record($userId, (int) $chapter->novel_id, $at);

        // A chapter read a while ago, opened again and left at once (below
        // 1 %): a look, not reading. Keeping its position and time would make
        // it the chapter read last and resume it (ResumePoint). Within
        // LOOKED_AGAIN_AFTER_SECONDS of the read mark it is the visit that
        // marked it (rows from before the web reader stopped marking read on
        // open: it marked, then saved 0 %).
        if ($progress !== null && $progress < 1 && $current?->read_at !== null
            && $at->gt($current->read_at->copy()->addSeconds(ResumePoint::LOOKED_AGAIN_AFTER_SECONDS))) {
            $progress = null;
        }

        $markRead = ($markRead || ($finishMarksRead && $progress !== null && $progress >= self::FINISHED_PROGRESS))
            && $chapter->status && $current?->read_at === null;
        $mark = ['read_at' => $at, 'bulk' => false] + ReadingClient::columnsOf($client);

        $stored = false;
        $stale = false;
        if ($progress !== null) {
            $position = ['progress' => $progress, 'progress_at' => $at, 'manual' => false];
            // A chapter opened but not finished yet: where it is being read
            // (the Readers page shows it until a chapter is read). A read
            // chapter keeps the stamp of where it was finished.
            $stamp = $client !== null ? ReadingClient::columnsOf($client) : [];
            $stored = $this->putIfNotNewer($chapter, $userId, $at, $position + ($markRead ? $mark : $stamp), $position);
            // Nothing changed is not proof of a newer row: MariaDB reports 0
            // rows for a write that repeats what is stored.
            $storedAt = $this->get($chapter, $userId)?->progress_at;
            $stale = !$stored && $storedAt !== null && $at->lt($storedAt);
        }
        if ($markRead && !$stored) {
            // No position went with it: the mark on its own.
            $this->markIfUnread($chapter, $userId, $mark + ['manual' => $lookup]);
            $this->get($chapter, $userId);
        }

        if ($markRead) {
            CacheHelper::clearReaderCache($userId, [(int) $chapter->novel_id]);
        } elseif ($stored) {
            // A position decides where Continue resumes (ResumePoint).
            CacheHelper::clearResumeCache($userId, [(int) $chapter->novel_id]);
        }

        return $stale;
    }

    /**
     * Mark every chapter $chapters selects (a NovelChapter query) read or
     * unread, in two set-based statements: update the reader's existing
     * rows, insert the missing ones. Read = read at $recordedAt (a replayed
     * offline mark keeps the day it was made), position 100; unread =
     * no date, no position. Either way the position time becomes
     * $recordedAt. Chapters marked read here are flagged bulk (counted in the
     * all-time stats, not as daily activity) and manual (not reading
     * activity for ResumePoint). With $onlyUnread, chapters
     * already read are left exactly as they are (their date is kept).
     * Returns how many chapters changed. Every row marked read gets the
     * same $client stamp (who marked them, from where); unread clears it.
     * A row with a position time later than $recordedAt is left as it is,
     * as in setRead().
     */
    public function markMany(Builder $chapters, bool $read, CarbonInterface $recordedAt, bool $onlyUnread = false, ?int $userId = null, ?ReadingClient $client = null): int
    {
        $userId = $this->userId($userId);
        $values = [
            'read_at' => $read ? $recordedAt : null,
            'bulk' => $read,
            'manual' => $read,
            'progress' => $read ? 100 : null,
            'progress_at' => $recordedAt,
        ] + ReadingClient::columnsOf($read ? $client : null);
        // toBase() applies the soft-delete scope.
        $base = $chapters->toBase();

        $count = DB::transaction(function () use ($base, $values, $userId, $onlyUnread) {
            $updated = DB::table(self::TABLE)
                ->where('user_id', $userId)
                ->whereIn('novel_chapter_id', (clone $base)->select('novel_chapters.id'))
                ->when($onlyUnread, fn($q) => $q->whereNull('read_at'))
                ->where($this->notNewerThan($values['progress_at']))
                ->update($values);

            $inserted = DB::table(self::TABLE)->insertOrIgnoreUsing(
                ['user_id', 'novel_id', 'novel_chapter_id', 'read_at', 'bulk', 'manual', 'progress', 'progress_at', 'ip', 'device', 'client', 'public'],
                (clone $base)
                    ->selectRaw('?, novel_chapters.novel_id, novel_chapters.id, ?, ?, ?, ?, ?, ?, ?, ?, ?', [
                        $userId, $values['read_at'], $values['bulk'], $values['manual'], $values['progress'], $values['progress_at'],
                        $values['ip'], $values['device'], $values['client'], $values['public'],
                    ])
                    ->whereNotExists(fn($q) => $q->from(self::TABLE . ' as ex')
                        ->selectRaw('1')
                        ->where('ex.user_id', $userId)
                        ->whereColumn('ex.novel_chapter_id', 'novel_chapters.id'))
            );

            return $updated + $inserted;
        });

        $novelIds = (clone $base)->distinct()->pluck('novel_chapters.novel_id')->map(fn($id) => (int) $id)->all();
        CacheHelper::clearReaderCache($userId, $novelIds);

        return $count;
    }

    /**
     * Write the reader's row for $chapter unless it holds a position time
     * later than $at: $unread when the row is unread or missing, $read when
     * it is already read. The age check and the write are one statement, so
     * two racing writes cannot both win. Returns whether anything changed.
     */
    private function putIfNotNewer(NovelChapter $chapter, int $userId, CarbonInterface $at, array $unread, array $read): bool
    {
        $rows = fn() => DB::table(self::TABLE)
            ->where('user_id', $userId)
            ->where('novel_chapter_id', $chapter->id)
            ->where($this->notNewerThan($at));
        // Read rows first: the second statement may turn an unread row into
        // a read one, which the first must not see.
        $update = fn() => $rows()->whereNotNull('read_at')->update($read)
            + $rows()->whereNull('read_at')->update($unread) > 0;

        return $update()
            || DB::table(self::TABLE)->insertOrIgnore($this->row($chapter, $userId, $unread)) > 0
            // A row that was there after all: newer (left alone again), the
            // same, or created since the update by another write.
            || $update();
    }

    /** Rows whose position was not recorded after $at. Equal is not newer: progress_at is stored to the second. */
    private function notNewerThan(CarbonInterface $at): \Closure
    {
        return fn($q) => $q->whereNull('progress_at')->orWhere('progress_at', '<=', $at);
    }

    /** Write the read mark $values unless $chapter is already read. Returns whether it was marked. */
    private function markIfUnread(NovelChapter $chapter, int $userId, array $values): bool
    {
        return DB::table(self::TABLE)->insertOrIgnore($this->row($chapter, $userId, $values)) > 0
            || DB::table(self::TABLE)->where('user_id', $userId)->where('novel_chapter_id', $chapter->id)
                ->whereNull('read_at')->update($values) > 0;
    }

    private function row(NovelChapter $chapter, int $userId, array $values): array
    {
        return [
            'user_id' => $userId,
            'novel_id' => (int) $chapter->novel_id,
            'novel_chapter_id' => (int) $chapter->id,
        ] + $values;
    }

    /**
     * Every reader's state of chapter $fromId becomes state of $toId, the
     * other copy of the same chapter (DuplicateChapters). A reader with a
     * row on both keeps one: read when either was, on the earlier date, at
     * the position recorded last. Call it inside a transaction; the caller
     * clears the caches of the returned readers.
     *
     * @return int[]
     */
    public function moveChapter(int $fromId, int $toId): array
    {
        $rows = fn(int $chapterId) => DB::table(self::TABLE)->where('novel_chapter_id', $chapterId);
        $moving = $rows($fromId)->lockForUpdate()->get();
        if ($moving->isEmpty()) {
            return [];
        }
        $existing = $rows($toId)->whereIn('user_id', $moving->pluck('user_id'))->lockForUpdate()->get()->keyBy('user_id');

        foreach ($moving as $from) {
            $to = $existing->get($from->user_id);
            if ($to === null) {
                $rows($fromId)->where('user_id', $from->user_id)->update(['novel_chapter_id' => $toId]);
                continue;
            }
            $rows($toId)->where('user_id', $from->user_id)->update($this->merged($to, $from));
            $rows($fromId)->where('user_id', $from->user_id)->delete();
        }

        return $moving->pluck('user_id')->map(fn($id) => (int) $id)->all();
    }

    /** One reader's rows of two copies of a chapter as one (moveChapter()). $to wins a tie. */
    private function merged(object $to, object $from): array
    {
        $place = $from->progress_at !== null && ($to->progress_at === null || $from->progress_at > $to->progress_at) ? $from : $to;
        $read = $from->read_at !== null && ($to->read_at === null || $from->read_at < $to->read_at) ? $from : $to;
        // The bulk flag and the client stamp belong to the read event; an
        // unread chapter's stamp says where its position came from.
        $stamp = $read->read_at !== null ? $read : $place;
        // A hand mark only while neither row holds actual reading.
        $reading = fn(object $r) => !$r->manual && ($r->read_at !== null || $r->progress !== null);

        return [
            'read_at' => $read->read_at,
            'bulk' => $stamp->bulk,
            'manual' => ($to->manual || $from->manual) && !$reading($to) && !$reading($from),
            'progress' => $place->progress,
            'progress_at' => $place->progress_at,
            'ip' => $stamp->ip,
            'device' => $stamp->device,
            'client' => $stamp->client,
            'public' => $stamp->public,
        ];
    }

    // ---------------------------------------------------------------------
    // Aggregates
    // ---------------------------------------------------------------------

    /**
     * Per novel: chapters the reader has read ('read') and how many of them
     * are downloaded ('read_downloaded'), counting non-blacklisted, not
     * soft-deleted chapters. One grouped statement: (user_id, novel_id,
     * read_at) range, chapter rows by primary key.
     *
     * @param  int[]  $novelIds
     * @return array<int, array{read:int, read_downloaded:int}>
     */
    public function readCounts(array $novelIds, ?int $userId = null): array
    {
        if ($novelIds === []) {
            return [];
        }

        return $this->readRows($this->userId($userId))
            ->whereIn('cr.novel_id', array_values(array_unique(array_map('intval', $novelIds))))
            ->where('c.blacklist', 0)
            ->groupBy('cr.novel_id')
            ->selectRaw('cr.novel_id as novel_id, COUNT(*) as read_count,
                SUM(CASE WHEN c.status = 1 THEN 1 ELSE 0 END) as read_downloaded')
            ->get()
            ->mapWithKeys(fn($r) => [(int) $r->novel_id => [
                'read' => (int) $r->read_count,
                'read_downloaded' => (int) $r->read_downloaded,
            ]])
            ->all();
    }

    /**
     * The Library's per-novel read state for one reader, over not
     * soft-deleted chapters: 'read' (non-blacklisted chapters read),
     * 'last_read' (latest read of any chapter — the "read" sort) and 'new'
     * (downloaded, non-blacklisted, unread chapters that arrived after the
     * latest read of a non-blacklisted chapter). One statement:
     *  - lr: the reader's read rows grouped per novel, a range on
     *    chapter_reads (user_id, novel_id, read_at), chapters by key;
     *  - left-joined per started novel: its chapters downloaded after that
     *    read, a range on idx_novel_download_date (novel_id, download_date),
     *    each with a NOT EXISTS probe on chapter_reads' primary key.
     *
     * @return array<int, array{read:int, last_read:?string, new:int}>
     */
    public function libraryState(?int $userId = null): array
    {
        $userId = $this->userId($userId);

        $perNovel = $this->readRows($userId)
            ->groupBy('cr.novel_id')
            ->selectRaw('cr.novel_id as novel_id,
                SUM(CASE WHEN c.blacklist = 0 THEN 1 ELSE 0 END) as read_count,
                MAX(cr.read_at) as last_read,
                MAX(CASE WHEN c.blacklist = 0 THEN cr.read_at END) as last_visible');

        $rows = DB::query()->fromSub($perNovel, 'lr')
            ->leftJoin('novel_chapters as n', function ($j) use ($userId) {
                $j->on('n.novel_id', '=', 'lr.novel_id')
                    ->on('n.download_date', '>', 'lr.last_visible')
                    ->where('n.status', '=', 1)
                    ->where('n.blacklist', '=', 0)
                    ->whereNull('n.deleted_at')
                    ->whereNotExists(fn($q) => $q->from(self::TABLE . ' as nr')
                        ->selectRaw('1')
                        ->where('nr.user_id', $userId)
                        ->whereColumn('nr.novel_chapter_id', 'n.id')
                        ->whereNotNull('nr.read_at'));
            })
            ->groupBy('lr.novel_id', 'lr.read_count', 'lr.last_read')
            ->selectRaw('lr.novel_id as novel_id, lr.read_count as read_count, lr.last_read as last_read, COUNT(n.id) as new_count')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->novel_id] = [
                'read' => (int) $r->read_count,
                'last_read' => $r->last_read !== null ? (string) $r->last_read : null,
                'new' => (int) $r->new_count,
            ];
        }

        return $out;
    }

    /**
     * NovelChapter query over the chapters the reader has read (not
     * soft-deleted), joined as `cr` — for stats. Served by (user_id, read_at).
     */
    public function readChapters(?int $userId = null): Builder
    {
        return NovelChapter::query()
            ->join(self::TABLE . ' as cr', 'cr.novel_chapter_id', '=', 'novel_chapters.id')
            ->where('cr.user_id', $this->userId($userId))
            ->whereNotNull('cr.read_at');
    }

    /**
     * The reader's read rows (read_at set) joined to their not soft-deleted
     * chapters as `c`.
     */
    private function readRows(int $userId): QueryBuilder
    {
        return DB::table(self::TABLE . ' as cr')
            ->join('novel_chapters as c', 'c.id', '=', 'cr.novel_chapter_id')
            ->where('cr.user_id', $userId)
            ->whereNotNull('cr.read_at')
            ->whereNull('c.deleted_at');
    }

    /**
     * Novels among $novelIds that ANY reader read at or after $since, with
     * the Unix time of the latest such read — the download sweep's priority.
     * Soft-deleted chapters count, as they always did. Range read on
     * (novel_id, read_at).
     *
     * @param  int[]  $novelIds
     * @return array<int, int>
     */
    public function recentlyReadByAnyone(array $novelIds, CarbonInterface $since): array
    {
        if ($novelIds === []) {
            return [];
        }

        return DB::table(self::TABLE)
            ->whereIn('novel_id', $novelIds)
            ->where('read_at', '>=', $since)
            ->groupBy('novel_id')
            ->selectRaw('novel_id, MAX(read_at) as last_read')
            ->pluck('last_read', 'novel_id')
            ->mapWithKeys(fn($at, $id) => [(int) $id => Carbon::parse($at)->getTimestamp()])
            ->all();
    }

    // ---------------------------------------------------------------------
    // Cleanup (hard deletes; see the model hooks)
    // ---------------------------------------------------------------------

    public function forgetChapter(int $chapterId): void
    {
        DB::table(self::TABLE)->where('novel_chapter_id', $chapterId)->delete();
    }

    public function forgetNovel(int $novelId): void
    {
        DB::table(self::TABLE)->where('novel_id', $novelId)->delete();
        ReadingActivity::forgetNovel($novelId);
    }

    public function forgetUser(int $userId): void
    {
        DB::table(self::TABLE)->where('user_id', $userId)->delete();
        ReadingActivity::forgetUser($userId);
    }
}
