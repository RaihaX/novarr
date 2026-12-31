<?php

namespace App\Services;

use App\Bookmark;
use App\ChapterPage;
use App\ChapterText;
use App\Console\Commands\ChapterScraper;
use App\Console\Commands\GenerateePub;
use App\DownloadWanted;
use App\File;
use App\Http\Helpers\CacheHelper;
use App\MangaAlternate;
use App\MangaAlternateSearch;
use App\Novel;
use App\NovelChapter;
use App\ReadingDevicePosition;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The Trash: deleted series (soft-deleted `novels` rows), put back or
 * removed for good (TrashController, App\Jobs\PurgeDeletedSeries,
 * `novel:purge-deleted`).
 *
 * Deleting a series soft-deletes its chapters in one statement, then the
 * series (NovelController::destroy() / bulk()); everything else (pages,
 * texts, cover, reading state, lists, audiobook links) stays as it is. So
 * restoring puts back the series and that one batch of chapters: a chapter
 * removed on its own before (a duplicate) stays removed.
 *
 * Removing for good first claims the series (novels.purge_requested_at,
 * requestPurge()): from then on it cannot be restored, since its chapters go
 * in chunks and it may already be incomplete. The series' own row goes last,
 * so an interrupted removal can be started again.
 */
class SeriesTrash
{
    /** Chapters removed per statement. */
    public const CHUNK = 500;

    /**
     * The chapters are deleted just before their series: a batch older than
     * this before it was removed on its own.
     */
    public const BATCH_SECONDS = 600;

    /** A claimed removal not finished after this may be asked for again (past the job's timeout). */
    public const STALLED_SECONDS = 3900;

    /** How long a removal waits for a running scrape of the same series. */
    public const LOCK_WAIT_SECONDS = 120;

    public const RESTORED = 'restored';
    public const GONE = 'gone';
    public const REMOVING = 'removing';
    public const CLASH = 'clash';

    // ---- Restore ------------------------------------------------------------------------

    /**
     * Put a deleted series back with the chapters that were deleted with it.
     * Refused (CLASH, `other`) when the library has the same source page or
     * file again. `namesake`: a library series with the same title (allowed;
     * worth telling the owner).
     *
     * @return array{result: string, novel: ?Novel, chapters: int, other: ?Novel, namesake: ?Novel}
     */
    public function restore(int $id): array
    {
        $out = fn(string $result, array $more = []) => $more + ['result' => $result, 'novel' => null, 'chapters' => 0, 'other' => null, 'namesake' => null];

        $outcome = DB::transaction(function () use ($id, $out) {
            $novel = Novel::onlyTrashed()->lockForUpdate()->find($id);
            if ($novel === null) {
                return $out(self::GONE);
            }
            if ($novel->purge_requested_at !== null) {
                return $out(self::REMOVING, ['novel' => $novel]);
            }
            [$other, $by] = $this->libraryCopy($novel);
            if ($other !== null && $by === DuplicateSeries::BY_SOURCE) {
                return $out(self::CLASH, ['novel' => $novel, 'other' => $other]);
            }

            $batch = $this->deletedWith($novel, $this->chapterGroups([$id])[$id] ?? []);
            $chapters = $batch === null ? 0
                : NovelChapter::onlyTrashed()->where('novel_id', $id)->where('deleted_at', $batch)->restore();
            $novel->restore();

            return $out(self::RESTORED, ['novel' => $novel, 'chapters' => $chapters, 'namesake' => $other]);
        });

        if ($outcome['result'] === self::RESTORED) {
            CacheHelper::clearNovelCache($id);
            Cache::forget('dashboard_stats');
            Cache::forget('dashboard_attention');
            Log::info('Series restored from the Trash', ['novel' => $id, 'title' => $outcome['novel']->name, 'chapters' => $outcome['chapters']]);
        }

        return $outcome;
    }

