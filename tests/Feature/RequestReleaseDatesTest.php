<?php

namespace Tests\Feature;

use App\Books\AppleBooks;
use App\Books\BookLinkReader;
use App\Books\BookLookup;
use App\Books\Hardcover;
use App\DownloadWanted;
use App\Downloads\SearchBudget;
use App\Downloads\WantedSearcher;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\RequestBrowse;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Titles that are not out yet (pre-orders): the catalogues' full release
 * date carried into the request (release_date, unreleased), its wanted row
 * held until that day (not searched automatically, not counted), the
 * owner's "Search now" held as well, and `requests:release-dates`
 * looking dates up (selection, limit, slipped dates, failures, dry run).
 * Every service is faked.
 */
class RequestReleaseDatesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $owner;
    private User $reader;
    private string $readerToken;
    private string $ownerToken;

    /** Hardcover's answers (GraphQL), when a test sets them. */
    private ?\Closure $hardcover = null;

    /** Google's publishedDate for The Quiet Orchard by Ada Wren. */
    private string $published = '2027-03-12';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([SearchWanted::class, \App\Jobs\RunNovelCommand::class]);
        // 1 Dec 2026, mid-morning in the app's time zone.
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00', config('app.timezone')));
        config([
            'mail.default' => 'smtp',
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
            'novarr.downloads.auto_grab' => false,
        ]);

        $this->owner = $this->enableSignIn();
        $this->owner->forceFill(['email' => 'owner@example.test'])->save();
        $this->reader = $this->makeReader();
        $this->readerToken = $this->tokenFor($this->reader);
        $this->ownerToken = $this->tokenFor($this->owner);

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if ($url === Hardcover::ENDPOINT && $this->hardcover !== null) {
                return ($this->hardcover)($request);
            }
            if (str_contains($url, 'googleapis.com')) {
                return Http::response(['items' => [
                    ['id' => 'g1', 'volumeInfo' => [
                        'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'publishedDate' => $this->published,
                        'canonicalVolumeLink' => 'https://books.google.com/books/about/The_Quiet_Orchard.html?id=g1',
                        'infoLink' => 'https://books.google.com/books?id=g1',
                    ]],
                    ['id' => 'g2', 'volumeInfo' => [
                        'title' => 'The Quiet Orchard', 'authors' => ['Someone Else'], 'publishedDate' => '2011',
                        'infoLink' => 'https://books.google.com/books?id=g2',
                    ]],
                ]]);
            }
            if (str_contains($url, 'openlibrary.org')) {
                return Http::response(['docs' => [], 'works' => []]);
            }
            if (str_starts_with($url, 'http://prowlarr.test/api/v1/search')) {
                return Http::response([]);
            }

            return Http::response('unexpected ' . $url, 599);
        });
    }

    // --- Helpers -------------------------------------------------------------------

    private function search(string $q = 'quiet orchard'): array
    {
        $id = $this->asToken($this->readerToken)->postJson('/api/v1/requests/searches', ['q' => $q, 'medium' => 'book'])->assertStatus(202)->json('search.id');

        return $this->asToken($this->readerToken)->getJson("/api/v1/requests/searches/{$id}")->assertOk()->json('search');
    }

    /** Ask for a result of a book search (by its author), as a book or its audiobook: the API's request object. */
    private function ask(string $author, string $format = 'ebook'): array
    {
        $search = $this->search();
        $result = collect($search['results'])->firstWhere('author', $author);

        return $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['search_id' => $search['id'], 'key' => $result['key'], 'format' => $format])
            ->assertCreated()->json('request');
    }

    private function pending(string $title, array $extra = []): NovelRequest
    {
        return NovelRequest::create($extra + [
            'user_id' => $this->reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title,
            'normalized_title' => \App\Services\Discover::normalizeName($title), 'author' => 'Ada Wren',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    /**
     * The catalogue answers by title (candidates() shaped as BookLookup's),
     * recording what was looked up; $throw: every lookup fails.
     */
    private function fakeLookup(array $byTitle, bool $throw = false): object
    {
        $fake = new class ($byTitle, $throw) extends BookLookup {
            public array $asked = [];

            public function __construct(private array $byTitle, private bool $throw)
            {
            }

            public function candidates(array $query, int $limit = 10): array
            {
                $this->asked[] = (string) ($query['title'] ?? '');
                if ($this->throw) {
                    throw new \RuntimeException('The catalogue is down.');
                }

                return array_map(fn(array $c) => BookLookup::shape($c), $this->byTitle[(string) ($query['title'] ?? '')] ?? []);
            }
        };
        $this->app->instance(BookLookup::class, $fake);

        return $fake;
    }

    private function heldUntil(string $day): Carbon
    {
        return Carbon::parse($day, config('app.timezone'))->startOfDay();
    }

    // --- From the catalogue into the request ------------------------------------------

    public function test_a_full_date_ahead_makes_a_pre_order_held_until_its_day(): void
    {
        $request = $this->ask('Ada Wren');

        // The request object: the release keys, with only later additions behind them.
        $this->assertSame(['release_date', 'unreleased', 'release_date_by_owner', 'library_novel_id', 'catalogue_links', 'author_links'], array_slice(array_keys($request), -6));
        $this->assertFalse($request['release_date_by_owner']);
        $this->assertSame(['2027-03-12', true], [$request['release_date'], $request['unreleased']]);
        $model = NovelRequest::findOrFail($request['id']);
        $this->assertTrue($model->isUnreleased());
        $this->assertSame('2027-03-12', $model->candidateList()[0]['release_date'] ?? null, 'kept on its candidate too');

        // On the wanted list, held until that day: no search now.
        $row = DownloadWanted::where('novel_request_id', $model->id)->sole();
        $this->assertTrue($row->next_search_at->equalTo($this->heldUntil('2027-03-12')));
        Bus::assertNotDispatched(SearchWanted::class);

        // The audiobook of the same result: the same date.
        $audiobook = $this->ask('Ada Wren', 'audiobook');
        $this->assertSame(['audiobook', '2027-03-12', true], [$audiobook['medium'], $audiobook['release_date'], $audiobook['unreleased']]);
        $this->assertTrue(DownloadWanted::where('novel_request_id', $audiobook['id'])->sole()->next_search_at->equalTo($this->heldUntil('2027-03-12')));
        Bus::assertNotDispatched(SearchWanted::class);

        // Every endpoint returning a request object says so (the list, one request).
        $this->asToken($this->readerToken)->getJson('/api/v1/requests')->assertOk()
            ->assertJsonPath('requests.0.unreleased', true)->assertJsonPath('requests.0.release_date', '2027-03-12');
        $this->asToken($this->ownerToken)->getJson("/api/v1/requests/{$model->id}")->assertOk()->assertJsonPath('request.unreleased', true);
    }

    public function test_a_year_only_gives_no_release_date_and_searches_at_once(): void
    {
        $request = $this->ask('Someone Else');

        $this->assertSame([null, false], [$request['release_date'], $request['unreleased']]);
        $this->assertNull(NovelRequest::findOrFail($request['id'])->release_date);
        Bus::assertDispatched(SearchWanted::class, 1);
    }

    public function test_a_day_that_has_come_is_not_a_pre_order(): void
    {
        $this->published = '2026-12-01';
        $request = $this->ask('Ada Wren');

        $this->assertSame(['2026-12-01', false], [$request['release_date'], $request['unreleased']], 'out today');
        Bus::assertDispatched(SearchWanted::class, 1);
        // A decided request is never unreleased.
        $future = $this->pending('Later', ['release_date' => '2027-01-01', 'status' => NovelRequest::STATUS_DECLINED]);
        $this->assertFalse($future->isUnreleased());
    }

    public function test_each_catalogue_that_gives_a_full_date_carries_it(): void
    {
        // Apple Books: releaseDate is a full timestamp.
        $this->assertSame('2027-03-12', AppleBooks::candidate(['trackId' => 1, 'trackName' => 'X', 'releaseDate' => '2027-03-12T07:00:00Z'])['release_date']);
        $this->assertNull(AppleBooks::candidate(['trackId' => 1, 'trackName' => 'X'])['release_date']);
        // Hardcover: release_date beside release_year (search documents and the books table).
        $this->assertSame('2027-03-12', Hardcover::candidate(['id' => 1, 'title' => 'X', 'release_year' => 2027, 'release_date' => '2027-03-12'])['release_date']);
        $this->assertNull(Hardcover::candidate(['id' => 1, 'title' => 'X', 'release_year' => 2027])['release_date'], 'a year only');
        $this->assertSame('2027-03-12', Hardcover::discoverItem(['title' => 'X', 'slug' => 'x', 'release_year' => 2027, 'release_date' => '2027-03-12'])['release_date']);
        // A pasted link: Google Books' volume, and whatever the page gave, finished.
        $this->assertSame('2027-03-12', BookLinkReader::fromGoogleVolume(['title' => 'X', 'publishedDate' => '2027-03-12'])['release_date']);
        $this->assertArrayNotHasKey('release_date', BookLinkReader::fromGoogleVolume(['title' => 'X', 'publishedDate' => '2027']));
        $link = ['url' => 'https://www.goodreads.com/book/show/1', 'site' => 'goodreads'];
        $this->assertSame('2027-03-12', BookLinkReader::finish(['title' => 'X', 'release_date' => '2027-03-12'], $link)['release_date']);
        $this->assertNull(BookLinkReader::finish(['title' => 'X', 'year' => 2027], $link)['release_date']);
        // Merged entries keep the first full date among their sources; Open Library gives a year only.
        $merged = BookLookup::merge([
            BookLookup::shape(['source' => 'openlibrary', 'title' => 'X', 'authors' => ['A B'], 'year' => 2027]),
            BookLookup::shape(['source' => 'itunes', 'title' => 'X', 'authors' => ['A B'], 'release_date' => '2027-03-12']),
        ]);
        $this->assertSame([2027, '2027-03-12'], [$merged[0]['year'], $merged[0]['release_date']]);
    }

    public function test_hardcover_is_asked_for_the_release_date_of_its_shelf_books(): void
    {
        config(['novarr.books.sources' => ['google', 'openlibrary', 'hardcover'], 'novarr.books.hardcover_token' => 'test-token', 'novarr.books.hardcover_interval_ms' => 0]);
        $this->hardcover = function (HttpRequest $r) {
            $query = (string) $r['query'];
            if (str_contains($query, 'books_trending')) {
                return Http::response(['data' => ['books_trending' => ['ids' => [1], 'error' => null]]]);
            }

            return Http::response(['data' => ['books' => [
                ['id' => 1, 'title' => 'Tomorrow Book', 'slug' => 'tomorrow', 'release_year' => 2027, 'release_date' => '2027-03-12', 'contributions' => [['author' => ['name' => 'Ada Wren']]]],
            ]]]);
        };

        $page = app(RequestBrowse::class)->page('book', 'hardcover_trending', 1);

        Http::assertSent(fn(HttpRequest $r) => str_contains((string) $r['query'], 'books(where:') && str_contains((string) $r['query'], 'release_date'));
        $this->assertSame('2027-03-12', $page['groups'][0]['release_date']);
        $this->assertSame('2027-03-12', $page['groups'][0]['hits'][0]['release_date']);
    }

    // --- Searching ------------------------------------------------------------------------

    public function test_a_pre_order_is_not_searched_automatically_nor_by_the_owner(): void
    {
        $model = NovelRequest::findOrFail($this->ask('Ada Wren')['id']);
        $row = DownloadWanted::where('novel_request_id', $model->id)->sole();
        $row->forceFill(['next_search_at' => now()->subMinute()])->save(); // as if due

        $outcome = app(WantedSearcher::class)->search($row, true);

        $this->assertSame(['unreleased', 'Not out yet: searched from 12 Mar 2027.'], [$outcome['status'], $outcome['message']]);
        $row->refresh();
        $this->assertSame([0, null], [$row->searches, $row->last_searched_at]);
        $this->assertTrue($row->next_search_at->equalTo($this->heldUntil('2027-03-12')), 'held again');
        $this->assertSame(0, SearchBudget::used(), 'no search spent');
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'prowlarr.test'));

        // The scheduled run: not due, nothing searched.
        $this->artisan('downloads:search-wanted')->expectsOutputToContain('Searched 0.')->assertSuccessful();
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'prowlarr.test'));

        // The owner's "Search now" is held too: told the day (information, not an error).
        $this->asSignedIn($this->owner)->post(route('downloads.wanted.search', $row->id))->assertRedirect()
            ->assertSessionHas('info', fn($m) => str_contains($m, 'is searched from 12 Mar 2027'))->assertSessionMissing('error');
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'prowlarr.test'));
        $this->assertSame(0, $row->fresh()->searches);

        // The downloads page says why it waits.
        $this->asSignedIn($this->owner)->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()
            ->assertSee('Held until 12 Mar 2027 (not out yet)');

        // Its day comes: searched as any other.
        $this->travelTo(Carbon::parse('2027-03-12 08:00:00', config('app.timezone')));
        $this->assertFalse($model->fresh()->isUnreleased());
        $this->asToken($this->readerToken)->getJson("/api/v1/requests/{$model->id}")->assertOk()->assertJsonPath('request.unreleased', false);
        $this->artisan('downloads:search-wanted')->expectsOutputToContain('Searched 1.')->assertSuccessful();
        $this->assertSame(1, $row->fresh()->searches);
        $this->asSignedIn($this->owner)->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->assertDontSee('not out yet)');
    }

    // --- The pending limit -------------------------------------------------------------------

    private function freeText(string $title)
    {
        return $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['title' => $title, 'medium' => 'novel']);
    }

    private function counted(): int
    {
        return \App\Services\Requests\Requests::countsTowardsLimit(NovelRequest::where('user_id', $this->reader->id))->count();
    }

    public function test_a_request_turned_coming_soon_frees_its_place_until_its_day(): void
    {
        config(['novarr.requests.max_pending_per_reader' => 2]);
        $first = $this->pending('First Book');
        $this->pending('Second Book');
        $this->freeText('Third Series')->assertStatus(429)->assertJsonPath('code', 'pending_limit');

        // The owner dates one ahead: it no longer counts, and the reader asks for another.
        $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$first->id}/release-date", ['release_date' => '2027-03-12'])->assertOk();
        $this->assertSame(1, $this->counted());
        $this->freeText('Third Series')->assertCreated();
        $this->assertSame(2, $this->counted());
        $this->freeText('Fourth Series')->assertStatus(429)->assertJsonPath('code', 'pending_limit');
        // An uploaded book never counted here (its own limit), and still does not.
        $this->pending('Uploaded Book', ['upload_path' => 'books/uploads/x.epub']);
        $this->assertSame(2, $this->counted());

        // The day before: still exempt. Its day: it counts again.
        $this->travelTo(Carbon::parse('2027-03-11 23:30:00', config('app.timezone')));
        $this->assertSame(2, $this->counted());
        $this->travelTo(Carbon::parse('2027-03-12 00:30:00', config('app.timezone')));
        $this->assertSame(3, $this->counted());
        NovelRequest::where('title', 'Second Book')->first()->forceFill(['status' => NovelRequest::STATUS_DECLINED])->save();
        $this->assertSame(2, $this->counted());
        $this->freeText('Fourth Series')->assertStatus(429)->assertJsonPath('code', 'pending_limit');
    }

    public function test_a_new_request_not_out_yet_is_accepted_at_the_limit(): void
    {
        config(['novarr.requests.max_pending_per_reader' => 1]);
        $this->pending('Other Book');
        $this->freeText('Some Series')->assertStatus(429)->assertJsonPath('code', 'pending_limit');

        // The Quiet Orchard by Ada Wren is out 12 Mar 2027: accepted, as a book and as its audiobook.
        $this->assertTrue($this->ask('Ada Wren')['unreleased']);
        $this->assertTrue($this->ask('Ada Wren', 'audiobook')['unreleased']);
        $this->assertSame(1, $this->counted(), 'neither counts');

        // One with no date (or out already) is still refused.
        $this->freeText('Some Series')->assertStatus(429)->assertJsonPath('code', 'pending_limit');
    }

    // --- requests:release-dates ---------------------------------------------------------------

    public function test_the_command_picks_never_checked_then_stale_pre_orders_at_most_twenty(): void
    {
        $fake = $this->fakeLookup([]);
        for ($i = 1; $i <= 19; $i++) {
            $this->pending("Never {$i}");
        }
        $this->pending('Stale nine days', ['release_date' => '2027-05-01', 'release_checked_at' => now()->subDays(9)]);
        $this->pending('Stale eight days', ['release_date' => '2027-05-01', 'release_checked_at' => now()->subDays(8)]);
        // Never chosen:
        $this->pending('Checked recently', ['release_date' => '2027-05-01', 'release_checked_at' => now()->subDays(2)]);
        $this->pending('Out already', ['release_date' => '2026-01-01', 'release_checked_at' => now()->subDays(30)]);
        $this->pending('Checked, no date', ['release_checked_at' => now()->subDays(30)]);
        $this->pending('Declined', ['status' => NovelRequest::STATUS_DECLINED]);
        $this->pending('A manga', ['medium' => Novel::MEDIUM_MANGA]);
        $this->pending('An upload', ['upload_path' => 'uploads/x.epub', 'upload_meta' => ['sha1' => 'abc']]);
        $this->pending('An audiobook', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'release_checked_at' => now()->subDays(30), 'release_date' => '2027-02-01']);

        $this->artisan('requests:release-dates')->assertSuccessful();

        $never = array_map(fn($i) => "Never {$i}", range(1, 19));
        $this->assertSame([...$never, 'An audiobook'], $fake->asked, 'never checked first, then the oldest check; twenty');
        $this->assertTrue(NovelRequest::where('title', 'Stale eight days')->sole()->release_checked_at->lt(now()->subDays(7)), 'left for the next run');

        // The next run: the rest that are due.
        $fake->asked = [];
        $this->artisan('requests:release-dates')->assertSuccessful();
        $this->assertSame(['Stale nine days', 'Stale eight days'], $fake->asked);
    }

    public function test_the_command_stores_the_earliest_matching_full_date_and_holds_the_row(): void
    {
        $request = $this->pending('The Quiet Orchard');
        $row = DownloadWanted::where('novel_request_id', $request->id)->sole();
        $this->assertTrue($row->next_search_at->lte(now()), 'searched at once while its day is unknown');
        $this->fakeLookup(['The Quiet Orchard' => [
            ['source' => 'google', 'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'release_date' => '2027-06-01'],
            ['source' => 'google', 'title' => 'The Quiet Orchard: A Novel', 'authors' => ['A. Wren'], 'release_date' => '2027-03-12'],
            // Not this book: another author, another title, a year only.
            ['source' => 'google', 'title' => 'The Quiet Orchard', 'authors' => ['Bo Lark'], 'release_date' => '2026-01-01'],
            ['source' => 'google', 'title' => 'The Quiet Orchards', 'authors' => ['Ada Wren'], 'release_date' => '2026-02-01'],
            ['source' => 'openlibrary', 'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'year' => 2020],
        ]]);

        $this->artisan('requests:release-dates')->expectsOutputToContain('out 2027-03-12')->assertSuccessful();

        $request->refresh();
        $this->assertSame('2027-03-12', $request->release_date->toDateString());
        $this->assertTrue($request->release_checked_at->equalTo(now()));
        $this->assertTrue($request->isUnreleased());
        $this->assertTrue($row->fresh()->next_search_at->equalTo($this->heldUntil('2027-03-12')), 'held until its day');
    }

    public function test_a_slipped_date_moves_the_row_and_a_past_one_searches_soon(): void
    {
        $request = $this->pending('The Quiet Orchard', ['release_date' => '2027-03-12', 'release_checked_at' => now()->subDays(8)]);
        $row = DownloadWanted::where('novel_request_id', $request->id)->sole();
        $this->assertTrue($row->next_search_at->equalTo($this->heldUntil('2027-03-12')), 'made held');

        // Slipped later.
        $this->fakeLookup(['The Quiet Orchard' => [['source' => 'google', 'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'release_date' => '2027-05-01']]]);
        $this->artisan('requests:release-dates')->expectsOutputToContain('(was 2027-03-12)')->assertSuccessful();
        $this->assertSame('2027-05-01', $request->fresh()->release_date->toDateString());
        $this->assertTrue($row->fresh()->next_search_at->equalTo($this->heldUntil('2027-05-01')));

        // Brought forward to a day that has passed: searched soon.
        $request->refresh()->forceFill(['release_checked_at' => now()->subDays(8)])->save();
        $this->fakeLookup(['The Quiet Orchard' => [['source' => 'google', 'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'release_date' => '2026-11-20']]]);
        $this->artisan('requests:release-dates')->expectsOutputToContain('out 2026-11-20 (was 2027-05-01)')->assertSuccessful();
        $this->assertSame('2026-11-20', $request->fresh()->release_date->toDateString());
        $this->assertFalse($request->fresh()->isUnreleased());
        $this->assertTrue($row->fresh()->next_search_at->lte(now()), 'due now');
    }

    public function test_nothing_found_never_clears_a_date_and_a_failed_lookup_moves_on(): void
    {
        $dated = $this->pending('Dated', ['release_date' => '2027-03-12', 'release_checked_at' => now()->subDays(8)]);
        $this->fakeLookup([]);
        $this->artisan('requests:release-dates')->expectsOutputToContain('out 2027-03-12')->assertSuccessful();
        $this->assertSame('2027-03-12', $dated->fresh()->release_date->toDateString(), 'kept');
        $this->assertTrue($dated->fresh()->release_checked_at->equalTo(now()));

        // Every lookup throws: logged, marked checked, the run goes on and succeeds.
        $one = $this->pending('One');
        $two = $this->pending('Two');
        $fake = $this->fakeLookup([], true);
        $this->artisan('requests:release-dates')->expectsOutputToContain('lookup failed')->assertSuccessful();
        $this->assertSame(['One', 'Two'], $fake->asked);
        $this->assertNotNull($one->fresh()->release_checked_at);
        $this->assertNotNull($two->fresh()->release_checked_at);
        $this->assertNull($one->fresh()->release_date);
    }

    public function test_dry_run_and_chosen_ids(): void
    {
        $one = $this->pending('The Quiet Orchard');
        $two = $this->pending('Two', ['release_checked_at' => now()->subDay()]);
        $fake = $this->fakeLookup(['The Quiet Orchard' => [['source' => 'google', 'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'release_date' => '2027-03-12']]]);

        $this->artisan('requests:release-dates', ['--dry-run' => true])->expectsOutputToContain('[dry run] #' . $one->id)->assertSuccessful();
        $this->assertNull($one->fresh()->release_date);
        $this->assertNull($one->fresh()->release_checked_at, 'nothing changes');

        // --id: those requests, checked or not.
        $fake->asked = [];
        $this->artisan('requests:release-dates', ['--id' => [$two->id]])->assertSuccessful();
        $this->assertSame(['Two'], $fake->asked);
        $this->assertTrue($two->fresh()->release_checked_at->equalTo(now()));
        $this->assertNull($one->fresh()->release_checked_at);
    }
}
