<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookShelf;
use App\Novel;
use App\Support\CurrentReader;
use App\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Audiobooks page's Filters sheet: genre and fiction or non-fiction (its
 * book's), narrator and length, with the chips, the search and each other.
 */
class AudiobookFiltersTest extends TestCase
{
    use RefreshDatabase;

    private const HOUR = 3_600_000;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
    }

    private function audiobook(string $title, ?array $bookTags, array $attrs = [], array $bookAttrs = []): Audiobook
    {
        $book = null;
        if ($bookTags !== null) {
            $book = new Novel();
            $book->forceFill($bookAttrs + ['name' => $title, 'status' => 1, 'group_id' => 1, 'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($title)])->save();
            $book->tags()->attach(array_map(fn(string $t) => Tag::firstOrCreate(['name' => $t])->id, $bookTags));
        }

        return Audiobook::create($attrs + [
            'title' => $title, 'novel_id' => $book?->id, 'author' => 'Some Author', 'fingerprint' => sha1($title),
            'status' => $book ? Audiobook::STATUS_READY : Audiobook::STATUS_UNMATCHED, 'dir' => 'x', 'duration_ms' => self::HOUR,
            'size_bytes' => 1, 'added_at' => now(),
        ]);
    }

    /** The shelf's titles in title order. */
    private function listed(array $options): array
    {
        $listed = app(AudiobookShelf::class)->list(CurrentReader::ownerId(), $options, true);

        return array_values(array_map(fn(array $item) => $item['title'], $listed['shelf']));
    }

    private function html(array $query): string
    {
        return $this->get(route('audiobooks.index', $query))->assertOk()->getContent();
    }

    public function test_genre_and_fiction_are_its_books(): void
    {
        $this->audiobook('Both', ['Sci-Fi', 'Romance']);
        $this->audiobook('Love', ['Romance']);
        $this->audiobook('Rome', ['History']);
        $this->audiobook('Corrected', ['Fantasy'], [], ['fiction_override' => false]);
        $this->audiobook('Untagged', []);
        $this->audiobook('No Book', null);

        $this->assertSame(['Both', 'Love'], $this->listed(['genre' => ['Romance']]));
        $this->assertSame(['Both'], $this->listed(['genre' => ['Romance', 'Science fiction']]));
        $this->assertSame(['Both', 'Love'], $this->listed(['fiction' => 'fiction']));
        $this->assertSame(['Corrected', 'Rome'], $this->listed(['fiction' => 'nonfiction']));
        // Not offered here, or nonsense: ignored.
        foreach ([['genre' => ['Horror']], ['genre' => 'x'], ['fiction' => 'maybe'], ['length' => 'x'], ['narrator' => 'Nobody']] as $options) {
            $this->assertCount(6, $this->listed($options), json_encode($options));
        }
    }

    public function test_a_narrator_is_any_of_the_names_without_case(): void
    {
        $this->assertSame(['Kate Reading', 'Michael Kramer', 'A & B'], AudiobookShelf::narrators(' Kate Reading, Michael Kramer;; A & B ,'));
        $this->assertSame([], AudiobookShelf::narrators(null));

        $this->audiobook('Duo', null, ['narrator' => 'Michael Kramer, Kate Reading']);
        $this->audiobook('Solo', null, ['narrator' => 'KATE READING']);
        $this->audiobook('Pair', null, ['narrator' => 'Kate Reading & Friends; 1984']);
        $this->audiobook('Silent', null, ['narrator' => null]);

        $this->assertSame(['Duo', 'Solo'], $this->listed(['narrator' => 'kate reading']));
        $this->assertSame(['Pair'], $this->listed(['narrator' => '1984']));
        $offers = app(AudiobookShelf::class)->list(CurrentReader::ownerId(), [], true)['offers'];
        $this->assertSame([1984 => 1, 'Kate Reading' => 2, 'Kate Reading & Friends' => 1, 'Michael Kramer' => 1], $offers['narrators']);
        // Nothing has a book: neither genre nor fiction is offered.
        $this->assertSame([[], false], [$offers['genres'], $offers['fiction']]);
    }

    public function test_the_length_buckets_meet_without_overlapping(): void
    {
        $cases = [[0, null], [1, 'under5'], [5 * self::HOUR - 1, 'under5'], [5 * self::HOUR, '5to10'], [10 * self::HOUR - 1, '5to10'],
            [10 * self::HOUR, '10to20'], [20 * self::HOUR - 1, '10to20'], [20 * self::HOUR, 'over20'], [99 * self::HOUR, 'over20']];
        foreach ($cases as [$ms, $bucket]) {
            $this->assertSame($bucket, AudiobookShelf::lengthOf($ms), (string) $ms);
        }
        $this->audiobook('Short', null);
        $this->audiobook('Long', null, ['duration_ms' => 30 * self::HOUR]);
        $this->audiobook('Unknown', null, ['duration_ms' => 0]);
        $this->assertSame(['Short'], $this->listed(['length' => 'under5']));
        $this->assertSame(['Long'], $this->listed(['length' => 'over20']));
        $this->assertSame([], $this->listed(['length' => '5to10']));
    }

    public function test_filters_combine_with_a_chip_and_the_search_and_stay_in_every_link(): void
    {
        $match = $this->audiobook('Dragon One', ['Fantasy'], ['narrator' => 'Kate Reading']);
        $this->audiobook('Dragon Two', ['Fantasy'], ['narrator' => 'Kate Reading']);
        $this->audiobook('Dragon Three', ['History'], ['narrator' => 'Kate Reading']);
        $other = $this->audiobook('Castle', ['Fantasy'], ['narrator' => 'Kate Reading']);
        foreach ([$match, $other] as $a) {
            DB::table('audiobook_progress')->insert(['user_id' => CurrentReader::ownerId(), 'audiobook_id' => $a->id, 'position_ms' => 1000, 'speed' => 1, 'updated_at' => now()]);
        }
        $query = ['q' => 'dragon', 'filter' => 'listening', 'genre' => ['Fantasy'], 'fiction' => 'fiction', 'narrator' => 'Kate Reading', 'length' => 'under5'];
        $response = $this->get(route('audiobooks.index', $query))->assertOk();
        $this->assertSame([$match->id], $response->viewData('audiobooks')->map(fn($a) => $a->id)->all());
        // The chips count what the search and the filters leave.
        $this->assertSame(['all' => 2, 'listening' => 1, 'unstarted' => 1], array_intersect_key($response->viewData('counts'), ['all' => 1, 'listening' => 1, 'unstarted' => 1]));

        $html = $response->getContent();
        $this->assertMatchesRegularExpression('#<span class="mono-num">1</span> of <span class="mono-num">4</span> audiobooks#', $html);
        $this->assertStringContainsString('data-filter-count="4"', $html);
        preg_match_all('#<a href="([^"]+)" class="lib-active-chip[^"]*" data-active-filter="(\w+)" aria-label="Remove filter: ([^"]+)"#', $html, $m);
        $this->assertSame(['genre', 'fiction', 'narrator', 'length'], $m[2]);
        $this->assertSame(['Genre: Fantasy', 'Fiction', 'Narrator: Kate Reading', 'Under 5 hours'], $m[3]);

        $parse = function (string $href): array {
            parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $q);

            return $q;
        };
        $this->assertArrayNotHasKey('genre', $parse($m[1][0]));
        $this->assertSame('Kate Reading', $parse($m[1][0])['narrator']);
        foreach (['#<a href="([^"]+)" class="lib-chip [^"]*" data-chip="finished"#', '#<a href="([^"]+)" data-view-choice="table"#'] as $link) {
            preg_match($link, $html, $l);
            $this->assertSame(['Fantasy', 'fiction', 'Kate Reading', 'under5'], [$parse($l[1])['genre'][0], $parse($l[1])['fiction'], $parse($l[1])['narrator'], $parse($l[1])['length']]);
        }
        preg_match('#role="search">.*?</form>#s', $html, $form);
        foreach (['name="genre[]" value="Fantasy"', 'name="fiction" value="fiction"', 'name="narrator" value="Kate Reading"', 'name="length" value="under5"'] as $field) {
            $this->assertStringContainsString('<input type="hidden" ' . $field . '>', $form[0]);
        }
        // Clear all drops the sheet's filters; the chip and the search stay.
        preg_match('#<a href="([^"]+)" class="btn btn-ghost" data-filter-clear#', $html, $clear);
        $this->assertEqualsCanonicalizing(['q', 'filter', 'sort', 'view'], array_keys($parse($clear[1])));
    }

    public function test_a_filter_lists_a_series_audiobooks_one_by_one(): void
    {
        foreach ([1, 2] as $i) {
            $this->audiobook("Saga {$i}", ['Fantasy'], ['series' => 'Saga', 'series_index' => $i]);
        }
        $this->assertSame(1, $this->get(route('audiobooks.index'))->viewData('shown'));
        $this->assertSame(2, $this->get(route('audiobooks.index', ['genre' => ['Fantasy']]))->viewData('shown'));
    }

    public function test_the_control_offers_only_what_the_shelf_can_answer(): void
    {
        $this->assertStringNotContainsString('id="libFilters"', $this->html([]));
        $this->audiobook('Plain', null);
        $html = $this->html(['genre' => ['Fantasy'], 'fiction' => 'fiction', 'narrator' => 'X']);
        $this->assertStringContainsString('data-filter-count="0"', $html);
        $this->assertStringContainsString('name="length"', $html);
        foreach (['name="genre[]"', 'name="fiction"', 'name="narrator"'] as $field) {
            $this->assertStringNotContainsString($field, $html);
        }
    }
}
