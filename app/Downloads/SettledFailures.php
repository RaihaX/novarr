<?php

namespace App\Downloads;

use App\DownloadGrab;
use App\Http\Controllers\DownloadController;
use App\NovelRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Downloads → Needs you → "Failed this week": a failed grab (App\Downloads\
 * FailedDownloads) needs the owner only while what it was for is still
 * open. settle() stamps dismissed_at on every failure of the week whose
 * target has arrived another way:
 *
 *   a. a later grab for the same target is not failed (queued,
 *      downloading, completed or imported): the same request, or, for a
 *      grab without one, the same book / series and kind;
 *   b. its request is answered: no longer pending (approved, declined) or
 *      deleted; an e-book request also once a file waits in "Books to
 *      check and add" (upload_path): that list is where it needs the owner;
 *   c. an audiobook grab for a book (no request): the book has its
 *      audiobook in the library's language (WantedList::bookHasAudiobook(),
 *      batched: a foreign-language one does not count), or the book is gone;
 *   d. a comic grab for a series' missing issues (no request): the series
 *      has no pending issue left, or is gone (ComicIssueFinder's own rule for
 *      dropping the series' wanted row). A comic request is rule b.
 *
 * The owner can also dismiss one (dismiss()) or all of them (dismissAll()).
 * Dismissing changes nothing else: the History still shows the failure, its
 * release stays blocklisted, the wanted item is untouched; updated_at is
 * left alone too, so the History keeps its order. A grab that changes
 * status again loses dismissed_at (App\DownloadGrab's saving hook).
 */
final class SettledFailures
{
    /** How long a failure stays in "Failed this week". */
    public const DAYS = 7;

    /** Later grabs in these states mean the target is being (or was) answered. */
    private const ANSWERING = [DownloadGrab::STATUS_QUEUED, DownloadGrab::STATUS_DOWNLOADING, DownloadGrab::STATUS_COMPLETED, DownloadGrab::STATUS_IMPORTED];

    /**
     * The failures that need the owner: failed in the last week, not
     * dismissed. DownloadController::attention() and attentionTotal() both
     * read this, so the page and the nav badge agree.
     */
    public static function open(): Builder
    {
        return DownloadGrab::where('status', DownloadGrab::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(self::DAYS))
            ->whereNull('dismissed_at');
    }

    /**
     * Dismiss every open failure whose target has arrived (rules a–d).
     * Never throws: a problem is logged and nothing is settled.
     *
     * @return int  how many were settled
     */
    public function settle(): int
    {
        try {
            $grabs = self::open()->get(['id', 'kind', 'novel_request_id', 'novel_id']);
            if ($grabs->isEmpty()) {
                return 0;
            }

            return self::stamp($this->settledIds($grabs));
        } catch (\Throwable $e) {
            Log::warning('Downloads: the failed downloads could not be settled: ' . $e->getMessage());

            return 0;
        }
    }

    /** The owner's Dismiss: true when it was an open failure (a failed grab not yet dismissed). */
    public function dismiss(DownloadGrab $grab): bool
    {
        if ($grab->status !== DownloadGrab::STATUS_FAILED || $grab->dismissed_at !== null) {
            return false;
        }

        return self::stamp([(int) $grab->id]) > 0;
    }

    /** The owner's Dismiss all: every failure in the list (not only those shown). */
    public function dismissAll(): int
    {
        return self::stamp(self::open()->pluck('id')->map(fn($id) => (int) $id)->all());
    }

    /**
     * The ids of $grabs whose target has arrived. A handful of queries,
     * whatever the number of grabs.
     *
     * @param  Collection<int, DownloadGrab>  $grabs
     * @return list<int>
     */
    private function settledIds(Collection $grabs): array
    {
        $requestIds = $grabs->pluck('novel_request_id')->filter()->map(fn($id) => (int) $id)->unique()->values()->all();
        // A grab without a request is for its book / series.
        $bare = $grabs->filter(fn(DownloadGrab $g) => !$g->novel_request_id && $g->novel_id);
        $novelIds = $bare->pluck('novel_id')->map(fn($id) => (int) $id)->unique()->values()->all();

        // a. The newest grab still answering each target (by request; by book / series and kind).
        $newest = [];
        if ($requestIds !== [] || $novelIds !== []) {
            $later = DownloadGrab::whereIn('status', self::ANSWERING)
                ->where('id', '>', (int) $grabs->min('id'))
                ->where(fn($q) => $q->whereIn('novel_request_id', $requestIds ?: [0])->orWhereIn('novel_id', $novelIds ?: [0]))
                ->get(['id', 'kind', 'novel_request_id', 'novel_id']);
            foreach ($later as $g) {
                foreach (self::targetKeys($g) as $key) {
                    $newest[$key] = max($newest[$key] ?? 0, (int) $g->id);
                }
            }
        }

        // b. The requests, as they are now (a deleted one is missing).
        $requests = $requestIds === [] ? collect()
            : NovelRequest::whereIn('id', $requestIds)->get(['id', 'status', 'medium', 'upload_path'])->keyBy('id');

        // c. Books that have their audiobook; d. series still missing issues.
        $audiobookBooks = $bare->where('kind', DownloadGrab::KIND_AUDIOBOOK)->pluck('novel_id')->map(fn($id) => (int) $id)->unique()->values()->all();
        $withAudiobook = WantedList::booksWithAudiobook($audiobookBooks);
        $existingBooks = $audiobookBooks === [] ? [] : \App\Novel::whereIn('id', $audiobookBooks)->pluck('id')->map(fn($id) => (int) $id)->all();
        $comicSeries = $bare->where('kind', DownloadGrab::KIND_COMIC)->pluck('novel_id')->map(fn($id) => (int) $id)->unique()->values()->all();
        $stillMissing = ComicIssueFinder::seriesWithPendingIssues($comicSeries);

        $settled = [];
        foreach ($grabs as $grab) {
            $id = (int) $grab->id;
            // a.
            $answeredLater = false;
            foreach (self::targetKeys($grab, primaryOnly: true) as $key) {
                if (($newest[$key] ?? 0) > $id) {
                    $answeredLater = true;
                }
            }
            if ($answeredLater) {
                $settled[] = $id;

                continue;
            }
            // b.
            if ($grab->novel_request_id) {
                $request = $requests->get((int) $grab->novel_request_id);
                if ($request === null || !$request->isPending()
                    || ($grab->kind === DownloadGrab::KIND_EBOOK && (string) $request->upload_path !== '')) {
                    $settled[] = $id;
                }

                continue;
            }
            if (!$grab->novel_id) {
                continue; // a standalone search: nothing to tell it by; the owner dismisses it
            }
            $novelId = (int) $grab->novel_id;
            // c.
            if ($grab->kind === DownloadGrab::KIND_AUDIOBOOK
                && (in_array($novelId, $withAudiobook, true) || !in_array($novelId, $existingBooks, true))) {
                $settled[] = $id;
            }
            // d.
            if ($grab->kind === DownloadGrab::KIND_COMIC && !in_array($novelId, $stillMissing, true)) {
                $settled[] = $id;
            }
        }

        return $settled;
    }

    /**
     * The targets a grab answers, as keys: its request; its book / series
     * and kind. $primaryOnly: the one a failure is matched on (its request
     * when it has one, else its book / series), so an audiobook request's
     * failure is not settled by another request's grab for the same book.
     *
     * @return list<string>
     */
    private static function targetKeys(DownloadGrab $grab, bool $primaryOnly = false): array
    {
        $keys = [];
        if ($grab->novel_request_id) {
            $keys[] = 'r:' . (int) $grab->novel_request_id;
            if ($primaryOnly) {
                return $keys;
            }
        }
        if ($grab->novel_id) {
            $keys[] = 'n:' . $grab->kind . ':' . (int) $grab->novel_id;
        }

        return $keys;
    }

    /**
     * Stamp dismissed_at on these failed grabs (still failed, not yet
     * dismissed) without touching updated_at, and drop the nav badge's
     * cached count so it falls at once.
     *
     * @param  int[]  $ids
     */
    private static function stamp(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        $count = 0;
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $count += DownloadGrab::whereIn('id', $chunk)
                ->where('status', DownloadGrab::STATUS_FAILED)
                ->whereNull('dismissed_at')
                ->toBase()
                ->update(['dismissed_at' => now()]);
        }
        if ($count > 0) {
            Cache::forget(DownloadController::NAV_ATTENTION_CACHE);
        }

        return $count;
    }
}
