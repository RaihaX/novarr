<?php

namespace Tests\Feature;

use App\Books\BookLibrary;
use App\Mail\RequestAvailable;
use App\Mail\RequestCreated;
use App\Novel;
use App\NovelRequest;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EpubBuilder;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Requesting a book by title (Google Books / Open Library search): the
 * owner finds the ePub, uploads it on the request's page, matches it and
 * adds it; the reader hears it is ready.
 */
class BookRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private User $owner;
    private User $reader;
    private string $booksDir;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        Bus::fake([\App\Jobs\RunNovelCommand::class]);
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->booksDir = sys_get_temp_dir() . '/novarr-books-' . uniqid();
        config(['novarr.books.path' => $this->booksDir]);

        $this->owner = $this->enableSignIn();
        $this->owner->forceFill(['email' => 'owner@example.test'])->save();
        $this->reader = $this->makeReader();
        $this->reader->forceFill(['email' => 'sam@example.test'])->save();

        Http::fake([
            'www.googleapis.com/*' => Http::response(['items' => [
                ['id' => 'g1', 'volumeInfo' => [
                    'title' => 'The Quiet Orchard',
                    'authors' => ['Ada Wren'],
                    'description' => 'A quiet story.',
                    'publishedDate' => '2011',
                    'imageLinks' => ['thumbnail' => 'http://books.google.com/books/content?id=g1&edge=curl'],
                    'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9780306406157']],
                    'canonicalVolumeLink' => 'https://books.google.com/books/about/The_Quiet_Orchard.html?id=g1',
                ]],
                ['id' => 'g2', 'volumeInfo' => [
                    'title' => 'The Quiet Orchard',
                    'authors' => ['Someone Else'],
                    'canonicalVolumeLink' => 'https://books.google.com/books/about/x.html?id=g2',
                ]],
            ]]),
            'openlibrary.org/*' => Http::response(['docs' => []]),
        ]);
    }

    protected function tearDown(): void
    {
        EpubBuilder::cleanup();
        File::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    private function search(User $user, string $q = 'quiet orchard'): array
    {
        $token = $this->tokenFor($user);
        $id = $this->asToken($token)->postJson('/api/v1/requests/searches', ['q' => $q, 'medium' => 'book'])->assertStatus(202)->json('search.id');

        return $this->asToken($token)->getJson("/api/v1/requests/searches/{$id}")->assertOk()->json('search');
    }

    private function requestBook(): NovelRequest
    {
        $search = $this->search($this->reader);
        $result = collect($search['results'])->firstWhere('author', 'Ada Wren');
        $this->asToken($this->tokenFor($this->reader))->postJson('/api/v1/requests', [
            'search_id' => $search['id'], 'key' => $result['key'], 'note' => 'please!',
        ])->assertCreated();

        return NovelRequest::sole();
    }

    public function test_a_book_search_asks_the_catalogues_and_keeps_authors_apart(): void
    {
        $search = $this->search($this->reader);

        $this->assertSame('done', $search['status']);
        $this->assertSame('book', $search['medium']);
        $this->assertCount(2, $search['results'], 'the same title by two authors is two books');
        $ada = collect($search['results'])->firstWhere('author', 'Ada Wren');
        $this->assertSame('The Quiet Orchard', $ada['title']);
        $this->assertSame('Book catalogues', $ada['sources'][0]['source_name']);
    }

    public function test_requesting_a_book_tells_the_owner_to_find_and_upload_it(): void
    {
        $request = $this->requestBook();

        $this->assertSame(Novel::MEDIUM_BOOK, $request->medium);
        $this->assertTrue($request->isPending());
        $this->assertTrue($request->isWanted());
        $this->assertSame('Ada Wren', $request->author);
        Mail::assertSent(RequestCreated::class, fn($m) => $m->hasTo('owner@example.test') && $m->wantedBook
            && $m->buttonText === 'Upload the ePub' && str_contains($m->subjectLine(), 'requested')
            && str_ends_with($m->buttonUrl, "/books/review/{$request->id}"));

        // The owner's request list links to the upload page.
        $this->asSignedIn($this->owner)->getJson('/api/v1/requests?scope=all')
            ->assertJsonPath('requests.0.wanted', true)
            ->assertJsonPath('requests.0.review_url', fn($url) => str_ends_with($url, "/books/review/{$request->id}"));
    }

    public function test_the_generic_approve_is_refused_until_the_epub_is_uploaded(): void
    {
        $request = $this->requestBook();

        $this->asSignedIn($this->owner)->postJson("/api/v1/requests/{$request->id}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'review_upload');
    }

    public function test_the_owner_uploads_the_epub_matches_and_adds_it(): void
    {
        $request = $this->requestBook();

        $this->asSignedIn($this->owner)->get(route('books.review', $request->id))
            ->assertOk()
            ->assertSee('Upload the ePub')
            ->assertSee('Requested by Sam')
            ->assertSee('please!');

        $this->asSignedIn($this->owner)->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile(EpubBuilder::epub3(['title' => 'quiet_orchard_scan']), 'scan.epub', 'application/epub+zip', null, true),
        ])->assertRedirect(route('books.review', [$request->id, 'match' => 0]));

        $request->refresh();
        $this->assertFalse($request->isWanted());
        $this->assertNotNull($request->upload_path);
        $this->assertSame('The Quiet Orchard', $request->title, "the reader's title stays");
        $this->assertSame('The Quiet Orchard', $request->candidateList()[0]['title'], 'the requested book is the first match');

        // The usual review page now.
        $this->asSignedIn($this->owner)->get(route('books.review', [$request->id, 'match' => 0]))
            ->assertOk()->assertSee('Requested by Sam')->assertSee('Add to the library');

        $this->asSignedIn($this->owner)->post(route('books.review.approve', $request->id), [
            'match' => '0', 'title' => 'The Quiet Orchard', 'author' => 'Ada Wren', 'cover' => 'none',
        ])->assertRedirect();

        $novel = Novel::where('medium', Novel::MEDIUM_BOOK)->sole();
        $this->assertSame('The Quiet Orchard', $novel->name);
        $this->assertNotNull($request->fresh()->available_at);
        Mail::assertSent(RequestAvailable::class, fn($m) => $m->hasTo('sam@example.test'));
    }

    /** A book asked for by title, and the owner's upload of an ePub titled $fileTitle onto it. */
    private function uploadOnto(string $requested, ?string $fileTitle): NovelRequest
    {
        $request = NovelRequest::create([
            'user_id' => $this->reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $requested, 'author' => 'Michael J. Sullivan',
            'normalized_title' => \App\Services\Discover::normalizeName($requested), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $epub = EpubBuilder::epub3(['title' => $fileTitle, 'author' => 'Michael J. Sullivan', 'isbn' => null]);
        $this->asSignedIn($this->owner)->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile($epub, 'upload.epub', 'application/epub+zip', null, true),
        ])->assertRedirect(route('books.review', [$request->id, 'match' => 0]));

        return $request->refresh();
    }

    private function sullivanBook(string $name): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => 'Michael J. Sullivan', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private const OTHER_BOOK = 'This file says it is “Esrahaddon”, but the request is for “Drumindor”.';

    public function test_a_file_of_another_book_is_added_only_when_confirmed(): void
    {
        $request = $this->uploadOnto('Drumindor', 'Esrahaddon');
        $review = route('books.review', [$request->id, 'match' => 0]);
        $form = ['match' => 'file', 'title' => 'Esrahaddon', 'author' => 'Michael J. Sullivan', 'cover' => 'none'];

        $this->asSignedIn($this->owner)->get($review)->assertOk()
            ->assertSee(self::OTHER_BOOK)->assertSee('name="confirm_other_book"', false);

        $this->asSignedIn($this->owner)->from($review)->post(route('books.review.approve', $request->id), $form)
            ->assertRedirect($review)->assertSessionHasErrors('approve');
        $this->assertTrue($request->fresh()->isPending());
        $this->assertSame(0, Novel::count());
        $this->asSignedIn($this->owner)->from($review)->followingRedirects()->post(route('books.review.approve', $request->id), $form)
            ->assertOk()->assertSee('Tick the box to confirm');

        $this->asSignedIn($this->owner)->from($review)->post(route('books.review.approve', $request->id), $form + ['confirm_other_book' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame((int) Novel::sole()->id, (int) $request->fresh()->novel_id);
    }

    public function test_a_request_is_closed_with_another_library_book_only_when_confirmed(): void
    {
        $request = $this->uploadOnto('Drumindor', 'Esrahaddon');
        // It reached the library after the upload.
        $book = $this->sullivanBook('Esrahaddon');
        $review = route('books.review', [$request->id, 'match' => 0]);

        $this->asSignedIn($this->owner)->get($review)->assertOk()
            ->assertSee('Already in the library')->assertSee(self::OTHER_BOOK)->assertSee('“Esrahaddon” is the book they asked for');

        $this->asSignedIn($this->owner)->from($review)->post(route('books.review.use_existing', $request->id), ['novel_id' => $book->id])
            ->assertRedirect($review)->assertSessionHasErrors('approve');
        $this->assertTrue($request->fresh()->isPending());
        $this->assertNotNull($request->fresh()->upload_path);

        $this->asSignedIn($this->owner)->from($review)->post(route('books.review.use_existing', $request->id), ['novel_id' => $book->id, 'confirm_other_book' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame((int) $book->id, (int) $request->fresh()->novel_id);
    }

    public function test_the_librarys_own_copy_of_the_requested_book_needs_no_confirming(): void
    {
        $request = $this->uploadOnto('Drumindor', 'Esrahaddon');
        $book = $this->sullivanBook('Drumindor');

        // The wrong file is dropped, and the request gets the book it asked for.
        $this->asSignedIn($this->owner)->post(route('books.review.use_existing', $request->id), ['novel_id' => $book->id])->assertSessionHasNoErrors();
        $this->assertSame((int) $book->id, (int) $request->fresh()->novel_id);
    }

    public function test_a_file_that_could_be_the_requested_book_is_never_questioned(): void
    {
        foreach (['Drumindor', 'Drumindor: A Riyria Tale', 'The Rise and Fall: Drumindor', 'Drumindor (The Rise and Fall, Book 2)', null] as $title) {
            $request = $this->uploadOnto('Drumindor', $title);
            $this->asSignedIn($this->owner)->get(route('books.review', $request->id))->assertOk()
                ->assertDontSee('This file says it is')->assertDontSee('confirm_other_book', false);
            app(\App\Services\Requests\Requests::class)->delete($request);
        }

        // Both ways out work in one click, as before.
        $request = $this->uploadOnto('Drumindor', 'Drumindor');
        $this->asSignedIn($this->owner)->post(route('books.review.approve', $request->id), ['match' => 'file', 'title' => 'Drumindor', 'author' => 'Michael J. Sullivan', 'cover' => 'none'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Drumindor', Novel::find($request->fresh()->novel_id)?->name);

        $second = $this->uploadOnto('Esrahaddon', 'Esrahaddon');
        $book = $this->sullivanBook('Esrahaddon');
        $this->asSignedIn($this->owner)->post(route('books.review.use_existing', $second->id), ['novel_id' => $book->id])->assertSessionHasNoErrors();
        $this->assertSame((int) $book->id, (int) $second->fresh()->novel_id);
    }

    public function test_a_bad_file_is_refused_and_the_request_stays_wanted(): void
    {
        $request = $this->requestBook();

        $this->asSignedIn($this->owner)->from(route('books.review', $request->id))->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile(EpubBuilder::notAnEpub(), 'bad.epub', 'application/epub+zip', null, true),
        ])->assertRedirect(route('books.review', $request->id))->assertSessionHasErrors('epub');

        $this->assertTrue($request->fresh()->isWanted());
    }

    public function test_the_request_and_review_pages_show_errors_in_the_form_error_style(): void
    {
        $request = $this->requestBook();
        $wanted = route('books.review', $request->id);

        // The wanted page: the refused file under its box, not in a block above.
        $html = $this->asSignedIn($this->owner)->from($wanted)->followingRedirects()->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile(EpubBuilder::notAnEpub(), 'bad.epub', 'application/epub+zip', null, true),
        ])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<input[^>]*id="wantedEpub"[^>]*class="[^"]*is-invalid[^"]*"[^>]*aria-invalid="true" aria-describedby="wantedEpub-error"#', $html);
        $this->assertMatchesRegularExpression('#<div class="invalid-feedback d-block" id="wantedEpub-error">#', $html);
        $this->assertDoesNotMatchRegularExpression('#<div class="alert alert-danger" role="alert">\s*<p class="mb-0">#', $html);

        // The review page: two fields wrong, a summary that links to the first and each under its field.
        $this->asSignedIn($this->owner)->post(route('books.review.upload', $request->id), [
            'epub' => new UploadedFile(EpubBuilder::epub3(['title' => 'quiet_orchard_scan']), 'scan.epub', 'application/epub+zip', null, true),
        ])->assertRedirect();
        $review = route('books.review', [$request->id, 'match' => 0]);
        $html = $this->asSignedIn($this->owner)->from($review)->followingRedirects()->post(route('books.review.approve', $request->id), [
            'match' => '0', 'title' => '', 'cover' => 'bogus',
        ])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#form-errors-summary[^>]*>\s*There are 2 problems with this form\.\s*<a href="\#title" class="alert-link">Go to the first</a>#', $html);
        $this->assertMatchesRegularExpression('#<input[^>]*id="title"[^>]*aria-invalid="true" aria-describedby="title-error"#', $html);
        $this->assertMatchesRegularExpression('#<fieldset class="book-review-covers" id="reviewCover" aria-invalid="true" aria-describedby="reviewCover-error">#', $html);
        $this->assertMatchesRegularExpression('#<div class="invalid-feedback d-block" id="reviewCover-error">#', $html);
    }

    public function test_declining_when_it_cannot_be_found(): void
    {
        $request = $this->requestBook();

        $this->asSignedIn($this->owner)->post(route('books.review.decline', $request->id), ['reason' => 'No ePub anywhere.'])->assertRedirect();
        $this->assertSame(NovelRequest::STATUS_DECLINED, $request->fresh()->status);
    }

    public function test_a_book_already_in_the_library_cannot_be_requested(): void
    {
        app(BookLibrary::class)->import(EpubBuilder::epub3(), 'orchard.epub', false, false);
        $search = $this->search($this->reader);
        $result = collect($search['results'])->firstWhere('author', 'Ada Wren');
        $this->assertTrue($result['in_library']);

        $this->asToken($this->tokenFor($this->reader))->postJson('/api/v1/requests', ['search_id' => $search['id'], 'key' => $result['key']])
            ->assertStatus(409)->assertJsonPath('code', 'in_library');
    }

    public function test_requested_books_count_as_title_requests_not_uploads(): void
    {
        config(['novarr.requests.max_pending_per_reader' => 1]);
        $this->requestBook();

        // A second title request is over the limit…
        $this->asToken($this->tokenFor($this->reader))->postJson('/api/v1/requests', ['title' => 'Another Book', 'medium' => 'book'])
            ->assertStatus(429)->assertJsonPath('code', 'pending_limit');
        // …but an upload is not.
        $this->asSignedIn($this->reader)->post('/books/upload', [
            'epub' => new UploadedFile(EpubBuilder::epub2(), 'b.epub', 'application/epub+zip', null, true),
        ])->assertRedirect(route('books.upload'))->assertSessionHasNoErrors();
    }

    public function test_the_requests_page_offers_books(): void
    {
        $this->asSignedIn($this->reader)->get(route('requests.index'))
            ->assertOk()
            ->assertSee('data-medium="book"', false)
            ->assertSee('value="book"', false);
    }
}
