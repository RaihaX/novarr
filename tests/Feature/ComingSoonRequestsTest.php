<?php

namespace Tests\Feature;

use App\Books\BookLookup;
use App\DownloadWanted;
use App\Downloads\SearchBudget;
use App\Downloads\WantedList;
use App\Downloads\WantedSearcher;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Sources\ComicCatalogueSource;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * "Coming soon": a request not out yet is not searched for or grabbed by
 * itself, nor by the owner (Search now, the interactive search and its
 * Grab: 409 not_out_yet). The release day looked up once before a
 * request's first search (automatic or the owner's; never when the owner
 * dated it); comics dated by Comic Vine's store_date, or the book
 * catalogues; the owner's PUT /api/v1/requests/{id}/release-date; every
 * automatic search path held for book, audiobook and comic rows; the
 * Downloads page's Coming soon group. Every service is faked.
 */
class ComingSoonRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $owner;
    private User $reader;
    private string $ownerToken;
    private string $readerToken;

    /** Comic Vine's issues answer (results), when a test sets one. */
    private ?array $comicVineIssues = null;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([SearchWanted::class, \App\Jobs\RunNovelCommand::class, \App\Jobs\FindRequestCandidates::class]);
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00', config('app.timezone')));
        config([
            'mail.default' => 'smtp',
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
            'novarr.downloads.auto_grab' => false,
            // On here: this test is about it (TestCase turns it off elsewhere).
            'novarr.requests.release_lookup_before_search' => true,
        ]);

        $this->owner = $this->enableSignIn();
        $this->reader = $this->makeReader();
        $this->ownerToken = $this->tokenFor($this->owner);
        $this->readerToken = $this->tokenFor($this->reader);

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://comicvine.gamespot.com/api/issues/') && $this->comicVineIssues !== null) {
                return Http::response(['status_code' => 1, 'error' => 'OK', 'results' => $this->comicVineIssues]);
            }
            if (str_starts_with($url, 'http://prowlarr.test/api/v1/search')) {
                return Http::response([]);
            }

            return Http::response('unexpected ' . $url, 599);
        });
    }

    // --- Helpers -------------------------------------------------------------------

    private function pending(string $title, array $extra = []): NovelRequest
    {
        return NovelRequest::create($extra + [
            'user_id' => $this->reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title,
            'normalized_title' => \App\Services\Discover::normalizeName($title), 'author' => 'Ada Wren',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    /** A comic request made from a Comic Vine series (volume $volume), or with no catalogue candidate. */
    private function comic(string $title, ?int $volume = null, array $extra = []): NovelRequest
    {
        return $this->pending($title, $extra + [
            'medium' => Novel::MEDIUM_COMIC, 'author' => null,
            'candidates' => $volume === null ? [] : [[
                'source' => ComicCatalogueSource::KEY, 'source_name' => 'Comic Vine', 'url' => "https://comicvine.gamespot.com/x/4050-{$volume}/",
                'title' => $title, 'cover_url' => null, 'chapters' => null, 'status' => '2027',
            ]],
        ]);
    }

    /** The catalogues answer by title (BookLookup::candidates()'s shape), recording what was asked; $throw: they fail. */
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

    private function dated(string $title, string $date, array $authors = ['Ada Wren']): array
    {
        return [$title => [['source' => 'google', 'title' => $title, 'authors' => $authors, 'release_date' => $date]]];
    }

    private function rowOf(NovelRequest $request): DownloadWanted
    {
        return DownloadWanted::where('novel_request_id', $request->id)->sole();
    }

    private function day(string $day): Carbon
    {
        return Carbon::parse($day, config('app.timezone'))->startOfDay();
    }

    private function prowlarrAsked(): bool
    {
        return Http::recorded(fn(HttpRequest $r) => str_contains($r->url(), 'prowlarr.test'))->isNotEmpty();
    }

    // --- The lookup before the first automatic search ---------------------------------

    public function test_a_request_without_a_date_is_looked_up_before_its_first_search_and_held(): void
    {
        $fake = $this->fakeLookup($this->dated('The Quiet Orchard', '2027-03-12'));
        $request = $this->pending('The Quiet Orchard');
        $row = $this->rowOf($request);
        Bus::assertDispatched(SearchWanted::class, 1); // no date yet: searched at once (the job)

        $outcome = app(WantedSearcher::class)->search($row, true);

        $this->assertSame(['unreleased', 'Not out yet: searched from 12 Mar 2027.'], [$outcome['status'], $outcome['message']]);
        $this->assertSame(['The Quiet Orchard'], $fake->asked);
        $request->refresh();
        $this->assertSame('2027-03-12', $request->release_date->toDateString());
        $this->assertTrue($request->release_checked_at->equalTo(now()));
        $this->assertTrue($request->isUnreleased());
        $row->refresh();
        $this->assertTrue($row->next_search_at->equalTo($this->day('2027-03-12')));
        $this->assertSame(0, $row->searches);
        $this->assertSame(0, SearchBudget::used());
        $this->assertFalse($this->prowlarrAsked());

        // Looked up once: a later automatic search does not ask again.
        $row->forceFill(['next_search_at' => now()->subMinute()])->save();
        app(WantedSearcher::class)->search($row, true);
        $this->assertSame(['The Quiet Orchard'], $fake->asked);
    }

    public function test_nothing_found_or_a_failed_lookup_searches_as_before(): void
    {
        // Nothing found: checked, searched.
        $fake = $this->fakeLookup([]);
        $none = $this->pending('Nothing Known');
        $outcome = app(WantedSearcher::class)->search($this->rowOf($none), true);
        $this->assertSame('nothing', $outcome['status']);
        $this->assertSame(['Nothing Known'], $fake->asked);
        $this->assertNull($none->fresh()->release_date);
        $this->assertNotNull($none->fresh()->release_checked_at);
        $this->assertSame(1, $this->rowOf($none)->searches);

        // The catalogue fails: logged, marked checked, searched.
        Log::spy();
        $this->fakeLookup([], true);
        $down = $this->pending('Catalogue Down');
        $outcome = app(WantedSearcher::class)->search($this->rowOf($down), true);
        $this->assertSame('nothing', $outcome['status']);
        $this->assertNotNull($down->fresh()->release_checked_at);
        $this->assertSame(1, $this->rowOf($down)->searches);
        Log::shouldHaveReceived('warning')->withArgs(fn($m) => str_contains($m, "Request {$down->id}: its release date could not be looked up"))->once();
    }

    public function test_the_owners_first_search_looks_up_too_but_not_an_owner_dated_or_checked_request(): void
    {
        $fake = $this->fakeLookup($this->dated('The Quiet Orchard', '2027-03-12'));

        // The owner's first "Search now": looked up once, then held (nothing searched).
        $manual = $this->pending('The Quiet Orchard');
        $this->asSignedIn($this->owner)->post(route('downloads.wanted.search', $this->rowOf($manual)->id))->assertRedirect()
            ->assertSessionHas('info', '“The Quiet Orchard” isn\'t out yet: it is searched from 12 Mar 2027. If that day is wrong, change it with Release date on the Requests page.');
        $this->assertSame(['The Quiet Orchard'], $fake->asked);
        $this->assertNotNull($manual->fresh()->release_checked_at);
        $this->assertSame(0, $this->rowOf($manual)->searches);
        $this->assertFalse($this->prowlarrAsked());
        $manual->delete();
        $fake->asked = [];

        // The owner said it is out (no date, by the owner): never looked up.
        $out = $this->pending('The Quiet Orchard', ['release_date_by_owner' => true]);
        $this->assertSame('nothing', app(WantedSearcher::class)->search($this->rowOf($out), true)['status']);
        $this->assertSame([], $fake->asked);
        $out->delete();

        // Checked before (the daily command found nothing): not again.
        $checked = $this->pending('The Quiet Orchard', ['release_checked_at' => now()->subDay()]);
        $this->assertSame('nothing', app(WantedSearcher::class)->search($this->rowOf($checked), true)['status']);
        $this->assertSame([], $fake->asked);
        $checked->delete();

        // Switched off: no lookup.
        config(['novarr.requests.release_lookup_before_search' => false]);
        $off = $this->pending('The Quiet Orchard');
        $this->assertSame('nothing', app(WantedSearcher::class)->search($this->rowOf($off), true)['status']);
        $this->assertSame([], $fake->asked);
    }

    public function test_the_scheduled_search_and_the_job_look_up_and_hold_books_audiobooks_and_comics(): void
    {
        $this->fakeLookup($this->dated('The Quiet Orchard', '2027-03-12') + $this->dated('Night Harbour', '2027-04-01', []));
        $book = $this->pending('The Quiet Orchard');
        $audiobook = $this->pending('The Quiet Orchard', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK]);
        $comic = $this->comic('Night Harbour');

        $this->artisan('downloads:search-wanted')->expectsOutputToContain('Searched 0.')->assertSuccessful();

        $this->assertFalse($this->prowlarrAsked());
        foreach ([[$book, '2027-03-12'], [$audiobook, '2027-03-12'], [$comic, '2027-04-01']] as [$request, $day]) {
            $this->assertTrue($request->fresh()->isUnreleased(), $request->medium);
            $this->assertTrue($this->rowOf($request)->next_search_at->equalTo($this->day($day)), $request->medium);
        }

        // The queued job (a failed grab, a monitored-again row) holds them too.
        foreach ([$book, $audiobook, $comic] as $request) {
            (new SearchWanted((int) $this->rowOf($request)->id))->handle(app(WantedSearcher::class));
        }
        $this->assertFalse($this->prowlarrAsked());
        $this->assertSame(0, SearchBudget::used());
    }

    // --- Comics -----------------------------------------------------------------------

    public function test_a_comic_is_dated_by_its_comic_vine_series_first_issue_on_sale_day(): void
    {
        config(['novarr.comics.comicvine.api_key' => 'test-key']);
        $fake = $this->fakeLookup($this->dated('Night Harbour', '2026-01-01', []));
        $this->comicVineIssues = [
            ['issue_number' => '0', 'store_date' => null],
            ['issue_number' => '1', 'store_date' => '2027-05-05', 'cover_date' => '2027-07-01'],
            ['issue_number' => '2', 'store_date' => '2027-06-02'],
        ];
        $comic = $this->comic('Night Harbour', 4321);

        $this->artisan('requests:release-dates')->expectsOutputToContain('out 2027-05-05')->assertSuccessful();

        $this->assertSame('2027-05-05', $comic->fresh()->release_date->toDateString());
        $this->assertTrue($comic->fresh()->isUnreleased());
        $this->assertSame([], $fake->asked, 'Comic Vine answered: the book catalogues are not asked');
        Http::assertSent(function (HttpRequest $r) {
            if (!str_starts_with($r->url(), 'https://comicvine.gamespot.com/api/issues/')) {
                return false;
            }
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

            return $q['filter'] === 'volume:4321' && $q['sort'] === 'store_date:asc' && str_contains($q['field_list'], 'store_date')
                && $q['api_key'] === 'test-key';
        });
        $this->assertTrue($this->rowOf($comic)->next_search_at->equalTo($this->day('2027-05-05')), 'its wanted row held');
    }

    public function test_a_running_comic_series_is_not_dated_by_a_later_issue(): void
    {
        // Comic Vine has no on-sale day for the older issues (they sort first); only a coming issue has one.
        config(['novarr.comics.comicvine.api_key' => 'test-key']);
        $this->fakeLookup([]);
        $this->comicVineIssues = [
            ['issue_number' => '1', 'store_date' => null, 'cover_date' => '2019-03-01'],
            ['issue_number' => '2', 'store_date' => null, 'cover_date' => null],
            ['issue_number' => '40', 'store_date' => '2027-05-05', 'cover_date' => '2027-07-01'],
        ];
        $comic = $this->comic('Old Harbour', 777);

        $this->artisan('requests:release-dates', ['--id' => [$comic->id]])->assertSuccessful();

        $this->assertNull($comic->fresh()->release_date, 'the series is out: a later issue\'s day is not its release day');
        $this->assertFalse($comic->fresh()->isUnreleased());
        $this->assertNotNull($comic->fresh()->release_checked_at);
    }

    public function test_a_cover_date_still_ahead_does_not_stop_the_on_sale_day(): void
    {
        config(['novarr.comics.comicvine.api_key' => 'test-key']);
        $this->fakeLookup([]);
        $this->comicVineIssues = [
            ['issue_number' => '3', 'store_date' => null, 'cover_date' => '2027-09-01'],
            ['issue_number' => '1', 'store_date' => '2027-05-05', 'cover_date' => '2027-07-01'],
        ];
        $comic = $this->comic('New Harbour', 778);

        $this->artisan('requests:release-dates', ['--id' => [$comic->id]])->assertSuccessful();

        $this->assertSame('2027-05-05', $comic->fresh()->release_date->toDateString());
    }

    public function test_a_comic_falls_back_to_the_book_catalogues(): void
    {
        $fake = $this->fakeLookup($this->dated('Night Harbour', '2027-04-01', []) + $this->dated('Grey Tide', '2027-02-02', []));

        // No Comic Vine key: the book catalogues.
        $keyless = $this->comic('Night Harbour', 4321);
        // A key, but Comic Vine has no store date for the series.
        config(['novarr.comics.comicvine.api_key' => 'test-key']);
        $this->comicVineIssues = [['issue_number' => '1', 'store_date' => null, 'cover_date' => '2027-01-01']];
        $undated = $this->comic('Grey Tide', 99);
        // Free text (no series at all).
        $plain = $this->comic('Night Harbour Free', null);

        config(['novarr.comics.comicvine.api_key' => '']);
        $this->artisan('requests:release-dates', ['--id' => [$keyless->id]])->assertSuccessful();
        config(['novarr.comics.comicvine.api_key' => 'test-key']);
        $this->artisan('requests:release-dates', ['--id' => [$undated->id, $plain->id]])->assertSuccessful();

        $this->assertSame('2027-04-01', $keyless->fresh()->release_date->toDateString());
        $this->assertSame('2027-02-02', $undated->fresh()->release_date->toDateString(), 'never the cover date');
        $this->assertNull($plain->fresh()->release_date, 'another title');
        $this->assertNotNull($plain->fresh()->release_checked_at);
        $this->assertSame(['Night Harbour', 'Grey Tide', 'Night Harbour Free'], $fake->asked);
    }

    public function test_novels_and_manga_are_never_looked_up(): void
    {
        $fake = $this->fakeLookup([]);
        $manga = $this->pending('Solo Run', ['medium' => Novel::MEDIUM_MANGA]);
        $novel = $this->pending('Long Road', ['medium' => Novel::MEDIUM_NOVEL]);

        $this->artisan('requests:release-dates')->assertSuccessful();
        $this->artisan('requests:release-dates', ['--id' => [$manga->id, $novel->id]])->assertSuccessful();

        $this->assertSame([], $fake->asked);
        $this->assertNull($manga->fresh()->release_checked_at);
    }

    // --- The owner's date ---------------------------------------------------------------

    public function test_the_owner_sets_a_date_says_it_is_out_and_hands_it_back(): void
    {
        $request = $this->pending('The Quiet Orchard');
        $row = $this->rowOf($request);
        Bus::assertDispatched(SearchWanted::class, 1);
        $url = "/api/v1/requests/{$request->id}/release-date";

        // A day ahead: held until then.
        $json = $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '2027-03-12'])->assertOk()->json('request');
        $this->assertSame(['2027-03-12', true, true], [$json['release_date'], $json['unreleased'], $json['release_date_by_owner']]);
        // Added after everything the apps knew, with only library_novel_id, catalogue_links and author_links (later) behind it.
        $this->assertSame(['release_date_by_owner', 'library_novel_id', 'catalogue_links', 'author_links'], array_slice(array_keys($json), -4));
        $this->assertTrue($row->fresh()->next_search_at->equalTo($this->day('2027-03-12')));

        // "It's out": cleared, searched soon (the job queued), never held.
        $json = $this->asToken($this->ownerToken)->putJson($url, ['release_date' => null])->assertOk()->json('request');
        $this->assertSame([null, false, true], [$json['release_date'], $json['unreleased'], $json['release_date_by_owner']]);
        $this->assertTrue($row->fresh()->next_search_at->lte(now()));
        Bus::assertDispatched(SearchWanted::class, 2);

        // Back to the catalogues: a date the owner set is kept, the next lookup decides.
        $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '2027-06-01'])->assertOk();
        $request->forceFill(['release_checked_at' => now()])->saveQuietly();
        $json = $this->asToken($this->ownerToken)->putJson($url, ['automatic' => true])->assertOk()->json('request');
        $this->assertSame(['2027-06-01', true, false], [$json['release_date'], $json['unreleased'], $json['release_date_by_owner']]);
        $this->assertNull($request->fresh()->release_checked_at);
        $this->fakeLookup($this->dated('The Quiet Orchard', '2027-04-20'));
        $this->artisan('requests:release-dates')->expectsOutputToContain('out 2027-04-20 (was 2027-06-01)')->assertSuccessful();
        $this->assertTrue($row->fresh()->next_search_at->equalTo($this->day('2027-04-20')));

        // A day already past: not held, searched soon.
        $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '2026-11-01'])->assertOk()
            ->assertJsonPath('request.unreleased', false);
        $this->assertTrue($row->fresh()->next_search_at->lte(now()));
    }

    public function test_the_daily_command_leaves_an_owner_dated_request_alone(): void
    {
        $fake = $this->fakeLookup($this->dated('Dated', '2027-09-09') + $this->dated('Out', '2027-09-09'));
        $dated = $this->pending('Dated');
        $out = $this->pending('Out');
        $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$dated->id}/release-date", ['release_date' => '2027-03-12'])->assertOk();
        $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$out->id}/release-date", ['release_date' => null])->assertOk();
        $dated->forceFill(['release_checked_at' => now()->subDays(30)])->saveQuietly();

        $this->artisan('requests:release-dates')->assertSuccessful();
        $this->artisan('requests:release-dates', ['--id' => [$dated->id, $out->id]])->assertSuccessful();

        $this->assertSame([], $fake->asked);
        $this->assertSame('2027-03-12', $dated->fresh()->release_date->toDateString());
        $this->assertNull($out->fresh()->release_date);
    }

    public function test_the_release_date_endpoint_is_the_admins_for_pending_requests_only(): void
    {
        $request = $this->pending('The Quiet Orchard');
        $url = "/api/v1/requests/{$request->id}/release-date";

        // A reader: refused as approve / decline are.
        $approve = $this->asToken($this->readerToken)->postJson("/api/v1/requests/{$request->id}/decline", []);
        $this->asToken($this->readerToken)->putJson($url, ['release_date' => '2027-03-12'])->assertStatus($approve->status());
        $this->assertContains($approve->status(), [403, 404]);
        $this->assertNull($request->fresh()->release_date);

        // Bad bodies.
        $this->asToken($this->ownerToken)->putJson($url, [])->assertStatus(422);
        $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '12/03/2027'])->assertStatus(422);
        $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '2027-02-30'])->assertStatus(422);
        $this->asToken($this->ownerToken)->putJson('/api/v1/requests/999999/release-date', ['release_date' => null])->assertNotFound();

        // The Requests page (the web session) has its dialog and may send it.
        $this->asSignedIn($this->owner)->get(route('requests.index'))->assertOk()->assertSee('reqReleaseDialog')->assertSee('Use the catalogue’s date', false);
        $this->asSignedIn($this->owner)->putJson($url, ['release_date' => '2027-03-12'])->assertOk()->assertJsonPath('request.unreleased', true);
        $this->asSignedIn($this->owner)->putJson($url, ['release_date' => null])->assertOk();

        // Decided: refused as the other admin actions refuse it.
        $request->forceFill(['status' => NovelRequest::STATUS_DECLINED])->save();
        $this->asToken($this->ownerToken)->putJson($url, ['release_date' => '2027-03-12'])->assertStatus(409)->assertJsonPath('code', 'not_pending');
        $this->asToken($this->ownerToken)->putJson($url, ['automatic' => true])->assertStatus(409)->assertJsonPath('code', 'not_pending');
        $this->assertNull($request->fresh()->release_date);
    }

    public function test_a_manga_or_novel_request_with_a_date_ahead_is_coming_soon(): void
    {
        $manga = $this->pending('Solo Run', ['medium' => Novel::MEDIUM_MANGA]);
        $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$manga->id}/release-date", ['release_date' => '2027-01-20'])->assertOk()
            ->assertJsonPath('request.unreleased', true)->assertJsonPath('request.release_date_by_owner', true);
        $this->assertTrue($manga->fresh()->isUnreleased());
        $this->assertSame(0, DownloadWanted::count(), 'a manga has no wanted row');
        // The reader sees it too.
        $this->asToken($this->readerToken)->getJson('/api/v1/requests')->assertOk()
            ->assertJsonPath('requests.0.unreleased', true)->assertJsonPath('requests.0.release_date', '2027-01-20');

        $this->travelTo(Carbon::parse('2027-01-20 00:30:00', config('app.timezone')));
        $this->assertFalse($manga->fresh()->isUnreleased(), 'out on its day');
    }

    // --- Wanted rows that join a request -----------------------------------------------

    public function test_a_books_own_audiobook_row_taken_by_an_unreleased_request_in_sync_is_held(): void
    {
        $book = Novel::create([
            'name' => 'The Quiet Orchard', 'author' => 'Ada Wren', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1('The Quiet Orchard'),
        ]);
        $own = app(WantedList::class)->monitorAudiobook($book);
        $this->assertTrue($own->fresh()->next_search_at->lte(now()));
        // Made while searching was not set up: the list's sync() takes the book's row for it.
        config(['novarr.prowlarr.url' => null]);
        $request = $this->pending('The Quiet Orchard', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'release_date' => '2027-03-12']);
        $this->assertNull($own->fresh()->novel_request_id);
        config(['novarr.prowlarr.url' => 'http://prowlarr.test']);
        app(WantedList::class)->sync();
        $row = $own->fresh();
        $this->assertSame((int) $request->id, (int) $row->novel_request_id, 'the book\'s row is reused');
        $this->assertTrue($row->next_search_at->equalTo($this->day('2027-03-12')), 'held from the start');
    }

    // --- The owner's searches ------------------------------------------------------------

    private function notOutYet(string $title): string
    {
        return "“{$title}” isn't out yet: it is searched from 12 Mar 2027. If that day is wrong, change it with Release date on the Requests page.";
    }

    public function test_the_owners_search_now_holds_book_audiobook_and_comic_rows_until_it_is_out(): void
    {
        $book = $this->pending('Ember Tide', ['release_date' => '2027-03-12']);
        $audiobook = $this->pending('Ember Tide', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'release_date' => '2027-03-12']);
        $comic = $this->comic('Ember Harbour', null, ['release_date' => '2027-03-12']);
        // Results found before it was dated: nothing to choose while it is held.
        $this->rowOf($book)->forceFill(['needs_choice' => true, 'results_count' => 3])->save();

        foreach ([$book, $audiobook, $comic] as $request) {
            $row = $this->rowOf($request);
            $this->asSignedIn($this->owner)->post(route('downloads.wanted.search', $row->id))->assertRedirect()
                ->assertSessionHas('info', $this->notOutYet($request->title))
                ->assertSessionMissing('error')->assertSessionMissing('success');
            $row->refresh();
            $this->assertSame([0, null, false], [$row->searches, $row->last_searched_at, (bool) $row->needs_choice], $request->medium);
            $this->assertTrue($row->next_search_at->equalTo($this->day('2027-03-12')), $request->medium);
        }
        $this->assertFalse($this->prowlarrAsked());
        $this->assertSame(0, SearchBudget::used(), 'no search spent');

        // "It's out" (Release date): the owner's search searches again.
        foreach ([$book, $audiobook, $comic] as $request) {
            $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$request->id}/release-date", ['release_date' => null])->assertOk();
            $this->asSignedIn($this->owner)->post(route('downloads.wanted.search', $this->rowOf($request)->id))->assertRedirect()
                ->assertSessionHas('success')->assertSessionMissing('info');
            $this->assertSame(1, $this->rowOf($request)->searches, $request->medium);
        }
        $this->assertTrue($this->prowlarrAsked());
        $this->assertSame(3, SearchBudget::used());
    }

    public function test_the_interactive_search_and_grab_are_refused_for_a_target_not_out_yet(): void
    {
        $book = $this->pending('Ember Tide', ['release_date' => '2027-03-12']);
        $this->asSignedIn($this->owner);

        // The wanted book's search (its request).
        $this->postJson('/downloads/search', ['kind' => 'ebook', 'request_id' => $book->id])->assertStatus(409)
            ->assertExactJson(['message' => $this->notOutYet('Ember Tide'), 'code' => 'not_out_yet', 'request_id' => (int) $book->id, 'release_date' => '2027-03-12']);

        // A book's "Find the audiobook" (novel_id) when a reader's audiobook request not out yet is bound to it,
        // and the audiobook request's own search (Manage audiobooks).
        $library = Novel::create([
            'name' => 'Ember Tide', 'author' => 'Ada Wren', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1('Ember Tide'),
        ]);
        $audio = $this->pending('Ember Tide', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'release_date' => '2027-03-12']);
        $row = WantedList::audiobookFor((int) $library->id) ?? app(WantedList::class)->monitorAudiobook($library);
        $row->forceFill(['novel_request_id' => $audio->id])->save();
        $this->postJson('/downloads/search', ['kind' => 'audiobook', 'novel_id' => $library->id])->assertStatus(409)
            ->assertJsonPath('code', 'not_out_yet')->assertJsonPath('request_id', (int) $audio->id);
        $this->postJson('/downloads/search', ['kind' => 'audiobook', 'request_id' => $audio->id, 'novel_id' => $library->id])->assertStatus(409)
            ->assertJsonPath('code', 'not_out_yet');
        $this->assertFalse($this->prowlarrAsked());
        $this->assertSame(0, SearchBudget::used());

        // A Grab from a search made before the request was dated.
        $searchId = (string) \Illuminate\Support\Str::uuid();
        Cache::put('downloads.search.' . $searchId, [
            'id' => $searchId, 'kind' => 'ebook', 'query' => 'Ember Tide Ada Wren', 'request_id' => $book->id, 'novel_id' => null,
            'results' => [['guid' => 'g1', 'title' => 'Ember Tide - Ada Wren (epub)', 'protocol' => 'usenet', 'download_url' => 'http://indexer.test/1.nzb']],
        ], 3600);
        $this->postJson('/downloads/grab', ['search_id' => $searchId, 'guid' => 'g1'])->assertStatus(409)
            ->assertJsonPath('code', 'not_out_yet')->assertJsonPath('message', $this->notOutYet('Ember Tide'));
        $this->assertSame(0, \App\DownloadGrab::count());

        // Once it is out, neither is refused for its day (no download client here: the grab's own 422).
        $this->asToken($this->ownerToken)->putJson("/api/v1/requests/{$book->id}/release-date", ['release_date' => null])->assertOk();
        $this->asSignedIn($this->owner);
        $this->postJson('/downloads/grab', ['search_id' => $searchId, 'guid' => 'g1'])->assertStatus(422)->assertJsonMissingPath('code');
        $this->postJson('/downloads/search', ['kind' => 'ebook', 'request_id' => $book->id])->assertOk();
        // A free-text search is never refused (it is for no request).
        $this->postJson('/downloads/search', ['kind' => 'audiobook', 'q' => 'Ember Tide'])->assertOk();
        $this->assertTrue($this->prowlarrAsked());
    }

    public function test_the_interactive_search_looks_up_a_never_checked_request_first(): void
    {
        $fake = $this->fakeLookup($this->dated('The Quiet Orchard', '2027-03-12'));
        $request = $this->pending('The Quiet Orchard');

        $this->asSignedIn($this->owner)->postJson('/downloads/search', ['kind' => 'ebook', 'request_id' => $request->id])->assertStatus(409)
            ->assertJsonPath('code', 'not_out_yet')->assertJsonPath('release_date', '2027-03-12');
        $this->assertSame(['The Quiet Orchard'], $fake->asked);
        $this->assertTrue($request->fresh()->isUnreleased());
        $this->assertFalse($this->prowlarrAsked());
    }

    public function test_the_owners_pages_offer_no_search_for_a_title_not_out_yet_but_still_the_upload(): void
    {
        $book = $this->pending('Ember Tide', ['release_date' => '2027-03-12']);
        $audio = $this->pending('Ember Tide', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'release_date' => '2027-03-12']);
        $out = $this->pending('Out Already', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK]);

        // The wanted book's page: the upload, not the search.
        $this->asSignedIn($this->owner)->get(route('books.review', $book->id))->assertOk()
            ->assertSee('Upload and match')->assertSee('wantedNotOutYet')->assertDontSee('data-download-finder', false)
            ->assertSee($this->notOutYet('Ember Tide'));

        // Manage audiobooks: no "Choose" for it, and its ?request= search is a note.
        $this->get(route('audiobooks.manage'))->assertOk()
            ->assertDontSee(route('audiobooks.manage', ['request' => $audio->id]), false)
            ->assertSee(route('audiobooks.manage', ['request' => $out->id]), false)
            ->assertSee('not out yet: out 12 Mar 2027');
        $this->get(route('audiobooks.manage', ['request' => $audio->id]))->assertOk()
            ->assertSee('audiobookNotOutYet')->assertDontSee('audiobookManageFinder');

        // A book's "Find the audiobook" when the reader's request bound to it is not out yet:
        // a note, not the search (the switch stays).
        $library = Novel::create([
            'name' => 'Ember Tide', 'author' => 'Ada Wren', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1('Ember Tide'),
        ]);
        $this->get(route('novels.show', $library->id))->assertOk()->assertSee('audiobookFinder')->assertDontSee('audiobookNotOutYet');
        $row = WantedList::audiobookFor((int) $library->id) ?? app(WantedList::class)->monitorAudiobook($library);
        DownloadWanted::where('novel_request_id', $audio->id)->delete(); // its own row (made before the book was in the library)
        $row->forceFill(['novel_request_id' => $audio->id])->save();
        $this->get(route('novels.show', $library->id))->assertOk()
            ->assertSee('audiobookNotOutYet')->assertDontSee('id="audiobookFinder"', false)->assertSee('audiobookMonitorBtn');
    }

    // --- The Downloads page -------------------------------------------------------------

    public function test_the_downloads_page_lists_held_rows_under_coming_soon_soonest_first(): void
    {
        $now = $this->pending('Wanted Now');
        $later = $this->pending('Later Book', ['release_date' => '2027-06-01']);
        $this->pending('Sooner Comic', ['medium' => Novel::MEDIUM_COMIC, 'release_date' => '2027-02-01']);

        $page = $this->asSignedIn($this->owner)->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()
            ->assertSeeInOrder(['Wanted Now', 'Coming soon', 'Sooner Comic', 'Held until 1 Feb 2027 (not out yet)', 'Later Book', 'Held until 1 Jun 2027 (not out yet)'])
            ->assertDontSee('Search now still searches it')
            ->assertSee('nothing is searched for or grabbed before each one');
        // Search now / Choose for the current row only; Unmonitor for every row.
        $page->assertSee(route('downloads.wanted.search', $this->rowOf($now)->id), false)
            ->assertDontSee(route('downloads.wanted.search', $this->rowOf($later)->id), false)
            ->assertSee(route('downloads.wanted.unmonitor', $this->rowOf($later)->id), false);
        $soon = substr($page->getContent(), strpos($page->getContent(), 'id="wantedSoonList"'));
        $this->assertStringNotContainsString('Search now', $soon);
        $this->assertStringNotContainsString('>Choose<', $soon);
        $this->assertSame(2, substr_count($soon, '>Unmonitor<'));

        // Nothing held: no group.
        NovelRequest::where('title', '!=', 'Wanted Now')->get()->each->delete();
        DownloadWanted::whereNotIn('novel_request_id', NovelRequest::pluck('id'))->delete();
        $this->asSignedIn($this->owner)->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->assertDontSee('wantedSoonList');
    }
}
