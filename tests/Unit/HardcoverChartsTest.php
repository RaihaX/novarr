<?php

namespace Tests\Unit;

use App\Books\BookGenres;
use App\Books\HardcoverCharts;
use App\Sources\PagedDiscover;
use Tests\TestCase;

/**
 * The pure parts of the Hardcover genre charts (App\Books\HardcoverCharts):
 * which genre a book is in from its Genre tags (`cached_tags(path:
 * "Genre")`'s shape), each genre's tag slugs, the ranking, the fill from
 * New & popular, the paging and the New & popular where-expression.
 */
class HardcoverChartsTest extends TestCase
{
    /** Genre tags as Hardcover sends them: most given first. */
    private static function tags(string ...$names): array
    {
        $count = 100;

        return array_map(function (string $name) use (&$count) {
            $count -= 10;

            return ['tag' => $name, 'count' => $count, 'tagSlug' => strtolower(str_replace([' ', '&'], ['-', 'and'], $name)), 'category' => 'Genre', 'spoilerRatio' => 0];
        }, $names);
    }

    private static function entry(string $title, mixed $genres): array
    {
        return ['item' => ['name' => $title, 'url' => 'https://hardcover.app/books/' . strtolower(str_replace(' ', '-', $title))], 'genres' => HardcoverCharts::genreSlugs($genres)];
    }

    public function test_every_genre_and_shelf_has_hardcover_slugs(): void
    {
        foreach (BookGenres::all() as $genre) {
            $this->assertNotEmpty(BookGenres::hardcoverSlugs($genre), $genre);
        }
        $this->assertCount(2 + 10 + 11, BookGenres::all());
        $this->assertSame(['mystery', 'crime'], BookGenres::hardcoverSlugs('fiction:mystery'));
        $this->assertSame(['true-crime-b6c0544a-6d81-4bc0-8c7a-21ba7ca77548'], BookGenres::hardcoverSlugs('nonfiction:true-crime'));
        // A shelf alone: its own slug and every genre's.
        $fiction = BookGenres::hardcoverSlugs('fiction');
        $this->assertSame('fiction', $fiction[0]);
        foreach (['fantasy', 'crime', 'literary-fiction', 'literary', 'humor', 'young-adult'] as $slug) {
            $this->assertContains($slug, $fiction);
        }
        $this->assertNotContains('history', $fiction);
        $nonfiction = BookGenres::hardcoverSlugs('nonfiction');
        $this->assertSame('nonfiction', $nonfiction[0]);
        $this->assertContains('memoir', $nonfiction);
        $this->assertContains('personal-development', $nonfiction);
        $this->assertNull(BookGenres::hardcoverSlugs('poetry'));
        $this->assertNull(BookGenres::hardcoverSlugs('fiction:history'));
    }

    public function test_a_book_is_in_a_genre_by_its_first_three_genre_tags(): void
    {
        $this->assertSame(3, HardcoverCharts::TOP_GENRES);
        $dragon = self::tags('Fantasy', 'Romance', 'Fiction');
        $this->assertTrue(HardcoverCharts::inGenre($dragon, 'fiction:fantasy'));
        $this->assertTrue(HardcoverCharts::inGenre($dragon, 'fiction:romance'));
        $this->assertTrue(HardcoverCharts::inGenre($dragon, 'fiction'));
        $this->assertFalse(HardcoverCharts::inGenre($dragon, 'fiction:horror'));
        $this->assertFalse(HardcoverCharts::inGenre($dragon, 'nonfiction'));

        // A weak tail tag is ignored: Mystery fifth.
        $carl = self::tags('Fantasy', 'Science Fiction', 'LitRPG', 'Humor', 'Mystery');
        $this->assertFalse(HardcoverCharts::inGenre($carl, 'fiction:mystery'));
        $this->assertTrue(HardcoverCharts::inGenre($carl, 'fiction:science-fiction'));
        $this->assertFalse(HardcoverCharts::inGenre($carl, 'fiction:humour'), 'fourth');

        // Either of a genre's slugs: Mystery & crime is mystery or crime.
        $this->assertTrue(HardcoverCharts::inGenre(self::tags('Crime', 'Thriller'), 'fiction:mystery'));
        $this->assertTrue(HardcoverCharts::inGenre(self::tags('Literary'), 'fiction:literary'));
    }

