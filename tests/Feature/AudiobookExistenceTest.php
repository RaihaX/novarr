<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\Audible;
use App\Audiobooks\AudiobookExistence;
use App\DownloadWanted;
use App\Downloads\WantedList;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Requests\Requests;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * An audiobook can be requested or wanted only when one exists
 * (App\Audiobooks\AudiobookExistence: Audible lists it): the rule itself,
 * and its two gates (Requests::create(), WantedList::monitorAudiobook()).
 * Audible is faked: a store answers by the title asked, and with an author
 * only when each word of it is in one of the product's authors, as Audible
 * does.
 */
class AudiobookExistenceTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const REGIONS = ['api.audible.com' => 'us', 'api.audible.co.uk' => 'uk', 'api.audible.com.au' => 'au'];

    private const KOBE = 'No audiobook of “Kobe” by The Los Angeles Daily News is listed on Audible, so there is nothing to look for. If one comes out later, ask again then.';

    /** @var array<string, array<string, list<array>>|int> region => title => products, or the status it fails with */
    private array $stores = [];

    /** @var list<array{0: string, 1: string, 2: ?string}> [region, title, author] of every search, in order */
    private array $asked = [];

    /** @var list<int> num_results of every search, in order */
    private array $limits = [];

    /** Google Books' one result: [title, publishedDate]. */
    private array $google = ['Kobe', '2020-01-01'];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Bus::fake([SearchWanted::class]);
        config([
            'novarr.audiobooks.sources' => ['audible'],
            'novarr.audiobooks.audible_region' => 'us',
            'novarr.audiobooks.audible_fallback_regions' => ['uk', 'au'],
            'novarr.downloads.language' => 'en',
            // Set up, so a new want queues its search (SearchWanted, faked).
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.downloads.auto_search' => true,
        ]);
        Http::fake(function (HttpRequest $request) {
            if (str_contains($request->url(), 'googleapis.com')) {
                return Http::response(['items' => [['id' => 'g1', 'volumeInfo' => [
                    'title' => $this->google[0], 'authors' => ['Ada Wren'], 'publishedDate' => $this->google[1],
                    'canonicalVolumeLink' => 'https://books.google.com/books?id=g1',
                ]]]]);
            }
            if (str_contains($request->url(), 'openlibrary.org')) {
                return Http::response(['docs' => []]);
            }
            $region = self::REGIONS[(string) parse_url($request->url(), PHP_URL_HOST)] ?? null;
            if ($region === null) {
                return Http::response('unexpected ' . $request->url(), 599);
            }
            $title = (string) ($request->data()['title'] ?? '');
            $author = $request->data()['author'] ?? null;
            $this->asked[] = [$region, $title, $author];
            $this->limits[] = (int) $request->data()['num_results'];
            $store = $this->stores[$region] ?? [];
            if (is_int($store)) {
                return Http::response('', $store);
            }

            return Http::response(['products' => array_values(array_filter($store[$title] ?? [], fn(array $p) => self::byAuthor($p, $author)))]);
        });
    }

    // --- Helpers -----------------------------------------------------------------

    private static function product(string $title, array $authors = [], array $more = []): array
    {
        return $more + [
            'asin' => strtoupper(substr(sha1($title . json_encode([$authors, $more])), 0, 10)),
            'title' => $title,
            'authors' => array_map(fn($name) => ['name' => $name], $authors),
            'language' => 'english',
            'content_type' => 'Product',
            'content_delivery_type' => 'SinglePartBook',
        ];
    }

    /** Audible's author filter: every word asked is in the product's authors (or it names none, so rules on those can be tested). */
    private static function byAuthor(array $product, ?string $author): bool
    {
        $names = strtolower(\Illuminate\Support\Str::ascii(implode(' ', array_column($product['authors'], 'name'))));

        return $author === null || $names === ''
            || array_diff(explode(' ', strtolower($author)), preg_split('/[^a-z0-9]+/', $names)) === [];
    }

    private function exists(string $title, ?string $author = null): ?bool
    {
        return app(AudiobookExistence::class)->exists($title, $author);
    }

    private function book(string $name = 'Kobe', ?string $author = 'The Los Angeles Daily News'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audiobook(string $title): Audiobook
    {
        return Audiobook::create(['title' => $title, 'fingerprint' => sha1($title), 'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);
    }

    private function ask(User $user, string $title)
    {
        return $this->asToken($this->tokenFor($user))->postJson('/api/v1/requests', ['title' => $title, 'medium' => 'audiobook']);
    }

    private function assertNothingMade(): void
    {
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame(0, DownloadWanted::count());
        Bus::assertNotDispatched(SearchWanted::class);
    }

    // --- The rule ------------------------------------------------------------------

    /** @return array<string, array{0: array, 1: string, 2: ?string, 3: ?bool}> */
    public static function rules(): array
    {
        $clear = ['James Clear'];

        return [
            'listed' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear)]]], 'Atomic Habits', 'James Clear', true],
            'listed in no store' => [[], 'Kobe', 'The Los Angeles Daily News', false],
            'only a podcast' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear, ['content_type' => 'Podcast', 'content_delivery_type' => 'PodcastParent'])]]], 'Atomic Habits', 'James Clear', false],
            'only another language' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear, ['language' => 'french'])]]], 'Atomic Habits', 'James Clear', false],
            'a language that cannot be read' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear, ['language' => 'klingonese'])]]], 'Atomic Habits', 'James Clear', false],
            'no language given' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear, ['language' => null])]]], 'Atomic Habits', 'James Clear', true],
            'after one that does not count' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear, ['language' => 'hindi']), self::product('Atomic Habits', $clear)]]], 'Atomic Habits', 'James Clear', true],
            'only in a fallback store' => [['au' => ['Atomic Habits' => [self::product('Atomic Habits', $clear)]]], 'Atomic Habits', 'James Clear', true],
            'by the part after the colon' => [['us' => ['The Final Empire' => [self::product('The Final Empire', ['Brandon Sanderson'], ['subtitle' => 'Mistborn Book 1'])]]], 'Mistborn: The Final Empire', 'Brandon Sanderson', true],
            'by the part before the colon' => [['us' => ['Atomic Habits' => [self::product('Atomic Habits', $clear)]]], 'Atomic Habits: An Easy Way', 'James Clear', true],
            'named otherwise, the author agreeing' => [['us' => ['Mistborn: The Final Empire' => [self::product('The Final Empire', ['Brandon Sanderson'], ['subtitle' => 'Mistborn Book 1'])]]], 'Mistborn: The Final Empire', 'Brandon Sanderson', true],
            'by another author' => [['us' => ['Kobe' => [self::product('Kobe', ['Roland Lazenby'])]]], 'Kobe', 'Jane Smith', false],
            'no author asked, the same title' => [['us' => ['Kobe' => [self::product('Kobe', ['Roland Lazenby'])]]], 'Kobe', null, true],
            'no author asked, only a title with the word' => [['us' => ['Kobe' => [self::product('Showboat', ['Roland Lazenby'], ['subtitle' => 'The Life of Kobe Bryant'])]]], 'Kobe', ' ', false],
            'no author listed, the same title' => [['us' => ['Kobe' => [self::product('Kobe')]]], 'Kobe', 'Jane Smith', true],
            'no author listed, another title' => [['us' => ['Kobe' => [self::product('Remembering Kobe Bryant')]]], 'Kobe', 'Jane Smith', false],
            'Audible down' => [['us' => 500, 'uk' => 500, 'au' => 500], 'Kobe', 'Jane Smith', null],
            'a fallback store down' => [['uk' => 500], 'Kobe', 'Jane Smith', null],
            'the home store down, though a fallback lists it' => [['us' => 500, 'uk' => ['Kobe' => [self::product('Kobe', ['Jane Smith'])]]], 'Kobe', 'Jane Smith', null],
            'a fallback store down, the home store lists it' => [['us' => ['Kobe' => [self::product('Kobe', ['Jane Smith'])]], 'uk' => 500], 'Kobe', 'Jane Smith', true],
            'co-authors' => [['us' => ['Rebellion' => [self::product('Rebellion', ['C. M. Raymond', 'L. E. Barbant', 'Michael Anderle'])]]], 'Rebellion', 'Michael Anderle, Cm Raymond, le Barbant', true],
            'under the pen name only' => [['us' => ['Jackers' => [self::product('Warstrider: Jackers', ['Ian Douglas'])]]], 'Jackers', 'William H. Keith Jr., Ian Douglas', true],
            'a middle initial' => [['us' => ["The Sorcerer's Ascension" => [self::product("The Sorcerer's Ascension", ['Brock Deskins'])]]], "The Sorcerer's Ascension", 'Brock E. Deskins', true],
            'an accent, and an illustrator listed' => [['us' => ['Dungeon' => [self::product('Dungeon', ['Fujino Omori', 'Suzuhito Yasuda - illustrator'])]]], 'Dungeon', 'Fujino Ōmori', true],
            'the family name first' => [['us' => ['The Three-Body Problem' => [self::product('The Three-Body Problem', ['Cixin Liu', 'Ken Liu - translator'])]]], 'The Three-Body Problem', 'Liu Cixin, Ken Liu', true],
            'the family name first, alone' => [['us' => ['The Three-Body Problem' => [self::product('The Three-Body Problem', ['Cixin Liu', 'Ken Liu - translator'])]]], 'The Three-Body Problem', 'Liu Cixin', true],
            'the family name first, another person' => [['us' => ['The Three-Body Problem' => [self::product('The Three-Body Problem', ['Cixin Wang'])]]], 'The Three-Body Problem', 'Liu Cixin', false],
            'the same surname, another person' => [['us' => ['Warfare' => [self::product('Corporate Warfare', ['Shane Walker'])]]], 'Warfare', 'John Walker', false],
        ];
    }

    #[DataProvider('rules')]
    public function test_whether_an_audiobook_exists(array $stores, string $title, ?string $author, ?bool $expected): void
    {
        $this->stores = $stores;
        $this->assertSame($expected, $this->exists($title, $author));
        $this->assertNotEmpty($this->asked);
    }

    public function test_what_is_asked_and_in_which_order(): void
    {
        config(['novarr.audiobooks.audible_fallback_regions' => ['uk']]);
        $this->assertFalse($this->exists('Dune (Dune #1)', 'Frank Herbert'));
        $this->assertSame([['us', 'Dune', 'herbert'], ['uk', 'Dune', 'herbert']], $this->asked);

        $this->asked = [];
        $this->assertFalse($this->exists('Mistborn: The Final Empire [Book 1]', null));
        $this->assertSame([
            ['us', 'Mistborn: The Final Empire', null], ['us', 'Mistborn', null], ['us', 'The Final Empire', null],
            ['uk', 'Mistborn: The Final Empire', null], ['uk', 'Mistborn', null], ['uk', 'The Final Empire', null],
        ], $this->asked);

        // The same title twice is asked once; nothing usable to ask is "could not tell".
        $this->asked = [];
        $this->assertFalse($this->exists('Kobe: KOBE', null));
        $this->assertSame(['Kobe: KOBE', 'Kobe'], array_values(array_unique(array_column($this->asked, 1))));
        $this->asked = [];
        $this->assertNull($this->exists('  ', 'Jane Smith'));
        $this->assertNull($this->exists('V', 'Jane Smith'));
        $this->assertSame([], $this->asked);
    }

    public function test_an_author_is_asked_for_by_surname_one_person_at_a_time(): void
    {
        config(['novarr.audiobooks.audible_fallback_regions' => []]);
        $this->assertFalse($this->exists('Jackers', 'William H. Keith Jr., Ian Douglas'));
        $this->assertSame(['keith', 'douglas'], array_column($this->asked, 2), 'no "jr"');

        // Three people at most, each once; every title for each.
        $this->asked = [];
        $this->assertFalse($this->exists('One: Two', 'Ann Lee; Bob Lee; Cy Moss; Di Nash; Ed Orr'));
        $this->assertSame(['lee', 'moss', 'nash', 'lee', 'moss', 'nash', 'lee', 'moss', 'nash'], array_column($this->asked, 2));
        $this->assertSame([10], array_values(array_unique($this->limits)));
    }

    public function test_an_author_who_names_nobody_is_no_author(): void
    {
        $this->stores = ['us' => ['Dune' => [self::product('Dune', ['Frank Herbert'])]]];
        $this->assertTrue($this->exists('Dune', 'Unknown'));
        $this->assertSame([['us', 'Dune', null]], $this->asked);
        $this->assertSame([25], $this->limits);
        Http::assertSent(fn(HttpRequest $r) => !array_key_exists('author', $r->data()));
    }

    public function test_the_first_search_not_answered_ends_it(): void
    {
        $this->stores = ['us' => 500];
        $this->assertNull($this->exists('Mistborn: The Final Empire', 'Brandon Sanderson, Janci Patterson'));
        Http::assertSentCount(1);
    }

    public function test_a_title_typed_with_its_author_is_read_as_both(): void
    {
        $podcast = self::product("Frank Herbert's Dune", [], ['content_type' => 'Podcast']);
        $this->stores = ['us' => [
            'Dune by Frank Herbert' => [$podcast],
            'Dune' => [self::product('Dune', ['Frank Herbert'])],
            'Stand by Me' => [self::product('Stand by Me', ['Jane Smith'])],
        ]];
        $this->assertTrue($this->exists('Dune by Frank Herbert'));
        $this->assertSame([['us', 'Dune by Frank Herbert', null], ['us', 'Dune', 'herbert']], $this->asked);

        // A title with the word in it is found as it is.
        $this->asked = [];
        $this->assertTrue($this->exists('Stand by Me'));
        $this->assertSame([['us', 'Stand by Me', null]], $this->asked);

        // The last " by ", in any case.
        $this->stores = ['us' => ['Stand by Me' => [self::product('Stand by Me', ['Jane Smith'])]]];
        $this->assertTrue($this->exists('Stand by Me BY Jane Smith'));

        // By another person, or with the author given: not split into a match.
        $this->stores = ['us' => ['Dune' => [self::product('Dune', ['Frank Herbert'])]]];
        $this->assertFalse($this->exists('Dune by Jane Herbert'));
        $this->asked = [];
        $this->assertFalse($this->exists('Dune by Frank Herbert', 'Frank Herbert'));
        $this->assertNotContains('Dune', array_column($this->asked, 1));
    }

    public function test_switched_off_it_cannot_tell_and_asks_nothing(): void
    {
        config(['novarr.audiobooks.require_existing' => false]);
        $this->assertFalse(AudiobookExistence::enabled());
        $this->assertNull($this->exists('Kobe', 'Jane Smith'));

        config(['novarr.audiobooks.require_existing' => true, 'novarr.audiobooks.sources' => ['itunes']]);
        $this->assertFalse(AudiobookExistence::enabled());
        $this->assertNull($this->exists('Kobe', 'Jane Smith'));
        Http::assertNothingSent();
    }

    public function test_a_product_says_whether_it_is_a_podcast(): void
    {
        $this->assertFalse(Audible::product(self::product('Kobe'))['podcast']);
        $this->assertTrue(Audible::product(self::product('Kobe', [], ['content_type' => 'Podcast']))['podcast']);
    }

    // --- Requests ------------------------------------------------------------------

    public function test_a_title_without_an_audiobook_cannot_be_requested(): void
    {
        $this->enableSignIn();
        $message = 'No audiobook of “Kobe” is listed on Audible, so there is nothing to look for. If one comes out later, ask again then.';
        $this->ask($this->makeReader(), 'Kobe')->assertStatus(422)->assertExactJson(['message' => $message, 'code' => 'no_audiobook']);
        // Nor by the owner.
        $this->ask($this->owner(), 'Kobe')->assertStatus(422)->assertJsonPath('code', 'no_audiobook');
        $this->assertNothingMade();
    }

    public function test_the_book_itself_is_requested_without_asking_audible(): void
    {
        $this->enableSignIn();
        $this->asToken($this->tokenFor($this->makeReader()))->postJson('/api/v1/requests', ['title' => 'Kobe', 'medium' => 'book'])->assertCreated();
        $this->assertSame([], $this->asked);
    }

    public function test_a_title_with_an_audiobook_is_requested_as_before(): void
    {
        $this->enableSignIn();
        $this->stores = ['us' => ['Atomic Habits' => [self::product('Atomic Habits', ['James Clear'])]]];
        $id = $this->ask($this->makeReader(), 'Atomic Habits')->assertCreated()->assertJsonPath('request.medium', 'audiobook')->json('request.id');
        $this->assertSame($id, (int) DownloadWanted::sole()->novel_request_id);
        Bus::assertDispatchedTimes(SearchWanted::class, 1);
    }

    public function test_a_request_is_made_when_audible_cannot_be_asked(): void
    {
        $this->enableSignIn();
        $this->stores = ['us' => 500, 'uk' => 500, 'au' => 500];
        $this->ask($this->makeReader(), 'Kobe')->assertCreated();
        $this->assertCount(1, $this->asked);
        $this->assertSame(1, DownloadWanted::count());
    }

    public function test_a_title_not_out_yet_is_requested_without_asking_audible(): void
    {
        $this->enableSignIn();
        $token = $this->tokenFor($this->makeReader());
        $ask = function (string $title, string $day) use ($token) {
            $this->google = [$title, $day];
            $id = $this->asToken($token)->postJson('/api/v1/requests/searches', ['q' => $title, 'medium' => 'book'])->assertStatus(202)->json('search.id');
            $key = $this->asToken($token)->getJson("/api/v1/requests/searches/{$id}")->assertOk()->json('search.results.0.key');

            return $this->asToken($token)->postJson('/api/v1/requests', ['search_id' => $id, 'key' => $key, 'format' => 'audiobook']);
        };

        $day = now()->addMonth()->toDateString();
        $ask('Ember Tide', $day)->assertCreated()->assertJsonPath('request.release_date', $day)->assertJsonPath('request.unreleased', true);
        $this->assertSame([], $this->asked);

        // The same, out already: checked.
        $ask('Quiet Orchard', now()->subMonth()->toDateString())->assertStatus(422)->assertJsonPath('code', 'no_audiobook')
            ->assertJsonPath('message', AudiobookExistence::refusal('Quiet Orchard', 'Ada Wren'));
        $this->assertSame(['wren', 'wren', 'wren'], array_column($this->asked, 2));
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_an_open_request_is_joined_without_asking_audible(): void
    {
        $this->enableSignIn();
        $sam = $this->makeReader();
        config(['novarr.audiobooks.require_existing' => false]);
        $this->ask($sam, 'Kobe')->assertCreated();
        config(['novarr.audiobooks.require_existing' => true]);

        $this->ask($this->makeReader('kim', 'Kim'), 'Kobe')->assertOk()->assertJsonPath('joined', true);
        $this->ask($sam, 'Kobe')->assertStatus(409)->assertJsonPath('code', 'already_requested');
        $this->assertSame([], $this->asked);
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_an_audiobook_of_the_library_is_still_refused_as_in_the_library(): void
    {
        $this->enableSignIn();
        $audiobook = $this->audiobook('Kobe');
        $this->ask($this->makeReader(), 'Kobe')->assertStatus(409)
            ->assertJsonPath('code', 'in_library')->assertJsonPath('audiobook_id', $audiobook->id);
        $this->assertSame([], $this->asked);
    }

    public function test_an_audiobook_of_audibles_catalogue_is_never_checked(): void
    {
        $owner = $this->owner();
        $item = fn(string $title) => ['title' => $title, 'author' => 'Jane Smith', 'cover_url' => null, 'description' => null, 'url' => 'https://www.audible.com/pd/B000000001', 'release_date' => null];

        // The library has the book, then one it does not have.
        $book = $this->book('Kobe', 'Jane Smith');
        $made = app(Requests::class)->createAudiobookFromCatalogue($owner, $item('Kobe'));
        $this->assertSame([false, $book->id], [$made['joined'], $made['book_id']]);
        $made = app(Requests::class)->createAudiobookFromCatalogue($owner, $item('Another Title'));
        $this->assertSame([false, null], [$made['joined'], $made['book_id']]);

        $this->assertSame([], $this->asked);
        $this->assertSame(2, NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)->count());
        $this->assertArrayNotHasKey('known_to_exist', $made['request']->fresh()->getAttributes());
    }

    // --- A book's page ----------------------------------------------------------------

    public function test_a_reader_cannot_ask_for_a_books_audiobook_nobody_made(): void
    {
        $this->enableSignIn();
        $sam = $this->makeReader();
        $book = $this->book();
        $this->asSignedIn($sam)->post(route('novels.audiobook_ask', $book->id))->assertRedirect()->assertSessionHas('error', self::KOBE);
        $this->asToken($this->tokenFor($sam))->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertStatus(422)
            ->assertExactJson(['message' => self::KOBE, 'code' => 'cannot_ask']);

        // With requests off the ask is the book's own want: refused too.
        config(['novarr.requests.enabled' => false]);
        $this->asToken($this->tokenFor($sam))->postJson("/api/v1/novels/{$book->id}/audiobook/ask")->assertStatus(422)
            ->assertExactJson(['message' => self::KOBE, 'code' => 'cannot_ask']);
        $this->assertNothingMade();
        Mail::assertNothingSent();
    }

    public function test_the_owner_cannot_want_a_books_audiobook_nobody_made(): void
    {
        $owner = $this->enableSignIn();
        $book = $this->book();
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $book->id), ['want' => 1])->assertRedirect()->assertSessionHas('error', self::KOBE);
        $this->assertNothingMade();
    }

    public function test_the_owner_wants_a_books_audiobook_that_exists_and_stops_wanting_it(): void
    {
        $owner = $this->enableSignIn();
        $book = $this->book('Atomic Habits', 'James Clear');
        $this->stores = ['us' => ['Atomic Habits' => [self::product('Atomic Habits', ['James Clear'])]]];
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $book->id), ['want' => 1])->assertRedirect()->assertSessionHas('success');
        $this->assertTrue((bool) WantedList::audiobookFor($book->id)->monitored);
        Bus::assertDispatchedTimes(SearchWanted::class, 1);

        // Off (even once Audible no longer lists it): asks nothing.
        [$this->stores, $this->asked] = [[], []];
        $this->asSignedIn($owner)->post(route('novels.audiobook_monitor', $book->id), ['want' => 0])->assertRedirect()->assertSessionHas('success');
        $this->assertNull(WantedList::audiobookFor($book->id));
        $this->assertSame([], $this->asked);
    }

    public function test_only_a_new_want_is_checked(): void
    {
        $book = $this->book();
        config(['novarr.audiobooks.require_existing' => false]);
        $row = app(WantedList::class)->monitorAudiobook($book);
        config(['novarr.audiobooks.require_existing' => true]);

        $this->assertSame($row->id, app(WantedList::class)->monitorAudiobook($book)->id, 'wanted already: left alone');
        $this->assertSame([], $this->asked);

        $row->forceFill(['monitored' => false])->save();
        try {
            app(WantedList::class)->monitorAudiobook($book);
            $this->fail('An unmonitored one is newly wanted: checked.');
        } catch (\App\Downloads\DownloadFailed $e) {
            $this->assertSame(self::KOBE, $e->getMessage());
        }
        $this->assertFalse((bool) $row->fresh()->monitored);
    }
}
