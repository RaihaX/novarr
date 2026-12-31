<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookMatcher;
use App\Books\BookLibrary;
use App\Books\BookUploads;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\RequestRefused;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * "Ask for the ebook" on the match page of an audiobook whose book the
 * library does not have (Requests::createBookForAudiobook()): a wanted-book
 * request the audiobook waits on (book_request_id), matched to its book when
 * that request is approved with one; released when the request is declined,
 * cancelled or deleted. And the re-check of unmatched audiobooks when a book
 * is added (AudiobookMatcher::recheckFor(), from BookLibrary::import()).
 * Sign-in is off unless a test turns it on: everyone is the owner.
 */
class AudiobookAskEbookTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private string $booksDir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config([
            'novarr.books.path' => $this->booksDir,
            // Searching set up, so a wanted book goes on the wanted list (not searched: no auto search).
            'novarr.prowlarr.url' => 'http://prowlarr.test', 'novarr.prowlarr.api_key' => 'k',
            'novarr.downloads.auto_search' => false,
        ]);
        Http::fake([
            'www.googleapis.com/*' => Http::response(['items' => []]),
            'openlibrary.org/*' => Http::response(['docs' => []]),
            '*' => Http::response([], 404),
        ]);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    private function audiobook(string $title = 'The Hidden Garden (Unabridged)', ?string $author = 'Ada Wren', string $status = Audiobook::STATUS_UNMATCHED): Audiobook
    {
        return Audiobook::create([
            'title' => $title, 'author' => $author, 'description' => 'Read by someone.', 'fingerprint' => sha1($title . uniqid()), 'status' => $status,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(), 'source_name' => $title . '.m4b',
            'match_note' => $status === Audiobook::STATUS_UNMATCHED ? AudiobookMatcher::NOTE_NO_BOOK : null,
        ]);
    }

    private function book(string $name = 'The Hidden Garden', ?string $author = 'Ada Wren'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . $author),
        ]);
    }

    private function ask(Audiobook $audiobook, array $form = [])
    {
        return $this->post(route('audiobooks.manage.ask_ebook', $audiobook->id), $form);
    }

    private function requests(): Requests
    {
        return app(Requests::class);
    }

    // --- Asking -------------------------------------------------------------------

    public function test_asking_makes_a_wanted_book_request_the_audiobook_waits_on(): void
    {
        $audiobook = $this->audiobook();

        $this->ask($audiobook)
            ->assertRedirect(route('audiobooks.manage', ['for' => $audiobook->id]))
            ->assertSessionHas('success', 'Asked for the ebook of “The Hidden Garden”. The audiobook is matched to it when it arrives.');

        $request = NovelRequest::sole();
        $this->assertSame(Novel::MEDIUM_BOOK, $request->medium);
        $this->assertTrue($request->isPending());
        $this->assertTrue($request->isWantedBook());
        $this->assertSame('The Hidden Garden', $request->title);
        $this->assertSame('Ada Wren', $request->author);
        $this->assertSame(Requests::AUDIOBOOK_EBOOK_NOTE, $request->note);
        $this->assertSame('Read by someone.', $request->description);
        $this->assertSame((int) $this->owner()->id, (int) $request->user_id);
        // On the wanted list, as any wanted book.
        $this->assertTrue(DownloadWanted::where('kind', DownloadGrab::KIND_EBOOK)->where('novel_request_id', $request->id)->exists());

        $audiobook->refresh();
        $this->assertSame((int) $request->id, $audiobook->book_request_id);
        $this->assertSame((int) $request->id, (int) $audiobook->bookRequest->id);
        // Still unmatched, its note as it was.
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $audiobook->status);
        $this->assertSame(AudiobookMatcher::NOTE_NO_BOOK, $audiobook->match_note);
    }

    public function test_the_title_and_author_from_the_form_are_used(): void
    {
        $audiobook = $this->audiobook();

        $this->ask($audiobook, ['title' => '  The Hidden Garden: A Novel ', 'author' => 'A. Wren'])->assertSessionHas('success');

        $request = NovelRequest::sole();
        $this->assertSame('The Hidden Garden: A Novel', $request->title);
        $this->assertSame('A. Wren', $request->author);

        // Too long: refused by validation, nothing made.
        $other = $this->audiobook('Another One');
        $this->ask($other, ['title' => str_repeat('x', 256)])->assertSessionHasErrors('title');
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_guests_and_readers_are_refused_as_for_matching(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $audiobook = $this->audiobook();

        $this->asSignedIn($reader)->post(route('audiobooks.manage.match', $audiobook->id), ['standalone' => 1])->assertForbidden();
        $this->asSignedIn($reader)->post(route('audiobooks.manage.ask_ebook', $audiobook->id))->assertForbidden();
        $guestMatch = $this->asNobody()->post(route('audiobooks.manage.match', $audiobook->id), ['standalone' => 1]);
        $guestAsk = $this->asNobody()->post(route('audiobooks.manage.ask_ebook', $audiobook->id));
        // A guest: the same answer as matching gets (sent to sign in).
        $this->assertSame($guestMatch->getStatusCode(), $guestAsk->getStatusCode());
        $this->assertSame($guestMatch->headers->get('Location'), $guestAsk->headers->get('Location'));

        $this->assertSame(0, NovelRequest::count());
        $this->assertNull($audiobook->fresh()->book_request_id);
    }

    public function test_an_audiobook_with_a_book_or_already_waiting_is_refused(): void
    {
        $book = $this->book();
        $matched = $this->audiobook('Matched', 'Ada Wren', Audiobook::STATUS_READY);
        $matched->forceFill(['novel_id' => $book->id])->save();

        $this->ask($matched)->assertRedirect(route('audiobooks.manage', ['for' => $matched->id]))->assertSessionHas('error');
        $this->assertSame(0, NovelRequest::count());

        $waiting = $this->audiobook('The Lost Key');
        $this->ask($waiting)->assertSessionHas('success');
        $this->ask($waiting, ['title' => 'Something Else'])->assertSessionHas('error', 'The ebook of “The Lost Key” was asked for already.');
        $this->assertSame(1, NovelRequest::count());

        try {
            $this->requests()->createBookForAudiobook($this->owner(), $matched->fresh());
            $this->fail('An audiobook with a book is refused.');
        } catch (RequestRefused $e) {
            $this->assertSame('not_unmatched', $e->errorCode);
            $this->assertSame(409, $e->status);
        }
    }

    public function test_the_library_has_the_book_nothing_is_asked_and_the_search_shows_it(): void
    {
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        $audiobook = $this->audiobook();

        $this->ask($audiobook)
            ->assertRedirect(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'The Hidden Garden', 'author' => 'Ada Wren']))
            ->assertSessionHas('error', 'The library has “The Hidden Garden” already: if it is this audiobook\'s book, choose “It’s this one”.');

        $this->assertSame(0, NovelRequest::count());
        $this->assertNull($audiobook->fresh()->book_request_id);
        $this->assertNull($audiobook->fresh()->novel_id);
        $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'The Hidden Garden']))->assertOk()->assertSee($book->name);
    }

    public function test_someone_elses_request_is_joined_and_the_own_one_waited_on(): void
    {
        $reader = $this->makeReader();
        $theirs = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'The Hidden Garden',
            'normalized_title' => \App\Services\Discover::normalizeName('The Hidden Garden'), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $audiobook = $this->audiobook();

        $this->ask($audiobook)->assertSessionHas('success', '“The Hidden Garden” was already asked for. The audiobook is matched to it when it arrives.');
        $this->assertSame(1, NovelRequest::count());
        $this->assertSame((int) $theirs->id, $audiobook->fresh()->book_request_id);
        $this->assertTrue($theirs->isFollowedBy((int) $this->owner()->id));

        // The owner's own pending request for the title: the audiobook waits on it too.
        $mine = NovelRequest::create([
            'user_id' => $this->owner()->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'The Lost Key',
            'normalized_title' => \App\Services\Discover::normalizeName('The Lost Key'), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $other = $this->audiobook('The Lost Key');
        $made = $this->requests()->createBookForAudiobook($this->owner(), $other);
        $this->assertTrue($made['joined']);
        $this->assertSame((int) $mine->id, (int) $made['request']->id);
        $this->assertSame((int) $mine->id, $other->fresh()->book_request_id);
    }

    // --- The book arrives -------------------------------------------------------------

    public function test_approving_the_request_with_a_book_matches_the_audiobook(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $book = $this->book('The Hidden Garden', 'Ada Wren');

        $this->requests()->approve($request, $this->owner(), ['novel_id' => $book->id]);

        $audiobook->refresh();
        $this->assertSame((int) $book->id, $audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        $this->assertNull($audiobook->match_note);
        $this->assertNull($audiobook->book_request_id);
    }

    public function test_a_book_that_has_an_audiobook_leaves_it_unmatched_with_a_note(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        $this->audiobook('The Hidden Garden, another reading', 'Ada Wren', Audiobook::STATUS_READY)->forceFill(['novel_id' => $book->id])->save();

        $this->requests()->approve($request, $this->owner(), ['novel_id' => $book->id]);

        $audiobook->refresh();
        $this->assertNull($audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $audiobook->status);
        $this->assertSame(AudiobookMatcher::NOTE_ALREADY_LINKED, $audiobook->match_note);
        $this->assertNull($audiobook->book_request_id);
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->fresh()->status);
    }

    public function test_one_left_standalone_meanwhile_keeps_that_choice_when_the_book_has_an_audiobook(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        // The owner pressed "Leave it standalone" while the ebook was being looked for.
        $audiobook->forceFill(['status' => Audiobook::STATUS_READY, 'match_note' => null])->save();
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        $this->audiobook('The Hidden Garden, another reading', 'Ada Wren', Audiobook::STATUS_READY)->forceFill(['novel_id' => $book->id])->save();

        $this->requests()->approve($request, $this->owner(), ['novel_id' => $book->id]);

        $audiobook->refresh();
        $this->assertNull($audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        $this->assertNull($audiobook->match_note);
        $this->assertNull($audiobook->book_request_id);
    }

    public function test_a_matcher_failure_does_not_fail_the_approval(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $book = $this->book();
        $this->app->instance(AudiobookMatcher::class, new class extends AudiobookMatcher {
            public function match(Audiobook $audiobook, ?int $novelId): ?string
            {
                throw new \RuntimeException('the matcher broke');
            }
        });

        $result = $this->requests()->approve($request, $this->owner(), ['novel_id' => $book->id]);

        $this->assertSame(NovelRequest::STATUS_APPROVED, $result['request']->status);
        $this->assertNull($audiobook->fresh()->novel_id);
        $this->assertNull($audiobook->fresh()->book_request_id);
    }

    public function test_the_uploaded_epub_approved_on_the_review_page_matches_it(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $uploads = app(BookUploads::class);
        $uploads->attach($request->fresh(), EpubBuilder::epub3(['title' => 'The Hidden Garden', 'author' => 'Ada Wren', 'isbn' => null]), 'garden.epub');

        $novel = $uploads->approve($request->fresh(), $this->owner(), ['title' => 'The Hidden Garden', 'author' => 'Ada Wren']);

        $audiobook->refresh();
        $this->assertSame((int) $novel->id, $audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        $this->assertNull($audiobook->book_request_id);
    }

    public function test_using_the_librarys_book_on_the_review_page_matches_it(): void
    {
        $audiobook = $this->audiobook('Garden Tales');
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        // The book reached the library another way, under another title.
        $book = $this->book('Tales of the Garden', 'Ada Wren');

        app(BookUploads::class)->useExisting($request->fresh(), $this->owner(), $book);

        $audiobook->refresh();
        $this->assertSame((int) $book->id, $audiobook->novel_id);
        $this->assertNull($audiobook->book_request_id);
    }

    // --- Another book by the same author among the request's candidates -----------------

    private const SULLIVAN = 'Michael J. Sullivan';

    /** What the catalogues answered for "Drumindor": the author's other book. */
    private function esrahaddonCandidates(): array
    {
        return [
            ['source' => 'openlibrary', 'source_name' => 'Open Library', 'title' => 'Esrahaddon', 'authors' => [self::SULLIVAN, 'Marc Simonetti'],
                'url' => 'https://openlibrary.org/works/OL37612095W', 'series' => 'The Rise and Fall'],
            ['source' => 'itunes', 'source_name' => 'Apple Books', 'title' => 'Esrahaddon', 'authors' => [self::SULLIVAN], 'url' => 'https://books.apple.com/book/id1'],
        ];
    }

    public function test_another_book_among_the_candidates_never_stands_in_for_the_one_asked_for(): void
    {
        $uploads = app(BookUploads::class);
        $esrahaddon = $this->audiobook('Esrahaddon', self::SULLIVAN);
        $drumindor = $this->audiobook('Drumindor', self::SULLIVAN);
        $first = $this->requests()->createBookForAudiobook($this->owner(), $esrahaddon)['request'];
        $second = $this->requests()->createBookForAudiobook($this->owner(), $drumindor)['request'];
        $second->forceFill(['candidates' => $this->esrahaddonCandidates(), 'candidates_ranked_at' => now()])->save();

        $uploads->attach($first->fresh(), EpubBuilder::epub3(['title' => 'Esrahaddon', 'author' => self::SULLIVAN, 'isbn' => null]), 'esrahaddon.epub');
        $book = $uploads->approve($first->fresh(), $this->owner(), ['title' => 'Esrahaddon', 'author' => self::SULLIVAN]);

        $this->assertSame((int) $book->id, $esrahaddon->fresh()->novel_id);
        $second->refresh();
        $this->assertTrue($second->isPending());
        $this->assertNull($second->novel_id);
        $drumindor->refresh();
        $this->assertNull($drumindor->novel_id);
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $drumindor->status);
        $this->assertSame((int) $second->id, $drumindor->book_request_id);

        // Nothing offers the other book for it.
        $this->assertSame([], $this->requests()->libraryBooksFor([$second]));
        $this->assertNull($this->requests()->libraryBookFor($second));
        $this->get(route('books.review', $second->id))->assertOk()->assertDontSee('Already in the library');

        // Asked for again: it is waiting, not in the library; and asked for afresh, it is taken.
        try {
            $this->requests()->createFreeText($this->owner(), 'Drumindor', Novel::MEDIUM_BOOK, null, null);
            $this->fail('The owner asked for it already.');
        } catch (RequestRefused $e) {
            $this->assertSame('already_requested', $e->errorCode);
        }
        $this->requests()->delete($second);
        $again = $this->requests()->createBookForAudiobook($this->owner(), $drumindor->fresh());
        $this->assertFalse($again['joined']);
        $this->assertTrue($again['request']->isPending());
    }

    public function test_a_candidate_of_the_same_title_still_finds_the_librarys_book(): void
    {
        $book = $this->book('Esrahaddon', self::SULLIVAN);
        $found = function (string $title, array $candidate): ?int {
            $request = new NovelRequest(['medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'author' => self::SULLIVAN, 'candidates' => [$candidate + ['url' => 'https://openlibrary.org/works/OL1W']]]);

            return $this->requests()->libraryBookFor($request);
        };

        $this->assertSame((int) $book->id, $found('Esrahaddon', ['title' => 'Esrahaddon']));
        $this->assertSame((int) $book->id, $found('Esrahaddon', ['title' => 'Esrahaddon (The Rise and Fall, Book 3)']));
        // Only the candidate leads to the book here: the title as asked has a subtitle the library's does not.
        $this->assertSame((int) $book->id, $found('Esrahaddon: A Riyria Tale', ['title' => 'Esrahaddon']));
        $this->assertNull($found('Esrahaddon: A Riyria Tale', ['title' => 'Drumindor']));
        $this->assertNull($found('Drumindor', ['title' => 'Esrahaddon', 'series' => 'The Rise and Fall']));
    }

    public function test_the_catalogues_other_books_are_not_kept_when_the_epub_is_attached(): void
    {
        $this->book('Esrahaddon', self::SULLIVAN);
        $docs = [['key' => '/works/OL37612095W', 'title' => 'Esrahaddon', 'author_name' => [self::SULLIVAN]]];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'openlibrary.org/*' => function () use (&$docs) {
                return Http::response(['docs' => $docs]);
            },
            '*' => Http::response([], 404),
        ]);
        $request = $this->requests()->createBookForAudiobook($this->owner(), $this->audiobook('Drumindor', self::SULLIVAN))['request'];
        $uploads = app(BookUploads::class);

        $uploads->attach($request->fresh(), EpubBuilder::epub3(['title' => 'Drumindor', 'author' => self::SULLIVAN, 'isbn' => null]), 'drumindor.epub');

        $this->assertSame([], $request->fresh()->candidateList());
        // The page an upload opens on: the file's own details, not the other book's.
        $this->get(route('books.review', [$request->id, 'match' => 0]))->assertOk()->assertDontSee('Already in the library');

        // The owner's own search shows whatever was found.
        $this->assertSame(['Esrahaddon'], array_column($uploads->search($request->fresh(), 'Drumindor'), 'title'));

        // The book itself is kept, also under a longer title; the other one goes.
        $docs[] = ['key' => '/works/OL2W', 'title' => 'The Rise and Fall: Drumindor', 'author_name' => [self::SULLIVAN]];
        $other = $this->requests()->createFreeText($this->makeReader(), 'Drumindor, again', Novel::MEDIUM_BOOK, null, null)['request'];
        $other->forceFill(['title' => 'Drumindor'])->save();
        $uploads->attach($other->fresh(), EpubBuilder::epub3(['title' => 'Drumindor', 'author' => 'M. Sullivan', 'isbn' => null]), 'again.epub');
        $this->assertSame(['The Rise and Fall: Drumindor'], array_column($other->fresh()->candidateList(), 'title'));
    }

    public function test_declining_cancelling_or_deleting_releases_the_audiobook(): void
    {
        $declined = $this->audiobook('One');
        $this->requests()->decline($this->requests()->createBookForAudiobook($this->owner(), $declined)['request'], $this->owner(), 'No.');
        $cancelled = $this->audiobook('Two');
        $this->requests()->cancel($this->requests()->createBookForAudiobook($this->owner(), $cancelled)['request']);
        $deleted = $this->audiobook('Three');
        $this->requests()->delete($this->requests()->createBookForAudiobook($this->owner(), $deleted)['request']);

        foreach ([$declined, $cancelled, $deleted] as $audiobook) {
            $audiobook->refresh();
            $this->assertNull($audiobook->book_request_id, $audiobook->title);
            $this->assertSame(Audiobook::STATUS_UNMATCHED, $audiobook->status);
        }
        // The button is offered again.
        $this->get(route('audiobooks.manage', ['for' => $declined->id]))->assertOk()->assertSee('Ask for the ebook');
    }

    // --- Matched by hand while it waits (Requests::audiobookMatchedByHand()) -------------

    private function matchByHand(Audiobook $audiobook, array $form)
    {
        return $this->post(route('audiobooks.manage.match', $audiobook->id), $form);
    }

    public function test_matching_by_hand_closes_its_pending_ebook_request(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $book = $this->book('Tales of the Garden', 'Ada Wren');
        $this->assertTrue(DownloadWanted::where('kind', DownloadGrab::KIND_EBOOK)->where('novel_request_id', $request->id)->exists());

        $this->matchByHand($audiobook, ['novel_id' => $book->id])
            ->assertRedirect(route('audiobooks.manage'))
            ->assertSessionHas('success', '“The Hidden Garden (Unabridged)” is now the audiobook of “Tales of the Garden”. The request for its ebook is closed.');

        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertSame((int) $book->id, (int) $request->novel_id);
        $this->assertNotNull($request->available_at);
        $this->assertSame((int) $this->owner()->id, (int) $request->decided_by);
        $audiobook->refresh();
        $this->assertSame((int) $book->id, $audiobook->novel_id);
        $this->assertNull($audiobook->book_request_id);
        // The ePub is no longer wanted: the next sync (before every search run) drops its row.
        app(\App\Downloads\WantedList::class)->sync();
        $this->assertFalse(DownloadWanted::where('kind', DownloadGrab::KIND_EBOOK)->where('novel_request_id', $request->id)->exists());
    }

    public function test_leaving_it_standalone_keeps_its_request(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];

        $this->matchByHand($audiobook, ['standalone' => 1])
            ->assertSessionHas('success', '“The Hidden Garden (Unabridged)” is a standalone audiobook.');

        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame((int) $request->id, $audiobook->fresh()->book_request_id);
    }

    public function test_a_request_decided_meanwhile_only_loses_the_binding(): void
    {
        $book = $this->book('Tales of the Garden', 'Ada Wren');
        $other = $this->book('Another Book', 'Ada Wren');
        foreach (['declined' => NovelRequest::STATUS_DECLINED, 'approved' => NovelRequest::STATUS_APPROVED] as $title => $status) {
            $audiobook = $this->audiobook($title);
            $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
            // Decided without releasing it (as an older server left it).
            NovelRequest::whereKey($request->id)->update(['status' => $status, 'novel_id' => $status === NovelRequest::STATUS_APPROVED ? $other->id : null]);
            $before = $request->fresh()->toArray();

            $this->matchByHand($audiobook, ['novel_id' => $book->id])
                ->assertSessionHas('success', "“{$title}” is now the audiobook of “Tales of the Garden”.");

            $this->assertSame($before, $request->fresh()->toArray(), $title);
            $this->assertSame((int) $book->id, $audiobook->fresh()->novel_id);
            $this->assertNull($audiobook->fresh()->book_request_id);
            $audiobook->forceDelete();
        }
        // A request deleted underneath it (no release): the same.
        $audiobook = $this->audiobook('Gone');
        $audiobook->forceFill(['book_request_id' => 999999])->saveQuietly();
        $this->assertNull($this->requests()->audiobookMatchedByHand($audiobook->fresh()->forceFill(['novel_id' => $book->id]), $this->owner()));
        $this->assertNull($audiobook->fresh()->book_request_id);
        // Not waiting on anything: nothing to do.
        $this->assertNull($this->requests()->audiobookMatchedByHand($this->audiobook('Free')->forceFill(['novel_id' => $book->id]), $this->owner()));
    }

    public function test_another_audiobook_waiting_on_the_same_request_is_released(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        // A second reading of the same book waits on the same request.
        $second = $this->audiobook('The Hidden Garden, another reading');
        $second->forceFill(['book_request_id' => $request->id])->saveQuietly();
        $book = $this->book('The Hidden Garden', 'Ada Wren');

        $this->matchByHand($audiobook, ['novel_id' => $book->id])->assertSessionHas('success');

        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->fresh()->status);
        $second->refresh();
        // The book has its audiobook now: as an automatic match, it is left for the owner with that note.
        $this->assertNull($second->novel_id);
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $second->status);
        $this->assertSame(AudiobookMatcher::NOTE_ALREADY_LINKED, $second->match_note);
        $this->assertNull($second->book_request_id);
    }

    public function test_a_reader_who_joined_hears_it_is_available(): void
    {
        $reader = $this->makeReader();
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        \App\NovelRequestFollower::create(['novel_request_id' => $request->id, 'user_id' => $reader->id, 'created_at' => now()]);
        $book = $this->book('The Hidden Garden', 'Ada Wren');

        $this->matchByHand($audiobook, ['novel_id' => $book->id])->assertSessionHas('success');

        $this->assertSame(NovelRequest::STATUS_AVAILABLE, $request->fresh()->displayStatus());
        $this->assertTrue($request->fresh()->isFollowedBy((int) $reader->id));
        foreach ([\App\RequestNotification::KIND_APPROVED, \App\RequestNotification::KIND_AVAILABLE] as $kind) {
            $this->assertSame(1, \App\RequestNotification::where('user_id', $reader->id)->where('kind', $kind)->where('novel_request_id', $request->id)->count(), $kind);
        }
        // The owner asked and decided: not told of the approval, told it is ready (as "use the library's").
        $this->assertSame(0, \App\RequestNotification::where('user_id', $this->owner()->id)->where('kind', \App\RequestNotification::KIND_APPROVED)->count());
        $this->assertSame(1, \App\RequestNotification::where('user_id', $this->owner()->id)->where('kind', \App\RequestNotification::KIND_AVAILABLE)->count());
    }

    public function test_an_approval_that_fails_leaves_the_match_and_answers_success(): void
    {
        $audiobook = $this->audiobook();
        $request = $this->requests()->createBookForAudiobook($this->owner(), $audiobook)['request'];
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        $this->partialMock(Requests::class, fn($mock) => $mock->shouldReceive('approve')->andThrow(new RequestRefused(503, 'Busy.', 'busy')));

        $this->matchByHand($audiobook, ['novel_id' => $book->id])
            ->assertSessionHas('success', '“The Hidden Garden (Unabridged)” is now the audiobook of “The Hidden Garden”.');

        $this->assertSame((int) $book->id, $audiobook->fresh()->novel_id);
        $this->assertTrue($request->fresh()->isPending());
    }

    // --- A book added: the unmatched audiobooks re-checked -------------------------------

    private function import(string $title, string $author): array
    {
        return app(BookLibrary::class)->import(EpubBuilder::epub3(['title' => $title, 'author' => $author, 'isbn' => null]), 'book.epub', false, false);
    }

    public function test_a_new_book_of_the_same_title_and_author_matches_an_unmatched_audiobook(): void
    {
        $audiobook = $this->audiobook('The Hidden Garden (Unabridged)', 'Ada Wren');
        $standalone = $this->audiobook('The Hidden Garden', 'Ada Wren', Audiobook::STATUS_READY);
        $otherAuthor = $this->audiobook('The Hidden Garden [Dramatized]', 'Someone Else');
        $unrelated = $this->audiobook('Unrelated', 'Ada Wren');

        $outcome = $this->import('The Hidden Garden', 'Ada Wren');
        $this->assertSame(BookLibrary::CREATED, $outcome['result']);

        $audiobook->refresh();
        $this->assertSame((int) $outcome['novel']->id, $audiobook->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $audiobook->status);
        // The owner's standalone one is never touched.
        $this->assertNull($standalone->fresh()->novel_id);
        $this->assertSame(Audiobook::STATUS_READY, $standalone->fresh()->status);
        // Another author: left as it was, note included.
        $this->assertNull($otherAuthor->fresh()->novel_id);
        $this->assertSame(Audiobook::STATUS_UNMATCHED, $otherAuthor->fresh()->status);
        $this->assertSame(AudiobookMatcher::NOTE_NO_BOOK, $otherAuthor->fresh()->match_note);
        $this->assertSame(AudiobookMatcher::NOTE_NO_BOOK, $unrelated->fresh()->match_note);
    }

    public function test_recheck_counts_what_it_linked_and_never_links_a_second_audiobook(): void
    {
        $first = $this->audiobook('The Hidden Garden', 'Ada Wren');
        $second = $this->audiobook('The Hidden Garden (Unabridged)', 'Ada Wren');
        $book = $this->book('The Hidden Garden', 'Ada Wren');

        $this->assertSame(1, app(AudiobookMatcher::class)->recheckFor($book));
        $this->assertSame((int) $book->id, $first->fresh()->novel_id);
        // The book has its audiobook now: the second is left for the owner, as it was.
        $this->assertNull($second->fresh()->novel_id);
        $this->assertSame(AudiobookMatcher::NOTE_NO_BOOK, $second->fresh()->match_note);
        $this->assertSame(0, app(AudiobookMatcher::class)->recheckFor($book));
    }

    public function test_a_failing_recheck_never_fails_the_import(): void
    {
        $this->app->instance(AudiobookMatcher::class, new class extends AudiobookMatcher {
            public function recheckFor(Novel $book): int
            {
                throw new \RuntimeException('the re-check broke');
            }
        });

        $this->assertSame(BookLibrary::CREATED, $this->import('The Hidden Garden', 'Ada Wren')['result']);
    }

    // --- The pages --------------------------------------------------------------------

    public function test_the_match_page_offers_the_form_then_the_waiting_line(): void
    {
        $audiobook = $this->audiobook();

        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id]))->assertOk()->getContent();
        $this->assertStringContainsString('action="' . e(route('audiobooks.manage.ask_ebook', $audiobook->id)) . '"', $html);
        $this->assertStringContainsString('Not in the library?', $html);
        $this->assertStringContainsString('name="title" id="askEbookTitle"', $html);
        $this->assertMatchesRegularExpression('/id="askEbookTitle"[^>]*value="The Hidden Garden"/s', $html);
        $this->assertMatchesRegularExpression('/id="askEbookAuthor"[^>]*value="Ada Wren"/s', $html);
        // Nothing found: the button is the page's main action, after the results and before "Leave it standalone".
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-primary">Ask for the ebook</button>', $html);
        $this->assertLessThan(strpos($html, 'id="askEbook"'), strpos($html, 'id="matchResults"'));
        $this->assertLessThan(strpos($html, 'Leave it standalone'), strpos($html, 'id="askEbook"'));

        // A full match in the library: the button steps back.
        $this->book('The Hidden Garden of Secrets', 'Ada Wren');
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-secondary">Ask for the ebook</button>', $this->get(route('audiobooks.manage', ['for' => $audiobook->id]))->getContent());

        $this->ask($audiobook, ['title' => 'The Hidden Garden']);
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="askEbookTitle"', $html);
        $this->assertStringContainsString('Ebook asked for: “The Hidden Garden”. This audiobook is matched to it when it arrives.', $html);
        $this->assertStringContainsString('href="' . route('requests.index') . '"', $html);

        // An audiobook with a book has neither.
        $book = $this->book('Matched Book', 'Ada Wren');
        $matched = $this->audiobook('Matched Book', 'Ada Wren', Audiobook::STATUS_READY);
        $matched->forceFill(['novel_id' => $book->id])->save();
        $html = $this->get(route('audiobooks.manage', ['for' => $matched->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="askEbook"', $html);
        $this->assertStringNotContainsString('Ebook asked for', $html);
    }

    public function test_the_match_page_says_when_the_list_is_only_the_closest(): void
    {
        $this->book('The Hidden Garden', 'Ada Wren');
        $audiobook = $this->audiobook('Unrelated');

        // The Author box left empty: the title box alone, as one search.
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'Hidden Garden Someone Unknown', 'author' => '']))->assertOk()->getContent();
        $this->assertStringContainsString('No book matches every word of “Hidden Garden Someone Unknown”. Closest:', $html);
        $this->assertStringContainsString('<button type="submit" class="btn btn-sm btn-primary">Ask for the ebook</button>', $html);

        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'Hidden Garden Wren', 'author' => '']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Closest:', $html);
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'zzzz', 'author' => '']))->assertOk()->getContent();
        $this->assertStringNotContainsString('Closest:', $html);
        $this->assertStringContainsString('No book in the library matches “zzzz”.', $html);
    }

    public function test_the_match_page_searches_by_title_and_author_in_two_boxes(): void
    {
        $this->book('The Hidden Garden', 'Ada Wren');
        $this->book('The Hidden Door', 'Bo Lark');
        $audiobook = $this->audiobook('The Hidden Garden (Unabridged)', 'Ada Wren');

        // Opened without a search: the title box has the cleaned title, the Author box the audiobook's author.
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id]))->assertOk()->getContent();
        $this->assertStringContainsString('name="q" class="form-control" placeholder="Title or series" aria-label="Title of the book" value="The Hidden Garden"', $html);
        $this->assertStringContainsString('name="author" class="form-control ab-search-author" placeholder="Author" aria-label="Author of the book" value="Ada Wren"', $html);
        $this->assertStringNotContainsString('Closest:', $html);
        $this->assertMatchesRegularExpression('/id="matchResults".*The Hidden Garden/s', $html);
        $this->assertStringNotContainsString('The Hidden Door', $html);

        // Another author typed: the same title is only "closest", and the page names both.
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'The Hidden Garden', 'author' => 'Cy Quill']))->assertOk()->getContent();
        $this->assertStringContainsString('No book matches every word of “The Hidden Garden” by Cy Quill. Closest:', $html);
        $this->assertStringContainsString('value="Cy Quill"', $html);

        // Nothing at all by that author under that title.
        $html = $this->get(route('audiobooks.manage', ['for' => $audiobook->id, 'q' => 'Nowhere', 'author' => 'Ada Wren']))->assertOk()->getContent();
        $this->assertStringContainsString('No book in the library matches “Nowhere” by Ada Wren.', $html);
        $this->assertStringNotContainsString('Closest:', $html);
    }

    public function test_the_unmatched_lists_say_ebook_asked_for(): void
    {
        $asked = $this->audiobook('The Hidden Garden');
        $this->ask($asked);
        $this->audiobook('Not Asked');

        $html = $this->get(route('downloads.index', ['tab' => 'attention']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-ebook-asked'));

        $html = $this->get(route('audiobooks.index', ['filter' => 'nobook', 'view' => 'table']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-ebook-asked'));
        $html = $this->get(route('audiobooks.index', ['filter' => 'nobook', 'view' => 'grid']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-ebook-asked'));
    }
}
