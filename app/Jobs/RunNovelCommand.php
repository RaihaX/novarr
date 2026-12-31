<?php

namespace App\Jobs;

use App\Support\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;

/**
 * Runs an artisan command in the background for the web UI. A real job class
 * (rather than a queued Closure) means the failed_jobs payload is readable —
 * the command and params show up in the Health failed-job detail. The
 * timeout is generous, and a single-novel download ends itself before it
 * (DOWNLOAD_MINUTES).
 */
class RunNovelCommand implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Long enough for a full TOC/chapter scrape. */
    public int $timeout = 3600;
    public int $tries = 1;

    /**
     * Minutes a queued single-novel download runs at most. A new series with
     * hundreds of chapters takes hours at a polite pace: instead of being
     * killed at $timeout (a failed job, and the rest of its chain never
     * runs), the command stops by itself and the scheduled downloader takes
     * the chapters left. Well under $timeout: one slow chapter and its wait
     * must still fit.
     */
    public const DOWNLOAD_MINUTES = 45;

    /** Set once handle() runs; tells the overlap guard the job wasn't skipped. */
    private bool $ran = false;

    public function __construct(
        public string $artisanCommand,
        public array $params,
        public string $jobId,
    ) {}

    /**
     * The same novel's scrape must never run twice at once (double-clicks,
     * or a TOC check while its chapter download is still going). A skipped
     * duplicate is dropped — not released, since $tries = 1 would turn a
     * release into a failure — and records a result so the UI's polling
     * ends with an explanation instead of spinning forever. The lock
     * expires a little after the job timeout so a killed worker can't
     * leave it held.
     *
     * This only dedupes queued UI jobs. Exclusion against the scheduler is
     * ChapterScraper::novelLock(), taken inside the command itself; its key
     * ("novel-scrape:{id}") must stay different from this middleware's
     * ("laravel-queue-overlap:…:novel:{id}") or a job would block itself.
     */
    public function middleware(): array
    {
        $key = self::overlapKey($this->artisanCommand, $this->params);
        if ($key === null) {
            return [];
        }

        return [
            function ($job, $next) use ($key) {
                $next($job);
                if (!$job->ran) {
                    $job->store([
                        'success' => false,
                        'exit_code' => 1,
                        'error' => "Skipped: the same command is already running ({$key}).",
                        'output' => '',
                    ]);
                }
            },
            (new WithoutOverlapping($key))
                ->dontRelease()
                ->expireAfter($this->timeout + 100),
        ];
    }

    /**
     * Lock key for overlapping runs: per novel when one is given, per
     * command for a full sweep, per chapter for single-chapter downloads.
     * Null (no guard) for other commands. Pure — unit tested.
     */
    public static function overlapKey(string $command, array $params): ?string
    {
        if (!empty($params['--chapter'])) {
            return 'chapter:' . (int) $params['--chapter'];
        }

        $novel = (int) ($params['novel'] ?? 0);
        if ($novel > 0) {
            // The two scrapers share one lock per novel (a TOC refresh and a
            // chapter download must not interleave). Maintenance commands
            // lock per command so a dry-run normalize isn't dropped just
            // because a scrape is running.
            return in_array($command, ['novel:toc', 'novel:chapter'], true)
                ? "novel:{$novel}"
                : "{$command}:novel:{$novel}";
        }

        if (in_array($command, ['novel:toc', 'novel:chapter'], true)) {
            return "{$command}:all";
        }

        return null;
    }

    /**
     * The params the command runs with: a single-novel novel:chapter gets a
     * time limit (DOWNLOAD_MINUTES) unless the dispatcher set one. Pure —
     * unit tested.
     */
    public static function commandParams(string $command, array $params): array
    {
        if ($command === 'novel:chapter' && (int) ($params['novel'] ?? 0) > 0
            && empty($params['--chapter']) && !array_key_exists('--max-minutes', $params)) {
            $params['--max-minutes'] = self::DOWNLOAD_MINUTES;
        }

        return $params;
    }

    /**
     * The queue for a command started from the web: the long jobs' own, when
     * they have one (LongQueue), for a series' download, a run over the whole
     * library (novel 0) and the storage walks; `commands` for the rest, a
     * single chapter included.
     */
    public static function queueFor(string $command, array $params): string
    {
        $long = empty($params['--chapter']) && (
            in_array($command, ['novel:chapter', 'storage:measure', 'storage:prune-leftovers'], true)
            || (array_key_exists('novel', $params) && (int) $params['novel'] === 0)
        );

        return $long ? LongQueue::name() : 'commands';
    }

    public function handle(): void
    {
        $this->ran = true;

        try {
            $exitCode = Artisan::call($this->artisanCommand, self::commandParams($this->artisanCommand, $this->params));
            $output = Artisan::output();

            // Keep the tail only — some commands (novel:info) emit megabytes.
            if (strlen($output) > 65536) {
                $output = "… (output truncated, showing last 64 KB)\n" . substr($output, -65536);
            }

            $this->store([
                'success' => $exitCode === 0,
                'exit_code' => $exitCode,
                'output' => $output,
            ]);
        } catch (\Throwable $e) {
            $this->store([
                'success' => false,
                'exit_code' => 1,
                'error' => $e->getMessage(),
                'output' => '',
            ]);
            throw $e; // let it land in failed_jobs too
        }
    }

    /**
     * Record the failure for the polling status endpoint when the job is
     * abandoned (e.g. timeout) so the UI doesn't poll forever.
     *
     * A job killed at its $timeout never reaches the command's finally, so
     * the novel lock it took (ChapterScraper::novelLock) would stay held for
     * its whole TTL and the sweep and novel:toc would skip the novel. The
     * worker calls this from its timeout handler before exiting ($tries = 1),
     * so the lock is force-released here. Only for the single-novel scrapes
     * that take that lock; a full sweep's per-novel locks can't be named
     * from here and lapse at their TTL.
     */
    public function failed(\Throwable $e): void
    {
        $novelId = (int) ($this->params['novel'] ?? 0);
        if ($novelId > 0 && empty($this->params['--chapter'])
            && in_array($this->artisanCommand, ['novel:toc', 'novel:chapter'], true)) {
            \App\Console\Commands\ChapterScraper::novelLock($novelId)->forceRelease();
        }

        $this->store([
            'success' => false,
            'exit_code' => 1,
            'error' => $e->getMessage(),
            'output' => '',
        ]);
    }

    private function store(array $result): void
    {
        cache()->put(
            "command_result_{$this->jobId}",
            $result + ['command' => $this->artisanCommand, 'completed_at' => now()->toIso8601String()],
            now()->addHours(1)
        );
    }
}
