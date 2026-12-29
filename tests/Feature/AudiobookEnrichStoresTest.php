<?php

namespace Tests\Feature;

use App\Audiobook;
use App\AudiobookChapter;
use App\Audiobooks\Audible;
use App\Audiobooks\AudiobookEnricher;
use App\Audiobooks\AudiobookLibrary;
use App\Audiobooks\AudiobookMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAudioProbe;
use Tests\TestCase;

/**
 * The audiobooks whose recording the home Audible store (us) does not have
 * (App\Audiobooks\AudiobookEnricher): the other stores asked for it, the
 * store remembered with the ASIN, and the work fill when no store has it.
 * The production cases, with their real lengths; every catalogue is faked
 * (Http::fake), each store answering by its host and the title asked, and
 * Audnexus by the ASIN and its `region` query.
 */
class AudiobookEnrichStoresTest extends TestCase
{
    use RefreshDatabase;

    private const HOSTS = ['api.audible.com' => 'us', 'api.audible.co.uk' => 'uk', 'api.audible.com.au' => 'au'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Cache::put('dashboard_attention', [], 900);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::makeDirectory(AudiobookLibrary::inbox(), 0775, true);
        config([
            'novarr.audiobooks.settle_seconds' => 0,
            'novarr.audiobooks.sources' => ['audible', 'itunes'],
            'novarr.audiobooks.audible_region' => 'us',
            'novarr.audiobooks.audible_fallback_regions' => ['uk', 'au'],
            'novarr.downloads.language' => 'en',
        ]);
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
    private static function product(string $asin, string $title, ?string $subtitle, array $authors, int $minutes, array $more = []): array
    {
        return array_merge([
            'asin' => $asin,
            'title' => $title,
            'subtitle' => $subtitle,
            'authors' => array_map(fn($name) => ['name' => $name], $authors),
            'narrators' => [['name' => 'A Narrator']],
            'runtime_length_min' => $minutes,
            'release_date' => '2021-08-03',
            'series' => [],
            'product_images' => ['500' => 'https://m.media-amazon.com/images/I/' . $asin . '._SL500_.jpg'],
            'publisher_summary' => '<p>The publisher\'s summary.</p>',
            'language' => 'english',
        ], $more);
    }

    /** @var array<string, array<string, list<array>>> region => title => products */
    private array $stores = [];

    /** @var array<string, array<string, array>> region => asin => Audnexus book */
    private array $audnexus = [];

    /** @var array<string, array<string, array>> region => asin => Audnexus chapters */
    private array $chapters = [];

    private bool $faked = false;

    /**
     * Each store answers by the title asked (exactly as sent; unknown titles:
     * none); Audnexus knows only what is given for the region asked, the rest
     * is a 404. Changeable mid-test.
     */
    private function fakeStores(array $stores, array $audnexus = [], array $chapters = []): void
    {
        [$this->stores, $this->audnexus, $this->chapters] = [$stores, $audnexus, $chapters];
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(function (HttpRequest $request) {
            $host = (string) parse_url($request->url(), PHP_URL_HOST);
            if (isset(self::HOSTS[$host])) {
                return Http::response(['products' => $this->stores[self::HOSTS[$host]][(string) ($request->data()['title'] ?? '')] ?? []]);
            }
            if ($host === 'api.audnex.us') {
                $region = (string) ($request->data()['region'] ?? '');
                $path = (string) parse_url($request->url(), PHP_URL_PATH);
                if (preg_match('#^/books/([A-Z0-9]{10})/chapters$#', $path, $m) && isset($this->chapters[$region][$m[1]])) {
                    return Http::response($this->chapters[$region][$m[1]]);
                }
                if (preg_match('#^/books/([A-Z0-9]{10})$#', $path, $m) && isset($this->audnexus[$region][$m[1]])) {
                    return Http::response($this->audnexus[$region][$m[1]]);
                }

                return Http::response(['error' => 'not found'], 404);
            }
            if ($host === 'm.media-amazon.com') {
                return Http::response(FakeAudioProbe::jpeg(500, 500), 200, ['Content-Type' => 'image/jpeg']);
            }
            if ($host === 'itunes.apple.com') {
                return Http::response(['results' => []]);
            }

            return Http::response('', 404);
        });
    }

    private static function audiobook(array $attributes): Audiobook
    {
        static $n = 0;
        $n++;
        $audiobook = Audiobook::create($attributes + ['dir' => 'stores-' . $n, 'status' => Audiobook::STATUS_UNMATCHED, 'fingerprint' => sha1('stores-' . $n)]);
        if (array_key_exists('language', $attributes)) {
            $audiobook->forceFill(['language' => $attributes['language'], 'language_source' => 'name'])->save();
        }

        return $audiobook;
    }

    /** A store was searched (any title). */
    private static function asked(string $region): \Closure
    {
        return fn(HttpRequest $r) => parse_url($r->url(), PHP_URL_HOST) === array_search($region, self::HOSTS, true);
    }

    /** Audnexus was asked for $asin (its chapters with $chapters) in $region. */
    private static function audnexusAsked(string $asin, string $region, bool $chapters = false): \Closure
    {
        return fn(HttpRequest $r) => parse_url($r->url(), PHP_URL_HOST) === 'api.audnex.us'
            && parse_url($r->url(), PHP_URL_PATH) === '/books/' . $asin . ($chapters ? '/chapters' : '')
            && ($r->data()['region'] ?? null) === $region;
    }

    /** "The Death of Dulgath": every store has only the newer 13.15 h recording. */
    private function dulgath(array $more = []): array
    {
        $product = self::product('B0177OZZFS', 'The Death of Dulgath', 'The Riyria Chronicles, Book 3', ['Michael J. Sullivan'], 789,
            ['series' => [['title' => 'The Riyria Chronicles', 'sequence' => '3']]] + $more);

        return ['us' => ['The Death of Dulgath' => [$product]], 'uk' => ['The Death of Dulgath' => [$product]], 'au' => ['The Death of Dulgath' => [$product]]];
    }

    // --- The other stores ------------------------------------------------------

    public function test_cytonic_is_found_in_the_uk_store(): void
    {
        // 14.48 h files; the US store's Cytonic is 13.25 h (8.5 % off), the UK's 14.47 h read by Sophie Aldred.
        $this->fakeStores([
            'us' => ['Cytonic' => [self::product('B08VWT5LT4', 'Cytonic', 'Skyward, Book 3', ['Brandon Sanderson'], 795, ['narrators' => [['name' => 'Suzy Jackson']]])]],
            'uk' => ['Cytonic' => [self::product('1409167402', 'Cytonic', null, ['Brandon Sanderson'], 868, ['narrators' => [['name' => 'Sophie Aldred']]])]],
            'au' => ['Cytonic' => [self::product('1409167402', 'Cytonic', null, ['Brandon Sanderson'], 868)]],
        ], ['uk' => ['1409167402' => ['asin' => '1409167402', 'title' => 'Cytonic', 'authors' => [['name' => 'Brandon Sanderson']],
            'narrators' => [['name' => 'Sophie Aldred']], 'runtimeLengthMin' => 868, 'seriesPrimary' => ['name' => 'Skyward', 'position' => '3']]]]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(14.48)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertTrue($result['matched']);
        $this->assertTrue($result['recording']);
        $this->assertSame(['exact', 'uk', '1409167402'], [$result['how'], $result['region'], $result['asin']]);
        $audiobook->refresh();
        $this->assertSame(['1409167402', 'uk', 'Sophie Aldred'], [$audiobook->asin, $audiobook->audible_region, $audiobook->narrator]);
        $this->assertSame(['Skyward', 3.0], [$audiobook->series, $audiobook->series_index]);
        $this->assertSame('audible', $audiobook->metadata_source);
        // Searched there with the author; Audnexus asked in the UK; the AU store never.
        Http::assertSent(fn(HttpRequest $r) => str_starts_with($r->url(), 'https://api.audible.co.uk/1.0/catalog/products?')
            && $r['title'] === 'Cytonic' && $r['author'] === 'Brandon Sanderson');
        Http::assertSent(self::audnexusAsked('1409167402', 'uk'));
        Http::assertSent(self::audnexusAsked('1409167402', 'uk', true));
        Http::assertNotSent(self::asked('au'));
    }

    public function test_defiant_is_found_in_the_au_store_when_the_uk_has_nothing(): void
    {
        // 15.40 h files; US 13.82 h; the UK store answers nothing for the title, AU has the recording.
        $this->fakeStores([
            'us' => ['Defiant' => [self::product('B0BWJQ4MXP', 'Defiant', 'Skyward, Book 4', ['Brandon Sanderson'], 829)]],
            'au' => ['Defiant' => [self::product('B0C3DJP9VN', 'Defiant', null, ['Brandon Sanderson'], 924)]],
        ]);
        $audiobook = self::audiobook(['title' => 'Defiant', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(15.40)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['exact', 'au', true], [$result['how'], $result['region'], $result['recording']]);
        $this->assertSame(['B0C3DJP9VN', 'au'], [$audiobook->fresh()->asin, $audiobook->fresh()->audible_region]);
        Http::assertSent(self::asked('uk'));
    }

    /** Audible's products for "Fourth Wing", with their real lengths. */
    private function fakeFourthWing(): void
    {
        $yarros = ['Rebecca Yarros'];
        $english = self::product('B0BVD25SYT', 'Fourth Wing', 'Empyrean, Book 1', $yarros, 1322, ['narrators' => [['name' => 'Rebecca Soler'], ['name' => 'Teddy Hamilton']]]);
        $italian = self::product('B0CM9PJ5G7', 'Fourth Wing (Italian Edition)', 'The Empyrean Series - Vol. 1', $yarros, 1247, ['narrators' => [['name' => 'Martina Levato']], 'language' => 'italian']);
        $this->fakeStores(['us' => [
            'Fourth Wing: Fourth Wing, Book 1' => [$english],
            'Fourth Wing' => [$english, $italian],
        ]]);
    }

    public function test_the_edition_by_the_files_narrator_is_preferred_to_a_nearer_length(): void
    {
        // 21 h files: 1 % from the Italian edition's length, 4.9 % from the English one's.
        $this->fakeFourthWing();
        $audiobook = self::audiobook(['title' => 'Fourth Wing', 'original_title' => 'Fourth Wing: Fourth Wing, Book 1', 'author' => 'Rebecca Yarros',
            'narrator' => 'Rebecca Soler, Teddy Hamilton', 'duration_ms' => self::hours(21.0)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook, ['title' => 'Fourth Wing: Fourth Wing, Book 1']);

        $this->assertSame(['B0BVD25SYT', true, 'us'], [$result['asin'], $result['recording'], $result['region']]);
        $audiobook->refresh();
        $this->assertSame(['B0BVD25SYT', 'en'], [$audiobook->asin, $audiobook->language]);
    }

    public function test_a_narrator_no_edition_has_changes_nothing(): void
    {
        // The narrator tag is often a composer: the length decides, as before.
        $this->fakeFourthWing();
        $audiobook = self::audiobook(['title' => 'Fourth Wing', 'author' => 'Rebecca Yarros', 'narrator' => 'Some Composer', 'duration_ms' => self::hours(21.0)]);

        $this->assertSame('B0CM9PJ5G7', app(AudiobookEnricher::class)->enrich($audiobook)['asin']);
    }

    public function test_an_edition_far_from_the_files_length_is_not_taken_for_its_narrator(): void
    {
        // 23 h files, 4.4 % and 9.7 % off: neither length agrees, so the narrator alone finds no recording.
        $this->fakeFourthWing();
        $audiobook = self::audiobook(['title' => 'Fourth Wing', 'author' => 'Rebecca Yarros', 'narrator' => 'Rebecca Soler', 'duration_ms' => self::hours(23.0)]);

        $this->assertFalse(app(AudiobookEnricher::class)->enrich($audiobook)['matched']);
    }

    public function test_a_failed_store_is_skipped(): void
    {
        // The UK store down (500): the AU store is still asked.
        $this->fakeStores([
            'us' => ['Defiant' => [self::product('B0BWJQ4MXP', 'Defiant', null, ['Brandon Sanderson'], 829)]],
            'au' => ['Defiant' => [self::product('B0C3DJP9VN', 'Defiant', null, ['Brandon Sanderson'], 924)]],
        ]);
        config(['novarr.audiobooks.audible_fallback_regions' => ['ca', 'au']]);
        $audiobook = self::audiobook(['title' => 'Defiant', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(15.40)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['au', true], [$result['region'], $result['asked']]);
    }

    public function test_a_found_home_recording_keeps_the_home_store(): void
    {
        $this->fakeStores(['us' => ['Cytonic' => [self::product('B08VWT5LT4', 'Cytonic', null, ['Brandon Sanderson'], 795)]]]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(13.25)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['exact', 'us', true], [$result['how'], $result['region'], $result['recording']]);
        $this->assertSame('us', $audiobook->fresh()->audible_region);
        Http::assertNotSent(self::asked('uk'));
    }

    public function test_a_stored_asin_is_asked_of_its_store(): void
    {
        $this->fakeStores([], ['uk' => ['1409167402' => ['asin' => '1409167402', 'title' => 'Cytonic', 'authors' => [['name' => 'Brandon Sanderson']],
            'narrators' => [['name' => 'Sophie Aldred']], 'runtimeLengthMin' => 868]]],
            ['uk' => ['1409167402' => ['runtimeLengthMs' => self::hours(14.47), 'chapters' => [
                ['title' => 'Prologue', 'startOffsetMs' => 0, 'lengthMs' => 600_000],
                ['title' => 'Chapter One', 'startOffsetMs' => 600_000, 'lengthMs' => self::hours(14.47) - 600_000],
            ]]]]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(14.48),
            'asin' => '1409167402', 'audible_region' => 'uk']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['asin', 'uk', true], [$result['how'], $result['region'], $result['recording']]);
        Http::assertSent(self::audnexusAsked('1409167402', 'uk'));
        Http::assertSent(self::audnexusAsked('1409167402', 'uk', true));
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'api.audnex.us') && ($r->data()['region'] ?? null) !== 'uk');
        $this->assertContains('chapters', $result['changed']);
        $this->assertSame(['Prologue', 'Chapter One'], AudiobookChapter::where('audiobook_id', $audiobook->id)->orderBy('idx')->pluck('title')->all());
        $this->assertSame('uk', $audiobook->fresh()->audible_region, 'the store stays');
    }

    public function test_a_stored_asin_without_a_store_is_the_home_stores(): void
    {
        $this->fakeStores([], ['us' => ['B08VWT5LT4' => ['asin' => 'B08VWT5LT4', 'title' => 'Cytonic', 'runtimeLengthMin' => 795]]]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(13.25), 'asin' => 'B08VWT5LT4']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['asin', 'us'], [$result['how'], $result['region']]);
        Http::assertSent(self::audnexusAsked('B08VWT5LT4', 'us'));
        $this->assertNull($audiobook->fresh()->audible_region);
    }

    public function test_the_other_stores_are_asked_only_when_the_home_store_knows_the_book(): void
    {
        // The home store has nothing for the title: no other store is asked, nothing is filled.
        $this->fakeStores(['uk' => ['Cytonic' => [self::product('1409167402', 'Cytonic', null, ['Brandon Sanderson'], 868)]]]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(14.48)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([true, false, null], [$result['asked'], $result['matched'], $result['how']]);
        Http::assertNotSent(self::asked('uk'));
        Http::assertNotSent(self::asked('au'));
        $this->assertNull($audiobook->fresh()->asin);
    }

    public function test_no_other_store_is_asked_when_they_are_switched_off(): void
    {
        config(['novarr.audiobooks.audible_fallback_regions' => []]);
        $this->fakeStores([
            'us' => ['Cytonic' => [self::product('B08VWT5LT4', 'Cytonic', null, ['Brandon Sanderson'], 795)]],
            'uk' => ['Cytonic' => [self::product('1409167402', 'Cytonic', null, ['Brandon Sanderson'], 868)]],
        ]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(14.48)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        Http::assertNotSent(self::asked('uk'));
        $this->assertFalse($result['matched']);
        $this->assertSame(['exact', false], [$result['how'], $result['recording']], 'the work fill instead');
        $this->assertNull($audiobook->fresh()->asin);
    }

    // --- The work fill ---------------------------------------------------------

    public function test_the_death_of_dulgath_gets_the_books_series_and_description_only(): void
    {
        // 12.57 h files; every store has only the 13.15 h recording (4.6 % off).
        $this->fakeStores($this->dulgath(), ['us' => ['B0177OZZFS' => ['asin' => 'B0177OZZFS', 'title' => 'The Death of Dulgath',
            'authors' => [['name' => 'Michael J. Sullivan']], 'narrators' => [['name' => 'Tim Gerard Reynolds']], 'runtimeLengthMin' => 789,
            'releaseDate' => '2015-10-01T00:00:00.000Z', 'image' => 'https://m.media-amazon.com/images/I/B0177OZZFS.jpg',
            'summary' => '<p>Audnexus\' summary.</p>', 'seriesPrimary' => ['name' => 'The Riyria Chronicles', 'position' => '3']]]]);
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([true, false, false, null, null, 'exact'],
            [$result['asked'], $result['matched'], $result['recording'], $result['product'], $result['region'], $result['how']]);
        $this->assertNull($result['asin']);
        $this->assertSame(['series', 'description'], $result['changed']);
        $audiobook->refresh();
        $this->assertSame(['The Riyria Chronicles', 3.0], [$audiobook->series, $audiobook->series_index]);
        $this->assertSame('Audnexus\' summary.', $audiobook->description);
        $this->assertSame([null, null, null, null, null, null],
            [$audiobook->asin, $audiobook->audible_region, $audiobook->narrator, $audiobook->year, $audiobook->cover_path, $audiobook->metadata_source]);
        $this->assertSame('The Death of Dulgath', $audiobook->title);
        $this->assertNotNull($audiobook->enriched_at);
        $this->assertSame(0, AudiobookChapter::where('audiobook_id', $audiobook->id)->count());
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), '/chapters'));
        Http::assertNotSent(fn(HttpRequest $r) => str_contains($r->url(), 'media-amazon'));
        // The other stores were asked for the recording, by the same title.
        Http::assertSent(self::asked('uk'));
        Http::assertSent(self::asked('au'));
        // Audnexus for the book: the home store.
        Http::assertSent(self::audnexusAsked('B0177OZZFS', 'us'));
    }

