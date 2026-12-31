<?php

namespace App\Downloads;

use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\DownloadBlock;
use App\DownloadEvent;
use App\DownloadGrab;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The nightly tidy-up of the download inboxes (downloads:tidy): the
 * audiobook inbox (novarr.audiobooks.inbox, also the owner's drop-in folder),
 * the books download inbox (novarr.books.download_inbox) and the comics
 * inbox (novarr.comics.inbox, also a drop-in folder; a usenet / dropped-in
 * comic is deleted by its import, so what is left here is torrents'), with
 * the same rules for all three.
 *
 * What it deletes, and only that:
 *   - a finished download Novarr already IMPORTED (or whose release was at
 *     fault for its failure) whose files were left behind: a torrent's
 *     (imports copy them, so it can seed) once Transmission no longer has the
 *     torrent, a usenet one at once;
 *   - one that failed for Novarr's own reasons (a full disk, a permission, an
 *     error on the way) FAILED_DAYS after it did: until then its files are
 *     there to import again from Downloads. DownloadGrab::fail() blocklists
 *     a release at fault and not the others, which is how they are told apart;
 *   - {audiobook inbox}/_failed entries (unreadable files, with their
 *     .reason.txt) older than FAILED_DAYS;
 *   - anything else in the BOOKS inbox (a file the owner put there by hand:
 *     nothing imports those by itself) once nothing in it has arrived or
 *     changed for novarr.books.inbox_keep_days (30; 0 = kept for ever);
 *   - readers' audiobook uploads (App\Audiobooks\AudiobookUploads::tidy(),
 *     {audiobooks root}/_uploads): one abandoned while uploading (no chunk
 *     for novarr.audiobooks.uploads.abandoned_hours, 48 h), row and files;
 *     the leftover files of declined / failed ones. Done whether or not
 *     Transmission answers (no torrent ever uses _uploads); a PENDING (or
 *     processing) upload is never touched.
 *
 * What it never deletes:
 *   - anything a torrent in Transmission uses: ANY torrent (Novarr's or one
 *     the owner added by hand), in ANY state (seeding, paused, stopped,
 *     errored), whose name is the entry's — checked against Transmission's
 *     full list every run;
 *   - anything at all when Transmission is set up but cannot be asked (the
 *     list is unknown: the whole run deletes nothing);
 *   - an entry of the audiobook or comics inbox no grab accounts for (a file
 *     the owner dropped in and the scanner has not imported yet, or anything
 *     else);
 *   - a grab that is still queued, downloading or completed-not-imported.
 */
class InboxTidy
{
    /** Unreadable audiobook files are kept this long in _failed, to be looked at; so is a download that failed for Novarr's own reasons, to be tried again. */
    public const FAILED_DAYS = 30;

    public function __construct(private Transmission $transmission)
    {
    }

    /**
     * @return array{deleted: list<string>, kept: list<string>, problem: ?string}
     */
    public function run(bool $dryRun = false): array
    {
        $deleted = [];
        $kept = [];

        // Readers' uploads first: nothing to do with torrents.
        try {
            $deleted = app(\App\Audiobooks\AudiobookUploads::class)->tidy($dryRun);
        } catch (\Throwable $e) {
            Log::warning('Downloads tidy-up: audiobook uploads not tidied: ' . $e->getMessage());
        }
        // The owner's comic uploads left half-sent (App\Comics\ComicUploads).
        try {
            $deleted = array_merge($deleted, app(\App\Comics\ComicUploads::class)->tidy($dryRun));
        } catch (\Throwable $e) {
            Log::warning('Downloads tidy-up: comic uploads not tidied: ' . $e->getMessage());
        }

        // Every torrent Transmission has, by name: never touched.
        $seeding = [];
        if (Downloads::transmissionConfigured()) {
            try {
                foreach ($this->transmission->all() as $torrent) {
                    $seeding[mb_strtolower(trim((string) ($torrent['name'] ?? '')))] = true;
                }
            } catch (\Throwable $e) {
                Log::warning('Downloads tidy-up: Transmission could not be asked, nothing deleted: ' . $e->getMessage());

                return ['deleted' => $deleted, 'kept' => [], 'problem' => 'Transmission could not be asked, so nothing was deleted from the inboxes: ' . $e->getMessage()];
            }
        }

        foreach ([DownloadGrab::KIND_AUDIOBOOK => AudiobookLibrary::inbox(), DownloadGrab::KIND_EBOOK => Downloads::booksInbox(), DownloadGrab::KIND_COMIC => \App\Comics\ComicLibrary::inbox()] as $kind => $inbox) {
            if (!is_dir($inbox)) {
                continue;
            }
            foreach (scandir($inbox) ?: [] as $name) {
                if ($name === '.' || $name === '..' || $name === AudiobookInbox::FAILED_DIR || str_starts_with($name, '.')) {
                    continue;
                }
                $verdict = $this->verdict($kind, $name, $seeding, $grab);
                if ($verdict === null && $grab === null && $kind === DownloadGrab::KIND_EBOOK && !isset($seeding[mb_strtolower($name)])) {
                    $verdict = self::oldLeftover("{$inbox}/{$name}");
                }
                if ($verdict === null) {
                    $kept[] = "{$name}";
                    continue;
                }
                if (!$dryRun && !self::remove("{$inbox}/{$name}")) {
                    $kept[] = "{$name} (could not be deleted)";
                    continue;
                }
                $deleted[] = "{$name} — {$verdict}";
                if (!$dryRun) {
                    // What a Mac writes beside a file it copies to a share.
                    if (is_file("{$inbox}/._{$name}")) {
                        @unlink("{$inbox}/._{$name}");
                    }
                    // Under its grab, so History shows it in that release's timeline.
                    DownloadEvent::log(DownloadEvent::TIDIED, $name, $verdict, $grab);
                }
            }
        }

        // Unreadable audiobook / comic files, after FAILED_DAYS (their .reason.txt goes with them).
        foreach ([AudiobookLibrary::inbox(), \App\Comics\ComicLibrary::inbox()] as $failedInbox) {
            $failedDir = $failedInbox . '/' . AudiobookInbox::FAILED_DIR;
            if (is_dir($failedDir)) {
                $cutoff = now()->subDays(self::FAILED_DAYS)->getTimestamp();
                foreach (scandir($failedDir) ?: [] as $name) {
                    if ($name === '.' || $name === '..' || str_ends_with($name, '.reason.txt')) {
                        continue;
                    }
                    $path = "{$failedDir}/{$name}";
                    // A torrent's files never land in _failed, but check anyway.
                    if (isset($seeding[mb_strtolower($name)]) || (int) @filemtime($path) > $cutoff) {
                        continue;
                    }
                    if (!$dryRun) {
                        self::remove($path);
                        @unlink("{$failedDir}/{$name}.reason.txt");
                        DownloadEvent::log(DownloadEvent::TIDIED, $name, 'Unreadable, kept ' . self::FAILED_DAYS . ' days in _failed.');
                    }
                    $deleted[] = "_failed/{$name} — unreadable, older than " . self::FAILED_DAYS . ' days';
                }
            }
        }

        return ['deleted' => $deleted, 'kept' => $kept, 'problem' => null];
    }

