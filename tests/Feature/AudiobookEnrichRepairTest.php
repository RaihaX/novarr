<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\Audible;
use App\Audiobooks\AudiobookEnricher;
use App\Audiobooks\AudiobookLibrary;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\TestCase;

/**
 * The audiobooks Audible did not find by the title as tagged
 * (App\Audiobooks\AudiobookEnricher): the other titles tried, the author
 * searched (no publisher, no bracketed note), the loose rule and what a
 * match repairs. The production cases, with their real lengths; every
 * catalogue is faked (Http::fake), the search answering by the title asked.
 */
class AudiobookEnrichRepairTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
        config(['novarr.audiobooks.settle_seconds' => 0, 'novarr.audiobooks.sources' => ['audible', 'itunes']]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    // --- Fixtures --------------------------------------------------------------

    private static function hours(float $hours): int
    {
        return (int) round($hours * 3_600_000);
    }

    /** An Audible search product: $minutes as Audible gives runtime_length_min. */
    private static function product(string $asin, string $title, ?string $subtitle, array $authors, int $minutes, ?array $series = null): array
    {
        return [
            'asin' => $asin,
            'title' => $title,
            'subtitle' => $subtitle,
            'authors' => array_map(fn($name) => ['name' => $name], $authors),
            'narrators' => [['name' => 'A Narrator']],
            'runtime_length_min' => $minutes,
            'release_date' => '2021-08-03',
            'series' => $series !== null ? [['title' => $series[0], 'sequence' => (string) $series[1]]] : [],
            'product_images' => ['500' => 'https://m.media-amazon.com/images/I/' . $asin . '._SL500_.jpg'],
            'publisher_summary' => '<p>The publisher\'s summary.</p>',
        ];
    }

    /** What the faked catalogues answer (changeable mid-test: a second Http::fake() would not replace the first). */
    private array $byTitle = [];

    private array $audnexus = [];

    private bool $faked = false;

    /**
     * Audible's search answers by the title asked (exactly as sent; unknown
     * titles: none); Audnexus knows only $audnexus (asin => book), the rest
     * is a 404.
     *
     * @param  array<string, list<array>>  $byTitle
     * @param  array<string, array>  $audnexus
     */
    private function fakeAudible(array $byTitle, array $audnexus = []): void
    {
        [$this->byTitle, $this->audnexus] = [$byTitle, $audnexus];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake([
            'api.audible.com/*' => fn(HttpRequest $request) => Http::response(['products' => $this->byTitle[(string) ($request->data()['title'] ?? '')] ?? []]),
            'api.audnex.us/*' => function (HttpRequest $request) {
                foreach ($this->audnexus as $asin => $book) {
                    if (preg_match('#/books/' . $asin . '(\?|$)#', $request->url())) {
                        return Http::response($book);
                    }
                }

                return Http::response(['error' => 'not found'], 404);
            },
            'm.media-amazon.com/*' => Http::response(FakeAudioProbe::jpeg(500, 500), 200, ['Content-Type' => 'image/jpeg']),
            'itunes.apple.com/*' => Http::response(['results' => []]),
        ]);
    }

    private static function audiobook(array $attributes): Audiobook
    {
        static $n = 0;
        $n++;

        return Audiobook::create($attributes + ['dir' => 'repair-' . $n, 'status' => Audiobook::STATUS_UNMATCHED, 'fingerprint' => sha1('repair-' . $n)]);
    }

    private static function book(string $name, string $author): Novel
    {
        return Novel::create(['name' => $name, 'author' => $author, 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name)]);
    }

    private static function searched(string $title, ?string $author = null): \Closure
    {
        return fn(HttpRequest $r) => str_contains($r->url(), 'api.audible.com')
            && ($r->data()['title'] ?? null) === $title
            && ($r->data()['author'] ?? null) === $author;
    }

    // --- The production cases --------------------------------------------------

    public function test_a_track_number_and_a_bracketed_author_note_are_repaired(): void
    {
        // 1. "02 Farilane" by "Michael J. Sullivan (Rise and Fall)", 13.74 h.
        $this->fakeAudible(['Farilane' => [self::product('B0BN5ZLYCG', 'Farilane', 'The Rise and Fall, Book 2', ['Michael J. Sullivan'], 824, ['The Rise and Fall', 2])]]);
        $audiobook = self::audiobook(['title' => '02 Farilane', 'author' => 'Michael J. Sullivan (Rise and Fall)', 'duration_ms' => self::hours(13.74),
            'source_name' => 'The Rise and Fall (Riyria Universe) Book 2 - Farilane.m4b']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertTrue($result['matched']);
        $this->assertSame('found', $result['how']);
        $audiobook->refresh();
        $this->assertSame('B0BN5ZLYCG', $audiobook->asin);
        $this->assertSame('Farilane', $audiobook->title);
        $this->assertSame('02 Farilane', $audiobook->original_title);
        $this->assertSame('Michael J. Sullivan', $audiobook->author);
        $this->assertSame(['The Rise and Fall', 2.0], [$audiobook->series, $audiobook->series_index]);
        $this->assertContains('title', $result['changed']);
        $this->assertContains('author', $result['changed']);
        // Searched with the author without its note.
        Http::assertSent(self::searched('02 Farilane', 'Michael J. Sullivan'));
        Http::assertSent(self::searched('Farilane', 'Michael J. Sullivan'));
    }

    public function test_a_trailing_number_is_repaired(): void
    {
        // 2. "Skyward 01", linked to the book "Skyward".
        $this->fakeAudible(['Skyward' => [self::product('B07H7C5D6T', 'Skyward', null, ['Brandon Sanderson'], 822, ['Skyward', 1])]]);
        $book = self::book('Skyward', 'Brandon Sanderson');
        $audiobook = self::audiobook(['title' => 'Skyward 01', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(13.7), 'novel_id' => $book->id]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('found', $result['how']);
        $audiobook->refresh();
        $this->assertSame(['Skyward', 'Skyward 01'], [$audiobook->title, $audiobook->original_title]);
        $this->assertSame('Brandon Sanderson', $audiobook->author, 'a real author is never changed');
        $this->assertNotContains('author', $result['changed']);
    }

    public function test_the_linked_books_name_is_searched(): void
    {
        // 3. "Queen's Thief bk 4", linked to "A Conspiracy of Kings".
        $this->fakeAudible(['A Conspiracy of Kings' => [self::product('B003FBGLR0', 'A Conspiracy of Kings', null, ['Megan Whalen Turner'], 600, ['The Queen\'s Thief', 4])]]);
        $book = self::book('A Conspiracy of Kings', 'Megan Whalen Turner');
        $audiobook = self::audiobook(['title' => 'Queen\'s Thief bk 4', 'author' => 'Megan Whalen Turner', 'duration_ms' => self::hours(10.02),
            'novel_id' => $book->id, 'source_name' => 'A Conspiracy of Kings.mp3']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('found', $result['how']);
        $audiobook->refresh();
        $this->assertSame('B003FBGLR0', $audiobook->asin);
        $this->assertSame(['A Conspiracy of Kings', 'Queen\'s Thief bk 4'], [$audiobook->title, $audiobook->original_title]);
        Http::assertSent(self::searched('Queen\'s Thief bk', 'Megan Whalen Turner'));
    }

    public function test_the_inbox_name_is_searched_without_the_author_piece(): void
    {
        // The source name's pieces, last first; the author's piece is left out.
        $this->fakeAudible(['Sunreach' => [self::product('B08YNW5Q9P', 'Sunreach', 'Skyward Flight: Novella 1', ['Brandon Sanderson', 'Janci Patterson'], 300)]]);
        $audiobook = self::audiobook(['title' => 'Track 1', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(5.0),
            'source_name' => 'Brandon Sanderson - Sunreach.m4b']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('found', $result['how']);
        $this->assertSame('Sunreach', $audiobook->fresh()->title);
        Http::assertNotSent(fn(HttpRequest $r) => ($r->data()['title'] ?? null) === 'Brandon Sanderson');
    }

    public function test_a_publisher_as_the_author_is_not_searched_and_becomes_audibles(): void
    {
        // 4. "Dawnshard" by "GraphicAudio", 5.41 h; "Drumindor", 18.01 h.
        $this->fakeAudible([
            'Dawnshard' => [self::product('B09NKYH6QZ', 'Dawnshard [Dramatized Adaptation]', 'The Stormlight Archive', ['Brandon Sanderson'], 324)],
            'Drumindor' => [self::product('B0CJ1KXN2N', 'Drumindor (Dramatized Adaptation)', null, ['Kevin J. Anderson'], 1080)],
        ]);
        $dawnshard = self::audiobook(['title' => 'Dawnshard', 'author' => 'GraphicAudio', 'duration_ms' => self::hours(5.41)]);
        $drumindor = self::audiobook(['title' => 'Drumindor', 'author' => 'GraphicAudio', 'duration_ms' => self::hours(18.01)]);

        $result = app(AudiobookEnricher::class)->enrich($dawnshard);
        $this->assertSame('exact', $result['how']);
        $dawnshard->refresh();
        $this->assertSame('B09NKYH6QZ', $dawnshard->asin);
        $this->assertSame('Dawnshard', $dawnshard->title, 'found by its own title: never renamed');
        $this->assertNull($dawnshard->original_title);
        $this->assertSame('Brandon Sanderson', $dawnshard->author);
        $this->assertSame(['asin', 'author'], array_values(array_intersect($result['changed'], ['asin', 'author', 'title'])));
        Http::assertSent(self::searched('Dawnshard'));
        Http::assertNotSent(fn(HttpRequest $r) => ($r->data()['author'] ?? null) === 'GraphicAudio');

        $this->assertSame('exact', app(AudiobookEnricher::class)->enrich($drumindor)['how']);
        $this->assertSame(['B0CJ1KXN2N', 'Drumindor', 'Kevin J. Anderson'], [$drumindor->fresh()->asin, $drumindor->fresh()->title, $drumindor->fresh()->author]);
    }

    public function test_a_title_sharing_its_words_is_found_by_the_loose_rule(): void
    {
        // 5. "The Rise and Fall, Book 1 - Nolyn", 13.86 h; Audible: "Nolyn" / "The Rise and Fall, Book 1", 13.85 h.
        $this->fakeAudible(['The Rise and Fall, Book 1 - Nolyn' => [self::product('B094QDHN4S', 'Nolyn', 'The Rise and Fall, Book 1', ['Michael J. Sullivan'], 831, ['The Rise and Fall', 1])]]);
        $audiobook = self::audiobook(['title' => 'The Rise and Fall, Book 1 - Nolyn', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.86)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('loose', $result['how']);
        $audiobook->refresh();
        $this->assertSame('B094QDHN4S', $audiobook->asin);
        $this->assertSame(['Nolyn', 'The Rise and Fall, Book 1 - Nolyn'], [$audiobook->title, $audiobook->original_title]);
        $this->assertSame('Michael J. Sullivan', $audiobook->author);
    }

    public function test_the_loose_rule_needs_the_author_and_a_length_within_one_percent(): void
    {
        $nolyn = fn(array $authors, int $minutes) => ['The Rise and Fall, Book 1 - Nolyn' => [self::product('B094QDHN4S', 'Nolyn', 'The Rise and Fall, Book 1', $authors, $minutes)]];

        // 2 % longer: within the strict 3 %, not within the loose 1 %.
        $this->fakeAudible($nolyn(['Michael J. Sullivan'], 848));
        $audiobook = self::audiobook(['title' => 'The Rise and Fall, Book 1 - Nolyn', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.86)]);
        $this->assertFalse(app(AudiobookEnricher::class)->enrich($audiobook)['matched']);

        // Another author.
        Cache::flush();
        $this->fakeAudible($nolyn(['Someone Else'], 831));
        $this->assertFalse(app(AudiobookEnricher::class)->enrich($audiobook)['matched']);

        // No usable author of ours.
        Cache::flush();
        $this->fakeAudible($nolyn(['Michael J. Sullivan'], 831));
        $audiobook->forceFill(['author' => 'Various Artists'])->save();
        $this->assertFalse(app(AudiobookEnricher::class)->enrich($audiobook)['matched']);
        $this->assertSame('The Rise and Fall, Book 1 - Nolyn', $audiobook->fresh()->title);
    }

    public function test_a_longer_audible_title_holding_every_word_is_found(): void
    {
        // 6. "Star Wars: Lost Stars", 11.70 h, linked to "Lost Stars"; Audible: "Journey to Star Wars: The Force Awakens: Lost Stars", 11.68 h.
        $product = self::product('B00U3UO9GG', 'Journey to Star Wars: The Force Awakens: Lost Stars', null, ['Claudia Gray'], 701);
        $this->fakeAudible(['Star Wars: Lost Stars' => [$product], 'Lost Stars' => [$product]]);
        $book = self::book('Lost Stars', 'Claudia Gray');
        $audiobook = self::audiobook(['title' => 'Star Wars: Lost Stars', 'author' => 'Claudia Gray', 'duration_ms' => self::hours(11.70), 'novel_id' => $book->id]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('loose', $result['how']);
        $audiobook->refresh();
        $this->assertSame('B00U3UO9GG', $audiobook->asin);
        // Its own title is Audible's in short: it stays.
        $this->assertSame(['Star Wars: Lost Stars', null], [$audiobook->title, $audiobook->original_title]);
        $this->assertNotContains('title', $result['changed']);
    }

    public function test_the_stored_title_is_tried_after_the_title_asked_for(): void
    {
        // 7. On import the raw tag title is asked for; the stored title is tried too.
        $this->fakeAudible(['Thick as Thieves' => [self::product('B06XFRTN9J', 'Thick as Thieves', 'A Queen\'s Thief Novel', ['Megan Whalen Turner'], 571)]]);
        $audiobook = self::audiobook(['title' => 'Thick as Thieves', 'author' => 'Megan Whalen Turner', 'duration_ms' => self::hours(9.5)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook, ['title' => 'Thick as Thieves (Queen\'s Thief Book 5)', 'author' => 'Megan Whalen Turner']);

        $this->assertSame('exact', $result['how']);
        $this->assertSame('B06XFRTN9J', $audiobook->fresh()->asin);
        $this->assertSame('Thick as Thieves', $audiobook->fresh()->title);
        Http::assertSent(self::searched('Thick as Thieves (Queen\'s Thief Book 5)', 'Megan Whalen Turner'));
    }

    public function test_without_a_usable_author_the_length_must_agree_within_one_percent(): void
    {
        // 8. "Black Prism 01" by "Various Artists", 22.04 h (a dramatized adaptation) is not the unabridged 21.47 h one (2.6 %).
        $this->fakeAudible(['Black Prism' => [self::product('B003SGWUFW', 'The Black Prism', 'Lightbringer, Book 1', ['Brent Weeks'], 1288)]]);
        $audiobook = self::audiobook(['title' => 'Black Prism 01', 'author' => 'Various Artists', 'duration_ms' => self::hours(22.04)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertTrue($result['asked']);
        $this->assertFalse($result['matched']);
        $this->assertNull($result['how']);
        $audiobook->refresh();
        $this->assertNull($audiobook->asin);
        $this->assertNotNull($audiobook->enriched_at, 'Audible answered: looked up');
        $this->assertSame(['Black Prism 01', 'Various Artists'], [$audiobook->title, $audiobook->author]);
        Http::assertSent(self::searched('Black Prism'));

        // The same length (0.1 %): the same recording.
        $same = self::audiobook(['title' => 'Black Prism 01', 'author' => 'Various Artists', 'duration_ms' => self::hours(21.45)]);
        $this->assertSame('found', app(AudiobookEnricher::class)->enrich($same)['how']);
        $this->assertSame(['The Black Prism', 'Brent Weeks'], [$same->fresh()->title, $same->fresh()->author]);

        // No length of ours: never a match without an author.
        $unknown = self::audiobook(['title' => 'Black Prism 01', 'author' => 'Various Artists', 'duration_ms' => 0]);
        $this->assertFalse(app(AudiobookEnricher::class)->enrich($unknown)['matched']);
    }

    public function test_with_an_author_the_three_percent_rule_is_unchanged(): void
    {
        // The case 8 lengths (2.6 % apart) with the author named: a match, as before.
        $this->fakeAudible(['The Black Prism' => [self::product('B003SGWUFW', 'The Black Prism', 'Lightbringer, Book 1', ['Brent Weeks'], 1288)]]);
        $audiobook = self::audiobook(['title' => 'The Black Prism', 'author' => 'Brent Weeks', 'duration_ms' => self::hours(22.04)]);
        $this->assertSame('exact', app(AudiobookEnricher::class)->enrich($audiobook)['how']);

        // Audible::best() as other callers use it: unchanged.
        $products = [Audible::product(self::product('B003SGWUFW', 'The Black Prism', null, ['Brent Weeks'], 1288))];
        $this->assertNotNull(Audible::best($products, 'The Black Prism', null, self::hours(22.04)));
        $this->assertNotNull(Audible::best($products, 'The Black Prism', null, null));
        $this->assertNull(Audible::best($products, 'The Black Prism', null, self::hours(22.04), Audible::LOOSE_TOLERANCE));
        $this->assertNull(Audible::best($products, 'The Black Prism', null, null, Audible::LOOSE_TOLERANCE));
    }

    // --- What a match may change -----------------------------------------------

    public function test_an_exact_match_never_changes_the_title_or_a_real_author(): void
    {
        $this->fakeAudible(['Final Empire' => [self::product('B002V0QCYU', 'The Final Empire', 'Mistborn Book 1', ['Brandon Sanderson', 'Someone - translator'], 1479)]]);
        $audiobook = self::audiobook(['title' => 'Final Empire', 'author' => 'Brandon Sanderson', 'duration_ms' => 88_700_000]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('exact', $result['how']);
        $audiobook->refresh();
        $this->assertSame(['Final Empire', null, 'Brandon Sanderson'], [$audiobook->title, $audiobook->original_title, $audiobook->author]);
        $this->assertSame([], array_values(array_intersect($result['changed'], ['title', 'author'])));
    }

    public function test_a_stored_asin_never_changes_the_title(): void
    {
        $this->fakeAudible([], ['B0BN5ZLYCG' => [
            'asin' => 'B0BN5ZLYCG', 'title' => 'Farilane', 'subtitle' => 'The Rise and Fall, Book 2',
            'authors' => [['name' => 'Michael J. Sullivan'], ['name' => 'Someone Else - introduction']], 'narrators' => [['name' => 'Tim Gerard Reynolds']],
            'runtimeLengthMin' => 824, 'releaseDate' => '2023-07-18T00:00:00.000Z',
        ]]);
        $audiobook = self::audiobook(['title' => '02 Farilane', 'author' => 'GraphicAudio', 'asin' => 'B0BN5ZLYCG', 'duration_ms' => self::hours(13.74)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('asin', $result['how']);
        $audiobook->refresh();
        $this->assertSame('02 Farilane', $audiobook->title);
        $this->assertNull($audiobook->original_title);
        $this->assertSame('Michael J. Sullivan', $audiobook->author, 'a publisher as the author is repaired, contributors left out');
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'api.audible.com'));
    }

    public function test_the_title_is_not_taken_when_another_audiobook_by_the_author_has_it(): void
    {
        $this->fakeAudible(['Farilane' => [self::product('B0BN5ZLYCG', 'Farilane', 'The Rise and Fall, Book 2', ['Michael J. Sullivan'], 824)]]);
        self::audiobook(['title' => 'Farilane', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.74)]);
        $audiobook = self::audiobook(['title' => '02 Farilane', 'author' => 'Michael J. Sullivan (Rise and Fall)', 'duration_ms' => self::hours(13.74)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('found', $result['how']);
        $audiobook->refresh();
        $this->assertSame('B0BN5ZLYCG', $audiobook->asin);
        $this->assertSame(['02 Farilane', null], [$audiobook->title, $audiobook->original_title]);
        $this->assertSame('Michael J. Sullivan', $audiobook->author, 'the author is still repaired');
        $this->assertNotContains('title', $result['changed']);
    }

    public function test_audiobooks_enrich_says_when_audible_renamed_it(): void
    {
        $this->fakeAudible(['Farilane' => [self::product('B0BN5ZLYCG', 'Farilane', 'The Rise and Fall, Book 2', ['Michael J. Sullivan'], 824)]]);
        $audiobook = self::audiobook(['title' => '02 Farilane', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.74)]);

        $this->artisan('audiobooks:enrich', ['--id' => [$audiobook->id]])
            ->expectsOutputToContain("#{$audiobook->id} renamed: 02 Farilane → Farilane")
            ->assertSuccessful();
        $this->assertSame('Farilane', $audiobook->fresh()->title);
    }

    public function test_audiobooks_enrich_missing_looks_up_the_ones_without_an_asin_again(): void
    {
        $this->fakeAudible(['Farilane' => [self::product('B0BN5ZLYCG', 'Farilane', 'The Rise and Fall, Book 2', ['Michael J. Sullivan'], 824)]]);
        // Looked up before and not found; one identified already; one never looked up.
        $missing = self::audiobook(['title' => '02 Farilane', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.74), 'enriched_at' => now()->subWeek()]);
        $known = self::audiobook(['title' => 'Nolyn', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(13.86), 'asin' => 'B094QDHN4S', 'enriched_at' => now()->subWeek()]);

        // The plain command skips both: each was looked up once.
        $this->artisan('audiobooks:enrich')->expectsOutputToContain('0 looked up')->assertSuccessful();
        $this->assertNull($missing->fresh()->asin);

        $this->artisan('audiobooks:enrich', ['--missing' => true])
            ->expectsOutputToContain('1 looked up, 1 found on Audible')
            ->assertSuccessful();
        $this->assertSame(['Farilane', 'B0BN5ZLYCG'], [$missing->fresh()->title, $missing->fresh()->asin]);
        $this->assertEquals($known->enriched_at->timestamp, $known->fresh()->enriched_at->timestamp, 'an identified one is not asked again');
    }
}
