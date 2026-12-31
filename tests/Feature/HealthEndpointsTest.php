<?php

namespace Tests\Feature;

use App\Console\Commands\QueueHealthCheck;
use App\Http\Controllers\HealthController;
use App\Novel;
use App\NovelChapter;
use App\Services\AdminAlert;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * /api/health (L2), the /health page's queue depth (L6), queue:health-check
 * (L12), the single CSRF exception list (M15) and the removed GET metadata
 * route (M13).
 */
class HealthEndpointsTest extends TestCase
{
    use RefreshDatabase;

    // ---- L2: /api/health ----

    public function test_api_health_is_healthy_without_redis_when_nothing_uses_it(): void
    {
        config([
            'cache.default' => 'array',
            'session.driver' => 'array',
            'queue.default' => 'database',
        ]);
        $this->assertFalse(HealthController::redisInUse());

        Redis::shouldReceive('connection')->never();

        $response = $this->getJson('/api/health')->assertOk();

        $response->assertJsonPath('status', 'healthy');
        $this->assertArrayNotHasKey('redis', $response->json('services'));
        $this->assertSame('healthy', $response->json('services.database.status'));
        $this->assertSame('healthy', $response->json('services.cache.status'));
        $this->assertSame(['status' => 'healthy'], $response->json('services.storage'));
    }

    public function test_api_health_hides_exception_messages_and_paths(): void
    {
        config(['session.driver' => 'redis']);
        $this->assertTrue(HealthController::redisInUse());

        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('secret-host:6379 refused SECRET'));

        $response = $this->getJson('/api/health')->assertStatus(503);

        $response->assertJsonPath('status', 'unhealthy');
        $response->assertJsonPath('services.redis', ['status' => 'unhealthy']);

