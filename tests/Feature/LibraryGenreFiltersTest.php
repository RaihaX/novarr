<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Novel;
use App\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The filters worked out from the series themselves: the web Library's
 * Genre, Fiction or non-fiction, Series status, Series and Publisher, and
 * the API fields the apps' filters read (`genres`, `fiction`, `publisher`).
 */
class LibraryGenreFiltersTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
    }

    private function series(string $name, string $medium, array $tags = [], array $attrs = []): Novel
    {
        $novel = new Novel();
        $novel->forceFill($attrs + ['name' => $name, 'author' => 'Some Author', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 1, 'medium' => $medium])->save();
        $novel->tags()->attach(array_map(fn(string $t) => Tag::firstOrCreate(['name' => $t])->id, $tags));

        return $novel;
    }

    private function html(array $query): string
    {
        return $this->get(route('novels.index', $query))->assertOk()->getContent();
    }

    /** The titles the Library lists, sorted (the table: one row each, a series of books not searched is one row). */
    private function listed(array $query): array
    {
        $response = $this->get(route('novels.index', $query + ['view' => 'table', 'sort' => 'name']))->assertOk();
        $names = [];
        foreach ($response->viewData('novels') as $item) {
            $names[] = $item instanceof Novel ? $item->name : $item->name . ' (' . count($item->ids) . ')';
        }
        sort($names);

        return $names;
    }

    /** @return list<array{0: string, 1: string, 2: array}> the removable chips: key, label, the link's query */
    private static function chips(string $html): array
    {
        preg_match_all('#<a href="([^"]+)" class="lib-active-chip[^"]*" data-active-filter="(\w+)" aria-label="Remove filter: ([^"]+)"#', $html, $m, PREG_SET_ORDER);

        return array_map(fn(array $c) => [$c[2], html_entity_decode($c[3], ENT_QUOTES), self::query($c[1])], $m);
    }

    private static function query(string $href): array
    {
        parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);

        return $query;
    }

    private static function sheet(string $html): string
    {
        return preg_match('#<div class="nv-sheet lib-filter-sheet".*?</form>#s', $html, $m) ? $m[0] : '';
    }

    // --- The web Library ------------------------------------------------------

    public function test_a_series_must_have_every_chosen_genre(): void
    {
        $this->series('Both', 'novel', ['Sci-Fi', 'Romance']);
        $this->series('Space Only', 'novel', ['Science Fiction']);
        $this->series('Love Only', 'novel', ['Romance']);
        $this->series('Untagged', 'novel');
        $this->series('Other Library', 'manga', ['Horror']);

        $this->assertSame(['Both', 'Space Only'], $this->listed(['medium' => 'novel', 'genre' => ['Science fiction']]));
        $this->assertSame(['Both'], $this->listed(['medium' => 'novel', 'genre' => ['Science fiction', 'Romance']]));

        // Only this library's genres are offered, with their counts.
        $sheet = self::sheet($this->html(['medium' => 'novel']));
        preg_match_all('#name="genre\[\]" value="([^"]+)"\s*>\s*<span>([^<]+)</span>#', $sheet, $m);
        $this->assertSame(['Science fiction (2)', 'Romance (2)'], $m[2]);

        // An unknown genre, or one nothing here has, is ignored.
        foreach ([['Nope'], ['Horror'], 'Nope'] as $genre) {
            $this->assertCount(4, $this->listed(['medium' => 'novel', 'genre' => $genre]));
            $this->assertStringContainsString('data-filter-count="0"', $this->html(['medium' => 'novel', 'genre' => $genre]));
        }
    }

    public function test_every_choice_has_a_chip_counts_and_survives_the_other_links(): void
    {
        $this->series('Both', 'novel', ['Sci-Fi', 'Romance'], ['status' => 1]);
        $html = $this->html(['medium' => 'novel', 'genre' => ['Romance', 'Science fiction'], 'status' => '1', 'filter' => 'unstarted', 'search' => 'Bo', 'view' => 'grid']);

        $this->assertStringContainsString('data-filter-count="4"', $html);
        $chips = self::chips($html);
        $this->assertSame([['filter', 'Not started'], ['genre', 'Genre: Science fiction'], ['genre', 'Genre: Romance'], ['status', 'Completed']], array_map(fn($c) => [$c[0], $c[1]], $chips));
        // A genre's chip drops that genre only.
        $this->assertSame(['Romance'], array_values($chips[1][2]['genre']));
        $this->assertSame('1', $chips[1][2]['status']);
        $this->assertSame('Bo', $chips[1][2]['search']);
        $this->assertArrayNotHasKey('status', $chips[3][2]);
        $this->assertCount(2, $chips[3][2]['genre']);

        // The search form carries them.
        preg_match('#role="search">.*?</form>#s', $html, $form);
        $this->assertSame(2, substr_count($form[0], '<input type="hidden" name="genre[]"'));
        $this->assertStringContainsString('<input type="hidden" name="status" value="1">', $form[0]);

        // The sheet has them chosen, and no second (hidden) status.
        $sheet = self::sheet($html);
        $this->assertMatchesRegularExpression('#name="genre\[\]" value="Romance"\s+checked#', $sheet);
        $this->assertMatchesRegularExpression('#name="status" value="1" id="libFilter-status-1"\s+checked#', $sheet);
        $this->assertStringNotContainsString('type="hidden" name="status"', $sheet);

        // Status chips and the view toggle keep them; Clear all drops them, not the search.
        preg_match('#<a href="([^"]+)" class="lib-chip [^"]*" data-chip="finished"#', $html, $m);
        $this->assertCount(2, self::query($m[1])['genre']);
        preg_match('#<a href="([^"]+)" data-view-choice="table"#', $html, $m);
        $this->assertSame('1', self::query($m[1])['status']);
        preg_match('#<a href="([^"]+)" class="btn btn-ghost" data-filter-clear#', $sheet, $m);
        $this->assertEqualsCanonicalizing(['medium', 'search', 'view'], array_keys(self::query($m[1])));
    }

    public function test_the_filters_survive_pagination_and_switch_the_shelves_off(): void
    {
        foreach (range(1, 43) as $i) {
            $this->series("Story {$i}", 'novel', ['Fantasy']);
        }
        $html = $this->html(['medium' => 'novel', 'view' => 'grid', 'sort' => 'read', 'genre' => ['Fantasy'], 'status' => '0']);
        preg_match('#href="([^"]*[?&;]page=2[^"]*)"#', $html, $m);
        $this->assertSame(['Fantasy'], array_values(self::query($m[1])['genre']));
        $this->assertSame('0', self::query($m[1])['status']);

        $this->assertStringContainsString('id="shelf-unstarted"', $this->html(['medium' => 'novel', 'view' => 'grid', 'sort' => 'read']));
        foreach ([['genre' => ['Fantasy']], ['status' => '0']] as $filter) {
            $this->assertStringNotContainsString('id="shelf-', $this->html($filter + ['medium' => 'novel', 'view' => 'grid', 'sort' => 'read']));
        }
    }

    public function test_series_status_is_for_novels_manga_and_comics_not_books(): void
    {
        foreach (['novel', 'manga', 'comic', 'book'] as $medium) {
            $this->series("Done {$medium}", $medium, [], ['status' => 1]);
            $this->series("Going {$medium}", $medium);
        }
        foreach (['novel', 'manga', 'comic'] as $medium) {
            $this->assertSame(["Done {$medium}"], $this->listed(['medium' => $medium, 'status' => '1']));
            $this->assertSame(["Going {$medium}"], $this->listed(['medium' => $medium, 'status' => '0']));
            $this->assertSame([['status', 'Ongoing']], array_map(fn($c) => [$c[0], $c[1]], self::chips($this->html(['medium' => $medium, 'status' => '0']))));
        }
        $this->assertCount(2, $this->listed(['medium' => 'book', 'status' => '1']));
        $this->assertStringNotContainsString('Series status', $this->html(['medium' => 'book', 'status' => '1']));
    }

    public function test_fiction_or_non_fiction_is_for_books_and_unknown_matches_neither(): void
    {
        $this->series('Dragons', 'book', ['Fantasy']);
        $this->series('Rome', 'book', ['History']);
        $this->series('Mystery Meat', 'book', ['Staff Picks']);
        $this->series('Corrected', 'book', ['Fantasy'], ['fiction_override' => false]);
        $this->series('Told', 'book', [], ['fiction_override' => true]);

        $this->assertSame(['Dragons', 'Told'], $this->listed(['medium' => 'book', 'fiction' => 'fiction']));
        $this->assertSame(['Corrected', 'Rome'], $this->listed(['medium' => 'book', 'fiction' => 'nonfiction']));
        $this->assertCount(5, $this->listed(['medium' => 'book', 'fiction' => 'maybe']));
        $this->assertSame(['Rome'], $this->listed(['medium' => 'book', 'fiction' => 'nonfiction', 'genre' => ['History']]));
        $this->assertSame('Non-fiction', self::chips($this->html(['medium' => 'book', 'fiction' => 'nonfiction']))[0][1]);

        $this->series('Web Dragons', 'novel', ['Fantasy']);
        $this->assertSame(['Web Dragons'], $this->listed(['medium' => 'novel', 'fiction' => 'nonfiction']));
        $this->assertStringNotContainsString('Fiction or non-fiction', $this->html(['medium' => 'novel']));
    }

    public function test_a_filter_nothing_can_answer_is_not_offered_and_ignored(): void
    {
        $this->series('Plain', 'book', ['Staff Picks']);
        $this->series('Plain Comic', 'comic');
        $query = ['medium' => 'book', 'fiction' => 'fiction', 'genre' => ['Fantasy'], 'in_series' => 'yes'];
        $this->assertSame(['Plain'], $this->listed($query));
        $html = $this->html($query);
        $this->assertStringContainsString('data-filter-count="0"', $html);
        foreach (['name="genre[]"', 'name="fiction"', 'name="in_series"'] as $field) {
            $this->assertStringNotContainsString($field, $html);
        }
        $this->assertSame(['Plain Comic'], $this->listed(['medium' => 'comic', 'publisher' => 'Image']));
        $this->assertStringNotContainsString('name="publisher"', $this->html(['medium' => 'comic']));
    }

    public function test_in_a_series_or_standalone_beside_one_named_series(): void
    {
        $this->series('First Law One', 'book', ['Fantasy'], ['series' => 'First Law', 'series_index' => 1]);
        $this->series('First Law Two', 'book', [], ['series' => 'First Law', 'series_index' => 2]);
        $this->series('Alone', 'book');
        $this->series('Cleared', 'book', [], ['series' => '']);

        $this->assertSame(['Alone', 'Cleared'], $this->listed(['medium' => 'book', 'in_series' => 'no']));
        $this->assertSame(['First Law One', 'First Law Two'], $this->listed(['medium' => 'book', 'in_series' => 'yes', 'search' => 'First']));
        // The named series' own view is another parameter: both apply.
        $this->assertSame(['First Law One', 'First Law Two'], $this->listed(['medium' => 'book', 'series' => 'First Law', 'in_series' => 'yes']));
        $this->assertSame([], $this->listed(['medium' => 'book', 'series' => 'First Law', 'in_series' => 'no']));
        $this->assertSame(['First Law One'], $this->listed(['medium' => 'book', 'series' => 'First Law', 'genre' => ['Fantasy']]));
        $this->assertSame('Standalone', self::chips($this->html(['medium' => 'book', 'in_series' => 'no']))[0][1]);

        // Not a question for comics (their collections are another thing).
        $this->series('Saga', 'comic', [], ['series' => 'Shelf']);
        $this->assertSame(['Saga'], $this->listed(['medium' => 'comic', 'in_series' => 'no']));
    }

    public function test_publisher_is_for_comics_and_compared_without_case(): void
    {
        $this->series('Saga', 'comic', ['Superhero'], ['publisher' => 'Image']);
        $this->series('Invincible', 'comic', [], ['publisher' => 'IMAGE ']);
        $this->series('Batman', 'comic', ['Superhero'], ['publisher' => 'DC Comics']);
        $this->series('Unknown', 'comic', [], ['publisher' => ' ']);

        $this->assertSame(['Invincible', 'Saga'], $this->listed(['medium' => 'comic', 'publisher' => 'image']));
        $this->assertSame(['Saga'], $this->listed(['medium' => 'comic', 'publisher' => 'Image', 'genre' => ['Superheroes']]));
        $this->assertCount(4, $this->listed(['medium' => 'comic', 'publisher' => 'Marvel']));

        $html = $this->html(['medium' => 'comic', 'publisher' => 'image']);
        $this->assertSame([['publisher', 'Publisher: Image']], array_map(fn($c) => [$c[0], $c[1]], self::chips($html)));
        preg_match('#<select name="publisher".*?</select>#s', self::sheet($html), $select);
        preg_match_all('#<option value="([^"]*)"#', $select[0], $m);
        $this->assertSame(['', 'DC Comics', 'Image'], $m[1]);
        $this->assertMatchesRegularExpression('#value="Image"\s+selected#', $select[0]);

        $this->series('A Book', 'book', [], ['publisher' => 'Tor']);
        $this->assertSame(['A Book'], $this->listed(['medium' => 'book', 'publisher' => 'Image']));
    }

    public function test_a_reader_has_the_same_filters(): void
    {
        $this->series('Dragons', 'book', ['Fantasy'], ['series' => 'Saga']);
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader());
        $html = $this->html(['medium' => 'book', 'genre' => ['Fantasy']]);
        foreach (['name="genre[]"', 'name="fiction"', 'name="in_series"', 'data-filter-count="1"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    // --- The API --------------------------------------------------------------

    public function test_the_novel_summaries_carry_genres_fiction_and_publisher(): void
    {
        $ids = [
            'novel' => $this->series('Web', 'novel', ['Xianxia', 'History', 'Fiction'], ['publisher' => 'Nobody', 'fiction_override' => true])->id,
            'fiction' => $this->series('Dragons', 'book', ['Romance', 'Fantasy'], ['publisher' => 'Tor'])->id,
            'nonfiction' => $this->series('Rome', 'book', ['History'])->id,
            'unknown' => $this->series('Plain', 'book')->id,
            'override' => $this->series('Corrected', 'book', ['Fantasy', 'History'], ['fiction_override' => false])->id,
            'comic' => $this->series('Saga', 'comic', ['Superhero'], ['publisher' => 'Image'])->id,
            'blank' => $this->series('Zine', 'comic', [], ['publisher' => ' '])->id,
        ];
        $list = collect($this->getJson('/api/v1/novels?medium=all')->assertOk()->json('novels'))->keyBy('id');
        $expected = [
            'novel' => [['Cultivation & martial arts'], null, null],
            'fiction' => [['Fantasy', 'Romance'], true, null],
            'nonfiction' => [['History'], false, null],
            'unknown' => [[], null, null],
            'override' => [['History'], false, null],
            'comic' => [['Superheroes'], null, 'Image'],
            'blank' => [[], null, null],
        ];
        foreach ($expected as $key => $values) {
            $pick = fn(array $n) => [$n['genres'], $n['fiction'], $n['publisher']];
            $this->assertSame($values, $pick($list[$ids[$key]]), $key);
            $this->assertSame($values, $pick($this->getJson("/api/v1/novels/{$ids[$key]}")->assertOk()->json('novel')), "{$key}, its details");
        }
        $this->getJson('/api/v1/meta')->assertJsonPath('library_filters', true);
    }

    public function test_an_audiobook_has_its_books_genres(): void
    {
        $make = fn(string $title, ?int $novelId) => Audiobook::create([
            'title' => $title, 'novel_id' => $novelId, 'fingerprint' => sha1($title), 'status' => $novelId ? Audiobook::STATUS_READY : Audiobook::STATUS_UNMATCHED,
            'dir' => 'x', 'duration_ms' => 1000, 'size_bytes' => 1, 'added_at' => now(),
        ]);
        $deleted = $this->series('Gone', 'book', ['Fantasy']);
        $audiobooks = [
            'fiction' => [$make('A', $this->series('Dragons', 'book', ['Fantasy'])->id), ['Fantasy'], true],
            'override' => [$make('B', $this->series('Corrected', 'book', ['Fantasy', 'History'], ['fiction_override' => false])->id), ['History'], false],
            'untagged' => [$make('C', $this->series('Plain', 'book')->id), [], null],
            'no book' => [$make('D', null), [], null],
            'deleted book' => [$make('E', $deleted->id), [], null],
        ];
        $deleted->delete();

        $queries = function (): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $list = collect($this->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
            DB::disableQueryLog();

            return [$list, count(DB::getQueryLog())];
        };
        $queries();
        [$list, $few] = $queries();
        foreach ($audiobooks as $key => [$audiobook, $genres, $fiction]) {
            $this->assertSame([$genres, $fiction], [$list[$audiobook->id]['genres'], $list[$audiobook->id]['fiction']], $key);
            $detail = $this->getJson("/api/v1/audiobooks/{$audiobook->id}")->assertOk()->json('audiobook');
            $this->assertSame([$genres, $fiction], [$detail['genres'], $detail['fiction']], "{$key}, its details");
        }

        foreach (range(1, 20) as $i) {
            $make("More {$i}", $this->series("Book {$i}", 'book', ['Fantasy', "Tag {$i}"])->id);
        }
        $queries();
        $this->assertSame($few, $queries()[1], 'the tags load in one statement, whatever the number of audiobooks');
    }
}
