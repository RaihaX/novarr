<?php

namespace Tests\Feature;

use App\Downloads\SearchBudget;
use App\Downloads\WantedList;
use App\Downloads\WantedSearcher;
use App\DownloadWanted;
use App\Jobs\RunNovelCommand;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Books added many at a time (Requests::addWantedMany(), DownloadWanted::$bulk)
 * leave the day's searches to the others: a slower backoff, a share of the
 * day, and a place behind every single book. Nothing is ever found here
 * (Prowlarr is faked), and only the scheduled command searches.
 */
class BulkWantedSearchesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const NOW = '2027-03-10 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW));
        Mail::fake();
        Bus::fake([SearchWanted::class, RunNovelCommand::class]);
        Http::fake(['*' => Http::response([])]);
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
            'novarr.downloads.searches_per_day' => 60,
            'novarr.downloads.searches_per_run' => 10,
            'novarr.downloads.add_many_spacing_minutes' => 30,
        ]);
    }

    // --- Helpers -----------------------------------------------------------------

    /** Add books "Bulk 1" … "Bulk $n" together. */
    private function addMany(int $n): void
    {
        $books = array_map(fn(int $i) => ['title' => "Bulk {$i}", 'author' => 'Ann Author'], range(1, $n));
        $this->assertCount($n, app(Requests::class)->addWantedMany($this->owner(), $books)['added']);
    }

    private function addOne(string $title): void
    {
        $this->assertTrue(app(Requests::class)->addWanted($this->owner(), $title, 'Ann Author')['added']);
    }

    private function readerAsks(string $title): void
    {
        NovelRequest::create([
            'user_id' => $this->makeReader()->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'author' => 'Ann Author',
            'normalized_title' => Discover::normalizeName($title), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    private function row(string $title): DownloadWanted
    {
        return DownloadWanted::where('novel_request_id', NovelRequest::where('title', $title)->sole()->id)->sole();
    }

    /** The titles searched on Prowlarr so far, in order. */
    private function searched(): array
    {
        return Http::recorded()->map(fn(array $pair) => $pair[0])
            ->filter(fn($request) => str_starts_with($request->url(), 'http://prowlarr.test/api/v1/search'))
            ->map(function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return trim(str_replace('Ann Author', '', (string) $query['query']));
            })->values()->all();
    }

    private function run15MinuteRuns(string $from, string $to): void
    {
        for ($at = Carbon::parse($from); $at->lt(Carbon::parse($to)); $at = $at->copy()->addMinutes(15)) {
            $this->travelTo($at);
            $this->assertSame(0, Artisan::call('downloads:search-wanted'));
        }
    }

    // --- The mark ------------------------------------------------------------------

    public function test_only_books_added_together_are_bulk(): void
    {
        $this->readerAsks('Asked');
        $this->addOne('Single');
        app(Requests::class)->addWantedMany($this->owner(), [['title' => 'Asked'], ['title' => 'Single'], ['title' => 'Alpha'], ['title' => 'Bravo']]);

        $this->assertSame(
            ['Asked' => false, 'Single' => false, 'Alpha' => true, 'Bravo' => true],
            collect(['Asked', 'Single', 'Alpha', 'Bravo'])->mapWithKeys(fn(string $t) => [$t => $this->row($t)->bulk])->all(),
        );
    }

    // --- The backoff -----------------------------------------------------------------

    public function test_a_bulk_book_not_found_is_searched_again_after_a_day_a_single_one_after_an_hour(): void
    {
        $this->addMany(1);
        $this->addOne('Single');
        Artisan::call('downloads:search-wanted');

        $this->assertSame([1, 1], [$this->row('Bulk 1')->searches, $this->row('Single')->searches]);
        $this->assertSame('2027-03-11 00:00:00', $this->row('Bulk 1')->next_search_at->toDateTimeString());
        $this->assertSame('2027-03-10 01:00:00', $this->row('Single')->next_search_at->toDateTimeString());

        // Then after three days, then every week.
        foreach (['2027-03-11 00:00:00' => '2027-03-14 00:00:00', '2027-03-14 00:00:00' => '2027-03-21 00:00:00', '2027-03-21 00:00:00' => '2027-03-28 00:00:00'] as $at => $next) {
            $this->travelTo(Carbon::parse($at));
            Artisan::call('downloads:search-wanted');
            $this->assertSame($next, $this->row('Bulk 1')->next_search_at->toDateTimeString());
        }
    }

    // --- The share of a day --------------------------------------------------------------

    public function test_a_day_of_bulk_books_leaves_searches_for_a_reader(): void
    {
        $this->addMany(25);
        $this->run15MinuteRuns('2027-03-10 00:00:00', '2027-03-10 23:00:00');

        $this->assertCount(25, $this->searched(), 'each once: none again on the first day');
        $this->travelTo(Carbon::parse('2027-03-10 22:50:00'));
        $this->readerAsks('Asked');
        $this->run15MinuteRuns('2027-03-10 23:00:00', '2027-03-10 23:15:00');
        $this->assertSame('Asked', $this->searched()[25]);
    }

    public function test_bulk_books_stop_at_their_share_and_wait_untouched(): void
    {
        // Fifty due at once, and again every hour: far more than the day has.
        config(['novarr.downloads.add_many_spacing_minutes' => 0, 'novarr.downloads.add_many_backoff_hours' => [1.0]]);
        $this->addMany(50);
        $this->run15MinuteRuns('2027-03-10 00:00:00', '2027-03-10 23:00:00');

        $this->assertCount(30, $this->searched());
        $this->assertSame([30, 30], [SearchBudget::used(), SearchBudget::usedInBulk()]);
        // Those that found no place keep their time.
        $this->assertSame(20, DownloadWanted::where('searches', 0)->where('next_search_at', Carbon::parse(self::NOW))->count());

        $this->travelTo(Carbon::parse('2027-03-10 22:50:00'));
        $this->readerAsks('Asked');
        $this->run15MinuteRuns('2027-03-10 23:00:00', '2027-03-10 23:15:00');
        $this->assertSame('Asked', $this->searched()[30]);
        $this->assertCount(31, $this->searched());

        // A new day, a new share: those still waiting for their first search go first.
        $this->run15MinuteRuns('2027-03-11 00:00:00', '2027-03-11 00:30:00');
        $this->assertCount(51, $this->searched());
        $this->assertSame('Asked', $this->searched()[31]);
        $this->assertSame(1, DownloadWanted::where('searches', 0)->count());
    }

    public function test_share_zero_never_searches_bulk_books_by_itself(): void
    {
        config(['novarr.downloads.add_many_share' => 0.0]);
        $this->addMany(3);
        $this->addOne('Single');
        $this->run15MinuteRuns('2027-03-10 02:00:00', '2027-03-10 02:15:00');
        $this->assertSame(['Single'], $this->searched());
    }

    public function test_share_one_lets_bulk_books_use_the_whole_day(): void
    {
        config([
            'novarr.downloads.add_many_share' => 1.0, 'novarr.downloads.searches_per_day' => 12,
            'novarr.downloads.add_many_spacing_minutes' => 0,
        ]);
        $this->addMany(20);
        $this->run15MinuteRuns('2027-03-10 00:00:00', '2027-03-10 01:00:00');
        $this->assertCount(12, $this->searched());
    }

    public function test_search_now_is_not_held_back_by_the_share_nor_counted_in_it(): void
    {
        config(['novarr.downloads.add_many_share' => 0.0]);
        $this->addMany(1);
        $this->post(route('downloads.wanted.search', $this->row('Bulk 1')->id))->assertRedirect();

        $this->assertSame(['Bulk 1'], $this->searched());
        $this->assertSame([1, 0], [SearchBudget::used(), SearchBudget::usedInBulk()]);
        $this->assertTrue($this->row('Bulk 1')->bulk);
        $this->assertSame('2027-03-11 00:00:00', $this->row('Bulk 1')->next_search_at->toDateTimeString());
    }

    public function test_the_first_book_searched_at_once_counts_in_the_share(): void
    {
        $this->addMany(1);
        (new SearchWanted((int) $this->row('Bulk 1')->id))->handle(app(\App\Downloads\WantedSearcher::class));
        $this->assertSame([1, 1], [SearchBudget::used(), SearchBudget::usedInBulk()]);
    }

    // --- The order --------------------------------------------------------------------

    public function test_single_books_come_before_bulk_ones_whatever_their_time(): void
    {
        config(['novarr.downloads.add_many_spacing_minutes' => 0]);
        $this->addMany(2);
        $this->row('Bulk 1')->forceFill(['next_search_at' => null])->save();
        $this->travelTo(Carbon::parse(self::NOW)->addHour());
        $this->addOne('Single');
        $this->travelTo(Carbon::parse(self::NOW)->addHours(2));
        $this->readerAsks('Asked');

        $titles = fn(int $limit) => app(WantedList::class)->due($limit)->map(fn(DownloadWanted $r) => $r->title())->all();
        $this->assertSame(['Single', 'Asked', 'Bulk 1', 'Bulk 2'], $titles(10));
        $this->assertSame(['Single', 'Asked'], $titles(2));
    }

    // --- What the owner is told holds ---------------------------------------------

    public function test_the_first_searches_are_never_closer_than_their_share_of_the_day_allows(): void
    {
        // Half of 60 a day is 30: one every 48 minutes, whatever the shorter spacing asked for.
        $this->assertSame(48, WantedList::addManySpacing());
        $made = app(Requests::class)->addWantedMany($this->owner(), [
            ['title' => 'Spaced 1', 'author' => 'Ann Author'], ['title' => 'Spaced 2', 'author' => 'Ann Author'], ['title' => 'Spaced 3', 'author' => 'Ann Author'],
        ]);
        $this->assertSame(48, $made['spacing_minutes']);
        $this->assertSame(Carbon::parse(self::NOW)->addMinutes(96)->toDateTimeString(), $made['last_search_at']->toDateTimeString());

        // A longer spacing is kept; a share of all, or none, leaves it as set; 0 is all at once.
        config(['novarr.downloads.add_many_spacing_minutes' => 90]);
        $this->assertSame(90, WantedList::addManySpacing());
        config(['novarr.downloads.add_many_spacing_minutes' => 30, 'novarr.downloads.add_many_share' => 1]);
        $this->assertSame(30, WantedList::addManySpacing());
        config(['novarr.downloads.add_many_share' => 0]);
        $this->assertSame(30, WantedList::addManySpacing());
        config(['novarr.downloads.add_many_spacing_minutes' => 0, 'novarr.downloads.add_many_share' => 0.5]);
        $this->assertSame(0, WantedList::addManySpacing());
    }

    public function test_a_job_of_a_bulk_book_is_held_by_the_share_too(): void
    {
        // All at once: every book has a job, and the share is all that stands between them and the day's searches.
        config(['novarr.downloads.add_many_spacing_minutes' => 0, 'novarr.downloads.searches_per_day' => 4, 'novarr.downloads.add_many_share' => 0.5]);
        $this->addMany(3);
        $rows = DownloadWanted::orderBy('id')->get();
        $statuses = $rows->map(fn(DownloadWanted $row) => app(WantedSearcher::class)->search($row, true)['status'])->all();

        $this->assertSame(['nothing', 'nothing', 'capped'], $statuses);
        $this->assertSame([2, 2], [SearchBudget::usedInBulk(), SearchBudget::used()]);
        // The third stays due as it was, for tomorrow's share; the owner's own search of it goes through.
        $third = $rows[2]->fresh();
        $this->assertSame([0, null], [$third->searches, $third->last_searched_at]);
        $this->assertSame('nothing', app(WantedSearcher::class)->search($third, false)['status']);
    }
}