    /**
     * The library series this deleted one would double, and how it matches
     * (DuplicateSeries::BY_*).
     *
     * @return array{0: ?Novel, 1: ?string}
     */
    private function libraryCopy(Novel $novel): array
    {
        $url = trim((string) $novel->translator_url);
        if ($url !== '' && ($same = Novel::where('translator_url', $url)->first()) !== null) {
            return [$same, DuplicateSeries::BY_SOURCE];
        }
        $duplicates = app(DuplicateSeries::class);
        $match = $duplicates->match($duplicates->index(), $novel->medium, [(string) $novel->name], $url, $novel->author);

        return $match === null ? [null, null] : [Novel::find($match['id']), $match['by']];
    }

    // ---- The list -----------------------------------------------------------------------

    /**
     * How many chapters each deleted series comes back with (hidden ones not
     * counted).
     *
     * @param  iterable<Novel>  $novels
     * @return array<int, int> novel id => chapters
     */
    public function chapterCounts(iterable $novels): array
    {
        $novels = collect($novels)->keyBy('id');
        $groups = $this->chapterGroups($novels->keys()->all());

        return $novels->map(function (Novel $novel) use ($groups) {
            $of = $groups[(int) $novel->id] ?? [];
            $batch = $this->deletedWith($novel, $of);

            // Chapters added by a download that was still running are not deleted.
            return ($of[''] ?? 0) + ($batch !== null ? $of[$batch] : 0);
        })->all();
    }

    /** Is a claimed removal over its time (the job failed or never ran)? */
    public static function stalled(Novel $novel): bool
    {
        return $novel->purge_requested_at !== null
            && $novel->purge_requested_at->lt(now()->subSeconds(self::STALLED_SECONDS));
    }

    /**
     * The chapters of these series by when they were deleted ('' = not deleted).
     *
     * @param  int[]  $ids
     * @return array<int, array<string, int>> novel id => deleted_at as stored => chapters
     */
    private function chapterGroups(array $ids): array
    {
        $groups = [];
        $rows = DB::table('novel_chapters')->whereIn('novel_id', $ids)->groupBy('novel_id', 'deleted_at')
            ->selectRaw('novel_id, deleted_at, SUM(CASE WHEN blacklist = 1 THEN 0 ELSE 1 END) AS chapters')->get();
        foreach ($rows as $row) {
            $groups[(int) $row->novel_id][(string) $row->deleted_at] = (int) $row->chapters;
        }

        return $groups;
    }

    /**
     * When the chapters deleted together with $novel were deleted: the last
     * batch up to the series' own deletion. Null when it had none left then.
     *
     * @param  array<string, int>  $groups  one series' chapterGroups()
     */
    private function deletedWith(Novel $novel, array $groups): ?string
    {
        $times = array_filter(array_map('strval', array_keys($groups)), fn(string $at) => $at !== ''
            && Carbon::parse($at)->betweenIncluded($novel->deleted_at->copy()->subSeconds(self::BATCH_SECONDS), $novel->deleted_at));

        return $times === [] ? null : max($times);
    }

    // ---- Remove for good ----------------------------------------------------------------

    /**
     * Claim a deleted series for removal. False when it is not in the Trash
     * (any more) or is being removed already; a stalled removal is claimed again.
     */
    public function requestPurge(int $id): bool
    {
        return Novel::onlyTrashed()->whereKey($id)
            ->where(fn($q) => $q->whereNull('purge_requested_at')
                ->orWhere('purge_requested_at', '<', now()->subSeconds(self::STALLED_SECONDS)))
            ->toBase()->update(['purge_requested_at' => now()]) > 0;
    }

    /** The removal failed: let the owner start it again at once (it still cannot be restored). */
    public function purgeFailed(int $id): void
    {
        Novel::onlyTrashed()->whereKey($id)->whereNotNull('purge_requested_at')
            ->toBase()->update(['purge_requested_at' => now()->subSeconds(self::STALLED_SECONDS + 1)]);
    }