    public function test_non_fiction_excludes_a_book_with_a_fiction_tag(): void
    {
        $thriller = self::tags('Thriller', 'Psychology', 'Mystery');
        $this->assertFalse(HardcoverCharts::inGenre($thriller, 'nonfiction:psychology'), 'a thriller tagged Psychology is not non-fiction');
        $this->assertFalse(HardcoverCharts::inGenre($thriller, 'nonfiction'));
        $this->assertTrue(HardcoverCharts::inGenre($thriller, 'fiction:thriller'));

        $brain = self::tags('Psychology', 'Nonfiction', 'Science');
        $this->assertTrue(HardcoverCharts::inGenre($brain, 'nonfiction:psychology'));
        $this->assertTrue(HardcoverCharts::inGenre($brain, 'nonfiction:science'));
        $this->assertTrue(HardcoverCharts::inGenre($brain, 'nonfiction'));
        $this->assertFalse(HardcoverCharts::inGenre($brain, 'fiction'));

        // A fiction tag past the first three does not exclude.
        $this->assertTrue(HardcoverCharts::inGenre(self::tags('History', 'Nonfiction', 'Politics', 'Fiction'), 'nonfiction:history'));
        // Fiction genres are not held to the other rule: fiction tagged History stays historical fiction.
        $this->assertTrue(HardcoverCharts::inGenre(self::tags('Historical Fiction', 'History'), 'fiction:historical-fiction'));
    }

    public function test_missing_or_odd_genre_tags_are_in_no_genre(): void
    {
        foreach ([null, [], '', 'not json', 3, [null, 7]] as $none) {
            $this->assertFalse(HardcoverCharts::inGenre($none, 'fiction'), json_encode($none));
            $this->assertSame([], HardcoverCharts::genreSlugs($none));
        }
        // A JSON string of the list, a tag without a slug (slugged from its name), counts out of order.
        $this->assertTrue(HardcoverCharts::inGenre(json_encode(self::tags('Horror')), 'fiction:horror'));
        $this->assertSame(['science-fiction'], HardcoverCharts::genreSlugs([['tag' => 'Science Fiction', 'count' => 3]]));
        $this->assertSame(['fantasy', 'horror', 'romance'], HardcoverCharts::genreSlugs([
            ['tagSlug' => 'romance', 'count' => 2], ['tagSlug' => 'fantasy', 'count' => 9], ['tagSlug' => 'horror', 'count' => 9],
        ]), 'most given first, ties in Hardcover\'s order');
        // The pool's own form: slugs.
        $this->assertTrue(HardcoverCharts::inGenre(['horror', 'fantasy'], 'fiction:horror'));
        // An unknown genre.
        $this->assertFalse(HardcoverCharts::inGenre(self::tags('Fantasy'), 'fiction:poetry'));
        $this->assertFalse(HardcoverCharts::inGenre(self::tags('Fantasy'), 'poetry'));
    }

