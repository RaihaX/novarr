<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Services\ChapterSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/v1/search: the website's search in chapter text for the native
 * apps (App\Services\ChapterSearch; the query itself is covered by
 * SearchChapterHitsTest).
 */
class ApiV1SearchTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\UsesAccounts;

    /** InnoDB's FULLTEXT index does not see rows of an uncommitted test transaction (as SearchChapterHitsTest). */
    private function skipWhereFullTextCannotSeeTestRows(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('InnoDB FULLTEXT cannot see rows from an uncommitted test transaction.');
        }
    }

    private function novel(string $name, array $attrs = []): Novel
    {
        $novel = Novel::create(['name' => $name, 'author' => 'Someone', 'status' => 0, 'group_id' => 42, 'no_of_chapters' => 0]);
        $novel->forceFill($attrs)->save();

        return $novel;
    }

    private function chapter(Novel $novel, float $n, string $label, ?string $body, array $attrs = []): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id, 'chapter' => $n, 'book' => 0,
            'label' => $label, 'url' => "https://example.test/{$novel->id}/c-{$n}",
        ]);
        $chapter->forceFill(array_merge(['status' => 1, 'download_date' => now()->subDay()], $this->takeReadState($chapter, $attrs)));
        if ($body !== null) {
            $chapter->description = $body;
        }
        $chapter->save();

        return $chapter;
    }

    private function search(array $query)
    {
        return $this->getJson('/api/v1/search?' . http_build_query($query));
    }

    private static function ids(array $json): array
    {
        return array_map(fn($r) => $r['chapter']['id'], $json['results']);
    }

    /** The matched pieces of an excerpt, cut by UTF-16 code units as the apps do. */
    private static function cut(array $result): array
    {
        $utf16 = mb_convert_encoding($result['excerpt'], 'UTF-16LE', 'UTF-8');

        return array_map(
            fn($m) => mb_convert_encoding(substr($utf16, $m['start'] * 2, $m['length'] * 2), 'UTF-8', 'UTF-16LE'),
            $result['matches']
        );
    }

    public function test_search_returns_chapters_with_their_novel_and_a_plain_text_excerpt(): void
    {
        $this->skipWhereFullTextCannotSeeTestRows();

        $novel = $this->novel('The Lantern Road');
        $text = $this->chapter($novel, 1, 'Chapter 1', '<p>The <b>dragon</b> slept &amp; the Dragon dreamed.</p>');
        $label = $this->chapter($novel, 2.5, 'Dragon Gate', '<p>Nothing here.</p>');
        $this->chapter($novel, 3, 'Chapter 3', '<p>Quiet.</p>');

        $json = $this->search(['q' => ' dragon '])->assertOk()->json();

        $this->assertSame(['query', 'page', 'has_more', 'results'], array_keys($json));
        $this->assertSame('dragon', $json['query']);
        $this->assertSame(1, $json['page']);
        $this->assertFalse($json['has_more']);
        // Title hits first, then text hits, as on the website.
        $this->assertSame([$label->id, $text->id], self::ids($json));

        [$byLabel, $byText] = $json['results'];
        $this->assertSame(['chapter', 'novel', 'excerpt', 'matches'], array_keys($byText));
        // The chapter list's summary, plus the novel's id.
        $listed = $this->getJson("/api/v1/novels/{$novel->id}/chapters")->json('chapters');
        $this->assertSame(['novel_id' => $novel->id] + $listed[0], $byText['chapter']);
        $this->assertSame(['novel_id' => $novel->id] + $listed[1], $byLabel['chapter']);
        $this->assertSame([
            'id' => $novel->id,
            'name' => 'The Lantern Road',
            'author' => 'Someone',
            'medium' => 'novel',
            'cover_url' => $this->getJson("/api/v1/novels/{$novel->id}")->json('novel.cover_url'),
        ], $byText['novel']);

        $this->assertSame('The dragon slept & the Dragon dreamed. …', $byText['excerpt']);
        $this->assertSame([['start' => 4, 'length' => 6], ['start' => 23, 'length' => 6]], $byText['matches']);
        // Only the title matched: the start of the text, nothing to highlight.
        $this->assertSame('Nothing here.', $byLabel['excerpt']);
        $this->assertSame([], $byLabel['matches']);
    }

    public function test_search_finds_the_same_chapters_and_excerpts_as_the_website(): void
    {
        $this->skipWhereFullTextCannotSeeTestRows();

        $filler = str_repeat('<p>Filler words go here.</p>', 30);
        foreach (['First', 'Second'] as $name) {
            $novel = $this->novel($name);
            $this->chapter($novel, 1, 'Chapter 1', $filler . '<p>A comet fell.</p>' . $filler);
            $this->chapter($novel, 2, 'Comet', '<p>Dust.</p>');
        }

        $web = $this->get(route('search.index', ['q' => 'comet']))->assertOk()->viewData('results');
        $api = $this->search(['q' => 'comet'])->assertOk()->json('results');

        $this->assertCount(4, $api);
        $this->assertSame(
            $web->map(fn($r) => [$r['chapter']->id, $r['novel']->id, $r['snippet']])->all(),
            array_map(fn($r) => [$r['chapter']['id'], $r['novel']['id'], $r['excerpt']], $api)
        );
        $this->assertSame(['comet'], self::cut($api[2]));
    }

    public function test_search_inside_one_series(): void
    {
        $other = $this->novel('Other');
        $this->chapter($other, 1, 'Lantern', '<p>lantern</p>');
        $mine = $this->novel('Mine');
        $hit = $this->chapter($mine, 1, 'Chapter 1', '<p>a lantern lit</p>');

        $this->assertSame([$hit->id], self::ids($this->search(['q' => 'lantern', 'novel_id' => $mine->id])->assertOk()->json()));
        // A series that is not there has no hits, as on the website.
        $this->search(['q' => 'lantern', 'novel_id' => $other->id + 1000])->assertOk()->assertJsonPath('results', []);
    }

    public function test_search_is_paged(): void
    {
        $novel = $this->novel('Paged');
        $all = [];
        for ($i = 1; $i <= ChapterSearch::PER_PAGE + 3; $i++) {
            $all[] = $this->chapter($novel, $i, "Chapter {$i}", '<p>meteor shower</p>')->id;
        }
        $query = ['q' => 'meteor', 'novel_id' => $novel->id];

        $first = $this->search($query)->assertOk()->assertJsonPath('page', 1)->assertJsonPath('has_more', true)->json();
        $second = $this->search($query + ['page' => 2])->assertOk()->assertJsonPath('page', 2)->assertJsonPath('has_more', false)->json();
        $this->assertSame(array_slice($all, 0, ChapterSearch::PER_PAGE), self::ids($first));
        $this->assertSame(array_slice($all, ChapterSearch::PER_PAGE), self::ids($second));

        $this->search($query + ['page' => 3])->assertOk()->assertJsonPath('has_more', false)->assertJsonPath('results', []);
        $this->search($query + ['page' => 0])->assertStatus(422)->assertJsonValidationErrors('page');
        $this->search($query + ['page' => PHP_INT_MAX])->assertStatus(422)->assertJsonValidationErrors('page');
    }

    public function test_search_carries_the_callers_own_read_state(): void
    {
        $novel = $this->novel('Read States');
        $read = $this->chapter($novel, 1, 'Chapter 1', '<p>a lantern lit</p>', ['read_at' => now(), 'progress' => 40]);
        $unread = $this->chapter($novel, 2, 'Chapter 2', '<p>a lantern out</p>');
        $query = ['q' => 'lantern', 'novel_id' => $novel->id];
        $states = fn(array $json) => array_map(fn($r) => [$r['chapter']['id'], $r['chapter']['read'], $r['chapter']['read_progress']], $json['results']);

        $this->enableSignIn();
        $this->asToken($this->tokenFor($this->owner()));
        $this->assertSame([[$read->id, true, 40], [$unread->id, false, null]], $states($this->search($query)->assertOk()->json()));

        // Another reader has read nothing.
        $this->asToken($this->tokenFor($this->makeReader()));
        $this->assertSame([[$read->id, false, null], [$unread->id, false, null]], $states($this->search($query)->assertOk()->json()));
    }

    public function test_search_leaves_out_what_the_website_hides(): void
    {
        $this->skipWhereFullTextCannotSeeTestRows();

        $novel = $this->novel('Filters');
        $ok = $this->chapter($novel, 1, 'Comet one', '<p>comet</p>');
        $this->chapter($novel, 2, 'Comet queued', null, ['status' => 0]);
        $this->chapter($novel, 3, 'Comet hidden', '<p>comet</p>', ['blacklist' => 1]);
        $this->chapter($novel, 4, 'Comet gone', '<p>comet</p>')->delete();
        $gone = $this->novel('Deleted Series');
        $this->chapter($gone, 1, 'Comet', '<p>comet</p>');
        $gone->delete();

        $this->assertSame([$ok->id], self::ids($this->search(['q' => 'comet'])->assertOk()->json()));
        $this->assertSame([$ok->id], self::ids($this->search(['q' => 'comet', 'novel_id' => $novel->id])->assertOk()->json()));
    }

    public function test_match_offsets_are_utf16_code_units(): void
    {
        $novel = $this->novel('Épée 🗡️');
        $this->chapter($novel, 1, '第一章 🐉 Épée', '<p>🐉🐉 Lin Fēng drew his épée; the 剑 sang, épée 🗡 raised.</p>');

        $result = $this->search(['q' => 'épée', 'novel_id' => $novel->id])->assertOk()->json('results.0');

        $this->assertSame('第一章 🐉 Épée', $result['chapter']['label']);
        $this->assertSame('🐉🐉 Lin Fēng drew his épée; the 剑 sang, épée 🗡 raised. …', $result['excerpt']);
        // Each dragon is two code units: 2 × 2 + " Lin Fēng drew his " (19).
        $this->assertSame([['start' => 23, 'length' => 4], ['start' => 41, 'length' => 4]], $result['matches']);
        $this->assertSame(['épée', 'épée'], self::cut($result));

        $result = $this->search(['q' => '剑 sang', 'novel_id' => $novel->id])->assertOk()->json('results.0');
        $this->assertSame(['剑 sang'], self::cut($result));
        // A match that is itself emoji.
        $this->assertSame([['start' => 0, 'length' => 4]], ChapterSearch::matches('🐉🐉', '🐉🐉'));
    }

    public function test_matches_fall_back_from_the_phrase_to_its_words(): void
    {
        $cut = fn(string $excerpt, string $q) => self::cut(['excerpt' => $excerpt, 'matches' => ChapterSearch::matches($excerpt, $q)]);

        $this->assertSame(['blue rivers'], $cut('Blue sky, blue rivers, rivers.', 'blue rivers'));
        // FULLTEXT also finds chapters with only some of the words.
        $this->assertSame(['Rivers', 'blue'], $cut('Rivers under a blue sky.', 'blue rivers'));
        // Whole words before parts of words.
        $this->assertSame(['a', 'dragon'], $cut('As a grand dragon', 'a tame dragon'));
        $this->assertSame(['dragon'], $cut('Two dragons', 'dragon rider'));
        // Pattern characters are literal.
        $this->assertSame(['(a/b)*'], $cut('What (a/b)* is', '(a/b)*'));
        $this->assertSame([], $cut('Nothing', 'dragon'));
        $this->assertSame([], $cut('', 'dragon'));
    }

    public function test_a_chapter_of_pages_is_found_by_its_title_without_an_excerpt(): void
    {
        $manga = $this->novel('Pages', ['medium' => Novel::MEDIUM_MANGA]);
        $this->chapter($manga, 1, 'The Duel', null, ['page_count' => 12]);

        $this->search(['q' => 'duel', 'novel_id' => $manga->id])->assertOk()
            ->assertJsonPath('results.0.novel.medium', 'manga')
            ->assertJsonPath('results.0.chapter.page_count', 12)
            ->assertJsonPath('results.0.excerpt', '')
            ->assertJsonPath('results.0.matches', []);
    }

    public function test_a_bad_query_is_refused(): void
    {
        foreach ([[], ['q' => ''], ['q' => 'x'], ['q' => ' x '], ['q' => str_repeat('é', 201)], ['q' => ['ab']], ['q' => "\xFF\xFE\xFF"]] as $query) {
            $this->search($query)->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['q']]);
        }
        $this->search(['q' => 'dragon', 'novel_id' => 'x'])->assertStatus(422)->assertJsonValidationErrors('novel_id');
        $this->search(['q' => str_repeat('é', 200)])->assertOk()->assertJsonPath('results', []);
        $this->search(['q' => 'é剑'])->assertOk();
    }

    public function test_search_needs_a_signed_in_account_when_sign_in_is_on(): void
    {
        $this->enableSignIn();

        $this->asNobody()->search(['q' => 'dragon'])->assertStatus(401);
        $this->asToken($this->tokenFor($this->makeReader()))->search(['q' => 'dragon'])->assertOk();
    }

    public function test_a_readers_searches_are_throttled_but_not_the_owners(): void
    {
        $owner = $this->enableSignIn();
        $this->asToken($this->tokenFor($this->makeReader()));
        for ($i = 0; $i < 30; $i++) {
            $this->search(['q' => 'dragon'])->assertOk();
        }
        $this->search(['q' => 'dragon'])->assertStatus(429)->assertJsonPath('code', 'throttled');

        $this->asToken($this->tokenFor($owner));
        for ($i = 0; $i < 31; $i++) {
            $this->search(['q' => 'dragon'])->assertOk();
        }
    }

    public function test_meta_says_search_is_offered(): void
    {
        $this->getJson('/api/v1/meta')->assertOk()->assertJsonPath('search', true);
    }
}
