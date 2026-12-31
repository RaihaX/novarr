<?php

namespace Tests\Feature;

use App\ChapterPage;
use App\Comics\ComicImporter;
use App\Comics\ComicInbox;
use App\Comics\ComicLibrary;
use App\Comics\ComicName;
use App\Comics\PageExtractor;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Downloads\ComicIssueFinder;
use App\Downloads\ReleaseRanking;
use App\Downloads\WantedList;
use App\Downloads\WantedSearcher;
use App\Novel;
use App\NovelChapter;
use App\Scraping\MangaFallback;
use App\Services\DuplicateSeries;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakePageExtractor;
use Tests\TestCase;

/**
 * Comic issues no reader site can deliver (set aside by the manga fallback),
 * filled from Usenet / torrents: the importer fills the series' own pending
 * rows (App\Comics\ComicImporter), `comics:fill-missing` searches and grabs
 * only releases of the same run (App\Downloads\ComicIssueFinder), and the
 * Health page says what is happening. Prowlarr, NZBGet and Transmission are
 * faked.
 */
class ComicIssueFillTest extends TestCase
{
    use RefreshDatabase;

    /** What the faked Prowlarr answers. */
    private array $prowlarr = [];

    /** What it answers to one query ("Angel 2000"), instead of $prowlarr. */
    private array $answers = [];

    /** Comic Vine's series (search results); none by default. */
    private array $comicVine = [];

    /** @var list<HttpRequest> */
    private array $sent = [];

    private string $page;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('manga');
        Storage::fake('public');
        Mail::fake();
        File::deleteDirectory(dirname(ComicLibrary::inbox()));
        File::ensureDirectoryExists(ComicLibrary::inbox());
        $this->app->instance(PageExtractor::class, new FakePageExtractor());
        $this->page = (string) file_get_contents(base_path('tests/fixtures/mangadex/page.jpg'));
        config([
            'novarr.comics.settle_seconds' => 0,
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.transmission.url' => 'http://transmission.test:9091',
            'novarr.downloads.auto_search' => false,
            'novarr.downloads.auto_grab' => true,
            'novarr.comics.fill_from_downloads' => true,
            'novarr.comics.fill_max_grabs' => 3,
            'novarr.comics.fill_backoff_hours' => [24, 72, 168],
        ]);
        Http::fake(function (HttpRequest $request) {
            $this->sent[] = $request;
            $url = $request->url();
            if (str_starts_with($url, 'http://prowlarr.test/api/v1/search')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $sent);

                return Http::response($this->answers[$sent['query'] ?? ''] ?? $this->prowlarr);
            }
            if ($url === 'http://nzbget.test:6789/jsonrpc') {
                $body = $request->data();

                return Http::response(['version' => '1.1', 'id' => $body['id'], 'result' => $body['method'] === 'append' ? 101 : []]);
            }

            if (str_starts_with($url, 'https://comicvine.gamespot.com/api/search/')) {
                return Http::response(['status_code' => 1, 'error' => 'OK', 'results' => $this->comicVine]);
            }

            // Catalogues: nothing.
            return Http::response(['items' => [], 'docs' => []]);
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(ComicLibrary::inbox()));
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- Fixtures -------------------------------------------------------------------

    /** A comic series from a reader site, with the failure state the fallback left. */
    private function series(string $name, ?int $year = null): Novel
    {
        $novel = Novel::create([
            'name' => $name, 'group_id' => 0, 'status' => 0, 'medium' => Novel::MEDIUM_COMIC,
            'translator_url' => 'http://suwayomi.test/manga/' . crc32($name),
        ]);
        $novel->forceFill(['start_year' => $year, 'scrape_failures' => 3, 'last_scrape_issue' => 'Pages failed'])->save();

        return $novel->fresh();
    }

