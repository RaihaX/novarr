<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/**
 * The built comic archives of GET /api/v1/chapters/{id}/cbz
 * (Api\V1\MangaCbzController) on disk: where they are, how much room they
 * may take, and who may build one now. Settings: config novarr.cbz.
 *
 * The locks are flock() on a fixed set of dot files in the cache folder, not
 * cache locks: the system drops them when the request ends, however it ends
 * (a build that runs out of memory included), so no lifetime has to be
 * guessed and nothing stays locked.
 */
class CbzCache
{
    /** Archives unused for this long go, whatever the folder's size. */
    public const MAX_AGE_DAYS = 7;

    /** Never removed for room within this many seconds of its last use: it may be about to be sent. */
    public const IN_USE_SECONDS = 60;

    /** Lock files the archives' keys are spread over (two keys sharing one only wait for each other). */
    private const KEY_LOCKS = 64;

    private const POLL_MICROSECONDS = 100_000;

    public static function directory(): string
    {
        $dir = storage_path('app/cbz-cache');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    /**
     * Waits until $deadline (microtime) for the right to build the archive
     * $key: the only build of that archive.
     *
     * @return resource|null give it to release(); null: not in time
     */
    public static function lockArchive(string $key, float $deadline)
    {
        return static::waitForOne(['.lock-' . (crc32($key) % self::KEY_LOCKS)], $deadline);
    }

    /**
     * Waits until $deadline for one of the build slots (novarr.cbz.builds_at_once, all readers together).
     *
     * @return resource|null give it to release(); null: not in time
     */
    public static function lockSlot(float $deadline)
    {
        $slots = max(1, (int) config('novarr.cbz.builds_at_once', 2));

        return static::waitForOne(array_map(fn(int $n) => ".slot-{$n}", range(1, $slots)), $deadline);
    }

    /** @param resource|null $lock */
    public static function release($lock): void
    {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Whether the disk is too full to build another archive (novarr.cbz.min_free_mb). */
    public static function diskIsLow(): bool
    {
        $floor = (int) config('novarr.cbz.min_free_mb', 512);
        $free = $floor > 0 ? @disk_free_space(static::directory()) : false;

        return $free !== false && $free < $floor * 1024 * 1024;
    }

    /** Removes archives unused for MAX_AGE_DAYS (and stale temp files). */
    public static function pruneOld(): void
    {
        $dir = static::directory();
        $limit = time() - self::MAX_AGE_DAYS * 86400;
        clearstatcache();
        // Two globs: GLOB_BRACE is missing on musl (Alpine) builds.
        foreach (array_merge(glob($dir . '/*.cbz') ?: [], glob($dir . '/*.tmp') ?: []) as $file) {
            $mtime = @filemtime($file);
            $stale = str_ends_with($file, '.tmp') ? $mtime !== false && $mtime < time() - 3600 : $mtime !== false && $mtime < $limit;
            if ($stale) {
                @unlink($file);
            }
        }
    }

    /**
     * Brings the folder under novarr.cbz.cache_max_mb (0: no cap), the
     * archives unused for longest first (serving one touches it).
     */
    public static function pruneToSize(): void
    {
        $cap = (int) config('novarr.cbz.cache_max_mb', 2048) * 1024 * 1024;
        if ($cap <= 0) {
            return;
        }
        clearstatcache();
        $total = 0;
        $files = [];
        foreach (glob(static::directory() . '/*.cbz') ?: [] as $file) {
            $size = @filesize($file);
            $mtime = @filemtime($file);
            if ($size === false || $mtime === false) {
                continue; // removed by another request
            }
            $total += $size;
            $files[] = [$mtime, $size, $file];
        }
        sort($files);
        foreach ($files as [$mtime, $size, $file]) {
            if ($total <= $cap || $mtime > time() - self::IN_USE_SECONDS) {
                return;
            }
            if (@unlink($file)) {
                $total -= $size;
            }
        }
    }

    /**
     * The first of these lock files that comes free before $deadline.
     *
     * @param  list<string>  $names
     * @return resource|null
     */
    private static function waitForOne(array $names, float $deadline)
    {
        $handles = [];
        foreach ($names as $name) {
            $handle = @fopen(static::directory() . '/' . $name, 'c');
            if ($handle !== false) {
                $handles[] = $handle;
            }
        }
        if ($handles === []) {
            Log::warning('CBZ: cannot open the lock files in ' . static::directory());

            return null;
        }
        $won = null;
        while (true) {
            foreach ($handles as $handle) {
                if (flock($handle, LOCK_EX | LOCK_NB)) {
                    $won = $handle;
                    break 2;
                }
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(self::POLL_MICROSECONDS);
        }
        foreach ($handles as $handle) {
            if ($handle !== $won) {
                fclose($handle);
            }
        }

        return $won;
    }
}
