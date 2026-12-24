<?php

namespace Tests\Feature;

use App\Books\SeriesCatalogue;
use App\BookSeriesInfo;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Jobs\RunNovelCommand;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\NovelRequestFollower;
use App\RequestNotification;
use App\Services\Discover;
use App\Services\DuplicateSeries;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The owner's "Add" on a book series' page (POST /series/want,
 * Requests::addWanted()): a missing book goes straight on the wanted list
 * as the owner's own pending request; a reader keeps the Request link.
 * Downloads are set up and searching is automatic unless a test says
 * otherwise. Sign-in is off (every call is the owner) unless a test turns
 * it on.
 */
class SeriesOwnerAddTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const COVER = 'https://covers.example.test/defiant.jpg';

    private Novel $skyward;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([SearchWanted::class, RunNovelCommand::class]);
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
        ]);

        // The library has book 1; the catalogue also lists 2 (with its own author and a cover) and 3 (neither).
        $this->skyward = Novel::create([
            'name' => 'Skyward', 'author' => 'Brandon Sanderson', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/' . sha1('skyward'), 'series' => 'Skyward', 'series_index' => 1, 'series_source' => 'calibre',
        ]);
        SeriesCatalogue::sync();
        $entry = fn(int $n, string $title, array $authors = [], ?string $cover = null) => [
            'position' => $n, 'title' => $title, 'authors' => $authors, 'year' => null, 'cover_url' => $cover,
        ];
        BookSeriesInfo::findByName('Skyward')->forceFill([
            'author' => 'Brandon Sanderson',
            'entries' => [
                $entry(1, 'Skyward', ['Brandon Sanderson']),
                $entry(2, 'Defiant', ['Janci Patterson'], self::COVER),
                $entry(3, 'Evershore'),
            ],
            'checked_at' => now(),
        ])->save();
    }

    // --- Helpers -----------------------------------------------------------------

    private function page(): string
    {
        return $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
    }

    /** The page's row of the missing book $title. */
    private function row(string $html, string $title): string
    {
        preg_match_all('~<li class="series-entry is-missing".*?</li>~s', $html, $rows);
        $found = array_values(array_filter($rows[0], fn(string $row) => preg_match('~<h3 class="series-entry-title">(?:(?!</h3>).)*' . preg_quote($title, '~') . '\s*</h3>~s', $row) === 1));
        $this->assertCount(1, $found, "one missing row for {$title}");

        return $found[0];
    }

    private function searchUrl(string $q): string
    {
        return e(route('requests.index', ['medium' => 'book', 'q' => $q]));
    }

    /** The row's link as a reader sees it. */
    private function requestLink(string $q, string $title): string
    {
        return '<a href="' . $this->searchUrl($q) . '" class="btn btn-secondary btn-sm series-request" data-request>Request<span class="visually-hidden">: ' . $title . '</span></a>';
    }

    private function openRequest(User $user, string $title, array $attrs = []): NovelRequest
    {
        return NovelRequest::create($attrs + [
            'user_id' => $user->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'normalized_title' => Discover::normalizeName($title),
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    // --- The page ------------------------------------------------------------------

    public function test_the_owner_sees_add_and_search_on_a_missing_book(): void
    {
        $html = $this->page();
        $row = $this->row($html, 'Defiant');
        $this->assertStringContainsString('<form method="POST" action="' . route('series.want') . '" class="series-want" data-want>', $row);
        $this->assertStringContainsString('<input type="hidden" name="title" value="Defiant">', $row);
        $this->assertStringContainsString('<input type="hidden" name="author" value="Janci Patterson">', $row);
        $this->assertStringContainsString('<input type="hidden" name="cover_url" value="' . self::COVER . '">', $row);
        $this->assertStringContainsString('name="_token"', $row);
        $this->assertStringContainsString('data-want-add>Add<span class="visually-hidden">: Defiant to the wanted list</span></button>', $row);
        $this->assertStringContainsString('<a href="' . $this->searchUrl('Defiant Janci Patterson') . '" class="btn btn-secondary btn-sm series-request" data-request>Search<span class="visually-hidden">: Defiant</span></a>', $row);
        $this->assertStringNotContainsString('>Request<', $row);

        // No author or cover of its own: the series' author, no cover.
        $row = $this->row($html, 'Evershore');
        $this->assertStringContainsString('<input type="hidden" name="author" value="Brandon Sanderson">', $row);
        $this->assertStringNotContainsString('name="cover_url"', $row);
        $this->assertSame(2, substr_count($html, 'data-want>'), 'only the missing rows');
    }

    public function test_a_reader_sees_the_request_link_and_no_form(): void
    {
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());

        $html = $this->page();
        $this->assertStringContainsString($this->requestLink('Defiant Janci Patterson', 'Defiant'), $this->row($html, 'Defiant'));
        $this->assertStringNotContainsString('data-want', $html);
        $this->assertStringNotContainsString('series-entry-actions', $html);
        $this->assertStringNotContainsString(route('series.want'), $html);
    }

    public function test_a_book_with_an_open_request_reads_on_the_wanted_list_for_the_owner_only(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        // Matched by the normalised title.
        $this->openRequest($reader, 'DEFIANT!');
        // Available, declined, or for the audiobook: not wanted books.
        $this->openRequest($reader, 'Evershore', ['status' => NovelRequest::STATUS_APPROVED, 'available_at' => now()]);
        $this->openRequest($reader, 'Evershore', ['status' => NovelRequest::STATUS_DECLINED]);
        $this->openRequest($reader, 'Evershore', ['medium' => NovelRequest::MEDIUM_AUDIOBOOK]);

        $this->asSignedIn($this->owner());
        $html = $this->page();
        $row = $this->row($html, 'Defiant');
        $this->assertStringContainsString('<span class="series-entry-wanted" data-wanted>On the wanted list</span>', $row);
        $this->assertStringNotContainsString('<form', $row);
        $this->assertStringNotContainsString('data-request', $row);
        $this->assertStringContainsString('data-want-add', $this->row($html, 'Evershore'));

        $this->asSignedIn($reader);
        $html = $this->page();
        $this->assertStringContainsString($this->requestLink('Defiant Janci Patterson', 'Defiant'), $this->row($html, 'Defiant'));
        $this->assertStringNotContainsString('data-want', $html);
    }

    public function test_another_authors_open_request_for_the_title_is_not_this_book(): void
    {
        $this->enableSignIn();
        $this->openRequest($this->makeReader(), 'Defiant', ['author' => 'Someone Else']);

        $this->asSignedIn($this->owner());
        $row = $this->row($this->page(), 'Defiant');
        $this->assertStringContainsString('data-want-add', $row);
        $this->assertStringNotContainsString('data-wanted', $row);

        // The same author under another spelling is the same book.
        $this->openRequest($this->makeReader('kim', 'Kim'), 'Defiant', ['author' => 'PATTERSON, Janci']);
        $this->assertStringContainsString('data-wanted>On the wanted list', $this->row($this->page(), 'Defiant'));
    }

    // --- Adding ----------------------------------------------------------------------

    public function test_adding_puts_the_book_on_the_wanted_list_as_the_owners_request(): void
    {
        $page = route('series.show', ['name' => 'Skyward']);
        $this->from($page)->post(route('series.want'), ['title' => 'Defiant', 'author' => ' Janci Patterson ', 'cover_url' => self::COVER])
            ->assertRedirect($page)
            ->assertSessionHas('success', '“Defiant” is on the wanted list: the search has started.');

        $request = NovelRequest::sole();
        $this->assertSame((int) $this->owner()->id, (int) $request->user_id);
        $this->assertSame(
            [Novel::MEDIUM_BOOK, NovelRequest::STATUS_PENDING, 'Defiant', 'defiant', 'Janci Patterson', self::COVER],
            [$request->medium, $request->status, $request->title, $request->normalized_title, $request->author, $request->cover_url],
        );
        $this->assertSame([null, null, null, []], [$request->description, $request->note, $request->link, $request->candidates]);

        $wanted = DownloadWanted::sole();
        $this->assertSame([DownloadGrab::KIND_EBOOK, (int) $request->id], [$wanted->kind, (int) $wanted->novel_request_id]);
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
        $this->assertSame(0, RequestNotification::count());
        Mail::assertNothingOutgoing();
        $this->assertStringContainsString('data-wanted>On the wanted list', $this->row($this->page(), 'Defiant'));
    }

    public function test_adding_answers_json_to_the_page_script(): void
    {
        $response = $this->postJson(route('series.want'), ['title' => 'Defiant', 'cover_url' => 'javascript:alert(1)'])->assertOk();

        $request = NovelRequest::sole();
        $response->assertExactJson([
            'state' => 'added',
            'message' => '“Defiant” is on the wanted list: the search has started.',
            'label' => 'On the wanted list',
            'request_id' => (int) $request->id,
        ]);
        $this->assertNull($request->author);
        $this->assertNull($request->cover_url, 'only an http(s) cover is kept');
    }

    public function test_a_book_added_twice_is_one_request(): void
    {
        $this->postJson(route('series.want'), ['title' => 'Defiant'])->assertOk()->assertJsonPath('state', 'added');
        $request = NovelRequest::sole();

        $this->postJson(route('series.want'), ['title' => 'defiant'])->assertOk()->assertExactJson([
            'state' => 'already', 'message' => '“defiant” is already on the wanted list.', 'label' => 'On the wanted list', 'request_id' => (int) $request->id,
        ]);
        $this->post(route('series.want'), ['title' => 'Defiant'])->assertRedirect()->assertSessionHas('success', '“Defiant” is already on the wanted list.');
        $this->assertSame(1, NovelRequest::count());
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
    }

    public function test_a_book_a_reader_asked_for_is_already_wanted_and_the_owner_does_not_follow_it(): void
    {
        $first = $this->openRequest($this->makeReader(), 'Defiant');
        $this->openRequest($this->makeReader('kim', 'Kim'), 'Defiant');

        $this->postJson(route('series.want'), ['title' => 'Defiant'])->assertOk()
            ->assertJsonPath('state', 'already')
            ->assertJsonPath('request_id', (int) $first->id);
        $this->assertSame(2, NovelRequest::count());
        $this->assertSame(0, NovelRequestFollower::count());
    }

    public function test_downloads_not_set_up_still_makes_the_request_and_says_where_it_waits(): void
    {
        config(['novarr.prowlarr.url' => '', 'novarr.prowlarr.api_key' => '']);

        $this->post(route('series.want'), ['title' => 'Defiant'])->assertRedirect()
            ->assertSessionHas('success', '“Defiant” is on the wanted list. Downloads are not set up, so it waits on the Requests page.');
        $this->assertTrue(NovelRequest::sole()->isPending());
        $this->assertSame(0, DownloadWanted::count());
        Bus::assertNotDispatched(SearchWanted::class);
    }

    // --- Refusals ----------------------------------------------------------------------

    public function test_a_reader_cannot_add(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $this->asSignedIn($reader);
        $this->post(route('series.want'), ['title' => 'Defiant'])->assertForbidden();
        $this->postJson(route('series.want'), ['title' => 'Defiant'])->assertForbidden()->assertJsonPath('code', 'forbidden');

        // The rule itself, not only the route's.
        try {
            app(Requests::class)->addWanted($reader, 'Defiant');
            $this->fail('A reader must be refused.');
        } catch (RequestRefused $e) {
            $this->assertSame([403, 'forbidden'], [$e->status, $e->errorCode]);
        }
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame(0, DownloadWanted::count());
    }

    public function test_a_book_the_library_has_is_refused_with_its_message(): void
    {
        $message = DuplicateSeries::message($this->skyward);

        $this->post(route('series.want'), ['title' => 'Skyward', 'author' => 'Brandon Sanderson'])->assertRedirect()
            ->assertSessionHas('error', $message)->assertSessionMissing('success');
        $this->postJson(route('series.want'), ['title' => 'Skyward', 'author' => 'Brandon Sanderson'])->assertStatus(409)
            ->assertJsonPath('code', 'in_library')
            ->assertJsonPath('message', $message);
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame(0, DownloadWanted::count());
    }

    public function test_an_empty_title_is_refused(): void
    {
        $this->postJson(route('series.want'), ['title' => '  ', 'author' => 'Janci Patterson'])->assertStatus(422)->assertJsonValidationErrors('title');
        // Nothing left of it once normalised.
        $this->postJson(route('series.want'), ['title' => '!!!'])->assertStatus(422)->assertJsonPath('code', 'invalid_title');
        $this->assertSame(0, NovelRequest::count());
    }

    // --- Review additions ----------------------------------------------------------------

    public function test_with_automatic_searching_off_the_words_do_not_claim_a_search(): void
    {
        config(['novarr.downloads.auto_search' => false]);

        $this->post(route('series.want'), ['title' => 'Defiant'])->assertRedirect()
            ->assertSessionHas('success', '“Defiant” is on the wanted list. Automatic searching is off, so it waits for Search now on the Downloads page.');
        $this->assertSame(1, DownloadWanted::count());
        Bus::assertNotDispatched(SearchWanted::class);
    }

    public function test_with_requests_switched_off_there_is_no_add(): void
    {
        config(['novarr.requests.enabled' => false]);
        $this->openRequest($this->owner(), 'Evershore');

        // The row is the one every reader has, also for a title with an open request.
        $html = $this->page();
        $this->assertStringNotContainsString('data-want', $html);
        $this->assertStringContainsString($this->requestLink('Defiant Janci Patterson', 'Defiant'), $this->row($html, 'Defiant'));
        $this->assertStringContainsString('data-request', $this->row($html, 'Evershore'));

        $this->post(route('series.want'), ['title' => 'Defiant'])->assertNotFound();
        $this->postJson(route('series.want'), ['title' => 'Defiant'])->assertNotFound();
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_an_upload_waiting_for_review_is_not_called_wanted(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        // A reader's uploaded ePub of the book: an open request with a file, not a wanted book.
        $upload = $this->openRequest($reader, 'Defiant', ['upload_meta' => ['sha1' => sha1('defiant.epub')]]);
        $this->assertFalse($upload->isWanted());

        $this->asSignedIn($this->owner());
        $row = $this->row($this->page(), 'Defiant');
        $this->assertStringContainsString('<span class="series-entry-wanted" data-wanted>Waiting for review</span>', $row);
        $this->assertStringNotContainsString('<form', $row);

        $this->postJson(route('series.want'), ['title' => 'Defiant'])->assertOk()->assertJson([
            'state' => 'already',
            'label' => 'Waiting for review',
            'message' => '“Defiant” has an upload waiting for review already.',
            'request_id' => $upload->id,
        ]);
        $this->assertSame(1, NovelRequest::count());
    }
}
