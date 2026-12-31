<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Removes the leftovers on the manga disk that StorageUsage measures
 * (`php artisan storage:prune-leftovers`, or "Clean up" on Health →
 * Storage), and nothing else:
 *
 *   series    {root}/{id}/ whose id has no `novels` row at all
 *   chapter   {root}/{series id}/{id}/ (the series is in the library) whose
 *             id has no `novel_chapters` row at all
 *   tmp       {root}/.tmp/{entry} last modified more than
 *             StorageUsage::TMP_STALE_HOURS ago (an unfinished download)
 *
 * Soft-deleted series and chapters are never leftovers: a deleted series can
 * be restored from the Trash, and only the Trash (or `novel:purge-deleted`)
 * removes it for good (App\Services\SeriesTrash). The disk is scanned afresh
 * (never a stored measurement),
 * and every candidate is checked again immediately before it is deleted: its
 * row (soft-deleted included), its place and name, its age, and that it is
 * not a symlink. Symlinks are never followed: a symlinked candidate is
 * skipped, a symlink inside a removed folder is removed itself, never what it
 * points at. A database error stops the run (a failed lookup is never read
 * as "no row"). The caller takes the lock (the command shares
 * MeasureStorage::LOCK).
 */
class StorageCleanup
{
    public const KIND_SERIES = 'series';
    public const KIND_CHAPTER = 'chapter';
    public const KIND_TMP = 'tmp';

    public const STATUS_OK = 'ok';
    public const STATUS_MISSING = 'missing';
    public const STATUS_UNREADABLE = 'unreadable';
    public const STATUS_DATABASE = 'database';

    public function __construct(private StorageUsage $usage) {}

    /**
     * What would be removed now, with sizes.
     *
     * @return array{status: string, root: string, candidates: list<array{kind: string, path: string, id: ?int, bytes: int, files: int}>}
     */
    public function candidates(): array
    {
        $root = $this->usage->paths()['manga'];
        $out = fn(string $status, array $candidates = []) => ['status' => $status, 'root' => $root, 'candidates' => $candidates];

        if (!is_dir($root)) {
            return $out(self::STATUS_MISSING);
        }
        $names = @scandir($root);
        if ($names === false || !is_readable($root)) {
            return $out(self::STATUS_UNREADABLE);
        }

        $seriesDirs = [];
        $tmp = null;
        foreach ($names as $name) {
            $path = "{$root}/{$name}";
            if (is_link($path) || !is_dir($path)) {
                continue;
            }
            if (StorageUsage::isIdName($name)) {
                $seriesDirs[(int) $name] = $path;
            } elseif ($name === StorageUsage::TMP_DIR) {
                $tmp = $path;
            }
        }

        $candidates = [];
        $knownSeries = StorageUsage::existingIds('novels', array_keys($seriesDirs));
        $chapterDirs = [];
        foreach ($seriesDirs as $id => $path) {
            if (!isset($knownSeries[$id])) {
                $candidates[] = $this->candidate(self::KIND_SERIES, $path, $id);
                continue;
            }
            foreach (@scandir($path) ?: [] as $name) {
                $chapterPath = "{$path}/{$name}";
                if (StorageUsage::isIdName($name) && !is_link($chapterPath) && is_dir($chapterPath)) {
                    $chapterDirs[(int) $name] = $chapterPath;
                }
            }
        }
        $knownChapters = StorageUsage::existingChapterIds(array_keys($chapterDirs));
        foreach ($chapterDirs as $id => $path) {
            if (!isset($knownChapters[$id])) {
                $candidates[] = $this->candidate(self::KIND_CHAPTER, $path, $id);
            }
        }

        if ($tmp !== null) {
            $cutoff = StorageUsage::tmpStaleBefore();
            foreach (@scandir($tmp) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = "{$tmp}/{$name}";
                $stat = @lstat($path);
                if ($stat !== false && !is_link($path) && $stat['mtime'] < $cutoff) {
                    $candidates[] = $this->candidate(self::KIND_TMP, $path, null);
                }
            }
        }

        return $out(self::STATUS_OK, $candidates);
    }

