<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookShelf;
use App\Novel;
use App\Support\CurrentReader;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The audiobook shelf (/audiobooks, App\Audiobooks\AudiobookShelf): sorts,
 * filter chips and their counts, search, the session's sort and view,
 * pagination, the grid's and the table's markup, the owner's notice,
 * badges and "Match to a book" (and the match panel's way back to the
 * shelf), the player page's book line, and a fixed number of queries.
 * Sign-in is off (every call is the owner) unless a test turns it on.
 */
class AudiobookShelfTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, ?string $author = 'Brandon Sanderson'): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name),
        ]);
    }

    private function audiobook(string $title, ?int $novelId = null, array $attrs = []): Audiobook
    {
        return Audiobook::create($attrs + [
            'title' => $title, 'novel_id' => $novelId, 'author' => 'Brandon Sanderson', 'fingerprint' => sha1($title . uniqid('', true)),
            'status' => $novelId ? Audiobook::STATUS_READY : Audiobook::STATUS_UNMATCHED, 'dir' => 'x', 'duration_ms' => 3_600_000,
            'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** The reader's place in an audiobook, written straight to the table. */
    private function progress(Audiobook $a, int $positionMs, ?string $updatedAt = null, bool $finished = false, ?int $userId = null): void
    {
        DB::table('audiobook_progress')->insert([
            'user_id' => $userId ?? CurrentReader::ownerId(), 'audiobook_id' => $a->id, 'position_ms' => $positionMs, 'speed' => 1,
            'finished_at' => $finished ? ($updatedAt ?? now()) : null, 'updated_at' => $updatedAt ?? now(),
        ]);
    }

    /** The shelf's ordered titles (own titles: none of these is a book's only audiobook). */
    private function order(string $sort, array $options = [], bool $owner = true): array
    {
        $ids = app(AudiobookShelf::class)->list(CurrentReader::ownerId(), $options + ['sort' => $sort], $owner)['ids'];
        $titles = Audiobook::whereIn('id', $ids)->pluck('title', 'id');

        return array_map(fn($id) => $titles[$id], $ids);
    }

    /** The audiobook ids in the page's order (the tiles' / rows' links to the player). */
    private function pageIds(string $html): array
    {
        preg_match_all('#<li class="ab-item">\s*<a href="[^"]*/audiobooks/(\d+)"|<tr data-id="(\d+)"#', $html, $m);

        return array_map('intval', array_values(array_filter(array_merge(...array_map(null, $m[1], $m[2])))));
    }

    private function reader(): User
    {
        $this->enableSignIn();

        return $this->makeReader();
    }

    // --- Sorts ---------------------------------------------------------------

    public function test_title_sorts_naturally_without_a_leading_article(): void
    {
        $this->audiobook('The Way of Kings');
        $this->audiobook('Arcanum Unbounded');
        $this->audiobook('A Memory of Light');
        $this->audiobook('Book 10');
        $this->audiobook('Book 9');
        $this->audiobook('an Elantris');
        $this->audiobook('Mistborn');
        $this->audiobook('Mistborn'); // a tie ends on the id

        $this->assertSame(['Arcanum Unbounded', 'Book 9', 'Book 10', 'an Elantris', 'A Memory of Light', 'Mistborn', 'Mistborn', 'The Way of Kings'], $this->order('title'));
        $ids = app(AudiobookShelf::class)->list(CurrentReader::ownerId(), ['sort' => 'title'], true)['ids'];
        $mistborn = Audiobook::where('title', 'Mistborn')->orderBy('id')->pluck('id')->all();
        $this->assertSame($mistborn, array_values(array_intersect($ids, $mistborn)));
    }

    public function test_title_is_the_default_and_an_unknown_sort_falls_back_to_it(): void
    {
        $this->audiobook('Zeta');
        $this->audiobook('Alpha');
        $this->assertSame(['Alpha', 'Zeta'], $this->order('nonsense'));
        $this->assertSame('title', app(AudiobookShelf::class)->list(CurrentReader::ownerId(), [], true)['sort']);
    }

    public function test_author_sorts_by_the_shown_author_unknown_last_then_title(): void
    {
        $book = $this->book('Words of Radiance', 'Aaron Book-Author');
        $this->audiobook('Zed', null, ['author' => 'Brandon Sanderson']);
        $this->audiobook('Abe', null, ['author' => 'Brandon Sanderson']);
        $this->audiobook('Nobody wrote me', null, ['author' => null]);
        $this->audiobook('Blank author', null, ['author' => '  ']);
        // Its book's author is the one shown (and sorted on).
        $this->audiobook('Tagged badly', $book->id, ['author' => 'Zzz Tags']);
        $this->audiobook('Mid', null, ['author' => 'connie willis']);

        $this->assertSame(['Tagged badly', 'Abe', 'Zed', 'Mid', 'Blank author', 'Nobody wrote me'], $this->order('author'));
    }

    public function test_added_is_newest_first(): void
    {
        $this->audiobook('Old', null, ['added_at' => now()->subDays(3)]);
        $this->audiobook('New', null, ['added_at' => now()]);
        $this->audiobook('Middle', null, ['added_at' => now()->subDay()]);
        $this->audiobook('Never dated', null, ['added_at' => null]);

        $this->assertSame(['New', 'Middle', 'Old', 'Never dated'], $this->order('added'));
    }

    public function test_listened_is_most_recent_first_and_never_listened_last_by_title(): void
    {
        $a = $this->audiobook('Early');
        $b = $this->audiobook('Late');
        $this->audiobook('Zulu untouched');
        $this->audiobook('Alpha untouched');
        $f = $this->audiobook('Finished yesterday');
        $this->progress($a, 1000, now()->subDays(5)->toDateTimeString());
        $this->progress($b, 1000, now()->subHour()->toDateTimeString());
        $this->progress($f, 3_600_000, now()->subDay()->toDateTimeString(), true);
        // Another reader's progress does not count.
        $other = $this->makeReader('other', 'Other');
        $this->progress($this->audiobook('Theirs'), 1000, now()->toDateTimeString(), false, $other->id);

        $this->assertSame(['Late', 'Finished yesterday', 'Early', 'Alpha untouched', 'Theirs', 'Zulu untouched'], $this->order('listened'));
    }

    public function test_series_by_name_then_number_unnumbered_last_and_no_series_last(): void
    {
        $this->audiobook('Evershore', null, ['series' => 'Skyward Flight', 'series_index' => 3]);
        $this->audiobook('Sunreach', null, ['series' => 'Skyward Flight', 'series_index' => 1]);
        $this->audiobook('Extra', null, ['series' => 'Skyward Flight']);
        $this->audiobook('Bonus', null, ['series' => 'Skyward Flight']);
        $this->audiobook('Half', null, ['series' => 'Skyward Flight', 'series_index' => 1.5]);
        $this->audiobook('The Final Empire', null, ['series' => 'Mistborn', 'series_index' => 1]);
        $this->audiobook('Warbreaker');
        $this->audiobook('Elantris', null, ['series' => '']);

        $this->assertSame(['The Final Empire', 'Sunreach', 'Half', 'Evershore', 'Bonus', 'Extra', 'Elantris', 'Warbreaker'], $this->order('series'));
    }

    public function test_length_is_longest_first_ties_by_title(): void
    {
        $this->audiobook('Short', null, ['duration_ms' => 1000]);
        $this->audiobook('Long', null, ['duration_ms' => 9000]);
        $this->audiobook('Beta', null, ['duration_ms' => 5000]);
        $this->audiobook('Alpha', null, ['duration_ms' => 5000]);

        $this->assertSame(['Long', 'Alpha', 'Beta', 'Short'], $this->order('length'));
    }

    public function test_progress_is_highest_first_finished_as_100_untouched_last(): void
    {
        $half = $this->audiobook('Half');
        $quarter = $this->audiobook('Quarter');
        $done = $this->audiobook('Done early');
        $zero = $this->audiobook('Reset to zero');
        $this->audiobook('Zed untouched');
        $this->audiobook('Abe untouched');
        $this->progress($half, 1_800_000);
        $this->progress($quarter, 900_000);
        $this->progress($done, 60_000, null, true);  // finished at 2%: counts as 100
        $this->progress($zero, 0);                   // a row at 0 is not started

        $this->assertSame(['Done early', 'Half', 'Quarter', 'Abe untouched', 'Reset to zero', 'Zed untouched'], $this->order('progress'));
    }

    // --- Filters, counts, search ------------------------------------------------

    public function test_each_filter_and_its_count_and_nobook_is_the_owners(): void
    {
        $book = $this->book('Words of Radiance');
        $listening = $this->audiobook('Listening one', $book->id);
        $finished = $this->audiobook('Finished one');
        $zero = $this->audiobook('At zero', null, ['status' => Audiobook::STATUS_READY]);
        $this->audiobook('Untouched');
        $this->progress($listening, 1000);
        $this->progress($finished, 3_600_000, null, true);
        $this->progress($zero, 0);

        $shelf = app(AudiobookShelf::class);
        $owner = CurrentReader::ownerId();
        $all = $shelf->list($owner, [], true);
        $this->assertSame(['all' => 4, 'listening' => 1, 'unstarted' => 2, 'finished' => 1, 'nobook' => 3], $all['counts']);
        $this->assertSame([3, 2], [$all['nobook'], $all['unmatched']]);
        $this->assertSame(['Listening one'], $this->order('title', ['filter' => 'listening']));
        $this->assertSame(['At zero', 'Untouched'], $this->order('title', ['filter' => 'unstarted']));
        $this->assertSame(['Finished one'], $this->order('title', ['filter' => 'finished']));
        $this->assertSame(['At zero', 'Finished one', 'Untouched'], $this->order('title', ['filter' => 'nobook']));

        // A reader asking for nobook gets all, and has no nobook count.
        $readerList = $shelf->list($owner, ['filter' => 'nobook'], false);
        $this->assertSame('all', $readerList['filter']);
        $this->assertCount(4, $readerList['ids']);
        $this->assertArrayNotHasKey('nobook', $readerList['counts']);
    }

    public function test_counts_are_over_the_searched_set(): void
    {
        $a = $this->audiobook('Mistborn: The Final Empire');
        $this->audiobook('Mistborn: The Well of Ascension');
        $this->audiobook('Elantris');
        $this->progress($a, 1000);

        $result = app(AudiobookShelf::class)->list(CurrentReader::ownerId(), ['q' => 'mistborn', 'filter' => 'unstarted'], true);
        $this->assertSame(['all' => 2, 'listening' => 1, 'unstarted' => 1, 'finished' => 0, 'nobook' => 2], $result['counts']);
        $this->assertCount(1, $result['ids']);
        $this->assertSame(3, $result['library']);

        $html = $this->get(route('audiobooks.index', ['q' => 'mistborn', 'filter' => 'unstarted']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-chip="listening"[^>]*>\s*Listening\s*<span class="lib-chip-count">1</span>#', $html);
        $this->assertMatchesRegularExpression('#data-chip="all"[^>]*>\s*All\s*<span class="lib-chip-count">2</span>#', $html);
        $this->assertMatchesRegularExpression('#class="lib-chip is-on" data-chip="unstarted"\s+aria-current="page"#', $html);
        $this->assertStringContainsString('<span class="mono-num">1</span> of <span class="mono-num">3</span> audiobooks.', $html);
    }

    public function test_search_by_series_original_title_narrator_and_the_books_name(): void
    {
        $book = $this->book('The Stormlight Archive Omnibus', 'Brandon Sanderson');
        $this->audiobook('Sunreach', null, ['series' => 'Skyward Flight']);
        $this->audiobook('Renamed', null, ['original_title' => 'Old File Name (Unabridged)']);
        $this->audiobook('Read by Kate', null, ['narrator' => 'Kate Reading']);
        $this->audiobook('Linked', $book->id);
        $this->audiobook('Other');

        $this->assertSame(['Sunreach'], $this->order('title', ['q' => 'skyward']));
        $this->assertSame(['Renamed'], $this->order('title', ['q' => 'unabridged']));
        $this->assertSame(['Read by Kate'], $this->order('title', ['q' => 'kate rea']));
        $this->assertSame(['Linked'], $this->order('title', ['q' => 'omnibus']));
    }

    public function test_search_filter_and_sort_together(): void
    {
        $this->audiobook('Mistborn A', null, ['duration_ms' => 1000]);
        $this->audiobook('Mistborn B', null, ['duration_ms' => 9000]);
        $c = $this->audiobook('Mistborn C', null, ['duration_ms' => 5000]);
        $this->audiobook('Elantris', null, ['duration_ms' => 99000]);
        $this->progress($c, 100);

        $html = $this->get(route('audiobooks.index', ['q' => 'mistborn', 'filter' => 'unstarted', 'sort' => 'length']))->assertOk()->getContent();
        $ids = $this->pageIds($html);
        $this->assertSame(Audiobook::whereIn('title', ['Mistborn B', 'Mistborn A'])->orderByDesc('duration_ms')->pluck('id')->all(), $ids);
        // The search form keeps the filter and the view; the sort is its own select.
        $this->assertStringContainsString('<input type="hidden" name="filter" value="unstarted">', $html);
        $this->assertStringContainsString('<option value="length" selected>Sort: longest</option>', $html);
        // The chips keep the search and the sort.
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', ['q' => 'mistborn', 'filter' => 'finished', 'sort' => 'length', 'view' => 'grid'])) . '"', $html);
        // "All" by the search clears the search only.
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', ['filter' => 'unstarted', 'sort' => 'length', 'view' => 'grid'])) . '" class="btn btn-ghost"', $html);
    }

    // --- Session memory, pagination ------------------------------------------------

    public function test_the_sort_and_view_are_remembered_and_an_explicit_query_wins(): void
    {
        $this->audiobook('Alpha', null, ['duration_ms' => 1000]);
        $this->audiobook('Beta', null, ['duration_ms' => 9000]);

        $this->get(route('audiobooks.index', ['sort' => 'length', 'view' => 'table']))->assertOk()->assertSessionHas('audiobooks_sort', 'length')->assertSessionHas('audiobooks_view', 'table');
        $html = $this->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<option value="length" selected>', $html);
        $this->assertStringContainsString('id="audiobooksTable"', $html);
        $this->assertSame(Audiobook::orderByDesc('duration_ms')->pluck('id')->all(), $this->pageIds($html));

        $html = $this->get(route('audiobooks.index', ['sort' => 'title', 'view' => 'grid']))->assertOk()->assertSessionHas('audiobooks_sort', 'title')->getContent();
        $this->assertStringContainsString('id="audiobooksGrid"', $html);
        $this->assertStringNotContainsString('id="audiobooksTable"', $html);
        // A bad value neither wins nor is remembered.
        $this->get(route('audiobooks.index', ['sort' => 'bogus', 'view' => 'cards']))->assertOk()->assertSessionHas('audiobooks_sort', 'title')->assertSessionHas('audiobooks_view', 'grid');
    }

    public function test_sixty_one_audiobooks_make_two_pages_and_the_links_keep_the_query(): void
    {
        for ($i = 1; $i <= 61; $i++) {
            $this->audiobook(sprintf('Story %02d', $i), null, ['status' => Audiobook::STATUS_READY]);
        }
        $query = ['q' => 'story', 'filter' => 'unstarted', 'sort' => 'title', 'view' => 'table'];

        $first = $this->get(route('audiobooks.index', $query))->assertOk()->getContent();
        $this->assertCount(60, $this->pageIds($first));
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', $query + ['page' => 2])) . '">Next</a>', $first);
        $this->assertStringNotContainsString('>Previous</a>', $first);
        $this->assertStringContainsString('<span class="mono-num">61</span> of <span class="mono-num">61</span> audiobooks.', $first);

        $second = $this->get(route('audiobooks.index', $query + ['page' => 2]))->assertOk()->getContent();
        $this->assertSame([Audiobook::where('title', 'Story 61')->value('id')], $this->pageIds($second));
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', $query)) . '">Previous</a>', $second);
        $this->assertStringNotContainsString('>Next</a>', $second);
    }

    // --- Grid ------------------------------------------------------------------

    public function test_the_grid_tile_shows_series_length_badges_and_a_sibling_match_link(): void
    {
        $book = $this->book('Words of Radiance');
        $this->audiobook('Sunreach', null, ['series' => 'Skyward Flight', 'series_index' => 3, 'duration_ms' => 22_320_000]);
        $this->audiobook('Left alone', null, ['status' => Audiobook::STATUS_READY, 'author' => null, 'duration_ms' => 3_600_000]);
        $this->audiobook('Matched', $book->id);

        $html = $this->get(route('audiobooks.index', ['view' => 'grid']))->assertOk()->getContent();
        $this->assertStringContainsString('<span class="home-tile-meta ab-tile-series">Skyward Flight #3</span>', $html);
        $this->assertMatchesRegularExpression('#Brandon Sanderson · 6 h 12 min\s*</span>#', $html);
        $this->assertMatchesRegularExpression('#<span class="home-tile-meta">\s*1 h\s*</span>#', $html);
        $this->assertStringContainsString('<span class="ab-badge" data-ab-badge>Unmatched</span>', $html);
        $this->assertStringContainsString('<span class="ab-badge" data-ab-badge>No book</span>', $html);
        $this->assertSame(2, substr_count($html, 'data-ab-badge'));
        $this->assertSame(2, substr_count($html, 'data-ab-match'));
        $sunreach = Audiobook::where('title', 'Sunreach')->value('id');
        $this->assertStringContainsString(e(route('audiobooks.manage', ['for' => $sunreach, 'return' => 'shelf'])) . '#matchPanel', $html);

        // No link inside a link: each tile's main <a> closes before the match link opens.
        preg_match_all('#<li class="ab-item">(.*?)</li>#s', $html, $tiles);
        foreach ($tiles[1] as $tile) {
            preg_match_all('#<a\b|</a>#', $tile, $tags);
            $depth = 0;
            foreach ($tags[0] as $tag) {
                $depth += $tag === '</a>' ? -1 : 1;
                $this->assertLessThanOrEqual(1, $depth, 'An <a> nested in another');
            }
        }
    }

    // --- Table -----------------------------------------------------------------

    public function test_the_table_view_renders_its_columns(): void
    {
        $collection = $this->book('Skyward Flight: the Collection');
        foreach (['Sunreach' => 1, 'ReDawn' => 2, 'Evershore' => 3] as $title => $n) {
            $this->audiobook($title, $collection->id, ['series' => 'Skyward Flight', 'series_index' => $n, 'narrator' => 'Suzy Jackson']);
        }
        $alone = $this->audiobook('Alone', null, ['duration_ms' => 22_320_000]);
        $this->progress($alone, 11_160_000);
        $done = $this->audiobook('Done');
        $this->progress($done, 3_600_000, null, true);

        // Searched (every one has this author), so the series' three are rows of their own, not one series row.
        $html = $this->get(route('audiobooks.index', ['view' => 'table', 'sort' => 'length', 'q' => 'Sanderson']))->assertOk()->getContent();
        foreach (['Title', 'Author', 'Narrator', 'Length', 'Progress', 'Book', 'Added'] as $column) {
            $this->assertMatchesRegularExpression('#<th scope="col"[^>]*>' . $column . '</th>#', $html);
        }
        $this->assertStringContainsString('<th scope="col" aria-sort="descending">Length</th>', $html);
        $this->assertSame(1, substr_count($html, 'aria-sort='));
        $this->assertStringContainsString('<span class="ab-table-muted">one of 3</span>', $html);
        $this->assertSame(3, substr_count($html, 'one of 3'));
        $this->assertStringContainsString('<span class="ab-table-muted">No book</span>', $html);
        $this->assertStringContainsString('<span class="ab-table-muted">Skyward Flight #2</span>', $html);
        $this->assertStringContainsString('50% · 3 h 6 min left', $html);
        $this->assertMatchesRegularExpression('#<td>\s*Finished\s*</td>#', $html);
        $this->assertStringContainsString('<span class="ab-table-muted">Not started</span>', $html);
        $this->assertStringContainsString('Suzy Jackson', $html);
        $this->assertStringContainsString('href="' . route('novels.show', $collection->id) . '">Skyward Flight: the Collection</a>', $html);
        $this->assertStringContainsString(now()->format('j M Y'), $html);
        // The owner's column: Change book / Match to a book.
        $this->assertSame(3, substr_count($html, '>Change book<'));
        $this->assertSame(2, substr_count($html, '>Match to a book<'));
        // Sideways scrolling in its own box.
        $this->assertStringContainsString('class="table-responsive ab-table-wrap"', $html);

        $this->assertStringContainsString('<th scope="col" aria-sort="ascending">Title</th>', $this->get(route('audiobooks.index', ['sort' => 'title']))->getContent());
        $this->assertStringNotContainsString('aria-sort=', $this->get(route('audiobooks.index', ['sort' => 'listened']))->getContent());
    }

    // --- The owner's notice and a reader's view --------------------------------

    public function test_the_owners_notice_plural_singular_and_hidden_under_nobook(): void
    {
        $book = $this->book('Words of Radiance');
        $this->audiobook('Linked', $book->id);
        $this->audiobook('Waiting');
        $this->audiobook('Standalone', null, ['status' => Audiobook::STATUS_READY]);

        $html = $this->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#2 audiobooks are not linked to a book\.\s+1 of them is waiting for you to decide\.#', $html);
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', ['filter' => 'nobook', 'sort' => 'title', 'view' => 'grid'])) . '">Show them</a>', $html);
        $this->assertStringNotContainsString('id="audiobooksNoBookNotice"', $this->get(route('audiobooks.index', ['filter' => 'nobook']))->getContent());

        $this->audiobook('Waiting too');
        $this->assertMatchesRegularExpression('#3 audiobooks are not linked to a book\.\s+2 of them are waiting for you to decide\.#', $this->get(route('audiobooks.index'))->getContent());

        Audiobook::where('title', '!=', 'Standalone')->whereNull('novel_id')->update(['novel_id' => $book->id, 'status' => Audiobook::STATUS_READY]);
        $html = $this->get(route('audiobooks.index'))->getContent();
        $this->assertStringContainsString('1 audiobook is not linked to a book.', $html);
        $this->assertStringNotContainsString('waiting for you to decide', $html);

        Audiobook::whereNull('novel_id')->update(['novel_id' => $book->id]);
        $this->assertStringNotContainsString('id="audiobooksNoBookNotice"', $this->get(route('audiobooks.index'))->getContent());
    }

    public function test_a_reader_sees_no_owner_tools(): void
    {
        $book = $this->book('Words of Radiance');
        $this->audiobook('Linked', $book->id);
        $this->audiobook('Waiting');
        $reader = $this->reader();

        $this->asSignedIn($reader);
        foreach (['grid', 'table'] as $view) {
            $html = $this->get(route('audiobooks.index', ['view' => $view, 'filter' => 'nobook']))->assertOk()->getContent();
            $this->assertStringNotContainsString('data-chip="nobook"', $html);
            $this->assertStringContainsString('class="lib-chip is-on" data-chip="all"', $html);
            $this->assertStringNotContainsString('data-ab-badge', $html);
            $this->assertStringNotContainsString('data-ab-match', $html);
            $this->assertStringNotContainsString('Match to a book', $html);
            $this->assertStringNotContainsString('Change book', $html);
            $this->assertStringNotContainsString('not linked to a book', $html);
            $this->assertStringNotContainsString('<span class="visually-hidden">Matching</span>', $html);
            $this->assertCount(2, $this->pageIds($html));
        }
        $page = $this->get(route('audiobooks.show', Audiobook::where('title', 'Linked')->value('id')))->assertOk()->getContent();
        $this->assertStringContainsString('Audiobook of <a', $page);
        $this->assertStringNotContainsString('data-ab-match', $page);
        $this->assertStringNotContainsString('id="audiobookBookLine"', $this->get(route('audiobooks.show', Audiobook::where('title', 'Waiting')->value('id')))->getContent());

        // The signed-in owner does see them.
        $owner = User::findOrFail(CurrentReader::ownerId());
        $this->asSignedIn($owner);
        $this->assertStringContainsString('data-ab-match', $this->get(route('audiobooks.index'))->assertOk()->getContent());
    }

    public function test_empty_states(): void
    {
        $this->get(route('audiobooks.index'))->assertOk()->assertSee('No audiobooks yet')->assertDontSee('No audiobook matches');
        $this->audiobook('Elantris');
        $html = $this->get(route('audiobooks.index', ['q' => 'nothing like it', 'sort' => 'author']))->assertOk()->getContent();
        $this->assertStringContainsString('No audiobook matches', $html);
        $this->assertStringContainsString('href="' . e(route('audiobooks.index', ['sort' => 'author', 'view' => 'grid'])) . '" class="btn btn-primary">Clear filters</a>', $html);
        $this->assertStringNotContainsString('No audiobooks yet', $html);
        // A chip with nothing in it.
        $this->assertStringContainsString('No audiobook matches', $this->get(route('audiobooks.index', ['filter' => 'finished']))->getContent());
    }

    public function test_continue_listening_only_on_the_plain_first_page(): void
    {
        $a = $this->audiobook('Elantris');
        $this->progress($a, 1000);
        $this->assertStringContainsString('id="continue-listening"', $this->get(route('audiobooks.index'))->getContent());
        $this->assertStringNotContainsString('id="continue-listening"', $this->get(route('audiobooks.index', ['filter' => 'listening']))->getContent());
        $this->assertStringNotContainsString('id="continue-listening"', $this->get(route('audiobooks.index', ['q' => 'elan']))->getContent());
        $this->assertStringContainsString('id="continue-listening"', $this->get(route('audiobooks.index', ['sort' => 'length', 'view' => 'table']))->getContent());
    }

    // --- Matching from the shelf ---------------------------------------------

    public function test_matching_with_return_shelf_goes_back_to_the_shelf(): void
    {
        $book = $this->book('Words of Radiance');
        $first = $this->audiobook('Words of Radiance (Unabridged)');
        $second = $this->audiobook('Another one');

        // Another remains without a book: back to the No book chip, with the flash.
        $this->post(route('audiobooks.manage.match', $first->id), ['novel_id' => $book->id, 'return' => 'shelf'])
            ->assertRedirect(route('audiobooks.index', ['filter' => 'nobook']))
            ->assertSessionHas('success', '“Words of Radiance (Unabridged)” is now the audiobook of “Words of Radiance”.');
        $this->get(route('audiobooks.index', ['filter' => 'nobook']))->assertOk()->assertSee('is now the audiobook of');

        // An error: back to the panel, still on the way to the shelf.
        $this->post(route('audiobooks.manage.match', $second->id), ['return' => 'shelf'])
            ->assertRedirect(route('audiobooks.manage', ['for' => $second->id, 'return' => 'shelf']) . '#matchPanel')
            ->assertSessionHas('error', 'Choose a book, or leave it standalone.');
        $this->post(route('audiobooks.manage.match', $second->id), ['novel_id' => 999999, 'return' => 'shelf'])
            ->assertRedirect(route('audiobooks.manage', ['for' => $second->id, 'return' => 'shelf']) . '#matchPanel');

        // The last one linked: the plain shelf.
        $this->post(route('audiobooks.manage.match', $second->id), ['novel_id' => $book->id, 'return' => 'shelf'])
            ->assertRedirect(route('audiobooks.index'))
            ->assertSessionHas('success', '“Another one” is now one of the 2 audiobooks of “Words of Radiance”.');
    }

    public function test_leaving_it_standalone_from_the_shelf_keeps_the_no_book_chip(): void
    {
        $a = $this->audiobook('Lone');
        $this->post(route('audiobooks.manage.match', $a->id), ['standalone' => 1, 'return' => 'shelf'])
            ->assertRedirect(route('audiobooks.index', ['filter' => 'nobook']))
            ->assertSessionHas('success', '“Lone” is a standalone audiobook.');
    }

    public function test_matching_without_return_is_unchanged(): void
    {
        $book = $this->book('Words of Radiance');
        $a = $this->audiobook('One');
        $this->post(route('audiobooks.manage.match', $a->id), [])->assertRedirect(route('audiobooks.manage', ['for' => $a->id]));
        $this->post(route('audiobooks.manage.match', $a->id), ['novel_id' => $book->id, 'return' => 'elsewhere'])->assertRedirect(route('audiobooks.manage'));
        $b = $this->audiobook('Two');
        $this->post(route('audiobooks.manage.match', $b->id), ['novel_id' => $book->id])->assertRedirect(route('audiobooks.manage'));
    }

    public function test_the_match_panel_carries_return_only_when_asked(): void
    {
        $this->book('Words of Radiance');
        $a = $this->audiobook('Words of Radiance', null, ['series' => 'Words of Radiance']);
        $html = $this->get(route('audiobooks.manage', ['for' => $a->id, 'return' => 'shelf']))->assertOk()->getContent();
        preg_match('#<section aria-labelledby="matchTitle".*?</section>#s', $html, $panel);
        $forms = substr_count($panel[0], '<form');
        $this->assertGreaterThanOrEqual(3, $forms); // the search, a result, Leave it standalone
        $this->assertSame($forms, substr_count($panel[0], '<input type="hidden" name="return" value="shelf">'));

        $this->assertStringNotContainsString('name="return"', $this->get(route('audiobooks.manage', ['for' => $a->id]))->assertOk()->getContent());
    }

    // --- The player page -------------------------------------------------------

    public function test_the_player_page_shows_the_series_and_the_book(): void
    {
        $book = $this->book('Words of Radiance');
        $only = $this->audiobook('Words of Radiance (Unabridged)', $book->id, ['series' => 'The Stormlight Archive', 'series_index' => 2]);
        $html = $this->get(route('audiobooks.show', $only->id))->assertOk()->getContent();
        $this->assertStringContainsString('<span data-ab-series>The Stormlight Archive #2</span>', $html);
        $this->assertStringContainsString('Audiobook of <a href="' . route('novels.show', $book->id) . '">“Words of Radiance”</a>', $html);
        $this->assertMatchesRegularExpression('#data-ab-match>Change book</a>#', $html);
        $this->assertStringContainsString(e(route('audiobooks.manage', ['for' => $only->id, 'return' => 'shelf'])) . '#matchPanel', $html);

        $collection = $this->book('Skyward Flight: the Collection');
        $parts = [];
        foreach (['Sunreach', 'ReDawn', 'Evershore'] as $title) {
            $parts[] = $this->audiobook($title, $collection->id);
        }
        $html = $this->get(route('audiobooks.show', $parts[1]->id))->assertOk()->getContent();
        $this->assertStringContainsString('One of 3 audiobooks of <a href="' . route('novels.show', $collection->id) . '">“Skyward Flight: the Collection”</a>', $html);
        $this->assertStringNotContainsString('data-ab-series', $html);

        $lone = $this->audiobook('Lone');
        $html = $this->get(route('audiobooks.show', $lone->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('Audiobook of', $html);
        $this->assertMatchesRegularExpression('#data-ab-match>Match to a book</a>#', $html);
    }

    // --- Queries ---------------------------------------------------------------

    public function test_the_shelf_takes_a_fixed_number_of_queries(): void
    {
        $count = function (int $n, array $query): int {
            Audiobook::query()->forceDelete();
            $book = $this->book('Book ' . uniqid());
            for ($i = 0; $i < $n; $i++) {
                $a = $this->audiobook("Story {$i}", $i % 2 === 0 ? $book->id : null, ['series' => 'Saga', 'series_index' => $i]);
                if ($i % 3 === 0) {
                    $this->progress($a, 1000 + $i, now()->subMinutes($i)->toDateTimeString());
                }
            }
            // A first request fills the layout's caches (the navigation's counts); the second is measured.
            $this->get(route('audiobooks.index', $query))->assertOk();
            AudiobookLibrary::forgetNovelMap();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('audiobooks.index', $query))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        foreach ([['view' => 'grid', 'sort' => 'progress'], ['view' => 'table', 'sort' => 'series', 'q' => 'story']] as $query) {
            DB::table('audiobook_progress')->delete();
            $five = $count(5, $query);
            DB::table('audiobook_progress')->delete();
            $forty = $count(40, $query);
            $this->assertSame($five, $forty, 'The shelf\'s queries grow with the number of audiobooks (' . json_encode($query) . ')');
            $this->assertLessThan(15, $forty);
        }
    }
}
