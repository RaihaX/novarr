<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use App\File;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as Files;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The owner's "Match to a book" in the API: the book search
 * (GET audiobooks/{id}/book-matches), "Ask for the ebook"
 * (POST audiobooks/{id}/ask-ebook), and the audiobook JSON's status and
 * ebook_asked. Sign-in is off unless a test turns it on: everyone is the owner.
 */
class ApiAudiobookMatchTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const BOOK_KEYS = ['id', 'title', 'author', 'series', 'series_index', 'cover_url', 'has_audiobook'];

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
        Files::deleteDirectory($this->booksDir);
        parent::tearDown();
    }

    private function audiobook(string $title = 'The Hidden Garden (Unabridged)', ?string $author = 'Ada Wren', ?int $novelId = null): Audiobook
    {
        return Audiobook::create([
            'title' => $title, 'author' => $author, 'fingerprint' => sha1($title . uniqid()), 'novel_id' => $novelId,
            'status' => $novelId === null ? Audiobook::STATUS_UNMATCHED : Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now(), 'source_name' => $title . '.m4b',
            'match_note' => $novelId === null ? AudiobookMatcher::NOTE_NO_BOOK : null,
        ]);
    }

    private function book(string $name = 'The Hidden Garden', ?string $author = 'Ada Wren', array $extra = []): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . $author),
        ] + $extra);
    }

    private function bookMatches(Audiobook $audiobook, array $query = [])
    {
        return $this->getJson('/api/v1/audiobooks/' . $audiobook->id . '/book-matches' . ($query !== [] ? '?' . http_build_query($query) : ''));
    }

    private function ask(Audiobook $audiobook, array $body = [])
    {
        return $this->postJson("/api/v1/audiobooks/{$audiobook->id}/ask-ebook", $body);
    }

    // --- The book search ----------------------------------------------------------

    public function test_the_search_defaults_to_the_cleaned_title_and_its_own_author(): void
    {
        $book = $this->book('The Hidden Garden', 'Ada Wren', ['series' => 'Garden Saga', 'series_index' => 2]);
        $book->file()->save(new File(['file_name' => 'c.jpg', 'file_path' => 'public/covers/c.jpg']));
        $this->book('The Hidden Door', 'Bo Lark');
        $audiobook = $this->audiobook();

        $json = $this->bookMatches($audiobook)->assertOk()->json();
        $this->assertSame(['q', 'author', 'exact', 'books', 'asked_ebook'], array_keys($json));
        $this->assertSame(['The Hidden Garden', 'Ada Wren', true, null], [$json['q'], $json['author'], $json['exact'], $json['asked_ebook']]);
        $this->assertCount(1, $json['books']);
        $this->assertSame(self::BOOK_KEYS, array_keys($json['books'][0]));
        $this->assertSame([$book->id, 'The Hidden Garden', 'Ada Wren', 'Garden Saga', 2, false], [
            $json['books'][0]['id'], $json['books'][0]['title'], $json['books'][0]['author'],
            $json['books'][0]['series'], $json['books'][0]['series_index'], $json['books'][0]['has_audiobook'],
        ]);
        $this->assertStringStartsWith('http', $json['books'][0]['cover_url']);
        $this->assertStringContainsString('covers/c.jpg', $json['books'][0]['cover_url']);

        // A blank q is the cleaned title too.
        $this->bookMatches($audiobook, ['q' => '  '])->assertOk()->assertJsonPath('q', 'The Hidden Garden')->assertJsonCount(1, 'books');
        $this->getJson('/api/v1/audiobooks/999/book-matches')->assertNotFound();
        $this->bookMatches($audiobook, ['q' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('q');
    }

    public function test_an_empty_author_is_the_title_alone_and_another_author_only_the_closest(): void
    {
        $this->book('The Hidden Garden', 'Ada Wren');
        $this->book('The Hidden Door', 'Bo Lark');
        $audiobook = $this->audiobook();

        $json = $this->bookMatches($audiobook, ['q' => 'The Hidden', 'author' => ''])->assertOk()->json();
        $this->assertSame(['The Hidden', '', true], [$json['q'], $json['author'], $json['exact']]);
        $this->assertEqualsCanonicalizing(['The Hidden Garden', 'The Hidden Door'], array_column($json['books'], 'title'));
        // No author or series: null.
        $this->assertNull($json['books'][0]['series']);
        $this->assertNull($json['books'][0]['series_index']);
        $this->assertNull($json['books'][0]['cover_url']);

        // Absent: the audiobook's own author, so only hers.
        $this->bookMatches($audiobook, ['q' => 'The Hidden'])->assertOk()->assertJsonPath('author', 'Ada Wren')
            ->assertJsonCount(1, 'books')->assertJsonPath('books.0.title', 'The Hidden Garden');

        // Another author: the same title is only the closest.
        $this->bookMatches($audiobook, ['q' => 'The Hidden Garden', 'author' => 'Cy Quill'])->assertOk()
            ->assertJsonPath('exact', false)->assertJsonPath('books.0.title', 'The Hidden Garden');
        $this->bookMatches($audiobook, ['q' => 'Hidden Garden Someone Unknown', 'author' => ''])->assertOk()
            ->assertJsonPath('exact', false)->assertJsonPath('books.0.title', 'The Hidden Garden');
        // Nothing at all.
        $this->bookMatches($audiobook, ['q' => 'zzzz', 'author' => ''])->assertOk()->assertJsonCount(0, 'books');
    }

    public function test_has_audiobook_is_another_audiobook_on_the_book(): void
    {
        $taken = $this->book('The Hidden Garden', 'Ada Wren');
        $free = $this->book('The Hidden Garden Two', 'Ada Wren');
        $this->audiobook('Someone Else', 'Ada Wren', $taken->id);
        $audiobook = $this->audiobook();

        $books = collect($this->bookMatches($audiobook, ['q' => 'Hidden Garden'])->assertOk()->json('books'))->keyBy('id');
        $this->assertTrue($books[$taken->id]['has_audiobook']);
        $this->assertFalse($books[$free->id]['has_audiobook']);

        // Its own book: this audiobook does not count.
        $mine = $this->audiobook('Mine', 'Ada Wren', $free->id);
        $books = collect($this->bookMatches($mine, ['q' => 'Hidden Garden', 'author' => ''])->assertOk()->json('books'))->keyBy('id');
        $this->assertFalse($books[$free->id]['has_audiobook']);
        $this->assertTrue($books[$taken->id]['has_audiobook']);
    }

    public function test_asked_ebook_while_the_request_waits(): void
    {
        $audiobook = $this->audiobook();
        $request = app(Requests::class)->createBookForAudiobook($this->owner(), $audiobook)['request'];

        $this->bookMatches($audiobook)->assertOk()->assertJsonPath('asked_ebook', [
            'request_id' => (int) $request->id, 'title' => 'The Hidden Garden', 'author' => 'Ada Wren',
        ]);

        // Approved with a book: matched, nothing waits.
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        app(Requests::class)->approve($request->fresh(), $this->owner(), ['novel_id' => $book->id]);
        $this->assertSame($book->id, $audiobook->fresh()->novel_id);
        $this->bookMatches($audiobook)->assertOk()->assertJsonPath('asked_ebook', null);

        // No author: null.
        $other = $this->audiobook('The Lost Key', null);
        app(Requests::class)->createBookForAudiobook($this->owner(), $other);
        $this->bookMatches($other)->assertOk()->assertJsonPath('asked_ebook.title', 'The Lost Key')->assertJsonPath('asked_ebook.author', null);
    }

    // --- Ask for the ebook --------------------------------------------------------

    public function test_asking_makes_the_request_and_asking_again_is_refused(): void
    {
        $audiobook = $this->audiobook();

        $json = $this->ask($audiobook)->assertCreated()->json();
        $request = NovelRequest::sole();
        $this->assertSame([
            'request' => ['id' => (int) $request->id, 'title' => 'The Hidden Garden', 'author' => 'Ada Wren', 'status' => 'pending'],
            'joined' => false,
            'message' => 'Asked for the ebook of “The Hidden Garden”. The audiobook is matched to it when it arrives.',
        ], $json);
        $this->assertSame((int) $request->id, $audiobook->fresh()->book_request_id);

        // Again: it waits already (Requests::createBookForAudiobook()'s already_asked).
        $json = $this->ask($audiobook, ['title' => 'Something Else'])->assertStatus(422)->json();
        $this->assertSame(['message' => 'The ebook of “The Hidden Garden (Unabridged)” was asked for already.', 'code' => 'already_asked'], $json);
        $this->assertSame(1, NovelRequest::count());

        // With a book: not_unmatched.
        $book = $this->book('Matched', 'Ada Wren');
        $matched = $this->audiobook('Matched', 'Ada Wren', $book->id);
        $this->ask($matched)->assertStatus(422)->assertJsonPath('code', 'not_unmatched')->assertJsonMissingPath('novel_id');

        $this->ask($this->audiobook('Long'), ['title' => str_repeat('x', 256)])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->postJson('/api/v1/audiobooks/999/ask-ebook')->assertNotFound();
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_the_title_and_author_sent_are_used_and_a_request_for_the_book_is_joined(): void
    {
        $audiobook = $this->audiobook();
        $this->ask($audiobook, ['title' => ' The Hidden Garden: A Novel ', 'author' => 'A. Wren'])->assertCreated()
            ->assertJsonPath('request.title', 'The Hidden Garden: A Novel')->assertJsonPath('request.author', 'A. Wren');

        // Someone's pending request for the same book: joined.
        $reader = $this->makeReader();
        $theirs = NovelRequest::create([
            'user_id' => $reader->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => 'The Lost Key',
            'normalized_title' => \App\Services\Discover::normalizeName('The Lost Key'), 'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
        $other = $this->audiobook('The Lost Key', null);
        $this->ask($other, ['title' => null, 'author' => null])->assertCreated()
            ->assertJsonPath('request.id', (int) $theirs->id)
            ->assertJsonPath('request.author', null)
            ->assertJsonPath('joined', true)
            ->assertJsonPath('message', '“The Lost Key” was already asked for. The audiobook is matched to it when it arrives.');
        $this->assertSame((int) $theirs->id, $other->fresh()->book_request_id);
    }

    public function test_the_library_has_the_book_already(): void
    {
        $book = $this->book('The Hidden Garden', 'Ada Wren');
        $audiobook = $this->audiobook();

        $json = $this->ask($audiobook)->assertStatus(422)->json();
        $this->assertSame([
            'message' => 'The library has “The Hidden Garden” already: if it is this audiobook\'s book, choose “It’s this one”.',
            'code' => 'in_library',
            'novel_id' => $book->id,
        ], $json);
        $this->assertSame(0, NovelRequest::count());
        $this->assertNull($audiobook->fresh()->book_request_id);
    }

    public function test_readers_are_refused_as_for_matching(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $audiobook = $this->audiobook();
        $token = $this->tokenFor($reader);

        $match = $this->asToken($token)->postJson("/api/v1/audiobooks/{$audiobook->id}/match", ['novel_id' => null]);
        $match->assertForbidden();
        $this->asToken($token)->getJson("/api/v1/audiobooks/{$audiobook->id}/book-matches")->assertStatus($match->getStatusCode());
        $this->asToken($token)->postJson("/api/v1/audiobooks/{$audiobook->id}/ask-ebook")->assertStatus($match->getStatusCode());
        $this->assertSame(0, NovelRequest::count());

        // The owner's token.
        $owner = $this->tokenFor($this->owner());
        $this->asToken($owner)->getJson("/api/v1/audiobooks/{$audiobook->id}/book-matches")->assertOk();
        $this->asToken($owner)->postJson("/api/v1/audiobooks/{$audiobook->id}/ask-ebook")->assertCreated();
    }

    // --- Matched by hand while it waits --------------------------------------------------

    public function test_matching_to_a_book_closes_its_pending_ebook_request(): void
    {
        $audiobook = $this->audiobook();
        $request = NovelRequest::findOrFail($this->ask($audiobook)->assertCreated()->json('request.id'));
        $book = $this->book('Tales of the Garden', 'Ada Wren');

        $json = $this->postJson("/api/v1/audiobooks/{$audiobook->id}/match", ['novel_id' => $book->id])->assertOk()->json();

        // The answer's shape is as before; ebook_asked reads false by itself.
        $this->assertSame(['audiobook'], array_keys($json));
        $this->assertSame((int) $book->id, $json['audiobook']['novel_id']);
        $this->assertFalse($json['audiobook']['ebook_asked']);
        $request->refresh();
        $this->assertSame(NovelRequest::STATUS_APPROVED, $request->status);
        $this->assertSame((int) $book->id, (int) $request->novel_id);
        $this->assertNotNull($request->available_at);
        $this->assertNull($audiobook->fresh()->book_request_id);

        // Left standalone instead: the request stays as it is.
        $other = $this->audiobook('The Lost Key');
        $waiting = NovelRequest::findOrFail($this->ask($other)->assertCreated()->json('request.id'));
        $this->postJson("/api/v1/audiobooks/{$other->id}/match", ['novel_id' => null])->assertOk()->assertJsonPath('audiobook.ebook_asked', true);
        $this->assertTrue($waiting->fresh()->isPending());
        $this->assertSame((int) $waiting->id, $other->fresh()->book_request_id);
    }

    // --- status and ebook_asked --------------------------------------------------------

    public function test_a_missing_audiobook_answers_404_with_its_code_on_the_api_only(): void
    {
        $gone = ['message' => 'That audiobook does not exist.', 'code' => 'audiobook_missing'];

        $this->getJson('/api/v1/audiobooks/999')->assertNotFound()->assertExactJson($gone);
        $this->getJson('/api/v1/audiobooks/999/book-matches')->assertNotFound()->assertExactJson($gone);
        $this->postJson('/api/v1/audiobooks/999/ask-ebook')->assertNotFound()->assertExactJson($gone);
        $this->postJson('/api/v1/audiobooks/999/match', ['novel_id' => null])->assertNotFound()->assertExactJson($gone);
        $this->putJson('/api/v1/audiobooks/999/progress', ['position_ms' => 1, 'speed' => 1])->assertNotFound()->assertExactJson($gone);

        // One that was removed (soft-deleted) answers the same.
        $removed = $this->audiobook('Removed');
        $removed->delete();
        $this->getJson("/api/v1/audiobooks/{$removed->id}/book-matches")->assertNotFound()->assertJsonPath('code', 'audiobook_missing');

        // A route the server does not have: a 404 without the code.
        $this->getJson('/api/v1/audiobooks/999/no-such-endpoint')->assertNotFound()->assertJsonMissingPath('code');

        // The website's audiobook page keeps its own 404 page.
        $page = $this->get('/audiobooks/999')->assertNotFound();
        $this->assertStringNotContainsString('audiobook_missing', (string) $page->getContent());
        $this->assertStringContainsString('<html', (string) $page->getContent());
    }

    public function test_the_audiobook_json_has_its_status_and_ebook_asked(): void
    {
        $audiobook = $this->audiobook();
        $plain = $this->audiobook('Not Asked', 'Bo Lark');

        $list = collect($this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
        $this->assertSame(['unmatched', false], [$list[$audiobook->id]['status'], $list[$audiobook->id]['ebook_asked']]);

        $request = NovelRequest::findOrFail($this->ask($audiobook)->assertCreated()->json('request.id'));
        $list = collect($this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
        $this->assertSame(['unmatched', true], [$list[$audiobook->id]['status'], $list[$audiobook->id]['ebook_asked']]);
        $this->assertFalse($list[$plain->id]['ebook_asked']);
        $this->getJson("/api/v1/audiobooks/{$audiobook->id}")->assertOk()
            ->assertJsonPath('audiobook.status', 'unmatched')->assertJsonPath('audiobook.ebook_asked', true);

        $book = $this->book('The Hidden Garden', 'Ada Wren');
        app(Requests::class)->approve($request, $this->owner(), ['novel_id' => $book->id]);
        $this->getJson("/api/v1/audiobooks/{$audiobook->id}")->assertOk()
            ->assertJsonPath('audiobook.status', 'ready')->assertJsonPath('audiobook.ebook_asked', false);
    }

    public function test_the_list_takes_a_fixed_number_of_queries(): void
    {
        $count = function (int $n): int {
            Audiobook::query()->forceDelete();
            NovelRequest::query()->delete();
            for ($i = 0; $i < $n; $i++) {
                $a = $this->audiobook("Story {$i} " . uniqid(), 'Ada Wren');
                // Every one waits on a request of its own.
                app(Requests::class)->createBookForAudiobook($this->owner(), $a, "Story {$i}");
            }
            $this->getJson('/api/v1/audiobooks')->assertOk();
            AudiobookLibrary::forgetNovelMap();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $list = $this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks');
            DB::disableQueryLog();
            $this->assertCount($n, array_filter($list, fn($a) => $a['ebook_asked']));

            return count(DB::getQueryLog());
        };

        $this->assertSame($count(1), $count(5), 'The list\'s queries grow with the number of audiobooks');
    }
}
