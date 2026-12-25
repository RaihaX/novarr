<?php

namespace Tests\Feature;

use App\Jobs\RankRequestCandidates;
use App\Jobs\RunNovelCommand;
use App\NovelRequest;
use App\Scraping\Fetcher;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeFetcher;
use Tests\Support\FakeMangaA;
use Tests\Support\FakeMangaB;
use Tests\Support\FakeRequestSource;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The reader-requests web page (GET /requests, RequestsPageController): the
 * frame the page JS fills from the API, its navigation entries (desktop nav,
 * the phone tab bar's More sheet, the command palette), the admin's pending
 * badge, and the ranking job's queue.
 */
class RequestsPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const PUBLIC_HOST = 'read.example.com';

    private User $owner;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        Bus::fake([RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        $this->owner = $this->enableSignIn();
        $this->reader = $this->makeReader();
    }

    protected function tearDown(): void
    {
        FakeRequestSource::reset();
        parent::tearDown();
    }

    private function pending(User $user, string $title, string $medium = 'novel'): NovelRequest
    {
        return NovelRequest::create([
            'user_id' => $user->id, 'medium' => $medium, 'title' => $title,
            'normalized_title' => mb_strtolower($title), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    /** @return list<array{name: string, url: string}> the row's author links, as requests.js gets them */
    private function authorLinks(string $medium, ?string $author): array
    {
        $request = $this->pending($this->reader, 'Star Force: Gateways', $medium);
        $request->update(['author' => $author]);
        $links = $this->asSignedIn($this->reader)->getJson("/api/v1/requests/{$request->id}")->assertOk()->json('request.author_links');
        $request->delete();

        return $links;
    }

    public function test_a_book_or_audiobook_request_links_its_author_to_the_authors_page(): void
    {
        $page = fn(string $query) => url('/series/authors') . '?author=' . $query;

        foreach (['book', 'audiobook'] as $medium) {
            $links = $this->authorLinks($medium, 'Aer-ki Jyr');
            $this->assertSame([['name' => 'Aer-ki Jyr', 'url' => $page('Aer-ki%20Jyr')]], $links);
        }
        $this->get($links[0]['url'])->assertOk();

        // Encoded in the address; the text is the name as it is (requests.js sets it as text, never HTML).
        $this->assertSame([['name' => "Madeleine L'Engle <b>", 'url' => $page('Madeleine%20L%27Engle%20%3Cb%3E')]], $this->authorLinks('book', "Madeleine L'Engle <b>"));
        // One person keeps the field's own text.
        $this->assertSame([['name' => 'Tolkien, J.R.R.', 'url' => $page('J.R.R.%20Tolkien')]], $this->authorLinks('book', 'Tolkien, J.R.R.'));
        // Several: a link each, as on the series page.
        $this->assertSame([
            ['name' => 'B. V. Larson', 'url' => $page('B.%20V.%20Larson')],
            ['name' => 'David Vandyke', 'url' => $page('David%20Vandyke')],
        ], $this->authorLinks('book', 'B. V. Larson & David Vandyke'));
    }

    public function test_no_author_and_the_other_media_have_no_author_link(): void
    {
        $this->assertSame([], $this->authorLinks('book', null));
        $this->assertSame([], $this->authorLinks('book', 'Unknown'));
        // The author's page knows the authors of books and audiobooks only.
        foreach (['novel', 'manga', 'comic'] as $medium) {
            $this->assertSame([], $this->authorLinks($medium, 'Aer-ki Jyr'), $medium);
        }
    }

    public function test_the_page_renders_for_a_reader_without_admin_parts(): void
    {
        $this->pending($this->owner, 'Someone Else');

        $page = $this->asSignedIn($this->reader)->get('/requests');

        $page->assertOk()
            ->assertSee('data-requests-page', false)
            ->assertSee('Find something to request')
            ->assertSee('My requests')
            ->assertSee('id="reqFreeDialog"', false)
            // The review area stays hidden until the API answers can_decide.
            ->assertSee('id="reqReview" hidden', false)
            ->assertDontSee('id="reqAway"', false)
            // Nav entry for everyone, no pending badge for a reader.
            ->assertSee('id="navRequests"', false)
            ->assertDontSee('data-requests-badge', false);
        $this->assertStringContainsString('"title":"Requests"', $page->getContent());
    }

    public function test_the_page_renders_the_discover_shelf_hidden_until_the_script_shows_it(): void
    {
        $html = $this->asSignedIn($this->reader)->get('/requests')->assertOk()
            ->assertSee('Request anything that isn’t in the library yet.')
            ->getContent();
        // The title follows the medium picker (requests.js); Books first and pressed.
        $this->assertStringContainsString('Discover <span id="reqDiscoverNoun">books</span>', $html);
        $this->assertMatchesRegularExpression('/id="reqMedium">\s*<button[^>]*data-medium="book" aria-pressed="true">Books<\/button>\s*<button[^>]*data-medium="novel"[^>]*>Web Novels<\/button>\s*<button[^>]*data-medium="manga"/', $html);
        // My requests: the filter slot (built by JS) and Show more.
        $this->assertStringContainsString('id="reqMineFilters" hidden', $html);
        $this->assertStringContainsString('id="reqMineMore">Show more</button>', $html);

        // The section is hidden until the browse call answers with lists.
        $this->assertMatchesRegularExpression('/<section class="req-section req-discover" id="reqDiscover"[^>]*\shidden>/', $html);
        // Between "Find something to request" and "My requests".
        $find = strpos($html, 'id="reqFindTitle"');
        $shelf = strpos($html, 'id="reqDiscover"');
        $mine = strpos($html, 'id="reqMineTitle"');
        $this->assertTrue($find < $shelf && $shelf < $mine, 'the shelf sits between the search and My requests');

        // The rail, its status line, arrows, error/Retry and the tabs' slot (built by JS).
        $this->assertStringContainsString('<ul id="reqRail" class="req-rail" role="list"', $html);
        $this->assertMatchesRegularExpression('/id="reqDiscoverStatus"[^>]*role="status" aria-live="polite"/', $html);
        $this->assertStringContainsString('id="reqDiscoverTabs" hidden', $html);
        $this->assertMatchesRegularExpression('/id="reqRailPrev" aria-label="Scroll left"/', $html);
        $this->assertMatchesRegularExpression('/id="reqRailNext" aria-label="Scroll right"/', $html);
        $this->assertStringContainsString('id="reqDiscoverRetry"', $html);

        // The shelf card template: the shared cover, title, author, meta line, action slot; no synopsis.
        $this->assertMatchesRegularExpression('/<template id="reqShelfTpl">(.*?)<\/template>/s', $html);
        preg_match('/<template id="reqShelfTpl">(.*?)<\/template>/s', $html, $tpl);
        $this->assertStringContainsString('class="cover cover-md', $tpl[1]);
        $this->assertStringContainsString('req-card-title', $tpl[1]);
        $this->assertStringContainsString('disc-author', $tpl[1]);
        $this->assertStringContainsString('req-shelf-meta', $tpl[1]);
        $this->assertStringContainsString('req-card-action', $tpl[1]);
        $this->assertStringNotContainsString('disc-synopsis', $tpl[1]);

        // The request dialog's synopsis and meta line for shelf cards, hidden by default.
        $this->assertStringContainsString('id="reqNoteSynopsis" hidden', $html);
        $this->assertStringContainsString('id="reqNoteMeta" hidden', $html);
    }

    public function test_the_page_renders_for_the_admin_with_the_pending_badge_everywhere(): void
    {
        $this->pending($this->reader, 'One');
        $this->pending($this->reader, 'Two');

        $page = $this->asSignedIn($this->owner)->get('/requests');

        $page->assertOk()->assertSee('data-requests-page', false)->assertDontSee('id="reqAway"', false);
        $html = $page->getContent();
        // Desktop nav badge, the More sheet's meta and the palette entry.
        $this->assertMatchesRegularExpression('/id="navRequests"[^>]*><span>Requests<\/span><span class="nav-count[^"]*" data-requests-badge>.*?2.*?pending/s', $html);
        $this->assertStringContainsString('2 pending</span>', $html);
        $this->assertStringContainsString('"title":"Requests"', $html);
        $this->assertStringContainsString('"meta":"2 pending"', $html);
        // The source counts for "Searching N sources…" (two fake manga sources).
        $this->assertStringContainsString('"manga":3', $html);
    }

    /**
     * The page's scripts find their elements by id ($('reqRowTpl')): every id
     * they ask for is in the page the owner gets. (Moving the Find panel into
     * its own partial once left the request row's template behind, and My
     * requests failed with "null is not an object".)
     */
    public function test_the_page_has_every_element_its_scripts_look_up(): void
    {
        $html = $this->asSignedIn($this->owner)->get('/requests')->assertOk()->getContent();

        $asked = [];
        foreach (['requests.js', 'requests-find.js'] as $script) {
            preg_match_all('/\$\(\'([A-Za-z][\w-]*)\'\)/', file_get_contents(resource_path("js/{$script}")), $found);
            $asked = array_merge($asked, $found[1]);
        }
        $asked = array_values(array_unique($asked));
        $this->assertContains('reqRowTpl', $asked);
        $this->assertGreaterThan(40, count($asked));

        $missing = array_values(array_filter($asked, fn(string $id) => !str_contains($html, 'id="' . $id . '"')));
        $this->assertSame([], $missing, 'ids the scripts look up that the page does not have');

        // The templates the rows and cards are cloned from, once each.
        foreach (['reqRowTpl', 'reqResultTpl', 'reqShelfTpl'] as $id) {
            $this->assertSame(1, substr_count($html, '<template id="' . $id . '">'), $id);
        }
    }

    public function test_every_page_carries_the_nav_entry_and_the_badge_only_for_the_admin(): void
    {
        $this->pending($this->reader, 'Waiting');

        $admin = $this->asSignedIn($this->owner)->get('/');
        $admin->assertOk()->assertSee('id="navRequests"', false)->assertSee('data-requests-badge', false);

        $reader = $this->asSignedIn($this->reader)->get('/');
        $reader->assertOk()->assertSee('id="navRequests"', false)->assertDontSee('data-requests-badge', false);
        $this->assertStringContainsString(route('requests.index'), $reader->getContent());
    }

    public function test_with_the_feature_off_the_page_404s_and_no_entry_is_shown(): void
    {
        config(['novarr.requests.enabled' => false]);

        $this->asSignedIn($this->reader)->get('/requests')->assertNotFound();
        $this->asSignedIn($this->owner)->get('/requests')->assertNotFound();

        $home = $this->asSignedIn($this->owner)->get('/');
        $home->assertOk()->assertDontSee('id="navRequests"', false);
        $this->assertStringNotContainsString('"title":"Requests"', $home->getContent());
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->asNobody()->get('/requests')->assertRedirect('/login');
    }

    public function test_on_the_public_address_a_reader_gets_the_page_and_the_admin_gets_the_explanation(): void
    {
        config(['novarr.public_hosts' => [self::PUBLIC_HOST], 'novarr.public_url' => null]);
        $this->pending($this->reader, 'Waiting');
        $public = 'http://' . self::PUBLIC_HOST . '/requests';
        $tunnel = ['REMOTE_ADDR' => '192.168.1.50'];

        $this->asSignedIn($this->reader, 'http://' . self::PUBLIC_HOST, fn($t) => $t->withServerVariables($tunnel)->withHeaders(['X-Forwarded-Proto' => 'https']))->get($public)
            ->assertOk()->assertSee('data-requests-page', false)->assertDontSee('id="reqAway"', false);

        $this->asSignedIn($this->owner, 'http://' . self::PUBLIC_HOST, fn($t) => $t->withServerVariables($tunnel)->withHeaders(['X-Forwarded-Proto' => 'https']))->get($public)
            ->assertOk()
            ->assertSee('id="reqAway"', false)
            ->assertSee('only available on your home network')
            // No admin badge where the admin cannot decide.
            ->assertDontSee('data-requests-badge', false);
    }

    // ---- The tabs (Find / My requests / To review) --------------------------------

    /** The opening tag of the element with this id. */
    private function tagOf(string $html, string $id): string
    {
        $this->assertSame(1, preg_match_all('/<[a-z0-9]+\b[^>]*\bid="' . preg_quote($id, '/') . '"[^>]*>/', $html, $m), "#{$id} exactly once");

        return $m[0][0];
    }

    private function assertTabShown(string $html, string $shown): void
    {
        foreach (['find', 'mine', 'review'] as $key) {
            $tab = $this->tagOf($html, "reqTab-{$key}");
            $panel = $this->tagOf($html, "reqPanel-{$key}");
            $on = $key === $shown;
            $this->assertStringContainsString('aria-selected="' . ($on ? 'true' : 'false') . '"', $tab, "{$key} tab");
            $this->assertStringContainsString('tabindex="' . ($on ? '0' : '-1') . '"', $tab, "{$key} tab: roving tabindex");
            $this->assertSame(!$on, (bool) preg_match('/\shidden[\s>]/', $panel), "{$key} panel " . ($on ? 'shown' : 'hidden'));
        }
    }

    public function test_the_page_is_three_tabs_with_find_shown_by_default(): void
    {
        $html = $this->asSignedIn($this->reader)->get('/requests')->assertOk()->getContent();

        // An ARIA tablist under the page head, labelled; the flash area and head stay above it.
        $list = $this->tagOf($html, 'reqTabs');
        $this->assertStringContainsString('role="tablist"', $list);
        $this->assertStringContainsString('aria-label="Requests"', $list);
        $this->assertTrue(strpos($html, 'id="reqUploadBook"') < strpos($html, 'id="reqTabs"'), 'the page head sits above the tabs');

        foreach (['find' => 'Find', 'mine' => 'My requests', 'review' => 'To review'] as $key => $label) {
            $tab = $this->tagOf($html, "reqTab-{$key}");
            $this->assertStringContainsString('role="tab"', $tab);
            $this->assertStringContainsString('aria-controls="reqPanel-' . $key . '"', $tab);
            $this->assertMatchesRegularExpression('/id="reqTab-' . $key . '"[^>]*>' . preg_quote($label, '/') . '/', $html);
            $panel = $this->tagOf($html, "reqPanel-{$key}");
            $this->assertStringContainsString('role="tabpanel"', $panel);
            $this->assertStringContainsString('aria-labelledby="reqTab-' . $key . '"', $panel);
            $this->assertStringContainsString('tabindex="0"', $panel);
        }
        $this->assertTabShown($html, 'find');
        // A plain reader: the To review tab is hidden (requests.js shows it on can_decide).
        $this->assertMatchesRegularExpression('/\shidden[\s>]/', $this->tagOf($html, 'reqTab-review'));
        $this->assertDoesNotMatchRegularExpression('/\shidden[\s>]/', $this->tagOf($html, 'reqTab-mine'));

        // Each area in its panel; every id the page had, once.
        foreach (['reqReview', 'reqReviewList', 'reqReviewCount', 'reqSearchForm', 'reqQuery', 'reqMedium', 'reqResults', 'reqDiscover',
            'reqRail', 'reqRailPrev', 'reqRailNext', 'reqMine', 'reqMineFilters', 'reqMineStatus', 'reqMineMore', 'reqPendingUsed',
            'reqFindTitle', 'reqMineTitle', 'reqReviewTitle', 'reqUploadBook', 'reqNoteDialog', 'reqFreeDialog'] as $id) {
            $this->tagOf($html, $id);
        }
        $find = strpos($html, 'id="reqPanel-find"');
        $mine = strpos($html, 'id="reqPanel-mine"');
        $review = strpos($html, 'id="reqPanel-review"');
        $this->assertTrue($find < strpos($html, 'id="reqSearchForm"') && strpos($html, 'id="reqRail"') < $mine, 'search and Discover in Find');
        $this->assertTrue($mine < strpos($html, 'id="reqMine"') && strpos($html, 'id="reqMine"') < $review, 'My requests in its panel');
        $this->assertTrue($review < strpos($html, 'id="reqReview"') && strpos($html, 'id="reqReview"') < strpos($html, 'id="reqResultTpl"'), 'review in its panel');

        // Headings that repeat their tab are kept for screen readers but hidden; the others show.
        $this->assertStringContainsString('class="req-section-title visually-hidden" id="reqMineTitle"', $html);
        $this->assertStringContainsString('class="req-section-title visually-hidden" id="reqReviewTitle"', $html);
        $this->assertStringContainsString('class="req-section-title" id="reqFindTitle"', $html);
        $this->assertStringContainsString('class="req-section-title" id="reqDiscoverTitle"', $html);
        $this->assertStringContainsString('data-initial-tab="find"', $html);
    }

    public function test_tab_mine_in_the_url_paints_my_requests(): void
    {
        $html = $this->asSignedIn($this->reader)->get('/requests?tab=mine')->assertOk()->getContent();

        $this->assertTabShown($html, 'mine');
        $this->assertStringContainsString('data-initial-tab="mine"', $html);
    }

    public function test_an_unknown_tab_or_review_for_a_reader_paints_find(): void
    {
        foreach (['/requests?tab=nope', '/requests?tab=', '/requests?tab[]=mine', '/requests?tab=review', '/requests?tab=review&medium=comic'] as $url) {
            $html = $this->asSignedIn($this->reader)->get($url)->assertOk()->getContent();
            $this->assertTabShown($html, 'find');
            $this->assertStringContainsString('data-initial-tab="find"', $html, $url);
        }
    }

    public function test_the_owner_at_home_gets_find_painted_and_the_review_tab_left_to_the_script(): void
    {
        $this->pending($this->reader, 'Waiting');

        // At home the server does not decide for review: requests.js switches once the list answers can_decide.
        $html = $this->asSignedIn($this->owner)->get('/requests?tab=review')->assertOk()->getContent();
        $this->assertTabShown($html, 'find');
        $this->assertMatchesRegularExpression('/\shidden[\s>]/', $this->tagOf($html, 'reqTab-review'));
        $this->assertStringNotContainsString('id="reqAway"', $html);
    }

    public function test_the_owner_on_the_public_address_gets_the_review_tab_with_the_explanation(): void
    {
        config(['novarr.public_hosts' => [self::PUBLIC_HOST], 'novarr.public_url' => null]);
        $tunnel = ['REMOTE_ADDR' => '192.168.1.50'];
        $away = fn(string $path) => $this->asSignedIn($this->owner, 'http://' . self::PUBLIC_HOST, fn($t) => $t->withServerVariables($tunnel)->withHeaders(['X-Forwarded-Proto' => 'https']))
            ->get('http://' . self::PUBLIC_HOST . $path)->assertOk()->getContent();

        // The tab is there from the start (the server knows); find opens unless the URL says review.
        $html = $away('/requests');
        $this->assertDoesNotMatchRegularExpression('/\shidden[\s>]/', $this->tagOf($html, 'reqTab-review'));
        $this->assertTabShown($html, 'find');

        $html = $away('/requests?tab=review');
        $this->assertTabShown($html, 'review');
        $review = strpos($html, 'id="reqPanel-review"');
        $this->assertTrue($review < strpos($html, 'id="reqAway"') && strpos($html, 'id="reqAway"') < strpos($html, 'id="reqResultTpl"'), '#reqAway in the review panel');
        $this->assertStringContainsString('class="req-section-title visually-hidden" id="reqAwayTitle"', $html);
        $this->tagOf($html, 'reqAway');
    }

    public function test_the_readers_uploaded_audiobooks_are_in_my_requests(): void
    {
        \App\AudiobookUpload::forceCreate([
            'user_id' => $this->reader->id, 'status' => 'declined', 'title' => 'Sent Book', 'decline_reason' => 'Wrong book.',
            'dir' => 'x', 'chunk_size' => 1024, 'total_bytes' => 10, 'received_bytes' => 10, 'files' => [['name' => 'a.m4b', 'size' => 10]],
        ]);

        $html = $this->asSignedIn($this->reader)->get('/requests')->assertOk()->getContent();

        $this->tagOf($html, 'reqAudiobookUploads');
        $mine = strpos($html, 'id="reqPanel-mine"');
        $uploads = strpos($html, 'id="reqAudiobookUploads"');
        $this->assertTrue($mine < $uploads && $uploads < strpos($html, 'id="reqPanel-review"'), 'the uploads in My requests');
    }

    public function test_with_sign_in_off_the_owner_gets_the_page(): void
    {
        \App\Support\AuthMode::store(false);

        $this->asNobody()->get('/requests')->assertOk()->assertSee('data-requests-page', false)->assertSee('id="navRequests"', false);
    }

    public function test_the_pending_count_is_cached_and_forgotten_on_every_change(): void
    {
        $readerToken = $this->tokenFor($this->reader);
        $ownerToken = $this->tokenFor($this->owner);
        $this->assertSame(0, Requests::pendingCount());

        $id = $this->asToken($readerToken)->postJson('/api/v1/requests', ['title' => 'Counted', 'medium' => 'novel'])->assertStatus(201)->json('request.id');
        $this->assertSame(1, Requests::pendingCount());
        $second = $this->asToken($readerToken)->postJson('/api/v1/requests', ['title' => 'Counted Too', 'medium' => 'novel'])->assertStatus(201)->json('request.id');
        $this->assertSame(2, Requests::pendingCount());

        // A change behind the class's back is not seen until it expires: proof it is cached.
        NovelRequest::whereKey($second)->update(['status' => NovelRequest::STATUS_DECLINED]);
        $this->assertSame(2, Requests::pendingCount());
        NovelRequest::whereKey($second)->update(['status' => NovelRequest::STATUS_PENDING]);

        $this->asToken($ownerToken)->postJson("/api/v1/requests/{$id}/decline")->assertOk();
        $this->assertSame(1, Requests::pendingCount());
        $this->asToken($readerToken)->deleteJson("/api/v1/requests/{$second}")->assertNoContent();
        $this->assertSame(0, Requests::pendingCount());

        $third = $this->asToken($readerToken)->postJson('/api/v1/requests', ['title' => 'Approved One', 'medium' => 'novel'])->assertStatus(201)->json('request.id');
        $this->assertSame(1, Requests::pendingCount());
        $this->asToken($ownerToken)->postJson("/api/v1/requests/{$third}/approve", ['url' => 'https://manga-a.test/approved'])->assertOk();
        $this->assertSame(0, Requests::pendingCount());
    }

    public function test_ranking_is_queued_on_the_commands_queue_not_after_the_response(): void
    {
        Bus::fake([RankRequestCandidates::class, RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        FakeRequestSource::$search[FakeMangaA::class] = [['name' => 'Solo Leveling', 'url' => 'https://manga-a.test/solo']];
        FakeRequestSource::$search[FakeMangaB::class] = [['name' => 'Solo Leveling', 'url' => 'https://manga-b.test/solo']];
        $token = $this->tokenFor($this->reader);

        $searchId = $this->asToken($token)->postJson('/api/v1/requests/searches', ['q' => 'solo', 'medium' => 'manga'])->assertStatus(202)->json('search.id');
        $key = $this->asToken($token)->getJson("/api/v1/requests/searches/{$searchId}")->assertOk()->json('search.results.0.key');
        $id = $this->asToken($token)->postJson('/api/v1/requests', ['search_id' => $searchId, 'key' => $key])->assertStatus(201)->json('request.id');

        Bus::assertDispatched(RankRequestCandidates::class, fn(RankRequestCandidates $job) => $job->requestId === $id && $job->queue === 'commands');
        Bus::assertDispatchedTimes(RankRequestCandidates::class, 1);
        $this->assertNull(NovelRequest::find($id)->candidates_ranked_at, 'faked: nothing ranked in the request');

        // The admin's rerank goes the same way.
        $this->asSignedIn($this->owner)->postJson("/api/v1/requests/{$id}/rerank")->assertStatus(202);
        Bus::assertDispatchedTimes(RankRequestCandidates::class, 2);
        Bus::assertDispatched(RankRequestCandidates::class, fn(RankRequestCandidates $job) => $job->queue === 'commands');
    }

    public function test_a_ranking_that_cannot_be_queued_never_fails_the_request(): void
    {
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('queue down'));
        $request = $this->pending($this->reader, 'Unqueued', 'manga');

        app(Requests::class)->queueRanking($request);

        $this->assertTrue($request->fresh()->isPending());
    }
}
