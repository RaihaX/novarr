<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\DownloadBlock;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\DownloadProfile;
use App\Downloads\Downloads;
use App\Downloads\ReleaseRanking;
use App\Downloads\WantedList;
use App\Mail\RequestAvailable;
use App\Novel;
use App\NovelRequest;
use App\RequestNotification;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * An audiobook in another language than the library's (App\Audiobooks\
 * AudiobookLanguage, ForeignAudiobooks) satisfies nothing: it fulfils no
 * request, is never offered for one, and the book's audiobook stays wanted;
 * a grab that brought one is noted and its release blocklisted. The owner
 * can set the language by hand; `audiobooks:languages` cleans up what is
 * here. The production case: "Starsight" grabbed as the German edition.
 */
class AudiobookForeignLanguageTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const RELEASE = 'Brandon Sanderson - Claim the Stars 2 - Starsight (ungekrzt)';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\SearchWanted::class]);
        config([
            'mail.default' => 'smtp', 'novarr.audiobooks.settle_seconds' => 0, 'novarr.audiobooks.sources' => '',
            'novarr.downloads.language' => 'en', 'novarr.downloads.auto_search' => false,
        ]);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    private function book(string $name = 'Starsight', string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audiobook(string $title, array $extra = []): Audiobook
    {
        // forceFill: the language columns are not mass assignable.
        return tap(new Audiobook(), fn(Audiobook $a) => $a->forceFill($extra + [
            'title' => $title, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid()), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(),
        ])->save());
    }

    private function ask(string $title, ?string $author = 'Brandon Sanderson'): NovelRequest
    {
        $reader = $this->makeReader('r' . uniqid(), 'Sam');
        $reader->forceFill(['email' => 'sam@example.test'])->save();

        return NovelRequest::create([
            'user_id' => $reader->id, 'medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'title' => $title, 'author' => $author,
            'normalized_title' => \App\Services\Discover::normalizeName($title), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    private function grab(array $extra = []): DownloadGrab
    {
        return DownloadGrab::create($extra + [
            'kind' => 'audiobook', 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '7', 'title' => self::RELEASE,
            'indexer' => 'NZBgeek', 'size' => 400_000_000, 'status' => DownloadGrab::STATUS_COMPLETED, 'completed_at' => now(), 'progress_at' => now(),
        ]);
    }

    private function bookWant(Novel $book): ?DownloadWanted
    {
        return DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_id', $book->id)->whereNull('novel_request_id')->first();
    }

    // --- The release ranking -----------------------------------------------------------

    public function test_the_real_release_name_warns_in_german_and_is_not_grabbed_by_itself(): void
    {
        $wanted = ['kind' => DownloadGrab::KIND_AUDIOBOOK, 'title' => 'Starsight', 'author' => 'Brandon Sanderson', 'language' => 'en'];
        $scored = ReleaseRanking::score(['title' => self::RELEASE, 'size' => 400_000_000, 'protocol' => 'usenet'], $wanted);

        $this->assertContains('in German', $scored['warnings']);
        $this->assertStringContainsString('in German', (string) DownloadProfile::refusal($scored, DownloadGrab::KIND_AUDIOBOOK, $wanted, [], true));
        // The English edition is not refused for its language.
        $english = ReleaseRanking::score(['title' => 'Brandon Sanderson - Skyward 2 - Starsight (Unabridged)', 'size' => 400_000_000, 'protocol' => 'usenet'], $wanted);
        $this->assertNotContains('in German', $english['warnings']);
    }

    // --- A grab that turns out foreign ---------------------------------------------------

    public function test_a_grab_imported_in_german_keeps_the_audiobook_and_looks_for_the_english_one(): void
    {
        $book = $this->book();
        app(WantedList::class)->monitorAudiobook($book);
        $request = $this->ask('Starsight');
        $grab = $this->grab(['novel_id' => $book->id, 'novel_request_id' => $request->id, 'completed_path' => self::RELEASE . '.m4b']);
        file_put_contents(AudiobookLibrary::inbox() . '/' . self::RELEASE . '.m4b', FakeAudioProbe::audioFile(600000, ['title' => 'Starsight (ungekürzt)', 'artist' => 'Brandon Sanderson'], [], false, 'de'));

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $audiobook = Audiobook::sole();
        $this->assertSame(['de', 'name', $book->id], [$audiobook->language, $audiobook->language_source, $audiobook->novel_id], 'kept, marked, on its book');
        // The request is not fulfilled, nobody told.
        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame(0, RequestNotification::where('kind', 'request_available')->count());
        Mail::assertNotSent(RequestAvailable::class);
        // The grab says so, its release is blocklisted.
        $grab->refresh();
        $this->assertSame([DownloadGrab::STATUS_IMPORTED, 'in German, still looking for the English one'], [$grab->status, $grab->error]);
        $this->assertSame('Imported: in German, still looking for the English one', Downloads::statusLine($grab));
        $this->assertSame(1, DownloadBlock::where('title', self::RELEASE)->where('indexer', 'NZBgeek')->count());
        // Still wanted: the request's row, searched again.
        $row = DownloadWanted::where('novel_request_id', $request->id)->sole();
        $this->assertTrue((bool) $row->monitored);
        $this->assertTrue($row->next_search_at->lte(now()));
        $this->assertTrue(WantedList::bookHasAudiobook($book->id) === false);
        // Not offered for the request either.
        $this->assertSame([], app(Requests::class)->libraryAudiobooksFor([$request->fresh()]));
        $this->assertSame(0, app(Requests::class)->fulfilFromLibrary());
    }

    public function test_a_book_with_no_edition_in_the_librarys_language_is_not_wanted_again(): void
    {
        config(['novarr.audiobooks.sources' => ['audible'], 'novarr.audiobooks.audible_region' => 'us', 'novarr.audiobooks.audible_fallback_regions' => []]);
        $german = ['asin' => 'B000000001', 'title' => 'Starsight', 'authors' => [['name' => 'Brandon Sanderson']], 'language' => 'german'];
        $products = [$german];
        \Illuminate\Support\Facades\Http::fake(function () use (&$products) {
            return \Illuminate\Support\Facades\Http::response(['products' => $products]);
        });
        $book = $this->book();
        $audiobook = $this->audiobook('Starsight', ['novel_id' => $book->id, 'language' => 'de', 'language_source' => 'name']);

        app(\App\Audiobooks\ForeignAudiobooks::class)->consequences($audiobook);
        $this->assertNull($this->bookWant($book), 'Audible lists the German one only: nothing to look for');
        \Illuminate\Support\Facades\Http::assertSentCount(1);

        // Once there is an English one, it is wanted.
        Cache::flush();
        $products = [$german, ['asin' => 'B000000002', 'language' => 'english'] + $german];
        app(\App\Audiobooks\ForeignAudiobooks::class)->consequences($audiobook);
        $this->assertNotNull($this->bookWant($book));
    }

    public function test_a_foreign_audiobook_fulfils_no_request_and_cannot_be_chosen_for_one(): void
    {
        $request = $this->ask('ReDawn (Skyward Flight: Novella 2)', 'Brandon Sanderson, Janci Patterson');
        $german = $this->audiobook('ReDawn', ['author' => 'Brandon Sanderson, Janci Patterson', 'language' => 'de', 'language_source' => 'name']);

        $this->assertTrue($request->fresh()->isPending(), 'its save fulfils nothing');
        $this->assertSame([], app(Requests::class)->libraryAudiobooksFor([$request]));
        $this->artisan('audiobooks:scan')->assertSuccessful();
        $this->assertTrue($request->fresh()->isPending());
        $this->get(route('audiobooks.manage', ['tab' => 'asked']))->assertOk()->assertDontSee('mark ready');
        $this->post(route('audiobooks.manage.request_ready', $request->id), ['audiobook_id' => $german->id])
            ->assertSessionHas('error', 'That audiobook is in German: it does not answer this request.');
        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame(0, RequestNotification::where('kind', 'request_available')->count());

        // An English one of the title does.
        $english = $this->audiobook('ReDawn', ['author' => 'Brandon Sanderson, Janci Patterson', 'language' => 'en']);
        $this->assertSame($english->id, $request->fresh()->audiobook_id);
    }

    public function test_a_books_audiobooks_name_the_foreign_one_and_listen_opens_the_librarys_language(): void
    {
        $book = $this->book('Starsight');
        // The German one sorts first (listening order: title), as it must not decide.
        $german = $this->audiobook('Starsight (Deutsch)', ['novel_id' => $book->id, 'language' => 'de', 'language_source' => 'name', 'duration_ms' => 100]);
        $english = $this->audiobook('Starsight (unabridged)', ['novel_id' => $book->id, 'language' => 'en', 'duration_ms' => 200]);
        AudiobookLibrary::forgetNovelMap();

        $token = $this->tokenFor($this->owner());
        $summary = collect($this->asToken($token)->getJson('/api/v1/novels?medium=book')->assertOk()->json('novels'))->firstWhere('id', $book->id);
        $this->assertSame(['id' => $english->id, 'duration_ms' => 200], $summary['audiobook'], 'Listen opens the English one');
        // Both are tagged: the German one, and the English one beside it (AudiobookLanguage::tag()).
        $this->assertSame([[$german->id, 'German'], [$english->id, 'English']], array_map(fn($a) => [$a['id'], $a['foreign_language']], $summary['audiobooks']));

        // Only a German one: it is the book's audiobook all the same.
        $english->delete();
        AudiobookLibrary::forgetNovelMap();
        $summary = collect($this->asToken($token)->getJson('/api/v1/novels?medium=book')->assertOk()->json('novels'))->firstWhere('id', $book->id);
        $this->assertSame($german->id, $summary['audiobook']['id']);
    }

    // --- The owner's choice ------------------------------------------------------------

    public function test_the_owner_sets_the_language_and_the_wants_follow(): void
    {
        $book = $this->book();
        $audiobook = $this->audiobook('Starsight', ['novel_id' => $book->id]);
        $this->assertNull($this->bookWant($book), 'the book has its audiobook');

        $this->post(route('audiobooks.manage.language', $audiobook->id), ['language' => 'de'])
            ->assertRedirect(route('audiobooks.show', $audiobook->id))
            ->assertSessionHas('success', '“Starsight” is in German, still looking for the English one.');
        $this->assertSame(['de', 'manual'], [$audiobook->fresh()->language, $audiobook->fresh()->language_source]);
        $this->assertNotNull($this->bookWant($book), 'the book\'s audiobook is wanted again');
        $this->assertSame($book->id, $audiobook->fresh()->novel_id, 'still on its book');

        // Detection never overrides the owner.
        $this->artisan('audiobooks:languages', ['--apply' => true])->assertSuccessful();
        $this->assertSame('manual', $audiobook->fresh()->language_source);

        // Back to English: it is the book's audiobook again, and answers a request.
        $request = $this->ask('Starsight');
        $this->assertTrue($request->fresh()->isPending());
        $this->post(route('audiobooks.manage.language', $audiobook->id), ['language' => 'en'])->assertSessionHas('success', '“Starsight” is in English.');
        $this->assertNull($this->bookWant($book));
        $this->assertSame($audiobook->id, $request->fresh()->audiobook_id);

        // Unknown counts as the library's; a bad value is refused.
        $this->post(route('audiobooks.manage.language', $audiobook->id), ['language' => ''])->assertSessionHas('success', "“Starsight” is in an unknown language: it counts as the library's.");
        $this->assertSame([null, null], [$audiobook->fresh()->language, $audiobook->fresh()->language_source]);
        $this->post(route('audiobooks.manage.language', $audiobook->id), ['language' => 'xx'])->assertSessionHasErrors('language');
    }

    public function test_a_foreign_one_is_badged_and_the_owner_has_the_language_form(): void
    {
        $german = $this->audiobook('Starsight (ungekürzt)', ['language' => 'de', 'language_source' => 'name']);
        $english = $this->audiobook('Skyward', ['language' => 'en']);
        $badge = '<span class="ab-lang" data-ab-language="de"';

        $grid = $this->get(route('audiobooks.index', ['view' => 'grid']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($grid, $badge), 'the German one only');
        $this->assertStringNotContainsString('data-ab-language="en"', $grid);
        $this->assertSame(1, substr_count($this->get(route('audiobooks.index', ['view' => 'table']))->assertOk()->getContent(), $badge));

        $page = $this->get(route('audiobooks.show', $german->id))->assertOk()->getContent();
        $this->assertStringContainsString($badge, $page);
        $this->assertStringContainsString('action="' . e(route('audiobooks.manage.language', $german->id)) . '"', $page);
        $this->assertStringContainsString('<option value="de" selected>German</option>', $page);
        $this->assertStringContainsString('Found from its name', $page);
        $this->assertStringNotContainsString($badge, $this->get(route('audiobooks.show', $english->id))->getContent());

        // The API: language, then its name when it is not the library's (the apps' tag), before the catalogue links.
        $token = $this->tokenFor($this->owner());
        $detail = $this->asToken($token)->getJson("/api/v1/audiobooks/{$german->id}")->assertOk()->json('audiobook');
        $this->assertSame(['language', 'foreign_language', 'catalogue_links'], array_slice(array_keys($detail), -3));
        $this->assertSame('de', $detail['language']);
        $this->assertSame('German', $detail['foreign_language']);
        $english = $this->asToken($token)->getJson("/api/v1/audiobooks/{$english->id}")->assertOk()->json('audiobook');
        $this->assertNull($english['foreign_language'], 'the library\'s language has no tag');
        $list = collect($this->asToken($token)->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
        $this->assertSame('German', $list[$german->id]['foreign_language']);
        $this->assertNull($list[$english['id']]['foreign_language']);
    }

    // --- The clean-up ------------------------------------------------------------------

    public function test_the_clean_up_marks_the_real_case_and_wants_the_english_one_again(): void
    {
        // As on production: grabbed for the monitored book, imported, the want gone.
        $book = $this->book();
        $audiobook = $this->audiobook('Starsight (ungekürzt)', ['novel_id' => $book->id, 'source_name' => self::RELEASE, 'year' => 2022, 'chapters_source' => 'files']);
        $grab = $this->grab(['novel_id' => $book->id, 'status' => DownloadGrab::STATUS_IMPORTED, 'imported_type' => DownloadGrab::IMPORTED_AUDIOBOOK, 'imported_id' => $audiobook->id]);
        $reader = $this->ask('Starsight');
        $english = $this->audiobook('Skyward', ['language' => null]);
        $this->assertNull($this->bookWant($book));
        $this->assertNull($audiobook->fresh()->language);

        // A dry run says what it would do and writes nothing.
        $this->artisan('audiobooks:languages')
            ->expectsOutput("#{$audiobook->id} Starsight (ungekürzt): German, from its name")
            ->expectsOutputToContain('1 audiobook in another language than the library\'s, 0 in its language, 1 unknown. Nothing was written')
            ->assertSuccessful();
        $this->assertNull($audiobook->fresh()->language);
        $this->assertSame(0, DownloadBlock::count());

        $this->artisan('audiobooks:languages', ['--apply' => true])
            ->expectsOutput("#{$audiobook->id} Starsight (ungekürzt): German, from its name")
            ->expectsOutputToContain('Stored; the wants of the other-language ones are open again.')
            ->assertSuccessful();

        $this->assertSame(['de', 'name'], [$audiobook->fresh()->language, $audiobook->fresh()->language_source]);
        $this->assertNull($english->fresh()->language, 'nothing found: left unknown');
        $want = $this->bookWant($book);
        $this->assertNotNull($want, 'the book\'s audiobook is wanted again');
        $this->assertTrue((bool) $want->monitored);
        $this->assertSame(1, DownloadBlock::where('title', self::RELEASE)->count(), 'the bad release is blocklisted');
        $this->assertSame('in German, still looking for the English one', $grab->fresh()->error);
        $this->assertTrue($reader->fresh()->isPending(), 'a reader\'s request stays pending');

        // Again: nothing more.
        $this->artisan('audiobooks:languages', ['--apply' => true])->expectsOutputToContain('0 audiobooks in another language')->assertSuccessful();
        $this->assertSame(1, DownloadBlock::count());
        $this->assertSame(1, DownloadWanted::where('novel_id', $book->id)->whereNull('novel_request_id')->count());
    }
}