    public function test_a_chart_ranks_the_books_of_its_genre_in_order_each_once(): void
    {
        $pool = [
            self::entry('Mind Thriller', self::tags('Thriller', 'Psychology')),
            self::entry('Dragon Trend', self::tags('Fantasy', 'Romance')),
            self::entry('No Tags', null),
            self::entry('Empty Tags', []),
            self::entry('Carl Crawl', self::tags('Fantasy', 'LitRPG', 'Humor', 'Comedy', 'Mystery')),
            self::entry('Brain Book', self::tags('Psychology', 'Nonfiction')),
            self::entry('Dragon Trend', self::tags('Fantasy')),
        ];
        $this->assertSame(['Dragon Trend', 'Carl Crawl'], array_column(HardcoverCharts::rank($pool, 'fiction:fantasy'), 'name'));
        $this->assertSame(['Mind Thriller', 'Dragon Trend', 'Carl Crawl'], array_column(HardcoverCharts::rank($pool, 'fiction'), 'name'), 'the shelf alone');
        $this->assertSame(['Brain Book'], array_column(HardcoverCharts::rank($pool, 'nonfiction'), 'name'));
        $this->assertSame([], HardcoverCharts::rank($pool, 'fiction:mystery'));
        $this->assertSame([], HardcoverCharts::rank($pool, 'poetry'), 'unknown genre');
    }

    public function test_trending_is_filled_from_new_and_popular_without_duplicates(): void
    {
        $item = fn(string $name) => ['name' => $name, 'url' => 'https://hardcover.app/books/' . $name];
        $filled = HardcoverCharts::fill([$item('a'), $item('b')], [$item('c'), $item('a'), $item('d'), $item('c')]);
        $this->assertSame(['a', 'b', 'c', 'd'], array_column($filled, 'name'));
        $this->assertSame(['c'], array_column(HardcoverCharts::fill([], [$item('c')]), 'name'));
        $this->assertSame(['a'], array_column(HardcoverCharts::fill([$item('a')], []), 'name'));
    }

    public function test_a_page_is_a_slice_of_the_ranked_list(): void
    {
        $items = array_map(fn($i) => ['name' => "B{$i}", 'url' => "u{$i}"], range(1, 50));
        $one = HardcoverCharts::slice($items, 1, 24);
        $this->assertSame('B1', $one['items'][0]['name']);
        $this->assertCount(24, $one['items']);
        $this->assertTrue($one['has_more']);
        $three = HardcoverCharts::slice($items, 3, 24);
        $this->assertSame(['B49', 'B50'], array_column($three['items'], 'name'));
        $this->assertFalse($three['has_more'], 'the last slice');
        $this->assertFalse(HardcoverCharts::slice(array_slice($items, 0, 48), 2, 24)['has_more'], 'exactly two pages');
        $this->assertSame(['items' => [], 'has_more' => false], HardcoverCharts::slice($items, 4, 24));
        $this->assertSame(['items' => [], 'has_more' => false], HardcoverCharts::slice($items, 0, 24));
        $this->assertSame(['items' => [], 'has_more' => false], HardcoverCharts::slice($items, PagedDiscover::MAX_PAGE + 1, 1));
        $this->assertFalse(HardcoverCharts::slice($items, PagedDiscover::MAX_PAGE, 1)['has_more'], 'no page past MAX_PAGE');
    }

    public function test_new_and_popular_asks_for_recent_books_of_any_of_the_genre_slugs(): void
    {
        $this->assertSame(['_and' => [
            ['release_year' => ['_gte' => 2025]],
            ['_or' => [
                ['cached_tags' => ['_contains' => ['Genre' => [['tagSlug' => 'mystery']]]]],
                ['cached_tags' => ['_contains' => ['Genre' => [['tagSlug' => 'crime']]]]],
            ]],
        ]], HardcoverCharts::newWhere('fiction:mystery', BookGenres::recentSince(2026)));
        $this->assertCount(count(BookGenres::hardcoverSlugs('nonfiction')), HardcoverCharts::newWhere('nonfiction', 2025)['_and'][1]['_or']);
        $this->assertNull(HardcoverCharts::newWhere('poetry', 2025));
        // With a last year: books announced for later are not asked for.
        $this->assertSame(['_gte' => 2025, '_lte' => 2026], HardcoverCharts::newWhere('fiction:fantasy', 2025, 2026)['_and'][0]['release_year']);
    }

