<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\WantedList;
use App\Downloads\WantedSearcher;
use App\Mail\RequestAvailable;
use App\Mail\RequestCreated;
use App\Novel;
use App\NovelRequest;
use App\NovelRequestFollower;
use App\RequestNotification;
use App\Scraping\Fetcher;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\Support\FakeFetcher;
use Tests\Support\FakeMangaA;
use Tests\Support\FakeRequestSource;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Audiobook requests (NovelRequest medium audiobook): asking for the
 * audiobook of a book result (search, shelf) or by title, the refusals, the
 * wanted list (bound to the request and to a matching library book), the
 * search and grab, and fulfilment (a grab's import, a drop-in of the same
 * title, a match to a book, the owner's approve with an audiobook), each
 * telling the readers once. Every service is faked.
 */
class AudiobookRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $owner;
    private User $reader;
    private User $kim;
    private string $ownerToken;
    private string $readerToken;
    private string $kimToken;

    /** @var list<array> Prowlarr's answer. */
    private array $prowlarr = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        config([
            'mail.default' => 'smtp',
            'novarr.audiobooks.settle_seconds' => 0,
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.nzbget.username' => 'nzb',
            'novarr.nzbget.password' => 'nzbpass',
            'novarr.downloads.auto_search' => false,
            'novarr.downloads.auto_grab' => true,
        ]);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());

        $this->owner = $this->enableSignIn();
        $this->owner->forceFill(['email' => 'owner@example.test'])->save();
        $this->reader = $this->makeReader();
        $this->reader->forceFill(['email' => 'sam@example.test'])->save();
        $this->kim = $this->makeReader('kim', 'Kim');
        $this->kim->forceFill(['email' => 'kim@example.test'])->save();
        $this->ownerToken = $this->tokenFor($this->owner);
        $this->readerToken = $this->tokenFor($this->reader);
        $this->kimToken = $this->tokenFor($this->kim);

        FakeRequestSource::$search[FakeMangaA::class] = [
            ['name' => 'Solo Leveling', 'url' => 'https://manga-a.test/solo'],
        ];

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'googleapis.com')) {
                return Http::response(['items' => [
                    ['id' => 'g1', 'volumeInfo' => [
                        'title' => 'The Quiet Orchard', 'authors' => ['Ada Wren'], 'description' => 'A quiet story.',
                        'canonicalVolumeLink' => 'https://books.google.com/books/about/The_Quiet_Orchard.html?id=g1',
                    ]],
                ]]);
            }
            if (str_contains($url, 'openlibrary.org/trending/weekly')) {
                return Http::response(['works' => [
                    ['key' => '/works/OL1W', 'title' => 'Project Hail Mary', 'author_name' => ['Andy Weir'], 'first_publish_year' => 2021],
                ]]);
            }
            if (str_contains($url, 'openlibrary.org')) {
                return Http::response(['docs' => [], 'works' => []]);
            }
            if (str_starts_with($url, 'http://prowlarr.test/api/v1/search')) {
                return Http::response($this->prowlarr);
            }
            if ($url === 'http://nzbget.test:6789/jsonrpc') {
                $body = $request->data();

                return Http::response(['version' => '1.1', 'id' => $body['id'], 'result' => $body['method'] === 'append' ? 101 : []]);
            }

            return Http::response('unexpected ' . $url, 599);
        });
    }

    protected function tearDown(): void
    {
        FakeRequestSource::reset();
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Helpers -----------------------------------------------------------------

    /** A finished search by the token's reader: the search record. */
    private function search(string $token, string $q = 'quiet orchard', string $medium = 'book'): array
    {
        $id = $this->asToken($token)->postJson('/api/v1/requests/searches', ['q' => $q, 'medium' => $medium])->assertStatus(202)->json('search.id');
        $response = $this->asToken($token)->getJson("/api/v1/requests/searches/{$id}")->assertOk();
        $this->assertTrue($response->json('audiobook_requests'));

        return $response->json('search');
    }

    private function askFromSearch(string $token, array $extra = [])
    {
        $search = $this->search($token);

        return $this->asToken($token)->postJson('/api/v1/requests', ['search_id' => $search['id'], 'key' => $search['results'][0]['key']] + $extra);
    }

    private function freeText(string $token, string $title, string $medium = 'audiobook', array $extra = [])
    {
        return $this->asToken($token)->postJson('/api/v1/requests', ['title' => $title, 'medium' => $medium] + $extra);
    }

    private function book(string $name, ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function standaloneAudiobook(string $title, ?int $novelId = null): Audiobook
    {
        return Audiobook::create(['title' => $title, 'novel_id' => $novelId, 'fingerprint' => sha1($title . uniqid()), 'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);
    }

    private function drop(string $name, array $tags): void
    {
        file_put_contents(AudiobookLibrary::inbox() . '/' . $name, FakeAudioProbe::audioFile(600000, $tags, [], false, $name));
    }

    /** The readers' feed items for a request (not the owner's "new request"): [user id, kind]. */
    private function availableItems(int $requestId): array
    {
        return RequestNotification::where('novel_request_id', $requestId)->whereNotNull('user_id')->orderBy('user_id')->get(['user_id', 'kind'])
            ->map(fn($n) => [(int) $n->user_id, $n->kind])->all();
    }

    /** Sam asks for the audiobook of The Quiet Orchard, Kim joins it ("Me too"). */
    private function askedAndJoined(): NovelRequest
    {
        $id = $this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->assertCreated()->json('request.id');
        $this->askFromSearch($this->kimToken, ['format' => 'audiobook'])->assertOk()->assertJsonPath('joined', true);

        return NovelRequest::findOrFail($id);
    }

    private function assertFulfilledOnce(NovelRequest $request, Audiobook $audiobook, ?int $novelId): void
    {
        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_AVAILABLE, $request->displayStatus());
        $this->assertSame($audiobook->id, $request->audiobook_id);
        $this->assertSame($novelId, $request->novel_id);
        $this->assertSame($this->owner->id, $request->decided_by);
        $this->assertSame([[$this->reader->id, 'request_available'], [$this->kim->id, 'request_available']], $this->availableItems($request->id),
            'one "ready to listen" each, no "approved" first');
        $this->assertSame(0, DownloadWanted::where('novel_request_id', $request->id)->count(), 'no longer wanted');
        Mail::assertSent(RequestAvailable::class, 2);
        Mail::assertSent(RequestAvailable::class, fn($m) => $m->hasTo('sam@example.test') && $m->buttonText === 'Start listening'
            && str_ends_with($m->buttonUrl, "/audiobooks/{$audiobook->id}") && str_contains($m->subjectLine(), 'ready to listen'));

        // Idempotent: saved again, nobody hears twice.
        $audiobook->fresh()->forceFill(['description' => 'Saved again.'])->save();
        app(Requests::class)->audiobookArrived($audiobook->fresh(), $request->id);
        $this->assertCount(2, $this->availableItems($request->id));
        Mail::assertSent(RequestAvailable::class, 2);
    }

    // --- Asking ------------------------------------------------------------------

    public function test_a_search_result_is_asked_for_as_an_audiobook_beside_the_book(): void
    {
        $response = $this->askFromSearch($this->readerToken, ['format' => 'audiobook', 'note' => 'for the car'])->assertCreated();
        $this->assertFalse($response->json('joined'));
        $this->assertSame('audiobook', $response->json('request.medium'));
        $this->assertSame('The Quiet Orchard', $response->json('request.title'));
        $this->assertSame('Ada Wren', $response->json('request.author'));
        $this->assertNull($response->json('request.audiobook_id'));
        $this->assertNull($response->json('request.novel_id'));
        $request = NovelRequest::findOrFail($response->json('request.id'));
        $this->assertTrue($request->isAudiobook() && $request->isWanted() && !$request->isUpload() && !$request->isWantedBook());
        $this->assertSame('A quiet story.', $request->description, "copied from the server's search record");

        // The owner hears it as an audiobook, with a link to its search.
        Mail::assertSent(RequestCreated::class, fn($m) => $m->hasTo('owner@example.test') && $m->buttonText === 'Find the audiobook'
            && str_contains($m->subjectLine(), 'asked for the audiobook of') && str_contains($m->buttonUrl, "/audiobooks/manage?request={$request->id}"));
        $this->assertSame('Sam asked for the audiobook of “The Quiet Orchard”.', RequestNotification::where('kind', 'request_new')->value('body'));

        // The default format is the book, as before: a second request.
        $book = $this->askFromSearch($this->readerToken)->assertCreated();
        $this->assertSame('book', $book->json('request.medium'));
        $this->assertNull($book->json('request.audiobook_id'), 'audiobook_id on every request object');
        $this->assertSame(['audiobook', 'book'], NovelRequest::orderBy('medium')->pluck('medium')->all());
        // Explicitly "ebook" is the book too: already asked.
        $this->askFromSearch($this->readerToken, ['format' => 'ebook'])->assertStatus(409)->assertJsonPath('code', 'already_requested');
        $this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->assertStatus(409)->assertJsonPath('code', 'already_requested');

        // Both flags on the result, per medium.
        $result = $this->search($this->readerToken)['results'][0];
        $this->assertSame(['status' => 'pending', 'by_me' => true], $result['requested']);
        $this->assertSame(['in_library' => false, 'audiobook_id' => null, 'requested' => ['status' => 'pending', 'by_me' => true]], $result['audiobook']);

        // "Me too" per medium: Kim joins the audiobook request only.
        $this->askFromSearch($this->kimToken, ['format' => 'audiobook'])->assertOk()->assertJsonPath('joined', true)->assertJsonPath('request.id', $request->id);
        $this->assertSame(1, NovelRequestFollower::where('user_id', $this->kim->id)->count());
        $kimResult = $this->search($this->kimToken)['results'][0];
        $this->assertSame(['status' => 'pending', 'by_me' => false], $kimResult['requested']);
        $this->assertTrue($kimResult['audiobook']['requested']['by_me']);

        // The list says audiobooks can be asked for.
        $this->asToken($this->readerToken)->getJson('/api/v1/requests')->assertOk()->assertJsonPath('audiobook_requests', true)
            ->assertJsonPath('requests.0.audiobook_id', null);
    }

    public function test_only_a_book_has_an_audiobook_format(): void
    {
        $manga = $this->search($this->readerToken, 'solo', 'manga');
        $this->assertArrayNotHasKey('audiobook', $manga['results'][0], 'only book results have the audiobook flags');
        $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['search_id' => $manga['id'], 'key' => $manga['results'][0]['key'], 'format' => 'audiobook'])
            ->assertStatus(422)->assertJsonPath('code', 'format_not_available');
        $this->freeText($this->readerToken, 'Solo Leveling', 'manga', ['format' => 'audiobook'])->assertStatus(422)->assertJsonPath('code', 'format_not_available');
        $this->freeText($this->readerToken, 'Solo Leveling', 'manga', ['format' => 'vinyl'])->assertStatus(422)->assertJsonValidationErrors('format');
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_a_shelf_book_is_asked_for_as_an_audiobook(): void
    {
        $browse = $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?medium=book')->assertOk();
        $this->assertTrue($browse->json('audiobook_requests'));
        $key = $browse->json('results.0.key');
        $this->assertSame(['in_library' => false, 'audiobook_id' => null, 'requested' => null], $browse->json('results.0.audiobook'));

        $response = $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['medium' => 'book', 'list' => 'popular', 'key' => $key, 'format' => 'audiobook'])->assertCreated();
        $this->assertSame('audiobook', $response->json('request.medium'));
        $this->assertSame('Project Hail Mary', $response->json('request.title'));
        $this->assertSame('Andy Weir', $response->json('request.author'));

        $this->asToken($this->readerToken)->getJson('/api/v1/requests/browse?medium=book')->assertOk()
            ->assertJsonPath('results.0.audiobook.requested.by_me', true)
            ->assertJsonPath('results.0.requested', null);
    }

    public function test_free_text_asks_for_an_audiobook_by_medium_or_format(): void
    {
        $one = $this->freeText($this->readerToken, 'Dune', 'audiobook')->assertCreated();
        $this->assertSame('audiobook', $one->json('request.medium'));
        $two = $this->freeText($this->readerToken, 'Hyperion', 'book', ['format' => 'audiobook'])->assertCreated();
        $this->assertSame('audiobook', $two->json('request.medium'));

        // Kim: the audiobook of Dune joins Sam's; the book of Dune is a new request.
        $this->freeText($this->kimToken, 'Dune', 'book', ['format' => 'audiobook'])->assertOk()->assertJsonPath('joined', true);
        $this->freeText($this->kimToken, 'Dune', 'book')->assertCreated()->assertJsonPath('request.medium', 'book');
    }

    public function test_an_audiobook_already_in_the_library_is_refused_with_its_id(): void
    {
        // A standalone audiobook of the same title.
        $orchard = $this->standaloneAudiobook('The Quiet Orchard');
        $this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->assertStatus(409)
            ->assertJsonPath('code', 'in_library')->assertJsonPath('audiobook_id', $orchard->id)->assertJsonPath('novel_id', null);
        $result = $this->search($this->readerToken)['results'][0];
        $this->assertSame(['in_library' => true, 'audiobook_id' => $orchard->id, 'requested' => null], $result['audiobook']);
        // The book itself can still be asked for.
        $this->askFromSearch($this->readerToken)->assertCreated();

        // A library book that has an audiobook (whatever the audiobook's own title).
        $book = $this->book('Mistborn');
        $tape = $this->standaloneAudiobook('TFE Unabr', $book->id);
        $this->freeText($this->readerToken, 'Mistborn')->assertStatus(409)
            ->assertJsonPath('code', 'in_library')->assertJsonPath('audiobook_id', $tape->id)->assertJsonPath('novel_id', $book->id);

        // A removed audiobook is not in the library.
        $orchard->delete();
        NovelRequest::query()->delete();
        $this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->assertCreated();
    }

    public function test_audiobook_requests_count_against_the_pending_limit(): void
    {
        config(['novarr.requests.max_pending_per_reader' => 1]);
        $this->freeText($this->readerToken, 'Dune')->assertCreated();
        $this->freeText($this->readerToken, 'Hyperion', 'book')->assertStatus(429)->assertJsonPath('code', 'pending_limit');
        $this->freeText($this->readerToken, 'Hyperion')->assertStatus(429)->assertJsonPath('code', 'pending_limit');
    }

    // --- The wanted list ---------------------------------------------------------------------

    public function test_the_wanted_row_is_bound_to_the_request_and_its_library_book(): void
    {
        $book = $this->book('Mistborn');
        $request = NovelRequest::findOrFail($this->freeText($this->readerToken, 'Mistborn')->assertCreated()->json('request.id'));

        $row = DownloadWanted::sole();
        $this->assertSame([DownloadGrab::KIND_AUDIOBOOK, $request->id, $book->id, true], [$row->kind, $row->novel_request_id, $row->novel_id, $row->monitored]);
        $this->assertSame('Mistborn', $row->title());
        $this->assertStringContainsString("/audiobooks/manage?request={$request->id}", (string) $row->pageUrl());

        // sync() keeps it, and puts back one that went missing.
        app(WantedList::class)->sync();
        $this->assertSame($row->id, DownloadWanted::sole()->id);
        $row->delete();
        app(WantedList::class)->sync();
        $this->assertSame([$request->id, $book->id], [DownloadWanted::sole()->novel_request_id, DownloadWanted::sole()->novel_id]);

        // Unmonitored: it stays (the request still waits), just not searched.
        app(WantedList::class)->unmonitor(DownloadWanted::sole());
        $this->assertFalse(DownloadWanted::sole()->monitored);
        app(WantedList::class)->sync();
        $this->assertFalse(DownloadWanted::sole()->monitored);

        // Declined: no longer wanted.
        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/decline", ['reason' => 'Not out yet.'])->assertOk();
        $this->assertSame(0, DownloadWanted::count());
        $this->assertSame('The audiobook of “Mistborn” was declined: Not out yet.', RequestNotification::where('kind', 'request_declined')->value('body'));
    }

    public function test_a_books_own_want_is_reused_and_handed_back(): void
    {
        $book = $this->book('Mistborn');
        $this->travel(-1)->minutes();
        $own = app(WantedList::class)->monitorAudiobook($book, $this->kim);
        $this->travelBack();

        $id = $this->freeText($this->readerToken, 'Mistborn')->assertCreated()->json('request.id');
        $this->assertSame($own->id, DownloadWanted::sole()->id, 'one row for the book');
        $this->assertSame($id, DownloadWanted::sole()->novel_request_id);

        // Cancelled: the row is the book's again (Kim still wants it).
        $this->asToken($this->readerToken)->deleteJson("/api/v1/requests/{$id}")->assertNoContent();
        $this->assertSame([$own->id, null, $book->id], [DownloadWanted::sole()->id, DownloadWanted::sole()->novel_request_id, DownloadWanted::sole()->novel_id]);

        // Without a book: its own row; cancelled, it goes.
        $other = $this->freeText($this->readerToken, 'Dune')->assertCreated()->json('request.id');
        $this->assertNull(DownloadWanted::where('novel_request_id', $other)->sole()->novel_id);
        $this->asToken($this->readerToken)->deleteJson("/api/v1/requests/{$other}")->assertNoContent();
        $this->assertSame(0, DownloadWanted::where('novel_request_id', $other)->count());
    }

    public function test_it_is_searched_with_its_title_and_author_and_grabbed_for_the_request(): void
    {
        $request = NovelRequest::findOrFail($this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->json('request.id'));
        $this->prowlarr = [[
            'guid' => 'guid-1', 'indexer' => 'NZBgeek', 'indexerId' => 2, 'protocol' => 'usenet',
            'title' => 'Ada Wren - The Quiet Orchard (Unabridged) [m4b]', 'size' => 300 * 1048576, 'age' => 30,
            'publishDate' => now()->subDays(30)->toIso8601String(), 'grabs' => 4,
            'downloadUrl' => 'http://prowlarr.test/1/download?apikey=secret-key&link=1', 'infoUrl' => 'https://indexer.test/details/1',
            'categories' => [['id' => 3030, 'name' => 'Audio/Audiobook']],
        ]];

        $outcome = app(WantedSearcher::class)->search(DownloadWanted::sole());

        Http::assertSent(fn(HttpRequest $r) => str_starts_with($r->url(), 'http://prowlarr.test/api/v1/search?') && $r['query'] === 'The Quiet Orchard Ada Wren');
        $this->assertSame('grabbed', $outcome['status'], $outcome['message']);
        $grab = DownloadGrab::sole();
        $this->assertSame([DownloadGrab::KIND_AUDIOBOOK, $request->id, DownloadWanted::sole()->id], [$grab->kind, $grab->novel_request_id, $grab->wanted_id]);
        $this->assertNotNull(DownloadWanted::sole()->busyGrab(), 'not searched again while it downloads');
        $this->assertSame('busy', app(WantedSearcher::class)->search(DownloadWanted::sole())['status']);
    }

    // --- Fulfilment ----------------------------------------------------------------------------

    public function test_a_grab_imported_for_the_request_fulfils_it(): void
    {
        $request = $this->askedAndJoined();
        // Its files' tags name nothing: the grab says whose it is.
        $this->drop('QO.m4b', ['title' => 'QO Unabr', 'artist' => 'Someone']);
        DownloadGrab::create([
            'kind' => 'audiobook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '101', 'title' => 'QO', 'size' => 1,
            'status' => 'completed', 'completed_at' => now(), 'completed_path' => 'QO.m4b', 'novel_request_id' => $request->id, 'progress_at' => now(),
        ]);

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $this->assertFulfilledOnce($request, Audiobook::sole(), null);
        $this->asToken($this->readerToken)->getJson("/api/v1/requests/{$request->id}")->assertOk()
            ->assertJsonPath('request.status', 'available')->assertJsonPath('request.audiobook_id', Audiobook::sole()->id)->assertJsonPath('request.novel_id', null);
        $this->assertSame('The audiobook “The Quiet Orchard” is ready to listen.', RequestNotification::where('kind', 'request_available')->value('body'));

        // The apps' feed names the audiobook to open (the request has no book); its earlier items do not.
        $items = collect($this->asToken($this->readerToken)->getJson('/api/v1/notifications')->assertOk()->json('items'));
        $ready = $items->firstWhere('kind', 'request_available');
        $this->assertSame([$request->id, null, Audiobook::sole()->id], [$ready['request_id'], $ready['novel_id'], $ready['audiobook_id']]);
        $this->assertTrue($items->every(fn($item) => array_key_exists('audiobook_id', $item)));
    }

    public function test_a_drop_in_with_the_same_title_fulfils_it(): void
    {
        $request = $this->askedAndJoined();
        $this->drop('The Quiet Orchard.m4b', ['title' => 'The Quiet Orchard (Unabridged)', 'artist' => 'Ada Wren']);

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $this->assertFulfilledOnce($request, Audiobook::sole(), null);
    }

    public function test_a_match_to_a_book_of_the_title_fulfils_it_and_fills_the_book_later(): void
    {
        $request = $this->askedAndJoined();
        $this->drop('tape.m4b', ['title' => 'Tape One', 'artist' => 'Someone']);
        app(AudiobookInbox::class)->scan();
        $audiobook = Audiobook::sole();
        $this->assertTrue($request->fresh()->isPending(), 'another title: not this request');

        $book = $this->book('The Quiet Orchard', 'Ada Wren');
        $this->assertNull(app(AudiobookMatcher::class)->match($audiobook, $book->id));

        $this->assertFulfilledOnce($request, $audiobook, $book->id);

        // Fulfilled by a standalone audiobook first, matched to its book later: the book is filled in.
        $dune = NovelRequest::findOrFail($this->freeText($this->readerToken, 'Dune')->json('request.id'));
        $tape = $this->standaloneAudiobook('Dune');
        $this->assertSame([NovelRequest::STATUS_AVAILABLE, $tape->id, null], [$dune->fresh()->displayStatus(), $dune->fresh()->audiobook_id, $dune->fresh()->novel_id]);
        $duneBook = $this->book('Dune', 'Frank Herbert');
        app(AudiobookMatcher::class)->match($tape, $duneBook->id);
        $this->assertSame($duneBook->id, $dune->fresh()->novel_id);
    }

    public function test_the_owner_approves_it_with_an_audiobook_of_the_library(): void
    {
        $request = $this->askedAndJoined();
        $other = $this->standaloneAudiobook('Orchard Days');

        // Any other approve is refused: it arrives by itself.
        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/approve", [])->assertStatus(422)
            ->assertJsonPath('code', 'audiobook_inbox')->assertJsonPath('manage_url', "/audiobooks/manage?request={$request->id}");
        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/approve", ['novel_id' => $this->book('X')->id])->assertStatus(422)
            ->assertJsonPath('code', 'audiobook_inbox');
        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/approve", ['audiobook_id' => 999999])->assertStatus(422)
            ->assertJsonPath('code', 'unknown_audiobook');

        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/approve", ['audiobook_id' => $other->id])->assertOk()
            ->assertJsonPath('request.status', 'available')->assertJsonPath('request.audiobook_id', $other->id)
            ->assertJsonPath('novel_id', null)->assertJsonPath('created', false);

        $this->assertFulfilledOnce($request, $other, null);
        // The owner's own request page link (admin view) is its search on the audiobooks page.
        $this->asToken($this->ownerToken)->getJson("/api/v1/requests/{$request->id}")->assertOk()->assertJsonPath('request.review_url', null);
    }

    public function test_the_owner_sees_where_to_find_it_and_the_markavailable_run_leaves_it_alone(): void
    {
        $request = NovelRequest::findOrFail($this->freeText($this->readerToken, 'Dune')->json('request.id'));
        $this->asToken($this->ownerToken)->getJson('/api/v1/requests?scope=all')->assertOk()
            ->assertJsonPath('requests.0.review_url', fn($url) => str_ends_with((string) $url, "/audiobooks/manage?request={$request->id}"))
            ->assertJsonPath('requests.0.wanted', true);
        $this->asSignedIn($this->owner)->get(route('audiobooks.manage', ['request' => $request->id]))->assertOk()
            ->assertSee('Asked for by readers')->assertSee('Search for the audiobook of “Dune”', false)
            ->assertSee('data-request-id="' . $request->id . '"', false);

        $this->assertSame(0, app(Requests::class)->markAvailable());
        $this->assertTrue($request->fresh()->isPending());
    }

    public function test_it_never_falls_into_a_book_upload(): void
    {
        $request = NovelRequest::findOrFail($this->freeText($this->readerToken, 'Dune')->json('request.id'));
        $this->asSignedIn($this->owner)->get(route('books.review', $request->id))->assertNotFound();
        $this->expectException(\App\Services\Requests\RequestRefused::class);
        app(\App\Books\BookUploads::class)->attach($request, '/nonexistent.epub', 'x.epub');
    }

    // --- "Ask for the audiobook" on a book's page: an audiobook request ------------------------

    public function test_a_readers_ask_on_a_book_page_is_an_audiobook_request_bound_to_that_book(): void
    {
        // Two books of the title: the ask is bound to the one asked on, not matched by title.
        $other = $this->book('Mistborn', 'Someone Else');
        $book = $this->book('Mistborn');

        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertOk()
            ->assertExactJson(['asked' => true, 'message' => 'Asked for. The audiobook shows up on this book once it is here.']);

        $request = NovelRequest::sole();
        $this->assertSame([NovelRequest::MEDIUM_AUDIOBOOK, 'Mistborn', 'Brandon Sanderson', $this->reader->id, NovelRequest::STATUS_PENDING],
            [$request->medium, $request->title, $request->author, (int) $request->user_id, $request->status]);
        $row = DownloadWanted::sole();
        $this->assertSame([$request->id, $book->id, null], [$row->novel_request_id, $row->novel_id, $row->requested_by], 'bound to that book');
        // The owner hears through the request's own "new request", not a second alert.
        Mail::assertSent(RequestCreated::class, 1);
        Mail::assertSent(RequestCreated::class, fn($m) => $m->buttonText === 'Find the audiobook' && str_contains($m->subjectLine(), 'Sam asked for the audiobook of Mistborn'));
        Mail::assertNotSent(\App\Mail\AdminAlertMail::class);
        // It is in My requests.
        $this->asToken($this->readerToken)->getJson('/api/v1/requests')->assertOk()
            ->assertJsonPath('requests.0.id', $request->id)->assertJsonPath('requests.0.medium', 'audiobook')->assertJsonPath('requests.0.mine', 'requester');

        // Kim asks on the web page: joins it ("Me too").
        $this->asSignedIn($this->kim)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()
            ->assertSessionHas('success', fn($m) => str_contains($m, 'you joined their request'));
        $this->assertSame(1, NovelRequest::count());
        $this->assertTrue($request->isFollowedBy($this->kim->id));
        // Kim on the API: joined again, said so.
        $this->asToken($this->kimToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertOk()
            ->assertJsonPath('asked', true)->assertJsonPath('message', fn($m) => str_contains($m, 'you joined their request'));
        Mail::assertSent(RequestCreated::class, 1);

        // Sam again: the usual refusal, as the 422 it always was.
        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertStatus(422)
            ->assertExactJson(['message' => 'You have already requested this (waiting for a decision).', 'code' => 'cannot_ask']);
        $this->asSignedIn($this->reader)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()->assertSessionHas('error');

        // Its audiobook arrives matched to the book: one "ready to listen" each.
        $audiobook = $this->standaloneAudiobook('Mistborn Unabridged', $book->id);
        $this->assertFulfilledOnce($request, $audiobook, $book->id);
        $this->asToken($this->readerToken)->getJson("/api/v1/requests/{$request->id}")->assertOk()
            ->assertJsonPath('request.status', 'available')->assertJsonPath('request.audiobook_id', $audiobook->id)->assertJsonPath('request.novel_id', $book->id);
        $this->assertNull(WantedList::audiobookFor($other->id), 'the other book was never wanted');
    }

    public function test_a_readers_ask_is_refused_as_before(): void
    {
        $book = $this->book('Mistborn');
        $this->standaloneAudiobook('Mistborn', $book->id);
        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertStatus(422)
            ->assertExactJson(['message' => 'This book has its audiobook already.', 'code' => 'cannot_ask']);
        $this->asSignedIn($this->reader)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()
            ->assertSessionHas('error', 'This book has its audiobook already.');

        $manga = Novel::create(['name' => 'Solo', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_MANGA, 'translator_url' => 'https://manga-a.test/solo']);
        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$manga->id}/audiobook/ask")->assertStatus(422)
            ->assertJsonPath('message', 'Only a book can have an audiobook.')->assertJsonPath('code', 'cannot_ask');
        $this->asToken($this->readerToken)->postJson('/api/v1/novels/999999/audiobook/ask')->assertNotFound();

        // The pending cap holds.
        config(['novarr.requests.max_pending_per_reader' => 1]);
        $this->freeText($this->readerToken, 'Dune')->assertCreated();
        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$this->book('Elantris')->id}/audiobook/ask")->assertStatus(422)
            ->assertJsonPath('code', 'cannot_ask')->assertJsonPath('message', fn($m) => str_contains($m, 'requests waiting already'));
        $this->assertSame(1, NovelRequest::count());
        Mail::assertNotSent(\App\Mail\AdminAlertMail::class);
    }

    public function test_the_owners_ask_stays_the_books_own_want(): void
    {
        $book = $this->book('Mistborn');
        $this->asToken($this->ownerToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertOk()->assertJsonPath('asked', true);
        $this->assertSame(0, NovelRequest::count(), 'no request');
        $row = WantedList::audiobookFor($book->id);
        $this->assertSame([null, $this->owner->id], [$row->novel_request_id, $row->requested_by]);
        Mail::assertNothingSent();
    }

    public function test_with_requests_off_a_readers_ask_is_the_books_want_as_before(): void
    {
        config(['novarr.requests.enabled' => false]);
        $book = $this->book('Mistborn');
        $this->asToken($this->readerToken)->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertOk()->assertJsonPath('asked', true);
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame($this->reader->id, WantedList::audiobookFor($book->id)->requested_by);
        Mail::assertSent(\App\Mail\AdminAlertMail::class, 1);
    }

    // --- The author must not contradict a match by title ----------------------------------

    public function test_the_same_title_by_another_author_is_not_in_the_library(): void
    {
        $other = Audiobook::create(['title' => 'The Quiet Orchard', 'author' => 'Bo Lark', 'fingerprint' => sha1('bo'), 'status' => Audiobook::STATUS_READY, 'dir' => 'b', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);

        $result = $this->search($this->readerToken)['results'][0];
        $this->assertSame(['in_library' => false, 'audiobook_id' => null, 'requested' => null], $result['audiobook'], 'Bo Lark’s is another book');
        $request = NovelRequest::findOrFail($this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->assertCreated()->json('request.id'));
        $this->assertTrue($request->fresh()->isPending(), 'not fulfilled by Bo Lark’s on creation');

        // A compatible author: in the library (both kept per title, the oldest compatible one answers).
        $mine = Audiobook::create(['title' => 'The Quiet Orchard', 'author' => 'A. Wren', 'fingerprint' => sha1('ada'), 'status' => Audiobook::STATUS_READY, 'dir' => 'a', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);
        $this->assertSame(NovelRequest::STATUS_AVAILABLE, $request->fresh()->displayStatus(), 'its own author: fulfilled');
        $this->assertSame($mine->id, $request->fresh()->audiobook_id);
        $result = $this->search($this->kimToken)['results'][0];
        $this->assertSame([true, $mine->id], [$result['audiobook']['in_library'], $result['audiobook']['audiobook_id']]);
        $index = Requests::audiobookIndex();
        $this->assertSame([[$other->id, 'Bo Lark'], [$mine->id, 'A. Wren']], array_map(fn($e) => [$e['id'], $e['author']], $index['the quiet orchard']));

        // A library book of the title by another author: its audiobook is not this one either.
        $book = $this->book('Mistborn', 'Brandon Sanderson');
        $tape = $this->standaloneAudiobook('TFE Unabr', $book->id);
        $requests = app(Requests::class);
        $this->assertNull($requests->audiobookInLibrary(['title' => 'Mistborn', 'author' => 'Someone Else', 'candidates' => []]));
        $this->assertSame($tape->id, $requests->audiobookInLibrary(['title' => 'Mistborn', 'author' => 'B. Sanderson', 'candidates' => []])?->id);
        $this->assertSame($tape->id, $requests->audiobookInLibrary(['title' => 'Mistborn', 'author' => null, 'candidates' => []])?->id, 'an unknown author: as before');
    }

    public function test_an_audiobook_of_the_title_by_another_author_fulfils_only_explicitly(): void
    {
        $request = NovelRequest::findOrFail($this->askFromSearch($this->readerToken, ['format' => 'audiobook'])->json('request.id'));

        // Same title, another author: not this request.
        $this->drop('The Quiet Orchard.m4b', ['title' => 'The Quiet Orchard', 'artist' => 'Bo Lark']);
        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);
        $lark = Audiobook::sole();
        $this->assertSame('Bo Lark', $lark->author);
        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame(0, RequestNotification::where('kind', 'request_available')->count());

        // The owner's explicit choice is taken whatever the author.
        $this->asToken($this->ownerToken)->postJson("/api/v1/requests/{$request->id}/approve", ['audiobook_id' => $lark->id])->assertOk()
            ->assertJsonPath('request.audiobook_id', $lark->id);

        // A request whose wanted row is bound to a book: that book's audiobook fulfils it, whatever its author.
        $orchard = $this->book('Orchard', 'Bo Lark');
        $bound = NovelRequest::findOrFail($this->freeText($this->kimToken, 'Orchard')->assertCreated()->json('request.id'));
        $bound->forceFill(['author' => 'Ada Wren'])->save();
        $this->assertSame($orchard->id, DownloadWanted::where('novel_request_id', $bound->id)->sole()->novel_id);
        $this->standaloneAudiobook('Orchard', $orchard->id);
        $this->assertSame(NovelRequest::STATUS_AVAILABLE, $bound->fresh()->displayStatus());
    }

    // --- The owner's mail for a new comic request -------------------------------------------

    public function test_a_comic_requests_mail_reads_for_a_comic(): void
    {
        $id = $this->freeText($this->readerToken, 'Saga', 'comic')->assertCreated()->json('request.id');

        Mail::assertSent(RequestCreated::class, function (RequestCreated $m) use ($id) {
            $html = $m->render();

            return $m->hasTo('owner@example.test')
                && !$m->wantedBook
                && $m->buttonText === 'Open the Comics inbox'
                // Manage comics with its search pointed at this request.
                && str_ends_with($m->buttonUrl, "/comics/manage?request={$id}#comicSearch")
                && $m->subjectLine() === 'Sam requested Saga'
                && str_contains($m->intro(), 'comics inbox')
                && !str_contains($html, 'ePub') && !str_contains($m->intro(), 'ePub');
        });
        $this->assertSame('Sam requested Saga (comic).', RequestNotification::where('novel_request_id', $id)->where('kind', 'request_new')->value('body'), 'the feed says requested, not uploaded');
        // A book asked for by title still asks for its ePub.
        $this->freeText($this->readerToken, 'Elantris', 'book')->assertCreated();
        Mail::assertSent(RequestCreated::class, fn(RequestCreated $m) => $m->seriesTitle === 'Elantris' && $m->wantedBook && $m->buttonText === 'Upload the ePub');
    }
}
