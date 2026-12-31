<?php

namespace Tests\Feature;

use App\Jobs\ProcessAudiobookUpload;
use App\Jobs\PurgeDeletedSeries;
use App\Jobs\RunNovelCommand;
use App\Jobs\ScanAudiobooks;
use App\Jobs\ScanComics;
use App\Services\BackgroundHealth;
use App\Support\LongQueue;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The long jobs' own queue (App\Support\LongQueue, NOVARR_QUEUE_LONG): off by
 * default, when every job goes where the workers already listen; once set,
 * the scheduler drains it and the health check watches it.
 */
class LongQueueTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> the queue workers the schedule starts: name => command */
    private function drains(): array
    {
        $this->app->forgetInstance(Schedule::class);
        \Illuminate\Support\Facades\Schedule::clearResolvedInstances();
        require base_path('routes/console.php');

        $drains = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'queue:work')) {
                $this->assertSame('* * * * *', $event->expression);
                $this->assertTrue($event->withoutOverlapping && $event->runInBackground);
                $drains[$event->description] = $event->command;
            }
        }

        return $drains;
    }

    /** What the web's Commands page queues. */
    private function queued(string $command, array $input = []): ?string
    {
        Queue::fake();
        \Illuminate\Support\Facades\RateLimiter::clear('command_execution:local');
        $this->postJson(route('commands.execute-async'), ['command' => $command] + $input)->assertOk();

        return Queue::pushed(RunNovelCommand::class)->sole()->queue;
    }

    public function test_by_default_every_job_goes_where_it_always_went(): void
    {
        $this->assertNull(config('novarr.queues.long'));
        $this->assertFalse(LongQueue::isSeparate());
        foreach ([new ScanComics(), new ScanAudiobooks(), new PurgeDeletedSeries(1)] as $job) {
            $this->assertSame('commands', $job->queue);
        }
        $this->assertNull((new ProcessAudiobookUpload(1))->queue, "the connection's default queue");
        $this->assertSame('commands', $this->queued('chapter', ['novel_id' => 5]));
        $this->assertSame('commands', $this->queued('toc'));

        $this->assertSame(['commands', 'default'], BackgroundHealth::queues());
        $drains = $this->drains();
        $this->assertSame(['drain_queue'], array_keys($drains));
        $this->assertStringContainsString('--queue=commands,default --stop-when-empty', $drains['drain_queue']);
    }

    public function test_once_set_the_long_jobs_go_there_and_the_short_ones_do_not(): void
    {
        config(['novarr.queues.long' => 'long']);

        foreach ([new ScanComics(), new ScanAudiobooks(), new PurgeDeletedSeries(1), new ProcessAudiobookUpload(1)] as $job) {
            $this->assertSame('long', $job->queue);
        }
        $this->assertSame('long', $this->queued('chapter', ['novel_id' => 5]));
        $this->assertSame('long', $this->queued('toc'), 'the whole library');
        $this->assertSame('long', $this->queued('storage_measure'));
        $this->assertSame('commands', $this->queued('download_chapter', ['chapter_id' => 9]));
        $this->assertSame('commands', $this->queued('toc', ['novel_id' => 5]));
        $this->assertSame('commands', $this->queued('metadata', ['novel_id' => 5]));
    }

    public function test_once_set_the_scheduler_drains_it_and_the_health_check_watches_it(): void
    {
        config(['novarr.queues.long' => 'long', 'queue.default' => 'database']);

        $drains = $this->drains();
        $this->assertStringContainsString('--queue=commands,default --stop-when-empty', $drains['drain_queue']);
        $this->assertStringContainsString('--queue=long --stop-when-empty', $drains['drain_long_queue']);

        DB::table('jobs')->insert(['queue' => 'long', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes(100)->getTimestamp(), 'created_at' => now()->getTimestamp()]);
        $this->assertSame(['status' => 'stale', 'oldest_waiting_minutes' => 100], app(BackgroundHealth::class)->report()['checks']['queue']);
        $this->artisan('queue:health-check')->expectsOutputToContain("Queue 'long': 1 pending (oldest waiting 100 min)")->assertFailed();
    }

    public function test_a_queue_the_workers_listen_to_already_is_not_drained_twice(): void
    {
        config(['novarr.queues.long' => 'default']);

        $this->assertSame('default', (new ScanComics())->queue);
        $this->assertSame(['commands', 'default'], BackgroundHealth::queues());
        $this->assertSame(['drain_queue'], array_keys($this->drains()));
    }

    #[TestWith(['long', 'long'])]
    #[TestWith([' long ', 'long'])]
    #[TestWith(['', null])]
    #[TestWith(['long,commands', null])]
    #[TestWith(['long; rm', null])]
    public function test_a_value_that_is_not_a_plain_name_counts_as_unset(string $env, ?string $expected): void
    {
        $repository = \Illuminate\Support\Env::getRepository();
        $repository->set('NOVARR_QUEUE_LONG', $env);
        try {
            $config = require config_path('novarr.php');
        } finally {
            $repository->clear('NOVARR_QUEUE_LONG');
        }

        $this->assertSame($expected, $config['queues']['long']);
    }
}
