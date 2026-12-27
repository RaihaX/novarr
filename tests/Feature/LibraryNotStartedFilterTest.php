<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Tag;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The Library's "Not started" chip (?filter=unstarted): the series this
 * reader has read nothing of, the ones whose tile says "NOT STARTED". With
 * Reading and Finished it splits a library three ways, in every library,
 * and it combines with search, tag, sort, view and paging like the others.
 */
class LibraryNotStartedFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
    }

    /** A series with $chapters downloaded chapters, the first $read of them read by $reader (default: the owner). */
    private function series(string $name, int $chapters = 0, int $read = 0, array $attrs = [], ?User $reader = null): Novel
    {
        $novel = Novel::create(array_merge([
            'name' => $name,
            'author' => 'Someone',
            'status' => 0,
            'group_id' => 1,
            'no_of_chapters' => $chapters,
        ], $attrs));
        for ($n = 1; $n <= $chapters; $n++) {
            $chapter = NovelChapter::create([
                'novel_id' => $novel->id,
                'chapter' => $n,
                'book' => 0,
                'label' => "Chapter {$n}",
                'url' => "https://example.test/{$novel->id}/c-{$n}",
            ]);
            $chapter->forceFill(['status' => 1, 'download_date' => now()->subDays(5)])->saveQuietly();
            if ($n <= $read) {
                $this->markRead($chapter, $reader, now()->subHour());
            }
        }

        return $novel;
    }

    /** The owner's mix: one part read, one finished, two with nothing read (one of them without a chapter yet). */
    private function mixedLibrary(array $attrs = []): array
    {
        return [
            'reading' => $this->series('Bbb Part Read', 10, 4, $attrs),
            'finished' => $this->series('Ccc Finished', 3, 3, $attrs),
            'unread' => $this->series('Aaa Unread', 5, 0, $attrs),
            'empty' => $this->series('Ddd No Chapters', 0, 0, $attrs),
        ];
    }

    private function page(array $query): string
    {
        return $this->get(route('novels.index', $query))->assertOk()->getContent();
    }

    /** The grid's tile ids, in page order. */
    private static function tiles(string $html): array
    {
        preg_match_all('#<li class="lib-tile" data-id="(\d+)"#', $html, $m);

        return array_map('intval', $m[1]);
    }

    /** The chip row's keys, in order. */
    private static function chips(string $html): array
    {
        preg_match('#<nav class="lib-chips.*?</nav>#s', $html, $row);
        preg_match_all('#data-chip="(\w+)"#', $row[0] ?? '', $m);

        return $m[1];
    }

    private function flushLibraryCaches(): void
    {
        Cache::flush();
        Cache::put('dashboard_attention', [], 900);
    }

    public function test_the_chip_lists_only_series_with_nothing_read(): void
    {
        $n = $this->mixedLibrary();

        $html = $this->page(['filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name']);

        $this->assertSame([$n['unread']->id, $n['empty']->id], self::tiles($html));
        // A chip: one flat list, the chip marked, "showing 2", every tile "NOT STARTED".
        $this->assertStringNotContainsString('lib-shelf-title', $html);
        $this->assertMatchesRegularExpression('#class="lib-chip is-on" data-chip="unstarted"\s+aria-current="page"#', $html);
        $this->assertMatchesRegularExpression('#showing <span class="mono-num">2</span>#', $html);
        $this->assertSame(2, substr_count($html, '>NOT STARTED<'));
        // Counted as one filter, removable under the toolbar by its name.
        $this->assertStringContainsString('data-filter-count="1"', $html);
        $this->assertStringContainsString('data-active-filter="filter" aria-label="Remove filter: Not started"', $html);
    }

    public function test_reading_not_started_and_finished_split_the_library(): void
    {
        $n = $this->mixedLibrary();
        $ids = fn(string $filter) => self::tiles($this->page(['filter' => $filter, 'view' => 'grid', 'sort' => 'name']));

        $this->assertSame([$n['reading']->id], $ids('reading'));
        $this->assertSame([$n['unread']->id, $n['empty']->id], $ids('unstarted'));
        $this->assertSame([$n['finished']->id], $ids('finished'));
        $this->assertCount(4, $ids('all'));
    }

    public function test_the_chip_sits_with_the_reading_states_and_in_the_sheet(): void
    {
        $this->mixedLibrary();
        $html = $this->page(['medium' => 'novel']);

        // After New chapters, as in the apps; no count, like Reading and Finished.
        $this->assertSame(['all', 'reading', 'new', 'unstarted', 'attention', 'offline', 'finished', 'translated', 'original'], self::chips($html));
        $this->assertMatchesRegularExpression('#data-chip="unstarted"\s*>\s*Not started\s*</a>#', $html);
        // The same choice in the Filters sheet (the phone's only place for it).
        $this->assertMatchesRegularExpression('#<input type="radio" class="btn-check" name="filter" value="unstarted" id="libFilter-unstarted"\s*>\s*<label class="lib-chip" for="libFilter-unstarted">\s*Not started\s*</label>#', $html);
        // Its link keeps the library and drops the page.
        $this->assertSame(1, preg_match('#<a href="([^"]+)" class="lib-chip " data-chip="unstarted"#', $html, $link));
        parse_str((string) parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $query);
        $this->assertEquals(['filter' => 'unstarted', 'medium' => 'novel'], $query);
    }

    public function test_it_combines_with_search_tag_sort_and_the_table(): void
    {
        $n = $this->mixedLibrary();
        $tag = Tag::create(['name' => 'Fantasy']);
        $n['unread']->tags()->attach($tag->id);
        $n['reading']->tags()->attach($tag->id);
        $other = $this->series('Aaa Unread Too', 2, 0);

        // Search: the unread ones matching it only.
        $this->assertSame([$n['unread']->id, $other->id], self::tiles($this->page(['filter' => 'unstarted', 'search' => 'Aaa', 'view' => 'grid', 'sort' => 'name'])));
        // Tag: the tagged unread one, not the tagged one being read.
        $this->assertSame([$n['unread']->id], self::tiles($this->page(['filter' => 'unstarted', 'tag' => $tag->id, 'view' => 'grid', 'sort' => 'name'])));
        // A search that only matches a started series: the "no match" empty state.
        $html = $this->page(['filter' => 'unstarted', 'search' => 'Part Read', 'view' => 'grid']);
        $this->assertSame([], self::tiles($html));
        $this->assertStringContainsString('No novels match those filters', $html);

        // The table lists the same series.
        $table = $this->page(['filter' => 'unstarted', 'view' => 'table', 'sort' => 'name']);
        foreach (['Aaa Unread', 'Aaa Unread Too', 'Ddd No Chapters'] as $name) {
            $this->assertStringContainsString('aria-label="Select ' . $name . '"', $table);
        }
        foreach (['Bbb Part Read', 'Ccc Finished'] as $name) {
            $this->assertStringNotContainsString('aria-label="Select ' . $name . '"', $table);
        }
    }

    public function test_each_reader_sees_their_own_not_started(): void
    {
        $n = $this->mixedLibrary();
        $second = User::factory()->create(['name' => 'Second Reader']);
        // The second reader has read one chapter, of the series the owner has not started.
        $this->markRead(NovelChapter::where('novel_id', $n['unread']->id)->where('chapter', 1)->first(), $second);
        $query = ['filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name'];

        $this->assertSame([$n['unread']->id, $n['empty']->id], self::tiles($this->page($query)));

        $this->actAsReader($second);
        $this->assertSame([$n['reading']->id, $n['finished']->id, $n['empty']->id], self::tiles($this->page($query)));
        $this->assertSame([$n['unread']->id], self::tiles($this->page(['filter' => 'reading'] + $query)));
    }

    public function test_a_series_leaves_the_chip_once_a_chapter_is_read(): void
    {
        $n = $this->mixedLibrary();
        $query = ['filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name'];
        $this->assertContains($n['unread']->id, self::tiles($this->page($query)));

        $this->markRead(NovelChapter::where('novel_id', $n['unread']->id)->where('chapter', 1)->first());
        $this->flushLibraryCaches();

        $this->assertSame([$n['empty']->id], self::tiles($this->page($query)));
    }

    public function test_nothing_left_to_start_has_its_own_empty_state(): void
    {
        $this->series('Bbb Part Read', 10, 4);

        $html = $this->page(['filter' => 'unstarted', 'view' => 'grid']);

        $this->assertSame([], self::tiles($html));
        $this->assertStringContainsString('Nothing left to start', $html);
        $this->assertStringContainsString('Novels you have not started reading show up here.', $html);
    }

    public function test_paging_keeps_the_chip_and_counts_only_its_series(): void
    {
        // 45 unread and 3 started: two pages of the grid (42 a page).
        foreach (range(1, 45) as $i) {
            $this->series(sprintf('Unread %02d', $i));
        }
        foreach (range(1, 3) as $i) {
            $this->series("Started {$i}", 4, 2);
        }
        $query = ['filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name'];

        $first = $this->page($query);
        $this->assertCount(42, self::tiles($first));
        $this->assertMatchesRegularExpression('#showing <span class="mono-num">45</span>#', $first);
        $this->assertMatchesRegularExpression('#href="[^"]*filter=unstarted[^"]*page=2"#', $first);
        $this->assertStringNotContainsString('page=3', $first);

        $second = $this->page($query + ['page' => 2]);
        $this->assertCount(3, self::tiles($second));
        $this->assertStringNotContainsString('Started', $second);
    }

    public function test_every_library_has_the_chip(): void
    {
        foreach ([Novel::MEDIUM_NOVEL, Novel::MEDIUM_MANGA, Novel::MEDIUM_BOOK, Novel::MEDIUM_COMIC] as $medium) {
            $n = $this->mixedLibrary(['medium' => $medium]);
            $this->flushLibraryCaches();

            $html = $this->page(['medium' => $medium, 'filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name']);

            $this->assertContains('unstarted', self::chips($html), $medium);
            $this->assertSame([$n['unread']->id, $n['empty']->id], self::tiles($html), $medium);
            $this->assertMatchesRegularExpression('#class="lib-chip is-on" data-chip="unstarted"#', $html, $medium);
        }

        // Books have no New chapters chip: Not started follows Reading.
        $this->assertSame(['all', 'reading', 'unstarted', 'offline', 'finished', 'audiobooks'], self::chips($this->page(['medium' => 'book'])));
    }

    public function test_in_books_a_series_card_holds_only_its_unread_books(): void
    {
        $book = fn(string $name, int $index, int $read) => $this->series($name, 4, $read, [
            'medium' => Novel::MEDIUM_BOOK, 'series' => 'Invented Saga', 'series_index' => $index,
        ]);
        $book('Saga One', 1, 4);
        $book('Saga Two', 2, 0);
        $book('Saga Three', 3, 0);
        $alone = $this->series('Standalone Unread', 4, 0, ['medium' => Novel::MEDIUM_BOOK]);
        $this->series('Standalone Started', 4, 1, ['medium' => Novel::MEDIUM_BOOK]);

        $html = $this->page(['medium' => 'book', 'filter' => 'unstarted', 'view' => 'grid', 'sort' => 'name']);

        // The two unread books of the saga as one card, and the unread standalone.
        $this->assertSame(1, preg_match('#<li class="lib-tile lib-tile-series" data-series="Invented Saga">.*?</li>#s', $html, $card));
        $this->assertStringContainsString('series of 2 books', $card[0]);
        $this->assertStringContainsString('>NOT STARTED<', $card[0]);
        $this->assertSame([$alone->id], self::tiles($html));
        $this->assertStringNotContainsString('Standalone Started', $html);
    }

    public function test_an_unknown_filter_name_is_still_the_whole_library(): void
    {
        $this->mixedLibrary();

        $this->assertCount(4, self::tiles($this->page(['filter' => 'notstarted', 'view' => 'grid'])));
    }
}
