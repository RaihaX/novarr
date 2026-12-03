<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\DownloadGrab;
use App\NovelRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\TestCase;

/**
 * Manage audiobooks (/audiobooks/manage): the header, then the Requests
 * page's tablist (Inbox / Asked for / Find a download, ?tab=, a ?request=
 * opens Find), the quieter inbox (what happens next, the seeding entries
 * folded away), the no-book line in place of the Unmatched and Recently
 * added lists, and ?for= as the match panel alone. Sign-in is off: everyone
 * is the owner.
 */
class AudiobookManagePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());
        config([
            'app.timezone' => 'UTC', 'app.schedule_timezone' => null,
            'novarr.audiobooks.settle_seconds' => 120,
            'novarr.prowlarr.url' => 'http://prowlarr.test', 'novarr.prowlarr.api_key' => 'k',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    private function drop(string $name): void
    {
        file_put_contents(AudiobookLibrary::inbox() . '/' . $name, FakeAudioProbe::audioFile(1000, [], [], false, $name));
    }

    private function audiobook(string $title, string $status = Audiobook::STATUS_READY): Audiobook
    {
        return Audiobook::create([
            'title' => $title, 'author' => 'Ada Wren', 'fingerprint' => sha1($title . uniqid()), 'status' => $status,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(), 'source_name' => $title . '.m4b',
        ]);
    }

    private function ask(string $title): NovelRequest
    {
        return NovelRequest::create([
            'user_id' => $this->owner()->id, 'medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'title' => $title,
            'normalized_title' => \App\Services\Discover::normalizeName($title), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    private function lastScanNow(): void
    {
        Cache::forever(AudiobookInbox::LAST_SCAN_KEY, ['at' => now()->toIso8601String(), 'imported' => 0, 'failed' => 0, 'waiting' => 1, 'problem' => null]);
    }

    /** The tab button's HTML for $key. */
    private function tabButton(string $html, string $key): string
    {
        $this->assertSame(1, preg_match('/<button type="button" role="tab"[^>]*data-page-tab="' . $key . '"[^>]*>.*?<\/button>/s', $html, $m), "the {$key} tab");

        return $m[0];
    }

    // --- Tabs --------------------------------------------------------------------

    public function test_three_tabs_under_the_header_inbox_first(): void
    {
        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();

        $this->assertStringContainsString('role="tablist" aria-label="Manage audiobooks" id="abManageTabs" data-page-tabs data-page-tab-keys="inbox,asked,find"', $html);
        $this->assertSame(3, substr_count($html, 'role="tab"'));
        $this->assertSame(3, substr_count($html, 'role="tabpanel"'));
        // The header and Scan now sit above the tabs.
        $this->assertLessThan(strpos($html, 'id="abManageTabs"'), strpos($html, 'id="scanNow"'));
        $this->assertLessThan(strpos($html, 'id="abManageTabs"'), strpos($html, 'id="audiobookTotals"'));

        $inbox = $this->tabButton($html, 'inbox');
        $this->assertStringContainsString('aria-selected="true" tabindex="0"', $inbox);
        $this->assertStringContainsString('aria-controls="abPanel-inbox"', $inbox);
        $this->assertStringContainsString('aria-selected="false" tabindex="-1"', $this->tabButton($html, 'asked'));
        $this->assertStringContainsString('>Find a download</button>', $this->tabButton($html, 'find'));
        // Only the chosen panel shows.
        $this->assertMatchesRegularExpression('/id="abPanel-inbox"[^>]*data-page-panel="inbox">/', $html);
        $this->assertMatchesRegularExpression('/id="abPanel-asked"[^>]*data-page-panel="asked" hidden/', $html);
        $this->assertMatchesRegularExpression('/id="abPanel-find"[^>]*data-page-panel="find" hidden/', $html);
        // Asked for is there even with nothing asked: the bar keeps its shape.
        $this->assertStringContainsString('No reader is waiting for an audiobook.', $html);
    }

    public function test_tab_in_the_url_and_a_request_open_their_tab(): void
    {
        $this->assertStringContainsString('aria-selected="true"', $this->tabButton($this->get(route('audiobooks.manage', ['tab' => 'asked']))->getContent(), 'asked'));
        $this->assertStringContainsString('aria-selected="true"', $this->tabButton($this->get(route('audiobooks.manage', ['tab' => 'find']))->getContent(), 'find'));
        $this->assertStringContainsString('aria-selected="true"', $this->tabButton($this->get(route('audiobooks.manage', ['tab' => 'nope']))->getContent(), 'inbox'));

        // A row's "Choose": the finder pointed at the request, on its tab.
        $request = $this->ask('Dune');
        $html = $this->get(route('audiobooks.manage', ['request' => $request->id]))->assertOk()->getContent();
        $this->assertStringContainsString('aria-selected="true"', $this->tabButton($html, 'find'));
        $this->assertStringContainsString('Search for the audiobook of “Dune”', $html);
        $this->assertMatchesRegularExpression('/id="abPanel-find"[^>]*data-page-panel="find">\s*<div id="audiobookSearch">/', $html);
    }

    public function test_without_downloads_there_is_no_find_tab(): void
    {
        config(['novarr.prowlarr.url' => '']);
        $this->ask('Dune');

        $html = $this->get(route('audiobooks.manage', ['tab' => 'find']))->assertOk()->getContent();
        $this->assertStringContainsString('data-page-tab-keys="inbox,asked"', $html);
        $this->assertStringNotContainsString('data-page-tab="find"', $html);
        $this->assertStringNotContainsString('id="audiobookSearch"', $html);
        $this->assertStringNotContainsString('>Choose<', $html);
        $this->assertStringContainsString('aria-selected="true"', $this->tabButton($html, 'inbox'));
    }

    public function test_the_counts_inbox_waiting_and_failed_asked_for_waiting(): void
    {
        $this->drop('One.m4b');
        $this->drop('Two.m4b');
        File::ensureDirectoryExists(AudiobookLibrary::failedDir());
        file_put_contents(AudiobookLibrary::failedDir() . '/Bad.mp3', 'x');
        // A torrent imported already, still seeding: not counted.
        $this->drop('Seeding.m4b');
        DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => DownloadGrab::TORRENT, 'client' => 'transmission', 'client_ref' => 'abc', 'title' => 'Seeding', 'size' => 1,
            'status' => DownloadGrab::STATUS_IMPORTED, 'completed_at' => now(), 'completed_path' => 'Seeding.m4b', 'progress_at' => now(),
        ]);
        $this->ask('Dune');
        $this->ask('Emma');

        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();
        $inbox = $this->tabButton($html, 'inbox');
        $this->assertStringContainsString('aria-label="Inbox, 3 to look at"', $inbox);
        $this->assertStringContainsString('<span class="req-tab-badge" data-tab-count="inbox" aria-hidden="true">3</span>', $inbox);
        $asked = $this->tabButton($html, 'asked');
        $this->assertStringContainsString('aria-label="Asked for, 2 waiting"', $asked);
        $this->assertStringContainsString('aria-hidden="true">2</span>', $asked);
        $this->assertStringNotContainsString('req-tab-badge', $this->tabButton($html, 'find'));

        // The seeding one: one closed line at the bottom, its row inside.
        $this->assertMatchesRegularExpression('/<details class="ab-seeding" id="inboxSeeding">\s*<summary>1 imported already, still seeding<\/summary>/', $html);
        $this->assertStringNotContainsString('<details class="ab-seeding" id="inboxSeeding" open', $html);
        $this->assertStringContainsString('data-inbox-entry="Seeding.m4b"', $html);
        $this->assertLessThan(strpos($html, 'id="inboxSeeding"'), strpos($html, 'id="inboxFailed"'));
        $this->assertLessThan(strpos($html, 'id="inboxFailed"'), strpos($html, 'id="inboxPending"'));
        $this->assertStringNotContainsString('data-inbox-entry="Seeding.m4b"', substr($html, strpos($html, 'id="inboxPending"'), strpos($html, 'id="inboxFailed"') - strpos($html, 'id="inboxPending"')));
    }

    public function test_an_empty_inbox_says_so_once(): void
    {
        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();
        $this->assertStringContainsString('Nothing waiting.', $html);
        $this->assertStringNotContainsString('id="inboxPending"', $html);
        $this->assertStringNotContainsString('id="inboxSeeding"', $html);
        $this->assertStringNotContainsString('req-tab-badge', $this->tabButton($html, 'inbox'));
    }

    // --- What happens next --------------------------------------------------------

    public function test_a_waiting_entry_says_what_happens_next(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:13:00', 'UTC'));
        $this->lastScanNow();
        $this->drop('Arriving.m4b');

        // First seen now: settling.
        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();
        $this->assertStringContainsString('<span class="ab-row-meta ab-inbox-next" data-inbox-next>Unchanged for under a minute; goes in once it has been still for 2 min (next scan in about 7 min).</span>', $html);
        $this->assertStringContainsString('>Settling</span>', $html, 'the state badge stays');

        // A minute later: the owner's "why is it stuck on settling?".
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:14:00', 'UTC'));
        $this->get(route('audiobooks.manage'))->assertSee('Unchanged for 1 min; goes in once it has been still for 2 min (next scan in about 6 min).');

        // Settled: it goes in at the next scan.
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:15:30', 'UTC'));
        $this->get(route('audiobooks.manage'))->assertSee('Goes in at the next scan, in about 5 min.')->assertSee('Ready: next scan');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:19:20', 'UTC'));
        $this->get(route('audiobooks.manage'))->assertSee('Goes in at the next scan, in under a minute.');
    }

    public function test_without_a_recent_scan_the_time_is_not_promised(): void
    {
        config(['novarr.audiobooks.settle_seconds' => 0]);
        $this->drop('Arriving.m4b');

        $this->get(route('audiobooks.manage'))->assertOk()->assertSee('Goes in at the next scan.')->assertDontSee('next scan, in');

        // A scan long ago: the schedule does not seem to run.
        Cache::forever(AudiobookInbox::LAST_SCAN_KEY, ['at' => now()->subHour()->toIso8601String(), 'imported' => 0, 'failed' => 0, 'waiting' => 1, 'problem' => null]);
        $this->get(route('audiobooks.manage'))->assertSee('Goes in at the next scan.');

        $this->lastScanNow();
        $this->get(route('audiobooks.manage'))->assertSee('Goes in at the next scan, in');
    }

    // --- The removed lists ----------------------------------------------------------

    public function test_the_unmatched_and_recent_lists_are_gone_for_one_line(): void
    {
        $this->audiobook('Matched one');
        $this->audiobook('Waiting one', Audiobook::STATUS_UNMATCHED);
        $this->audiobook('Waiting two', Audiobook::STATUS_UNMATCHED);

        $html = $this->get(route('audiobooks.manage'))->assertOk()->getContent();
        foreach (['id="unmatchedTitle"', 'id="unmatchedList"', 'id="recentTitle"', 'id="recentList"', 'Recently added', 'Matched one', 'Waiting one', 'Change book'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, $gone);
        }
        $this->assertStringContainsString('2 audiobooks have no book yet.', $html);
        $this->assertStringContainsString('<a href="' . e(route('audiobooks.index', ['filter' => 'nobook'])) . '">Match them on the Audiobooks page.</a>', $html);

        Audiobook::where('status', Audiobook::STATUS_UNMATCHED)->first()->forceFill(['status' => Audiobook::STATUS_READY])->save();
        $this->get(route('audiobooks.manage'))->assertSee('1 audiobook has no book yet.')->assertSee('Match it on the Audiobooks page.');

        Audiobook::query()->update(['status' => Audiobook::STATUS_READY]);
        $this->get(route('audiobooks.manage'))->assertDontSee('no book yet');
    }

    // --- The match panel alone ------------------------------------------------------

    public function test_for_shows_only_the_match_panel_with_a_way_back(): void
    {
        config(['novarr.audiobooks.sources' => 'audible']);
        $a = $this->audiobook('Oathbringer', Audiobook::STATUS_UNMATCHED);
        $this->ask('Dune');

        $html = $this->get(route('audiobooks.manage', ['for' => $a->id]))->assertOk()->getContent();
        $this->assertStringContainsString('id="matchPanel"', $html);
        $this->assertStringContainsString('Which book is “Oathbringer”?', $html);
        foreach (['role="tablist"', 'role="tabpanel"', 'id="audiobookRequests"', 'id="audiobookSearch"', 'no book yet', 'Nothing waiting.'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, $gone);
        }
        $this->assertStringContainsString('id="scanNow"', $html, 'the header stays');
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(e(route('audiobooks.manage')), '/') . '" id="matchBack">.*Back<\/a>/s', $html);
        $this->assertStringNotContainsString('name="return" value="shelf"', $html);
        // Play and Look up on Audible for it, the lookup coming back here.
        $this->assertStringContainsString('href="' . e(route('audiobooks.show', $a->id)) . '" class="btn btn-sm btn-ghost">Play</a>', $html);
        $this->assertStringContainsString('data-audiobook-lookup="' . $a->id . '"', $html);
        $this->assertStringContainsString('<input type="hidden" name="return" value="match">', $html);

        // From the shelf: Back goes to its No book chip, and every form carries return=shelf.
        $html = $this->get(route('audiobooks.manage', ['for' => $a->id, 'return' => 'shelf']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a href="' . preg_quote(e(route('audiobooks.index', ['filter' => 'nobook'])), '/') . '" id="matchBack">.*Back to Audiobooks<\/a>/s', $html);
        $this->assertStringContainsString('<input type="hidden" name="return" value="shelf">', $html);
        $this->assertStringNotContainsString('value="match"', $html);
    }

    public function test_the_lookup_goes_back_to_the_match_panel(): void
    {
        config(['novarr.audiobooks.sources' => '']);
        $a = $this->audiobook('Oathbringer', Audiobook::STATUS_UNMATCHED);

        $this->post(route('audiobooks.manage.lookup', $a->id), ['return' => 'match'])->assertRedirect(route('audiobooks.manage', ['for' => $a->id]) . '#matchPanel');
        $this->post(route('audiobooks.manage.lookup', $a->id), ['return' => 'shelf'])->assertRedirect(route('audiobooks.manage', ['for' => $a->id, 'return' => 'shelf']) . '#matchPanel');
        $this->post(route('audiobooks.manage.lookup', $a->id))->assertRedirect(route('audiobooks.manage'));
    }
}