    /**
     * Why this inbox entry may go, or null to keep it.
     *
     * @param  array<string, true>  $seeding  every torrent's name (lower case)
     * @param  ?DownloadGrab  $grab  set to the grab it is the download of, when known
     */
    private function verdict(string $kind, string $name, array $seeding, ?DownloadGrab &$grab = null): ?string
    {
        $grab = null;
        if (isset($seeding[mb_strtolower($name)])) {
            return null; // a torrent uses it
        }
        $grab = DownloadGrab::where('kind', $kind)->where('completed_path', $name)->orderByDesc('id')->first();
        if ($grab === null) {
            return null; // not a download Novarr knows: the owner's, or not imported yet
        }
        if (!in_array($grab->status, [DownloadGrab::STATUS_IMPORTED, DownloadGrab::STATUS_FAILED], true)) {
            return null; // still being downloaded or imported
        }
        if ($grab->status === DownloadGrab::STATUS_FAILED && !self::releaseWasAtFault($grab)) {
            return $grab->updated_at !== null && $grab->updated_at->lt(now()->subDays(self::FAILED_DAYS))
                ? "failed on Novarr's side, and not imported again in " . self::FAILED_DAYS . ' days'
                : null;
        }
        if ($grab->protocol === DownloadGrab::TORRENT) {
            return $grab->status === DownloadGrab::STATUS_IMPORTED
                ? 'imported, and its torrent is no longer in Transmission'
                : 'failed, and its torrent is no longer in Transmission';
        }

        return $grab->status === DownloadGrab::STATUS_IMPORTED ? 'imported (usenet)' : 'failed (usenet)';
    }

    /**
     * Did its last failure blocklist the release (FailedDownloads::blocklist())?
     * By the grab and the reason: a release blocklisted by another grab, or by
     * an earlier failure of this one, says nothing about this failure. In
     * doubt it is not, and the files are kept a while.
     */
    private static function releaseWasAtFault(DownloadGrab $grab): bool
    {
        return DownloadBlock::where('grab_id', $grab->id)->where('reason', $grab->error)->exists();
    }

    /** Why a books inbox entry no grab accounts for may go: it has been there, unchanged, too long. Null to keep it. */
    private static function oldLeftover(string $path): ?string
    {
        $days = (int) config('novarr.books.inbox_keep_days', 30);
        if ($days <= 0) {
            return null;
        }
        $changed = self::lastChanged($path);

        return $changed !== null && $changed < now()->subDays($days)->getTimestamp()
            ? "not a download of Novarr's, in the books inbox for more than {$days} days"
            : null;
    }

    /**
     * When the newest thing in it arrived or last changed; null when any of
     * it cannot be read. By the change time, not the modified time: a copy
     * keeps the original's modified time, so a book copied in today can say 2022.
     */
    private static function lastChanged(string $path): ?int
    {
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }
        $newest = (int) $stat['ctime'];
        if (is_link($path) || !is_dir($path)) {
            return $newest;
        }
        $names = @scandir($path);
        if ($names === false) {
            return null;
        }
        foreach (array_diff($names, ['.', '..']) as $name) {
            $inside = self::lastChanged("{$path}/{$name}");
            if ($inside === null) {
                return null;
            }
            $newest = max($newest, $inside);
        }

        return $newest;
    }

    private static function remove(string $path): bool
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }

        return is_dir($path) && File::deleteDirectory($path);
    }
}