    public function test_non_fiction_leaves_out_what_a_fiction_marker_names_but_not_crime_or_mystery(): void
    {
        // A classic novel tagged Philosophy, and a thriller tagged Psychology under Hardcover's other thriller tag.
        $this->assertFalse(HardcoverCharts::inGenre(['classics', 'philosophy'], 'nonfiction:philosophy'));
        $this->assertFalse(HardcoverCharts::inGenre(['murder', 'psychology', 'thriller-suspense'], 'nonfiction'));
        // A memoir tagged Crime, and true crime, are non-fiction: Crime and Mystery mark nothing.
        $this->assertTrue(HardcoverCharts::inGenre(['memoir', 'biography', 'crime'], 'nonfiction:biography'));
        $this->assertTrue(HardcoverCharts::inGenre(['true-crime-b6c0544a-6d81-4bc0-8c7a-21ba7ca77548', 'crime', 'mystery'], 'nonfiction:true-crime'));
        // Hardcover's other names for a genre count: "Business & Economics", "Biography & Autobiography", "Political Science".
        $this->assertTrue(HardcoverCharts::inGenre(['computers', 'technology-engineering', 'business-economics'], 'nonfiction:business'));
        $this->assertTrue(HardcoverCharts::inGenre(['biography-autobiography', 'unknown', 'technology'], 'nonfiction:biography'));
        $this->assertTrue(HardcoverCharts::inGenre(['political-science', 'china', 'history'], 'nonfiction:politics'));
        // General non-fiction with none of the genres' tags is still on the shelf.
        $this->assertTrue(HardcoverCharts::inGenre(['computers', 'social-science', 'internet'], 'nonfiction'));
        // A marker past the first three does not count ("This Way Up" has Fantasy sixth).
        $this->assertTrue(HardcoverCharts::inGenre(['geography', 'history', 'political-science', 'travel', 'humour', 'fantasy'], 'nonfiction:history'));
        // Classics and dystopias are fiction on the shelf alone.
        $this->assertTrue(HardcoverCharts::inGenre(['classics', 'dystopian'], 'fiction'));
    }

    public function test_new_and_popular_keeps_only_books_already_out(): void
    {
        $rows = [
            ['id' => 1, 'release_date' => '2026-12-04'],
            ['id' => 2, 'release_date' => '2026-12-05'],   // tomorrow
            ['id' => 3, 'release_date' => null],            // no date: kept
            ['id' => 4, 'release_date' => '2025-03-01T00:00:00'],
            ['id' => 5, 'release_date' => 'soon'],          // unreadable: kept
            'not a row',
        ];
        $this->assertSame([1, 3, 4, 5], array_column(HardcoverCharts::released($rows, '2026-12-04'), 'id'));
    }

    public function test_the_charts_order_and_names_follow_hardcover(): void
    {
        $this->assertSame([
            ['id' => 'trending', 'name' => 'Trending now'],
            ['id' => 'new', 'name' => 'New & popular'],
            ['id' => 'popular', 'name' => 'Most read'],
            ['id' => 'top', 'name' => 'Top rated'],
        ], BookGenres::charts(true));
        $this->assertSame([
            ['id' => 'popular', 'name' => 'Most read'],
            ['id' => 'trending', 'name' => 'Reading now'],
            ['id' => 'top', 'name' => 'Top rated'],
            ['id' => 'new', 'name' => 'Recent'],
        ], BookGenres::charts(false));
        $this->assertSame(BookGenres::charts(true), BookGenres::taxonomy(true)['lists']);
        // Same ids either way (the apps' contract), and every one keeps its Open Library search.
        $this->assertEqualsCanonicalizing(array_column(BookGenres::charts(true), 'id'), array_column(BookGenres::charts(false), 'id'));
        foreach (array_keys(BookGenres::HARDCOVER_CHARTS) as $id) {
            $this->assertNotNull(BookGenres::search('fiction', $id));
        }
    }
}
