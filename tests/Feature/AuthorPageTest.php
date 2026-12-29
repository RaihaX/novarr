<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\BookAuthorCatalogue;
use App\Books\AuthorCatalogue;
use App\Books\AuthorPage;
use App\Books\AuthorWorks;
use App\Books\SeriesIndex;
use App\BookSeriesInfo;
use App\DownloadWanted;
use App\Jobs\RunNovelCommand;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use App\Services\Requests\Requests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * An author's page (/series/authors?author=, App\Books\AuthorPage): the
 * library's series of theirs, the ones Hardcover lists that the library
 * lacks, which of those are one of the library's, the owner's tools and
 * "Add all", and the same for the apps. The catalogue is written to the
 * table directly; Hardcover is never asked. Sign-in is off (every call is
 * the owner) unless a test turns it on.
 */
class AuthorPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const NOW = '2027-03-10 09:00:00';

    private const COVER = 'https://covers.example.test/a.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW));
        Storage::fake('public');
        Mail::fake();
        Http::preventStrayRequests();
        Bus::fake([SearchWanted::class, RunNovelCommand::class]);
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.books.hardcover_token' => 'test-token',
            'novarr.books.author_catalogue' => true,
            'novarr.requests.enabled' => true,
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.downloads.auto_search' => true,
            'novarr.downloads.add_many_spacing_minutes' => 30,
            // A share of the day that lets one every 30 minutes through (WantedList::addManySpacing()).
            'novarr.downloads.searches_per_day' => 60,
            'novarr.downloads.add_many_share' => 1,
        ]);
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $series = null, ?float $index = null, string $author = 'Ada Wren'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    private function info(string $name, array $attrs = []): BookSeriesInfo
    {
        return BookSeriesInfo::create($attrs + [
            'key' => BookSeriesInfo::keyOf($name), 'name' => $name, 'author' => 'Ada Wren', 'checked_at' => now(),
        ]);
    }

    /** A stored series of these titles, numbered from 1; $attrs over it. */
    private function series(int $id, string $name, array $titles, array $attrs = [], string $author = 'Ada Wren'): array
    {
        return $attrs + [
            'hardcover_id' => $id, 'name' => $name, 'slug' => 'series-' . $id, 'author' => $author, 'description' => null,
            'books_count' => null, 'completed' => null, 'readers' => 100, 'minor' => false,
            'entries' => array_map(fn(int $i) => [
                'position' => (float) ($i + 1), 'title' => $titles[$i], 'authors' => [$author], 'year' => 2010 + $i,
                'cover_url' => null, 'hardcover_book_id' => $id * 100 + $i, 'hardcover_slug' => 'book-' . $id . '-' . $i,
            ], array_keys($titles)),
        ];
    }

    /** The author's row, looked up and found with these series. */
    private function catalogue(array $series, string $author = 'Ada Wren', array $attrs = []): BookAuthorCatalogue
    {
        AuthorCatalogue::sync();
        $row = BookAuthorCatalogue::forAuthor($author);
        $row->forceFill($attrs + [
            'hardcover_ids' => [7], 'hardcover_name' => $author, 'hardcover_slug' => 'the-author', 'series' => $series, 'checked_at' => now(),
        ])->save();

        return $row;
    }

    private function html(string $author = 'Ada Wren'): string
    {
        return $this->get(route('series.authors', ['author' => $author]))->assertOk()->assertViewIs('series.author')->getContent();
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
    }

    /** The one card of a series on the page. */
    private function card(string $html, string $name): string
    {
        preg_match_all('~<article class="series-card".*?</article>~s', $html, $m);
        $found = array_values(array_filter($m[0], fn(string $card) => preg_match('~<h3 class="series-card-title">(.*?)</h3>~s', $card, $h) === 1 && $this->text($h[1]) === $name));
        $this->assertCount(1, $found, "one card of {$name}");

        return $found[0];
    }

    /** A card's row of one book. */
    private function entry(string $card, string $title): string
    {
        preg_match_all('~<li class="series-card-book.*?</li>~s', $card, $m);
        $found = array_values(array_filter($m[0], fn(string $li) => preg_match('~<span class="series-card-name">(.*?)(?:<span|</span>)~s', $li, $h) === 1 && $this->text($h[1]) === $title));
        $this->assertCount(1, $found, "one row of {$title}");

        return $found[0];
    }

    /** What the page has: library / more / minor => the names. */
    private function names(string $key = 'ada wren'): array
    {
        AuthorWorks::forget();
        $page = AuthorPage::build($key);

        return array_map(fn(string $part) => array_column($page[$part], 'name'), ['library' => 'library', 'more' => 'more', 'minor' => 'minor']);
    }

    private function openRequest(string $title, array $attrs = []): NovelRequest
    {
        return NovelRequest::create($attrs + [
            'user_id' => $this->owner()->id, 'medium' => Novel::MEDIUM_BOOK, 'title' => $title, 'normalized_title' => Discover::normalizeName($title),
            'status' => NovelRequest::STATUS_PENDING, 'candidates' => [],
        ]);
    }

    // --- The page ------------------------------------------------------------

    public function test_the_page_lists_the_librarys_series_and_hardcovers_others(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Ember', 'Fire', 1, 'Ada Wren, Bo Lark');
        $this->book('Ash', 'Fire', 2, 'Bo Lark');
        $this->info('Sea', ['description' => 'Salt & storms.', 'completed' => true, 'entries' => $this->series(1, 'Sea', ['Tide', 'Undertow', 'Breakwater'])['entries']]);
        $this->catalogue([
            $this->series(2, 'Mountain', ['Granite', 'Obsidian', 'Limestone'], ['description' => 'High places.', 'completed' => true]),
            $this->series(3, 'Lone Peak', ['Avalanche'], ['slug' => null]),
            $this->series(4, 'Pamphlets', ['Gardening Weekly'], ['minor' => true]),
        ]);

        $html = $this->html();
        $this->assertStringContainsString('<h1 class="page-title mb-0" id="authorTitle">Ada Wren</h1>', $html);
        $this->assertStringContainsString('2 series in the library · 3 more on Hardcover', $this->text($html));
        $this->assertStringContainsString('<a href="' . route('series.authors') . '">Series by author</a>', $html);
        preg_match('~<p class="series-source" id="authorCatalogueNote">.*?</p>~s', $html, $note);
        $this->assertSame('Series list from Hardcover: Ada Wren', $this->text($note[0]));
        $this->assertStringContainsString('href="https://hardcover.app/authors/the-author"', $note[0]);

        $sea = $this->card($html, 'Sea');
        $this->assertStringContainsString('href="' . e(route('series.show', ['name' => 'Sea'])) . '"', $sea);
        $this->assertStringContainsString('1 of 3 in your library Complete Salt & storms.', $this->text($sea));
        $this->assertStringContainsString('2 books · 1 by this author', $this->text($this->card($html, 'Fire')));

        [$before, $after] = explode('id="authorMoreSeries"', $html);
        $this->assertStringContainsString('id="authorLibrarySeries"', $before);
        [$more, $minor] = explode('<details class="series-author-minor" id="authorMinorSeries">', $after);
        $mountain = $this->card($more, 'Mountain');
        $this->assertStringContainsString('3 books · none in the library 2010–2012 Complete Hardcover', $this->text($mountain));
        $this->assertStringContainsString('High places.', $mountain);
        $this->assertStringContainsString('href="https://hardcover.app/series/series-2" rel="noopener noreferrer" target="_blank"', $mountain);
        $lone = $this->text($this->card($more, 'Lone Peak'));
        $this->assertStringContainsString('1 book · none in the library 2010', $lone);
        $this->assertStringNotContainsString('Hardcover', $lone);
        $this->assertStringContainsString('1 more that hardly anyone on Hardcover has', $minor);
        $this->card($minor, 'Pamphlets');
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    public function test_a_library_card_has_its_first_books_cover(): void
    {
        $this->book('Side Story', 'Sea');
        $this->book('Undertow', 'Sea', 2);
        $first = $this->book('Tide', 'Sea', 1);
        Audiobook::create([
            'title' => 'Heard', 'author' => 'Ada Wren', 'series' => 'Audio', 'fingerprint' => sha1('heard'),
            'status' => Audiobook::STATUS_READY, 'dir' => 'x', 'duration_ms' => 1000, 'size_bytes' => 1, 'added_at' => now(),
        ]);

        $cards = array_column(AuthorPage::build('ada wren')['library'], null, 'name');
        $this->assertSame((int) $first->id, (int) $cards['Sea']['novel']->id);
        $this->assertTrue($cards['Sea']['novel']->relationLoaded('file'));
        $this->assertNull($cards['Audio']['novel']);
        $this->assertStringContainsString('series-entry-nocover', $this->card($this->html(), 'Audio'));
    }

    // --- Which Hardcover series is one of the library's --------------------------

    public function test_a_series_is_the_librarys_by_its_hardcover_id_or_its_name(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Ember', 'Fire', 1);
        $this->info('Sea', ['hardcover_id' => 11]);
        $this->catalogue([
            $this->series(11, 'The Sea Saga', ['Undertow', 'Breakwater']),
            $this->series(12, 'FIRE', ['Kindling', 'Bonfire']),
            $this->series(13, 'Mountain', ['Granite', 'Obsidian']),
        ]);

        $this->assertSame(['library' => ['Fire', 'Sea'], 'more' => ['Mountain'], 'minor' => []], $this->names());
        $cards = array_column(AuthorPage::build('ada wren')['library'], null, 'name');
        $this->assertSame('The Sea Saga', $cards['Sea']['hardcover_name']);
        $this->assertNull($cards['Fire']['hardcover_name'], 'the same name but for its case');
        $this->assertArrayNotHasKey('hardcover_id', $cards['Sea']);
        $this->assertStringContainsString('“The Sea Saga” on Hardcover', $this->text($this->card($this->html(), 'Sea')));
    }

    public function test_a_series_is_the_librarys_by_two_shared_books_never_by_one_of_several(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Undertow', 'Sea', 2);
        $this->book('Ember', 'Fire', 1);
        $this->book('Granite', 'Rocks', 1);
        $this->catalogue([
            $this->series(21, 'Ocean Chronicles', ['Tide', 'Undertow', 'Ember']),
            $this->series(22, 'Collected Works', ['Ember', 'Bonfire', 'Chimney Sweep']),
            $this->series(23, 'Stones', ['Granite']),
        ]);

        $this->assertSame(['library' => ['Fire', 'Rocks', 'Sea'], 'more' => ['Collected Works'], 'minor' => []], $this->names());
        $cards = array_column(AuthorPage::build('ada wren')['library'], 'hardcover_name', 'name');
        $this->assertSame(['Fire' => null, 'Rocks' => 'Stones', 'Sea' => 'Ocean Chronicles'], $cards);
        $this->assertStringContainsString('1 of 3 in the library', $this->text($this->card($this->html(), 'Collected Works')));
    }

    public function test_a_series_shared_books_link_keeps_its_card_while_it_lists_a_book_the_library_lacks(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Undertow', 'Sea', 2);
        $this->catalogue([$this->series(21, 'Ocean Chronicles', ['Tide', 'Undertow', 'Breakwater'])]);

        // Two of three are the library's "Sea", but nothing else would show "Breakwater".
        $this->assertSame(['library' => ['Sea'], 'more' => ['Ocean Chronicles'], 'minor' => []], $this->names());
        $this->assertNull(AuthorPage::build('ada wren')['library'][0]['hardcover_name']);
        $this->assertStringContainsString('2 of 3 in the library', $this->text($this->card($this->html(), 'Ocean Chronicles')));
    }

    public function test_several_series_sharing_books_with_one_of_the_librarys_give_it_no_name(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Undertow', 'Sea', 2);
        $this->book('Breakwater', 'Sea', 3);
        $this->book('Lighthouse', 'Sea', 4);
        $this->catalogue([
            $this->series(21, 'Ocean Chronicles: Part One', ['Tide', 'Undertow']),
            $this->series(22, 'Ocean Chronicles: Part Two', ['Breakwater', 'Lighthouse']),
        ]);

        $this->assertSame(['library' => ['Sea'], 'more' => [], 'minor' => []], $this->names());
        $this->assertNull(AuthorPage::build('ada wren')['library'][0]['hardcover_name']);
    }

    public function test_a_box_set_and_a_book_without_a_place_are_listed_only_when_the_library_has_them(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Sea: Box Set (1-3)', 'Sea', 9);
        $series = $this->series(21, 'Ocean Chronicles', ['Tide', 'Undertow', 'Ocean Chronicles: Books 4-6', 'Sea Box Set #1-3', 'A Sea Sampler']);
        $series['entries'][2]['compilation'] = true;
        $series['entries'][3]['compilation'] = true;
        $series['entries'][4]['position'] = null;
        $this->catalogue([$series]);

        $card = AuthorPage::build('ada wren', true)['more'][0];
        $this->assertSame(['Tide', 'Undertow', 'Sea Box Set #1-3'], array_column($card['entries'], 'title'));
        $this->assertSame([true, false, true], array_column($card['entries'], 'in_library'));
        $this->assertSame([2, 1, 1], [$card['held'], $card['missing'], $card['to_add']]);
        $this->assertArrayNotHasKey('compilation', $card['entries'][2]);

        // A series of nothing but sets the library lacks has no card.
        $sets = $this->series(22, 'Sea Omnibus Editions', ['Sea Omnibus 4-6']);
        $sets['entries'][0]['compilation'] = true;
        $this->catalogue([$sets]);
        $this->assertSame(['library' => ['Sea'], 'more' => [], 'minor' => []], $this->names());
    }

    public function test_a_split_edition_of_a_series_listed_whole_is_left_out(): void
    {
        $this->book('Tide', 'Sea', 1);
        $ocean = $this->series(20, 'Ocean', ['Tide', 'Undertow', 'Undertow, Part 1', 'Ebb, Part 1']);
        $split = $this->series(21, 'Ocean (Split Volumes)', ['Tide (Split Volume), Part 1 of 2', 'Tide (Split Volume), Part 2 of 2', 'Undertow (Split Volume), Part 1 of 2']);
        $this->catalogue([$ocean, $split]);

        $page = AuthorPage::build('ada wren', true);
        $this->assertSame(['Ocean'], array_column($page['more'], 'name'));
        // A half of a book listed whole goes; one that is all there is of its book stays.
        $this->assertSame(['Tide', 'Undertow', 'Ebb, Part 1'], array_column($page['more'][0]['entries'], 'title'));
        $this->assertSame(['Undertow', 'Ebb, Part 1'], array_column(AuthorPage::toAdd($page['more'][0], 'Ada Wren'), 'title'));
        $this->assertNull(AuthorPage::card($page, 21), 'and nothing can add it');

        // A library that collects the parts keeps their list.
        $this->book('Tide (Split Volume), Part 1 of 2');
        AuthorWorks::forget();
        $card = AuthorPage::card(AuthorPage::build('ada wren', true), 21);
        $this->assertSame([1, 2], [$card['held'], $card['missing']]);
    }

    public function test_a_book_the_library_holds_in_a_set_says_so_and_add_all_leaves_it_out(): void
    {
        // Filed under no series, so no series of the library stands for Hardcover's list.
        $set = $this->book('Dungeon Life Omnibus (1-3)');
        $this->book('Dungeon Life: Volume 4');
        $this->catalogue([$this->series(26, 'Dungeon Life', ['Dungeon Life 1', 'Dungeon Life 2', 'Dungeon Life 3', 'Dungeon Life 4', 'Dungeon Life 5'])]);

        $card = AuthorPage::build('ada wren', true)['more'][0];
        // Volume 4 is "Dungeon Life 4" however it is written; 1 to 3 are in the omnibus, 5 is missing.
        $this->assertSame([false, false, false, true, false], array_column($card['entries'], 'in_library'));
        $this->assertSame([$set->id, $set->id, $set->id, null, null], array_map(fn(array $e) => $e['in_set']['novel_id'] ?? null, $card['entries']));
        $this->assertSame('Dungeon Life Omnibus (1-3)', $card['entries'][0]['in_set']['title']);
        $this->assertSame([1, 4, 3, 1], [$card['held'], $card['missing'], $card['in_sets'], $card['to_add']]);
        $this->assertSame(['Dungeon Life 5'], array_column(AuthorPage::toAdd($card, 'Ada Wren'), 'title'));

        $html = $this->card($this->html(), 'Dungeon Life');
        $this->assertStringContainsString('3 in a set of the library', $this->text($html));
        $first = $this->entry($html, 'Dungeon Life 1');
        $this->assertStringContainsString("In the library's Dungeon Life Omnibus (1-3)", $this->text($first));
        $this->assertStringContainsString(route('novels.show', $set->id), $first);
        // The single book can still be added by itself; Add all names the one book it adds.
        $this->assertStringContainsString('data-want', $first);
        $this->assertStringContainsString('Add all 1 missing', $this->text($html));
        $this->assertStringContainsString('Add 1 book of', $html);
    }

    public function test_a_book_is_not_its_graphic_novel_nor_another_series_book_two(): void
    {
        $this->book('Dune: The Graphic Novel');
        $this->book('Lightbringer: Book 2', 'Lightbringer', 2);
        $this->book('Lightbringer: Book 1', 'Lightbringer', 1);
        $this->catalogue([
            $this->series(27, 'Dune Saga', ['Dune', 'Dune Messiah']),
            $this->series(28, 'Galactic Empire', ['Galactic Empire: Book 1', 'Galactic Empire: Book 2']),
        ]);

        $page = AuthorPage::build('ada wren', true);
        // Galactic Empire is not the library's Lightbringer, and keeps its card with both books to add.
        $this->assertSame(['Dune Saga', 'Galactic Empire'], array_column($page['more'], 'name'));
        foreach ($page['more'] as $card) {
            $this->assertSame([false, false], array_column($card['entries'], 'in_library'), $card['name']);
            $this->assertSame(2, $card['to_add'], $card['name']);
        }
    }

    public function test_same_named_series_of_two_authors_stay_apart(): void
    {
        $this->book('Inception', 'Star Force', 1, 'Cy Finch');
        $this->book('Gunship', 'Starforce', 1, 'Di Heron');
        $this->catalogue([$this->series(31, 'Star Force', ['Inception', 'Integration'], [], 'Cy Finch'), $this->series(33, 'Quiet Fields', ['Barley'], [], 'Cy Finch')], 'Cy Finch');
        $this->catalogue([$this->series(32, 'Star Force', ['Battle Station', 'Conquest'], [], 'Di Heron')], 'Di Heron');

        $this->assertSame(['library' => ['Star Force'], 'more' => ['Quiet Fields'], 'minor' => []], $this->names('cy finch'));
        $this->assertSame(['library' => ['Starforce'], 'more' => ['Star Force'], 'minor' => []], $this->names('di heron'));
        $theirs = $this->html('Di Heron');
        $this->assertStringContainsString('Battle Station', $theirs);
        $this->assertStringNotContainsString('Quiet Fields', $theirs);
    }

    /** Hardcover's "Remembrance of Earth's Past" as the page stores it: the author as Hardcover spells him, book 4 by another. */
    private function threeBody(): array
    {
        $series = $this->series(9, "Remembrance of Earth's Past", ['The Three-Body Problem', 'The Dark Forest', "Death's End", 'The Redemption of Time'], [], 'Cixin Liu');
        $series['entries'][3]['authors'] = ['Baoshu'];

        return $series;
    }

    public function test_a_book_is_held_when_hardcover_spells_the_pages_author_another_way(): void
    {
        // The library's spelling, each book with its translator; Hardcover's is "Cixin Liu" alone.
        $this->book('The Three-Body Problem', null, null, 'Liu Cixin, Ken Liu');
        $dark = $this->book('The Dark Forest', null, null, 'Liu Cixin, Joel Martinsen');
        $this->book("Death's End", null, null, 'Liu Cixin, Ken Liu');
        $this->catalogue([$this->threeBody()], 'Liu Cixin', ['hardcover_name' => 'Cixin Liu']);

        $card = AuthorPage::build('liu cixin', true)['more'][0];
        $this->assertSame([true, true, true, false], array_column($card['entries'], 'in_library'));
        $this->assertSame($dark->id, $card['entries'][1]['novel_id']);
        $this->assertSame(['held' => 3, 'missing' => 1, 'to_add' => 1], array_intersect_key($card, ['held' => 1, 'missing' => 1, 'to_add' => 1]));
        // Add all offers the one book that is missing, under its own author.
        $this->assertSame([['title' => 'The Redemption of Time', 'author' => 'Baoshu', 'cover_url' => null]], AuthorPage::toAdd($card, 'Liu Cixin'));
    }

    public function test_the_librarys_series_is_hardcovers_when_only_the_authors_spelling_differs(): void
    {
        $this->book('The Three-Body Problem', 'Three-Body', 1, 'Liu Cixin, Ken Liu');
        $this->book('The Dark Forest', 'Three-Body', 2, 'Liu Cixin, Joel Martinsen');
        $this->book("Death's End", 'Three-Body', 3, 'Liu Cixin, Ken Liu');
        $series = $this->threeBody();
        array_pop($series['entries']);
        $this->catalogue([$series], 'Liu Cixin', ['hardcover_name' => 'Cixin Liu']);

        // Linked by its books (the library has every one), so no card of its own is left.
        $page = AuthorPage::build('liu cixin', true);
        $this->assertSame(['library' => ['Three-Body'], 'more' => [], 'minor' => []], $this->names('liu cixin'));
        $this->assertSame("Remembrance of Earth's Past", $page['library'][0]['hardcover_name']);
    }

    public function test_an_author_the_owner_linked_under_another_name_keeps_their_books(): void
    {
        // A pen name: the library's name and Hardcover's share nothing.
        $this->book('Tide');
        $this->book('Foam');
        $series = $this->series(1, 'Sea', ['Tide', 'Foam', 'Salt'], [], 'Zed Quill');
        // Somebody else's book of a title the library has by the page's author is not theirs.
        $series['entries'][] = ['position' => 4.0, 'title' => 'Tide', 'authors' => ['Mo Reed'], 'year' => 2015, 'cover_url' => null,
            'hardcover_book_id' => 104, 'hardcover_slug' => 'book-1-4'];
        $this->catalogue([$series], 'Ada Wren', ['hardcover_name' => 'Zed Quill', 'linked_by_owner_at' => now()]);

        $card = AuthorPage::build('ada wren', true)['more'][0];
        $this->assertSame([true, true, false, false], array_column($card['entries'], 'in_library'));
        $this->assertSame(2, $card['to_add']);
    }

    public function test_a_book_wanted_under_either_spelling_of_the_pages_author_is_on_the_wanted_list(): void
    {
        $this->book('The Three-Body Problem', null, null, 'Liu Cixin, Ken Liu');
        $series = $this->threeBody();
        $series['entries'][3]['authors'] = ['Cixin Liu'];
        $this->catalogue([$series], 'Liu Cixin', ['hardcover_name' => 'Cixin Liu']);
        $this->openRequest('The Dark Forest', ['author' => 'Liu Cixin']);
        $this->openRequest("Death's End", ['author' => 'Cixin Liu']);
        // Another person's book of that title is another book.
        $this->openRequest('The Redemption of Time', ['author' => 'Mo Reed']);

        $card = AuthorPage::build('liu cixin', true)['more'][0];
        $this->assertSame([null, true, true, null], array_column($card['entries'], 'wanted'));
        $this->assertSame(1, $card['to_add']);
    }

    public function test_adding_a_held_book_under_hardcovers_spelling_of_its_author_is_refused(): void
    {
        // What an Add of "The Dark Forest" sends: Hardcover's spelling, which contradicts the library's.
        $owner = $this->owner();
        $this->book('The Dark Forest', null, null, 'Liu Cixin, Joel Martinsen');
        $add = fn(string $title, string $author) => $this->actingAs($owner)->postJson(route('series.want'), ['title' => $title, 'author' => $author]);

        // The author's row says the two names are one person: the book is the library's.
        $this->catalogue([$this->threeBody()], 'Liu Cixin', ['hardcover_name' => 'Cixin Liu']);
        $add('The Dark Forest', 'Cixin Liu')->assertStatus(409)->assertJsonPath('code', 'in_library');
        $this->assertSame(0, NovelRequest::count());

        // Another person's book of that title can still be asked for, and so can a book of his the library lacks.
        $add('The Dark Forest', 'Mo Reed')->assertOk()->assertJsonPath('state', 'added');
        $add('The Wandering Earth', 'Cixin Liu')->assertOk()->assertJsonPath('state', 'added');
        // Asked for again under the library's spelling, it is the same request.
        $add('The Wandering Earth', 'Liu Cixin')->assertOk()->assertJsonPath('state', 'already');
        $this->assertSame(2, NovelRequest::count());
    }

    public function test_a_series_holding_the_librarys_among_many_others_keeps_its_card(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->book('Undertow', 'Sea', 2);
        $this->catalogue([$this->series(24, 'Every Water Story', ['Tide', 'Undertow', 'Breakwater', 'Lighthouse', 'Harbour Master'])]);

        // Two of five: its three other books would show nowhere if the library's series stood for it.
        $this->assertSame(['library' => ['Sea'], 'more' => ['Every Water Story'], 'minor' => []], $this->names());
        $this->assertStringContainsString('2 of 5 in the library', $this->text($this->card($this->html(), 'Every Water Story')));
    }

    // --- The books of a series ---------------------------------------------------

    public function test_a_title_is_never_taken_for_one_it_resembles(): void
    {
        $inception = $this->book('Star Force: Inception', 'Star Force', 1);
        $this->book('Dungeon Life 2', null);
        $this->book('Dust World', null);
        $this->catalogue([
            $this->series(51, 'Origins', ['Inception', 'Star Force: Integration', 'Star Force: Inception (SF1)']),
            $this->series(52, 'Dungeon Life', ['Dungeon Life', 'Dungeon Life 2', 'Dungeon Life 3']),
            $this->series(53, 'Worlds', ['Rust World', 'Dusk World']),
        ]);

        $card = $this->card($this->html(), 'Origins');
        $this->assertStringContainsString('2 of 3 in the library', $this->text($card));
        $this->assertStringContainsString(route('novels.show', $inception->id), $this->entry($card, 'Inception'));
        $this->assertStringContainsString('In the library', $this->entry($card, 'Star Force: Inception (SF1)'));
        $this->assertStringContainsString('data-want-add', $this->entry($card, 'Star Force: Integration'));

        $card = $this->card($this->html(), 'Dungeon Life');
        $this->assertStringContainsString('1 of 3 in the library', $this->text($card));
        $this->assertStringContainsString('In the library', $this->entry($card, 'Dungeon Life 2'));
        $this->assertStringContainsString('0 of 2', str_replace('2 books · none in the library', '0 of 2', $this->text($this->card($this->html(), 'Worlds'))));
    }

    public function test_each_book_says_whether_the_library_has_it(): void
    {
        $filed = $this->book('Tide', 'Sea', 1);
        $loose = $this->book('the COPPER-kettle', null);
        $mixed = $this->series(41, 'Anthology', ['Tide', 'The Copper Kettle', 'Undertow', 'Breakwater', 'Lighthouse', 'Harbour Master']);
        $mixed['entries'][2]['cover_url'] = self::COVER;
        $mixed['entries'][2]['authors'] = ['Bo Lark', 'Ada Wren'];
        $mixed['entries'][3]['authors'] = [];
        $this->catalogue([$mixed]);
        $this->openRequest('BREAKWATER');
        $this->openRequest('Lighthouse', ['upload_meta' => ['sha1' => sha1('x')]]);

        $card = $this->card($this->html(), 'Anthology');
        $this->assertStringContainsString('2 of 6 in the library', $this->text($card));
        $this->assertStringContainsString('<img src="' . self::COVER . '"', $card);
        foreach (['Tide' => $filed, 'The Copper Kettle' => $loose] as $title => $book) {
            $row = $this->entry($card, $title);
            $this->assertStringContainsString('<a href="' . route('novels.show', $book->id) . '">' . $title . '</a>', $row);
            $this->assertStringContainsString('In the library', $row);
            $this->assertStringNotContainsString('data-request', $row);
        }

        $row = $this->entry($card, 'Undertow');
        $this->assertStringContainsString('<div class="series-entry-actions">', $row);
        $this->assertStringContainsString('<form method="POST" action="' . route('series.want') . '" class="series-want" data-want>', $row);
        $this->assertStringContainsString('<input type="hidden" name="author" value="Bo Lark">', $row);
        $this->assertStringContainsString('<input type="hidden" name="cover_url" value="' . self::COVER . '">', $row);
        $this->assertStringContainsString(e(route('requests.index', ['medium' => 'book', 'q' => 'Undertow Bo Lark'])), $row);
        $this->assertStringContainsString('data-wanted>On the wanted list', $this->entry($card, 'Breakwater'));
        $this->assertStringContainsString('data-wanted>Waiting for review', $this->entry($card, 'Lighthouse'));

        // Two of the four missing ones are asked for already.
        $this->assertStringContainsString('Add the other 2', $this->text($card));
        $this->assertStringContainsString('2 of 6 in the library 2 asked for', $this->text($card));
        $confirm = fn() => html_entity_decode($this->card($this->html(), 'Anthology'), ENT_QUOTES);
        $this->assertStringContainsString("Add 2 books of “Anthology” to the wanted list? They are searched one every 30 minutes, after everything else that is wanted. "
            . "Books added this way can use all of the day's 60 searches, and one that is not found is tried again a day later.", $confirm());

        // What it says is what happens: with half of the day's 60 searches theirs, one every 48 minutes is all that fits.
        config(['novarr.downloads.add_many_share' => 0.5]);
        $this->assertStringContainsString("They are searched one every 48 minutes, after everything else that is wanted. "
            . "Books added this way use at most 30 of the day's 60 searches, and one that is not found is tried again a day later.", $confirm());
        config(['novarr.downloads.add_many_spacing_minutes' => 0]);
        $this->assertStringContainsString('to the wanted list? They are searched at once, after everything else that is wanted. Books added this way use at most 30', $confirm());
        config(['novarr.downloads.add_many_share' => 0]);
        $this->assertStringContainsString("Books added many at a time have no share of the day's searches, so each waits for Search now on the Downloads page.", $confirm());
        config(['novarr.downloads.add_many_share' => 1, 'novarr.downloads.auto_search' => false]);
        $this->assertStringContainsString('to the wanted list? Automatic searching is off, so they wait for Search now on the Downloads page.', $confirm());
    }

    public function test_a_reader_has_request_and_none_of_the_owners_tools(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(51, 'Mountain', ['Granite'])]);
        $this->openRequest('Granite');
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());

        $html = $this->html();
        $row = $this->entry($this->card($html, 'Mountain'), 'Granite');
        $this->assertStringContainsString('data-request>Request<', $row);
        $this->assertStringContainsString(e(route('requests.index', ['medium' => 'book', 'q' => 'Granite Ada Wren'])), $row);
        foreach (['data-want', 'id="authorHardcover"', route('series.want_all'), route('series.authors.link'), route('series.authors.hide')] as $owners) {
            $this->assertStringNotContainsString($owners, $html);
        }

        BookAuthorCatalogue::forAuthor('Ada Wren')->forceFill(['hidden_by_owner_at' => now()])->save();
        $this->assertStringNotContainsString('id="authorCatalogueNote"', $this->html());
    }

    public function test_with_requests_switched_off_the_owner_has_no_add(): void
    {
        config(['novarr.requests.enabled' => false]);
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(52, 'Mountain', ['Granite'])]);

        $html = $this->html();
        $this->assertStringNotContainsString('data-want', $html);
        $this->assertStringContainsString('data-request>Request<', $html);
        $this->assertStringContainsString('id="authorHardcover"', $html);
    }

    // --- What Hardcover knows ----------------------------------------------------

    public function test_an_author_hardcover_lists_nothing_for(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([], 'Ada Wren', ['hardcover_ids' => null, 'hardcover_name' => null, 'hardcover_slug' => null]);

        $html = $this->html();
        $this->card($html, 'Sea');
        $this->assertStringContainsString('Hardcover lists no series for this author.', $html);
        $this->assertStringNotContainsString('id="authorMoreSeries"', $html);
        $this->assertStringNotContainsString('more on Hardcover', $html);
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    public function test_an_author_never_looked_up_is_queued_once(): void
    {
        $this->book('Tide', 'Sea', 1);

        foreach ([1, 2] as $visit) {
            $this->assertMatchesRegularExpression('~id="authorCatalogueNote" role="status">Looking this author up on Hardcover\. Reload in a minute\.<~', $this->html());
        }
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
    }

    public function test_switched_off_there_is_no_word_of_it(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(61, 'Mountain', ['Granite'])]);
        config(['novarr.books.author_catalogue' => false]);

        $html = $this->html();
        $this->card($html, 'Sea');
        foreach (['id="authorCatalogueNote"', 'id="authorHardcover"', 'id="authorMoreSeries"'] as $id) {
            $this->assertStringNotContainsString($id, $html);
        }
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    public function test_an_author_without_a_series_in_the_library_has_a_page(): void
    {
        $this->book('Standing Stone', null, null, 'Bo Lark');
        $this->catalogue([$this->series(62, 'Mountain', ['Granite'], [], 'Bo Lark')], 'Bo Lark');

        $html = $this->html('Bo Lark');
        $this->assertStringContainsString('0 series in the library · 1 more on Hardcover', $this->text($html));
        $this->assertStringNotContainsString('id="authorLibrarySeries"', $html);
        $this->card($html, 'Mountain');
    }

    public function test_co_authors_are_shown_in_turn_without_repeating_an_id(): void
    {
        $this->book('Tide', 'Sea', 1, 'Ada Wren, Bo Lark');

        $html = $this->html('Ada Wren, Bo Lark');
        $this->assertStringContainsString('id="authorTitle">Ada Wren</h1>', $html);
        $this->assertStringContainsString('id="authorTitle-2">Bo Lark</h2>', $html);
        preg_match_all('/ id="(author[^"]*)"/', $html, $ids);
        $this->assertSame(array_unique($ids[1]), $ids[1]);
    }

    // --- The owner's tools -------------------------------------------------------

    public function test_the_owner_says_which_hardcover_author_it_is(): void
    {
        $this->book('Tide', 'Sea', 1);
        $page = route('series.authors', ['author' => 'Ada Wren']);
        $answers = [[['id' => 55, 'name' => 'Ada B. Wren', 'slug' => 'ada-b-wren', 'books_count' => 3]], [], null];
        Http::fake(['api.hardcover.app/*' => function () use (&$answers) {
            $authors = array_shift($answers);

            return $authors === null ? Http::response('', 500) : Http::response(['data' => ['authors' => $authors]]);
        }]);

        // No row yet: made on the way.
        $this->post(route('series.authors.link'), ['author' => 'Ada Wren', 'address' => 'https://hardcover.app/authors/ada-b-wren'])
            ->assertRedirect($page)
            ->assertSessionHas('success', 'Linked to Ada B. Wren on Hardcover: the list is being fetched, reload in a minute.');
        $row = BookAuthorCatalogue::forAuthor('Ada Wren');
        $this->assertSame([55], $row->hardcover_ids);
        $this->assertNotNull($row->linked_by_owner_at);
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
        $this->assertStringContainsString('Back to automatic', $this->html());

        $this->post(route('series.authors.link'), ['author' => 'Ada Wren', 'address' => 'nobody-there'])
            ->assertRedirect($page)->assertSessionHas('error', "That is not an author's page on Hardcover.");
        $this->post(route('series.authors.link'), ['author' => 'Ada Wren', 'address' => 'someone-else'])
            ->assertRedirect($page)->assertSessionHas('error', 'Hardcover could not be asked. Try again later.');
        $this->assertSame([55], $row->fresh()->hardcover_ids);
        $this->post(route('series.authors.link'), ['author' => 'Ada Wren'])->assertSessionHasErrors('address');
    }

    public function test_the_owner_goes_back_to_automatic(): void
    {
        $this->book('Tide', 'Sea', 1);
        $row = $this->catalogue([$this->series(71, 'Mountain', ['Granite'])], 'Ada Wren', ['linked_by_owner_at' => now()]);

        $this->post(route('series.authors.unlink'), ['author' => 'Ada Wren'])
            ->assertRedirect(route('series.authors', ['author' => 'Ada Wren']))
            ->assertSessionHas('success', 'Back to automatic: the author is being looked up again.');
        $this->assertSame([null, null], [$row->fresh()->linked_by_owner_at, $row->fresh()->checked_at]);
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
    }

    public function test_the_owner_refreshes(): void
    {
        $this->book('Tide', 'Sea', 1);
        $post = fn() => $this->post(route('series.authors.refresh'), ['author' => 'Ada Wren'])->assertRedirect(route('series.authors', ['author' => 'Ada Wren']));

        $post()->assertSessionHas('success', '“Ada Wren” is being refreshed from Hardcover: reload in a minute.');
        $post()->assertSessionHas('success', '“Ada Wren” is already being refreshed.');
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);

        config(['novarr.books.author_catalogue' => false]);
        $post()->assertSessionHas('error', "Hardcover's lists of authors' series are switched off (NOVARR_BOOKS_AUTHOR_CATALOGUE).");
        config(['novarr.books.hardcover_token' => '']);
        $post()->assertSessionHas('error', 'Hardcover is not set up (NOVARR_HARDCOVER_TOKEN).');
    }

    public function test_the_owner_hides_the_list_and_shows_it_again(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(72, 'Mountain', ['Granite'])]);
        $post = fn() => $this->post(route('series.authors.hide'), ['author' => 'Ada Wren'])->assertRedirect(route('series.authors', ['author' => 'Ada Wren']));

        $post()->assertSessionHas('success', "Hardcover's list is hidden for Ada Wren.");
        $html = html_entity_decode($this->html(), ENT_QUOTES);
        $this->assertStringContainsString("Hardcover's list is hidden for this author.", $html);
        $this->assertStringContainsString("Show Hardcover's list", $html);
        $this->assertStringNotContainsString('Mountain', $html);

        $post()->assertSessionHas('success', "Hardcover's list is shown again for Ada Wren.");
        $this->card($this->html(), 'Mountain');
    }

    public function test_the_tools_are_the_owners_and_need_an_author_of_the_library(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(73, 'Mountain', ['Granite'])]);
        $posts = [
            'series.authors.link' => ['address' => 'ada-wren'], 'series.authors.unlink' => [], 'series.authors.refresh' => [],
            'series.authors.confirm' => [], 'series.authors.hide' => [], 'series.want_all' => ['hardcover_id' => 73],
        ];
        foreach ($posts as $route => $data) {
            $this->post(route($route), $data + ['author' => 'Nobody Here'])->assertNotFound();
        }

        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());
        foreach ($posts as $route => $data) {
            $this->post(route($route), $data + ['author' => 'Ada Wren'])->assertForbidden();
        }
        $this->assertSame(0, NovelRequest::count());
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    // --- An author picked by name alone ------------------------------------------

    public function test_an_author_picked_by_name_alone_says_so_and_has_no_add_all_until_confirmed(): void
    {
        $this->book('Tide', 'Sea', 1);
        $row = $this->catalogue([$this->series(74, 'Mountain', ['Granite', 'Scree'])], 'Ada Wren', ['uncertain' => true]);
        $owner = $this->enableSignIn();
        $token = $this->tokenFor($owner);
        $this->asSignedIn($owner);

        $page = AuthorPage::build('ada wren', true);
        $this->assertTrue($page['catalogue']['uncertain']);
        $this->assertSame(2, $page['more'][0]['to_add']);
        $html = $this->html();
        $this->assertStringContainsString('picked by name alone', $this->text($html));
        $this->assertStringContainsString(route('series.authors.confirm'), $html);
        $card = $this->card($html, 'Mountain');
        $this->assertStringNotContainsString('data-want-all ', $card);
        $this->assertStringContainsString('Say above that this is the right author to add all 2.', $this->text($card));
        // One book at a time is the owner's to add: its title is in front of them.
        $this->assertStringContainsString('data-want-add', $this->entry($card, 'Granite'));

        // The website and the API both refuse, whatever a page still open offers.
        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 74])
            ->assertRedirect(route('series.authors', ['author' => 'Ada Wren']))->assertSessionHas('error', AuthorPage::addAllRefusal($page));
        $this->asToken($token)->postJson('/api/v1/wanted/series', ['author' => 'Ada Wren', 'hardcover_id' => 74])
            ->assertStatus(409)->assertJsonPath('code', 'author_uncertain');
        $this->asToken($token)->getJson('/api/v1/authors/catalogue?author=Ada+Wren')->assertOk()->assertJsonPath('catalogue.uncertain', true);
        $this->assertSame(0, NovelRequest::count());

        // The owner says it is the author: theirs from now on, and Add all is back. Hardcover is not asked.
        $this->asSignedIn($owner);
        $this->post(route('series.authors.confirm'), ['author' => 'Ada Wren'])
            ->assertRedirect(route('series.authors', ['author' => 'Ada Wren']))->assertSessionHas('success', 'Ada Wren on Hardcover is kept as this author.');
        $row->refresh();
        $this->assertFalse($row->uncertain);
        $this->assertNotNull($row->linked_by_owner_at);
        $this->assertSame([7], $row->hardcover_ids);
        Bus::assertNotDispatched(RunNovelCommand::class);
        $html = $this->html();
        $this->assertStringNotContainsString('picked by name alone', $this->text($html));
        $this->assertStringContainsString('Add all 2 missing', $this->text($this->card($html, 'Mountain')));
        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 74])->assertSessionHas('success');
        $this->assertSame(2, NovelRequest::count());
    }

    public function test_a_reader_is_told_of_an_uncertain_author_and_has_no_way_to_confirm_it(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(75, 'Mountain', ['Granite'])], 'Ada Wren', ['uncertain' => true]);
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());

        $html = $this->html();
        $this->assertStringContainsString('picked by name alone', $this->text($html));
        $this->assertStringNotContainsString(route('series.authors.confirm'), $html);
        $this->assertStringNotContainsString('data-want-all-off', $html);
    }

    public function test_there_is_nothing_to_confirm_before_an_author_is_picked(): void
    {
        $this->book('Tide', 'Sea', 1);
        AuthorCatalogue::sync();

        $this->post(route('series.authors.confirm'), ['author' => 'Ada Wren'])
            ->assertRedirect()->assertSessionHas('error', 'No Hardcover author has been picked for this author yet.');
        $this->assertNull(BookAuthorCatalogue::forAuthor('Ada Wren')->linked_by_owner_at);
    }

    // --- Add all -------------------------------------------------------------------
    public function test_add_all_adds_the_missing_books_one_after_another(): void
    {
        $this->book('Tide', 'Sea', 1);
        $series = $this->series(81, 'Anthology', ['Undertow', 'Tide', 'Breakwater', 'Lighthouse']);
        $series['entries'][0]['cover_url'] = self::COVER;
        $series['entries'][3]['authors'] = [];
        $this->catalogue([$series]);
        // Wanted already (a release day far off, so it is not in the queue of first searches).
        $this->openRequest('Breakwater', ['release_date' => '2028-02-01']);
        Bus::fake([SearchWanted::class]);

        // The titles posted are not read.
        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 81, 'title' => 'Something Else'])
            ->assertRedirect(route('series.authors', ['author' => 'Ada Wren']))
            ->assertSessionHas('success', 'Added 2 books of “Anthology” to the wanted list. They are searched one every 30 minutes, the last in about 30 minutes.');

        $made = NovelRequest::where('title', '!=', 'Breakwater')->orderBy('id')->get();
        $this->assertSame([['Undertow', 'Ada Wren', self::COVER], ['Lighthouse', 'Ada Wren', null]],
            $made->map(fn(NovelRequest $r) => [$r->title, $r->author, $r->cover_url])->all());
        $due = $made->map(fn(NovelRequest $r) => DownloadWanted::where('novel_request_id', $r->id)->sole()->next_search_at->toDateTimeString())->all();
        $this->assertSame([self::NOW, '2027-03-10 09:30:00'], $due);
        Bus::assertDispatchedTimes(SearchWanted::class, 1);

        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 81])
            ->assertSessionHas('success', 'Every book of “Anthology” is in the library or on the wanted list already.');
        $this->assertSame(3, NovelRequest::count());
    }

    public function test_add_all_refuses(): void
    {
        $this->book('Tide', 'Sea', 1);
        $many = array_map(fn(int $n) => 'Volume ' . sha1((string) $n), range(1, Requests::ADD_MANY_MAX + 1));
        $this->catalogue([$this->series(82, 'Sea', ['Tide', 'Undertow']), $this->series(83, 'Endless', $many)]);

        // Another author's, or one that is the library's own.
        foreach ([999, 82] as $id) {
            $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => $id])->assertNotFound();
        }
        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 83])
            ->assertRedirect()->assertSessionHas('error', 'That is more than 200 books at once.');

        config(['novarr.requests.enabled' => false]);
        $this->post(route('series.want_all'), ['author' => 'Ada Wren', 'hardcover_id' => 83])->assertNotFound();
        $this->assertSame(0, NovelRequest::count());
    }

    // --- Statements ----------------------------------------------------------------

    public function test_the_statements_do_not_grow_with_the_series_and_their_books(): void
    {
        $words = fn(int $i, string $what) => $what . ' ' . substr(sha1($what . $i), 0, 16);
        $measure = function (): int {
            SeriesIndex::forget();
            AuthorWorks::forget();
            AudiobookLibrary::forgetNovelMap();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->html();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $fill = function (int $from, int $to) use ($words) {
            $series = [];
            for ($i = 1; $i <= $to; $i++) {
                if ($i >= $from) {
                    $this->book($words($i, 'Held'), $words($i, 'Shelf'), 1);
                    $this->info($words($i, 'Shelf'), ['hardcover_id' => 5000 + $i]);
                }
                $series[] = $this->series(100 + $i, $words($i, 'Listed'), [$words($i, 'Held'), $words($i, 'One'), $words($i, 'Two'), $words($i, 'Three')]);
            }
            $this->catalogue($series);
        };

        $this->openRequest('Something');
        $fill(1, 3);
        $measure();   // the layout's own first-visit statements
        $few = $measure();
        $fill(4, 30);
        $many = $measure();

        $page = AuthorPage::build('ada wren');
        $this->assertSame([30, 30], [count($page['library']), count($page['more'])]);
        $this->assertSame(1, $page['more'][0]['held']);
        $this->assertSame($few, $many);
    }

    // --- The apps --------------------------------------------------------------------

    public function test_the_api_gives_the_page(): void
    {
        $book = $this->book('Tide', 'Sea', 1);
        $this->info('Sea', ['hardcover_id' => 91, 'description' => 'Salt.', 'completed' => false]);
        $anthology = $this->series(92, 'Anthology', ['Tide', 'Undertow', 'Breakwater'], ['books_count' => 5]);
        $this->catalogue([$this->series(91, 'Sea Saga', ['Tide']), $anthology, $this->series(93, 'Pamphlets', ['Gardening Weekly'], ['minor' => true])]);
        $this->openRequest('Undertow');
        $url = '/api/v1/authors/catalogue?' . http_build_query(['author' => 'Nobody Here, ADA WREN']);
        $owner = $this->tokenFor($this->enableSignIn());

        $entry = fn(int $n, string $title, ?int $novel, ?bool $wanted) => [
            'position' => $n, 'title' => $title, 'authors' => ['Ada Wren'], 'year' => 2009 + $n, 'cover_url' => null,
            'in_library' => $novel !== null, 'novel_id' => $novel, 'in_set' => null, 'wanted' => $wanted,
        ];
        $expected = fn(bool $isOwner) => [
            'author' => ['name' => 'Ada Wren', 'key' => 'ada wren'],
            'also' => [],
            'catalogue' => [
                'state' => 'found', 'name' => 'Ada Wren', 'url' => 'https://hardcover.app/authors/the-author',
                'checked_at' => now()->toIso8601String(), 'linked_by_owner' => false, 'uncertain' => false,
            ],
            'can_add' => $isOwner,
            'add_all_spacing_minutes' => 30,
            'add_all_note' => "They are searched one every 30 minutes, after everything else that is wanted. Books added this way can use all of the day's 60 searches, and one that is not found is tried again a day later.",
            'library' => [[
                'key' => 'sea', 'name' => 'Sea', 'held' => 1, 'listed' => 1, 'known' => false, 'works' => 1, 'theirs' => 1,
                'description' => 'Salt.', 'completed' => false, 'cover_url' => null, 'hardcover_name' => 'Sea Saga',
            ]],
            'more' => [[
                'hardcover_id' => 92, 'name' => 'Anthology', 'url' => 'https://hardcover.app/series/series-92', 'description' => null,
                'books_count' => 5, 'completed' => null, 'years' => [2010, 2012], 'cover_url' => null, 'held' => 1, 'missing' => 2,
                'in_sets' => 0, 'to_add' => $isOwner ? 1 : 2,
                'entries' => [
                    $entry(1, 'Tide', (int) $book->id, null),
                    $entry(2, 'Undertow', null, $isOwner ? true : null),
                    $entry(3, 'Breakwater', null, null),
                ],
            ]],
            'minor' => [[
                'hardcover_id' => 93, 'name' => 'Pamphlets', 'url' => 'https://hardcover.app/series/series-93', 'description' => null,
                'books_count' => 1, 'completed' => null, 'years' => [2010, 2010], 'cover_url' => null, 'held' => 0, 'missing' => 1,
                'in_sets' => 0, 'to_add' => 1,
                'entries' => [$entry(1, 'Gardening Weekly', null, null)],
            ]],
        ];

        $this->asToken($owner)->getJson($url)->assertOk()->assertExactJson($expected(true));
        $this->asToken($this->tokenFor($this->makeReader()))->getJson($url)->assertOk()->assertExactJson($expected(false));
        $this->getJson('/api/v1/authors/catalogue?author=Nobody+Here')->assertNotFound()->assertJsonPath('code', 'unknown_author');
        $this->getJson('/api/v1/authors/catalogue')->assertStatus(422);
    }

    public function test_the_api_names_the_other_people_of_a_field(): void
    {
        $this->book('Tide', 'Sea', 1);
        Novel::create([
            'name' => 'Ember', 'author' => 'Bo Lark, Ada Wren, Cy Dune', 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK,
            'translator_url' => 'book://library/' . sha1('Ember'), 'series' => 'Fire', 'series_index' => 1, 'series_source' => 'calibre',
        ]);
        $page = fn(string $author) => $this->getJson('/api/v1/authors/catalogue?' . http_build_query(['author' => $author]))->assertOk()->json();

        // In the field's order, the first being the page; somebody the library has nothing of is nobody.
        $json = $page('bo lark, Nobody Here, ADA WREN, Cy Dune');
        $this->assertSame('Bo Lark', $json['author']['name']);
        $this->assertSame(['Ada Wren', 'Cy Dune'], $json['also']);
        $this->assertSame([], $page('Ada Wren')['also']);
    }

    public function test_the_api_queues_an_authors_first_look_up(): void
    {
        $this->book('Tide', 'Sea', 1);
        $token = $this->tokenFor($this->enableSignIn());

        $this->asToken($token)->getJson('/api/v1/authors/catalogue?author=Ada+Wren')->assertOk()
            ->assertJsonPath('catalogue.state', 'looking')->assertJsonPath('catalogue.checked_at', null)->assertJsonPath('more', []);
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
    }

    public function test_the_api_adds_all_for_the_owner(): void
    {
        $this->book('Tide', 'Sea', 1);
        $this->catalogue([$this->series(94, 'Anthology', ['Undertow', 'Tide', 'Breakwater'])]);
        $owner = $this->tokenFor($this->enableSignIn());
        $post = fn(array $data = []) => $this->postJson('/api/v1/wanted/series', $data + ['author' => 'Ada Wren', 'hardcover_id' => 94]);

        $this->asToken($this->tokenFor($this->makeReader()));
        $post()->assertForbidden();
        $this->assertSame(0, NovelRequest::count());

        $this->asToken($owner);
        $post(['author' => 'Nobody Here'])->assertNotFound()->assertJsonPath('code', 'unknown_author');
        $post(['hardcover_id' => 999])->assertNotFound()->assertJsonPath('code', 'unknown_series');
        $post()->assertOk()->assertExactJson([
            'added' => 2, 'already' => 0, 'refused' => [],
            'message' => 'Added 2 books of “Anthology” to the wanted list. They are searched one every 30 minutes, the last in about 30 minutes.',
            'last_search_at' => now()->addMinutes(30)->toIso8601String(),
        ]);
        $post()->assertOk()->assertExactJson([
            'added' => 0, 'already' => 0, 'refused' => [],
            'message' => 'Every book of “Anthology” is in the library or on the wanted list already.', 'last_search_at' => null,
        ]);

        config(['novarr.requests.enabled' => false]);
        $post()->assertNotFound()->assertJsonPath('code', 'requests_disabled');
        $this->assertSame(2, NovelRequest::count());
    }
}