    /** One issue row: downloaded, or pending and set aside by the fallback. */
    private function issue(Novel $novel, float $number, bool $downloaded = false): NovelChapter
    {
        $text = rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id,
            'chapter' => $text,
            'label' => "#{$text}",
            'url' => $novel->translator_url . '/chapter/' . $text,
            'unique_id' => 'suwayomi:' . crc32($novel->name . $text),
        ]);
        $chapter->forceFill($downloaded
            ? ['status' => 1, 'page_count' => 20, 'download_date' => now()->subMonth()]
            : ['status' => 0, 'attempts' => 3, 'last_failure_reason' => 'partial_pages', 'next_attempt_at' => now()->addDays(7), 'unavailable_until' => now()->addDays(7)]
        )->save();

        return $chapter->fresh();
    }

    private function drop(string $relative, string $bytes): void
    {
        $path = ComicLibrary::inbox() . '/' . $relative;
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, $bytes);
    }

    private function completedGrab(Novel $novel, string $name, string $protocol = 'usenet'): DownloadGrab
    {
        return DownloadGrab::create([
            'kind' => DownloadGrab::KIND_COMIC, 'protocol' => $protocol, 'client' => $protocol === 'usenet' ? 'nzbget' : 'transmission',
            'client_ref' => '9', 'title' => $name, 'status' => DownloadGrab::STATUS_COMPLETED, 'completed_path' => $name,
            'novel_id' => $novel->id, 'progress' => 100,
        ]);
    }

    private function release(string $title, array $extra = []): array
    {
        $protocol = $extra['protocol'] ?? 'usenet';

        return array_merge([
            'guid' => 'guid-' . md5($title . $protocol), 'indexer' => 'NZBgeek', 'protocol' => $protocol, 'title' => $title,
            'size' => 60 * 1024 * 1024, 'age' => 30, 'seeders' => $protocol === 'torrent' ? 10 : null,
            'downloadUrl' => 'http://prowlarr.test/1/download?link=' . md5($title), 'categories' => [['id' => 7030]],
        ], $extra);
    }

    private function fill(array $options = []): \Illuminate\Testing\PendingCommand
    {
        return $this->artisan('comics:fill-missing', $options);
    }

    private function searches(): int
    {
        return count($this->queries());
    }

    /** @return list<string> what Prowlarr was searched for, in order */
    private function queries(): array
    {
        return collect($this->sent)
            ->filter(fn($r) => str_contains($r->url(), '/api/v1/search'))
            ->map(function ($r) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $sent);

                return (string) ($sent['query'] ?? '');
            })
            ->values()->all();
    }

    /** @return list<string> the NZB names sent to NZBGet */
    private function appended(): array
    {
        return collect($this->sent)
            ->filter(fn($r) => $r->url() === 'http://nzbget.test:6789/jsonrpc' && ($r->data()['method'] ?? null) === 'append')
            ->map(fn($r) => $r->data()['params'][0])
            ->values()->all();
    }

    // ---- The importer: fill instead of skip --------------------------------------------

    public function test_a_downloaded_issue_fills_the_pending_row_and_a_downloaded_one_is_still_skipped(): void
    {
        $novel = $this->series('Secret Wars', 2015);
        $zero = $this->issue($novel, 0);
        $one = $this->issue($novel, 1, true);
        $grab = $this->completedGrab($novel, 'Secret Wars 000-001 (2015) (Digital)');
        $this->drop('Secret Wars 000-001 (2015) (Digital)/Secret Wars 000 (2015) (Digital).cbz', 'FAKE:3');
        $this->drop('Secret Wars 000-001 (2015) (Digital)/Secret Wars 001 (2015) (Digital).cbz', 'FAKE:5');

        $counts = app(ComicInbox::class)->scan();

        $this->assertSame(1, $counts['imported']);
        $zero->refresh();
        $this->assertSame(1, (int) $zero->status);
        $this->assertSame(3, (int) $zero->page_count);
        $this->assertSame('Usenet', $zero->filled_from);
        $this->assertNotNull($zero->filled_at);
        $this->assertNotNull($zero->download_date);
        $this->assertNull($zero->unavailable_until);
        $this->assertNull($zero->next_attempt_at);
        $this->assertNull($zero->last_failure_reason);
        $this->assertSame(0, (int) $zero->attempts);
        $this->assertSame('#0', $zero->label, 'its label, number and url stay');
        $this->assertSame($novel->translator_url . '/chapter/0', $zero->url);
        $pages = ChapterPage::where('novel_chapter_id', $zero->id)->orderBy('page')->pluck('path')->all();
        $this->assertSame(["{$novel->id}/{$zero->id}/001.jpg", "{$novel->id}/{$zero->id}/002.jpg", "{$novel->id}/{$zero->id}/003.jpg"], $pages);
        Storage::disk('manga')->assertExists("{$novel->id}/{$zero->id}/003.jpg");

        $one->refresh();
        $this->assertSame(20, (int) $one->page_count, 'the downloaded issue is skipped');
        $this->assertSame(0, ChapterPage::where('novel_chapter_id', $one->id)->count());
        $this->assertSame(2, NovelChapter::where('novel_id', $novel->id)->count(), 'no new row for a number the series has');

        $novel->refresh();
        $this->assertSame(0, (int) $novel->scrape_failures, 'nothing stuck left: the failure state is settled');
        $this->assertNull($novel->last_scrape_issue);
        $this->assertSame(DownloadGrab::STATUS_IMPORTED, $grab->refresh()->status);
    }

    public function test_the_filled_issue_tells_comic_vines_runs_of_the_name_apart(): void
    {
        config(['novarr.comics.comicvine.api_key' => 'cv-key']);
        $volume = fn(int $id, int $year, int $issues, string $publisher) => [
            'id' => $id, 'name' => 'Secret Wars', 'start_year' => (string) $year, 'publisher' => ['name' => $publisher],
            'count_of_issues' => $issues, 'site_detail_url' => "https://comicvine.gamespot.com/secret-wars/4050-{$id}/",
        ];
        // The longer run is the older one: "the most issues" alone picks the wrong series.
        // And a foreign edition of the same year and length is listed before the original.
        $this->comicVine = [$volume(84347, 2015, 9, 'Panini España'), $volume(51453, 1985, 80, 'Marvel UK'), $volume(81833, 2015, 9, 'Marvel')];

        $wars = $this->series('Secret Wars'); // from a reader site: no start year
        $zero = $this->issue($wars, 0);
        $this->completedGrab($wars, 'Secret Wars 000 - FCBD (2015) (digital)');
        $this->drop('Secret Wars 000 - FCBD (2015) (digital)/Secret Wars 000 - FCBD (2015) (digital).cbz', 'FAKE:3');
        app(ComicInbox::class)->scan();

        // #0 dated 2015 rules out the 1985 run, but the original and its Spanish
        // edition (same year, same length) cannot be told apart: the owner chooses
        // (App\Comics\ComicIdentity). Before, the lower Comic Vine id was taken.
        $this->assertSame(1, (int) $zero->refresh()->status);
        $wars->refresh();
        $this->assertNull($wars->comicvine_id);
        $this->assertSame(\App\Comics\ComicIdentity::AMBIGUOUS, $wars->comicvine_status);
        $this->assertSame([84347, 81833, 51453], array_map(fn($c) => (int) $c['id'], $wars->comicvine_candidates), 'the 1985 run last: contradicted');
        $this->assertNull($wars->publisher, 'nothing filled while it is ambiguous');

        // Its publisher named among its tags tells them apart.
        $wars->tags()->attach(\App\Tag::create(['name' => 'Marvel'])->id);
        app(\App\Comics\ComicMetadata::class)->fill($wars->refresh(), null, null, false, null, true, ['year' => 2015, 'number' => 0.0]);
        $wars->refresh();
        $this->assertSame('81833', $wars->comicvine_id, 'the original, not its Spanish edition');
        $this->assertSame(\App\Comics\ComicIdentity::IDENTIFIED, $wars->comicvine_status);
        $this->assertSame(2015, (int) $wars->start_year);
        $this->assertSame('Marvel', $wars->publisher);
        $this->assertSame(9, $wars->comicvine_issues);

        // Two runs of the name and neither can carry the issue: no guess.
        $metadata = app(\App\Comics\ComicMetadata::class);
        $other = $this->series('Secret Wars');
        $this->assertNull($metadata->match($other, ['year' => 2002, 'number' => 3.0]));
        // Deliberately changed: several runs left (the two 2015 ones, or all three
        // with nothing to go by) is no longer settled by "the most issues" or the lower id.
        $this->assertNull($metadata->match($other, ['year' => 2016, 'number' => 8.0]), '#8 dated 2016 fits both 2015 runs');
        $this->assertNull($metadata->match($other), 'nothing to go by: ambiguous');
        $other->forceFill(['start_year' => 1985])->save();
        $this->assertSame(51453, (int) $metadata->match($other)['id'], 'the start year known and one run of it: identified');
    }

    public function test_a_grab_bound_to_the_series_fills_only_the_rows_of_its_numbers(): void
    {
        $novel = $this->series('Dune', 1984);
        [$first, $second, $third] = [$this->issue($novel, 1), $this->issue($novel, 2), $this->issue($novel, 3)];
        $this->completedGrab($novel, 'Dune (1984) issues', 'torrent');
        $this->drop('Dune (1984) issues/Dune 002 (1984).cbz', 'FAKE:2');
        $this->drop('Dune (1984) issues/Dune 004 (1984).cbz', 'FAKE:2');

        app(ComicInbox::class)->scan();

        $this->assertSame(1, (int) $second->refresh()->status);
        $this->assertSame('Torrent', $second->filled_from);
        $this->assertSame(0, (int) $first->refresh()->status, 'not its number: still pending');
        $this->assertSame(0, (int) $third->refresh()->status);
        $this->assertNotNull($first->unavailable_until);
        $new = NovelChapter::where('novel_id', $novel->id)->where('chapter', 4)->sole();
        $this->assertSame('comic:i:4', $new->unique_id, 'a number the series lacks is added as today');
        $this->assertNull($new->filled_from);
        $novel->refresh();
        $this->assertSame(0, (int) $novel->scrape_failures, 'only set-aside issues are left: settled');
        $this->assertStringContainsString('2 chapters are not available from any source right now (1, 3)', (string) $novel->last_scrape_issue);
    }

    // ---- Imported issues and the reader site's own list ---------------------------------

    /** The reader site's list: "#n" for each number, at its own addresses. */
    private function syncSite(Novel $novel, array $numbers, string $path = '/chapter/'): array
    {
        $command = new \App\Console\Commands\NovelScraper();
        $command->setLaravel($this->app);
        $command->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput()));

        return $command->syncTableOfContents($novel->fresh(), array_map(
            fn($n) => ['label' => "Chapter {$n}", 'url' => 'https://comics.example.com/' . $novel->id . $path . $n, 'chapter' => (string) $n, 'book' => 0],
            $numbers
        ));
    }

    public function test_an_imported_issue_the_site_lists_later_is_left_exactly_as_it_is(): void
    {
        $novel = $this->series('Saga');
        $this->syncSite($novel, range(1, 10));
        $this->drop('Saga 011.cbz', 'FAKE:4');
        app(ComicInbox::class)->scan();
        $issue = NovelChapter::where('novel_id', $novel->id)->where('unique_id', 'comic:i:11')->sole();
        $before = $issue->only(['url', 'unique_id', 'label', 'status', 'page_count', 'chapter']);
        $this->assertSame([true, 4], [$before['status'], $before['page_count']]);

        foreach ([1, 2] as $run) {
            $counts = $this->syncSite($novel, range(1, 11));

            $this->assertSame(0, $counts['created'], "run {$run}: no second row to download #11 into");
            $this->assertSame($before, $issue->refresh()->only(array_keys($before)));
            $this->assertNotNull($issue->last_seen_in_toc_at);
            $this->assertSame(4, ChapterPage::where('novel_chapter_id', $issue->id)->count());
            $this->assertCount(4, Storage::disk('manga')->files("{$novel->id}/{$issue->id}"));
        }

        // The same file again is still known.
        $this->drop('Saga 011 (again).cbz', 'FAKE:2');
        app(ComicInbox::class)->scan();
        $this->assertSame(11, NovelChapter::where('novel_id', $novel->id)->count());
        $this->assertSame(4, $issue->refresh()->page_count);
    }

    public function test_an_imported_issue_pointed_at_the_site_by_a_rehome_is_still_not_the_sites(): void
    {
        $novel = $this->series('Saga');
        $this->syncSite($novel, range(1, 10));
        $this->drop('Saga 011.cbz', 'FAKE:4');
        app(ComicInbox::class)->scan();
        $issue = NovelChapter::where('novel_id', $novel->id)->where('unique_id', 'comic:i:11')->sole();
        $issue->forceFill(['url' => "https://comics.example.com/{$novel->id}/chapter/11"])->save(); // SeriesRehome::relinkChapters()

        $this->syncSite($novel, range(1, 11));
        $this->assertSame('comic:i:11', $issue->refresh()->unique_id, 'what says where its pages came from stays');
        foreach (range(1, 10) as $n) {
            $this->assertNotSame($issue->id, NovelChapter::where('novel_id', $novel->id)->where('chapter', $n)->sole()->id);
        }
        // Every address changes, this one's too.
        $this->syncSite($novel, range(1, 11), '/issue/');
        $this->assertTrue($issue->refresh()->status);
        $this->assertSame(4, ChapterPage::where('novel_chapter_id', $issue->id)->count());
        $this->assertSame(11, NovelChapter::where('novel_id', $novel->id)->count());
    }

    public function test_imported_issues_do_not_make_one_moved_chapter_look_like_a_migration(): void
    {
        $novel = $this->series('Saga');
        $this->syncSite($novel, range(1, 6));
        foreach (range(7, 10) as $n) {
            $this->drop(sprintf('Saga %03d.cbz', $n), 'FAKE:1');
        }
        app(ComicInbox::class)->scan();

        $this->assertSame(0, $this->syncSite($novel, range(1, 10))['relocated_mass']);
    }

    public function test_an_imported_volume_is_not_the_sites_issue_of_that_number(): void
    {
        $novel = $this->series('Saga');
        $this->syncSite($novel, [1, 2]);
        $this->drop('Saga v03.cbz', 'FAKE:4');
        app(ComicInbox::class)->scan();
        $volume = NovelChapter::where('novel_id', $novel->id)->where('unique_id', 'comic:v:3')->sole();

        $this->assertSame(1, $this->syncSite($novel, [1, 2, 3])['created'], '#3 is its own row');
        $this->assertSame(0, $this->syncSite($novel, [1, 2, 3])['created']);
        $this->assertTrue($volume->refresh()->status);
        $this->assertSame(4, ChapterPage::where('novel_chapter_id', $volume->id)->count());
    }

    public function test_a_file_that_cannot_be_stored_leaves_a_pending_issue_its_old_pages(): void
    {
        $novel = $this->series('Saga');
        $pending = $this->issue($novel, 2);
        $old = "{$novel->id}/{$pending->id}/001.png";
        Storage::disk('manga')->put($old, 'old page');
        ChapterPage::create(['novel_chapter_id' => $pending->id, 'page' => 1, 'path' => $old, 'mime' => 'image/png', 'bytes' => 8]);
        $broken = true;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$broken) {
            if ($broken && str_contains($query->sql, 'insert into') && str_contains($query->sql, 'chapter_pages')) {
                throw new \RuntimeException('server has gone away');
            }
        });
        $this->drop('Saga 002.cbz', 'FAKE:4');

        app(ComicInbox::class)->scan();
        $broken = false;

        $this->assertFalse($pending->refresh()->status);
        $this->assertSame([$old], ChapterPage::where('novel_chapter_id', $pending->id)->pluck('path')->all());
        $this->assertSame([$old], Storage::disk('manga')->files("{$novel->id}/{$pending->id}"));
        $this->assertSame([], Storage::disk('manga')->allFiles('.tmp'));
    }

    public function test_a_file_dropped_in_the_inbox_fills_the_pending_row_of_its_series(): void
    {
        $novel = $this->series('Saga');
        $pending = $this->issue($novel, 2);

        app(ComicInbox::class)->scan(); // nothing yet
        $this->drop('Saga 002.cbz', 'FAKE:4');
        app(ComicInbox::class)->scan();

        $pending->refresh();
        $this->assertSame(1, (int) $pending->status);
        $this->assertSame('Comics inbox', $pending->filled_from);
        $this->assertSame(1, NovelChapter::where('novel_id', $novel->id)->count());

        $this->get(route('novels.show', $novel->id))->assertOk()
            ->assertSee('id="seriesFilledFrom"', false)
            ->assertSee('1 issue filled from other sources (Comics inbox 1)');
    }

    // ---- What may be grabbed ------------------------------------------------------------

    public function test_only_a_release_of_the_same_run_is_acceptable(): void
    {
        $dune = new Novel(['name' => 'Dune']);
        $keys = ComicIssueFinder::seriesKeys($dune);
        $own = [1.0, 2.0, 3.0];

        $this->assertNotNull(ComicIssueFinder::acceptable('Dune 001 (1984) (Digital) cbz', $keys, 1984, $own, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Dune - House Atreides 001 (2009) cbz', $keys, 1984, $own, $own), 'another series');
        $this->assertNull(ComicIssueFinder::acceptable('Dune House Atreides 001 cbz', $keys, null, $own, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Dune 001 (2020) cbz', $keys, 1984, $own, $own), 'another run');
        $this->assertNotNull(ComicIssueFinder::acceptable('Dune 002 cbz', $keys, 1984, $own, $own), 'no year: a single missing issue');
        $this->assertNull(ComicIssueFinder::acceptable('Dune 001-003 cbz', $keys, 1984, $own, $own), 'no year: never a pack');
        $this->assertNull(ComicIssueFinder::acceptable('Dune v01 (1984) cbz', $keys, 1984, $own, $own), 'a volume is not an issue');
        // Year unknown: the series' own numbers, a pack no larger than the series.
        $this->assertNotNull(ComicIssueFinder::acceptable('Dune 001-003 cbz', $keys, null, $own, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Dune 001-006 cbz', $keys, null, $own, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Dune 004 cbz', $keys, null, $own, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Dune 002 cbz', $keys, null, [1.0], $own), 'covers no missing issue');

        $angel = new Novel(['name' => 'Angel (1999)']);
        $angelKeys = ComicIssueFinder::seriesKeys($angel);
        $this->assertContains(DuplicateSeries::normalize('Angel'), $angelKeys);
        $this->assertNull(ComicIssueFinder::acceptable('Angel 005 (2019) cbz', $angelKeys, 1999, [5.0], range(1, 17)));
        $this->assertSame([0.0, 1.0, 2.0, 3.0], ComicIssueFinder::acceptable('Secret Wars 000-003 (2015) cbz', ComicIssueFinder::seriesKeys(new Novel(['name' => 'Secret Wars'])), 2015, [0.0], [0.0, 1.0, 2.0, 3.0])['numbers']);
    }

    public function test_the_finder_grabs_one_pack_covering_every_missing_issue_over_single_issues(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $novel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($novel, $n, !in_array($n, [4, 5, 6], true));
        }
        $this->prowlarr = [
            $this->release('Angel 004 (1999) (Digital) cbz'),
            $this->release('Angel 005 (1999) (Digital) cbz'),
            $this->release('Angel 001-017 (1999-2001) (Digital) cbz', ['size' => 1024 * 1024 * 1024]),
        ];

        $this->fill()->expectsOutputToContain('Grabbed “Angel 001-017 (1999-2001) (Digital) cbz”')->assertSuccessful();

        $this->assertSame(['Angel 001-017 (1999-2001) (Digital) cbz.nzb'], $this->appended());
        $this->assertStringContainsString('query=Angel%201999', collect($this->sent)->first(fn($r) => str_contains($r->url(), '/api/v1/search'))->url());
        $grab = DownloadGrab::sole();
        $this->assertSame($novel->id, $grab->novel_id);
        $this->assertTrue($grab->auto);
        $row = ComicIssueFinder::rowFor($novel->id);
        $this->assertSame($row->id, $grab->wanted_id);
        $this->assertSame(1, $row->searches);
        $this->assertSame('2026-12-01 10:00:00', $row->next_search_at->toDateTimeString(), 'the first backoff step: 24 hours');
    }

    public function test_without_a_full_pack_single_issues_are_grabbed_a_few_per_run(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $novel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($novel, $n, !in_array($n, [4, 5, 6, 7], true));
        }
        $this->prowlarr = [
            $this->release('Angel 007 (1999) (Digital) cbz'),
            $this->release('Angel 006 (1999) (Digital) cbz'),
            $this->release('Angel 005 (1999) (Digital) cbz'),
            $this->release('Angel 004 (1999) (Digital) cbz'),
            $this->release('Angel 004 (1999) (Digital) cbz', ['protocol' => 'torrent', 'guid' => 't4']),
        ];

        $this->fill()->assertSuccessful();

        $this->assertSame(['Angel 004 (1999) (Digital) cbz.nzb', 'Angel 005 (1999) (Digital) cbz.nzb', 'Angel 006 (1999) (Digital) cbz.nzb'], $this->appended(), 'lowest first, usenet preferred, three a run');
        $this->assertSame(3, DownloadGrab::where('novel_id', $novel->id)->count());
        // #7 is on offer too: an hour on, not a day, and the backoff starts over.
        $row = ComicIssueFinder::rowFor($novel->id);
        $this->assertSame(0, $row->searches);
        $this->assertSame('2026-11-30 11:00:00', $row->next_search_at->toDateTimeString());

        // The three arrived and filled their issues: the next run takes #7, and
        // never again a release grabbed for the series before.
        DownloadGrab::query()->update(['status' => DownloadGrab::STATUS_IMPORTED]);
        NovelChapter::where('novel_id', $novel->id)->whereIn('chapter', [4, 5])->update(['status' => 1, 'unavailable_until' => null]);
        $this->travel(61)->minutes();
        $this->fill()->assertSuccessful();
        $this->assertSame(['Angel 007 (1999) (Digital) cbz.nzb'], array_slice($this->appended(), 3), '#6 arrived without filling its issue: its release is not grabbed twice');
        $this->assertSame(1, ComicIssueFinder::rowFor($novel->id)->searches, 'nothing more on offer: the backoff');
    }

    public function test_the_wrong_run_is_never_grabbed(): void
    {
        $dune = $this->series('Dune', 1984);
        foreach ([1, 2, 3] as $n) {
            $this->issue($dune, $n);
        }
        $angel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($angel, $n, $n !== 5);
        }
        $this->prowlarr = [
            $this->release('Dune House Atreides 001 (2009) (Digital) cbz'),
            $this->release('Dune - House Atreides 002 (2009) (Digital) cbz'),
            $this->release('Dune 001 (2020) (Digital) cbz'),
            $this->release('Angel 005 (2019) (Digital) cbz'),
            $this->release('Angel 001-005 (2019) (Digital) cbz'),
        ];

        $this->fill()->expectsOutputToContain('Nothing acceptable')->assertSuccessful();

        $this->assertSame([], $this->appended());
        $this->assertSame(0, DownloadGrab::count());
        // Each year the missing issues can carry, then the issues nothing covers by number.
        $this->assertSame(
            ['Dune 1984', 'Dune 1985', 'Dune 001', 'Dune 002', 'Dune 003', 'Angel 1999', 'Angel 2000', 'Angel 005'],
            $this->queries()
        );
    }

    public function test_two_runs_passing_is_ambiguous_and_nothing_is_grabbed(): void
    {
        $novel = $this->series('Dune'); // no start year
        foreach ([1, 2, 3] as $n) {
            $this->issue($novel, $n);
        }
        $this->prowlarr = [
            $this->release('Dune 001 (1984) (Digital) cbz'),
            $this->release('Dune 002 (2020) (Digital) cbz'),
        ];

        $this->fill()->expectsOutputToContain('More than one run of this name (1984, 2020)')->assertSuccessful();

        $this->assertSame(0, DownloadGrab::count());
        $this->assertTrue(ComicIssueFinder::rowFor($novel->id)->needs_choice, 'left to the owner');
        $this->assertSame([$novel->id => '3 issues on no source · more than one run of this name on Usenet or torrents; choose with Find more issues'], MangaFallback::healthNotes([$novel->id]));
    }

    public function test_the_backoff_and_an_active_grab_are_respected(): void
    {
        $novel = $this->series('Dune', 1984);
        $this->issue($novel, 1);
        $this->prowlarr = [$this->release('Dune House Atreides 001 (2009) (Digital) cbz')];

        $this->fill()->assertSuccessful();
        $this->assertSame(['Dune 1984', 'Dune 001'], $this->queries());
        $this->fill()->expectsOutputToContain('next search')->assertSuccessful();
        $this->assertSame(2, $this->searches(), 'not due yet');

        $this->travel(25)->hours();
        DownloadGrab::create([
            'kind' => DownloadGrab::KIND_COMIC, 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '5',
            'title' => 'Dune 001 (1984)', 'status' => DownloadGrab::STATUS_DOWNLOADING, 'completed_path' => 'Dune 001 (1984)',
            'novel_id' => $novel->id, 'progress' => 40,
        ]);
        $this->fill()->expectsOutputToContain('a download of it is under way')->assertSuccessful();
        $this->assertSame(2, $this->searches(), 'a grab of the series is under way');

        DownloadGrab::query()->update(['status' => DownloadGrab::STATUS_FAILED]);
        $this->fill()->assertSuccessful();
        $this->assertSame(4, $this->searches(), 'due and free again');
        $this->assertSame(2, ComicIssueFinder::rowFor($novel->id)->searches, 'a run counts once, however many searches it made');
    }

    public function test_issues_dated_the_years_after_the_start_year_are_of_the_same_run(): void
    {
        // Pure: the years issue n of a monthly run can carry.
        $this->assertSame([1999, 1999], ComicIssueFinder::yearSpan(1999, 1));
        $this->assertSame([1999, 1999], ComicIssueFinder::yearSpan(1999, 0), '#0 as #1');
        $this->assertSame([1999, 2000], ComicIssueFinder::yearSpan(1999, 2));
        $this->assertSame([1999, 2000], ComicIssueFinder::yearSpan(1999, 12));
        $this->assertSame([2000, 2001], ComicIssueFinder::yearSpan(1999, 14));
        $this->assertSame([2000, 2001], ComicIssueFinder::yearSpan(1999, 17));
        $this->assertSame([1999, 2000, 2001], ComicIssueFinder::queryYears(1999, [2.0, 3.0, 14.0, 17.0]));
        $this->assertSame([2007, 2008], ComicIssueFinder::queryYears(1999, [100.0]), 'only the years the missing issues can carry');
        $this->assertCount(ComicIssueFinder::MAX_YEAR_QUERIES, ComicIssueFinder::queryYears(1999, [2.0, 20.0, 40.0, 60.0, 80.0]));
        $this->assertSame(['Dune'], ComicIssueFinder::queries('Dune', null, [1.0]));
        $this->assertSame(['Secret Wars 000', 'Secret Wars 007'], ComicIssueFinder::issueQueries('Secret Wars', [7.0, 0.0, 1.5]));

        $angel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($angel, $n, !in_array($n, [2, 3, 14, 15], true));
        }
        $keys = ComicIssueFinder::seriesKeys($angel);
        $missing = [2.0, 3.0, 14.0, 15.0];
        $own = array_map('floatval', range(1, 17));
        $this->assertNotNull(ComicIssueFinder::acceptable('Angel 014 (2000) (digital) (Son of Ultron-Empire)', $keys, 1999, $missing, $own));
        $this->assertNotNull(ComicIssueFinder::acceptable('Angel 015 (2001) (digital) (Son of Ultron-Empire)', $keys, 1999, $missing, $own));
        $this->assertNull(ComicIssueFinder::acceptable('Angel 02 (of 04) (2001) (digital-Empire)', $keys, 1999, $missing, $own), 'the 2001 run');
        $this->assertNull(ComicIssueFinder::acceptable('Angel 003 (2022) (Digital) (Kileko-Empire)', $keys, 1999, $missing, $own), 'the 2022 run');
        $this->assertNull(ComicIssueFinder::acceptable('Angel 014 (1999) (digital)', $keys, 1999, $missing, $own), '#14 is not out in the start year');
        $this->assertNull(ComicIssueFinder::acceptable('Angel 001 (2000) (digital)', $keys, 1999, [1.0], $own), '#1 is of the start year only');
        $this->assertNull(ComicIssueFinder::acceptable('Angel 001-017 (2000) (digital)', $keys, 1999, $missing, $own), 'a pack: the start year only');

        // The run: a search per year, then #3 (nothing covers it) by number.
        $this->answers = [
            'Angel 1999' => [$this->release('Angel 002 (1999) (digital) (Son of Ultron-Empire)'), $this->release('Angel 001 (1999) (digital) (Son of Ultron-Empire)')],
            'Angel 2000' => [$this->release('Angel 014 (2000) (digital) (Son of Ultron-Empire)'), $this->release('Angel 002 (1999) (digital) (Son of Ultron-Empire)')],
            'Angel 2001' => [$this->release('Angel 015 (2001) (digital) (Son of Ultron-Empire)'), $this->release('Angel 02 (of 04) (2001) (digital-Empire)')],
            'Angel 003' => [$this->release('Angel 003 (2022) (Digital) (Kileko-Empire)')],
        ];

        $this->fill()->assertSuccessful();

        $this->assertSame(['Angel 1999', 'Angel 2000', 'Angel 2001', 'Angel 003'], $this->queries());
        $this->assertSame([
            'Angel 002 (1999) (digital) (Son of Ultron-Empire).nzb',
            'Angel 014 (2000) (digital) (Son of Ultron-Empire).nzb',
            'Angel 015 (2001) (digital) (Son of Ultron-Empire).nzb',
        ], $this->appended(), 'three years, one run: not ambiguous; the other runs never');
        $row = ComicIssueFinder::rowFor($angel->id);
        $this->assertFalse($row->needs_choice);
        $this->assertSame(1, $row->searches);
    }

    public function test_an_issue_the_name_alone_does_not_bring_up_is_searched_by_its_number(): void
    {
        $wars = $this->series('Secret Wars'); // no start year
        foreach (range(0, 9) as $n) {
            $this->issue($wars, $n, $n !== 0);
        }
        $this->answers = [
            'Secret Wars' => [$this->release('Secret Wars 008 (2016) (digital) (Oroboros-DCP)'), $this->release('Secret Wars Journal 001 (2015) (Digital) (Zone-Empire)')],
            'Secret Wars 000' => [$this->release('Secret Wars 000 - FCBD (2015) (digital) (Minutemen-Spaztastic)')],
        ];

        $this->fill()->expectsOutputToContain('Grabbed “Secret Wars 000 - FCBD (2015) (digital) (Minutemen-Spaztastic)” for #0')->assertSuccessful();

        $this->assertSame(['Secret Wars', 'Secret Wars 000'], $this->queries());
        $this->assertSame(['Secret Wars 000 - FCBD (2015) (digital) (Minutemen-Spaztastic).nzb'], $this->appended());
    }

    public function test_a_season_in_the_name_is_the_same_series_as_a_word_or_in_digits(): void
    {
        $eight = 'Buffy the Vampire Slayer Season Eight';
        $this->assertSame(['Buffy the Vampire Slayer Season 8', $eight], ComicName::seasonForms($eight));
        $this->assertSame(['Buffy the Vampire Slayer: Season 11', 'Buffy the Vampire Slayer: Season Eleven'], ComicName::seasonForms('Buffy the Vampire Slayer: Season 11'));
        $this->assertSame(['Angel season 6', 'Angel season Six'], ComicName::seasonForms('Angel season 06'), 'leading zero, any case; the rest of the name as written');
        $this->assertSame(['Saga'], ComicName::seasonForms('Saga'));
        $this->assertSame(['Open Season 2019'], ComicName::seasonForms('Open Season 2019'), 'a year is not a season');
        $this->assertSame(['The Seasoned One'], ComicName::seasonForms('The Seasoned One'));
        $this->assertSame(['Show Season 21'], ComicName::seasonForms('Show Season 21'), 'past the words known');

        // The keys: both spellings, so a release named either way is the series.
        $novel = new Novel(['name' => $eight]);
        $keys = ComicIssueFinder::seriesKeys($novel);
        $this->assertContains(DuplicateSeries::normalize($eight), $keys);
        $this->assertContains(DuplicateSeries::normalize('Buffy the Vampire Slayer Season 8'), $keys);
        $own = array_map('floatval', range(1, 40));
        $this->assertSame([11.0], ComicIssueFinder::acceptable('Buffy the Vampire Slayer Season 8 011 (2008) (digital-Empire)', $keys, 2007, [11.0], $own)['covers']);
        $this->assertNotNull(ComicIssueFinder::acceptable('Buffy the Vampire Slayer Season Eight 011 (2008) (digital)', $keys, 2007, [11.0], $own));
        $this->assertNull(ComicIssueFinder::acceptable('Buffy the Vampire Slayer Season 9 011 (2012) (Digital)', $keys, 2007, [11.0], $own), 'another season is another series');
        $this->assertNull(ComicIssueFinder::acceptable('Buffy the Vampire Slayer 011 (2008) (digital)', $keys, 2007, [11.0], $own), 'the series without a season is another series');
        $ten = ComicIssueFinder::seriesKeys(new Novel(['name' => 'Buffy the Vampire Slayer Season 10']));
        $this->assertNotNull(ComicIssueFinder::acceptable('Buffy the Vampire Slayer Season Ten 002 (2014) (digital)', $ten, 2014, [2.0], $own), 'and the other way round');

        // The searches: the years with the digits, the word once; an issue by its number in digits.
        $this->assertSame(
            ['Buffy the Vampire Slayer Season 8 2007', 'Buffy the Vampire Slayer Season 8 2008', $eight],
            ComicIssueFinder::queries($eight, 2007, [1.0, 2.0])
        );
        $this->assertSame(['Buffy the Vampire Slayer Season 8', $eight], ComicIssueFinder::queries($eight, null, [1.0]));
        $this->assertSame(['Buffy the Vampire Slayer Season 8 011'], ComicIssueFinder::issueQueries($eight, [11.0]));

        // The ranking: the other spelling is not "a different series"; another season is.
        $wanted = ['kind' => DownloadGrab::KIND_COMIC, 'title' => $eight, 'author' => null, 'language' => null, 'year' => 2007, 'number' => null, 'number_kind' => 'issue'];
        $same = ReleaseRanking::score($this->release('Buffy the Vampire Slayer Season 8 011 (2008) (digital-Empire)'), $wanted);
        $this->assertNotContains('a different series', $same['warnings']);
        $this->assertSame(1.0, (float) $same['title_match']);
        $other = ReleaseRanking::score($this->release('Buffy the Vampire Slayer Season 9 011 (2012) (Digital)'), $wanted);
        $this->assertContains('a different series', $other['warnings']);

        // A file named in digits goes into the series named with the word.
        $series = $this->series($eight, 2007);
        $this->assertSame($series->id, ComicImporter::findSeries('Buffy the Vampire Slayer Season 8', null, 2008)?->id);
        $this->assertNull(ComicImporter::findSeries('Buffy the Vampire Slayer Season 9', null, 2012));
    }

    public function test_issues_released_under_the_season_in_digits_are_found_and_grabbed(): void
    {
        $buffy = $this->series('Buffy the Vampire Slayer Season Eight', 2007);
        foreach (range(1, 3) as $n) {
            $this->issue($buffy, $n, $n !== 2);
        }
        $this->answers = [
            'Buffy the Vampire Slayer Season 8 2007' => [
                $this->release('Buffy the Vampire Slayer Season 8 002 (2007) (digital) (Son of Ultron-Empire)'),
                $this->release('Buffy the Vampire Slayer Season 9 002 (2011) (digital) (Son of Ultron-Empire)'),
            ],
        ];

        $this->fill()->expectsOutputToContain('Grabbed “Buffy the Vampire Slayer Season 8 002 (2007) (digital) (Son of Ultron-Empire)” for #2')->assertSuccessful();

        $this->assertSame(
            ['Buffy the Vampire Slayer Season 8 2007', 'Buffy the Vampire Slayer Season 8 2008', 'Buffy the Vampire Slayer Season Eight'],
            $this->queries()
        );
        $this->assertSame(['Buffy the Vampire Slayer Season 8 002 (2007) (digital) (Son of Ultron-Empire).nzb'], $this->appended());
    }

    public function test_a_name_without_a_format_passes_only_when_filed_under_comics(): void
    {
        $wars = $this->series('Secret Wars');
        foreach (range(0, 9) as $n) {
            $this->issue($wars, $n, $n !== 0);
        }
        $wanted = ['kind' => DownloadGrab::KIND_COMIC, 'title' => 'Secret Wars', 'author' => null, 'language' => null, 'year' => null, 'number' => null, 'number_kind' => 'issue'];
        $ranked = fn(array $release) => ComicIssueFinder::rerank([\App\Downloads\Prowlarr::normalise($release)], $wanted);
        $name = 'Secret Wars 000 - FCBD (2015) (digital) (Minutemen-Spaztastic)';
        $plan = fn(array $release) => ComicIssueFinder::plan($ranked($release), $wanted, ComicIssueFinder::seriesKeys($wars), null, [0.0], array_map('floatval', range(0, 9)), 3);

        $this->assertCount(1, $plan($this->release($name))['slots'], 'Books/Comics: a comic archive');
        $this->assertSame([], $plan($this->release($name, ['categories' => [['id' => 7000], ['id' => 7020]]]))['slots'], 'Books / EBook: its format is anyone\'s guess');
        $this->assertSame([], $plan($this->release($name . ' epub'))['slots'], 'a format it does say is judged as ever');
        // Elsewhere (the owner\'s comic requests) a name without a format still waits for a choice.
        $this->assertSame('its name does not say the format', \App\Downloads\DownloadProfile::refusal($ranked($this->release($name))[0], DownloadGrab::KIND_COMIC, $wanted, []));
    }

    public function test_the_same_issue_dated_two_years_is_left_to_the_owner(): void
    {
        $novel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($novel, $n, $n !== 2);
        }
        $this->prowlarr = [
            $this->release('Angel 002 (1999) (Digital) cbz'),
            $this->release('Angel 002 (2000) (Digital) cbz'),
        ];

        $this->fill()->expectsOutputToContain('More than one run of this name (1999, 2000)')->assertSuccessful();

        $this->assertSame(0, DownloadGrab::count());
        $this->assertTrue(ComicIssueFinder::rowFor($novel->id)->needs_choice);
    }

    public function test_no_result_at_all_is_not_an_answer(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $novel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($novel, $n, $n > 4);
        }
        // Prowlarr answers an empty list when one of its indexers fails.
        $this->prowlarr = [];

        $this->fill()->expectsOutputToContain('Prowlarr answered no result at all for “Angel”')->assertSuccessful();

        $this->assertSame(['Angel 1999', 'Angel 2000'], $this->queries(), 'no issue is asked for by number');
        $row = ComicIssueFinder::rowFor($novel->id);
        $this->assertSame(0, $row->searches, 'the backoff does not climb');
        $this->assertSame('2026-11-30 16:00:00', $row->next_search_at->toDateTimeString());
        $this->assertStringContainsString('no result at all', (string) $row->last_error);
        $this->assertSame('4 issues on no source · searching Usenet and torrents', MangaFallback::healthNotes([$novel->id])[$novel->id]);

        // Prowlarr is back: searched and grabbed as ever.
        $this->travel(7)->hours();
        $this->prowlarr = [$this->release('Angel 001 (1999) (Digital) cbz')];
        $this->fill()->assertSuccessful();
        $this->assertSame(['Angel 001 (1999) (Digital) cbz.nzb'], $this->appended());
        $this->assertNull(ComicIssueFinder::rowFor($novel->id)->last_error);
    }

    public function test_switched_off_or_without_prowlarr_nothing_happens(): void
    {
        $novel = $this->series('Dune', 1984);
        $this->issue($novel, 1);
        $this->prowlarr = [$this->release('Dune 001 (1984) (Digital) cbz')];

        config(['novarr.comics.fill_from_downloads' => false]);
        $this->fill()->expectsOutputToContain('is off')->assertSuccessful();
        config(['novarr.comics.fill_from_downloads' => true, 'novarr.prowlarr.url' => '']);
        $this->fill()->expectsOutputToContain('not set up')->assertSuccessful();
        config(['novarr.prowlarr.url' => 'http://prowlarr.test', 'novarr.nzbget.url' => '', 'novarr.transmission.url' => '']);
        $this->fill()->expectsOutputToContain('No download client')->assertSuccessful();

        $this->assertSame([], $this->sent);
        $this->assertSame(0, DownloadWanted::count());
        $this->assertSame(0, DownloadGrab::count());
        $this->assertSame([], \App\Downloads\ComicIssueFinder::healthNotes([$novel->id]));
    }

    public function test_a_dry_run_says_what_it_would_grab_and_changes_nothing(): void
    {
        $novel = $this->series('Dune', 1984);
        foreach ([1, 2, 3] as $n) {
            $this->issue($novel, $n);
        }
        $this->prowlarr = [$this->release('Dune 001-003 (1984) (Digital) cbz', ['size' => 200 * 1024 * 1024])];

        $this->fill(['--dry-run' => true, '--novel' => $novel->id])
            ->expectsOutputToContain('would grab for #1, 2 and 3: “Dune 001-003 (1984) (Digital) cbz”')
            ->assertSuccessful();

        $this->assertSame([], $this->appended());
        $this->assertSame(0, DownloadGrab::count());
        $this->assertSame(0, DownloadWanted::count());
    }

    // ---- The wanted list and the Health page ------------------------------------------------

    public function test_the_wanted_list_leaves_series_rows_to_the_finder_and_search_now_uses_its_rules(): void
    {
        $novel = $this->series('Dune', 1984);
        $this->issue($novel, 2);
        app(ComicIssueFinder::class)->sync();
        $row = ComicIssueFinder::rowFor($novel->id);
        $this->assertNotNull($row);
        $this->assertSame('Dune (missing issues)', $row->title());

        $list = app(WantedList::class);
        $list->sync();
        $this->assertNotNull($row->fresh(), 'kept by the request sync');
        $this->assertTrue($list->due(10)->isEmpty(), 'not searched by downloads:search-wanted');

        $this->prowlarr = [$this->release('Dune 002 (1984) (Digital) cbz'), $this->release('Dune House Atreides 002 (2009) (Digital) cbz')];
        $result = app(WantedSearcher::class)->search($row, false);
        $this->assertSame('grabbed', $result['status']);
        $this->assertSame(['Dune 002 (1984) (Digital) cbz.nzb'], $this->appended());

        // The series has every issue now: the row goes.
        NovelChapter::where('novel_id', $novel->id)->update(['status' => 1]);
        DownloadGrab::query()->update(['status' => DownloadGrab::STATUS_IMPORTED]);
        app(ComicIssueFinder::class)->sync();
        $this->assertNull($row->fresh());
    }

    public function test_the_health_page_says_what_is_being_done_on_usenet_and_torrents(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $dune = $this->series('Dune', 1984);
        foreach ([1, 2, 3] as $n) {
            $this->issue($dune, $n);
        }
        $angel = $this->series('Angel (1999)');
        foreach (range(1, 17) as $n) {
            $this->issue($angel, $n, $n > 14);
        }
        $wars = $this->series('Secret Wars', 2015);
        $this->issue($wars, 0);

        // Dune: not searched yet. Angel: downloading. Secret Wars: nothing found.
        DownloadGrab::create([
            'kind' => DownloadGrab::KIND_COMIC, 'protocol' => 'usenet', 'client' => 'nzbget', 'client_ref' => '5',
            'title' => 'Angel 001-017 (1999-2001)', 'status' => DownloadGrab::STATUS_DOWNLOADING, 'completed_path' => 'Angel 001-017 (1999-2001)',
            'novel_id' => $angel->id, 'progress' => 40,
        ]);
        $this->prowlarr = [$this->release('Secret Wars Journal 001 (2015) (Digital) (Zone-Empire)')];
        $this->fill(['--novel' => $wars->id])->assertSuccessful();

        $notes = MangaFallback::healthNotes([$dune->id, $angel->id, $wars->id]);
        $this->assertSame('3 issues on no source · searching Usenet and torrents', $notes[$dune->id]);
        $this->assertSame('14 issues on no source · downloading from NZBGet (40%)', $notes[$angel->id]);
        $this->assertSame('1 issue on no source · nothing found on Usenet or torrents (looks again 1 Dec 2026)', $notes[$wars->id]);

        $this->get(route('health.index'))->assertOk()
            ->assertSee('Not available on the source')
            ->assertSee('3 issues on no source · searching Usenet and torrents')
            ->assertSee('14 issues on no source · downloading from NZBGet (40%)')
            ->assertSee('1 issue on no source · nothing found on Usenet or torrents (looks again 1 Dec 2026)');

        // Off: the reader sites' date, as before.
        config(['novarr.comics.fill_from_downloads' => false]);
        $this->assertSame('3 issues on no source (looks again 7 Dec 2026)', MangaFallback::healthNotes([$dune->id])[$dune->id]);
    }
}
