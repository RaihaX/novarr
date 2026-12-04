<?php

namespace App\Audiobooks;

use App\Audiobook;
use App\AudiobookBookmark;
use App\Services\CoverThumbnails;
use App\Services\ReaderStats;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Removing an audiobook from the library: the owner's "Remove this copy"
 * (a duplicate, AudiobookDuplicates, with the copy kept) and "Remove from
 * the library" (its page, nothing kept), and `audiobooks:duplicates
 * --remove`.
 *
 * What references an audiobook, and what removal does with each:
 *   - audiobook_progress: with a kept copy, merged into it per listener (the
 *     further position of the two, with that row's speed and device;
 *     finished when either is; the later updated_at), the removed row gone
 *     (primary key user_id + audiobook_id); without one, left on the
 *     trashed audiobook;
 *   - audiobook_bookmarks: re-pointed to the kept copy (positions are in ms
 *     of the whole book and copies are within 1% in length: no rescaling);
 *     without one, left;
 *   - listening_activity: re-pointed; a (reader, day, hour) the kept copy
 *     also has is summed into its row (seconds and audio_seconds) and the
 *     removed row deleted (primary key user_id, day, hour, audiobook_id), so
 *     "hours listened" neither loses nor doubles a second; without one,
 *     left (ReaderStats reads trashed audiobooks' listening);
 *   - novel_requests.audiobook_id (the request it fulfilled) and
 *     audiobook_uploads.audiobook_id (what a reader's upload became): with
 *     a kept copy, re-pointed to it (they are "the audiobook to listen to"
 *     for a reader); without one, left;
 *   - download_grabs.imported_type/imported_id: left (the history of what a
 *     download brought in; "downloaded" is told from it);
 *   - audiobook_parts, audiobook_chapters: left with the trashed row;
 *   - download_wanted: has no audiobook id; nothing is wanted again (a book
 *     whose only audiobook is removed simply has none).
 *
 * Then the row is SOFT-deleted (never forced: the forceDeleted hook wipes
 * the readers' rows), so the importer still knows these files ("…which was
 * removed from the library") and the stats keep their history; and its
 * files are deleted: its folder under AudiobookLibrary::root(), and its
 * cover (with thumbnails) when no other audiobook uses it.
 *
 * Order, so a failure never leaves a live row without its files:
 *   1. the folder is renamed aside (".removing-{id}-…" in the library root;
 *      one atomic rename). If that fails nothing has changed: refused.
 *   2. every database change in one transaction. If it fails, the folder
 *      is renamed back and the error rethrown: nothing has changed.
 *   3. the set-aside folder is deleted. If that fails the row stays removed
 *      and the report names the folder left to delete by hand (files
 *      without a row are only space; a row without files would be broken).
 *   4. the cover, when unused; the cached maps and the listeners' stats
 *      forgotten.
 * A folder that is already gone is not an error.
 */
class AudiobookRemoval
{
    /** The prefix of a folder set aside while its audiobook is removed. */
    public const STAGING_PREFIX = '.removing-';

    public function __construct(private AudiobookDuplicates $duplicates, private CoverThumbnails $thumbnails)
    {
    }

    /**
     * Remove $copy; with $keep (one of its duplicate copies), the listeners'
     * rows move to $keep first.
     *
     * @return array{id: int, title: string, added_at: ?\Carbon\CarbonInterface, kept_id: ?int, bytes_freed: int,
     *               listeners_moved: int, progress_moved: int, progress_merged: int, bookmarks_moved: int,
     *               activity_moved: int, activity_merged: int, requests_moved: int, uploads_moved: int,
     *               files_deleted: bool, files_left: ?string, cover_deleted: bool}
     *
     * @throws RemovalRefused  nothing was changed
     */
    public function remove(Audiobook $copy, ?Audiobook $keep = null): array
    {
        if ($copy->trashed() || !Audiobook::whereKey($copy->id)->exists()) {
            throw new RemovalRefused("“{$copy->title}” is not in the library any more.");
        }
        if ($keep !== null) {
            if ((int) $keep->id === (int) $copy->id) {
                throw new RemovalRefused('The copy kept cannot be the one removed.');
            }
            $group = $this->duplicates->groupOf($copy);
            if ($group === null || !collect($group)->contains(fn(Audiobook $a) => (int) $a->id === (int) $keep->id)) {
                throw new RemovalRefused("“{$keep->title}” (#{$keep->id}) is not a copy of “{$copy->title}” (#{$copy->id}): nothing was removed.");
            }
        }

        $id = (int) $copy->id;
        $report = [
            'id' => $id, 'title' => (string) $copy->title, 'added_at' => $copy->added_at, 'kept_id' => $keep?->id !== null ? (int) $keep->id : null,
            'bytes_freed' => 0, 'listeners_moved' => 0, 'progress_moved' => 0, 'progress_merged' => 0, 'bookmarks_moved' => 0,
            'activity_moved' => 0, 'activity_merged' => 0, 'requests_moved' => 0, 'uploads_moved' => 0,
            'files_deleted' => false, 'files_left' => null, 'cover_deleted' => false,
        ];

        // 1. The folder aside (refused when it cannot be: nothing changed yet).
        $folder = $this->folder($copy);
        $bytes = 0;
        $staged = null;
        if (is_dir($folder)) {
            $bytes = self::folderBytes($folder);
            $staged = AudiobookLibrary::root() . '/' . self::STAGING_PREFIX . $id . '-' . bin2hex(random_bytes(4));
            if (!@rename($folder, $staged)) {
                throw new RemovalRefused("The folder of “{$copy->title}” ({$folder}) could not be moved aside, so nothing was removed. Check that Novarr may write to the audiobooks library.");
            }
        }

        // The cover goes with it unless another audiobook (trashed ones too) shows it.
        $cover = $copy->cover_path ? (string) $copy->cover_path : null;
        $coverUnused = $cover !== null && !Audiobook::withTrashed()->where('cover_path', $cover)->whereKeyNot($id)->exists();

        // Whose stats change: everyone with listening on it.
        $userIds = $this->listenerIds($id);

        // 2. Every database change at once.
        try {
            DB::transaction(function () use ($copy, $keep, $id, $coverUnused, &$report) {
                if ($keep !== null) {
                    $this->moveListening($id, (int) $keep->id, $report);
                }
                if ($coverUnused) {
                    // Its picture is deleted below: the trashed row (still read for
                    // names by the stats) must not point at it.
                    DB::table('audiobooks')->where('id', $id)->update(['cover_path' => null]);
                }
                $copy->delete();
            });
        } catch (\Throwable $e) {
            if ($staged !== null && !@rename($staged, $folder)) {
                Log::error("Audiobook #{$id}: removal failed and its folder could not be put back from {$staged}: " . $e->getMessage());
            }
            throw $e;
        }

        // 3. The files.
        if ($staged !== null) {
            File::deleteDirectory($staged);
            if (is_dir($staged)) {
                $report['files_left'] = $staged;
                Log::warning("Audiobook #{$id} was removed but its folder could not be deleted: {$staged}");
            } else {
                $report['files_deleted'] = true;
                $report['bytes_freed'] += $bytes;
            }
        } else {
            // Already gone: nothing to delete, nothing left.
            $report['files_deleted'] = true;
        }

        // 4. The cover, the caches.
        if ($coverUnused) {
            $relative = CoverThumbnails::relative($cover);
            $disk = Storage::disk('public');
            $coverBytes = $disk->exists($relative) ? (int) $disk->size($relative) : 0;
            try {
                $this->thumbnails->delete($cover);
                $disk->delete($relative);
                $report['cover_deleted'] = true;
                $report['bytes_freed'] += $coverBytes;
            } catch (\Throwable $e) {
                Log::warning("Audiobook #{$id}: its cover {$cover} could not be deleted: " . $e->getMessage());
            }
        }
        AudiobookLibrary::forgetNovelMap();
        foreach ($userIds as $userId) {
            ReaderStats::forget($userId);
        }
        Log::info("Audiobook #{$id} “{$copy->title}” removed from the library" . ($keep !== null ? " (copy #{$keep->id} kept)" : '')
            . ": {$report['bytes_freed']} bytes freed, {$report['listeners_moved']} listeners moved");

        return $report;
    }

    /**
     * Everything that points at audiobook $from moved to $to, as a removal
     * with a kept copy does (see the class comment), without removing
     * anything: for a removed audiobook whose files the owner approved
     * again (AudiobookImporter's readd_removed), so whoever had started it
     * picks up on the new one. Call it inside the transaction that creates
     * $to; the listeners' stats and the audiobook maps are forgotten once
     * that commits (nothing, if it rolls back).
     *
     * @return array{listeners_moved: int, progress_moved: int, progress_merged: int, bookmarks_moved: int,
     *               activity_moved: int, activity_merged: int, requests_moved: int, uploads_moved: int}
     */
    public function moveReferences(int $from, int $to): array
    {
        $report = [
            'listeners_moved' => 0, 'progress_moved' => 0, 'progress_merged' => 0, 'bookmarks_moved' => 0,
            'activity_moved' => 0, 'activity_merged' => 0, 'requests_moved' => 0, 'uploads_moved' => 0,
        ];
        $userIds = $this->listenerIds($from);
        $this->moveListening($from, $to, $report);
        DB::afterCommit(function () use ($userIds) {
            AudiobookLibrary::forgetNovelMap();
            foreach ($userIds as $userId) {
                ReaderStats::forget($userId);
            }
        });

        return $report;
    }

    /** @return list<int> everyone with progress or listening time on audiobook $id */
    private function listenerIds(int $id): array
    {
        return DB::table(ListeningProgress::TABLE)->where('audiobook_id', $id)->pluck('user_id')
            ->merge(DB::table(ListeningTime::TABLE)->where('audiobook_id', $id)->distinct()->pluck('user_id'))
            ->map(fn($u) => (int) $u)->unique()->values()->all();
    }

    /**
     * The listeners' rows of the removed copy ($from) onto the kept one
     * ($to): see the class comment. Inside the caller's transaction.
     */
    private function moveListening(int $from, int $to, array &$report): void
    {
        // Progress: per listener, the further of the two.
        foreach (DB::table(ListeningProgress::TABLE)->where('audiobook_id', $from)->get() as $row) {
            if ((int) $row->position_ms > 0 || $row->finished_at !== null) {
                $report['listeners_moved']++;
            }
            $kept = DB::table(ListeningProgress::TABLE)->where('user_id', $row->user_id)->where('audiobook_id', $to)->first();
            if ($kept === null) {
                DB::table(ListeningProgress::TABLE)->where('user_id', $row->user_id)->where('audiobook_id', $from)->update(['audiobook_id' => $to]);
                $report['progress_moved']++;
                continue;
            }
            $further = (int) $row->position_ms > (int) $kept->position_ms ? $row : $kept;
            DB::table(ListeningProgress::TABLE)->where('user_id', $row->user_id)->where('audiobook_id', $to)->update([
                'position_ms' => (int) $further->position_ms,
                'speed' => $further->speed,
                'device' => $further->device,
                'client' => $further->client,
                'ip' => $further->ip,
                // Finished when either is (the kept row's time first).
                'finished_at' => $kept->finished_at ?? $row->finished_at,
                'updated_at' => max((string) $kept->updated_at, (string) $row->updated_at) ?: null,
            ]);
            DB::table(ListeningProgress::TABLE)->where('user_id', $row->user_id)->where('audiobook_id', $from)->delete();
            $report['progress_merged']++;
        }

        // Bookmarks: re-pointed as they are.
        $report['bookmarks_moved'] = AudiobookBookmark::where('audiobook_id', $from)->update(['audiobook_id' => $to]);

        // Listening time: re-pointed, an hour both have summed into the kept row.
        $hasAudio = Schema::hasColumn(ListeningTime::TABLE, 'audio_seconds');
        foreach (DB::table(ListeningTime::TABLE)->where('audiobook_id', $from)->get() as $row) {
            $key = fn($q) => $q->where('user_id', $row->user_id)->where('day', $row->day)->where('hour', $row->hour);
            $kept = $key(DB::table(ListeningTime::TABLE))->where('audiobook_id', $to)->first();
            if ($kept === null) {
                $key(DB::table(ListeningTime::TABLE))->where('audiobook_id', $from)->update(['audiobook_id' => $to]);
                $report['activity_moved']++;
                continue;
            }
            $sum = ['seconds' => (int) $kept->seconds + (int) $row->seconds];
            if ($hasAudio) {
                $sum['audio_seconds'] = (int) $kept->audio_seconds + (int) $row->audio_seconds;
            }
            $key(DB::table(ListeningTime::TABLE))->where('audiobook_id', $to)->update($sum);
            $key(DB::table(ListeningTime::TABLE))->where('audiobook_id', $from)->delete();
            $report['activity_merged']++;
        }

        // What readers were pointed at: their fulfilled requests, their uploads.
        $report['requests_moved'] = DB::table('novel_requests')->where('audiobook_id', $from)->update(['audiobook_id' => $to]);
        $report['uploads_moved'] = DB::table('audiobook_uploads')->where('audiobook_id', $from)->update(['audiobook_id' => $to]);
    }

    /**
     * The audiobook's folder, checked to be one folder inside the library
     * root (never the root itself, never outside it).
     *
     * @throws RemovalRefused
     */
    private function folder(Audiobook $audiobook): string
    {
        $dir = trim((string) $audiobook->dir, '/');
        $segments = $dir === '' ? [] : explode('/', $dir);
        if ($segments === [] || in_array('..', $segments, true) || in_array('.', $segments, true)) {
            throw new RemovalRefused("“{$audiobook->title}” has no folder of its own in the library, so its files cannot be deleted safely: nothing was removed.");
        }
        $folder = $audiobook->directory();
        $root = realpath(AudiobookLibrary::root());
        $real = realpath($folder);
        if ($real !== false && ($root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
            throw new RemovalRefused("The folder of “{$audiobook->title}” is outside the audiobooks library, so it is not deleted: nothing was removed.");
        }

        return $folder;
    }

    /**
     * What a removal did, in a sentence or two (the flash, the command):
     * "Removed the copy of “Starsight” added 3 Dec (833 MB freed). 1
     * listener's position moved to the other copy." / "Removed “Starsight”
     * from the library (833 MB freed)."
     *
     * @param  array  $report  remove()'s
     */
    public static function message(array $report): string
    {
        $freed = self::size((int) $report['bytes_freed']) . ' freed';
        if ($report['kept_id'] !== null) {
            $added = $report['added_at'] instanceof \Carbon\CarbonInterface ? ' added ' . self::day($report['added_at']) : '';
            $text = "Removed the copy of “{$report['title']}”{$added} ({$freed}).";
            $n = (int) $report['listeners_moved'];
            if ($n > 0) {
                $text .= ' ' . ($n === 1 ? "1 listener's position" : "{$n} listeners' positions") . ' moved to the other copy.';
            }
        } else {
            $text = "Removed “{$report['title']}” from the library ({$freed}).";
        }
        if ($report['files_left'] !== null) {
            $text .= " Its folder could not be deleted: remove {$report['files_left']} by hand.";
        }

        return $text;
    }

    /** "833 MB", "1.4 GB": whole units below a gigabyte. */
    public static function size(int $bytes): string
    {
        return \App\Support\Bytes::human($bytes, $bytes >= 1024 ** 3 ? 1 : 0);
    }

    /** "3 Dec" this year, "3 Dec 2025" before. */
    public static function day(\Carbon\CarbonInterface $at): string
    {
        return $at->format($at->year === now()->year ? 'j M' : 'j M Y');
    }

    /** The bytes of every file under $folder (0 when it cannot be read). */
    public static function folderBytes(string $folder): int
    {
        if (!is_dir($folder)) {
            return 0;
        }
        $bytes = 0;
        try {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile()) {
                    $bytes += (int) $file->getSize();
                }
            }
        } catch (\Throwable) {
        }

        return $bytes;
    }
}
