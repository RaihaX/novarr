<?php

namespace Tests\Feature;

use App\Novel;
use App\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The Library's one-row toolbar: the "Filters" control and its count, the
 * Filters sheet, the removable chips of the filters that are on, and the
 * tag filter (this library's tags only, junk left out). Same query
 * parameters as before: only the layout changed.
 */
class LibraryFiltersWebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
    }

    private function novel(string $name, array $attrs = []): Novel
    {
        return Novel::create(array_merge([
            'name' => $name,
            'author' => 'Some Author',
            'status' => 0,
            'group_id' => 1,
            'no_of_chapters' => 1,
        ], $attrs));
    }

    private function page(array $query): string
    {
        return $this->get(route('novels.index', $query))->assertOk()->getContent();
    }

    /** The tag names the sheet's tag filter offers, in order (without "All tags"). */
    private static function offeredTags(string $html): array
    {
        if (!preg_match('#<fieldset class="lib-filter-group lib-tag-filter".*?</fieldset>#s', $html, $box)) {
            return [];
        }
        preg_match_all('#<input type="radio" class="form-check-input" name="tag" value="\d+"[^>]*>\s*<span>([^<]+)</span>#', $box[0], $m);

        return array_map('html_entity_decode', $m[1]);
    }

    public function test_no_filter_shows_a_plain_filters_control_and_the_sheet(): void
    {
        $this->novel('Invented Novel');
        $html = $this->page(['medium' => 'novel']);

        // One control opening the sheet; no count, no chips.
        $this->assertMatchesRegularExpression('#<button type="button" class="btn btn-secondary lib-filters-btn "[^>]*data-sheet-open="\#libFilters"[^>]*data-filter-count="0"#', $html);
        $this->assertStringNotContainsString('lib-filters-count', $html);
        $this->assertStringNotContainsString('class="lib-active', $html);

        // The sheet: every filter and the sort, Clear all and Done.
        $this->assertStringContainsString('<div class="nv-sheet lib-filter-sheet" id="libFilters" role="dialog" aria-modal="true"', $html);
        foreach (['name="filter" value="reading"', 'name="origin"', 'name="sort" id="libFilterSort"', 'data-filter-clear', '>Done</button>'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        // The sheet carries the library and view through; search, view toggle stay in the row.
        $this->assertMatchesRegularExpression('#data-lib-filters[^>]*>.*?<input type="hidden" name="medium" value="novel">#s', $html);
        $this->assertStringContainsString('class="form-control lib-search"', $html);
        $this->assertStringContainsString('data-view-choice="table"', $html);
    }

    public function test_the_count_and_one_removable_chip_per_filter(): void
    {
        $tag = Tag::create(['name' => 'Fantasy']);
        $this->novel('Invented Novel', ['origin' => 'translated', 'origin_language' => 'ja', 'origin_source' => 'source', 'origin_confidence' => 'high'])
            ->tags()->attach($tag->id);

        $html = $this->page(['medium' => 'novel', 'filter' => 'reading', 'tag' => $tag->id, 'origin' => 'jp', 'search' => 'Invented', 'sort' => 'name']);

        // Search and sort are not filters: three.
        $this->assertStringContainsString('data-filter-count="3"  aria-label="Filters, 3 on"', $html);
        $this->assertStringContainsString('<span class="lib-filters-count">· 3</span>', $html);

        preg_match_all('#<a href="([^"]+)" class="lib-active-chip[^"]*" data-active-filter="(\w+)" aria-label="Remove filter: ([^"]+)"#', $html, $m, PREG_SET_ORDER);
        $chips = [];
        foreach ($m as [, $href, $key, $label]) {
            parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $q);
            $chips[$key] = [$label, $q];
        }
        $this->assertSame(['filter', 'tag', 'origin'], array_keys($chips));
        $this->assertSame('Reading', $chips['filter'][0]);
        $this->assertSame('Tag: Fantasy', $chips['tag'][0]);
        $this->assertSame('Origin: Japanese', $chips['origin'][0]);

        // Each chip's link drops its own filter and keeps the rest (and the search).
        $this->assertArrayNotHasKey('filter', $chips['filter'][1]);
        $this->assertSame((string) $tag->id, $chips['filter'][1]['tag']);
        $this->assertArrayNotHasKey('tag', $chips['tag'][1]);
        $this->assertSame('jp', $chips['tag'][1]['origin']);
        $this->assertArrayNotHasKey('origin', $chips['origin'][1]);
        $this->assertSame('Invented', $chips['origin'][1]['search']);

        // The status chip has its own row from 768px: phone-only under the toolbar.
        $this->assertMatchesRegularExpression('#class="lib-active-chip lib-only-phone" data-active-filter="filter"#', $html);

        // The search form carries the filters through a new search.
        $this->assertMatchesRegularExpression('#role="search">.*?<input type="hidden" name="tag" value="' . $tag->id . '">.*?<input type="hidden" name="origin" value="jp">#s', $html);
    }

    public function test_the_library_switch_stays_on_the_page_not_in_the_sheet(): void
    {
        $this->novel('Invented Novel');
        $html = $this->page(['medium' => 'manga', 'filter' => 'reading']);

        // Phone row of four links, the current one marked; not a filter.
        $this->assertMatchesRegularExpression('#<nav class="lib-mediums lib-only-phone" aria-label="Library" data-scroll-strip>#', $html);
        preg_match('#<nav class="lib-mediums.*?</nav>#s', $html, $row);
        $this->assertSame(4, substr_count($row[0], '<a href='));
        $this->assertMatchesRegularExpression('#class="lib-chip is-on"\s+aria-current="page"\s*>Manga</a>#', $row[0]);
        $this->assertStringContainsString('data-filter-count="1"', $html);

        preg_match('#<div class="nv-sheet lib-filter-sheet".*?</form>#s', $html, $sheet);
        $this->assertStringNotContainsString('Web Novels', $sheet[0]);
        $this->assertStringContainsString('<input type="hidden" name="medium" value="manga">', $sheet[0]);
    }

    public function test_only_the_status_chip_keeps_the_chip_row_phone_only(): void
    {
        $this->novel('Invented Novel');
        $html = $this->page(['medium' => 'novel', 'filter' => 'finished']);
        $this->assertStringContainsString('data-filter-count="1"', $html);
        $this->assertStringContainsString('<div class="lib-active lib-only-phone"', $html);
    }

    public function test_the_tag_filter_lists_only_this_librarys_tags(): void
    {
        $shared = Tag::create(['name' => 'Romance']);
        $bookOnly = Tag::create(['name' => 'Historical Fiction']);
        $comicOnly = Tag::create(['name' => 'Superhero']);
        Tag::create(['name' => 'Unused']);

        $book = $this->novel('Invented Book', ['medium' => Novel::MEDIUM_BOOK]);
        $book->tags()->attach([$shared->id, $bookOnly->id]);
        $comic = $this->novel('Invented Comic', ['medium' => Novel::MEDIUM_COMIC]);
        $comic->tags()->attach([$shared->id, $comicOnly->id]);

        $this->assertSame(['Romance', 'Superhero'], self::offeredTags($this->page(['medium' => 'comic'])));
        $this->assertSame(['Historical Fiction', 'Romance'], self::offeredTags($this->page(['medium' => 'book'])));
        // No tags in this library: no tag filter at all.
        $this->assertSame([], self::offeredTags($this->page(['medium' => 'manga'])));
        $this->assertStringNotContainsString('lib-tag-filter', $this->page(['medium' => 'manga']));
    }

    public function test_junk_tags_are_not_offered_but_still_filter_from_the_url(): void
    {
        $novel = $this->novel('Invented Novel');
        $other = $this->novel('Other Novel');
        $names = ['Fantasy', '_Nb_Fixed', '["Science Fiction"', '"Aliens"]', 'Odd [bracket'];
        $tags = collect($names)->mapWithKeys(fn($n) => [$n => Tag::create(['name' => $n])]);
        $novel->tags()->attach($tags->pluck('id'));

        $html = $this->page(['medium' => 'novel']);
        $this->assertSame(['Fantasy'], self::offeredTags($html));
        $this->assertStringNotContainsString('_Nb_Fixed', $html);

        // The tag stays on the series, and ?tag= still filters by it; the
        // sheet shows it (chosen) so other changes keep it.
        $this->assertSame(5, $novel->tags()->count());
        $junk = $tags['_Nb_Fixed'];
        $filtered = $this->page(['medium' => 'novel', 'tag' => $junk->id, 'view' => 'grid']);
        $this->assertStringContainsString('Invented Novel', $filtered);
        $this->assertStringNotContainsString('Other Novel</span>', $filtered);
        $this->assertSame(['_Nb_Fixed', 'Fantasy'], self::offeredTags($filtered));
        $this->assertMatchesRegularExpression('#name="tag" value="' . $junk->id . '"\s+checked#', $filtered);
        $this->assertStringContainsString('aria-label="Remove filter: Tag: _Nb_Fixed"', $filtered);
    }

    public function test_a_long_tag_list_gets_the_type_to_filter_box(): void
    {
        $novel = $this->novel('Invented Novel');
        foreach (range(1, 9) as $i) {
            $novel->tags()->attach(Tag::create(['name' => "Tag {$i}"])->id);
        }
        $html = $this->page(['medium' => 'novel']);
        $this->assertStringContainsString('data-tag-filter', $html);
        $this->assertStringContainsString('class="form-control tag-picker-search"', $html);
        $this->assertStringContainsString('data-tag-keep', $html);
    }

    public function test_grid_titles_carry_the_full_title(): void
    {
        $long = 'An Invented Title That Is Far Too Long To Fit On Two Lines Of A Library Tile';
        $this->novel($long);
        $html = $this->page(['medium' => 'novel', 'view' => 'grid']);
        $this->assertStringContainsString('<span class="lib-tile-title" title="' . $long . '">' . $long . '</span>', $html);
    }
}
