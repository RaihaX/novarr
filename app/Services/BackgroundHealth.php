<?php

namespace App\Services;

use App\Support\LongQueue;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;

/**
 * Whether the work nobody watches is still going on: the scheduler (its
 * heartbeat, `scheduler_last_run`, written every minute by
 * routes/console.php), the queue (how long the oldest job has waited) and
 * the nightly local backup (the age of the newest one).
 *
 * The ages are read by queue:health-check too; report() is the public probe
 * GET /api/health/background, for an uptime monitor outside this machine:
 * when cron stops, nothing scheduled here can tell anyone. Limits:
 * config novarr.health.
 */
class BackgroundHealth
{
    /** The queues every worker drains, in priority order (queues() adds the long jobs' own). */
    public const QUEUES = ['commands', 'default'];

    public const OK = 'ok';
    public const STALE = 'stale';

    /** Not checked: turned off, or nothing here to read. */
    public const SKIPPED = 'skipped';

    /** The newest backup's time, kept this long: the probe is public and lists a folder for it. */
    private const BACKUP_CACHE_SECONDS = 300;

    /** @return list<string> every queue Novarr puts jobs on: QUEUES, and the long jobs' when they have one (LongQueue) */
    public static function queues(): array
    {
        return LongQueue::isSeparate() ? [...self::QUEUES, LongQueue::name()] : self::QUEUES;
    }

    /** When the scheduler last ran; null when it never did (or the cache was cleared). */
    public function schedulerLastRun(): ?Carbon
    {
        $lastRun = Cache::get('scheduler_last_run');

        return $lastRun ? Carbon::parse($lastRun) : null;
    }

    /**
     * Minutes the oldest available, unreserved job on $queue has been waiting,
     * or null when nothing is waiting / the driver doesn't record it.
     */
    public function oldestPendingAgeMinutes(string $connection, string $queue): ?int
    {
        $config = config("queue.connections.{$connection}");
        if (($config['driver'] ?? null) !== 'database') {
            return null; // Redis payloads carry no enqueue time.
        }

        $now = Carbon::now()->getTimestamp();
        $oldest = DB::connection($config['connection'] ?? null)
            ->table($config['table'] ?? 'jobs')
            ->where('queue', $queue)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now)
            ->min('available_at');

        return $oldest === null ? null : intdiv(max(0, $now - (int) $oldest), 60);
    }

    /** The newest backup on a local backup disk; null when there is none. */
    public function newestLocalBackup(): ?Carbon
    {
        $newest = null;
        foreach (self::localBackupDisks() as $disk) {
            $date = BackupDestination::create($disk, (string) config('backup.backup.name'))->newestBackup()?->date();
            if ($date !== null && ($newest === null || $date->gt($newest))) {
                $newest = $date;
            }
        }

        return $newest;
    }

    /** @return string[] the backup disks on this machine (a remote one is not asked: too slow for a probe) */
    private static function localBackupDisks(): array
    {
        return array_values(array_filter(
            (array) config('backup.backup.destination.disks', []),
            fn($disk) => config("filesystems.disks.{$disk}.driver") === 'local',
        ));
    }

    /**
     * Ages and flags only: no names, paths or messages (the probe is public).
     *
     * @return array{healthy: bool, checks: array<string, array{status: string, ...}>}
     */
    public function report(): array
    {
        $checks = [
            'scheduler' => $this->guarded('scheduler', 'age_seconds', fn() => $this->schedulerCheck()),
            'queue' => $this->guarded('queue', 'oldest_waiting_minutes', fn() => $this->queueCheck()),
            'backup' => $this->guarded('backup', 'age_hours', fn() => $this->backupCheck()),
        ];

        return [
            'healthy' => !in_array(self::STALE, array_column($checks, 'status'), true),
            'checks' => $checks,
        ];
    }

    private function schedulerCheck(): array
    {
        $last = $this->schedulerLastRun();
        $age = $last === null ? null : max(0, Carbon::now()->getTimestamp() - $last->getTimestamp());
        $limit = max(1, (int) config('novarr.health.scheduler_max_age_minutes', 5)) * 60;

        return ['status' => $age !== null && $age <= $limit ? self::OK : self::STALE, 'age_seconds' => $age];
    }

    private function queueCheck(): array
    {
        $connection = (string) config('queue.default');
        $ages = array_filter(
            array_map(fn($queue) => $this->oldestPendingAgeMinutes($connection, $queue), self::queues()),
            fn($age) => $age !== null,
        );
        $oldest = $ages === [] ? null : max($ages);

        return [
            'status' => $oldest === null || $oldest <= self::queueMaxAge() ? self::OK : self::STALE,
            'oldest_waiting_minutes' => $oldest,
        ];
    }

    private function backupCheck(): array
    {
        $limit = (float) config('novarr.health.backup_max_age_hours', 30);
        if ($limit <= 0 || self::localBackupDisks() === []) {
            return ['status' => self::SKIPPED, 'age_hours' => null];
        }

        // No backup at all is stale too: an unmounted backup disk looks like an empty folder.
        $newest = Cache::remember('health_newest_backup', self::BACKUP_CACHE_SECONDS,
            fn() => $this->newestLocalBackup()?->getTimestamp() ?? 0);
        $age = $newest === 0 ? null : round(max(0, Carbon::now()->getTimestamp() - $newest) / 3600, 1);

        return ['status' => $age !== null && $age <= $limit ? self::OK : self::STALE, 'age_hours' => $age];
    }

    /** Minutes a job may wait before the queue counts as stuck. */
    public static function queueMaxAge(): int
    {
        return max(1, (int) config('novarr.health.queue_max_age_minutes', 90));
    }

    /** A check that cannot be made is stale; why is only logged. */
    private function guarded(string $name, string $ageKey, callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Health check: {$name} could not be read: " . $e->getMessage());

            return ['status' => self::STALE, $ageKey => null];
        }
    }
}
