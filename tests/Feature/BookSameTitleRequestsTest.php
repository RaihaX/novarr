<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelRequest;
use App\Scraping\Fetcher;
use App\Services\DuplicateSeries;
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
 * Two books can share a title. The library's "Defiant" by one author is not
 * a catalogue's "Defiant" by another (DuplicateSeries::match(): a book's
 * title matches only when the authors do not contradict): the other one is
 * not marked in_library in a search and can be requested. The same author,
 * or a side that names no author, is still the library's book.
 */
class BookSameTitleRequestsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const TITLE = 'Defiant';

    private string $readerToken;

    /** The catalogue's author for the result. */
    private string $author = 'Brandon Sanderson';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Bus::fake([\App\Jobs\RunNovelCommand::class, \App\Jobs\FinishNovelCheck::class]);
        FakeRequestSource::register();
        $this->app->instance(Fetcher::class, new FakeFetcher());
        config(['novarr.downloads.auto_search' => false]);

        $this->enableSignIn();
        $this->readerToken = $this->tokenFor($this->makeReader());

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_contains($url, 'googleapis.com')) {
                return Http::response(['items' => [
                    ['id' => 'd4', 'volumeInfo' => [
                        'title' => self::TITLE, 'authors' => [$this->author], 'description' => 'The fourth Skyward novel.',
                        'canonicalVolumeLink' => 'https://books.google.com/books/about/Defiant.html?id=d4',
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

    private function libraryBook(?string $author, string $name = self::TITLE, array $extra = []): Novel
    {
        return Novel::create($extra + [
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . '|' . $author),
        ]);
    }

    /** A finished book search: the search record. */
    private function search(): array
    {
        $id = $this->asToken($this->readerToken)->postJson('/api/v1/requests/searches', ['q' => 'defiant', 'medium' => 'book'])
            ->assertStatus(202)->json('search.id');

        return $this->asToken($this->readerToken)->getJson("/api/v1/requests/searches/{$id}")->assertOk()->json('search');
    }

    private function ask()
    {
        $search = $this->search();
        $this->assertSame(self::TITLE, $search['results'][0]['title']);

        return $this->asToken($this->readerToken)->postJson('/api/v1/requests', ['search_id' => $search['id'], 'key' => $search['results'][0]['key']]);
    }

    public function test_the_same_title_by_another_author_is_not_in_the_library_and_can_be_requested(): void
    {
        $this->libraryBook('Karina Halle');

        $result = $this->search()['results'][0];
        $this->assertSame('Brandon Sanderson', $result['author']);
        $this->assertFalse($result['in_library'], 'the library has another Defiant');
        $this->assertNull($result['novel_id']);

        $response = $this->ask()->assertCreated();
        $this->assertSame(self::TITLE, $response->json('request.title'));
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_the_same_title_by_the_same_author_is_the_librarys_book(): void
    {
        $book = $this->libraryBook('Sanderson, Brandon');

        $result = $this->search()['results'][0];
        $this->assertTrue($result['in_library']);
        $this->assertSame($book->id, $result['novel_id']);
        $this->ask()->assertStatus(409)->assertJsonPath('code', 'in_library')->assertJsonPath('novel_id', $book->id);
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_a_library_book_without_an_author_still_counts_as_that_title(): void
    {
        $book = $this->libraryBook(null);

        $this->assertSame($book->id, $this->search()['results'][0]['novel_id']);
        $this->ask()->assertStatus(409)->assertJsonPath('code', 'in_library');
    }

    public function test_with_both_in_the_library_each_author_finds_their_own(): void
    {
        $other = $this->libraryBook('Karina Halle');
        $sanderson = $this->libraryBook('Brandon Sanderson');
        $this->assertLessThan($sanderson->id, $other->id, 'the other author came first');

        $duplicates = app(DuplicateSeries::class);
        $index = $duplicates->index();
        $match = fn(?string $author) => $duplicates->match($index, Novel::MEDIUM_BOOK, [self::TITLE], null, $author)['id'] ?? null;

        $this->assertSame($sanderson->id, $match('Brandon Sanderson'));
        $this->assertSame($other->id, $match('Karina Halle'));
        $this->assertSame($other->id, $match(null), 'no author: the title decides, the first book');
        $this->assertNull($match('Dave Bara'), 'a third Defiant is neither');
        $this->assertSame($sanderson->id, $this->search()['results'][0]['novel_id']);
    }

    public function test_a_renamed_books_old_title_respects_the_author_too(): void
    {
        // alternative_titles is not mass-assignable: set as the naming does.
        $book = $this->libraryBook('Karina Halle', 'Halle Stories');
        $book->forceFill(['alternative_titles' => ['Defiant']])->save();

        $duplicates = app(DuplicateSeries::class);
        $index = $duplicates->index();
        $this->assertSame($book->id, $duplicates->match($index, Novel::MEDIUM_BOOK, [self::TITLE], null, 'Karina Halle')['id'] ?? null);
        $this->assertNull($duplicates->match($index, Novel::MEDIUM_BOOK, [self::TITLE], null, 'Brandon Sanderson'));
    }

    public function test_other_media_still_match_on_the_title_alone(): void
    {
        $novel = Novel::create([
            'name' => self::TITLE, 'author' => 'Somebody Else', 'status' => 0, 'group_id' => 1,
            'medium' => Novel::MEDIUM_NOVEL, 'translator_url' => 'https://example.test/novel/defiant',
        ]);

        $duplicates = app(DuplicateSeries::class);
        $match = $duplicates->match($duplicates->index(), Novel::MEDIUM_NOVEL, [self::TITLE], null, 'Brandon Sanderson');
        $this->assertSame($novel->id, $match['id'] ?? null, 'a web novel is identified by its title');
    }
}
