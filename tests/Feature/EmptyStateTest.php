<?php

namespace Tests\Feature;

use App\Novel;
use App\ReadingList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * One empty state on every list page (components/empty.blade.php,
 * resources/js/empty-state.js for lists painted in the browser): a title, one
 * muted explanation line, at most one primary action and one quiet link.
 */
class EmptyStateTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** The empty state with this id, or fails: [its HTML, its title]. */
    private function empty(string $html, string $id): array
    {
        $this->assertSame(1, preg_match('#<(div|li) class="nv-empty[^"]*" id="' . $id . '">(.*?)</\1>#s', $html, $m), "no empty state #{$id}");
        $this->assertSame(1, preg_match('#<p class="nv-empty-title">([^<]+)</p>#', $m[2], $t));
        // At most one primary action.
        $this->assertLessThanOrEqual(1, substr_count($m[2], 'btn-primary'), "#{$id}: more than one primary action");
        $this->assertSame(0, substr_count($m[2], 'btn-secondary'), "#{$id}: a second button; the second action is a quiet link");

        return [$m[2], trim($t[1])];
    }

    private function novel(string $name, string $medium = Novel::MEDIUM_NOVEL): Novel
    {
        return Novel::create(['name' => $name, 'status' => 1, 'group_id' => 1, 'medium' => $medium, 'translator_url' => 'https://example.test/' . sha1($name)]);
    }

    public function test_the_reading_lists_and_their_one_way_to_the_library(): void
    {
        $html = $this->get('/want-to-read')->assertOk()->getContent();
        [$inner, $title] = $this->empty($html, 'wantToReadEmpty');
        $this->assertSame('Nothing on Want to read yet', $title);
        $this->assertStringContainsString('href="' . route('novels.index') . '" class="btn btn-primary">Browse the library</a>', $inner);
        // The head's "Library" button went to the same place: only one is left.
        $this->assertSame(1, substr_count($html, 'href="' . route('novels.index') . '" class="btn'));

        $html = $this->get('/favourites')->assertOk()->getContent();
        [$inner, $title] = $this->empty($html, 'favouritesEmpty');
        $this->assertSame('No favourites yet', $title);
        $this->assertSame(1, substr_count($html, 'href="' . route('novels.index') . '" class="btn'));
    }

    public function test_the_library_media_filters_and_categories(): void
    {
        $html = $this->get(route('novels.index', ['medium' => 'novel', 'view' => 'grid']))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="nv-empty-title">Your library is empty</p>', $html);
        $this->assertStringContainsString('class="nv-empty-link">Add manually</a>', $html);

        $html = $this->get(route('novels.index', ['medium' => 'book', 'view' => 'grid']))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="nv-empty-title">No books yet</p>', $html);

        $html = $this->get(route('novels.index', ['medium' => 'comic', 'view' => 'grid']))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="nv-empty-title">No comics yet</p>', $html);
        $this->assertMatchesRegularExpression('#class="btn btn-primary">Request a comic</a>\s*<a href="' . preg_quote(route('comics.manage'), '#') . '" class="nv-empty-link">Comics inbox</a>#', $html);

        // A filter that matches nothing, in each view.
        $this->novel('Some Novel');
        foreach (['grid', 'list', 'table'] as $view) {
            $html = $this->get(route('novels.index', ['medium' => 'novel', 'view' => $view, 'search' => 'zzz']))->assertOk()->getContent();
            $this->assertStringContainsString('<p class="nv-empty-title">No novels match those filters</p>', $html, $view);
            $this->assertStringContainsString('class="btn btn-primary">Clear filters</a>', $html, $view);
        }

        // A category with only manga in it: the hint, one action to the manga, a quiet way back.
        $manga = $this->novel('Some Manga', Novel::MEDIUM_MANGA);
        $this->postJson('/api/v1/lists', ['name' => 'Weekend'])->assertSuccessful();
        $list = ReadingList::where('name', 'Weekend')->sole();
        $this->putJson("/api/v1/lists/{$list->id}/novels/{$manga->id}")->assertSuccessful();
        $html = $this->get(route('novels.index', ['medium' => 'novel', 'view' => 'grid', 'list' => $list->id]))->assertOk()->getContent();
        $this->assertStringContainsString('<p class="nv-empty-title">No novels in “Weekend” yet</p>', $html);
        $this->assertStringContainsString('This list has 1 manga in the Manga library.', $html);
        $this->assertStringContainsString('class="btn btn-primary">Show Manga</a>', $html);
        $this->assertStringContainsString('class="nv-empty-link">Show all novels</a>', $html);
    }

    public function test_highlights_search_stats_and_audiobooks(): void
    {
        [, $title] = $this->empty($this->get(route('bookmarks.index'))->assertOk()->getContent(), 'highlightsEmpty');
        $this->assertSame('No highlights yet', $title);

        [, $title] = $this->empty($this->get(route('search.index', ['q' => 'nothing like it']))->assertOk()->getContent(), 'searchNoMatches');
        $this->assertSame('No matches', $title);
        $novel = $this->novel('Narrow Me');
        [$inner] = $this->empty($this->get(route('search.index', ['q' => 'nothing like it', 'novel' => $novel->id]))->assertOk()->getContent(), 'searchNoMatches');
        $this->assertStringContainsString('class="nv-empty-link">Search all series</a>', $inner);

        [, $title] = $this->empty($this->get(route('stats.index'))->assertOk()->getContent(), 'statsEmpty');
        $this->assertSame('No reading yet', $title);

        [, $title] = $this->empty($this->get(route('audiobooks.index'))->assertOk()->getContent(), 'audiobooksEmpty');
        $this->assertSame('No audiobooks yet', $title);
    }

    public function test_the_downloads_tabs(): void
    {
        $this->empty($this->get(route('downloads.index'))->assertOk()->getContent(), 'attentionEmpty');
        $this->empty($this->get(route('downloads.index', ['tab' => 'queue']))->assertOk()->getContent(), 'queueEmpty');
        $this->empty($this->get(route('downloads.index', ['tab' => 'wanted']))->assertOk()->getContent(), 'wantedEmpty');
        $this->empty($this->get(route('downloads.index', ['tab' => 'blocklist']))->assertOk()->getContent(), 'blocklistEmpty');
        [, $title] = $this->empty($this->get(route('downloads.index', ['tab' => 'history']))->assertOk()->getContent(), 'historyEmpty');
        $this->assertSame('Nothing yet', $title);
        [$inner, $title] = $this->empty($this->get(route('downloads.index', ['tab' => 'history', 'q' => 'zzz']))->assertOk()->getContent(), 'historyEmpty');
        $this->assertSame('Nothing matches', $title);
        $this->assertStringContainsString('class="btn btn-primary">Clear filters</a>', $inner);
    }

    public function test_home_want_to_read_and_discover(): void
    {
        [$inner, $title] = $this->empty($this->get('/')->assertOk()->getContent(), 'homeWantToReadEmpty');
        $this->assertSame('Nothing on Want to read yet', $title);
        $this->assertStringContainsString('Shortlist what to read next: tap <strong>Want to read</strong>', $inner);

        // Discover with no manga source: the shared component, its one action.
        $this->partialMock(\App\Services\Discover::class, function ($mock) {
            $mock->shouldReceive('sources')->andReturn(\App\Sources\SourceResolver::discoverable(Novel::MEDIUM_NOVEL));
        });
        [$inner, $title] = $this->empty($this->get(route('novels.discover', ['medium' => 'manga']))->assertOk()->getContent(), 'discoverNoSources');
        $this->assertSame('No manga sources are set up.', $title);
        $this->assertStringContainsString('class="btn btn-primary">Add manually</a>', $inner);

        // Its results grid paints the same markup (empty-state.js), not its own.
        $html = $this->get(route('novels.discover', ['medium' => 'novel']))->assertOk()->getContent();
        $this->assertStringContainsString('window.Novarr && window.Novarr.emptyStateElement', $html);
        $this->assertStringNotContainsString('novels-empty', $html);
    }

    public function test_lists_painted_in_the_browser_use_the_same_markup(): void
    {
        // The Offline page's list (inline script) and the Requests page's lists (requests.js → empty-state.js).
        $this->assertStringContainsString('<li class="nv-empty" id="offlineEmpty">', $this->get(route('library'))->assertOk()->getContent());
        $requests = file_get_contents(resource_path('js/requests.js'));
        $this->assertStringContainsString("emptyStateElement({ title, body, tag: 'li' })", $requests);
        $this->assertStringNotContainsString('novels-empty', $requests . file_get_contents(resource_path('js/requests-find.js')));
    }
}
