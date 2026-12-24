<?php

namespace Tests\Feature;

use App\Books\SeriesCatalogue;
use App\BookSeriesInfo;
use App\Jobs\RunNovelCommand;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Two series of one name by different authors: the library's "Star Force"
 * is Aer-Ki Jyr's, and Hardcover also has B.V. Larson's "Star Force". One
 * book of Larson's filed under "Starforce" made Hardcover's answer for it
 * ("its series is Star Force") go to the row of that name, Aer-Ki Jyr's,
 * whose page then showed Larson as the author and his books as "not in your
 * library". A name is not enough: the series must be by an author of the
 * works it is given to (App\Books\SeriesCatalogue::refresh(),
 * chooseSeries(), isForeign()), and a row that already holds another
 * author's series stops showing it (App\Books\SeriesPage::build()).
 * Hardcover is faked (Http::fake); nothing here reaches the network.
 */
class SeriesSameNameAuthorsTest extends TestCase
{
    use RefreshDatabase;

    private const JYR = 242019;

    private const LARSON = 3012;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        config([
            'novarr.books.hardcover_token' => 'Bearer test-token',
            'novarr.books.hardcover_interval_ms' => 0,
        ]);
    }

    // --- Fixtures ------------------------------------------------------------

    private function book(string $name, string $series, float $index, string $author): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => 'calibre',
        ]);
    }

    /** The library: four of Aer-Ki Jyr's "Star Force", and one of B.V. Larson's filed under "Starforce". */
    private function library(): array
    {
        $jyr = 'Aer-Ki Jyr';

        return [
            'inception' => $this->book('Inception', 'Star Force', 1, $jyr),
            'integration' => $this->book('Integration', 'Star Force', 2, $jyr),
            'trailblazer' => $this->book('Trailblazer', 'Star Force', 4, $jyr),
            'gemini' => $this->book('Gemini', 'Star Force', 5, $jyr),
            'demonStar' => $this->book('Demon Star', 'Starforce', 12, 'B. V. Larson, David Vandyke'),
        ];
    }

    /** A Hardcover series as the API answers it. */
    private static function hardcoverSeries(int $id, string $slug, string $author, int $books, array $titles): array
    {
        $rows = [];
        foreach ($titles as $position => $title) {
            $rows[] = ['position' => $position, 'details' => (string) $position, 'featured' => true, 'book' => [
                'id' => $id * 100 + (int) $position, 'title' => $title, 'slug' => strtolower(str_replace(' ', '-', $title)), 'release_year' => 2010,
                'users_count' => 50, 'compilation' => false, 'canonical_id' => null, 'image' => null,
                'contributions' => [['contribution' => null, 'author' => ['name' => $author]]],
            ]];
        }

        return [
            'id' => $id, 'name' => 'Star Force', 'slug' => $slug, 'description' => null, 'books_count' => $books,
            'primary_books_count' => count($titles), 'is_completed' => null, 'author' => ['name' => $author], 'book_series' => $rows,
        ];
    }

    private static function jyrs(): array
    {
        return self::hardcoverSeries(self::JYR, 'star-force-aer-ki-jyr', 'Aer-ki Jyr', 43, [1 => 'Inception', 2 => 'Integration', 3 => 'Colonization', 4 => 'Trailblazer', 5 => 'Gemini']);
    }

    private static function larsons(): array
    {
        return self::hardcoverSeries(self::LARSON, 'star-force', 'B.V. Larson', 14, [1 => 'Swarm', 2 => 'Extinction', 3 => 'Rebellion', 12 => 'Demon Star']);
    }

    /**
     * Hardcover: the series named exactly "Star Force" are $starForce (most
     * books first, as it orders them); no series is named "Starforce", and
     * the series search finds none of that name; the book search knows
     * "Demon Star" as a book of "Star Force".
     */
    private function fakeHardcover(array $starForce): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Cache::flush();
        Cache::put('dashboard_attention', [], 900);
        Http::fake(['api.hardcover.app/*' => function (HttpRequest $request) use ($starForce) {
            $query = (string) ($request->data()['query'] ?? '');
            $answer = match (true) {
                str_contains($query, 'query_type: "Series"') => ['data' => ['search' => ['results' => json_encode(['hits' => []])]]],
                str_contains($query, 'search(') => ['data' => ['search' => ['results' => ['hits' => [['document' => [
                    'title' => 'Demon Star', 'author_names' => ['B.V. Larson', 'David VanDyke'],
                    'featured_series' => ['position' => 12, 'series' => ['name' => 'Star Force']],
                ]]]]]]],
                ($request->data()['variables']['name'] ?? null) === 'Star Force' => ['data' => ['series' => $starForce]],
                default => ['data' => ['series' => []]],
            };

            return Http::response($answer);
        }]);
    }

    /** Larson's series as the wrong hand-over left it on the row of Aer-Ki Jyr's books. */
    private function wronglyJoined(array $more = []): BookSeriesInfo
    {
        SeriesCatalogue::sync();
        $row = BookSeriesInfo::findByName('Star Force');
        $row->forceFill($more + [
            'author' => 'B.V. Larson', 'description' => 'Kyle Riggs is snatched by an alien spacecraft.', 'books_count' => 12, 'completed' => true,
            'source' => BookSeriesInfo::SOURCE_HARDCOVER, 'hardcover_id' => self::LARSON, 'hardcover_slug' => 'star-force', 'checked_at' => now()->subDay(),
            'entries' => [
                ['position' => 1.0, 'title' => 'Swarm', 'authors' => ['B.V. Larson'], 'year' => 2010, 'cover_url' => null, 'hardcover_book_id' => 447013, 'hardcover_slug' => 'swarm'],
                ['position' => 2.0, 'title' => 'Extinction', 'authors' => ['B.V. Larson'], 'year' => 2011, 'cover_url' => null, 'hardcover_book_id' => 447010, 'hardcover_slug' => 'extinction-2011'],
            ],
        ])->save();

        return $row;
    }

    // --- The cause: a hand-over by name ----------------------------------------

    public function test_another_authors_series_of_the_same_name_is_not_handed_to_the_librarys_series(): void
    {
        Bus::fake();
        $this->library();
        SeriesCatalogue::sync();
        $this->fakeHardcover([self::jyrs(), self::larsons()]);
        $catalogue = app(SeriesCatalogue::class);

        // The nightly order: "Star Force" first, then "Starforce", whose one book Hardcover files under "Star Force".
        $this->assertTrue($catalogue->refresh(BookSeriesInfo::findByName('Star Force')));
        $this->assertTrue($catalogue->refresh(BookSeriesInfo::findByName('Starforce')));

        // The library's "Star Force" keeps Aer-Ki Jyr's series ...
        $starForce = BookSeriesInfo::findByName('Star Force');
        $this->assertSame([self::JYR, 'Aer-ki Jyr', 'star-force-aer-ki-jyr'], [(int) $starForce->hardcover_id, $starForce->author, $starForce->hardcover_slug]);
        $this->assertSame(['Inception', 'Integration', 'Colonization', 'Trailblazer', 'Gemini'], array_column($starForce->entries, 'title'));
        // ... and Larson's goes to the row that asked, under the library's own name for it.
        $starforce = BookSeriesInfo::findByName('Starforce');
        $this->assertSame(['Starforce', self::LARSON, 'B.V. Larson'], [$starforce->name, (int) $starforce->hardcover_id, $starforce->author]);
        $this->assertSame(['Swarm', 'Extinction', 'Rebellion', 'Demon Star'], array_column($starforce->entries, 'title'));
        // No book changed series.
        $this->assertSame(['Star Force' => 4, 'Starforce' => 1], Novel::books()->selectRaw('series, COUNT(*) as n')->groupBy('series')->pluck('n', 'series')->map(fn($n) => (int) $n)->all());

        // The page: Aer-Ki Jyr's books and author, the one of his the library lacks, none of Larson's.
        $html = $this->get(route('series.show', ['name' => 'Star Force']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>Aer-ki Jyr</a></p>~', $html);
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">4</span> of <span class="mono-num">5</span> in your library</span>', $html);
        $this->assertStringContainsString('Colonization', $html);
        foreach (['Larson', 'Swarm', 'Extinction', 'Rebellion', 'Demon Star'] as $his) {
            $this->assertStringNotContainsString($his, $html, $his);
        }

        // Larson's own page has his list, with the library's one book in it.
        $html = $this->get(route('series.show', ['name' => 'Starforce']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>B\.V\. Larson</a></p>~', $html);
        // One of twelve: his four listed books and the numbers between them (4 to 11) that nothing holds.
        $this->assertStringContainsString('<span id="seriesHeld"><span class="mono-num">1</span> of <span class="mono-num">12</span> in your library</span>', $html);
        $this->assertSame([4, 1], [substr_count($html, 'data-entry'), substr_count($html, 'class="series-entry is-owned"')]);
        $this->assertStringContainsString('Swarm', $html);
        $this->assertStringNotContainsString('Trailblazer', $html);
    }

    public function test_the_other_order_ends_the_same(): void
    {
        Bus::fake();
        $this->library();
        SeriesCatalogue::sync();
        // Larson's first in Hardcover's answer, and "Starforce" asked first.
        $this->fakeHardcover([self::larsons(), self::jyrs()]);
        $catalogue = app(SeriesCatalogue::class);

        $this->assertTrue($catalogue->refresh(BookSeriesInfo::findByName('Starforce')));
        $this->assertNull(BookSeriesInfo::findByName('Star Force')->hardcover_id);
        $this->assertSame(self::LARSON, (int) BookSeriesInfo::findByName('Starforce')->hardcover_id);

        $this->assertTrue($catalogue->refresh(BookSeriesInfo::findByName('Star Force')));
        $this->assertSame(self::JYR, (int) BookSeriesInfo::findByName('Star Force')->hardcover_id);
        $this->assertSame(self::LARSON, (int) BookSeriesInfo::findByName('Starforce')->hardcover_id);
    }

    public function test_a_series_of_the_same_name_and_author_is_still_handed_over(): void
    {
        Bus::fake();
        // Both spellings are Larson's here: "Star Force" holds Swarm, "Starforce" Demon Star.
        $this->book('Swarm', 'Star Force', 1, 'B. V. Larson');
        $this->book('Demon Star', 'Starforce', 12, 'B. V. Larson, David Vandyke');
        SeriesCatalogue::sync();
        $this->fakeHardcover([self::jyrs(), self::larsons()]);

        $this->assertTrue(app(SeriesCatalogue::class)->refresh(BookSeriesInfo::findByName('Starforce')));

        // The catalogue went to the row of that name; this one is only checked.
        $this->assertSame(self::LARSON, (int) BookSeriesInfo::findByName('Star Force')->hardcover_id);
        $starforce = BookSeriesInfo::findByName('Starforce');
        $this->assertNull($starforce->hardcover_id);
        $this->assertNotNull($starforce->checked_at);
    }

    // --- A row that already holds the other author's series -----------------------

    public function test_a_row_holding_another_authors_series_shows_only_the_librarys_books(): void
    {
        Bus::fake();
        $this->library();
        $row = $this->wronglyJoined();
        $this->fakeHardcover([self::jyrs(), self::larsons()]);

        $html = $this->get(route('series.show', ['name' => 'Star Force']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>Aer-Ki Jyr</a></p>~', $html);
        $this->assertSame(4, substr_count($html, 'data-entry'));
        $this->assertSame(0, substr_count($html, 'class="series-entry is-missing"'));
        foreach (['Larson', 'Swarm', 'Extinction', 'Kyle Riggs', 'hardcover.app/series/star-force"'] as $his) {
            $this->assertStringNotContainsString($his, $html, $his);
        }
        // Read as never asked: the owner is told, and the series is asked again, once.
        $this->assertStringContainsString('id="seriesNotChecked"', $html);
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
        $this->get(route('series.show', ['name' => 'Star Force']))->assertOk();
        Bus::assertDispatchedTimes(RunNovelCommand::class, 1);
        // The page changes nothing: the refresh does.
        $this->assertSame(self::LARSON, (int) $row->fresh()->hardcover_id);

        // The apps get the same.
        $json = $this->getJson('/api/v1/series?name=Star%20Force')->assertOk()->json('series');
        $this->assertSame(['Aer-Ki Jyr', null, null, null, null, null, 4], [$json['author'], $json['description'], $json['books_count'], $json['completed'], $json['source'], $json['url'], $json['in_library']]);
        $this->assertSame(['Inception', 'Integration', 'Trailblazer', 'Gemini'], array_column($json['entries'], 'title'));
        $this->assertStringNotContainsString('Larson', json_encode($json));

        // The refresh takes Aer-Ki Jyr's series, and the page shows it.
        $this->assertTrue(app(SeriesCatalogue::class)->refresh($row));
        $this->assertSame([self::JYR, 'Aer-ki Jyr'], [(int) $row->fresh()->hardcover_id, $row->fresh()->author]);
        $this->assertNull($row->fresh()->description);
        $html = $this->get(route('series.show', ['name' => 'Star Force']))->assertOk()->getContent();
        $this->assertStringContainsString('From <a href="https://hardcover.app/series/star-force-aer-ki-jyr"', $html);
        $this->assertSame(1, substr_count($html, 'class="series-entry is-missing"'));
        $this->assertStringNotContainsString('Swarm', $html);
    }

    public function test_when_the_catalogue_has_only_the_other_authors_series_the_row_lets_it_go(): void
    {
        Bus::fake();
        $this->library();
        $row = $this->wronglyJoined();
        // Hardcover knows no "Star Force" by Aer-Ki Jyr.
        $this->fakeHardcover([self::larsons()]);

        $this->assertFalse(app(SeriesCatalogue::class)->refresh($row));
        $row->refresh();
        $this->assertSame([null, null, null, null, null, null, null], [$row->hardcover_id, $row->hardcover_slug, $row->author, $row->description, $row->entries, $row->books_count, $row->source]);
        $this->assertNotNull($row->checked_at);

        // The library's books alone, and nothing is asked again before the series is due.
        $html = $this->get(route('series.show', ['name' => 'Star Force']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>Aer-Ki Jyr</a></p>~', $html);
        $this->assertSame(4, substr_count($html, 'data-entry'));
        $this->assertStringNotContainsString('Swarm', $html);
        $this->assertStringNotContainsString('id="seriesNotChecked"', $html);
        Bus::assertNotDispatched(RunNovelCommand::class);
    }

    public function test_letting_go_keeps_what_the_owner_wrote(): void
    {
        Bus::fake();
        $this->library();
        $list = [['position' => 1.0, 'title' => 'Inception', 'authors' => ['Aer-Ki Jyr'], 'year' => null, 'cover_url' => null]];
        $row = $this->wronglyJoined(['description_edited_at' => now(), 'entries_edited_at' => now()]);
        $row->forceFill(['description' => 'The owner\'s words.', 'entries' => $list, 'books_count' => 100])->save();
        $this->fakeHardcover([self::larsons()]);

        $this->assertFalse(app(SeriesCatalogue::class)->refresh($row));
        $row->refresh();
        $this->assertSame([null, null, null], [$row->hardcover_id, $row->author, $row->source]);
        $this->assertSame(['The owner\'s words.', 100, 'Inception'], [$row->description, $row->books_count, $row->entries[0]['title']]);
    }

    public function test_a_series_the_library_and_the_catalogue_agree_on_is_left_alone_on_a_miss(): void
    {
        Bus::fake();
        // Aer-Ki Jyr's series stored under a name Hardcover no longer answers to: not another author's, so it stays.
        $this->library();
        SeriesCatalogue::sync();
        $row = BookSeriesInfo::findByName('Star Force');
        $row->forceFill(['author' => 'Aer-ki Jyr', 'source' => BookSeriesInfo::SOURCE_HARDCOVER, 'hardcover_id' => self::JYR, 'hardcover_slug' => 'star-force-aer-ki-jyr', 'books_count' => 61])->save();
        $this->fakeHardcover([]);

        $this->assertFalse(app(SeriesCatalogue::class)->refresh($row));
        $this->assertSame([self::JYR, 'Aer-ki Jyr', 61], [(int) $row->fresh()->hardcover_id, $row->fresh()->author, $row->fresh()->books_count]);
    }

    public function test_works_that_name_no_author_turn_nothing_down(): void
    {
        Bus::fake();
        // The books name nobody, and the row took the one series of the name while it was the only one.
        $this->book('Inception', 'Star Force', 1, 'Unknown');
        SeriesCatalogue::sync();
        $row = BookSeriesInfo::findByName('Star Force');
        $row->forceFill(['author' => 'Aer-ki Jyr', 'source' => BookSeriesInfo::SOURCE_HARDCOVER, 'hardcover_id' => self::JYR, 'hardcover_slug' => 'star-force-aer-ki-jyr'])->save();
        // Now there are two: neither can be chosen without an author, and the one held is not turned down either.
        $this->fakeHardcover([self::jyrs(), self::larsons()]);

        $this->assertFalse(app(SeriesCatalogue::class)->refresh($row));
        $this->assertSame([self::JYR, 'Aer-ki Jyr'], [(int) $row->fresh()->hardcover_id, $row->fresh()->author]);
        $html = $this->get(route('series.show', ['name' => 'Star Force']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<p class="series-author mb-0" id="seriesAuthor"><a [^>]+>Aer-ki Jyr</a></p>~', $html);
    }
}
