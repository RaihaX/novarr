<?php

namespace Tests\Feature;

use App\Audiobook;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Novel;
use App\NovelRequest;
use App\Scraping\Fetcher;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\Support\FakeRequestSource;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * A book-catalogue result whose title carries a series note ("Return of
 * the Thief (Queen's Thief Book 6)") is the library's "Return of the Thief"
 * by the same author (DuplicateSeries' series-note pass): marked in_library
 * in a search, refused 409 in_library as a request (book or audiobook), and
 * an audiobook request of it is linked to that library book. The same
 * title by another author stays requestable.
 */
class BookSeriesNoteRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const TITLE = "Return of the Thief (Queen's Thief Book 6)";

    private string $readerToken;

    /** The catalogue's author for the result. */
    private string $author = 'Megan Whalen Turner';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.nzbget.username' => 'nzb',
            'novarr.nzbget.password' => 'nzbpass',
            'novarr.downloads.auto_search' => false,
        ]);

        $this->enableSignIn();
        $this->readerToken = $this->tokenFor($this->makeReader());

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'googleapis.com')) {
                return Http::response(['items' => [
                    ['id' => 'g6', 'volumeInfo' => [
                        'title' => self::TITLE, 'authors' => [$this->author], 'description' => 'Eugenides returns.',
                        'canonicalVolumeLink' => 'https://books.google.com/books/about/Return_of_the_Thief.html?id=g6',
                    ]],
                ]]);
            }
            if (str_contains($url, 'openlibrary.org')) {
                return Http::response(['docs' => [], 'works' => []]);
            }

            return Http::response('unexpected ' . $url, 599);
        });
    }

    protected function tearDown(): void
    {
        FakeRequestSource::reset();
        parent::tearDown();
    }

    /** The library's copy: the bare title, in its series. */
    private function libraryBook(): Novel
    {
        return Novel::create([
            'name' => 'Return of the Thief', 'author' => 'Megan Whalen Turner', 'series' => "The Queen's Thief", 'series_index' => 6,
            'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1('thief'),
        ]);
    }

    /** A finished book search: the search record. */
    private function search(): array
    {
        $id = $this->asToken($this->readerToken)->postJson('/api/v1/requests/searches', ['q' => 'return of the thief', 'medium' => 'book'])
            ->assertStatus(202)->json('search.id');

        return $this->asToken($this->readerToken)->getJson("/api/v1/requests/searches/{$id}")->assertOk()->json('search');
    }

    private function ask(array $extra = [])
    {
        $search = $this->search();
        $this->assertSame(self::TITLE, $search['results'][0]['title']);

        return $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['search_id' => $search['id'], 'key' => $search['results'][0]['key']] + $extra);
    }

    public function test_the_result_is_marked_in_the_library(): void
    {
        $book = $this->libraryBook();

        $result = $this->search()['results'][0];
        $this->assertSame(self::TITLE, $result['title']);
        $this->assertTrue($result['in_library']);
        $this->assertSame($book->id, $result['novel_id']);
    }

    public function test_requesting_it_is_refused_as_in_the_library(): void
    {
        $book = $this->libraryBook();

        $this->ask()->assertStatus(409)->assertJsonPath('code', 'in_library')->assertJsonPath('novel_id', $book->id);
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame(0, DownloadWanted::count(), 'nothing is searched for');
    }

    public function test_the_same_title_by_another_author_is_still_requestable(): void
    {
        $this->libraryBook();
        $this->author = 'Stephen King';

        $result = $this->search()['results'][0];
        $this->assertFalse($result['in_library']);
        $this->assertNull($result['novel_id']);
        $response = $this->ask()->assertCreated();
        $this->assertSame(self::TITLE, $response->json('request.title'));
        $this->assertSame('book', $response->json('request.medium'));
    }

    public function test_its_audiobook_is_refused_when_the_library_book_has_one(): void
    {
        $book = $this->libraryBook();
        $tape = Audiobook::create(['title' => 'Return of the Thief', 'novel_id' => $book->id, 'fingerprint' => sha1('tape'), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);

        $this->ask(['format' => 'audiobook'])->assertStatus(409)->assertJsonPath('code', 'in_library')
            ->assertJsonPath('audiobook_id', $tape->id)->assertJsonPath('novel_id', $book->id);
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_its_audiobook_request_is_linked_to_the_library_book(): void
    {
        $book = $this->libraryBook();

        $response = $this->ask(['format' => 'audiobook'])->assertCreated();
        $this->assertSame('audiobook', $response->json('request.medium'));
        $request = NovelRequest::findOrFail($response->json('request.id'));

        $row = DownloadWanted::sole();
        $this->assertSame([DownloadGrab::KIND_AUDIOBOOK, $request->id, $book->id], [$row->kind, $row->novel_request_id, $row->novel_id]);
    }

    /** A request made before the titles were matched: its page says the library has the book, and one click closes it. */
    public function test_the_owners_page_for_such_a_request_offers_the_library_book(): void
    {
        $book = $this->libraryBook();
        $reader = User::where('id', '!=', $this->owner()->id)->firstOrFail();
        $request = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => self::TITLE,
            'normalized_title' => \App\Services\Discover::normalizeName(self::TITLE), 'author' => 'Megan Whalen Turner',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $this->assertSame(1, DownloadWanted::where('novel_request_id', $request->id)->count(), 'it is on the wanted list');

        $this->asSignedIn($this->owner())->get(route('books.review', $request->id))
            ->assertOk()
            ->assertSee('Already in the library')
            ->assertSee('Return of the Thief')
            ->assertSee('mark the request ready');

        $this->asSignedIn($this->owner())->post(route('books.review.use_existing', $request->id), ['novel_id' => $book->id])
            ->assertRedirect();

        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertSame((int) $book->id, (int) $request->novel_id);
        $this->assertNotNull($request->available_at);
        // The wanted list drops a decided request's row when it is next brought in line (before every search).
        app(\App\Downloads\WantedList::class)->sync();
        $this->assertSame(0, DownloadWanted::where('novel_request_id', $request->id)->count(), 'nothing more is searched for');
        $this->assertSame(1, Novel::count(), 'no second copy');
    }

    /** A book the library does not have: no notice. */
    public function test_the_owners_page_says_nothing_when_the_library_has_no_such_book(): void
    {
        $reader = User::where('id', '!=', $this->owner()->id)->firstOrFail();
        $request = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => self::TITLE,
            'normalized_title' => \App\Services\Discover::normalizeName(self::TITLE), 'author' => 'Megan Whalen Turner',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);

        $this->asSignedIn($this->owner())->get(route('books.review', $request->id))
            ->assertOk()
            ->assertSee('Upload the ePub')
            ->assertDontSee('Already in the library');
    }

    /** The owner's list names the library's book on such a request, and approve {novel_id} closes it as ready at once. */
    public function test_the_owners_list_names_the_library_book_and_closes_the_request_with_it(): void
    {
        $book = $this->libraryBook();
        $reader = User::where('id', '!=', $this->owner()->id)->firstOrFail();
        $have = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => self::TITLE,
            'normalized_title' => \App\Services\Discover::normalizeName(self::TITLE), 'author' => 'Megan Whalen Turner',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        // The same title by someone else, and a book the library does not have: neither names a library book.
        $other = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'Return of the Thief',
            'normalized_title' => 'return of the thief', 'author' => 'Stephen King',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $missing = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'Thick as Thieves',
            'normalized_title' => 'thick as thieves', 'author' => 'Megan Whalen Turner',
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);

        $ownerToken = $this->tokenFor($this->owner());
        $list = collect($this->asToken($ownerToken)->getJson('/api/v1/requests?scope=all&status=pending')->assertOk()->json('requests'))->keyBy('id');
        $this->assertSame($book->id, $list[$have->id]['library_novel_id']);
        $this->assertNull($list[$other->id]['library_novel_id']);
        $this->assertNull($list[$missing->id]['library_novel_id']);
        $this->assertSame(['library_novel_id', 'catalogue_links', 'author_links'], array_slice(array_keys($list[$have->id]), -3), 'added at the end: older clients ignore them');

        // The reader's own view never carries it.
        $mine = collect($this->asToken($this->readerToken)->getJson('/api/v1/requests')->assertOk()->json('requests'))->keyBy('id');
        $this->assertNull($mine[$have->id]['library_novel_id']);

        $response = $this->asToken($ownerToken)->postJson("/api/v1/requests/{$have->id}/approve", ['novel_id' => $book->id])
            ->assertOk()->assertJsonPath('novel_id', $book->id)->assertJsonPath('created', false);
        $this->assertSame('available', $response->json('request.status'), 'a book is there to read at once');
        $this->assertNull($response->json('request.library_novel_id'), 'decided: nothing left to offer');
        $have->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $have->status);
        $this->assertNotNull($have->available_at);
        $this->assertSame(1, Novel::count(), 'no second copy');
    }
}
