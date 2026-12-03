<?php

namespace Tests\Feature;

use App\DownloadEvent;
use App\DownloadGrab;
use App\Downloads\DownloadHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Downloads → History (App\Downloads\DownloadHistory): one row per release
 * (the events of one grab), its latest state, the state / kind / title
 * filters, paging by release, and the page that shows it.
 */
class DownloadHistoryTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private int $ref = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function grab(string $title, string $kind = 'ebook', string $status = 'imported'): DownloadGrab
    {
        return DownloadGrab::create([
            'kind' => $kind, 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => (string) $this->ref++,
            'title' => $title, 'size' => 1_000_000, 'indexer' => 'NZBgeek', 'status' => $status, 'guid' => 'g-' . $this->ref,
            'progress_at' => now(),
        ]);
    }

    /** @param list<array{0: string, 1?: ?string}> $events event, message */
    private function events(DownloadGrab $grab, array $events): void
    {
        foreach ($events as $e) {
            DownloadEvent::log($e[0], $grab->title, $e[1] ?? null, $grab);
        }
    }

    private function page(array $filters = [], int $perPage = DownloadHistory::PER_PAGE)
    {
        return app(DownloadHistory::class)->page($filters, $perPage);
    }

    public function test_the_events_of_one_grab_are_one_release_with_its_timeline(): void
    {
        $orchard = $this->grab('Ada.Wren-The.Quiet.Orchard.EPUB');
        $this->events($orchard, [
            [DownloadEvent::AUTO_GRABBED, 'epub · NZBGet'],
            [DownloadEvent::COMPLETED, 'In the inbox as “Orchard”.'],
            [DownloadEvent::IMPORTED, 'Waiting in review: check it is the right book.'],
            [DownloadEvent::TIDIED, 'imported (usenet)'],
        ]);
        $ferry = $this->grab('Night.Ferry.003.cbz', 'comic', 'failed');
        $this->events($ferry, [
            [DownloadEvent::GRABBED],
            [DownloadEvent::BLOCKLISTED, 'Not grabbed automatically again.'],
            [DownloadEvent::FAILED, 'PAR repair failed'],
        ]);
        // No grab: a row of its own.
        DownloadEvent::log(DownloadEvent::NEEDS_CHOICE, 'The Lamplighter', '4 results, none a clear match to grab alone.');

        $page = $this->page();

        $this->assertSame(3, $page->total());
        $rows = collect($page->items());
        $this->assertSame(['The Lamplighter', 'Night.Ferry.003.cbz', 'Ada.Wren-The.Quiet.Orchard.EPUB'], $rows->pluck('title')->all(), 'newest first, by the latest event');

        [$lone, $failed, $imported] = $rows->all();
        $this->assertSame(DownloadHistory::OTHER, $lone->state);
        $this->assertSame('Needs your choice', $lone->label);
        $this->assertNull($lone->grab);
        $this->assertCount(1, $lone->events);

        $this->assertSame(DownloadHistory::BLOCKLISTED, $failed->state);
        $this->assertSame('comic', $failed->kind);
        $this->assertSame([DownloadEvent::GRABBED, DownloadEvent::BLOCKLISTED, DownloadEvent::FAILED], $failed->events->pluck('event')->all(), 'oldest first');
        $this->assertSame('PAR repair failed', $failed->latest->message);

        $this->assertSame(DownloadHistory::IMPORTED, $imported->state, 'the tidy-up after the import does not change it');
        $this->assertSame('Imported', $imported->label);
        $this->assertSame($orchard->id, $imported->grab->id);
        $this->assertCount(4, $imported->events);
    }

    public function test_the_state_filter(): void
    {
        $this->events($imported = $this->grab('Imported One'), [[DownloadEvent::GRABBED], [DownloadEvent::IMPORTED]]);
        $this->events($this->grab('Blocked One', 'ebook', 'failed'), [[DownloadEvent::GRABBED], [DownloadEvent::BLOCKLISTED], [DownloadEvent::FAILED, 'bad']]);
        $this->events($this->grab('Failed One', 'ebook', 'failed'), [[DownloadEvent::GRABBED], [DownloadEvent::FAILED, 'not in the review queue']]);
        $this->events($this->grab('Under Way', 'audiobook', 'downloading'), [[DownloadEvent::AUTO_GRABBED]]);
        $this->events($this->grab('Finished', 'audiobook', 'completed'), [[DownloadEvent::GRABBED], [DownloadEvent::COMPLETED]]);
        // Failed, then imported by hand.
        $this->events($rescued = $this->grab('Rescued'), [[DownloadEvent::GRABBED], [DownloadEvent::BLOCKLISTED], [DownloadEvent::FAILED], [DownloadEvent::IMPORTED]]);
        DownloadEvent::log(DownloadEvent::NEEDS_CHOICE, 'No grab');

        $titles = fn (?string $state) => collect($this->page(['state' => $state])->items())->pluck('title')->sort()->values()->all();

        $this->assertSame(['Imported One', 'Rescued'], $titles('imported'));
        $this->assertSame(['Blocked One', 'Failed One'], $titles('failed'), 'Failed includes the blocklisted');
        $this->assertSame(['Blocked One'], $titles('blocklisted'));
        $this->assertSame(['Finished', 'Under Way'], $titles('in_progress'));
        $this->assertCount(7, $titles(null));
        $this->assertCount(7, $titles('nonsense'), 'an unknown state is All');
    }

    public function test_the_kind_and_title_filters(): void
    {
        $this->events($this->grab('Ada Wren - The Quiet Orchard'), [[DownloadEvent::GRABBED]]);
        $this->events($this->grab('Ada Wren - The Quiet Orchard (Unabridged)', 'audiobook'), [[DownloadEvent::GRABBED]]);
        $this->events($this->grab('Night Ferry 003', 'comic'), [[DownloadEvent::GRABBED]]);
        $this->events($this->grab('100% Orchard'), [[DownloadEvent::GRABBED]]);

        $titles = fn (array $f) => collect($this->page($f)->items())->pluck('title')->sort()->values()->all();

        $this->assertSame(['Ada Wren - The Quiet Orchard (Unabridged)'], $titles(['kind' => 'audiobook']));
        $this->assertSame(['Night Ferry 003'], $titles(['kind' => 'comic']));
        $this->assertSame(['100% Orchard', 'Ada Wren - The Quiet Orchard'], $titles(['kind' => 'book']));
        $this->assertSame(['100% Orchard', 'Ada Wren - The Quiet Orchard', 'Ada Wren - The Quiet Orchard (Unabridged)'], $titles(['q' => 'orchard']));
        $this->assertSame(['Ada Wren - The Quiet Orchard'], $titles(['q' => 'quiet', 'kind' => 'book']));
        $this->assertSame(['100% Orchard'], $titles(['q' => '100%']), 'a % is a character, not a wildcard');
        $this->assertSame([], $titles(['q' => '_00']), 'so is an underscore');
        $this->assertCount(4, $titles(['kind' => 'ebook', 'q' => ['an', 'array']]), 'unknown values are All');
    }

    public function test_paging_counts_releases_not_events_and_loads_a_page_in_a_few_queries(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->events($this->grab(sprintf('Release %02d', $i)), [[DownloadEvent::GRABBED], [DownloadEvent::COMPLETED], [DownloadEvent::IMPORTED]]);
        }
        $this->events($this->grab('Failed', 'ebook', 'failed'), [[DownloadEvent::GRABBED], [DownloadEvent::FAILED]]);

        $first = $this->page();
        $this->assertSame(31, $first->total());
        $this->assertCount(25, $first->items());
        $this->assertSame('Failed', $first->items()[0]->title);
        $this->assertCount(3, $first->items()[1]->events, 'every event of a release on its page');

        $this->app['request']->query->set('page', 2);
        $second = $this->page();
        $this->assertCount(6, $second->items());
        $this->assertSame('Release 01', last($second->items())->title);

        $this->assertSame(30, $this->page(['state' => 'imported'])->total());

        // The grouped page, its count, the timelines and the grabs (with their request and series): never one per row.
        DB::enableQueryLog();
        $this->app['request']->query->set('page', 1);
        $this->page();
        $this->assertLessThanOrEqual(6, count(DB::getQueryLog()));
        DB::disableQueryLog();
    }

    public function test_the_history_tab_shows_one_row_per_release_that_opens_to_its_timeline(): void
    {
        $grab = $this->grab('Ada.Wren-The.Quiet.Orchard.EPUB', 'ebook', 'failed');
        $this->events($grab, [
            [DownloadEvent::GRABBED, 'epub · NZBGet'],
            [DownloadEvent::COMPLETED, 'In the inbox as “Orchard”.'],
            [DownloadEvent::FAILED, 'There is no ePub in this download: only a PDF.'],
        ]);
        $this->events($this->grab('Tobias Wren - Small Engines', 'audiobook'), [[DownloadEvent::GRABBED], [DownloadEvent::IMPORTED, 'Added to the audiobooks.']]);

        $html = $this->get(route('downloads.index', ['tab' => 'history']))->assertOk()
            ->assertDontSee('<table class="table dl-history"', false)
            ->assertSee('There is no ePub in this download: only a PDF.')
            ->assertSee('Download finished')
            ->assertSee('Search the history by title')
            ->getContent();

        $this->assertSame(1, substr_count($html, '>Ada.Wren-The.Quiet.Orchard.EPUB<'), 'one row, not one per event');
        $this->assertSame(2, substr_count($html, '<details class="dl-hist-item">'));
        $this->assertMatchesRegularExpression('#<summary class="dl-hist-sum">.*?Ada\.Wren-The\.Quiet\.Orchard\.EPUB.*?Failed.*?</summary>#s', $html);
        // The filters are plain links that keep the others.
        $this->assertStringContainsString('href="' . e(route('downloads.index', ['tab' => 'history', 'state' => 'failed'])) . '"', $html);

        $this->get(route('downloads.index', ['tab' => 'history', 'state' => 'failed', 'kind' => 'book']))->assertOk()
            ->assertSee('Ada.Wren-The.Quiet.Orchard.EPUB')
            ->assertDontSee('Tobias Wren - Small Engines')
            ->assertSee('href="' . e(route('downloads.index', ['tab' => 'history', 'state' => 'failed', 'kind' => 'audiobook'])) . '"', false)
            ->assertSee('<input type="hidden" name="state" value="failed">', false);

        $this->get(route('downloads.index', ['tab' => 'history', 'q' => 'nothing like it']))->assertOk()->assertSee('Nothing matches')->assertSee('id="historyEmpty"', false);
    }
}
