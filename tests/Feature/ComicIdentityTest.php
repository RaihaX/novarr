<?php

namespace Tests\Feature;

use App\Comics\ComicIdentity;
use App\Comics\ComicLibrary;
use App\Comics\ComicMetadata;
use App\Jobs\IdentifyComic;
use App\Novel;
use App\NovelChapter;
use App\Tag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Which Comic Vine run a comic series is (App\Comics\ComicIdentity): the
 * rule (one uncontradicted candidate with evidence for it, or a single
 * candidate), the owner's picker on the series page, Manage comics' "Which
 * comic is this?", the identity line, the command, the observer, the API.
 * Comic Vine is faked; "down" is a 500.
 */
class ComicIdentityTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    /** What Comic Vine's search answers (null: it is down). */
    private ?array $search = [];

    /** @var array<int, array> Comic Vine's volume/4050-{id} answers. */
    private array $volumes = [];

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('manga');
        config(['novarr.comics.comicvine.api_key' => 'cv-key']);
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            if (str_starts_with($url, 'https://comicvine.gamespot.com/api/')) {
                $this->calls++;
                if ($this->search === null) {
                    return Http::response('down', 500);
                }
                if (preg_match('#/volume/4050-(\d+)/#', $url, $m)) {
                    return isset($this->volumes[(int) $m[1]])
                        ? Http::response(['status_code' => 1, 'error' => 'OK', 'results' => $this->volumes[(int) $m[1]]])
                        : Http::response(['status_code' => 101, 'error' => 'Object Not Found'], 404);
                }

                return Http::response(['status_code' => 1, 'error' => 'OK', 'results' => $this->search]);
            }

            return Http::response(['items' => [], 'docs' => []]);
        });
    }

    // ---- Fixtures --------------------------------------------------------------------------

    private function volume(int $id, string $name, int $year, int $issues, string $publisher, array $people = []): array
    {
        return [
            'id' => $id, 'name' => $name, 'start_year' => (string) $year, 'publisher' => ['name' => $publisher],
            'count_of_issues' => $issues, 'site_detail_url' => 'https://comicvine.gamespot.com/' . \Illuminate\Support\Str::slug($name) . "/4050-{$id}/",
            'people' => array_map(fn($p) => ['name' => $p], $people),
        ];
    }

    /** Marvel's adaptation (1985, three issues) and Abrams' graphic novel of the same name and length (2020). */
    private function dunes(): array
    {
        return [
            'marvel' => $this->volume(5221, 'Dune', 1985, 3, 'Marvel', ['Ralph Macchio', 'Bill Sienkiewicz']),
            'abrams' => $this->volume(127000, 'Dune', 2020, 3, 'Abrams ComicArts', ['Brian Herbert', 'Kevin J. Anderson', 'Raúl Allén']),
            'house' => $this->volume(128500, 'Dune: House Atreides', 2020, 12, 'BOOM! Studios', ['Brian Herbert']),
        ];
    }

    /** A comic series from the importer (comic://: the observer leaves it to the import). */
    private function series(string $name, array $extra = []): Novel
    {
        $novel = Novel::create(['name' => $name, 'group_id' => 0, 'status' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => ComicLibrary::newUrl($name)]);
        $novel->forceFill($extra)->save();

        return $novel->fresh();
    }

    private function issues(Novel $novel, int $count): void
    {
        for ($n = 1; $n <= $count; $n++) {
            NovelChapter::create(['novel_id' => $novel->id, 'chapter' => (string) $n, 'label' => "#{$n}", 'url' => "comic://x/{$novel->id}/{$n}", 'unique_id' => "comic:i:{$n}"])
                ->forceFill(['status' => 1])->save();
        }
    }

    private function fill(Novel $novel, bool $force = false): array
    {
        return app(ComicMetadata::class)->fill($novel->fresh(), null, null, false, null, $force);
    }

    // ---- The rule ------------------------------------------------------------------------------

    public function test_dune_with_its_three_issues_and_marvel_tag_is_marvels_and_fills_only_the_gaps(): void
    {
        $d = $this->dunes();
        $this->search = [$d['abrams'], $d['house'], $d['marvel']];
        $dune = $this->series('Dune', ['publisher' => null, 'start_year' => null, 'author' => 'Bill Sienkiewicz']);
        $this->issues($dune, 3);
        $dune->tags()->attach(Tag::create(['name' => 'Marvel'])->id);

        $done = $this->fill($dune);
        $dune->refresh();
        $this->assertSame(ComicIdentity::IDENTIFIED, $done['identity']);
        $this->assertSame('5221', (string) $dune->comicvine_id);
        $this->assertSame(ComicIdentity::IDENTIFIED, $dune->comicvine_status);
        $this->assertSame('Marvel', $dune->publisher);
        $this->assertSame(1985, (int) $dune->start_year);
        $this->assertSame(3, $dune->comicvine_issues);
        $this->assertNotNull($dune->comicvine_checked_at);
        // Both "Dune" runs are candidates ("Dune: House Atreides" is another name): Abrams contradicted by the publisher.
        $this->assertSame([5221, 127000], array_map(fn($c) => (int) $c['id'], $dune->comicvine_candidates));
        $abrams = $dune->comicvine_candidates[1]['evidence'];
        $this->assertContains(ComicIdentity::CONTRADICTS, array_column($abrams, 'verdict'));

        // An automatic identification fills gaps only.
        $other = $this->series('Dune', ['publisher' => 'Marvel Comics Group', 'start_year' => 1985]);
        $other->tags()->attach(Tag::where('name', 'Marvel')->value('id'));
        $this->fill($other);
        $other->refresh();
        $this->assertSame('5221', (string) $other->comicvine_id);
        $this->assertSame('Marvel Comics Group', $other->publisher, 'what was there stays');
    }

    public function test_a_single_candidate_nothing_contradicts_is_it_and_one_contradicted_is_not(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel']];
        $dune = $this->series('Dune');
        $this->fill($dune);
        $this->assertSame(ComicIdentity::IDENTIFIED, $dune->refresh()->comicvine_status);

        // Four issues in the library: a three-issue run cannot be it.
        $wrong = $this->series('Dune');
        $this->issues($wrong, 4);
        $this->fill($wrong);
        $wrong->refresh();
        $this->assertNull($wrong->comicvine_id);
        $this->assertSame(ComicIdentity::AMBIGUOUS, $wrong->comicvine_status, 'the owner decides (it may be a mislabelled run)');
    }

    public function test_two_runs_nothing_tells_apart_are_the_owners_choice_and_his_choice_overwrites(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel'], $d['abrams']];
        $this->volumes = [5221 => $d['marvel'], 127000 => $d['abrams']];
        $dune = $this->series('Dune', ['publisher' => 'Someone']);
        // "Someone" contradicts both: nothing left uncontradicted.
        $this->fill($dune);
        $dune->refresh();
        $this->assertSame(ComicIdentity::AMBIGUOUS, $dune->comicvine_status);
        $this->assertNull($dune->comicvine_id);
        $this->assertSame('Someone', $dune->publisher, 'nothing filled while ambiguous');
        $this->assertTrue(ComicIdentity::needsChoice($dune));

        // The series page shows the picker; Manage comics asks.
        $this->get(route('novels.show', $dune->id))->assertOk()
            ->assertSee('Which “Dune” is this?')->assertSee('id="comicCandidates"', false)
            ->assertSee('Marvel')->assertSee('Abrams ComicArts')->assertSee('This one')->assertSee('None of these')
            ->assertSee('Comic Vine series link');
        $this->get(route('comics.manage'))->assertOk()->assertSee('Which comic is this?')->assertSee('id="comicChoose"', false);

        // This one: Abrams. The owner's choice overwrites publisher, year and count.
        $this->post(route('comics.identity.choose', $dune->id), ['volume_id' => 127000])->assertRedirect(route('novels.show', $dune->id));
        $dune->refresh();
        $this->assertSame('127000', (string) $dune->comicvine_id);
        $this->assertSame(ComicIdentity::CHOSEN, $dune->comicvine_status);
        $this->assertSame('Abrams ComicArts', $dune->publisher);
        $this->assertSame(2020, (int) $dune->start_year);
        $this->assertSame(3, $dune->comicvine_issues);
        $this->get(route('comics.manage'))->assertDontSee('id="comicChoose"', false);

        // Change: Marvel's, by its link. A chosen series is not identified again by the backfill.
        $this->post(route('comics.identity.link', $dune->id), ['url' => 'https://comicvine.gamespot.com/dune/4050-5221/'])->assertRedirect();
        $dune->refresh();
        $this->assertSame('5221', (string) $dune->comicvine_id);
        $this->assertSame('Marvel', $dune->publisher);
        $this->assertSame(1985, (int) $dune->start_year);
        $this->artisan('comics:identify --force')->assertSuccessful();
        $this->assertSame('5221', (string) $dune->refresh()->comicvine_id);

        // A volume that is not a candidate is refused; a link that is not Comic Vine's too.
        $this->post(route('comics.identity.choose', $dune->id), ['volume_id' => 999])->assertSessionHas('error');
        $this->post(route('comics.identity.link', $dune->id), ['url' => 'https://example.com/dune'])->assertSessionHas('error');
    }

    public function test_none_of_these_and_no_candidate_at_all(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel'], $d['abrams']];
        $dune = $this->series('Dune');
        $this->fill($dune);
        $this->post(route('comics.identity.none', $dune->id))->assertRedirect(route('novels.show', $dune->id));
        $dune->refresh();
        $this->assertSame(ComicIdentity::REJECTED, $dune->comicvine_status);
        $this->assertNull($dune->comicvine_id);
        $this->get(route('novels.show', $dune->id))->assertOk()
            ->assertSee('Not identified: none of Comic Vine’s series')->assertSee('Choose after all')->assertSee('id="comicIdentifyBtn"', false);
        // Not asked again by the automation...
        $calls = $this->calls;
        $this->fill($dune);
        $this->assertSame($calls, $this->calls);
        $this->assertSame(ComicIdentity::REJECTED, $dune->refresh()->comicvine_status);

        // No series of the name: none.
        $this->search = [];
        $nothing = $this->series('Zzyzx Comics');
        $done = $this->fill($nothing);
        $nothing->refresh();
        $this->assertSame(ComicIdentity::NONE, $done['identity']);
        $this->assertSame(ComicIdentity::NONE, $nothing->comicvine_status);
        $this->assertNotNull($nothing->comicvine_checked_at);
        $this->get(route('novels.show', $nothing->id))->assertOk()->assertSee('Not on Comic Vine under this name');
    }

    public function test_comic_vine_down_or_off_breaks_nothing_and_it_is_tried_later(): void
    {
        $this->search = null;
        $dune = $this->series('Dune');
        $done = $this->fill($dune);
        $dune->refresh();
        $this->assertSame('unanswered', $done['identity']);
        $this->assertNull($dune->comicvine_status);
        $this->assertNull($dune->comicvine_checked_at, 'not checked: the backfill asks again');
        $this->assertSame('unchecked', ComicIdentity::state($dune));
        $this->get(route('novels.show', $dune->id))->assertOk()->assertSee('Not identified yet');
        $this->post(route('comics.lookup', $dune->id))->assertSessionHas('error');
        $this->artisan('comics:identify')->expectsOutputToContain('did not answer')->assertSuccessful();

        // Off: nothing asked, and the command says so.
        config(['novarr.comics.comicvine.api_key' => '']);
        $this->artisan('comics:identify')->expectsOutputToContain('Comic Vine is off')->assertSuccessful();
        $this->assertNull(app(ComicMetadata::class)->match($dune));
    }

    public function test_match_follows_the_same_rule(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel'], $d['abrams']];
        $metadata = app(ComicMetadata::class);
        $this->assertNull($metadata->match($this->series('Dune')), 'two runs, nothing to go by');
        $this->assertSame(5221, (int) $metadata->match($this->series('Dune', ['start_year' => 1985]))['id']);
        $this->assertSame(127000, (int) $metadata->match($this->series('Dune'), ['year' => 2020, 'number' => 1.0])['id']);
    }

    // ---- When it runs ----------------------------------------------------------------------------

    public function test_every_comic_added_is_queued_for_identifying_and_nothing_else_is(): void
    {
        Queue::fake();
        // From a reader site: queued (after the commit, a few minutes later).
        $site = Novel::create(['name' => 'Dune', 'group_id' => 0, 'status' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => 'https://comics.test/dune']);
        Queue::assertPushed(IdentifyComic::class, fn($job) => $job->novelId === (int) $site->id);
        // A novel, or the importer's own series (identified during its import): not.
        Novel::create(['name' => 'A Novel', 'group_id' => 1, 'status' => 1, 'medium' => 'novel', 'translator_url' => 'https://novels.test/a']);
        $this->series('Imported');
        Queue::assertPushed(IdentifyComic::class, 1);
        // A novel that becomes a comic: queued.
        $changed = Novel::create(['name' => 'Later', 'group_id' => 1, 'status' => 1, 'medium' => 'novel', 'translator_url' => 'https://novels.test/later']);
        $changed->forceFill(['medium' => Novel::MEDIUM_COMIC])->save();
        Queue::assertPushed(IdentifyComic::class, 2);

        // Comic Vine off: nothing queued.
        config(['novarr.comics.comicvine.api_key' => '']);
        Novel::create(['name' => 'Off', 'group_id' => 0, 'status' => 1, 'medium' => Novel::MEDIUM_COMIC, 'translator_url' => 'https://comics.test/off']);
        Queue::assertPushed(IdentifyComic::class, 2);
    }

    public function test_the_job_identifies_and_a_failure_never_fails_it(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel']];
        $dune = $this->series('Dune');
        $dune->forceFill(['created_at' => now()->subDay()])->save();
        (new IdentifyComic((int) $dune->id))->handle(app(ComicMetadata::class));
        $this->assertSame('5221', (string) $dune->refresh()->comicvine_id);

        $this->search = null;
        $down = $this->series('Dune 2');
        $down->forceFill(['created_at' => now()->subDay()])->save();
        (new IdentifyComic((int) $down->id))->handle(app(ComicMetadata::class));
        $this->assertNull($down->refresh()->comicvine_checked_at);
    }

    public function test_the_command_dry_run_id_force_and_its_batches(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel'], $d['abrams']];
        $this->volumes = [5221 => $d['marvel'], 127000 => $d['abrams']];
        $a = $this->series('Dune', ['start_year' => 1985]);
        $b = $this->series('Dune');
        $c = $this->series('Dune', ['start_year' => 2020]);

        $this->artisan('comics:identify --dry-run')
            ->expectsOutputToContain('identified as Dune (Marvel, 1985, 3 issues)')
            ->expectsOutputToContain('Dry run: 2 identified, 1 for you to choose')
            ->assertSuccessful();
        $this->assertNull($a->refresh()->comicvine_checked_at, 'a dry run changes nothing');

        $this->artisan('comics:identify --limit=2')->expectsOutputToContain('1 identified, 1 for you to choose')->assertSuccessful();
        $this->assertSame('5221', (string) $a->refresh()->comicvine_id);
        $this->assertSame(ComicIdentity::AMBIGUOUS, $b->refresh()->comicvine_status);
        $this->assertNull($c->refresh()->comicvine_checked_at, 'the next batch');
        $this->artisan('comics:identify')->assertSuccessful();
        $this->assertSame('127000', (string) $c->refresh()->comicvine_id);
        $this->artisan('comics:identify')->expectsOutputToContain('Every comic series has been checked')->assertSuccessful();

        // --id asks again (here: still two runs); --force goes over the checked ones.
        $b->forceFill(['start_year' => 2020])->save();
        $this->artisan('comics:identify --id=' . $b->id)->assertSuccessful();
        $this->assertSame('127000', (string) $b->refresh()->comicvine_id);
        $this->artisan('comics:identify --force')->expectsOutputToContain('refreshed')->assertSuccessful();
    }

    // ---- The page and the API -----------------------------------------------------------------------

    public function test_the_series_page_shows_the_identity_line_once_with_the_librarys_count(): void
    {
        $d = $this->dunes();
        $this->search = [$d['marvel']];
        $dune = $this->series('Dune');
        $this->issues($dune, 2);
        $this->fill($dune);

        $page = $this->get(route('novels.show', $dune->id))->assertOk()
            ->assertSee('id="comicIdentityLine"', false)
            ->assertSee('3 issues (the library lists 2)')
            ->assertSee('https://comicvine.gamespot.com/dune/4050-5221/', false)
            ->assertSee('Comic Vine ↗')
            ->assertSee('Change')
            ->assertDontSee('Not identified yet');
        // Publisher and start year are in the line, not again among the meta items.
        $html = $page->getContent();
        $line = substr($html, strpos($html, 'id="comicIdentity"'));
        $line = substr($line, 0, strpos($line, 'id="comicIdentityChange"'));
        $this->assertStringContainsString('Marvel', $line);
        $before = substr($html, 0, strpos($html, 'id="comicIdentity"'));
        $this->assertStringNotContainsString('>Marvel<', $before);
        $this->assertStringNotContainsString('>1985<', $before);

        $this->getJson("/api/v1/novels/{$dune->id}")->assertOk()
            ->assertJsonPath('novel.publisher', 'Marvel')
            ->assertJsonPath('novel.start_year', 1985)
            ->assertJsonPath('novel.issue_count', 3)
            ->assertJsonPath('novel.comicvine_url', 'https://comicvine.gamespot.com/dune/4050-5221/');

        // Readers see the line, never the picker or Identify.
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader())->get(route('novels.show', $dune->id))->assertOk()
            ->assertSee('id="comicIdentityLine"', false)->assertDontSee('id="comicIdentityChange"', false);
        $plain = $this->series('Plain');
        $this->asSignedIn($this->makeReader('pat', 'Pat'))->get(route('novels.show', $plain->id))->assertOk()
            ->assertDontSee('Not identified yet')->assertDontSee('id="comicIdentifyBtn"', false);
    }

    public function test_the_identity_routes_are_the_owners(): void
    {
        foreach (['comics.identity.choose', 'comics.identity.link', 'comics.identity.none'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['HEAD'])), $name);
            $this->assertSame(\App\Support\RouteAccess::ADMIN, \App\Support\RouteAccess::classify($route), $name);
        }
        $dune = $this->series('Dune');
        $this->enableSignIn();
        $this->asSignedIn($this->makeReader())->post(route('comics.identity.none', $dune->id))->assertForbidden();
    }
}
