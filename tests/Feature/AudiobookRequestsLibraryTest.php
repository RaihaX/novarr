<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookInbox;
use App\Audiobooks\AudiobookLibrary;
use App\Mail\RequestAvailable;
use App\NovelRequest;
use App\RequestNotification;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Audiobook requests the library already answers (Requests::
 * libraryAudiobooksFor(): the request's title with its series note taken
 * off, the authors not contradicting): the "Asked for" tab's "Already in the
 * library" and "mark ready", and the automatic fulfilment of the sure ones
 * wherever an audiobook is picked up (an import, a duplicate refused by the
 * inbox, a rename, the sweep at the end of every `audiobooks:scan`). Each
 * request is fulfilled and its reader told once.
 */
class AudiobookRequestsLibraryTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const REDAWN_REQUEST = 'ReDawn (Skyward Flight: Novella 2)';
    private const AUTHORS = 'Brandon Sanderson, Janci Patterson';

    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Mail::fake();
        config(['mail.default' => 'smtp', 'novarr.audiobooks.settle_seconds' => 0]);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());
        $this->reader = $this->makeReader();
        $this->reader->forceFill(['email' => 'sam@example.test'])->save();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Helpers -----------------------------------------------------------------

    private function ask(string $title, ?string $author): NovelRequest
    {
        return NovelRequest::create([
            'user_id' => $this->reader->id,
            'medium' => NovelRequest::MEDIUM_AUDIOBOOK,
            'title' => $title,
            'normalized_title' => \App\Services\Discover::normalizeName($title),
            'author' => $author,
            'status' => NovelRequest::STATUS_PENDING,
            'candidates' => [],
        ]);
    }

    private function audiobook(string $title, ?string $author, array $extra = []): Audiobook
    {
        return Audiobook::create($extra + [
            'title' => $title, 'author' => $author, 'fingerprint' => sha1($title . uniqid()), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    private function drop(string $name, array $tags, string $salt = ''): void
    {
        file_put_contents(AudiobookLibrary::inbox() . '/' . $name, FakeAudioProbe::audioFile(600000, $tags, [], false, $salt ?: $name));
    }

    /** The reader's "ready to listen" feed items for the request. */
    private function toldReady(NovelRequest $request): int
    {
        return RequestNotification::where('novel_request_id', $request->id)->where('user_id', $this->reader->id)->where('kind', 'request_available')->count();
    }

    private function assertFulfilledWith(NovelRequest $request, Audiobook $audiobook): void
    {
        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_AVAILABLE, $request->displayStatus());
        $this->assertSame($audiobook->id, $request->audiobook_id);
        $this->assertSame(1, $this->toldReady($request), 'its reader told once');
        Mail::assertSent(RequestAvailable::class, 1);
    }

    // --- The matching rule --------------------------------------------------------

    public function test_the_production_case_is_closed_by_the_first_scan_and_only_once(): void
    {
        // The library has had the audiobook all along; the request stayed "Asked for".
        $redawn = $this->audiobook('ReDawn', self::AUTHORS, ['series' => 'Skyward Flight', 'series_index' => 2]);
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);
        $this->assertTrue($request->fresh()->isPending());

        $match = app(Requests::class)->libraryAudiobooksFor([$request]);
        $this->assertSame([$redawn->id, true], [$match[$request->id]['audiobook']->id, $match[$request->id]['sure']]);

        $this->artisan('audiobooks:scan')->expectsOutputToContain('Fulfilled 1 audiobook request from the library.')->assertSuccessful();
        $this->assertFulfilledWith($request, $redawn);

        // The next scan does nothing more.
        $this->artisan('audiobooks:scan')->doesntExpectOutputToContain('Fulfilled')->assertSuccessful();
        $this->assertSame(1, $this->toldReady($request));
        Mail::assertSent(RequestAvailable::class, 1);
        $this->assertSame(0, app(Requests::class)->fulfilFromLibrary());
    }

    public function test_an_import_of_the_title_fulfils_it(): void
    {
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);
        $this->drop('ReDawn.m4b', ['title' => 'ReDawn', 'artist' => self::AUTHORS]);

        $this->assertSame(1, app(AudiobookInbox::class)->scan()['imported']);

        $this->assertFulfilledWith($request, Audiobook::sole());
    }

    public function test_an_entry_refused_as_already_in_the_library_fulfils_it_with_the_one_there(): void
    {
        $this->drop('ReDawn.m4b', ['title' => 'ReDawn', 'artist' => self::AUTHORS], 'same-bytes');
        app(AudiobookInbox::class)->scan();
        $existing = Audiobook::sole();
        // Asked for after it arrived (nothing fulfils it yet without the sweep)…
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);
        $this->assertTrue($request->fresh()->isPending());

        // …so the owner drops the same files in again: refused, and the request closed.
        $this->drop('ReDawn again.m4b', ['title' => 'ReDawn', 'artist' => self::AUTHORS], 'same-bytes');
        $counts = app(AudiobookInbox::class)->scan();

        $this->assertSame([0, 1], [$counts['imported'], $counts['failed']]);
        $this->assertSame(1, Audiobook::count());
        $this->assertFulfilledWith($request, $existing);
    }

    public function test_a_rename_that_makes_it_the_title_fulfils_it(): void
    {
        $tape = $this->audiobook('ReDawn: Skyward Flight, Novella 2 (Unabridged)', self::AUTHORS);
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);
        $this->assertTrue($request->fresh()->isPending());

        // Named the library's way (Look up on Audible, library:titles): now it is the title.
        $tape->forceFill(['title' => 'ReDawn', 'original_title' => $tape->title])->save();

        $this->assertFulfilledWith($request, $tape->fresh());
    }

    public function test_the_same_title_by_a_contradicting_author_is_not_a_match(): void
    {
        $this->audiobook('ReDawn', 'Someone Else');
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);

        $this->assertSame([], app(Requests::class)->libraryAudiobooksFor([$request]));
        $this->artisan('audiobooks:scan')->assertSuccessful();
        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame(0, $this->toldReady($request));
    }

    public function test_a_request_without_an_author_is_offered_but_never_fulfilled_by_itself(): void
    {
        $request = $this->ask(self::REDAWN_REQUEST, null);
        $redawn = $this->audiobook('ReDawn', self::AUTHORS);

        $match = app(Requests::class)->libraryAudiobooksFor([$request]);
        $this->assertSame([$redawn->id, false], [$match[$request->id]['audiobook']->id, $match[$request->id]['sure']]);
        $this->artisan('audiobooks:scan')->assertSuccessful();
        $this->assertTrue($request->fresh()->isPending(), 'not sure: left for the owner');
        $this->assertSame(0, $this->toldReady($request));
    }

    public function test_an_audiobook_without_an_author_or_two_of_the_title_are_not_sure(): void
    {
        $request = $this->ask(self::REDAWN_REQUEST, self::AUTHORS);
        $first = $this->audiobook('ReDawn', null);
        $this->assertTrue($request->fresh()->isPending(), 'no author on the audiobook: not sure');
        $this->audiobook('ReDawn', 'Brandon Sanderson');
        $this->assertTrue($request->fresh()->isPending(), 'two of the title: not sure');

        $match = app(Requests::class)->libraryAudiobooksFor([$request]);
        $this->assertSame([$first->id, false], [$match[$request->id]['audiobook']->id, $match[$request->id]['sure']], 'the oldest is offered');
        $this->assertSame(0, app(Requests::class)->fulfilFromLibrary());
    }

    public function test_an_audiobook_of_the_book_the_request_is_tied_to_is_offered(): void
    {
        $book = \App\Novel::create([
            'name' => 'Skyward', 'author' => 'Brandon Sanderson', 'status' => 1, 'group_id' => 1,
            'medium' => \App\Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/skyward',
        ]);
        $request = $this->ask('Skyward (Unabridged audiobook)', 'Brandon Sanderson');
        $request->forceFill(['novel_id' => $book->id])->save();
        $tape = $this->audiobook('Tape One', 'Brandon Sanderson', ['novel_id' => $book->id]);

        $match = app(Requests::class)->libraryAudiobooksFor([$request->fresh()]);
        $this->assertSame([$tape->id, false], [$match[$request->id]['audiobook']->id, $match[$request->id]['sure']], 'tied by its book, not its title: the owner decides');
    }

    // --- The Asked for tab ----------------------------------------------------------

    public function test_the_row_offers_the_audiobook_and_mark_ready_fulfils_and_tells_once(): void
    {
        $request = $this->ask(self::REDAWN_REQUEST, null);
        $redawn = $this->audiobook('ReDawn', self::AUTHORS);
        $other = $this->ask('Nothing Like It', 'Nobody');

        $html = $this->get(route('audiobooks.manage', ['tab' => 'asked']))->assertOk()->getContent();
        $this->assertStringContainsString('Already in the library: <a href="' . e(route('audiobooks.show', $redawn->id)) . '">ReDawn</a>', $html);
        $this->assertStringContainsString('data-in-library="' . $redawn->id . '"', $html);
        $this->assertStringContainsString('action="' . e(route('audiobooks.manage.request_ready', $request->id)) . '"', $html);
        $this->assertStringContainsString('<input type="hidden" name="audiobook_id" value="' . $redawn->id . '">', $html);
        $this->assertStringContainsString('It’s in the library: mark ready', $html);
        $this->assertStringNotContainsString(e(route('audiobooks.manage.request_ready', $other->id)), $html, 'nothing offered for a title the library lacks');

        $this->post(route('audiobooks.manage.request_ready', $request->id), ['audiobook_id' => $redawn->id])
            ->assertRedirect(route('audiobooks.manage', ['tab' => 'asked']))
            ->assertSessionHas('success', '“' . self::REDAWN_REQUEST . '” is ready: its readers have been told.');
        $this->assertFulfilledWith($request, $redawn);
        $this->assertSame($this->owner()->id, $request->fresh()->decided_by);

        // Again (a double click): refused, nobody told twice.
        $this->post(route('audiobooks.manage.request_ready', $request->id), ['audiobook_id' => $redawn->id])
            ->assertRedirect(route('audiobooks.manage', ['tab' => 'asked']))->assertSessionHas('error');
        $this->assertSame(1, $this->toldReady($request));
        Mail::assertSent(RequestAvailable::class, 1);

        // No longer asked for: gone from the tab.
        $this->get(route('audiobooks.manage', ['tab' => 'asked']))->assertOk()->assertDontSee('mark ready');
    }

    public function test_mark_ready_refuses_what_is_not_there(): void
    {
        $request = $this->ask(self::REDAWN_REQUEST, null);
        $this->post(route('audiobooks.manage.request_ready', $request->id), ['audiobook_id' => 999999])->assertSessionHas('error', 'That audiobook is not in the library.');
        $this->post(route('audiobooks.manage.request_ready', 999999), ['audiobook_id' => 1])->assertSessionHas('error', 'That request is no longer there.');
        $this->post(route('audiobooks.manage.request_ready', $request->id), [])->assertSessionHasErrors('audiobook_id');
        $this->assertTrue($request->fresh()->isPending());
    }
}