        $body = $response->getContent();
        $this->assertStringNotContainsString('SECRET', $body);
        $this->assertStringNotContainsString('secret-host', $body);
        $this->assertStringNotContainsString(str_replace('/', '\/', storage_path()), $body);
        $this->assertStringNotContainsString(storage_path(), $body);
    }

    public function test_api_health_db_hides_the_connection_error(): void
    {
        DB::shouldReceive('connection')->andThrow(new \RuntimeException('SQLSTATE password=hunter2'));

        $response = $this->getJson('/api/health/db')->assertStatus(503);

        $response->assertJsonPath('details', ['status' => 'unhealthy']);
        $this->assertStringNotContainsString('hunter2', $response->getContent());
    }

    // ---- /api/health/background: the scheduler, the queue and the nightly backup ----

    private function allWell(): void
    {
        $this->travelTo('2026-12-30 12:00:00');
        Storage::fake('local');
        config([
            'queue.default' => 'database',
            'backup.backup.name' => 'Novarr',
            'backup.backup.destination.disks' => ['local'],
        ]);
        Cache::put('scheduler_last_run', now()->subSeconds(40)->toDateTimeString());
        Storage::disk('local')->put('Novarr/2026-12-29-03-45-00.zip', 'x');
        Storage::disk('local')->put('Novarr/2026-12-30-03-45-00.zip', 'x');
    }

    public function test_the_background_probe_is_healthy_and_says_only_ages(): void
    {
        $this->allWell();
        $this->pushJob('commands', now()->subMinutes(5)->getTimestamp());

        $response = $this->getJson('/api/health/background')->assertOk();

        $this->assertSame([
            'status' => 'healthy',
            'timestamp' => now()->toIso8601String(),
            'checks' => [
                'scheduler' => ['status' => 'ok', 'age_seconds' => 40],
                'queue' => ['status' => 'ok', 'oldest_waiting_minutes' => 5],
                'backup' => ['status' => 'ok', 'age_hours' => 8.3],
            ],
        ], $response->json());
    }

    public function test_the_background_probe_is_503_when_the_scheduler_stopped(): void
    {
        $this->allWell();
        Cache::put('scheduler_last_run', now()->subMinutes(6)->toDateTimeString());

        $this->getJson('/api/health/background')->assertStatus(503)
            ->assertJsonPath('status', 'unhealthy')
            ->assertJsonPath('checks.scheduler', ['status' => 'stale', 'age_seconds' => 360])
            ->assertJsonPath('checks.queue.status', 'ok');

        config(['novarr.health.scheduler_max_age_minutes' => 10]);
        $this->getJson('/api/health/background')->assertOk();

        Cache::forget('scheduler_last_run');
        $this->getJson('/api/health/background')->assertStatus(503)
            ->assertJsonPath('checks.scheduler', ['status' => 'stale', 'age_seconds' => null]);

        // What Docker and the apps ask is not changed by it.
        $this->getJson('/api/health')->assertOk();
    }

    public function test_the_background_probe_is_503_when_a_job_waits_too_long(): void
    {
        $this->allWell();
        $this->pushJob('default', now()->subMinutes(91)->getTimestamp());

        $this->getJson('/api/health/background')->assertStatus(503)
            ->assertJsonPath('checks.queue', ['status' => 'stale', 'oldest_waiting_minutes' => 91])
            ->assertJsonPath('checks.scheduler.status', 'ok');
    }

    public function test_the_background_probe_is_503_without_a_recent_backup(): void
    {
        $this->allWell();
        $this->travelTo('2026-12-31 12:00:00');
        Cache::put('scheduler_last_run', now()->toDateTimeString());
        $this->getJson('/api/health/background')->assertStatus(503)->assertJsonPath('checks.backup.status', 'stale');

        Cache::forget('health_newest_backup');
        Storage::disk('local')->deleteDirectory('Novarr');
        $this->getJson('/api/health/background')->assertStatus(503)
            ->assertJsonPath('checks.backup', ['status' => 'stale', 'age_hours' => null]);

        // Turned off, or only kept elsewhere: not checked.
        config(['novarr.health.backup_max_age_hours' => 0]);
        $this->getJson('/api/health/background')->assertOk()->assertJsonPath('checks.backup.status', 'skipped');
        config(['novarr.health.backup_max_age_hours' => 30, 'backup.backup.destination.disks' => ['s3']]);
        $this->getJson('/api/health/background')->assertOk()->assertJsonPath('checks.backup.status', 'skipped');
    }

    public function test_the_background_probe_hides_why_a_check_cannot_be_made(): void
    {
        $this->allWell();
        config(['queue.connections.database.table' => 'secret_table']);

        $response = $this->getJson('/api/health/background')->assertStatus(503)
            ->assertJsonPath('checks.queue', ['status' => 'stale', 'oldest_waiting_minutes' => null]);
        $this->assertStringNotContainsString('secret_table', $response->getContent());
    }

    // ---- L6: /health queue depth ----

    private function pushJob(string $queue, int $availableAt, ?int $reservedAt = null): void
    {
        DB::table('jobs')->insert([
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => $reservedAt,
            'available_at' => $availableAt,
            'created_at' => $availableAt,
        ]);
    }

    public function test_health_page_counts_commands_and_default_queues(): void
    {
        config(['queue.default' => 'database']);

        $this->pushJob('commands', now()->getTimestamp());
        $this->pushJob('commands', now()->getTimestamp());
        $this->pushJob('default', now()->getTimestamp());
        $this->pushJob('elsewhere', now()->getTimestamp());

        $this->get('/health')->assertOk()->assertViewHas('queue_depth', 3);
    }

    // ---- L12: queue:health-check ----

    public function test_queue_health_check_passes_with_a_fresh_heartbeat_and_young_jobs(): void
    {
        config(['queue.default' => 'database']);
        Cache::put('scheduler_last_run', now()->subMinute()->toDateTimeString());
        $this->pushJob('commands', now()->subMinutes(5)->getTimestamp());

        $this->artisan('queue:health-check')
            ->expectsOutputToContain("Queue 'commands': 1 pending (oldest waiting 5 min)")
            ->assertExitCode(QueueHealthCheck::SUCCESS);
    }

    public function test_queue_health_check_fails_on_an_old_pending_job(): void
    {
        config(['queue.default' => 'database']);
        Cache::put('scheduler_last_run', now()->toDateTimeString());
        $this->pushJob('default', now()->subMinutes(90)->getTimestamp());
        // Reserved (running) and delayed jobs are not "waiting".
        $this->pushJob('commands', now()->subMinutes(500)->getTimestamp(), now()->getTimestamp());
        $this->pushJob('commands', now()->addHour()->getTimestamp());

        $this->artisan('queue:health-check', ['--max-age' => 60])
            ->expectsOutputToContain("Queue 'commands': 2 pending (none waiting)")
            ->expectsOutputToContain("oldest pending job has waited 90 min")
            ->assertExitCode(QueueHealthCheck::FAILURE);
    }

    public function test_queue_health_check_fails_on_a_stale_or_missing_heartbeat(): void
    {
        config(['queue.default' => 'database']);

        $this->artisan('queue:health-check')
            ->expectsOutputToContain('Scheduler heartbeat missing')
            ->assertExitCode(QueueHealthCheck::FAILURE);

        Cache::put('scheduler_last_run', now()->subMinutes(10)->toDateTimeString());

        $this->artisan('queue:health-check')
            ->expectsOutputToContain('Scheduler heartbeat is 10 min old')
            ->assertExitCode(QueueHealthCheck::FAILURE);
    }

    /** @return object{sent: string[]} the subjects sent */
    private function captureAlerts(): object
    {
        $alert = new class extends AdminAlert {
            public array $sent = [];

            public function send(string $subject, string $message, ?string $url = null, array $mail = []): array
            {
                $this->sent[] = $subject;

                return ['webhook' => true, 'email' => true];
            }
        };
        $this->app->instance(AdminAlert::class, $alert);

        return $alert;
    }

    public function test_a_stuck_queue_is_told_once_per_incident(): void
    {
        config(['queue.default' => 'database']);
        $alert = $this->captureAlerts();
        Cache::put('scheduler_last_run', now()->toDateTimeString());
        $this->pushJob('default', now()->subMinutes(200)->getTimestamp());

        // Docker's healthcheck runs it without --alert.
        $this->artisan('queue:health-check')->assertFailed();
        $this->assertSame([], $alert->sent);

        $this->artisan('queue:health-check', ['--alert' => true])->assertFailed();
        $this->artisan('queue:health-check', ['--alert' => true])->assertFailed();
        $this->assertSame(['Background work is stuck'], $alert->sent);

        DB::table('jobs')->delete();
        $this->artisan('queue:health-check', ['--alert' => true])->assertSuccessful();
        $this->artisan('queue:health-check', ['--alert' => true])->assertSuccessful();
        $this->assertSame(['Background work is stuck', 'Background work is running again'], $alert->sent);

        $this->pushJob('default', now()->subMinutes(200)->getTimestamp());
        $this->artisan('queue:health-check', ['--alert' => true])->assertFailed();
        $this->assertCount(3, $alert->sent);
    }

    private function scheduled(string $name): \Illuminate\Console\Scheduling\Event
    {
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all(); // loads routes/console.php

        return collect($this->app->make(Schedule::class)->events())->firstWhere('description', $name);
    }

    public function test_the_queue_check_is_scheduled_with_its_alert(): void
    {
        $event = $this->scheduled('queue_health_check');

        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertStringContainsString('queue:health-check --alert --max-age=90', $event->command);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_a_failed_backup_is_told_to_the_owner(): void
    {
        $alert = $this->captureAlerts();

        foreach (['backup_run', 'backup_clean'] as $name) {
            $event = $this->scheduled($name);
            $event->finish($this->app, 0);
            $this->assertSame([], $alert->sent);
            $event->finish($this->app, 1);
            $this->assertSame(['Novarr backup failed'], $alert->sent);
            $alert->sent = [];
        }
    }

    // ---- M15: one CSRF exception list, no duplicated web middleware ----

    /** The framework skips CSRF checks in unit tests; turn that off here. */
    private function enforceCsrf(): void
    {
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_csrf_exempt_read_state_endpoint_accepts_a_tokenless_post(): void
    {
        $this->enforceCsrf();

        $novel = Novel::create(['name' => 'CSRF', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 1]);
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id,
            'chapter' => 1,
            'book' => 0,
            'label' => 'Chapter 1',
            'url' => 'https://example.test/csrf/1',
        ]);

        $this->postJson("/chapters/{$chapter->id}/progress", ['progress' => 40])->assertOk();
        $this->assertSame(40, (int) $this->progressOf($chapter));
    }

    public function test_protected_post_without_a_token_is_rejected(): void
    {
        $this->enforceCsrf();

        $novel = Novel::create(['name' => 'CSRF', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 1]);

        $this->post("/novels/{$novel->id}/metadata/choose", ['url' => 'https://example.test'])
            ->assertStatus(419);
    }

    public function test_web_middleware_group_has_no_duplicates(): void
    {
        $web = $this->app->make(\Illuminate\Contracts\Http\Kernel::class)->getMiddlewareGroups()['web'];

        $this->assertSame(array_values(array_unique($web)), array_values($web));
        $this->assertNotContains('App\\Http\\Middleware\\VerifyCsrfToken', $web);
    }

    // ---- M13 ----

    public function test_get_metadata_route_is_gone(): void
    {
        $this->assertFalse(Route::has('novels.get_metadata'));
    }
}
