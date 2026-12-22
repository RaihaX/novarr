<?php

namespace App\Audiobooks;

use App\Downloads\AudiobookGrabs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The drop-in folder (config novarr.audiobooks.inbox), read by
 * `audiobooks:scan` every 10 minutes.
 *
 * Each top-level entry is one audiobook: a single audio file, or a folder
 * whose audio files (natural order of their paths, so "CD1/…" plays before
 * "CD2/…" and "2.mp3" before "10.mp3") are its parts. Hidden entries and
 * {inbox}/_failed are not entries.
 *
 * Still copying? An entry is imported only once its files' sizes and
 * modification times (and the list of files) have not changed for
 * novarr.audiobooks.settle_seconds (2 minutes): each scan remembers the
 * entry's signature and since when it has been the same (the cache), so a
 * copy over the network that takes an hour is never imported half way.
 * Download leftovers (.part, .crdownload …) keep it waiting. With the
 * scan every 10 minutes an entry usually goes in on the scan after the one
 * that first saw it.
 *
 * What cannot be imported (App\Audiobooks\ImportFailed: unreadable, no
 * audio in it, already in the library) is moved to {inbox}/_failed/ with
 * a "{name}.reason.txt" beside it; nothing is ever deleted. The owner can
 * put it back (retry()) from the Audiobooks page.
 *
 * Packed entries (App\Audiobooks\PackedAudiobook): an entry with no audio
 * of its own but a .rar (with its volumes), .7z or .zip is unpacked into a
 * work folder on the library's disk and imported from there; the archive is
 * then removed from the inbox (a torrent's stays, seeding). One that cannot
 * be unpacked goes to _failed like any other.
 *
 * Grabbed downloads (App\Downloads\AudiobookGrabs): an entry that is a
 * download still in NZBGet / Transmission waits whatever its sizes say; a
 * finished one is imported for the book it was grabbed for, a torrent's
 * copied (it keeps seeding) and then skipped while it stays here; a
 * torrent's failed import stays in place (not _failed), the grab says why.
 */
class AudiobookInbox
{
    public const FAILED_DIR = '_failed';

    public const REASON_SUFFIX = '.reason.txt';

    /** Names a download / copy in progress gives its files. */
    public const PARTIAL_EXTENSIONS = ['part', 'partial', 'tmp', 'crdownload', 'download', '!qb', '!ut', 'filepart'];

    private const SCAN_LOCK = 'audiobooks_scan';

    public const LAST_SCAN_KEY = 'audiobooks.last_scan';

    /** Entry states (status()). */
    public const COPYING = 'copying';
    public const SETTLING = 'settling';
    public const READY = 'ready';

    public function __construct(private AudiobookImporter $importer, private AudioProbe $probe, private PackedAudiobook $packed)
    {
    }

    /**
     * Import every stable entry (or only $only, an entry's name). A dry
     * run imports and moves nothing (it still learns the signatures).
     * $report is told about each entry: (name, result, message), result
     * one of imported | failed | waiting | would_import | skipped.
     *
     * @return array{imported: int, failed: int, waiting: int, problem: ?string, busy: bool}
     */
    public function scan(?string $only = null, bool $dryRun = false, ?callable $report = null): array
    {
        $counts = ['imported' => 0, 'failed' => 0, 'waiting' => 0, 'problem' => null, 'busy' => false];
        $say = function (string $name, string $result, string $message = '') use ($report) {
            if ($report) {
                $report($name, $result, $message);
            }
        };

        if (($problem = $this->probe->problem()) !== null) {
            $counts['problem'] = $problem;
            $this->remember($counts);

            return $counts;
        }

        $lock = Cache::lock(self::SCAN_LOCK, 3600);
        if (!$lock->get()) {
            $counts['busy'] = true;

            return $counts;
        }

        try {
            if (!$dryRun) {
                $this->ensureFolders();
                // Under the lock: any work folder left is from a scan that died half way.
                $this->packed->discardLeftovers();
            }
            $entries = $this->entries();
            if ($only !== null) {
                $only = basename(rtrim($only, '/'));
                $entries = array_values(array_filter($entries, fn($e) => $e['name'] === $only));
                if ($entries === []) {
                    $counts['problem'] = "Nothing called “{$only}” is in the audiobooks inbox.";

                    return $counts;
                }
            }

            foreach ($entries as $entry) {
                // A grabbed download (App\Downloads\AudiobookGrabs): still
                // downloading, or a torrent that stays here to seed.
                if (($held = AudiobookGrabs::hold($entry['name'])) !== null) {
                    if ($held[0] === AudiobookGrabs::DOWNLOADING) {
                        $counts['waiting']++;
                    }
                    $say($entry['name'], $held[0] === AudiobookGrabs::DOWNLOADING ? 'waiting' : 'skipped', $held[1]);

                    continue;
                }
                $state = $this->observe($entry);
                if ($state !== self::READY) {
                    $counts['waiting']++;
                    $say($entry['name'], 'waiting', $state === self::COPYING ? 'still being copied' : 'waiting for the copy to settle');

                    continue;
                }
                if ($dryRun) {
                    $say($entry['name'], 'would_import', $entry['audio'] === [] && PackedAudiobook::archives($entry['path']) !== []
                        ? 'an archive, to unpack'
                        : count($entry['audio']) . ' audio ' . (count($entry['audio']) === 1 ? 'file' : 'files'));

                    continue;
                }

                $packed = null;
                $keepArchive = false;
                try {
                    // A grab's entry: its book, and copy (not move) for a torrent.
                    $options = AudiobookGrabs::options($entry['name']);
                    $import = $entry;
                    // Packed (.rar, .7z, .zip): unpacked into a work folder, imported from there.
                    $packed = $this->packed->unpack($entry);
                    if ($packed !== null) {
                        if ($packed['problem'] !== null) {
                            throw new ImportFailed($packed['problem'], !$packed['local']);
                        }
                        // Named as the archive without ".rar" (the title when the files have none).
                        $name = $entry['kind'] === 'file' ? pathinfo($entry['name'], PATHINFO_FILENAME) : $entry['name'];
                        $import = $this->describeFolder($name, $packed['dir']);
                        $keepArchive = (bool) ($options['copy'] ?? false);
                        $options['copy'] = false; // the work folder is Novarr's own
                    }
                    $audiobook = $this->importer->import($import, $options);
                    if ($packed !== null && !$keepArchive) {
                        // Its audio is in the library now; a torrent's archive stays to seed.
                        $this->removeImportedArchive($entry['path']);
                    }
                    AudiobookGrabs::imported($entry['name'], $audiobook);
                    // In another language than the library's: its grab noted and
                    // blocklisted, the wants re-opened (ForeignAudiobooks).
                    app(ForeignAudiobooks::class)->consequences($audiobook->fresh() ?? $audiobook);
                    $this->forget($entry['name']);
                    $counts['imported']++;
                    $say($entry['name'], 'imported', "#{$audiobook->id} “{$audiobook->title}”" . ($audiobook->novel_id ? ' (matched to a book)' : ' (unmatched: ' . $audiobook->match_note . ')'));
                } catch (ImportFailed $e) {
                    // A torrent's files stay where they are (seeding); the grab says why.
                    if (!AudiobookGrabs::failed($entry['name'], $e->getMessage(), $e->releaseAtFault)) {
                        $this->fail($entry['path'], $e->getMessage());
                    }
                    $this->forget($entry['name']);
                    $counts['failed']++;
                    $say($entry['name'], 'failed', $e->getMessage());
                } finally {
                    if ($packed !== null) {
                        $this->packed->discard($packed['dir']);
                    }
                }
            }
        } finally {
            $lock->release();
        }

        if (!$dryRun) {
            $this->remember($counts);
        }

        return $counts;
    }

    /**
     * The inbox's entries, oldest name first. Each: name, path, kind
     * (file | folder), audio (paths relative to the entry, natural order),
     * others (the rest), size_bytes, signature, partial (download
     * leftovers in it).
     *
     * @return list<array{name: string, path: string, kind: string, audio: list<string>, others: list<string>, size_bytes: int, signature: string, partial: bool}>
     */
    public function entries(): array
    {
        $inbox = AudiobookLibrary::inbox();
        if (!is_dir($inbox)) {
            return [];
        }

        $out = [];
        foreach (scandir($inbox) ?: [] as $name) {
            if ($name === '.' || $name === '..' || $name === self::FAILED_DIR || str_starts_with($name, '.')) {
                continue;
            }
            $path = $inbox . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            $entry = is_dir($path) ? $this->describeFolder($name, $path) : $this->describeFile($name, $path);
            if ($entry !== null) {
                $out[] = $entry;
            }
        }
        usort($out, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }

    private function describeFile(string $name, string $path): ?array
    {
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }

        return [
            'name' => $name,
            'path' => $path,
            'kind' => 'file',
            'audio' => AudiobookLibrary::isAudio($name) ? [''] : [],
            'others' => AudiobookLibrary::isAudio($name) ? [] : [''],
            'size_bytes' => (int) $stat['size'],
            'signature' => sha1($name . ':' . $stat['size'] . ':' . $stat['mtime']),
            'partial' => self::isPartial($name),
        ];
    }

    private function describeFolder(string $name, string $path): array
    {
        $audio = [];
        $others = [];
        $size = 0;
        $signature = [];
        $partial = false;

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($path) + 1);
                $signature[] = $relative . ':' . $file->getSize() . ':' . $file->getMTime();
                $base = $file->getFilename();
                if (self::isPartial($base)) {
                    $partial = true;
                }
                // Hidden files (".DS_Store", rsync's ".name.XXXX" while it
                // copies) are never parts; they are carried along as extras.
                if (!str_starts_with($base, '.') && AudiobookLibrary::isAudio($base)) {
                    $audio[] = $relative;
                    $size += (int) $file->getSize();
                } else {
                    $others[] = $relative;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Audiobooks inbox: cannot read {$path}: " . $e->getMessage());
            $partial = true;
        }

        usort($audio, 'strnatcasecmp');
        sort($signature);

        return [
            'name' => $name,
            'path' => $path,
            'kind' => 'folder',
            'audio' => $audio,
            'others' => $others,
            'size_bytes' => $size,
            'signature' => sha1(implode("\n", $signature)),
            'partial' => $partial,
        ];
    }

    public static function isPartial(string $name): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::PARTIAL_EXTENSIONS, true);
    }

    /**
     * Note the entry's signature now and say where it stands: copying (a
     * download leftover in it, or changed since it was last seen),
     * settling (unchanged, not for long enough yet) or ready.
     */
    public function observe(array $entry): string
    {
        $settle = max(0, (int) config('novarr.audiobooks.settle_seconds', 120));
        $key = $this->seenKey($entry['name']);
        $seen = Cache::get($key);
        $now = now()->getTimestamp();

        if ($entry['partial']) {
            Cache::put($key, ['signature' => $entry['signature'], 'since' => $now], 86400 * 7);

            return self::COPYING;
        }
        if ($settle === 0) {
            return self::READY;
        }
        if (!is_array($seen) || ($seen['signature'] ?? null) !== $entry['signature']) {
            Cache::put($key, ['signature' => $entry['signature'], 'since' => $now], 86400 * 7);

            return is_array($seen) ? self::COPYING : self::SETTLING;
        }

        return $now - (int) $seen['since'] >= $settle ? self::READY : self::SETTLING;
    }

    /** Seconds the entry has been unchanged (0 when not seen before). */
    public function stableFor(string $name): int
    {
        $seen = Cache::get($this->seenKey($name));

        if (!is_array($seen)) {
            return 0;
        }
        // Put back by Retry ("since forever"): as long as it needs.
        if ((int) $seen['since'] === 0) {
            return max(0, (int) config('novarr.audiobooks.settle_seconds', 120));
        }

        return max(0, now()->getTimestamp() - (int) $seen['since']);
    }

    private function forget(string $name): void
    {
        Cache::forget($this->seenKey($name));
    }

    private function seenKey(string $name): string
    {
        return 'audiobooks.inbox.seen.' . sha1($name);
    }

    /**
     * Remove an archive (a file or a folder of volumes) of the inbox whose
     * audiobook has just been imported from it: its audio is in the library.
     * Only a direct entry of the inbox, never a link's target.
     */
    private function removeImportedArchive(string $path): void
    {
        if (dirname($path) !== AudiobookLibrary::inbox() || basename($path) === self::FAILED_DIR) {
            return;
        }
        $gone = is_dir($path) && !is_link($path) ? File::deleteDirectory($path) : @unlink($path);
        if ($gone) {
            Log::info("Audiobooks inbox: {$path} unpacked and imported; the archive was removed.");
        } else {
            Log::warning("Audiobooks inbox: {$path} was imported, but the archive could not be removed.");
        }
    }

    /**
     * Move an entry to {inbox}/_failed with its reason beside it. Never
     * deletes: when the move itself fails the entry stays where it is
     * (logged) and is tried again next scan.
     */
    public function fail(string $path, string $reason): ?string
    {
        $this->ensureFolders();
        $target = self::uniquePath(AudiobookLibrary::failedDir(), basename($path));
        if (!@rename($path, $target)) {
            Log::warning("Audiobooks inbox: could not move {$path} to the failed folder ({$reason}).");

            return null;
        }
        @file_put_contents(
            $target . self::REASON_SUFFIX,
            'Not imported on ' . now()->toDayDateTimeString() . ":\n" . $reason . "\n\n"
            . "Fix it and move it back into the inbox (or use Retry on the Audiobooks page).\n"
        );
        Log::info("Audiobooks inbox: {$path} moved to _failed: {$reason}");

        return $target;
    }

    /**
     * The entries in {inbox}/_failed: name, reason, failed_at (unix time).
     *
     * @return list<array{name: string, reason: string, failed_at: ?int, kind: string}>
     */
    public function failed(): array
    {
        $dir = AudiobookLibrary::failedDir();
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.') || str_ends_with($name, self::REASON_SUFFIX)) {
                continue;
            }
            $reasonFile = $dir . '/' . $name . self::REASON_SUFFIX;
            $reason = is_file($reasonFile) ? (string) @file_get_contents($reasonFile) : '';
            $lines = array_values(array_filter(array_map('trim', explode("\n", $reason))));
            $out[] = [
                'name' => $name,
                'reason' => $lines[1] ?? ($lines[0] ?? 'No reason was written down.'),
                'failed_at' => is_file($reasonFile) ? (int) filemtime($reasonFile) : null,
                'kind' => is_dir($dir . '/' . $name) ? 'folder' : 'file',
            ];
        }
        usort($out, fn($a, $b) => ($b['failed_at'] ?? 0) <=> ($a['failed_at'] ?? 0));

        return $out;
    }

    /**
     * Put a failed entry back in the inbox, to be imported on the next scan
     * (counted as settled already: it has not changed in _failed).
     *
     * @return ?string  null when done, else why not
     */
    public function retry(string $name): ?string
    {
        if ($name === '' || $name !== basename($name) || $name === '.' || $name === '..' || str_ends_with($name, self::REASON_SUFFIX)) {
            return 'That is not an entry of the failed folder.';
        }
        $from = AudiobookLibrary::failedDir() . '/' . $name;
        if (!file_exists($from)) {
            return 'It is no longer in the failed folder.';
        }
        $to = self::uniquePath(AudiobookLibrary::inbox(), $name);
        if (!@rename($from, $to)) {
            return 'It could not be moved back into the inbox (check the folder’s permissions).';
        }
        @unlink($from . self::REASON_SUFFIX);

        $entry = is_dir($to) ? $this->describeFolder(basename($to), $to) : $this->describeFile(basename($to), $to);
        if ($entry !== null) {
            // Unchanged "since forever": settled whatever settle_seconds is.
            Cache::put($this->seenKey($entry['name']), ['signature' => $entry['signature'], 'since' => 0], 86400 * 7);
        }

        return null;
    }

    /** Delete a failed entry for good ("Delete" beside Retry); null when done, else why not. */
    public function discard(string $name): ?string
    {
        return self::deleteFailed(AudiobookLibrary::failedDir(), $name);
    }

    /**
     * Delete the entry $name of a failed folder, and its reason file: the
     * owner's decision that it is not needed (a duplicate drop, a wrong
     * file). Only a direct entry of that folder, never a path; a symbolic
     * link is removed as a link, what it points to is left alone. Shared
     * with the comics inbox (App\Comics\ComicInbox::discard()).
     *
     * @return ?string  null when it is gone, else why not (plain words)
     */
    public static function deleteFailed(string $failedDir, string $name): ?string
    {
        if ($name === '' || $name !== basename($name) || $name === '.' || $name === '..' || str_ends_with($name, self::REASON_SUFFIX)) {
            return 'That is not an entry of the failed folder.';
        }
        $path = $failedDir . '/' . $name;
        if (!file_exists($path) && !is_link($path)) {
            return 'It is no longer in the failed folder.';
        }

        $gone = is_dir($path) && !is_link($path) ? File::deleteDirectory($path) : @unlink($path);
        clearstatcache(true, $path);
        if (!$gone || file_exists($path)) {
            Log::warning("Inbox: the failed entry {$path} could not be deleted.");

            return 'It could not be deleted (check the folder’s permissions).';
        }
        @unlink($path . self::REASON_SUFFIX);
        Log::info("Inbox: the failed entry {$path} was deleted by the owner.");

        return null;
    }

    /**
     * What the Audiobooks page and GET /api/v1/audiobooks/inbox show:
     * the entries waiting (with their state), the failed ones and the last
     * scan.
     */
    public function status(): array
    {
        $pending = [];
        foreach ($this->entries() as $entry) {
            $held = AudiobookGrabs::hold($entry['name']);
            $state = $held !== null ? $held[0] : $this->observe($entry);
            $pending[] = [
                'name' => $entry['name'],
                'kind' => $entry['kind'],
                'audio_files' => count($entry['audio']),
                'size_bytes' => $entry['size_bytes'],
                'state' => $state,
                'stable_seconds' => $held !== null || $state === self::COPYING ? 0 : $this->stableFor($entry['name']),
            ] + ($held !== null ? ['note' => $held[1]] : []);
        }

        return [
            'inbox' => AudiobookLibrary::inbox(),
            'settle_seconds' => max(0, (int) config('novarr.audiobooks.settle_seconds', 120)),
            'pending' => $pending,
            'failed' => $this->failed(),
            'last_scan' => Cache::get(self::LAST_SCAN_KEY),
            'problem' => $this->probe->problem(),
        ];
    }

    /**
     * How often `audiobooks:scan` runs, in minutes: routes/console.php
     * schedules it everyTenMinutes(), which fires on the clock's 10-minute
     * boundaries (:00, :10, …). Change both together.
     */
    public const SCAN_EVERY_MINUTES = 10;

    /**
     * Seconds from $now (default now) until the next scheduled scan: the
     * next SCAN_EVERY_MINUTES boundary of the clock in the scheduler's
     * timezone (app.schedule_timezone, else the app's). On a boundary
     * itself that scan is running already: the one after.
     */
    public static function secondsToNextScan(?\DateTimeInterface $now = null): int
    {
        $tz = (string) (config('app.schedule_timezone') ?: config('app.timezone', 'UTC'));
        $at = \Carbon\CarbonImmutable::instance($now ?? now())->setTimezone($tz);
        $period = self::SCAN_EVERY_MINUTES * 60;
        $into = ((int) $at->format('i') * 60 + (int) $at->format('s')) % $period;

        return $period - $into;
    }

    /**
     * What happens next to a waiting inbox entry, in words for the owner
     * (Manage audiobooks), so an entry part way through its wait does not
     * look stuck. Pure. $state is status()'s; $nextScanIn the seconds until
     * the next scan (secondsToNextScan()), null when unknown. Null for a
     * state that has its own note (a download, a seeding torrent).
     *   copying   "Still being copied"
     *   settling  "Unchanged for 1 min; goes in once it has been still for
     *             2 min (next scan in about 6 min)"
     *   ready     "Goes in at the next scan, in about 6 min"
     */
    public static function nextStep(string $state, int $stableSeconds, int $settleSeconds, ?int $nextScanIn): ?string
    {
        $nextScan = match (true) {
            $nextScanIn === null => null,
            $nextScanIn < 60 => 'in under a minute',
            default => 'in about ' . self::minutes((int) ceil($nextScanIn / 60)),
        };

        return match ($state) {
            self::COPYING => 'Still being copied',
            self::SETTLING => 'Unchanged for ' . ($stableSeconds < 60 ? 'under a minute' : self::minutes(intdiv($stableSeconds, 60)))
                . '; goes in once it has been still for ' . ($settleSeconds < 60 ? "{$settleSeconds} s" : self::minutes((int) ceil($settleSeconds / 60)))
                . ($nextScan !== null ? " (next scan {$nextScan})" : ''),
            self::READY => 'Goes in at the next scan' . ($nextScan !== null ? ", {$nextScan}" : ''),
            default => null,
        };
    }

    /** "6 min", "1 h", "1 h 5 min". */
    private static function minutes(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        if ($hours === 0) {
            return "{$rest} min";
        }

        return $rest === 0 ? "{$hours} h" : "{$hours} h {$rest} min";
    }

    private function remember(array $counts): void
    {
        Cache::forever(self::LAST_SCAN_KEY, [
            'at' => now()->toIso8601String(),
            'imported' => $counts['imported'],
            'failed' => $counts['failed'],
            'waiting' => $counts['waiting'],
            'problem' => $counts['problem'],
        ]);
    }

    /** The inbox, its _failed folder and the library root, made when missing. */
    public function ensureFolders(): void
    {
        foreach ([AudiobookLibrary::inbox(), AudiobookLibrary::failedDir(), AudiobookLibrary::root()] as $dir) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }

    /** $dir/$name, or "$name (2)" … when that is taken (the extension kept). */
    public static function uniquePath(string $dir, string $name): string
    {
        $path = $dir . '/' . $name;
        if (!file_exists($path)) {
            return $path;
        }
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $ext !== '' && !is_dir($path) ? substr($name, 0, -strlen($ext) - 1) : $name;
        $suffix = $ext !== '' && !is_dir($path) ? '.' . $ext : '';
        for ($i = 2; ; $i++) {
            $candidate = "{$dir}/{$stem} ({$i}){$suffix}";
            if (!file_exists($candidate)) {
                return $candidate;
            }
        }
    }
}