    public function test_a_work_fill_never_overwrites_a_series_or_description(): void
    {
        $this->fakeStores($this->dulgath());
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57),
            'series' => 'Riyria', 'series_index' => 1, 'description' => 'The files\' own description.']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['exact', false, []], [$result['how'], $result['matched'], $result['changed']]);
        $audiobook->refresh();
        $this->assertSame(['Riyria', 1.0, 'The files\' own description.'], [$audiobook->series, $audiobook->series_index, $audiobook->description]);
    }

    public static function notTheWork(): array
    {
        return [
            'a dramatized adaptation' => [['subtitle' => 'A Dramatized Adaptation']],
            'one part of three' => [['subtitle' => 'Part 1 of 3']],
            'another language' => [['language' => 'german']],
        ];
    }

    /** @dataProvider notTheWork */
    #[\PHPUnit\Framework\Attributes\DataProvider('notTheWork')]
    public function test_no_work_fill_from_a_product_that_is_not_the_book(array $more): void
    {
        $stores = $this->dulgath();
        $product = $stores['us']['The Death of Dulgath'][0];
        $stores['us']['The Death of Dulgath'] = [array_merge($product, $more)];
        $this->fakeStores($stores);
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([true, false, null, []], [$result['asked'], $result['matched'], $result['how'], $result['changed']]);
        $this->assertNull($audiobook->fresh()->series);
        Http::assertNotSent(self::asked('uk'));
    }

    public function test_no_work_fill_without_a_usable_author(): void
    {
        $this->fakeStores($this->dulgath());
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Various Artists', 'duration_ms' => self::hours(12.57)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([false, null, []], [$result['matched'], $result['how'], $result['changed']]);
        $this->assertNull($audiobook->fresh()->series);
    }

    public function test_no_work_fill_for_an_audiobook_in_another_language(): void
    {
        $this->fakeStores($this->dulgath());
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57), 'language' => 'de']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([true, false, null, []], [$result['asked'], $result['matched'], $result['how'], $result['changed']]);
        $audiobook->refresh();
        $this->assertSame([null, null, 'de'], [$audiobook->series, $audiobook->description, $audiobook->language]);
        // Nor is the English book a reason to ask the other stores.
        Http::assertNotSent(self::asked('uk'));
        Http::assertNotSent(self::asked('au'));
    }

    public function test_a_graphicaudio_release_is_found_by_the_title_after_its_number_and_the_author_in_brackets(): void
    {
        // "The Legends Of The First Empire [04] Age Of Legend [01]" by "GraphicAudio [Michael J.Sullivan]", 5.65 h:
        // one part of a dramatization Audible does not sell; the book is "Age of Legend", 14.57 h.
        $book = self::product('1490656243', 'Age of Legend', 'Book Four of The Legends of the First Empire', ['Michael J. Sullivan'], 874,
            ['series' => [['title' => 'Legends of the First Empire', 'sequence' => '4']]]);
        $this->fakeStores(['us' => ['Age Of Legend' => [$book]], 'uk' => ['Age Of Legend' => [$book]], 'au' => ['Age Of Legend' => [$book]]]);
        $audiobook = self::audiobook(['title' => 'The Legends Of The First Empire Age Of Legend', 'author' => 'GraphicAudio [Michael J.Sullivan]',
            'duration_ms' => self::hours(5.65), 'source_name' => 'The Legends Of The First Empire [04] Age Of Legend [01]']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([false, false, 'found'], [$result['matched'], $result['recording'], $result['how']]);
        $audiobook->refresh();
        $this->assertSame(['Age of Legend', 'Michael J. Sullivan', 'Legends of the First Empire', 4.0, null],
            [$audiobook->title, $audiobook->author, $audiobook->series, $audiobook->series_index, $audiobook->asin]);
        $this->assertSame('The Legends Of The First Empire Age Of Legend', $audiobook->original_title);
    }

    public function test_another_stores_recording_three_percent_away_is_not_these_files(): void
    {
        // "The Queen of Attolia", 9.07 h: US 9.55 h (Steve West), UK 8.80 h (Owen Findlay), 3.0 % away. Neither.
        $series = ['series' => [['title' => "The Queen's Thief", 'sequence' => '2']]];
        $this->fakeStores([
            'us' => ['The Queen of Attolia' => [self::product('B06XYTRLTW', 'The Queen of Attolia', null, ['Megan Whalen Turner'], 573, $series)]],
            'uk' => ['The Queen of Attolia' => [self::product('B09P45ZNB7', 'The Queen of Attolia', null, ['Megan Whalen Turner'], 528, $series)]],
        ]);
        $audiobook = self::audiobook(['title' => 'The Queen of Attolia', 'author' => 'Megan Whalen Turner', 'duration_ms' => self::hours(9.07)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([false, false, 'exact'], [$result['matched'], $result['recording'], $result['how']]);
        $audiobook->refresh();
        // The book's series all the same; no ASIN, no narrator.
        $this->assertSame([null, null, "The Queen's Thief", 2.0], [$audiobook->asin, $audiobook->narrator, $audiobook->series, $audiobook->series_index]);
        Http::assertSent(self::asked('uk'));
    }

    public function test_another_stores_product_without_a_length_is_not_the_recording(): void
    {
        // The UK store lists the title with no runtime: nothing says it is these files.
        $this->fakeStores([
            'us' => ['Cytonic' => [self::product('B09BS3V92Z', 'Cytonic', 'Skyward, Book 3', ['Brandon Sanderson'], 795)]],
            'uk' => ['Cytonic' => [self::product('1409167402', 'Cytonic', null, ['Brandon Sanderson'], 0, ['runtime_length_min' => null])]],
        ]);
        $audiobook = self::audiobook(['title' => 'Cytonic', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(14.48)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame([false, false], [$result['matched'], $result['recording']]);
        $this->assertNull($audiobook->fresh()->asin);
        Http::assertSent(self::asked('uk'));
    }

    public function test_a_work_product_found_by_a_repaired_title_repairs_it(): void
    {
        // "02 Farilane", 13.0 h: Audible's Farilane is 13.73 h (another recording).
        $this->fakeStores(['us' => ['Farilane' => [self::product('B0BN5ZLYCG', 'Farilane', 'The Rise and Fall, Book 2', ['Michael J. Sullivan'], 824,
            ['series' => [['title' => 'The Rise and Fall', 'sequence' => '2']]])]]]);
        $audiobook = self::audiobook(['title' => '02 Farilane', 'author' => 'Michael J. Sullivan (Rise and Fall)', 'duration_ms' => self::hours(13.0)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['found', false, false], [$result['how'], $result['matched'], $result['recording']]);
        $this->assertSame(['author', 'title', 'series', 'description'], $result['changed']);
        $audiobook->refresh();
        $this->assertSame(['Farilane', '02 Farilane', 'Michael J. Sullivan'], [$audiobook->title, $audiobook->original_title, $audiobook->author]);
        $this->assertSame([null, null], [$audiobook->asin, $audiobook->narrator]);
    }

    public function test_a_work_product_found_by_an_own_title_never_renames(): void
    {
        $this->fakeStores(['us' => ['Death of Dulgath' => $this->dulgath()['us']['The Death of Dulgath']]]);
        $audiobook = self::audiobook(['title' => 'Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57)]);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame('exact', $result['how']);
        $this->assertNotContains('title', $result['changed']);
        $this->assertSame(['Death of Dulgath', null], [$audiobook->fresh()->title, $audiobook->fresh()->original_title]);
    }

    // --- German titles ---------------------------------------------------------

    public function test_starsight_ungekuerzt_is_the_german_recording(): void
    {
        // 13.51 h; the US store lists the English "Starsight" 14.50 h first, then the German 13.43 h.
        $this->fakeStores(['us' => ['Starsight' => [
            self::product('B07THGYLYZ', 'Starsight', 'Skyward, Book 2', ['Brandon Sanderson'], 870),
            self::product('3837148761', 'Starsight - Bis zum Ende der Galaxie', 'Claim the Stars 2', ['Brandon Sanderson'], 806, ['language' => 'german']),
        ]]]);
        $audiobook = self::audiobook(['title' => 'Starsight (ungekürzt)', 'author' => 'Brandon Sanderson', 'duration_ms' => self::hours(13.51), 'language' => 'de']);

        $result = app(AudiobookEnricher::class)->enrich($audiobook);

        $this->assertSame(['loose', true, 'us'], [$result['how'], $result['recording'], $result['region']]);
        $audiobook->refresh();
        $this->assertSame('3837148761', $audiobook->asin);
        $this->assertSame(['Starsight (ungekürzt)', null], [$audiobook->title, $audiobook->original_title], 'Audible\'s in short: kept');
        Http::assertSent(fn(HttpRequest $r) => ($r->data()['title'] ?? null) === 'Starsight');
        Http::assertNotSent(self::asked('uk'));
    }

    public static function germanTitles(): array
    {
        return [
            'ungekürzt' => ['Starsight (ungekürzt)', 'Starsight'],
            'gekürzt' => ['Starsight (gekürzt)', 'Starsight'],
            'capitals and more' => ['Starsight (Ungekürzte Lesung)', 'Starsight'],
            'written ue' => ['Starsight (ungekuerzt)', 'Starsight'],
            'a bare trailing word' => ['Titel ungekürzt', 'Titel'],
            'a bare trailing gekürzt' => ['Titel - Gekürzt', 'Titel'],
            'not at the start' => ['Ungekürzt Leben', 'Ungekürzt Leben'],
        ];
    }

    /** @dataProvider germanTitles */
    #[\PHPUnit\Framework\Attributes\DataProvider('germanTitles')]
    public function test_clean_title_drops_ungekuerzt(string $title, string $clean): void
    {
        $this->assertSame($clean, AudiobookMatcher::cleanTitle($title));
    }

    // --- The command -----------------------------------------------------------

    public function test_audiobooks_enrich_says_another_recording(): void
    {
        $this->fakeStores($this->dulgath());
        $audiobook = self::audiobook(['title' => 'The Death of Dulgath', 'author' => 'Michael J. Sullivan', 'duration_ms' => self::hours(12.57)]);

        $this->artisan('audiobooks:enrich', ['--id' => [$audiobook->id]])
            ->expectsOutputToContain("#{$audiobook->id} The Death of Dulgath: series, description (another recording)")
            ->expectsOutputToContain('1 looked up, 0 found on Audible, 1 in another recording, 1 changed, 0 could not be asked.')
            ->assertSuccessful();
    }

    // --- Settings and schema ---------------------------------------------------

    public function test_the_fallback_regions(): void
    {
        config(['novarr.audiobooks.audible_fallback_regions' => ['UK', 'gb', ' au ', 'mars', 'us', 'au', 'ca']]);
        $this->assertSame(['uk', 'au', 'ca'], Audible::fallbackRegions(), 'home removed, invalid dropped, gb is uk, each once');

        config(['novarr.audiobooks.audible_region' => 'uk', 'novarr.audiobooks.audible_fallback_regions' => 'uk,au']);
        $this->assertSame(['au'], Audible::fallbackRegions());

        config(['novarr.audiobooks.audible_fallback_regions' => []]);
        $this->assertSame([], Audible::fallbackRegions());

        $this->assertSame('au', Audible::storeRegion('AU'));
        $this->assertSame('uk', Audible::storeRegion(null), 'null is the home store');
        $this->assertSame('https://www.audible.co.uk/pd/1409167402', \App\Audiobooks\AudibleCatalogue::storeUrl('1409167402'));
        $this->assertSame('https://www.audible.com.au/pd/B0C3DJP9VN', \App\Audiobooks\AudibleCatalogue::storeUrl('B0C3DJP9VN', 'au'));
    }

    public function test_the_store_column_exists(): void
    {
        $this->assertTrue(Schema::hasColumn('audiobooks', 'audible_region'));
        $audiobook = self::audiobook(['title' => 'Cytonic', 'audible_region' => 'uk']);
        $this->assertSame('uk', $audiobook->fresh()->audible_region);
    }
}
