<?php

namespace Tests\Feature;

use App\ChapterPage;
use App\Console\Commands\NovelScraper;
use App\Console\Commands\RehomeDeadSeries;
use App\Group;
use App\MangaAlternate;
use App\MangaAlternateSearch;
use App\Novel;
use App\NovelChapter;
use App\Scraping\Fetcher;
use App\Scraping\MangaFallback;
use App\Scraping\SeriesRehome;
use App\Services\NovelHealth;
use App\Sources\SuwayomiSource;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeFetcher;
use Tests\TestCase;

/**
 * Re-homing a manga or comic whose series address died
 * (App\Scraping\SeriesRehome, manga:rehome) against a fake Suwayomi server
 * (as MangaFallbackTest): the dead address answers its chapter list with
 * Suwayomi's "HTTP error 404"; searches, chapter lists and stored titles
 * come from $this->server. MangaDex (direct) answers every search with
 * nothing.
 */
class SeriesRehomeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'http://192.168.1.37:4567';
    private const GQL = self::BASE . '/api/graphql';

    // Suwayomi sources: the series' own (MangaFire), and three others.
    private const FIRE = '100';
    private const WEEB = '200';
    private const FOX = '300';
    private const PILL = '400';

    /**
     * search[sourceId] = [[mangaId, title], …] (any query) or 'fail';
     * chapters[mangaId] = [numbers…] or 'dead' (Suwayomi's 404 error);
     * titles[mangaId] = the title Suwayomi stores.
     */
    private array $server = ['search' => [], 'chapters' => [], 'titles' => []];

    private FakeFetcher $fetcher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('manga');
        config([
            'novarr.suwayomi.url' => self::BASE,
            'novarr.suwayomi.languages' => ['en'],
            'novarr.suwayomi.exclude_sources' => [],
            'novarr.suwayomi.comic_sources' => [],
            'novarr.mangadex.request_delay_ms' => 0,
            'novarr.requests.source_order' => [],
            'novarr.requests.source_name_preference' => ['MangaDex', 'Weeb Central', 'MangaFox', 'MangaPill'],
            'novarr.requests.source_families' => [],
        ]);

        $group = new Group();
        $group->forceFill(['id' => 9300, 'label' => 'Default', 'url' => self::BASE])->save();

        $this->fetcher = new FakeFetcher(
            [self::GQL => fn(array $body) => $this->answer($body['query'], $body['variables'] ?? [])],
            ['https://api.mangadex.org/manga?' => '{"result":"ok","data":[],"total":0,"limit":40,"offset":0}']
        );
        $this->app->instance(Fetcher::class, $this->fetcher);
    }

    private function answer(string $query, array $v): string|array
    {
        $json = fn(array $data) => json_encode(['data' => $data]);

        switch ($query) {
            case SuwayomiSource::QUERY_SOURCES:
                $nodes = [];
                foreach ([self::FIRE => 'MangaFire', self::WEEB => 'Weeb Central', self::FOX => 'MangaFox', self::PILL => 'MangaPill'] as $id => $name) {
                    $nodes[] = ['id' => (string) $id, 'name' => $name, 'lang' => 'en', 'isNsfw' => false, 'supportsLatest' => true];
                }
                return $json(['sources' => ['nodes' => $nodes]]);

            case SuwayomiSource::QUERY_MANGA_TITLE:
                $title = $this->server['titles'][$v['id']] ?? null;
                return $json(['manga' => $title === null ? null : ['title' => $title]]);

            case SuwayomiSource::MUTATION_FETCH_SOURCE_MANGA:
                $source = $v['input']['source'];
                if (($this->server['search'][$source] ?? null) === 'fail') {
                    return FakeFetcher::fail('exception', null);
                }
                $mangas = array_map(fn($m) => ['id' => $m[0], 'title' => $m[1], 'url' => '/x', 'thumbnailUrl' => '', 'inLibrary' => false,
                    'status' => 'ONGOING', 'author' => null, 'genre' => [], 'description' => null], $this->server['search'][$source] ?? []);
                return $json(['fetchSourceManga' => ['hasNextPage' => false, 'mangas' => $mangas]]);

            case SuwayomiSource::MUTATION_FETCH_CHAPTERS:
                $id = $v['input']['mangaId'];
                $list = $this->server['chapters'][$id] ?? 'dead';
                if ($list === 'dead') {
                    return json_encode(['errors' => [['message' => 'HTTP error 404']], 'data' => null]);
                }
                $chapters = [];
                foreach (array_values($list) as $i => $n) {
                    $order = $i + 1;
                    $chapters[] = ['id' => $id * 10000 + $order, 'name' => "Chapter {$n}", 'chapterNumber' => $n,
                        'sourceOrder' => $order, 'scanlator' => 'Group', 'uploadDate' => (string) (1700000000000 + $i)];
                }
                return $json(['fetchChapters' => ['chapters' => $chapters]]);
        }

        throw new \RuntimeException("unrouted GraphQL query: {$query}");
    }

    /** The own site answers with 8 series of other titles, each with a short chapter list. */
    private function ownSiteHasOnlyOtherTitles(): void
    {
        $this->server['search'][self::FIRE] = array_map(fn($i) => [10 + $i, "Other {$i}"], range(1, 8));
        foreach (range(1, 8) as $i) {
            $this->server['chapters'][10 + $i] = range(1, 5);
        }
    }

    /** The Suwayomi sources searched, each once, in order. */
    private function searchedSources(): array
    {
        return array_values(array_unique(array_map(fn($c) => (string) $c['body']['variables']['input']['source'], $this->calls(SuwayomiSource::MUTATION_FETCH_SOURCE_MANGA))));
    }

    /** The series whose chapter lists were fetched, in order. */
    private function fetchedLists(): array
    {
        return array_map(fn($c) => $c['body']['variables']['input']['mangaId'], $this->calls(SuwayomiSource::MUTATION_FETCH_CHAPTERS));
    }

    private function calls(string $query): array
    {
        return array_values(array_filter($this->fetcher->calls, fn($c) => $c['method'] === 'post_json_for_json' && $c['body']['query'] === $query));
    }

    // ---- Library -------------------------------------------------------------------

    /** A series whose address died: its TOC came back empty twice. */
    private function deadSeries(string $name, int $mangaId, array $attributes = [], string $sourceRef = self::FIRE): Novel
    {
        $novel = Novel::create(['name' => $name, 'status' => 0, 'group_id' => 9300, 'translator_url' => self::BASE . "/manga/{$mangaId}"]);
        $novel->forceFill([
            'medium' => 'manga',
            'source_ref' => $sourceRef,
            'toc_failures' => 2,
            'last_toc_issue' => NovelScraper::EMPTY_TOC_ISSUE,
            'last_toc_count' => 999,
            'toc_fingerprint' => 'old',
            'toc_full_walk_at' => now()->subDay(),
        ])->forceFill($attributes)->save();

        return $novel->fresh();
    }

    /**
     * Downloaded chapters 1..$count at the old address (bulk: a large series
     * stays quick), each with two page rows and files. Returns ids by number.
     */
    private function downloaded(Novel $novel, int $count, int $from = 1): array
    {
        $mangaId = SuwayomiSource::mangaId($novel->translator_url);
        $now = now()->format('Y-m-d H:i:s');
        $rows = [];
        for ($n = $from; $n < $from + $count; $n++) {
            $rows[] = ['novel_id' => $novel->id, 'chapter' => $n, 'number' => $n, 'part' => 0, 'sort_key' => $n, 'label' => "Chapter {$n}",
                'url' => self::BASE . "/manga/{$mangaId}/chapter/{$n}", 'status' => 1, 'page_count' => 2, 'download_date' => $now,
                'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            NovelChapter::insert($chunk);
        }
        $ids = NovelChapter::where('novel_id', $novel->id)->pluck('id', 'chapter')->mapWithKeys(fn($id, $n) => [(int) $n => (int) $id])->all();
        $ids = array_intersect_key($ids, array_flip(range($from, $from + $count - 1)));

        $pages = [];
        foreach ($ids as $id) {
            foreach ([1, 2] as $page) {
                $path = ChapterPage::chapterDirectory($novel->id, $id) . '/' . ChapterPage::fileName($page, 'png');
                Storage::disk('manga')->put($path, 'png');
                $pages[] = ['novel_chapter_id' => $id, 'page' => $page, 'path' => $path, 'mime' => 'image/png', 'bytes' => 3, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        foreach (array_chunk($pages, 200) as $chunk) {
            ChapterPage::insert($chunk);
        }

        return $ids;
    }

    private function rehome(array $options = []): array
    {
        return app(SeriesRehome::class)->run($options['novel'] ?? null, $options['dry'] ?? false);
    }

    /** Every downloaded row still downloaded with its pages and files. */
    private function assertKeptDownloaded(Novel $novel, array $ids): void
    {
        $rows = NovelChapter::whereIn('id', $ids)->get();
        $this->assertCount(count($ids), $rows);
        foreach ($rows as $row) {
            $this->assertSame(1, (int) $row->status, "chapter {$row->chapter} keeps its status");
            $this->assertSame(2, (int) $row->page_count, "chapter {$row->chapter} keeps its page count");
        }
        $this->assertSame(2 * count($ids), ChapterPage::whereIn('novel_chapter_id', $ids)->count(), 'no page row purged');
        foreach ($ids as $id) {
            $this->assertTrue(Storage::disk('manga')->exists(ChapterPage::chapterDirectory($novel->id, $id) . '/001.png'));
        }
    }

    // ---- Moves ------------------------------------------------------------------------

    public function testASeriesMovesToItsNewAddressOnTheSameSourceAndKeepsItsDownloads(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 3);
        (new MangaAlternate())->forceFill(['novel_id' => $novel->id, 'source_key' => 'suwayomi:' . self::WEEB, 'source_name' => 'Weeb Central',
            'series_url' => self::BASE . '/manga/77', 'title' => 'Naruto', 'rank' => 0, 'chapter_count' => 3])->save();
        (new MangaAlternateSearch())->forceFill(['novel_id' => $novel->id, 'source_titles' => ['Naruto'], 'cycle_started_at' => now()])->save();
        $this->server['search'][self::FIRE] = [[3, 'Naruto Pilot'], [2, 'Naruto'], [1, 'Naruto']];
        $this->server['chapters'][2] = [1, 2, 3, 4];

        $stats = $this->rehome();

        $this->assertSame(1, $stats['moved']);
        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/2', $novel->translator_url);
        $this->assertSame(self::FIRE, $novel->source_ref);
        $this->assertSame(self::BASE . '/manga/1', $novel->rehomed_from);
        $this->assertNotNull($novel->rehomed_at);
        $this->assertSame('Moved from MangaFire to MangaFire (new address) on ' . MangaFallback::dateText(now()), $novel->rehomed_note);
        // TOC health: healthy, the new list the baseline, a full walk next.
        $this->assertSame(0, $novel->toc_failures);
        $this->assertNull($novel->last_toc_issue);
        $this->assertSame(4, $novel->last_toc_count);
        $this->assertNull($novel->toc_fingerprint);
        $this->assertNull($novel->toc_full_walk_at);

        // The rows point at the new address; nothing was reset; chapter 4 is new.
        $this->assertKeptDownloaded($novel, $ids);
        foreach ([1, 2, 3] as $n) {
            $this->assertSame(self::BASE . "/manga/2/chapter/{$n}", NovelChapter::find($ids[$n])->url);
        }
        $new = NovelChapter::where('novel_id', $novel->id)->where('chapter', 4)->first();
        $this->assertSame(0, (int) $new->status);
        $this->assertSame(self::BASE . '/manga/2/chapter/4', $new->url);
        $this->assertSame(4, NovelChapter::where('novel_id', $novel->id)->count());

        // The fallback searches afresh.
        $this->assertSame(0, MangaAlternate::count());
        $this->assertSame(0, MangaAlternateSearch::count());
        // One chapter list fetched for the candidate (the dead one and the pilot never).
        $this->assertSame([2], array_map(fn($c) => $c['body']['variables']['input']['mangaId'], $this->calls(SuwayomiSource::MUTATION_FETCH_CHAPTERS)));

        // The series page says so; it is no longer a candidate.
        $this->get(route('novels.show', $novel->id))->assertOk()->assertSee('Moved from MangaFire to MangaFire (new address)');
        $this->assertSame(0, SeriesRehome::candidatesQuery()->count());
    }

    public function testALargeSeriesMovesWithoutAnyChapterBeingReset(): void
    {
        $novel = $this->deadSeries('One Piece', 1);
        $ids = $this->downloaded($novel, 260);
        $this->server['search'][self::FIRE] = [[2, 'One Piece']];
        $this->server['chapters'][2] = range(1, 262);

        $this->assertSame(1, $this->rehome()['moved']);

        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame(260, NovelChapter::whereIn('id', $ids)->where('url', 'like', self::BASE . '/manga/2/chapter/%')->count());
        $this->assertSame(2, NovelChapter::where('novel_id', $novel->id)->where('status', 0)->count(), 'only the two new chapters wait for a download');
    }

    public function testRowsTheNewListLacksKeepTheirUrlAndState(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 40);
        // The new list has 39 of the 40 (97.5%) and goes further.
        $this->server['search'][self::FIRE] = [[2, 'Naruto']];
        $this->server['chapters'][2] = array_merge(range(1, 19), range(21, 41));

        $this->assertSame(1, $this->rehome()['moved']);

        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame(self::BASE . '/manga/1/chapter/20', NovelChapter::find($ids[20])->url);
    }

    public function testAChapterZeroMovesOnlyWhenEachSideHasExactlyOne(): void
    {
        $novel = $this->deadSeries('Solo Leveling', 1);
        $ids = $this->downloaded($novel, 3);
        $zero = $this->downloaded($novel, 1, 0)[0];
        $this->server['search'][self::FIRE] = [[2, 'Solo Leveling']];
        $this->server['chapters'][2] = [0, 1, 2, 3];

        $this->assertSame(1, $this->rehome()['moved']);

        $this->assertKeptDownloaded($novel, array_merge($ids, [$zero]));
        $this->assertSame(self::BASE . '/manga/2/chapter/1', NovelChapter::find($zero)->url, 'the prologue is the first in source order');
        $this->assertSame(4, NovelChapter::where('novel_id', $novel->id)->count(), 'no second chapter 0');
    }

    public function testTheOwnSiteUnderAnotherTitleIsFoundByItsChapterList(): void
    {
        $novel = $this->deadSeries("JoJo's Bizarre Adventure Part 5: Golden Wind", 1);
        $this->server['titles'][1] = "JoJo's Bizarre Adventure Part 5 - Giorno Giovanna: Golden Heritage";
        $ids = $this->downloaded($novel, 40);
        $this->server['search'][self::FIRE] = [[5, 'JoJo no Kimyou na Bouken Part 5: Ougon no Kaze'], [6, 'JoJo no Kimyou na Bouken: JoJolion'], [7, 'JoJo Part 4']];
        $this->server['chapters'][5] = range(1, 40);
        $this->server['chapters'][6] = range(1, 120);   // has ours, but far more besides
        $this->server['chapters'][7] = range(1, 20);    // too few

        $this->assertSame(1, $this->rehome()['moved']);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/5', $novel->translator_url);
        $this->assertKeptDownloaded($novel, $ids);
        // The dead address's stored title was searched besides the name.
        $queries = array_map(fn($c) => $c['body']['variables']['input']['query'], $this->calls(SuwayomiSource::MUTATION_FETCH_SOURCE_MANGA));
        $this->assertContains("JoJo's Bizarre Adventure Part 5 - Giorno Giovanna: Golden Heritage", $queries);
    }

    public function testTwoSeriesWithTheSameChapterListAreAmbiguousAndNoneIsTaken(): void
    {
        $novel = $this->deadSeries('Golden Wind', 1);
        $this->downloaded($novel, 40);
        $this->server['search'][self::FIRE] = [[5, 'Ougon no Kaze'], [6, 'Vento Aureo']];
        $this->server['chapters'][5] = range(1, 40);
        $this->server['chapters'][6] = range(1, 40);

        $stats = $this->rehome();

        $this->assertSame(0, $stats['moved']);
        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/1', $novel->translator_url);
        $this->assertNotNull($novel->rehome_checked_at);
    }

    public function testAShortSeriesIsNeverMatchedByItsChapterListAlone(): void
    {
        $novel = $this->deadSeries('Golden Wind', 1);
        $this->downloaded($novel, 29);
        $this->server['search'][self::FIRE] = [[5, 'Ougon no Kaze']];
        $this->server['chapters'][5] = range(1, 29);

        $this->assertSame(0, $this->rehome()['moved']);
    }

    public function testAnotherSourceIsUsedWhenTheOwnSourceHasNothingAndOnlyByTitle(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 40);
        $this->server['search'][self::FIRE] = [];
        // Weeb Central has the same chapter list under another title: not taken
        // (only the own site may match by chapter list); MangaFox has the title.
        $this->server['search'][self::WEEB] = [[21, 'Naruto Shippuden Edition']];
        $this->server['chapters'][21] = range(1, 40);
        $this->server['search'][self::FOX] = [[31, 'Naruto']];
        $this->server['chapters'][31] = range(1, 42);

        $this->assertSame(1, $this->rehome()['moved']);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/31', $novel->translator_url);
        $this->assertSame(self::FOX, $novel->source_ref);
        $this->assertSame('Moved from MangaFire to MangaFox on ' . MangaFallback::dateText(now()), $novel->rehomed_note);
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame([31], array_map(fn($c) => $c['body']['variables']['input']['mangaId'], $this->calls(SuwayomiSource::MUTATION_FETCH_CHAPTERS)));
    }

    public function testACandidateMissingChaptersIsRefused(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 40);
        // 37 of 40 (92.5%): too few.
        $this->server['search'][self::FIRE] = [[2, 'Naruto']];
        $this->server['chapters'][2] = range(1, 37);
        // Every number but not the last one: its highest is below ours.
        $this->server['search'][self::WEEB] = [[21, 'Naruto']];
        $this->server['chapters'][21] = array_merge(range(1, 39), [39.5]);
        // An empty list.
        $this->server['search'][self::FOX] = [[31, 'Naruto']];
        $this->server['chapters'][31] = [];

        $this->assertSame(0, $this->rehome()['moved']);
        $this->assertSame(self::BASE . '/manga/1', $novel->fresh()->translator_url);
    }

    public function testAComicKeepsTheYearRule(): void
    {
        config(['novarr.suwayomi.comic_sources' => ['MangaFire', 'MangaPill']]);
        $novel = $this->deadSeries('Angel', 1, ['medium' => 'comic', 'start_year' => 1999]);
        $ids = $this->downloaded($novel, 40);
        // Another run of the same name on the own site, even with the same list: not it.
        $this->server['search'][self::FIRE] = [[41, 'Angel (2011)']];
        $this->server['chapters'][41] = range(1, 40);
        $this->server['search'][self::PILL] = [[42, 'Angel (2011)'], [43, 'Angel (1999)']];
        $this->server['chapters'][42] = range(1, 40);
        $this->server['chapters'][43] = range(1, 40);

        $this->assertSame(1, $this->rehome()['moved']);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/43', $novel->translator_url);
        $this->assertSame('comic', $novel->medium);
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame([43], array_map(fn($c) => $c['body']['variables']['input']['mangaId'], $this->calls(SuwayomiSource::MUTATION_FETCH_CHAPTERS)));
    }

    public function testAtMostFiveChapterListsAreFetchedOnTheOwnSite(): void
    {
        $novel = $this->deadSeries('Golden Wind', 1);
        $this->downloaded($novel, 40);
        $this->ownSiteHasOnlyOtherTitles();

        $this->assertSame(0, $this->rehome()['moved']);
        $this->assertCount(SeriesRehome::MAX_TOCS, $this->calls(SuwayomiSource::MUTATION_FETCH_CHAPTERS));
    }

    public function testTheOwnSitesOtherTitlesDoNotUseUpTheOtherSourcesChapterLists(): void
    {
        $novel = $this->deadSeries('Kingdom', 1);
        $ids = $this->downloaded($novel, 40);
        $this->ownSiteHasOnlyOtherTitles();
        $this->server['search'][self::WEEB] = [[21, 'Kingdom']];
        $this->server['chapters'][21] = range(1, 42);

        $this->assertSame(1, $this->rehome()['moved']);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/21', $novel->translator_url);
        $this->assertSame(self::WEEB, $novel->source_ref);
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertCount(SeriesRehome::MAX_TOCS + 1, $this->fetchedLists());
    }

    public function testTheOtherSourcesShareOneBudgetOfTheirOwn(): void
    {
        $novel = $this->deadSeries('Kingdom', 1);
        $this->downloaded($novel, 40);
        $this->ownSiteHasOnlyOtherTitles();
        // As many exact hits per source as are ever read, none with our chapters.
        foreach ([self::WEEB => 200, self::FOX => 300, self::PILL => 400] as $source => $first) {
            foreach (range(1, MangaFallback::MAX_EXACT_TOCS) as $i) {
                $this->server['search'][$source][] = [$first + $i, 'Kingdom'];
                $this->server['chapters'][$first + $i] = range(1, 5);
            }
        }

        $this->assertSame(0, $this->rehome()['moved']);

        $this->assertSame(self::BASE . '/manga/1', $novel->fresh()->translator_url);
        $this->assertCount(2 * SeriesRehome::MAX_TOCS, $this->fetchedLists());
    }

    // ---- Nothing found -------------------------------------------------------------------

    public function testNothingFoundIsStampedAndShownUnderNeedsAttention(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 3);

        $stats = $this->rehome();

        $this->assertSame(['novels' => 1, 'moved' => 0, 'not_found' => 1], $stats);
        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/1', $novel->translator_url);
        $this->assertNotNull($novel->rehome_checked_at);
        $this->assertNull($novel->rehomed_at);
        $this->assertSame(2, $novel->toc_failures, 'nothing else changes');
        $this->assertKeptDownloaded($novel, $ids);
        // MangaDex, Weeb Central, MangaFox, MangaPill.
        $note = 'Not found at a new address on MangaFire or on 4 other sources. Novarr looks again on ' . MangaFallback::dateText(now()->addDays(7)) . '.';
        $this->assertSame($note, $novel->rehome_note);

        $row = collect(app(NovelHealth::class)->needingAttention())->firstWhere('id', $novel->id);
        $this->assertSame(NovelScraper::EMPTY_TOC_ISSUE, $row['reason']);
        $this->assertSame($note, $row['note']);
        Cache::flush();
        $this->get(route('health.index'))->assertOk()->assertSee('data-rehome-note', false)->assertSee($note);

        // Not looked up again before the week is over; then it is.
        $calls = count($this->fetcher->calls);
        $this->assertSame(0, $this->rehome()['novels']);
        $this->assertCount($calls, $this->fetcher->calls);
        Carbon::setTestNow(now()->addDays(7)->addMinute());
        try {
            $this->assertSame(1, $this->rehome()['novels']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testTheOwnSourceBeingDownStampsNothing(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 3);
        $this->server['search'] = [self::FIRE => 'fail', self::WEEB => 'fail', self::FOX => 'fail', self::PILL => 'fail'];

        $this->rehome();

        $this->assertNull($novel->fresh()->rehome_checked_at);
    }

    // ---- Candidates ---------------------------------------------------------------------

    public function testOnlyADeadAddressOfAMangaOrComicQualifies(): void
    {
        $dead = $this->deadSeries('Dead', 1);
        $this->deadSeries('Novel', 2, ['medium' => 'novel']);
        $this->deadSeries('Book', 3, ['medium' => 'book']);
        $this->deadSeries('Shrink', 4, ['last_toc_issue' => 'TOC shrank from 100 to 50']);
        $this->deadSeries('Partial', 5, ['last_toc_issue' => 'TOC was partial: a page failed to load, only 3 entries read']);
        $this->deadSeries('Once', 6, ['toc_failures' => 1]);
        $this->deadSeries('Paused', 7, ['paused_at' => now()]);
        $this->deadSeries('Checked', 8, ['rehome_checked_at' => now()->subDays(2)]);
        $this->deadSeries('Done', 9, ['status' => 1]);
        $old = $this->deadSeries('Checked long ago', 10, ['rehome_checked_at' => now()->subDays(8)]);

        $this->assertSame([$dead->id, $old->id], SeriesRehome::candidatesQuery()->pluck('id')->map(fn($id) => (int) $id)->all());
    }

    public function testTextNovelsAreNeverRehomed(): void
    {
        $novel = $this->deadSeries('Shadow Slave', 1, ['medium' => 'novel']);
        $this->server['search'][self::FIRE] = [[2, 'Shadow Slave']];
        $this->server['chapters'][2] = [1, 2, 3];

        $this->assertSame(0, $this->rehome(['novel' => $novel->id])['novels']);
        $this->assertSame([], $this->fetcher->calls);
        $this->assertSame(self::BASE . '/manga/1', $novel->fresh()->translator_url);
    }

    // ---- The command -------------------------------------------------------------------

    public function testADryRunSaysWhatItWouldMoveAndChangesNothing(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 3);
        $other = $this->deadSeries('Nowhere', 9);
        $this->server['search'][self::FIRE] = [[2, 'Naruto']];
        $this->server['chapters'][2] = [1, 2, 3];
        $before = DB::table('novels')->orderBy('id')->get()->toArray();
        $rows = DB::table('novel_chapters')->orderBy('id')->get()->toArray();

        $this->artisan('manga:rehome --dry-run')
            ->expectsOutputToContain('Naruto: would move from ' . self::BASE . '/manga/1 (MangaFire) to ' . self::BASE . '/manga/2 (MangaFire (new address)')
            ->expectsOutputToContain('Nowhere: nothing to move to.')
            ->expectsOutputToContain('1 series would be moved of 2 looked up')
            ->assertExitCode(0);

        $this->assertEquals($before, DB::table('novels')->orderBy('id')->get()->toArray());
        $this->assertEquals($rows, DB::table('novel_chapters')->orderBy('id')->get()->toArray());
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertNull($other->fresh()->rehome_checked_at);
    }

    /** Weeb Central (21) and MangaFox (31) both carry the series. */
    private function twoSourcesCarry(string $title): void
    {
        $this->server['search'][self::WEEB] = [[21, $title]];
        $this->server['chapters'][21] = range(1, 40);
        $this->server['search'][self::FOX] = [[31, $title]];
        $this->server['chapters'][31] = range(1, 40);
    }

    public function testANamedSourceIsTheOnlyOneLookedAt(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Naruto');

        $this->artisan("manga:rehome --novel={$novel->id} --source=mangafox")
            ->expectsOutputToContain('Moved 1 series of 1 looked up')
            ->assertExitCode(0);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/31', $novel->translator_url);
        $this->assertSame(self::FOX, $novel->source_ref);
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame([self::FOX], $this->searchedSources());
        $this->assertSame([31], $this->fetchedLists());
    }

    public function testASourceCanBeNamedByItsKey(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Naruto');

        $this->artisan("manga:rehome --novel={$novel->id} --source=" . SuwayomiSource::LANE_PREFIX . self::FOX)->assertExitCode(0);

        $this->assertSame(self::BASE . '/manga/31', $novel->fresh()->translator_url);
        $this->assertSame([self::FOX], $this->searchedSources());
    }

    public function testTheOwnSourceCanBeNamedAndKeepsItsChapterListRule(): void
    {
        $novel = $this->deadSeries('Golden Wind', 1);
        $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Golden Wind');
        $this->server['search'][self::FIRE] = [[5, 'Ougon no Kaze']];
        $this->server['chapters'][5] = range(1, 40);

        $this->artisan("manga:rehome --novel={$novel->id} --source=MangaFire")->assertExitCode(0);

        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/5', $novel->translator_url);
        $this->assertStringContainsString('MangaFire (new address)', $novel->rehomed_note);
        $this->assertSame([self::FIRE], $this->searchedSources());
    }

    public function testANamedSourceWithoutTheChaptersMovesAndStampsNothing(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Naruto');
        $this->server['chapters'][31] = range(1, 5);

        $this->artisan("manga:rehome --novel={$novel->id} --source=MangaFox")
            ->expectsOutputToContain('nothing to move to on MangaFox')
            ->assertExitCode(0);

        $this->assertNothingSaved($novel);
        $this->assertSame([31], $this->fetchedLists());
    }

    public function testANamedSourceStampsNothingWhenItIsDownOrTheSeriesHasNoChapters(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->artisan("manga:rehome --novel={$novel->id} --source=MangaFox")
            ->expectsOutputToContain('no numbered chapters')
            ->assertExitCode(0);
        $this->assertNothingSaved($novel);
        $this->assertSame([], $this->searchedSources());

        $this->downloaded($novel, 3);
        $this->server['search'][self::FOX] = 'fail';
        $this->artisan("manga:rehome --novel={$novel->id} --source=MangaFox")
            ->expectsOutputToContain('MangaFox: could not be searched.')
            ->assertExitCode(0);
        $this->assertNothingSaved($novel);
    }

    public function testAnUnknownSourceNameListsTheInstalledOnes(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Naruto');

        $this->artisan("manga:rehome --novel={$novel->id} --source=Nope")
            ->expectsOutputToContain('Naruto: no installed source is called "Nope". Installed: MangaFire, MangaDex, Weeb Central, MangaFox, MangaPill.')
            ->assertExitCode(0);

        $this->assertNothingSaved($novel);
        $this->assertSame([], $this->searchedSources());
        $this->assertSame([], $this->fetchedLists());
    }

    public function testASourceWithoutASeriesIsRefused(): void
    {
        $this->deadSeries('Naruto', 1);

        $this->artisan('manga:rehome --source=MangaFox')->expectsOutputToContain('--source needs --novel')->assertExitCode(1);

        $this->assertSame([], $this->fetcher->calls);
    }

    public function testADryRunWithANamedSourceChangesNothing(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $this->downloaded($novel, 40);
        $this->twoSourcesCarry('Naruto');
        $before = DB::table('novels')->orderBy('id')->get()->toArray();
        $rows = DB::table('novel_chapters')->orderBy('id')->get()->toArray();

        $this->artisan("manga:rehome --novel={$novel->id} --source=MangaFox --dry-run")
            ->expectsOutputToContain('Naruto: would move from ' . self::BASE . '/manga/1 (MangaFire) to ' . self::BASE . '/manga/31 (MangaFox')
            ->assertExitCode(0);

        $this->assertEquals($before, DB::table('novels')->orderBy('id')->get()->toArray());
        $this->assertEquals($rows, DB::table('novel_chapters')->orderBy('id')->get()->toArray());
    }

    /** Still at its dead address, and no look-up stamped. */
    private function assertNothingSaved(Novel $novel): void
    {
        $novel->refresh();
        $this->assertSame(self::BASE . '/manga/1', $novel->translator_url);
        $this->assertNull($novel->rehome_checked_at);
        $this->assertNull($novel->rehome_note);
        $this->assertNull($novel->rehomed_at);
    }

    public function testRunsNeverOverlapAndTheSwitchTurnsTheHourlyRunOff(): void
    {
        $this->deadSeries('Naruto', 1);

        $lock = Cache::lock(RehomeDeadSeries::LOCK, 60);
        $this->assertTrue($lock->get());
        $this->artisan('manga:rehome')->expectsOutputToContain('Another manga:rehome run is in progress')->assertExitCode(0);
        $lock->release();
        $this->assertSame([], $this->fetcher->calls);

        config(['novarr.manga.rehome_enabled' => false]);
        $this->artisan('manga:rehome')->expectsOutputToContain('turned off')->assertExitCode(0);
        $this->assertSame([], $this->fetcher->calls);
    }

    public function testItIsScheduledHourly(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn($e) => str_contains((string) $e->command, 'manga:rehome'));
        $this->assertCount(1, $events);
        $this->assertSame('15 * * * *', $events->first()->expression);
    }

    // ---- Pure ---------------------------------------------------------------------------

    public function testTheTocSyncNeverResetsWhenToldSoEvenForAFewRows(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $ids = $this->downloaded($novel, 3);
        $toc = array_map(fn($n) => ['label' => "Chapter {$n}", 'url' => self::BASE . "/manga/2/chapter/{$n}", 'chapter' => (string) $n, 'book' => 0], [1, 2, 3]);
        $scraper = new NovelScraper();
        $scraper->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()));

        $counts = $scraper->syncTableOfContents($novel, $toc, false, true);

        $this->assertSame(3, $counts['updated']);
        $this->assertSame(0, $counts['relocated_mass']);
        $this->assertKeptDownloaded($novel, $ids);
        $this->assertSame(self::BASE . '/manga/2/chapter/1', NovelChapter::find($ids[1])->url);
    }

    public function testTheHealthNoteSaysTheSeriesMovedLately(): void
    {
        $novel = $this->deadSeries('Naruto', 1);
        $novel->forceFill(['rehomed_at' => now()->subDay(), 'rehomed_note' => 'Moved from MangaFire to MangaPill on 29 Nov 2026'])->save();
        $this->downloaded($novel, 1);
        NovelChapter::where('novel_id', $novel->id)->update(['filled_from' => 'MangaDex']);

        $this->assertSame([$novel->id => 'Moved from MangaFire to MangaPill on 29 Nov 2026 · Filled 1 from MangaDex · Looking on other sources'], MangaFallback::healthNotes([$novel->id]));

        $novel->forceFill(['rehomed_at' => now()->subDays(30)])->save();
        $this->assertSame([$novel->id => 'Filled 1 from MangaDex · Looking on other sources'], MangaFallback::healthNotes([$novel->id]));
    }

    public function testTheGateIsPure(): void
    {
        $ours = SeriesRehome::numberKeys(range(1, 40));
        $this->assertSame(['1.000', '2.500'], SeriesRehome::numberKeys([0, '1', 1.0, '2.50', -1, 'x']));

        $this->assertTrue(SeriesRehome::carriesChapters($ours, SeriesRehome::numberKeys(range(1, 40))));
        $this->assertTrue(SeriesRehome::carriesChapters($ours, SeriesRehome::numberKeys(array_merge(range(1, 38), [40]))), '39 of 40');
        $this->assertFalse(SeriesRehome::carriesChapters($ours, SeriesRehome::numberKeys(range(1, 37))), '37 of 40');
        $this->assertFalse(SeriesRehome::carriesChapters($ours, SeriesRehome::numberKeys(range(1, 39))), 'stops before our last');
        $this->assertFalse(SeriesRehome::carriesChapters([], SeriesRehome::numberKeys(range(1, 3))));
        $this->assertFalse(SeriesRehome::carriesChapters($ours, []));

        $this->assertTrue(SeriesRehome::sameChapterList($ours, SeriesRehome::numberKeys(range(1, 50))), '40 of 50 is 80%');
        $this->assertFalse(SeriesRehome::sameChapterList($ours, SeriesRehome::numberKeys(range(1, 51))), 'too many besides');
        $this->assertFalse(SeriesRehome::sameChapterList($ours, SeriesRehome::numberKeys(array_merge(range(1, 38), [40]))), '39 of 40 is under 98%');
        $this->assertFalse(SeriesRehome::sameChapterList(SeriesRehome::numberKeys(range(1, 29)), SeriesRehome::numberKeys(range(1, 29))), 'under 30 chapters');

        $next = Carbon::parse('2026-12-07 10:00', config('app.timezone'));
        $this->assertSame('Not found at a new address on MangaFire or on 1 other source. Novarr looks again on 7 Dec 2026.', SeriesRehome::notFoundMessage('MangaFire', 1, $next));
        $this->assertSame('Not found at a new address on MangaFire. Novarr looks again on 7 Dec 2026.', SeriesRehome::notFoundMessage('MangaFire', 0, $next));
        $this->assertSame('Not found at a new address on 3 other sources. Novarr looks again on 7 Dec 2026.', SeriesRehome::notFoundMessage(null, 3, $next));
    }
}
