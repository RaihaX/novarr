<?php

namespace App\Downloads;

use App\DownloadGrab;
use App\Services\AdminAlert;
use App\Services\Requests\RequestNotifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * `downloads:poll` (every 2 minutes; "Check now" on the Downloads page):
 * asks NZBGet and Transmission how the grabs still in them are doing
 * (one listgroups + history, one torrent-get, whatever the number of
 * grabs) and moves each App\DownloadGrab along:
 *
 *   queued / downloading  progress 0–100 (and the download's current name)
 *   completed             finished in the client; completed_path is its
 *                         name in the inbox (NZBGet: the basename of the
 *                         history's FinalDir, else DestDir; Transmission:
 *                         the torrent's name, its top file or folder)
 *   failed                NZBGet's history says FAILURE / DELETED…,
 *                         Transmission reports a local error (3: disk full,
 *                         no permission), the client no longer has it
 *                         (MISSING_POLLS polls in a row), or its progress
 *                         has not moved for stall_hours (6) of downloading
 *                         (time queued or paused does not count);
 *                         a failed grab is blocklisted and its wanted item
 *                         searched again (App\Downloads\FailedDownloads);
 *                         not for Transmission's local error, which is its
 *                         machine's problem, not the release's
 *
 * Then every completed ebook is taken into the review queue
 * (App\Downloads\BookDownloads), each on its own: one that throws is failed
 * and the owner told, and the rest go on. Completed audiobooks wait for
 * `audiobooks:scan` (App\Downloads\AudiobookGrabs tells it whose entry it
 * is). A client that cannot be reached leaves its grabs as they are (the
 * problem is reported) and is asked again next time. Last, the failures
 * whose target has arrived another way are settled (App\Downloads\
 * SettledFailures).
 */
class DownloadPoller
{
    /** A grab its client has not listed for this long (seconds)… */
    public const MISSING_AFTER = 600;

    /** …and in this many polls in a row is failed: a client that has just restarted may not list it yet. */
    public const MISSING_POLLS = 3;

    private const LOCK = 'downloads_poll';

    public const LAST_POLL_KEY = 'downloads.last_poll';

    public function __construct(private NzbGet $nzbget, private Transmission $transmission, private BookDownloads $books)
    {
    }

    /**
     * @return array{checked: int, completed: int, imported: int, failed: int, problems: list<string>, busy: bool}
     */
    public function poll(): array
    {
        $counts = ['checked' => 0, 'completed' => 0, 'imported' => 0, 'failed' => 0, 'problems' => [], 'busy' => false];
        $lock = Cache::lock(self::LOCK, 300);
        if (!$lock->get()) {
            $counts['busy'] = true;

            return $counts;
        }

        try {
            $active = DownloadGrab::whereIn('status', DownloadGrab::ACTIVE)->orderBy('id')->get();
            $counts['checked'] = $active->count();

            $usenet = $active->where('client', DownloadGrab::NZBGET);
            if ($usenet->isNotEmpty()) {
                try {
                    $this->pollNzbGet($usenet->all(), $counts);
                } catch (DownloadFailed $e) {
                    $counts['problems'][] = $e->getMessage();
                }
            }

            $torrents = $active->where('client', DownloadGrab::TRANSMISSION);
            if ($torrents->isNotEmpty()) {
                try {
                    $this->pollTransmission($torrents->all(), $counts);
                } catch (DownloadFailed $e) {
                    $counts['problems'][] = $e->getMessage();
                }
            }

            // Finished ebooks into the review queue.
            foreach (DownloadGrab::where('kind', DownloadGrab::KIND_EBOOK)->where('status', DownloadGrab::STATUS_COMPLETED)->orderBy('id')->get() as $grab) {
                try {
                    $result = $this->books->import($grab);
                } catch (\Throwable $e) {
                    // One book's trouble is not the next one's.
                    $counts['problems'][] = $this->importBroke($grab, $e);
                    $counts['failed']++;

                    continue;
                }
                if ($result === DownloadGrab::STATUS_IMPORTED) {
                    $counts['imported']++;
                } elseif ($result === DownloadGrab::STATUS_FAILED) {
                    $counts['failed']++;
                }
            }
        } finally {
            $lock->release();
        }

        Cache::forever(self::LAST_POLL_KEY, ['at' => now()->toIso8601String()] + $counts);

        // Failures whose book or audiobook has arrived another way (this
        // poll's imports included) stop needing the owner. Never throws.
        app(SettledFailures::class)->settle();

        return $counts;
    }

    /**
     * Taking a finished ebook in threw: logged, the grab failed (nothing says
     * its release is bad, and its files stay to be imported again) and the
     * owner told, once: a grab that cannot even be marked failed is tried
     * again on every poll. Never throws.
     *
     * @return string  what happened, for the poll's problems
     */
    private function importBroke(DownloadGrab $grab, \Throwable $e): string
    {
        Log::error("Downloads: taking in grab {$grab->id} failed: " . $e->getMessage(), ['exception' => $e]);
        $title = (string) $grab->title;
        $message = "The finished download \u{201C}{$title}\u{201D} could not be taken in (" . rtrim(Str::limit($e->getMessage(), 200), '.') . ').';
        try {
            $grab->refresh();
            if ($grab->status === DownloadGrab::STATUS_COMPLETED) {
                $grab->fail($message, false);
            }
        } catch (\Throwable $again) {
            Log::error("Downloads: grab {$grab->id} could not be marked failed: " . $again->getMessage());
        }
        try {
            if (Cache::add("downloads.import_broke.{$grab->id}", true, now()->addDay())) {
                app(AdminAlert::class)->send("Download not taken in: {$title}", $message . ' The reason is in the log; look it over on the Downloads page.',
                    RequestNotifier::adminBase() . route('downloads.index', [], false),
                    ['eyebrow' => 'Downloads', 'tone' => 'warning', 'button' => 'Open Downloads']);
            }
        } catch (\Throwable $again) {
            Log::error("Downloads: the owner could not be told about grab {$grab->id}: " . $again->getMessage());
        }

        return $message;
    }

    /** @param list<DownloadGrab> $grabs */
    private function pollNzbGet(array $grabs, array &$counts): void
    {
        $queue = $this->nzbget->queue();
        $history = $this->nzbget->history();
        $rate = $this->nzbget->downloadRate();

        foreach ($grabs as $grab) {
            $id = (int) $grab->client_ref;
            if (isset($queue[$id])) {
                $group = $queue[$id];
                $waiting = in_array(strtoupper((string) ($group['Status'] ?? '')), ['QUEUED', 'PAUSED', 'FETCHING'], true);
                $name = trim((string) ($group['NZBName'] ?? ''));
                $left = (float) ($group['RemainingSizeMB'] ?? 0) * 1048576;
                $this->progress($grab, [
                    'status' => $waiting && NzbGet::progress($group) === 0 ? DownloadGrab::STATUS_QUEUED : DownloadGrab::STATUS_DOWNLOADING,
                    'progress' => min(99, NzbGet::progress($group)),
                    'completed_path' => $name !== '' ? mb_substr(basename($name), 0, 500) : $grab->completed_path,
                    // Rough: what is left at the server's current speed.
                    'eta_seconds' => !$waiting && $rate > 0 ? (int) min(4294967295, round($left / $rate)) : null,
                ], strtoupper((string) ($group['Status'] ?? '')) === 'DOWNLOADING', $counts);

                continue;
            }
            if (isset($history[$id])) {
                $item = $history[$id];
                $status = (string) ($item['Status'] ?? '');
                if (NzbGet::succeeded($status)) {
                    $dir = (string) (($item['FinalDir'] ?? '') ?: ($item['DestDir'] ?? ''));
                    $this->complete($grab, $dir !== '' ? basename(rtrim($dir, '/')) : (string) ($item['Name'] ?? $grab->completed_path));
                    $counts['completed']++;
                } else {
                    $grab->forceFill(['polled_at' => now()])->fail('NZBGet could not finish the download (' . ($status ?: 'no status') . ').');
                    $counts['failed']++;
                }

                continue;
            }
            $this->missing($grab, 'NZBGet', $counts);
        }
    }

    /** @param list<DownloadGrab> $grabs */
    private function pollTransmission(array $grabs, array &$counts): void
    {
        $torrents = $this->transmission->torrents(array_values(array_filter(array_map(fn($g) => (string) $g->client_ref, $grabs))));

        foreach ($grabs as $grab) {
            $torrent = $torrents[strtolower((string) $grab->client_ref)] ?? null;
            if ($torrent === null) {
                $this->missing($grab, 'Transmission', $counts);

                continue;
            }
            $name = trim((string) ($torrent['name'] ?? ''));
            if ((int) ($torrent['error'] ?? 0) === Transmission::ERROR_LOCAL) {
                $grab->forceFill(['polled_at' => now()])->fail('Transmission: ' . (trim((string) ($torrent['errorString'] ?? '')) ?: 'the download stopped with an error.'), false);
                $counts['failed']++;

                continue;
            }
            if (Transmission::complete($torrent)) {
                $this->complete($grab, $name !== '' ? $name : (string) $grab->completed_path);
                $counts['completed']++;

                continue;
            }
            $progress = Transmission::progress($torrent);
            $eta = (int) ($torrent['eta'] ?? -1);
            $this->progress($grab, [
                // 3: waiting to download; 0 with nothing yet: stopped before it started.
                'status' => in_array((int) ($torrent['status'] ?? 0), [0, 3], true) && $progress === 0 ? DownloadGrab::STATUS_QUEUED : DownloadGrab::STATUS_DOWNLOADING,
                'progress' => min(99, $progress),
                'completed_path' => $name !== '' ? mb_substr(basename($name), 0, 500) : $grab->completed_path,
                // A tracker's complaint (error 1–2) is shown, the download goes on.
                'error' => (int) ($torrent['error'] ?? 0) > 0 ? mb_substr((string) ($torrent['errorString'] ?? ''), 0, 1000) : null,
                'eta_seconds' => $eta >= 0 ? $eta : null,
            ], (int) ($torrent['status'] ?? 0) === 4, $counts);
        }
    }

    /**
     * Save a grab's progress; one whose progress has not moved for
     * novarr.downloads.stall_hours is failed (blocklisted, replaced). Only
     * time the client spends downloading it ($downloading) counts: while it
     * is queued behind others, paused (by hand, or by a full disk) or being
     * unpacked the clock is moved along, so the hours start when it
     * (re)starts.
     */
    private function progress(DownloadGrab $grab, array $fields, bool $downloading, array &$counts): void
    {
        if (!$downloading || (int) $fields['progress'] > (int) $grab->progress || $grab->progress_at === null) {
            $fields['progress_at'] = now();
        }
        $grab->forceFill($fields + ['polled_at' => now(), 'missing_polls' => null])->save();

        $stall = (float) config('novarr.downloads.stall_hours', 6);
        $since = $grab->progress_at ?? $grab->created_at;
        if ($stall > 0 && $since !== null && $since->diffInMinutes(now()) >= $stall * 60) {
            $hours = rtrim(rtrim(number_format($stall, 1), '0'), '.');
            $grab->fail("No progress for {$hours} " . ($stall == 1 ? 'hour' : 'hours') . ' (stuck at ' . (int) $grab->progress . '%).');
            $counts['failed']++;
        }
    }

    private function complete(DownloadGrab $grab, string $name): void
    {
        $grab->forceFill([
            'status' => DownloadGrab::STATUS_COMPLETED,
            'progress' => 100,
            'completed_path' => mb_substr(basename($name), 0, 500),
            'completed_at' => now(),
            'eta_seconds' => null,
            'error' => null,
            'polled_at' => now(),
            'missing_polls' => null,
        ])->save();
        \App\DownloadEvent::log(\App\DownloadEvent::COMPLETED, $grab->title, 'In the inbox as “' . $grab->completed_path . '”.', $grab);
        Log::info('Download finished', ['grab' => $grab->id, 'name' => $grab->completed_path]);
    }

    /**
     * The client does not list it (any more): failed once that has lasted
     * MISSING_POLLS polls and MISSING_AFTER seconds since it was last listed
     * (polled_at, which a poll without it leaves alone), or since the grab.
     */
    private function missing(DownloadGrab $grab, string $client, array &$counts): void
    {
        $grab->forceFill(['missing_polls' => min(65535, (int) $grab->missing_polls + 1)])->save();
        $since = $grab->polled_at ?? $grab->created_at;
        if ($grab->missing_polls < self::MISSING_POLLS || ($since !== null && $since->diffInSeconds(now()) < self::MISSING_AFTER)) {
            return;
        }
        $grab->forceFill(['polled_at' => now()])->fail("{$client} no longer has this download (removed from it?).");
        $counts['failed']++;
    }
}