    /**
     * Remove the leftovers ($dryRun: only list them). Each removal is logged
     * (path, bytes). $say is told each one ("Removed …" / "Would remove …" /
     * "Skipped …").
     *
     * @param  callable(string): void|null  $say
     * @return array{status: string, root: string, dry_run: bool, removed: list<array>, skipped: list<array>, failed: list<array>, bytes: int, error?: string}
     */
    public function prune(bool $dryRun = false, ?callable $say = null): array
    {
        $say ??= fn(string $m) => null;
        $result = ['status' => self::STATUS_OK, 'root' => $this->usage->paths()['manga'], 'dry_run' => $dryRun,
            'removed' => [], 'skipped' => [], 'failed' => [], 'bytes' => 0];

        try {
            DB::table('novels')->limit(1)->pluck('id');
            DB::table('novel_chapters')->limit(1)->pluck('id');
        } catch (\Throwable $e) {
            return ['status' => self::STATUS_DATABASE, 'error' => $e->getMessage()] + $result;
        }

        $scan = $this->candidates();
        $result['status'] = $scan['status'];
        if ($scan['status'] !== self::STATUS_OK) {
            return $result;
        }
        $rootReal = realpath($scan['root']);
        if ($rootReal === false) {
            $result['status'] = self::STATUS_UNREADABLE;

            return $result;
        }

        foreach ($scan['candidates'] as $candidate) {
            $reason = $this->unsafe($candidate, $rootReal);
            if ($reason !== null) {
                $result['skipped'][] = $candidate + ['reason' => $reason];
                $say("Skipped {$candidate['path']}: {$reason}");
                continue;
            }
            if ($dryRun) {
                $result['removed'][] = $candidate;
                $result['bytes'] += $candidate['bytes'];
                $say('Would remove ' . self::describe($candidate));
                continue;
            }
            if ($this->removeTree($candidate['path'])) {
                $result['removed'][] = $candidate;
                $result['bytes'] += $candidate['bytes'];
                Log::info("Storage clean-up: removed {$candidate['path']} ({$candidate['bytes']} bytes, {$candidate['kind']})");
                $say('Removed ' . self::describe($candidate));
            } else {
                $result['failed'][] = $candidate;
                Log::warning("Storage clean-up: could not remove all of {$candidate['path']}");
                $say("Could not remove all of {$candidate['path']}");
            }
        }

        return $result;
    }

    /** "/mnt/manga/.tmp/12-ab (unfinished download, 3.1 MB)". */
    public static function describe(array $candidate): string
    {
        $what = match ($candidate['kind']) {
            self::KIND_SERIES => "series {$candidate['id']} no longer in the library",
            self::KIND_CHAPTER => "chapter {$candidate['id']} no longer in the library",
            default => 'unfinished download',
        };

        return "{$candidate['path']} ({$what}, " . \App\Support\Bytes::human($candidate['bytes']) . ')';
    }

    private function candidate(string $kind, string $path, ?int $id): array
    {
        $walk = $this->usage->walk($path);

        return ['kind' => $kind, 'path' => $path, 'id' => $id, 'bytes' => $walk['bytes'], 'files' => $walk['files']];
    }

    /**
     * Why $candidate must not be deleted now, or null when it may: checked
     * again immediately before deleting, whatever the scan said.
     */
    private function unsafe(array $candidate, string $rootReal): ?string
    {
        $path = $candidate['path'];
        $name = basename($path);
        $parent = dirname($path);

        if (is_link($path)) {
            return 'a symlink';
        }
        if (!file_exists($path)) {
            return 'already gone';
        }
        // Nothing reached through a symlinked parent either.
        if (is_link($parent)) {
            return 'inside a symlink';
        }

        switch ($candidate['kind']) {
            case self::KIND_SERIES:
                if (!is_dir($path) || !StorageUsage::isIdName($name) || realpath($parent) !== $rootReal
                    || (int) $name !== $candidate['id']) {
                    return 'not a series folder';
                }
                if (DB::table('novels')->where('id', $candidate['id'])->exists()) {
                    return 'the series is in the library';
                }

                return null;

            case self::KIND_CHAPTER:
                if (!is_dir($path) || !StorageUsage::isIdName($name) || !StorageUsage::isIdName(basename($parent))
                    || realpath(dirname($parent)) !== $rootReal || (int) $name !== $candidate['id']) {
                    return 'not a chapter folder';
                }
                if (DB::table('novel_chapters')->where('id', $candidate['id'])->exists()) {
                    return 'the chapter is in the library';
                }

                return null;

            case self::KIND_TMP:
                if (basename($parent) !== StorageUsage::TMP_DIR || realpath(dirname($parent)) !== $rootReal) {
                    return 'not in the scratch folder';
                }
                $stat = @lstat($path);
                if ($stat === false || $stat['mtime'] >= StorageUsage::tmpStaleBefore()) {
                    return 'changed in the last ' . StorageUsage::TMP_STALE_HOURS . ' hours (a download may be using it)';
                }

                return null;
        }

        return 'unknown kind';
    }

    /**
     * Delete $path and everything under it without following symlinks (a
     * symlink is unlinked itself). True when it is gone.
     */
    private function removeTree(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);
        } elseif (is_dir($path)) {
            foreach (@scandir($path) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->removeTree("{$path}/{$name}");
                }
            }
            @rmdir($path);
        }

        return !file_exists($path) && !is_link($path);
    }
}
