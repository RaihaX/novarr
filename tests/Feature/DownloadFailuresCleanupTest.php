<?php

namespace Tests\Feature;

use App\Audiobook;
use App\DownloadBlock;
use App\DownloadGrab;
use App\Downloads\DownloadPoller;
use App\Downloads\SettledFailures;
use App\Http\Controllers\DownloadController;
use App\Novel;
use App\NovelChapter;
use App\NovelRequest;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Downloads → Needs you → "Failed this week" cleans itself up
 * (App\Downloads\SettledFailures): a failure whose book or audiobook has
 * arrived another way leaves the list (rules a–d), the owner can Dismiss
 * one or all, the nav badge agrees with the page, and the History keeps
 * every failure.
 */
class DownloadFailuresCleanupTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\PushBookToCalibre::class, \App\Jobs\SearchWanted::class]);
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.nzbget.username' => 'nzb',
            'novarr.nzbget.password' => 'nzbpass',
            'novarr.downloads.auto_search' => false,
            'novarr.downloads.language' => 'en',
        ]);
        // NZBGet has nothing; every other service answers empty.
        Http::fake(function (HttpRequest $request) {
            if ($request->url() === 'http://nzbget.test:6789/jsonrpc') {
                $body = $request->data();

                return Http::response(['version' => '1.1', 'id' => $body['id'], 'result' => match ($body['method']) {
                    'listgroups', 'history' => [],
                    'status' => ['DownloadRate' => 0],
                    default => null,
                }]);
            }

            return Http::response(['items' => [], 'docs' => []]);
        });
        $this->reader = $this->makeReader();
    }

    // ---- Fixtures --------------------------------------------------------------------

    private function wantedRequest(string $title = 'Sunreach', string $medium = Novel::MEDIUM_BOOK): NovelRequest
    {
        return NovelRequest::create([
            'user_id' => $this->reader->id, 'medium' => $medium, 'title' => $title,
            'normalized_title' => mb_strtolower($title), 'author' => 'Brandon Sanderson', 'status' => NovelRequest::STATUS_PENDING,
            'candidates' => [], 'upload_path' => null, 'upload_meta' => null,
        ]);
    }

    private function book(string $name = 'Skyward'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => 'Brandon Sanderson', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function comicSeries(string $name = 'Dune'): Novel
    {
        return Novel::create([
            'name' => $name, 'group_id' => 0, 'status' => 0, 'medium' => Novel::MEDIUM_COMIC,
            'translator_url' => 'http://suwayomi.test/manga/' . crc32($name),
        ]);
    }

    private function issue(Novel $series, string $number, bool $downloaded): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $series->id, 'chapter' => $number, 'label' => "#{$number}",
            'url' => $series->translator_url . '/chapter/' . $number, 'unique_id' => 'suwayomi:' . crc32($series->name . $number),
        ]);
        $chapter->forceFill(['status' => $downloaded ? 1 : 0])->save();

        return $chapter;
    }

    private function audiobook(Novel $book, ?string $language, string $fingerprint): Audiobook
    {
        $audiobook = Audiobook::create([
            'novel_id' => $book->id, 'title' => $book->name, 'status' => 'ready', 'dir' => 'x/' . $fingerprint,
            'fingerprint' => $fingerprint, 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(),
        ]);
        $audiobook->forceFill(['language' => $language])->save();

        return $audiobook;
    }

    private int $ref = 100;

    private function grab(array $attrs): DownloadGrab
    {
        $this->ref++;

        return DownloadGrab::create(array_merge([
            'kind' => 'ebook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => (string) $this->ref,
            'title' => 'Release.' . $this->ref . '.EPUB', 'size' => 1_200_000, 'indexer' => 'NZBgeek',
            'status' => 'failed', 'error' => 'There is no ePub in this download.', 'guid' => 'g-' . $this->ref,
            'user_id' => $this->owner()->id, 'progress_at' => now(),
        ], $attrs));
    }

    private function settle(): int
    {
        return app(SettledFailures::class)->settle();
    }

    private function assertBadgeMatchesPage(): void
    {
        $this->assertSame(DownloadController::attentionCount(DownloadController::attention()), DownloadController::attentionTotal());
    }

    // ---- The rules ---------------------------------------------------------------------

    public function test_a_a_later_grab_for_the_same_target_settles_the_failure(): void
    {
        $request = $this->wantedRequest();
        $failed = $this->grab(['novel_request_id' => $request->id]);
        $alsoFailed = $this->grab(['novel_request_id' => $request->id]);
        $this->assertSame(0, $this->settle(), 'two failures and nothing under way: both still need the owner');

        $this->grab(['novel_request_id' => $request->id, 'status' => 'downloading']);
        $this->assertSame(2, $this->settle());
        $this->assertNotNull($failed->fresh()->dismissed_at);
        $this->assertNotNull($alsoFailed->fresh()->dismissed_at);

        // A book's audiobook: same book and kind; an earlier grab does not count.
        $book = $this->book();
        $earlier = $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id, 'status' => 'imported']);
        $bookFailure = $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id]);
        $this->assertSame(0, $this->settle(), 'only a LATER grab answers it');
        $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id, 'status' => 'queued']);
        $this->assertSame(1, $this->settle());
        $this->assertNotNull($bookFailure->fresh()->dismissed_at);
        $this->assertNull($earlier->fresh()->dismissed_at);
    }

    public function test_a_later_failed_grab_or_one_of_another_kind_does_not_settle_it(): void
    {
        $book = $this->book();
        $failure = $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id]);
        $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id]); // failed too
        $this->grab(['kind' => 'comic', 'novel_id' => $book->id, 'status' => 'imported']); // another kind

        $this->assertSame(0, $this->settle());
        $this->assertNull($failure->fresh()->dismissed_at);
    }

    public function test_b_an_answered_or_deleted_request_or_an_ebook_waiting_for_review_settles_it(): void
    {
        $open = $this->wantedRequest('ReDawn');
        $approved = $this->wantedRequest('Sunreach');
        $declined = $this->wantedRequest('Evershore');
        $deleted = $this->wantedRequest('Skyward');
        $toCheck = $this->wantedRequest('Starsight');
        $grabs = [];
        foreach (['open' => $open, 'approved' => $approved, 'declined' => $declined, 'deleted' => $deleted, 'toCheck' => $toCheck] as $key => $request) {
            $grabs[$key] = $this->grab(['novel_request_id' => $request->id]);
        }
        $approved->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();
        $declined->forceFill(['status' => NovelRequest::STATUS_DECLINED])->save();
        $deleted->delete();
        $toCheck->forceFill(['upload_path' => 'book-uploads/starsight.epub'])->save();

        $this->assertSame(4, $this->settle());
        $this->assertNull($grabs['open']->fresh()->dismissed_at, 'its request still waits: it still needs the owner');
        foreach (['approved', 'declined', 'deleted', 'toCheck'] as $key) {
            $this->assertNotNull($grabs[$key]->fresh()->dismissed_at, $key);
        }
    }

    public function test_b_an_audiobook_request_with_a_file_path_is_not_an_ebook_and_stays_while_pending(): void
    {
        $request = $this->wantedRequest('Sunreach', NovelRequest::MEDIUM_AUDIOBOOK);
        $grab = $this->grab(['kind' => 'audiobook', 'novel_request_id' => $request->id]);
        $request->forceFill(['upload_path' => 'something'])->save();

        $this->assertSame(0, $this->settle());
        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();
        $this->assertSame(1, $this->settle());
        $this->assertNotNull($grab->fresh()->dismissed_at);
    }

    public function test_c_the_books_audiobook_in_the_librarys_language_settles_it_a_foreign_one_does_not(): void
    {
        $book = $this->book();
        $grab = $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id, 'title' => 'Skyward.Audiobook.M4B']);

        $this->audiobook($book, 'de', 'fp-de');
        $this->assertSame(0, $this->settle(), 'a German audiobook is not the one wanted');
        $this->assertNull($grab->fresh()->dismissed_at);

        $this->audiobook($book, 'en', 'fp-en');
        $this->assertSame(1, $this->settle());
        $this->assertNotNull($grab->fresh()->dismissed_at);
    }

    public function test_c_an_audiobook_of_unknown_language_counts_and_a_gone_book_settles_it(): void
    {
        $book = $this->book('Skyward');
        $gone = $this->book('Cytonic');
        $unknown = $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id]);
        $goneGrab = $this->grab(['kind' => 'audiobook', 'novel_id' => $gone->id]);
        $this->audiobook($book, null, 'fp-null');
        Novel::whereKey($gone->id)->delete();

        $this->assertSame(2, $this->settle());
        $this->assertNotNull($unknown->fresh()->dismissed_at);
        $this->assertNotNull($goneGrab->fresh()->dismissed_at);
    }

    public function test_d_a_comic_series_with_no_missing_issue_left_settles_its_grab(): void
    {
        $dune = $this->comicSeries('Dune');
        $this->issue($dune, '1', true);
        $missing = $this->issue($dune, '2', false);
        $grab = $this->grab(['kind' => 'comic', 'novel_id' => $dune->id, 'title' => 'Comics Flood Dune.1985']);

        $this->assertSame(0, $this->settle(), 'issue 2 is still missing');
        $missing->forceFill(['status' => 1])->save();
        $this->assertSame(1, $this->settle());
        $this->assertNotNull($grab->fresh()->dismissed_at);
    }

    public function test_d_a_comic_request_follows_rule_b(): void
    {
        $request = $this->wantedRequest('Saga', Novel::MEDIUM_COMIC);
        $grab = $this->grab(['kind' => 'comic', 'novel_request_id' => $request->id]);
        $this->assertSame(0, $this->settle());

        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();
        $this->assertSame(1, $this->settle());
        $this->assertNotNull($grab->fresh()->dismissed_at);
    }

    public function test_a_standalone_failure_and_one_older_than_a_week_are_left_alone(): void
    {
        $standalone = $this->grab([]);
        $request = $this->wantedRequest();
        $old = $this->grab(['novel_request_id' => $request->id]);
        DownloadGrab::whereKey($old->id)->toBase()->update(['updated_at' => now()->subDays(8)]);
        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();

        $this->assertSame(0, $this->settle());
        $this->assertNull($standalone->fresh()->dismissed_at);
        $this->assertNull($old->fresh()->dismissed_at, 'out of the list already: untouched');
    }

    public function test_settling_changes_nothing_else(): void
    {
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id]);
        DownloadBlock::create(['kind' => 'ebook', 'title' => $grab->title, 'indexer' => 'NZBgeek', 'reason' => 'no ePub', 'grab_id' => $grab->id]);
        $updatedAt = $grab->fresh()->updated_at->toIso8601String();
        $this->travel(5)->minutes();
        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();

        $this->settle();

        $fresh = $grab->fresh();
        $this->assertNotNull($fresh->dismissed_at);
        $this->assertSame('failed', $fresh->status);
        $this->assertSame($updatedAt, $fresh->updated_at->toIso8601String(), 'the History keeps its order');
        $this->assertSame(1, DownloadBlock::count());
    }

    public function test_a_dismissed_grab_put_back_in_play_is_no_longer_dismissed(): void
    {
        $grab = $this->grab([]);
        app(SettledFailures::class)->dismiss($grab);
        $this->assertNotNull($grab->fresh()->dismissed_at);

        $grab = $grab->fresh();
        $grab->forceFill(['status' => DownloadGrab::STATUS_COMPLETED])->save();
        $this->assertNull($grab->fresh()->dismissed_at);
    }

    // ---- The page, the badge, the buttons ----------------------------------------------

    public function test_the_page_lists_only_undismissed_failures_and_the_badge_agrees(): void
    {
        $request = $this->wantedRequest('Sunreach');
        $this->grab(['novel_request_id' => $request->id, 'title' => 'Sunreach.Settled.EPUB']);
        $this->grab(['title' => 'Mystery.Standalone.EPUB']);
        $this->assertBadgeMatchesPage();
        $this->assertSame(2, DownloadController::attentionTotal());
        Cache::put(DownloadController::NAV_ATTENTION_CACHE, 2, 60);

        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();
        $this->get(route('downloads.index', ['tab' => 'attention']))->assertOk()
            ->assertSee('Failed this week')->assertSee('Mystery.Standalone.EPUB')->assertDontSee('Sunreach.Settled.EPUB')
            ->assertSee('Dismiss all')->assertSee('Dismiss the failed download of “Mystery.Standalone.EPUB”', false)
            ->assertSee('Dismissing only hides it here');

        $this->assertBadgeMatchesPage();
        $this->assertSame(1, DownloadController::attentionTotal());
        $this->assertSame(1, Cache::get(DownloadController::NAV_ATTENTION_CACHE));
    }

    public function test_dismiss_one_and_the_history_still_shows_it(): void
    {
        // Failed the real way: logged in the History and blocklisted.
        $grab = $this->grab(['title' => 'Evershore.Failed.EPUB', 'status' => 'downloading'])->fail('There is no ePub in this download.');
        Cache::put(DownloadController::NAV_ATTENTION_CACHE, 1, 60);

        $this->post(route('downloads.grabs.dismiss', $grab->id))
            ->assertRedirect(route('downloads.index', ['tab' => 'attention']))->assertSessionHas('success', 'Dismissed.');

        $this->assertNotNull($grab->fresh()->dismissed_at);
        $this->assertFalse(Cache::has(DownloadController::NAV_ATTENTION_CACHE), 'the badge drops at once');
        $this->assertBadgeMatchesPage();
        $this->assertSame(0, DownloadController::attentionTotal());
        $this->get(route('downloads.index', ['tab' => 'attention']))->assertOk()->assertDontSee('Evershore.Failed.EPUB');
        // The History (its events) and the Queue tab's "Recently finished" keep it.
        $this->get(route('downloads.index', ['tab' => 'history']))->assertOk()->assertSee('Evershore.Failed.EPUB')->assertSee('There is no ePub');
        $this->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->assertSee('Recently finished')->assertSee('Evershore.Failed.EPUB');
        $this->assertSame(1, DownloadBlock::count(), 'its release stays blocklisted');
    }

    public function test_dismissing_a_grab_that_is_not_failed_or_does_not_exist_changes_nothing(): void
    {
        $active = $this->grab(['status' => 'downloading']);
        $this->post(route('downloads.grabs.dismiss', $active->id))
            ->assertRedirect(route('downloads.index', ['tab' => 'attention']))->assertSessionMissing('success');
        $this->assertNull($active->fresh()->dismissed_at);

        $done = $this->grab([]);
        app(SettledFailures::class)->dismiss($done);
        $at = $done->fresh()->dismissed_at;
        $this->travel(1)->hours();
        $this->post(route('downloads.grabs.dismiss', $done->id))->assertRedirect()->assertSessionMissing('success');
        $this->assertEquals($at, $done->fresh()->dismissed_at);

        $this->post(route('downloads.grabs.dismiss', 99999))->assertNotFound();
    }

    public function test_dismiss_all_takes_every_failure_of_the_week_not_only_the_thirty_shown(): void
    {
        for ($i = 0; $i < 35; $i++) {
            $this->grab([]);
        }
        $old = $this->grab([]);
        DownloadGrab::whereKey($old->id)->toBase()->update(['updated_at' => now()->subDays(9)]);
        $active = $this->grab(['status' => 'queued']);
        $this->assertSame(30, DownloadController::attention()['failed']->count());
        $this->assertBadgeMatchesPage();

        $this->post(route('downloads.failed.dismiss'))
            ->assertRedirect(route('downloads.index', ['tab' => 'attention']))->assertSessionHas('success', 'Dismissed 35 failed downloads.');

        $this->assertSame(35, DownloadGrab::whereNotNull('dismissed_at')->count());
        $this->assertNull($old->fresh()->dismissed_at);
        $this->assertNull($active->fresh()->dismissed_at);
        $this->assertSame(0, DownloadController::attention()['failed']->count());
        $this->assertBadgeMatchesPage();
    }

    public function test_a_reader_cannot_dismiss(): void
    {
        $grab = $this->grab([]);
        $this->enableSignIn();

        $this->asSignedIn($this->reader)->post(route('downloads.grabs.dismiss', $grab->id))->assertForbidden();
        $this->asSignedIn($this->reader)->post(route('downloads.failed.dismiss'))->assertForbidden();
        $this->assertNull($grab->fresh()->dismissed_at);
    }

    public function test_the_poll_settles_failures(): void
    {
        $request = $this->wantedRequest();
        $grab = $this->grab(['novel_request_id' => $request->id]);
        $request->forceFill(['status' => NovelRequest::STATUS_APPROVED])->save();

        $this->artisan('downloads:poll')->assertSuccessful();
        $this->assertNotNull($grab->fresh()->dismissed_at);

        // "Check now" as well.
        $other = $this->wantedRequest('ReDawn');
        $second = $this->grab(['novel_request_id' => $other->id]);
        $other->delete();
        $this->post(route('downloads.poll'))->assertRedirect();
        $this->assertNotNull($second->fresh()->dismissed_at);
    }

    public function test_a_settle_that_goes_wrong_never_throws(): void
    {
        \Illuminate\Support\Facades\Schema::table('download_grabs', fn($t) => $t->dropColumn('dismissed_at'));

        $this->assertSame(0, app(SettledFailures::class)->settle());
        $this->assertSame(0, app(DownloadPoller::class)->poll()['failed']);
    }

    public function test_a_failed_grabs_target_is_labelled_by_its_kind(): void
    {
        $dune = $this->comicSeries('Dune');
        $this->issue($dune, '2', false);
        $book = $this->book('Skyward');
        $comicRequest = $this->wantedRequest('Saga', Novel::MEDIUM_COMIC);
        $this->grab(['kind' => 'comic', 'novel_id' => $dune->id, 'title' => 'Comics Flood Dune.1985']);
        $this->grab(['kind' => 'audiobook', 'novel_id' => $book->id, 'title' => 'Skyward.M4B']);
        $this->grab(['kind' => 'comic', 'novel_request_id' => $comicRequest->id, 'title' => 'Saga.001.CBZ']);

        $this->get(route('downloads.index', ['tab' => 'attention']))->assertOk()
            ->assertSee('Missing issues of Dune')->assertDontSee('Audiobook of Dune')
            ->assertSee('Audiobook of Skyward')
            ->assertSee('Comic asked for: Saga')->assertDontSee('Wanted: Saga');
    }
}
