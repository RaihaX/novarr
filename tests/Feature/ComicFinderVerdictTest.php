<?php

namespace Tests\Feature;

use App\Comics\ComicLibrary;
use App\Downloads\ComicIssueFinder;
use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * "Find more issues": each result's line (ComicIssueFinder::explain()), the
 * automatic finder's own rule (acceptable()) in words. The two never
 * disagree; the run's Comic Vine count only ever warns.
 */
class ComicFinderVerdictTest extends TestCase
{
    use RefreshDatabase;

    private array $prowlarr = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('manga');
        config([
            'novarr.prowlarr.url' => 'http://prowlarr.test',
            'novarr.prowlarr.api_key' => 'secret-key',
            'novarr.nzbget.url' => 'http://nzbget.test:6789',
            'novarr.downloads.auto_search' => false,
        ]);
        Http::fake(function (HttpRequest $request) {
            if (str_starts_with($request->url(), 'http://prowlarr.test/api/v1/search')) {
                return Http::response($this->prowlarr);
            }

            return Http::response(['items' => [], 'docs' => []]);
        });
    }

    /** Dune (1985), Marvel's three issues on Comic Vine: #1–#3 and #5 listed and missing, #4 in. */
    private function dune(): Novel
    {
        $dune = Novel::create(['name' => 'Dune', 'group_id' => 0, 'status' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => ComicLibrary::newUrl('Dune')]);
        $dune->forceFill(['start_year' => 1985, 'comicvine_id' => '5221', 'comicvine_status' => 'identified', 'comicvine_issues' => 3])->save();
        foreach ([1, 2, 3, 4, 5] as $n) {
            NovelChapter::create(['novel_id' => $dune->id, 'chapter' => (string) $n, 'label' => "#{$n}", 'url' => "comic://dune/{$n}", 'unique_id' => "comic:i:{$n}"])
                ->forceFill(['status' => $n === 4 ? 1 : 0])->save();
        }

        return $dune->fresh();
    }

    /** name => [ok, reason, text (contains), warning (contains, or null)] */
    private const TABLE = [
        'Dune - The Graphic Novel (Volumes 1-3)' => [false, 'different_series', 'A different comic: “Dune - The Graphic Novel”, a graphic novel in volumes', null],
        'Dune 001 (1985)' => [true, 'ok', 'Issue #1 of this run (1985)', null],
        'Dune House Atreides 001 (2020)' => [false, 'different_series', 'A different comic: “Dune House Atreides”, #1, 2020', null],
        'Dune 005 (1985)' => [true, 'ok', 'Issue #5 of this run (1985)', '#5: this run has 3 issues'],
        'Dune 004 (1985)' => [false, 'not_missing', '#4: no issue this series is missing', '#4: this run has 3 issues'],
        'Dune 002 (2021)' => [false, 'year', '2021: this run began in 1985', null],
        'Dune 001-003 (1985) (Digital)' => [true, 'ok', 'Issues 1–3 of this run (1985)', null],
        'Dune 001-005 (1985)' => [true, 'ok', 'Issues 1–5 of this run (1985): fills', '#5: this run has 3 issues'],
        'Dune 001-003' => [false, 'pack_year', 'A pack with no year: this run began in 1985', null],
        'Dune v01 (2020)' => [false, 'volume', 'Volume 1 (a collected edition): this series is in issues', null],
        'Dune TPB (1985)' => [false, 'volume', 'A collected edition: this series is in issues', null],
        'Dune 003 (1985) cbz' => [true, 'ok', 'Issue #3 of this run (1985)', null],
    ];

    public function test_explain_and_acceptable_never_disagree_over_a_table_of_names(): void
    {
        $dune = $this->dune();
        $context = ComicIssueFinder::context($dune);
        $this->assertSame([1.0, 2.0, 3.0, 5.0], $context['missing']);
        $this->assertSame(3, $context['run_issues']);

        foreach (self::TABLE as $name => [$ok, $reason, $text, $warning]) {
            $v = ComicIssueFinder::explain($name, $context);
            $fill = ComicIssueFinder::acceptable($name, $context['keys'], $context['year'], $context['missing'], $context['own']);
            $this->assertSame($ok, $v['ok'], $name);
            $this->assertSame($ok, $fill !== null, "{$name}: acceptable() agrees");
            $this->assertSame($v['fill'], $fill, "{$name}: the same fill");
            $this->assertSame($reason, $v['reason'], $name);
            $this->assertStringContainsString($text, $v['text'], $name);
            $warning === null ? $this->assertNull($v['warning'], $name) : $this->assertStringContainsString($warning, (string) $v['warning'], $name);
        }

        // Without the run's count: no warning, the same decisions.
        $context['run_issues'] = null;
        foreach (self::TABLE as $name => [$ok]) {
            $v = ComicIssueFinder::explain($name, $context);
            $this->assertSame($ok, $v['ok'], $name);
            $this->assertNull($v['warning'], $name);
        }
    }

    public function test_without_a_start_year_only_the_series_own_issues_are_taken(): void
    {
        $dune = $this->dune();
        $dune->forceFill(['start_year' => null])->save();
        $context = ComicIssueFinder::context($dune->fresh());
        $this->assertTrue(ComicIssueFinder::explain('Dune 002', $context)['ok']);
        $no = ComicIssueFinder::explain('Dune 007 (2001)', $context);
        $this->assertFalse($no['ok']);
        $this->assertSame('not_missing', $no['reason']);
        $this->assertNull(ComicIssueFinder::acceptable('Dune 007 (2001)', $context['keys'], $context['year'], $context['missing'], $context['own']));
    }

    public function test_the_finder_payload_carries_each_results_line_and_a_refused_one_stays_grabbable(): void
    {
        $dune = $this->dune();
        $row = fn(string $title) => [
            'guid' => 'g-' . md5($title), 'indexer' => 'NZBgeek', 'protocol' => 'usenet', 'title' => $title, 'size' => 80 * 1048576, 'age' => 10,
            'downloadUrl' => 'http://prowlarr.test/1/download?link=' . md5($title), 'categories' => [['id' => 7030]],
        ];
        $this->prowlarr = [$row('Dune 001 (1985) (Digital)'), $row('Dune - The Graphic Novel (Volumes 1-3) (2020)'), $row('Dune 005 (1985) (Digital)')];

        $results = collect($this->postJson(route('downloads.search'), ['kind' => 'comic', 'novel_id' => $dune->id])->assertOk()->json('results'))->keyBy('title');
        $one = $results['Dune 001 (1985) (Digital)']['verdict'];
        $this->assertSame(['ok' => true, 'reason' => 'ok', 'text' => 'Issue #1 of this run (1985)', 'warning' => null], $one);
        $gn = $results['Dune - The Graphic Novel (Volumes 1-3) (2020)'];
        $this->assertFalse($gn['verdict']['ok']);
        $this->assertSame('different_series', $gn['verdict']['reason']);
        $this->assertTrue($gn['grabbable'], 'the line warns; the owner may still grab it');
        $this->assertSame('#5: this run has 3 issues', $results['Dune 005 (1985) (Digital)']['verdict']['warning']);
        $this->assertTrue($results['Dune 005 (1985) (Digital)']['verdict']['ok'], 'a warning, never a refusal');

        // Not a comic series (or no series): no verdict.
        $results = $this->postJson(route('downloads.search'), ['kind' => 'comic', 'q' => 'Dune'])->assertOk()->json('results');
        $this->assertArrayNotHasKey('verdict', $results[0]);
    }
}