    /**
     * Remove a claimed series for good. False when there is nothing to do
     * (gone, or not claimed).
     *
     * @throws \Illuminate\Contracts\Cache\LockTimeoutException while the series is still being downloaded
     */
    public function purge(int $id, int $wait = self::LOCK_WAIT_SECONDS): bool
    {
        // A scrape still running would add chapters to a series that is gone.
        return ChapterScraper::novelLock($id)->block($wait, function () use ($id) {
            $novel = Novel::onlyTrashed()->whereNotNull('purge_requested_at')->find($id);
            if ($novel === null) {
                return false;
            }
            $this->erase($novel);
            Log::info('Deleted series removed for good', ['novel' => $id, 'title' => $novel->name]);

            return true;
        });
    }

    /**
     * Force-delete a series with everything that is only its own: chapters,
     * texts, pages, cover, ePub, reading state and highlights. Its audiobooks
     * stay (Novel's forceDeleted hook). In chunks, whatever its size, the
     * series' own row last. No checks: purge() and BookLibrary::forget() make them.
     */
    public function erase(Novel $novel): void
    {
        $id = (int) $novel->id;

        do {
            $ids = NovelChapter::withTrashed()->where('novel_id', $id)->orderBy('id')->limit(self::CHUNK)->pluck('id');
            if ($ids->isNotEmpty()) {
                ChapterText::whereIn('novel_chapter_id', $ids)->delete();
                ChapterPage::whereIn('novel_chapter_id', $ids)->delete();
                NovelChapter::withTrashed()->whereIn('id', $ids)->forceDelete();
            }
        } while ($ids->count() === self::CHUNK);

        $covers = File::where('file_type', $novel->getMorphClass())->where('file_id', $id)->pluck('file_path', 'id');
        $epub = $this->generatedEpub($novel);

        $novel->tags()->detach();
        Bookmark::where('novel_id', $id)->delete();
        ReadingDevicePosition::where('novel_id', $id)->delete();
        MangaAlternate::where('novel_id', $id)->delete();
        MangaAlternateSearch::where('novel_id', $id)->delete();
        // A reader's request keeps its place on the wanted list (WantedList lets go of the book).
        DownloadWanted::where('novel_id', $id)->whereNull('novel_request_id')->delete();
        DB::table('storage_usage')->where('scope', StorageUsage::SCOPE_SERIES)->where('key', (string) $id)->delete();
        File::whereKey($covers->keys())->delete();
        // Pages on disk, a book's own ePub, read state, positions, lists, audiobook links: Novel's forceDeleted hook.
        $novel->forceDelete();

        foreach ($covers->filter()->unique() as $path) {
            $this->deleteCover((string) $path);
        }
        if ($epub !== null) {
            @unlink($epub);
        }
        CacheHelper::clearNovelCache($id);
    }

    /** The series' generated ePub, or null: none, or another series' ePub has the same file name. */
    private function generatedEpub(Novel $novel): ?string
    {
        if ($novel->isBook()) {
            return null;
        }
        $path = GenerateePub::epubPath($novel);
        if (!is_file($path)) {
            return null;
        }
        $shared = Novel::withTrashed()->whereKeyNot($novel->id)->where('name', $novel->name)->get(['id', 'name', 'author', 'medium'])
            ->contains(fn(Novel $other) => !$other->isBook() && GenerateePub::epubPath($other) === $path);

        return $shared ? null : $path;
    }

    /** A cover image and its thumbnails, unless another series still shows it. Never fails the removal. */
    private function deleteCover(string $path): void
    {
        $relative = CoverThumbnails::relative($path);
        if ($relative === '' || File::whereIn('file_path', [$relative, 'public/' . $relative])->exists()) {
            return;
        }
        try {
            app(CoverThumbnails::class)->delete($path);
            Storage::disk('public')->delete($relative);
        } catch (\Throwable $e) {
            Log::warning("SeriesTrash: could not delete the cover {$path}: " . $e->getMessage());
        }
    }
}
