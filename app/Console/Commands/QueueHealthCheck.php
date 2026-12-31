<?php

namespace App\Console\Commands;

use App\Services\AdminAlert;
use App\Services\BackgroundHealth;
use App\Services\Requests\RequestNotifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Queue + scheduler health: backend reachability, how long the oldest pending
 * job on each worker queue has been waiting, failed jobs, and the scheduler
 * heartbeat (routes/console.php writes `scheduler_last_run` every minute; the
 * queue worker itself is started by the scheduler, so a dead scheduler means
 * nothing gets processed). The ages come from App\Services\BackgroundHealth,
 * which the public probe /api/health/background reads as well.
 *
 * With --alert (the scheduled run) the owner is told once when the check
 * starts failing and once when it passes again. Without it the command only
 * reports: the Docker healthcheck runs it every few seconds.
 */
class QueueHealthCheck extends Command
{
    /** The queues the scheduled worker drains, in priority order. */
    public const QUEUES = BackgroundHealth::QUEUES;

    /** Set (to when, ISO-8601) while the owner knows of a failure that is not over. */
    public const ALERT_KEY = 'queue_health_alerted_at';

    protected $signature = 'queue:health-check
        {--max-age=60 : Minutes a pending job may wait before the queue counts as stuck}
        {--heartbeat=3 : Minutes since the last scheduler heartbeat before the scheduler counts as stalled}
        {--alert : Tell the owner (once per incident) when the check fails, and when it passes again}';

    protected $description = 'Check the health of the queue system and the scheduler';

    public function handle(BackgroundHealth $health, AdminAlert $alert): int
    {
        $issues = [];
        $connection = config('queue.default');
        $driver = config("queue.connections.{$connection}.driver");
        $maxAge = max(1, (int) $this->option('max-age'));

        $this->info("Queue connection: {$connection} ({$driver})");

        if ($driver === 'redis') {
            $issues = array_merge($issues, $this->checkRedis($connection));
        }

        foreach (self::QUEUES as $queue) {
            try {
                $size = Queue::connection($connection)->size($queue);
            } catch (Throwable $e) {
                $issues[] = "Could not read queue '{$queue}': " . $e->getMessage();
                $this->error("Queue '{$queue}': UNREADABLE - " . $e->getMessage());
                continue;
            }

            $age = $this->oldestPendingAgeMinutes($health, $connection, $queue);
            $ageText = $age === null
                ? ($size > 0 && $driver !== 'database' ? 'age unknown for this driver' : 'none waiting')
                : "oldest waiting {$age} min";
            $this->line("Queue '{$queue}': {$size} pending ({$ageText})");

            if ($age !== null && $age > $maxAge) {
                $issues[] = "Queue '{$queue}': oldest pending job has waited {$age} min (limit {$maxAge})";
            }
        }

        $issues = array_merge($issues, $this->checkSchedulerHeartbeat($health));
        $this->reportFailedJobs();

        $this->newLine();
        if (empty($issues)) {
            $this->info('Queue health check: PASSED');
            if ($this->option('alert')) {
                $this->tellRecovered($alert);
            }
            return self::SUCCESS;
        }

        $this->error('Queue health check: FAILED');
        foreach ($issues as $issue) {
            $this->error('  - ' . $issue);
        }
        if ($this->option('alert')) {
            $this->tellFailing($alert, $issues);
        }

        return self::FAILURE;
    }

    /** @param string[] $issues */
    private function tellFailing(AdminAlert $alert, array $issues): void
    {
        if (Cache::has(self::ALERT_KEY)) {
            $this->line('The owner was already told.');

            return;
        }

        Cache::forever(self::ALERT_KEY, now()->toIso8601String());
        $alert->send('Background work is stuck', 'Novarr\'s background work is stuck: ' . implode('; ', $issues) . '.', self::pageUrl(), [
            'eyebrow' => 'Health',
            'tone' => 'danger',
            'intro' => 'Work started from the web or the apps is waiting and not being done. A very long download can cause this and clear by itself; otherwise check the queue worker on the server.',
            'items' => array_map(fn(string $issue) => ['title' => $issue], $issues),
            'button' => 'Open Health',
        ]);
    }

    private function tellRecovered(AdminAlert $alert): void
    {
        if (Cache::pull(self::ALERT_KEY) === null) {
            return;
        }

        $alert->send('Background work is running again', 'Novarr\'s background work is running again.', self::pageUrl(), [
            'eyebrow' => 'Health',
            'tone' => 'success',
            'button' => 'Open Health',
        ]);
    }

    /** Health on the home address (APP_URL), where admin pages work. */
    private static function pageUrl(): string
    {
        return RequestNotifier::adminBase() . route('health.index', [], false);
    }

    /**
     * Minutes the oldest available, unreserved job on $queue has been waiting,
     * or null when nothing is waiting / the driver doesn't record it.
     */
    protected function oldestPendingAgeMinutes(BackgroundHealth $health, string $connection, string $queue): ?int
    {
        try {
            return $health->oldestPendingAgeMinutes($connection, $queue);
        } catch (Throwable $e) {
            $this->warn("Could not read the oldest job on '{$queue}': " . $e->getMessage());
            return null;
        }
    }

    /** @return string[] issues */
    protected function checkRedis(string $connection): array
    {
        try {
            $redis = Redis::connection(config("queue.connections.{$connection}.connection", 'default'));
            $pong = $redis->ping();
        } catch (Throwable $e) {
            $this->error('Redis connection: FAILED - ' . $e->getMessage());
            return ['Redis connection error: ' . $e->getMessage()];
        }

        if (!$pong) {
            $this->error('Redis connection: FAILED');
            return ['Redis ping failed'];
        }

        $this->info('Redis connection: OK');
        return [];
    }

    /** @return string[] issues */
    protected function checkSchedulerHeartbeat(BackgroundHealth $health): array
    {
        $limit = max(1, (int) $this->option('heartbeat'));
        $last = $health->schedulerLastRun();

        if ($last === null) {
            $this->error('Scheduler heartbeat: never recorded');
            return ['Scheduler heartbeat missing — is `schedule:run` in cron?'];
        }

        $minutes = (int) floor($last->diffInSeconds(Carbon::now(), true) / 60);

        if ($last->lt(Carbon::now()->subMinutes($limit))) {
            $this->error("Scheduler heartbeat: STALE (last {$last->toDateTimeString()}, {$minutes} min ago)");
            return ["Scheduler heartbeat is {$minutes} min old (limit {$limit})"];
        }

        $this->info("Scheduler heartbeat: OK (last {$last->toDateTimeString()})");
        return [];
    }

    protected function reportFailedJobs(): void
    {
        try {
            if (!Schema::hasTable('failed_jobs')) {
                return;
            }
            $failed = DB::table('failed_jobs')->count();
        } catch (Throwable $e) {
            $this->warn('Failed jobs table not readable: ' . $e->getMessage());
            return;
        }

        $failed > 0
            ? $this->warn("Failed jobs: {$failed}")
            : $this->info('Failed jobs: 0');
    }
}
