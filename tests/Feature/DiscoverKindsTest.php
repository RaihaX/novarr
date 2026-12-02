<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudibleCatalogue;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Http\Helpers\DiscoverKind;
use App\Http\Helpers\LibraryMedium;
use App\Novel;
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
 * Discover's five kinds (App\Http\Helpers\DiscoverKind, DiscoverController,
 * resources/views/novels/discover.blade.php): the switch and its URLs, the
 * remembered kind, the library links (?medium=) and the old Comics → Manga
 * bookmarks, Manga as the manga sources, Books and Comics as the
 * Requests page's Find panel, and the Audiobooks kind on Audible's catalogue
 * (App\Audiobooks\AudibleCatalogue, DiscoverAudiobooksController): lists,
 * genres, search, the language filter, the cache, the marks and "Get
 * audiobook". Audible is faked (Http::fake): never the network.
 */
class DiscoverKindsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    /** @var list<array> The products Audible's list / search answers with. */
    private array $products = [];

    /** @var list<array<string, string>> The query of every products call Audible got. */
    private array $asked = [];

    private bool $audibleDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Bus::fake();
        config([
            // The tests' environment leaves Audible out (phpunit.xml); the Audiobooks kind needs it.
            'novarr.audiobooks.sources' => ['audible'],
            'novarr.audiobooks.audible_region' => 'us',
            'novarr.downloads.language' => 'en',
            'novarr.prowlarr.url' => '',
            'novarr.prowlarr.api_key' => '',
        ]);
        $this->products = [
            $this->product('B000000001', 'Mistborn', 'Brandon Sanderson'),
            $this->product('B000000002', 'Elantris', 'Brandon Sanderson'),
            $this->product('B000000003', 'Warbreaker', 'Brandon Sanderson', ['series' => [['title' => 'Warbreaker', 'sequence' => '1']]]),
            $this->product('B000000004', 'Die Verratenen', 'Ursula Poznanski', ['language' => 'german']),
            $this->product('B000000005', 'History Hour', 'Some Host', ['content_type' => 'Podcast', 'content_delivery_type' => 'PodcastParent']),
        ];
        Http::fake(function (HttpRequest $request) {
            if ($this->audibleDown) {
                return Http::response('down', 503);
            }
            $url = parse_url($request->url());
            parse_str($url['query'] ?? '', $query);
            if (str_ends_with($url['path'], '/1.0/catalog/categories')) {
                return Http::response(['categories' => [
                    ['id' => '18580606011', 'name' => 'Science Fiction & Fantasy'],
                    ['id' => '18574426011', 'name' => 'Literature & Fiction'],
                ]]);
            }
            if (preg_match('#/1\.0/catalog/products/([A-Z0-9]{10})$#', $url['path'], $m)) {
                foreach ($this->products as $product) {
                    if ($product['asin'] === $m[1]) {
                        return Http::response(['product' => $product]);
                    }
                }

                return Http::response(['product' => ['asin' => $m[1]]]);
            }
            if (str_ends_with($url['path'], '/1.0/catalog/products')) {
                $this->asked[] = $query;

                return Http::response(['products' => $this->products, 'total_results' => 75]);
            }

            return Http::response('not faked', 404);
        });
    }

    private function product(string $asin, string $title, string $author, array $extra = []): array
    {
        return $extra + [
            'asin' => $asin,
            'title' => $title,
            'authors' => [['asin' => 'A1', 'name' => $author], ['name' => 'Someone Else - translator']],
            'narrators' => [['name' => 'Michael Kramer'], ['name' => 'Kate Reading']],
            'runtime_length_min' => 742,
            'language' => 'english',
            'content_type' => 'Product',
            'content_delivery_type' => 'SinglePartBook',
            'release_date' => '2008-07-01',
            'merchandising_summary' => '<p>A story of <b>' . $title . '</b>.</p>',
            'product_images' => ['500' => 'https://m.media-amazon.com/images/I/' . $asin . '._SL500_.jpg'],
        ];
    }

    private function book(string $name, ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audiobook(string $title, ?string $author = 'Brandon Sanderson', ?int $novelId = null): Audiobook
    {
        return Audiobook::create(['title' => $title, 'author' => $author, 'novel_id' => $novelId, 'fingerprint' => sha1($title . uniqid()),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1, 'size_bytes' => 1, 'added_at' => now()]);
    }

    /** The kind the switch marks as shown, from the page. */
    private static function currentKind(string $html): ?string
    {
        return preg_match('#data-kind="([a-z]+)" aria-current="page">#', $html, $m) ? $m[1] : null;
    }

    // ---- The page and its switch ----------------------------------------------

    public function test_each_kind_renders_with_its_heading_and_switch_state(): void
    {
        $cases = [
            'novel' => ['Discover web novels', 'id="discoverSource"'],
            'book' => ['Discover books', 'data-fixed-medium="book"'],
            'audiobook' => ['Discover audiobooks', 'data-discover-audiobooks'],
            'manga' => ['Discover manga', 'const MEDIUM = "manga";'],
            'comic' => ['Discover comics', 'data-fixed-medium="comic"'],
        ];
        foreach ($cases as $kind => [$heading, $marker]) {
            $html = $this->get(route('novels.discover', ['kind' => $kind]))->assertOk()->getContent();
            $this->assertStringContainsString("<title>{$heading} · ", $html, $kind);
            $this->assertStringContainsString("<h1 class=\"page-title mb-0\">{$heading}</h1>", $html, $kind);
            $this->assertStringContainsString($marker, $html, $kind);
            $this->assertSame($kind, self::currentKind($html), $kind);
            // All five, in order, as real links in a labelled nav; one marked as shown.
            $this->assertStringContainsString('<nav class="req-tabs-bar discover-kinds-bar mb-3" aria-label="What to discover">', $html);
            $this->assertMatchesRegularExpression('#role="group" aria-label="Kind" id="discoverKinds">\s*<a href="[^"]*kind=novel"[^>]*>Web Novels</a>\s*<a href="[^"]*kind=book"[^>]*>Books</a>\s*<a href="[^"]*kind=audiobook"[^>]*>Audiobooks</a>\s*<a href="[^"]*kind=manga"[^>]*>Manga</a>\s*<a href="[^"]*kind=comic"[^>]*>Comics</a>\s*</div>#', $html);
            $this->assertSame(1, substr_count($html, 'aria-current="page">' . DiscoverKind::label($kind) . '</a>'), $kind);
            $switch = substr($html, strpos($html, 'aria-label="What to discover"'));
            $switch = substr($switch, 0, strpos($switch, '</nav>'));
            $this->assertSame(1, substr_count($switch, 'aria-current="page"'), "{$kind}: only the shown kind is current");
            // The Comics sub-switch is gone everywhere.
            $this->assertStringNotContainsString('discoverComicKinds', $html, $kind);
            $this->assertStringNotContainsString('discover-subkinds', $html, $kind);
            $this->assertStringNotContainsString('data-medium="manga" aria-current', $html, $kind);
        }
        // Rendering the page never asks Audible (the script does).
        $this->assertSame([], $this->asked);

        // Books: the Find panel with no medium picker, its templates and dialogs once, and the manual way in.
        $books = $this->get(route('novels.discover', ['kind' => 'book']))->getContent();
        $this->assertStringNotContainsString('id="reqMedium"', $books);
        $this->assertSame(1, substr_count($books, 'id="reqResultTpl"'));
        $this->assertSame(1, substr_count($books, 'id="reqNoteDialog"'));
        $this->assertStringContainsString('id="reqDiscover"', $books);
        $this->assertStringContainsString('Discover <span id="reqDiscoverNoun">books</span>', $books);
        $this->assertStringContainsString('href="' . route('books.upload') . '" class="btn btn-secondary" id="discoverUploadBook">Upload a book</a>', $books);
        $this->assertStringNotContainsString('id="reqMine"', $books, 'only the Find panel, not the Requests page');

        // Comics: the comic catalogues (the Find panel fixed to comics) with Manage comics, no source browsing.
        $comics = $this->get(route('novels.discover', ['kind' => 'comic']))->getContent();
        $this->assertStringContainsString('data-fixed-medium="comic"', $comics);
        $this->assertStringNotContainsString('id="reqMedium"', $comics);
        $this->assertStringContainsString('id="discoverManageComics">Manage comics</a>', $comics);
        $this->assertStringNotContainsString('id="discoverSource"', $comics);
        $this->assertStringNotContainsString('>Manual add</a>', $comics);

        // Audiobooks: the lists, the genre picker (filled by the script), the search, the status line.
        $audio = $this->get(route('novels.discover', ['kind' => 'audiobook']))->getContent();
        $this->assertStringContainsString('data-list="bestsellers" aria-pressed="true">Bestsellers</button>', $audio);
        $this->assertStringContainsString('data-list="upcoming" aria-pressed="false">New &amp; coming soon</button>', $audio);
        $this->assertStringContainsString('<option value="">All genres</option>', $audio);
        $this->assertMatchesRegularExpression('#id="abStatus" class="library-status" role="status" aria-live="polite"#', $audio);
        $this->assertStringContainsString('<ul id="abResults" class="disc-grid req-grid mb-4" role="list"', $audio);
        $this->assertStringContainsString('id="abRetry"', $audio);
    }

    public function test_manga_is_its_own_kind_browsing_the_manga_sources(): void
    {
        $manga = $this->get(route('novels.discover', ['kind' => 'manga']))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Discover manga · ', $manga);
        $this->assertStringContainsString('<h1 class="page-title mb-0">Discover manga</h1>', $manga);
        $this->assertStringContainsString('<option value="mangadex">', $manga);
        $this->assertStringNotContainsString('<option value="novelarrow">', $manga);
        $this->assertStringContainsString('const MEDIUM = "manga";', $manga);
        $this->assertStringContainsString('data-type="popular"', $manga);
        $this->assertStringContainsString('href="' . e(route('novels.create', ['medium' => 'manga'])) . '" class="btn btn-secondary">Manual add</a>', $manga);
        $this->assertStringNotContainsString('data-fixed-medium', $manga);
        $this->assertStringNotContainsString('id="discoverManageComics"', $manga);
        $this->assertSame('manga', session(DiscoverKind::SESSION_KEY));
    }

    public function test_library_medium_links_map_to_kinds_and_the_old_redirects_are_gone(): void
    {
        $map = ['novel' => ['novel', 'discoverSource'], 'manga' => ['manga', '<option value="mangadex">'], 'book' => ['book', 'data-fixed-medium="book"'], 'comic' => ['comic', 'data-fixed-medium="comic"']];
        foreach ($map as $medium => [$kind, $marker]) {
            $html = $this->get(route('novels.discover', ['medium' => $medium]))->assertOk()->getContent();
            $this->assertSame($kind, self::currentKind($html), $medium);
            $this->assertStringContainsString($marker, $html, $medium);
            // An explicit library is remembered as the library, as Discover always did.
            $this->assertSame($medium, session(LibraryMedium::SESSION_KEY));
        }
    }

    public function test_old_comics_bookmarks_land_on_manga_or_comics(): void
    {
        // Comics → Manga, as it was bookmarked: the medium wins.
        $manga = $this->get(route('novels.discover', ['kind' => 'comic', 'medium' => 'manga']))->assertOk()->getContent();
        $this->assertSame('manga', self::currentKind($manga));
        $this->assertStringContainsString('<option value="mangadex">', $manga);
        $this->assertStringContainsString('<h1 class="page-title mb-0">Discover manga</h1>', $manga);

        // Comics → Comics, and Comics alone: Comics.
        foreach ([['kind' => 'comic', 'medium' => 'comic'], ['kind' => 'comic']] as $query) {
            $comics = $this->get(route('novels.discover', $query))->assertOk()->getContent();
            $this->assertSame('comic', self::currentKind($comics), http_build_query($query));
            $this->assertStringContainsString('data-fixed-medium="comic"', $comics);
        }

        // Another kind with a medium: the kind asked for, as before.
        $this->assertSame('book', self::currentKind($this->get(route('novels.discover', ['kind' => 'book', 'medium' => 'manga']))->getContent()));
    }

    public function test_the_chosen_kind_is_remembered(): void
    {
        $this->get(route('novels.discover', ['kind' => 'audiobook']))->assertOk();
        $this->assertSame('audiobook', self::currentKind($this->get(route('novels.discover'))->getContent()));

        // Manga and Comics are remembered as themselves.
        $this->get(route('novels.discover', ['kind' => 'manga']))->assertOk();
        $this->assertSame('manga', self::currentKind($this->get(route('novels.discover'))->getContent()));
        $this->get(route('novels.discover', ['kind' => 'comic']))->assertOk();
        $comics = $this->get(route('novels.discover'))->getContent();
        $this->assertSame('comic', self::currentKind($comics));
        $this->assertStringContainsString('data-fixed-medium="comic"', $comics);

        // A fresh session with nothing remembered: the library last shown, else Web Novels.
        $this->flushSession();
        $this->assertSame('novel', self::currentKind($this->get(route('novels.discover'))->getContent()));
        foreach (['book' => 'book', 'manga' => 'manga', 'comic' => 'comic', 'novel' => 'novel'] as $library => $kind) {
            $this->flushSession();
            $this->withSession([LibraryMedium::SESSION_KEY => $library]);
            $this->assertSame($kind, self::currentKind($this->get(route('novels.discover'))->getContent()), $library);
        }

        // Junk is ignored.
        $this->flushSession();
        $this->withSession([LibraryMedium::SESSION_KEY => 'book']);
        $this->assertSame('book', self::currentKind($this->get(route('novels.discover', ['kind' => 'films']))->getContent()));
    }

    public function test_an_old_session_from_the_comics_sub_switch_does_not_error(): void
    {
        // Before Manga was a kind: Comics remembered, with its Manga | Comics choice.
        $this->withSession([DiscoverKind::SESSION_KEY => 'comic', 'discover_comic_medium' => 'manga']);
        $html = $this->get(route('novels.discover'))->assertOk()->getContent();
        $this->assertSame('comic', self::currentKind($html));
        $this->assertStringContainsString('data-fixed-medium="comic"', $html);

        // Junk in either key is ignored too.
        $this->flushSession();
        $this->withSession([DiscoverKind::SESSION_KEY => ['comic'], 'discover_comic_medium' => 42, LibraryMedium::SESSION_KEY => 'manga']);
        $this->assertSame('manga', self::currentKind($this->get(route('novels.discover'))->assertOk()->getContent()));

        // Without requests the old Comics session falls back as any kind not offered.
        config(['novarr.requests.enabled' => false]);
        $this->flushSession();
        $this->withSession([DiscoverKind::SESSION_KEY => 'comic', 'discover_comic_medium' => 'comic']);
        $this->assertSame('novel', self::currentKind($this->get(route('novels.discover'))->assertOk()->getContent()));
    }

    public function test_web_novels_and_manga_list_their_sources_as_before(): void
    {
        $novel = $this->get(route('novels.discover', ['kind' => 'novel']))->assertOk()->getContent();
        $this->assertStringContainsString('<option value="novelarrow">', $novel);
        $this->assertStringNotContainsString('<option value="mangadex">', $novel);
        $this->assertStringContainsString('const MEDIUM = "novel";', $novel);
        $this->assertStringContainsString('href="' . e(route('novels.create', ['medium' => 'novel'])) . '" class="btn btn-secondary">Manual add</a>', $novel);
        $this->assertStringContainsString('data-type="popular"', $novel);

        $manga = $this->get(route('novels.discover', ['kind' => 'manga']))->assertOk()->getContent();
        $this->assertStringContainsString('<option value="mangadex">', $manga);
        $this->assertStringNotContainsString('<option value="novelarrow">', $manga);
        $this->assertStringContainsString('href="' . e(route('novels.create', ['medium' => 'manga'])) . '" class="btn btn-secondary">Manual add</a>', $manga);
    }

    public function test_a_reader_is_refused_every_part_of_discover(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $this->asSignedIn($reader);

        $this->get(route('novels.discover', ['kind' => 'book']))->assertStatus(403);
        $this->getJson(route('novels.discover.audiobooks'))->assertStatus(403);
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000001'])->assertStatus(403);
        $this->assertSame(0, NovelRequest::count());
        $this->assertSame([], $this->asked);
    }

    public function test_audiobooks_switched_off_hides_the_kind(): void
    {
        foreach ([['novarr.requests.enabled' => false], ['novarr.audiobooks.sources' => ['itunes']]] as $off) {
            config($off);
            $html = $this->get(route('novels.discover', ['kind' => 'audiobook']))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-kind="audiobook"', $html);
            $this->assertStringNotContainsString('data-discover-audiobooks', $html);
            $this->assertSame('novel', self::currentKind($html), 'falls back to Web Novels');
            $this->getJson(route('novels.discover.audiobooks'))->assertNotFound();
            $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000001'])->assertNotFound();
            config(['novarr.requests.enabled' => true, 'novarr.audiobooks.sources' => ['audible', 'itunes']]);
        }

        // Without requests, Books and Comics go too (they ask through requests); Manga stays.
        config(['novarr.requests.enabled' => false]);
        $this->assertSame(['novel', 'manga'], DiscoverKind::offered());
        foreach ([['kind' => 'comic'], ['medium' => 'comic'], ['kind' => 'book'], ['medium' => 'book']] as $query) {
            $html = $this->get(route('novels.discover', $query))->assertOk()->getContent();
            $this->assertSame('novel', self::currentKind($html), http_build_query($query) . ' falls back to Web Novels');
            $this->assertStringNotContainsString('data-kind="book"', $html);
            $this->assertStringNotContainsString('data-kind="comic"', $html);
            $this->assertStringContainsString('data-kind="manga"', $html);
            $this->assertStringNotContainsString('data-fixed-medium', $html);
        }
        // Manga still works, the old Comics → Manga bookmark included.
        foreach ([['kind' => 'manga'], ['medium' => 'manga'], ['kind' => 'comic', 'medium' => 'manga']] as $query) {
            $html = $this->get(route('novels.discover', $query))->assertOk()->getContent();
            $this->assertSame('manga', self::currentKind($html), http_build_query($query));
            $this->assertStringContainsString('<option value="mangadex">', $html);
        }
    }

    // ---- Audible's lists ---------------------------------------------------------

    public function test_the_lists_ask_audible_for_bestsellers_new_releases_a_genre_a_page_and_a_search(): void
    {
        $this->getJson(route('novels.discover.audiobooks'))->assertOk()->assertJsonPath('list', 'bestsellers');
        $this->getJson(route('novels.discover.audiobooks', ['list' => 'upcoming', 'category' => '18580606011', 'page' => 2]))->assertOk()
            ->assertJsonPath('page', 2)->assertJsonPath('has_more', true);
        $this->getJson(route('novels.discover.audiobooks', ['list' => 'upcoming', 'category' => '18580606011', 'q' => '  mist  born ']))->assertOk()
            ->assertJsonPath('list', 'search');

        [$best, $new, $search] = $this->asked;
        $this->assertSame(['num_results' => '30', 'page' => '1', 'products_sort_by' => 'BestSellers',
            'response_groups' => 'product_desc,contributors,media,series', 'image_sizes' => '500'], $best);
        $this->assertSame('-ReleaseDate', $new['products_sort_by']);
        $this->assertSame('18580606011', $new['category_id']);
        $this->assertSame('2', $new['page']);
        // A search: by keywords in relevance order; the list and genre do not apply.
        $this->assertSame('mist born', $search['keywords']);
        $this->assertSame('Relevance', $search['products_sort_by']);
        $this->assertArrayNotHasKey('category_id', $search);

        // Bad input is refused before Audible is asked.
        $this->getJson(route('novels.discover.audiobooks', ['list' => 'charts']))->assertStatus(422);
        $this->getJson(route('novels.discover.audiobooks', ['category' => '1;drop']))->assertStatus(422);
        $this->getJson(route('novels.discover.audiobooks', ['page' => AudibleCatalogue::MAX_PAGE + 1]))->assertStatus(422);
        $this->assertCount(3, $this->asked);

        // The last page Audible counts (75 results, 30 a page) has no more.
        $this->getJson(route('novels.discover.audiobooks', ['page' => 3]))->assertJsonPath('has_more', false);
    }

    public function test_a_list_holds_only_audiobooks_in_the_library_language_with_their_details_and_genres(): void
    {
        $data = $this->getJson(route('novels.discover.audiobooks'))->assertOk()->json();

        $this->assertTrue($data['success']);
        $this->assertSame(['Mistborn', 'Elantris', 'Warbreaker'], array_column($data['items'], 'title'), 'no German one, no podcast');
        $this->assertSame(2, $data['left_out']);
        $this->assertSame([['id' => 'bestsellers', 'name' => 'Bestsellers'], ['id' => 'upcoming', 'name' => 'New & coming soon']], $data['lists']);
        $this->assertSame(['Literature & Fiction', 'Science Fiction & Fantasy'], array_column($data['categories'], 'name'), 'by name');

        $warbreaker = $data['items'][2];
        $this->assertSame('B000000003', $warbreaker['asin']);
        $this->assertSame('Brandon Sanderson', $warbreaker['author'], 'the translator is not an author');
        $this->assertSame(['Michael Kramer', 'Kate Reading'], $warbreaker['narrators']);
        $this->assertSame(742, $warbreaker['runtime_min']);
        $this->assertSame(2008, $warbreaker['year']);
        $this->assertSame('2008-07-01', $warbreaker['release_date']);
        $this->assertSame('Warbreaker', $warbreaker['series']);
        $this->assertSame('A story of Warbreaker.', $warbreaker['description']);
        $this->assertSame('https://www.audible.com/pd/B000000003', $warbreaker['url']);
        $this->assertNotNull($warbreaker['cover_url']);
        $this->assertFalse($warbreaker['in_library']);
        $this->assertNull($warbreaker['requested']);

        // The library's language decides: in German, only the German one.
        config(['novarr.downloads.language' => 'de']);
        Cache::flush();
        $this->assertSame(['Die Verratenen'], array_column($this->getJson(route('novels.discover.audiobooks'))->json('items'), 'title'));
    }

    public function test_the_lists_are_cached_and_audible_failing_is_a_clean_error(): void
    {
        $this->getJson(route('novels.discover.audiobooks'))->assertOk();
        $this->getJson(route('novels.discover.audiobooks'))->assertOk();
        $this->assertCount(1, $this->asked, 'the second visit is the cached page');

        $this->audibleDown = true;
        $this->getJson(route('novels.discover.audiobooks', ['list' => 'upcoming']))->assertStatus(502)
            ->assertExactJson(['success' => false, 'message' => 'Could not reach Audible. Try again shortly.']);
        // Still served from the cache while Audible is down.
        $this->getJson(route('novels.discover.audiobooks'))->assertOk();
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000001'])->assertStatus(502)->assertJsonPath('code', 'unreachable');
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_items_are_marked_in_the_library_and_requested_by_the_requests_pages_rules(): void
    {
        $listen = $this->audiobook('Mistborn');
        $owner = User::where('role', User::ROLE_ADMIN)->first() ?? $this->owner();
        NovelRequest::create(['user_id' => $owner->id, 'medium' => NovelRequest::MEDIUM_AUDIOBOOK, 'title' => 'Elantris', 'normalized_title' => 'elantris',
            'author' => 'Brandon Sanderson', 'status' => NovelRequest::STATUS_PENDING, 'candidates' => []]);
        $book = $this->book('Warbreaker');
        // The same title by another author is another book: not marked.
        $this->audiobook('Warbreaker', 'Someone Else');

        $items = collect($this->getJson(route('novels.discover.audiobooks'))->json('items'))->keyBy('title');
        $this->assertTrue($items['Mistborn']['in_library']);
        $this->assertSame($listen->id, $items['Mistborn']['audiobook_id']);
        $this->assertSame(route('audiobooks.show', $listen->id), $items['Mistborn']['audiobook_url']);
        $this->assertSame(['status' => 'pending', 'by_me' => true], $items['Elantris']['requested']);
        $this->assertFalse($items['Elantris']['in_library']);
        $this->assertFalse($items['Warbreaker']['in_library']);
        $this->assertSame($book->id, $items['Warbreaker']['book_id']);
        $this->assertNull($items['Warbreaker']['requested']);
    }

    // ---- Get audiobook ---------------------------------------------------------------

    public function test_get_audiobook_makes_the_audiobook_request_and_refuses_a_second(): void
    {
        $made = $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000002'])->assertCreated()
            ->assertJsonPath('joined', false)->assertJsonPath('book_id', null)->assertJsonPath('request.status', 'pending')->json();
        $this->assertStringContainsString('Elantris', $made['message']);

        $request = NovelRequest::sole();
        $this->assertSame(NovelRequest::MEDIUM_AUDIOBOOK, $request->medium);
        $this->assertSame('Elantris', $request->title);
        $this->assertSame('elantris', $request->normalized_title);
        $this->assertSame('Brandon Sanderson', $request->author);
        $this->assertSame('https://www.audible.com/pd/B000000002', $request->link, 'the ASIN is kept in the link');
        $this->assertSame('https://m.media-amazon.com/images/I/B000000002._SL500_.jpg', $request->cover_url);
        $this->assertSame('A story of Elantris.', $request->description);
        $this->assertSame('2008-07-01', $request->release_date?->toDateString());
        $this->assertSame([], $request->candidateList());

        // Now marked requested on the list.
        $items = collect($this->getJson(route('novels.discover.audiobooks'))->json('items'))->keyBy('title');
        $this->assertSame(['status' => 'pending', 'by_me' => true], $items['Elantris']['requested']);

        // A second time: refused as the Requests page refuses it.
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000002'])->assertStatus(409)
            ->assertJsonPath('code', 'already_requested')->assertJsonPath('by_me', true);
        $this->assertSame(1, NovelRequest::count());

        // Only an ASIN is taken, and only one Audible knows as an audiobook in the library's language.
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'not-an-asin'])->assertStatus(422);
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000004'])->assertStatus(422)->assertJsonPath('code', 'not_available');
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000005'])->assertStatus(502);
        $this->assertSame(1, NovelRequest::count());
    }

    public function test_get_audiobook_is_refused_when_the_library_has_the_audiobook(): void
    {
        $listen = $this->audiobook('Mistborn');

        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000001'])->assertStatus(409)
            ->assertJsonPath('code', 'in_library')->assertJsonPath('audiobook_id', $listen->id)
            ->assertJsonPath('audiobook_url', route('audiobooks.show', $listen->id));
        $this->assertSame(0, NovelRequest::count());
    }

    public function test_get_audiobook_is_tied_to_the_library_book_of_that_title_as_its_ask_for_the_audiobook_is(): void
    {
        $book = $this->book('Warbreaker');

        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000003'])->assertCreated()
            ->assertJsonPath('book_id', $book->id);

        $request = NovelRequest::sole();
        $this->assertSame(NovelRequest::MEDIUM_AUDIOBOOK, $request->medium);
        $this->assertSame('Warbreaker', $request->title);
        // Audible's details are kept on the request.
        $this->assertSame('https://www.audible.com/pd/B000000003', $request->link);
        $this->assertSame('A story of Warbreaker.', $request->description);
        // On the wanted list, bound to the book (as the book page's "Ask for the audiobook"), even without Prowlarr.
        $row = DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_request_id', $request->id)->sole();
        $this->assertSame($book->id, (int) $row->novel_id);

        // The book has its audiobook now: the next one is refused as in the library.
        $this->audiobook('Warbreaker', null, $book->id);
        $request->delete();
        $this->postJson(route('novels.discover.audiobooks.store'), ['asin' => 'B000000003'])->assertStatus(409)->assertJsonPath('code', 'in_library');
    }

    // ---- The pure parts ------------------------------------------------------------------

    public function test_the_catalogue_query_and_filters(): void
    {
        $this->assertSame('-ReleaseDate', AudibleCatalogue::query('upcoming', null, null, 1)['products_sort_by']);
        $this->assertSame('BestSellers', AudibleCatalogue::query('nonsense', null, ' ', 1)['products_sort_by'], 'a blank search is the list');
        $this->assertSame(AudibleCatalogue::MAX_PAGE, AudibleCatalogue::query('upcoming', null, null, 99)['page']);
        $this->assertArrayNotHasKey('category_id', AudibleCatalogue::query('upcoming', 'abc', null, 1));
        $this->assertArrayNotHasKey('keywords', AudibleCatalogue::query('upcoming', null, 'a', 1), 'one character is no search');

        $this->assertTrue(AudibleCatalogue::inLibraryLanguage(['language' => 'english']));
        $this->assertTrue(AudibleCatalogue::inLibraryLanguage([]), 'no language named: the library\'s');
        $this->assertFalse(AudibleCatalogue::inLibraryLanguage(['language' => 'german']));
        $this->assertFalse(AudibleCatalogue::inLibraryLanguage(['language' => 'klingon']), 'a language not known is not the library\'s');
        $this->assertFalse(AudibleCatalogue::inLibraryLanguage(['language' => 'english', 'content_type' => 'Podcast']));
        $this->assertSame('zh', AudibleCatalogue::languageCode('mandarin_chinese'));

        config(['novarr.audiobooks.audible_region' => 'au']);
        $this->assertSame('https://www.audible.com.au/pd/B000000001', AudibleCatalogue::storeUrl('B000000001'));
        $this->assertNull(AudibleCatalogue::item(['asin' => 'nope', 'title' => 'X']));
    }
}
