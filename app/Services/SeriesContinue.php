<?php

namespace App\Services;

use App\NovelChapter;

/**
 * The series page's "Continue" chapter (its primary button, "Up next" and
 * "Jump to"), over the series' downloaded, non-blacklisted chapters in the
 * chapter list's own reading order (NovelChapter::scopeOrdered()):
 *  1. a chapter in progress: a stored position of 1–99 % on a chapter that
 *     is NOT marked read (the most recent such position); RESUME;
 *  2. else the first unread chapter after the furthest chapter marked read
 *     (by any means: read, opened, marked by hand); NEXT;
 *  3. else the first unread chapter anywhere (nothing read yet: START;
 *     only earlier chapters left unread: NEXT);
 *  4. else none: CAUGHT_UP (or null when nothing is downloaded).
 * A chapter marked read is never the answer. Unlike ResumePoint (Home's
 * Continue, the API's resume_chapter_id), which follows the reader's most
 * recent activity, this follows the list: what the page shows as read.
 * Returns the same shape as ResumePoint::forNovel().
 */
class SeriesContinue
{
    public function __construct(private ReadState $readState)
    {
    }

    /**
     * @param  string[]  $columns  novel_chapters columns the caller reads
     * @return array{chapter: NovelChapter|null, kind: string}|null
     */
    public function forNovel(int $novelId, array $columns, ?int $userId = null): ?array
    {
        $userId = $this->readState->userId($userId);
        // relativeTo() needs the reading-order keys.
        $columns = array_values(array_unique(array_merge(['id', 'novel_id', 'book', 'sort_key', 'chapter'], $columns)));
        $chapters = fn() => NovelChapter::where('novel_chapters.novel_id', $novelId)
            ->where('novel_chapters.status', 1)
            ->where('novel_chapters.blacklist', 0);

        // 1. In progress and not read (apps and the manga reader mark read at the end).
        $inProgress = $this->readState->join($chapters(), $columns, $userId, 'inner')
            ->where('cr.novel_id', $novelId)
            ->whereNull('cr.read_at')
            ->whereBetween('cr.progress', [1, 99])
            ->orderByDesc('cr.progress_at')
            ->orderByDesc('novel_chapters.book')
            ->orderByDesc('novel_chapters.sort_key')
            ->orderByDesc('novel_chapters.chapter')
            ->orderByDesc('novel_chapters.id')
            ->first();
        if ($inProgress !== null) {
            $this->readState->attachJoined([$inProgress]);

            return ['chapter' => $inProgress, 'kind' => ResumePoint::RESUME];
        }

        // 2. The furthest chapter marked read; the first unread after it.
        $furthest = $this->readState->join($chapters(), ['id', 'novel_id', 'book', 'sort_key', 'chapter'], $userId, 'inner')
            ->where('cr.novel_id', $novelId)
            ->whereNotNull('cr.read_at')
            ->orderByDesc('novel_chapters.book')
            ->orderByDesc('novel_chapters.sort_key')
            ->orderByDesc('novel_chapters.chapter')
            ->orderByDesc('novel_chapters.id')
            ->first();
        if ($furthest !== null) {
            $this->readState->attachJoined([$furthest]);
            $next = $this->readState->whereUnread($chapters()->select($columns), $userId)
                ->relativeTo($furthest, '>')
                ->ordered()
                ->first();
            if ($next !== null) {
                return ['chapter' => $next, 'kind' => ResumePoint::NEXT];
            }
        }

        // 3. The first unread chapter (nothing read yet, or only gaps behind).
        $first = $this->readState->whereUnread($chapters()->select($columns), $userId)->ordered()->first();
        if ($first !== null) {
            return ['chapter' => $first, 'kind' => $furthest !== null ? ResumePoint::NEXT : ResumePoint::START];
        }

        // 4. Everything read, or nothing downloaded.
        return $furthest !== null || $chapters()->exists()
            ? ['chapter' => null, 'kind' => ResumePoint::CAUGHT_UP]
            : null;
    }
}
