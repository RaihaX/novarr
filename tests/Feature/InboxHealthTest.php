<?php

namespace Tests\Feature;

use App\Console\Commands\CheckInboxes;
use App\Services\AdminAlert;
use App\Services\InboxHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The inboxes' health (App\Services\InboxHealth, `inboxes:check`): an inbox
 * Novarr cannot read is reported on Health and Downloads and the owner is
 * told once (AdminAlert is faked), and again when it is back; an unused
 * inbox at its default path is not a problem; the pages read the cache only.
 */
class InboxHealthTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $tmp;

    /** What the faked AdminAlert was asked to send: [subject, message, url]. */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/novarr-inbox-health-' . uniqid();
        File::ensureDirectoryExists($this->tmp . '/comics');
        File::ensureDirectoryExists($this->tmp . '/audiobooks');
        File::ensureDirectoryExists($this->tmp . '/books');
        config([
            'novarr.comics.inbox' => $this->tmp . '/comics',
            'novarr.audiobooks.inbox' => $this->tmp . '/audiobooks',
            'novarr.books.download_inbox' => $this->tmp . '/books',
        ]);
        $test = $this;
        $this->app->instance(AdminAlert::class, new class($test) extends AdminAlert {
            public function __construct(private InboxHealthTest $test) {}

            public function send(string $subject, string $message, ?string $url = null, array $mail = []): array
            {
                $this->test->recordAlert($subject, $message, $url);

                return ['webhook' => true, 'email' => false];
            }
        });
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            @chmod($this->tmp . '/locked', 0755);
            File::deleteDirectory($this->tmp);
        }
        parent::tearDown();
    }

    public function recordAlert(string $subject, string $message, ?string $url): void
    {
        $this->sent[] = [$subject, $message, $url];
    }

    private function check(): void
    {
        $this->assertSame(0, Artisan::call('inboxes:check'));
    }

    public function test_readable_inboxes_are_no_problem_and_nobody_is_told(): void
    {
        $this->check();

        $this->assertSame([], app(InboxHealth::class)->problems());
        $this->assertSame([], $this->sent);
        $state = Cache::get(InboxHealth::STATE_KEY);
        $this->assertNotEmpty($state['checked_at']);
        $this->assertCount(3, $state['inboxes']);
        $this->assertTrue(collect($state['inboxes'])->every(fn($row) => $row['ok']));
        $this->assertStringContainsString('OK', Artisan::output());
    }

    public function test_no_check_yet_means_no_problems(): void
    {
        $this->assertSame([], app(InboxHealth::class)->problems());
    }

    public function test_a_configured_inbox_that_is_gone_is_reported_and_the_owner_told_once(): void
    {
        File::deleteDirectory($this->tmp . '/comics');
        $this->travelTo(now()->setTime(12, 20));
        $this->check();
        $this->assertStringContainsString(InboxHealth::MISSING, Artisan::output());

        $problems = app(InboxHealth::class)->problems();
        $this->assertCount(1, $problems);
        $this->assertSame('comics inbox', $problems[0]['label']);
        $this->assertSame($this->tmp . '/comics', $problems[0]['path']);
        $this->assertSame(InboxHealth::MISSING, $problems[0]['reason']);
        $this->assertFalse($problems[0]['hanging']);
        $since = $problems[0]['since'];
        $this->assertTrue($since->equalTo(now()));

        $this->assertCount(1, $this->sent);
        [$subject, $message, $url] = $this->sent[0];
        $this->assertSame('Novarr cannot read the comics inbox', $subject);
        $this->assertStringContainsString($this->tmp . '/comics', $message);
        $this->assertStringContainsString(InboxHealth::MISSING, $message);
        $this->assertStringContainsString('Finished downloads are not imported until it is back', $message);
        $this->assertStringEndsWith('/health', (string) $url);

        // Still gone ten minutes on: not told again, and `since` is kept.
        $this->travel(10)->minutes();
        $this->check();
        $this->assertCount(1, $this->sent);
        $this->assertTrue(app(InboxHealth::class)->problems()[0]['since']->equalTo($since));

        // And not a day later either while it stays gone (told once).
        $this->travel(25)->hours();
        $this->check();
        $this->assertCount(1, $this->sent);
    }

    public function test_an_inbox_that_comes_back_is_told_once_and_the_problem_cleared(): void
    {
        File::deleteDirectory($this->tmp . '/comics');
        $this->check();
        $this->assertCount(1, $this->sent);

        File::ensureDirectoryExists($this->tmp . '/comics');
        $this->travel(5)->minutes();
        $this->check();
        $this->assertSame([], app(InboxHealth::class)->problems());
        $this->assertCount(2, $this->sent);
        $this->assertSame('Novarr can read the comics inbox again', $this->sent[1][0]);
        $this->assertStringContainsString('can be read again', $this->sent[1][1]);

        $this->travel(5)->minutes();
        $this->check();
        $this->assertCount(2, $this->sent);

        // Gone again within 24 hours of the first alert: shown, not told again
        // (as a low disk), and so no "readable again" when it returns.
        File::deleteDirectory($this->tmp . '/comics');
        $this->travel(5)->minutes();
        $this->check();
        $this->assertCount(1, app(InboxHealth::class)->problems());
        $this->assertCount(2, $this->sent);
        File::ensureDirectoryExists($this->tmp . '/comics');
        $this->travel(5)->minutes();
        $this->check();
        $this->assertCount(2, $this->sent);
    }

    public function test_a_missing_inbox_at_its_default_path_is_not_a_problem(): void
    {
        // storage/ moved to the temporary folder, so no real folder is touched.
        $this->app->useStoragePath($this->tmp . '/storage');
        config(['novarr.comics.inbox' => storage_path('app/comics-inbox')]);
        $this->assertDirectoryDoesNotExist(storage_path('app/comics-inbox'));

        $this->check();

        $this->assertSame([], app(InboxHealth::class)->problems());
        $this->assertSame([], $this->sent);
        $this->assertStringContainsString('not set up', Artisan::output());
    }

    public function test_an_existing_folder_that_cannot_be_listed_is_a_problem(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Running as root: chmod does not stop reading.');
        }
        $locked = $this->tmp . '/locked';
        File::ensureDirectoryExists($locked);
        chmod($locked, 0000);
        config(['novarr.audiobooks.inbox' => $locked]);

        $this->check();

        $problems = app(InboxHealth::class)->problems();
        $this->assertCount(1, $problems);
        $this->assertSame('audiobooks inbox', $problems[0]['label']);
        $this->assertSame('Permission denied', $problems[0]['reason']);
        $this->assertCount(1, $this->sent);
        $this->assertSame('Novarr cannot read the audiobooks inbox', $this->sent[0][0]);
    }

    public function test_two_inboxes_on_one_path_are_reported_once(): void
    {
        $shared = $this->tmp . '/shared';
        config(['novarr.comics.inbox' => $shared, 'novarr.audiobooks.inbox' => $shared . '/']);

        $this->check();

        $problems = app(InboxHealth::class)->problems();
        $this->assertCount(1, $problems);
        $this->assertSame('comics and audiobooks inbox', $problems[0]['label']);
        $this->assertSame($shared, $problems[0]['path']);
        $this->assertCount(1, $this->sent);
        $this->assertSame('Novarr cannot read the comics and audiobooks inbox', $this->sent[0][0]);
        $this->assertCount(2, Cache::get(InboxHealth::STATE_KEY)['inboxes']);
    }

    public function test_a_check_stuck_on_a_path_is_reported_as_not_answering(): void
    {
        $health = app(InboxHealth::class);
        Cache::forever(InboxHealth::CHECKING_KEY, ['path' => '/mnt/comics-inbox', 'label' => 'comics', 'started_at' => now()->subMinute()->toIso8601String()]);
        $this->assertSame([], $health->problems());

        Cache::forever(InboxHealth::CHECKING_KEY, ['path' => '/mnt/comics-inbox', 'label' => 'comics', 'started_at' => now()->subMinutes(3)->toIso8601String()]);
        $problems = $health->problems();
        $this->assertCount(1, $problems);
        $this->assertTrue($problems[0]['hanging']);
        $this->assertSame('comics inbox', $problems[0]['label']);
        $this->assertSame('/mnt/comics-inbox', $problems[0]['path']);

        $this->get(route('health.index'))->assertOk()
            ->assertSee('The comics inbox (<code>/mnt/comics-inbox</code>) has not answered since', false)
            ->assertSee('the network share may be down');
    }

    public function test_the_marker_is_cleared_once_the_check_returns(): void
    {
        $this->check();
        $this->assertNull(Cache::get(InboxHealth::CHECKING_KEY));
    }

    public function test_the_health_page_shows_a_warning_per_unreadable_inbox(): void
    {
        $this->get(route('health.index'))->assertOk()->assertDontSee('inbox-warning');

        $this->storeProblem('/mnt/comics-inbox', 'Stale file handle');
        $this->enableSignIn();
        $this->asSignedIn($this->owner())->get(route('health.index'))->assertOk()
            ->assertSee('inbox-warning')
            ->assertSee('Novarr cannot read the comics inbox (<code>/mnt/comics-inbox</code>): Stale file handle.', false)
            ->assertSee('Finished downloads are not imported until it is back.')
            ->assertSee('remount it, or restart the machine or container Novarr runs in')
            ->assertSee('Unreadable since 30 Nov 2026, 12:20.');
    }

    public function test_the_warning_escapes_what_it_shows(): void
    {
        $this->storeProblem('/mnt/<b>x</b>', '<script>alert(1)</script>');

        $this->get(route('health.index'))->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;', false)
            ->assertDontSee('<b>x</b>', false);
    }

    public function test_the_downloads_page_shows_it_to_the_admin_only(): void
    {
        $this->storeProblem('/mnt/comics-inbox', 'Stale file handle');
        $this->enableSignIn();

        $this->asSignedIn($this->owner())->get(route('downloads.index'))->assertOk()
            ->assertSee('Novarr cannot read the comics inbox (<code>/mnt/comics-inbox</code>): Stale file handle.', false);
        $this->asSignedIn($this->makeReader())->get(route('downloads.index'))->assertForbidden();
    }

    public function test_the_messages(): void
    {
        $row = ['labels' => ['comics'], 'path' => '/mnt/comics-inbox', 'reason' => 'Stale file handle'];
        [$subject, $message] = CheckInboxes::unreadableMessage($row);
        $this->assertSame('Novarr cannot read the comics inbox', $subject);
        $this->assertStringStartsWith('Novarr cannot read the comics inbox (/mnt/comics-inbox): Stale file handle. Finished downloads are not imported until it is back.', $message);
        $this->assertSame('comics, audiobooks and books', InboxHealth::joinLabels(['comics', 'audiobooks', 'books']));
    }

    /** A stored check that found $path unreadable since 30 Nov 2026, 12:20. */
    private function storeProblem(string $path, string $reason): void
    {
        app(InboxHealth::class)->store([
            'checked_at' => now()->toIso8601String(),
            'inboxes' => [[
                'labels' => ['comics'], 'label' => 'comics', 'path' => $path, 'ok' => false, 'skipped' => false,
                'reason' => $reason, 'since' => \Carbon\Carbon::parse('2026-11-30 12:20:00')->toIso8601String(), 'alerted' => true,
            ]],
        ]);
    }
}
