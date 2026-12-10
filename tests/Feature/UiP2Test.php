<?php

namespace Tests\Feature;

use App\Enums\NovelState;
use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * UI audit P2: novel header + maintenance disclosure, reader settings tabs /
 * playback bar / chapter drawer, renames, breadcrumb, status enum + component,
 * icon set, Health owning Needs-attention, /continue shortcut.
 */
class UiP2Test extends TestCase
{
    use RefreshDatabase;

    private function novel(array $attrs = []): Novel
    {
        return Novel::create(array_merge([
            'name' => 'P2 Novel',
            'status' => 0,
            'group_id' => 1,
            'no_of_chapters' => 10,
        ], $attrs));
    }

    private function chapter(Novel $novel, int $n, bool $downloaded = true, ?string $label = null): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id,
            'chapter' => $n,
            'book' => 0,
            'label' => $label ?? "Chapter {$n} - The Road",
            'url' => "https://example.test/p2/chapter-{$n}",
        ]);
        if ($downloaded) {
            $chapter->description = '<p>Body of chapter ' . $n . '.</p>';
            $chapter->status = 1;
            $chapter->download_date = now();
            $chapter->save();
        }

        return $chapter;
    }

    // ---- Item 18: NovelState enum + <x-status> ---------------------------

    public function test_novel_state_maps_onto_the_status_triad(): void
    {
        $expected = [
            // state      => [tone,      badge,               progress,              bar]
            'downloaded' => ['success', 'badge-downloaded', 'progress-downloaded', 'bar-success'],
            'queued'     => ['pending', 'badge-queued',     'progress-queued',     'bar-pending'],
            'attention'  => ['warning', 'badge-attention',  'progress-attention',  'bar-warning'],
            'failed'     => ['danger',  'badge-failed',     'progress-failed',     'bar-danger'],
            'paused'     => ['muted',   'badge-paused',     'progress-paused',     'bar-muted'],
            'completed'  => ['success', 'badge-completed',  'progress-downloaded', 'bar-success'],
            'reading'    => ['reading', 'badge-reading',    'progress-reading',    'bar-reading'],
            'active'     => ['success', 'badge-active',     'progress-downloaded', 'bar-success'],
        ];

        $this->assertCount(count($expected), NovelState::cases());
        foreach ($expected as $value => [$tone, $badge, $progress, $bar]) {
            $state = NovelState::from($value);
            $this->assertSame($tone, $state->tone(), $value);
            $this->assertSame($badge, $state->badgeClass(), $value);
            $this->assertSame($progress, $state->progressClass(), $value);
            $this->assertSame($bar, $state->barClass(), $value);
            $this->assertSame('panel-' . $tone, $state->panelClass(), $value);
            // Completed (a series' publication status) is muted text, whatever its tone.
            $this->assertSame($value === 'completed' ? 'tone-muted' : 'tone-' . $tone, $state->textClass(), $value);
        }

        $this->assertSame('Needs attention', NovelState::Attention->label());
        $this->assertSame(NovelState::Paused, NovelState::resolve('Paused'));
        $this->assertSame(NovelState::Queued, NovelState::resolve('queued'));
        $this->assertNull(NovelState::resolve('nonsense'));

        $this->assertSame(NovelState::Completed, NovelState::forNovel((object) ['status' => 1, 'paused_at' => now()]));
        $this->assertSame(NovelState::Paused, NovelState::forNovel((object) ['status' => 0, 'paused_at' => now()]));
        $this->assertSame(NovelState::Attention, NovelState::forNovel((object) ['status' => 0, 'paused_at' => null], true));
        $this->assertSame(NovelState::Active, NovelState::forNovel((object) ['status' => 0, 'paused_at' => null]));
        $this->assertSame(NovelState::Downloaded, NovelState::forChapter((object) ['status' => 1]));
        $this->assertSame(NovelState::Queued, NovelState::forChapter((object) ['status' => 0]));
    }

    public function test_status_component_renders_triad_classes(): void
    {
        $badge = Blade::render('<x-status state="paused" id="b1" />');
        $this->assertStringContainsString('class="badge badge-paused"', $badge);
        $this->assertStringContainsString('id="b1"', $badge);
        $this->assertStringContainsString('>Paused</span>', $badge);

        $text = Blade::render('<x-status :state="$s" as="text">42</x-status>', ['s' => NovelState::Failed]);
        $this->assertStringContainsString('class="tone-danger"', $text);
        $this->assertStringContainsString('>42</span>', $text);
    }

    public function test_a_publication_status_is_titled_and_never_the_success_green(): void
    {
        $completed = Blade::render('<x-status state="completed" publication />');
        $this->assertStringContainsString('class="badge badge-completed"', $completed);
        $this->assertStringContainsString('title="Publication status: complete"', $completed);
        $this->assertStringContainsString('title="Publication status: ongoing"', Blade::render('<x-status state="active" publication />'));
        $this->assertStringContainsString('class="tone-muted"', Blade::render('<x-status state="completed" as="text" publication />'));
        // Download states say nothing of publication; a given title wins; without the prop, no title.
        $this->assertStringNotContainsString('title=', Blade::render('<x-status state="attention" publication />'));
        $this->assertStringContainsString('title="Mine"', Blade::render('<x-status state="completed" publication title="Mine" />'));
        $this->assertStringNotContainsString('title=', Blade::render('<x-status state="active">Downloading</x-status>'));

        // The badge is drawn muted, as Paused is; Active keeps the success triad.
        $css = (string) file_get_contents(resource_path('css/_components.scss'));
        $this->assertMatchesRegularExpression('/\.badge-completed,\s*\.badge-muted \{ @include status-muted\(\); \}/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.badge-completed[^{]*\{ @include status\(\$success\)/', $css);
    }

    public function test_novel_page_says_when_the_source_removed_the_book(): void
    {
        $note = 'Removed from novelping.com (the site answers "Novel not found")';
        $gone = $this->novel(['name' => 'Gone Serial', 'translator_url' => 'https://novelping.com/novel/gone']);
        $gone->forceFill(['last_toc_issue' => $note, 'paused_at' => now()])->save();
        $this->chapter($gone, 1);
        $html = $this->get(route('novels.show', $gone->id))->assertOk()->getContent();
        $this->assertStringContainsString('id="removedFromSource"', $html);
        $this->assertStringContainsString('Removed from novelping.com (the site answers &quot;Novel not found&quot;). Your downloaded chapters stay; downloads are paused.', $html);

        // Any other TOC issue: no line.
        $other = $this->novel(['name' => 'Flaky Serial', 'translator_url' => 'https://example.test/flaky']);
        $other->forceFill(['last_toc_issue' => 'TOC returned 0 entries'])->save();
        $this->chapter($other, 1);
        $this->get(route('novels.show', $other->id))->assertOk()->assertDontSee('id="removedFromSource"', false);
    }

    public function test_pages_title_the_publication_status_and_a_book_page_has_none(): void
    {
        $done = $this->novel(['name' => 'Finished Serial', 'status' => 1, 'translator_url' => 'https://example.test/finished']);
        $this->chapter($done, 1);
        $html = $this->get(route('novels.show', $done->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="tone-muted" data-state="completed" title="Publication status: complete" id="novelStatusBadge"#', $html);

        // Library list and table, search results.
        foreach ([route('novels.index', ['view' => 'list']), route('novels.index', ['view' => 'table']), route('search.index', ['q' => 'Finished'])] as $url) {
            $this->assertStringContainsString('class="badge badge-completed" data-state="completed" title="Publication status: complete"', $this->get($url)->assertOk()->getContent(), $url);
        }

        $book = $this->novel(['name' => 'A Whole Book', 'status' => 1, 'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/whole']);
        $this->chapter($book, 1);
        $this->get(route('novels.show', $book->id))->assertOk()->assertDontSee('id="novelStatusBadge"', false)->assertDontSee('Publication status', false);
    }

    // ---- Item 19: icon set -------------------------------------------------

    public function test_icon_component_knows_the_p2_icon_set(): void
    {
        $names = ['check', 'x', 'more-horizontal', 'download', 'list', 'type', 'maximize-2', 'play', 'pause',
            'pencil', 'trash-2', 'refresh-cw', 'external-link', 'filter', 'bookmark', 'highlighter', 'settings',
            'activity', 'library', 'compass', 'wifi-off', 'sun', 'moon', 'chevron-down', 'headphones'];

        foreach ($names as $name) {
            $svg = Blade::render('<x-icon :name="$n" :size="14" />', ['n' => $name]);
            $this->assertStringContainsString('<svg', $svg, "icon {$name} should render");
        }
        $this->assertStringNotContainsString('<svg', Blade::render('<x-icon name="no-such-icon" />'));
    }

    // ---- Item 11: novel page header ---------------------------------------

    public function test_novel_header_has_three_actions_and_a_maintenance_disclosure(): void
    {
        $novel = $this->novel();
        $this->chapter($novel, 1);

        $html = $this->get(route('novels.show', $novel->id))->assertOk()->getContent();

        // Download menu carries offline ranges + ePub + Kindle.
        $this->assertStringContainsString('id="offlineBtn"', $html);
        foreach (['data-scope="unread-next"', 'data-scope="range"', 'data-command="epub"', 'data-reader-action="send"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        // Overflow menu: edit, pause, refresh metadata, delete.
        $this->assertStringContainsString('aria-label="More actions"', $html);
        $this->assertStringContainsString('id="pauseToggle"', $html);
        $this->assertStringContainsString('id="deleteNovel"', $html);

        // Refresh metadata exists exactly once (it used to be duplicated).
        $this->assertSame(1, substr_count($html, 'data-command="metadata"'));

        // Quick actions collapsed into a Maintenance <details>, dry-run wiring intact.
        $this->assertStringNotContainsString('Quick actions', $html);
        $this->assertMatchesRegularExpression('/<details class="card maintenance-panel[^"]*" id="maintenancePanel">/', $html);
        $this->assertSame(4, substr_count($html, 'data-dry-run-first title='));
        $this->assertStringContainsString('id="maintenanceButtons"', $html);

        // Hourly checks is a switch posting to the existing endpoint.
        $this->assertMatchesRegularExpression('/<input class="form-check-input" type="checkbox" role="switch" id="frequentToggle"/', $html);
    }

    public function test_hourly_toggle_still_answers_json(): void
    {
        $novel = $this->novel();

        $this->postJson(route('novels.toggle_frequent', $novel->id))
            ->assertOk()->assertJson(['success' => true, 'frequent' => true]);
        $this->postJson(route('novels.toggle_frequent', $novel->id))
            ->assertOk()->assertJson(['frequent' => false]);
    }

    // ---- Items 12 + 13: reader ---------------------------------------------

    public function test_reader_settings_have_tabs_and_playback_has_its_own_control(): void
    {
        $novel = $this->novel();
        $this->chapter($novel, 1);
        $chapter = $this->chapter($novel, 2);
        $this->chapter($novel, 3);

        $html = $this->get(route('chapters.show', $chapter->id))->assertOk()->getContent();

        foreach (['rsTab-text', 'rsTab-layout', 'rsTab-playback'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html);
        }
        // Every existing preference control is still present.
        foreach (['data-font="+"', 'data-measure="-"', 'data-theme="sepia"', 'data-family="legible"',
                     'data-lineheight="2.1"', 'data-margin="l"', 'data-justify="1"', 'data-autonext="1"',
                     'data-ttsrate="1.5"', 'id="perNovelPrefs"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        // Listen + auto-scroll live in the docked playback bar.
        $this->assertStringContainsString('id="playbackBtn"', $html);
        $this->assertMatchesRegularExpression('/id="readerPlayback"[\s\S]*id="ttsPlayPause"[\s\S]*id="autoScrollToggle"/', $html);
        $this->assertStringContainsString('id="readerBackdrop"', $html);

        // Drawer: unread filter + jump to current.
        $this->assertStringContainsString('id="tocUnread"', $html);
        $this->assertStringContainsString('id="tocJump"', $html);
        $this->assertStringContainsString('id="readerIconCheck"', $html);

        // Prev/next labels don't repeat the chapter number.
        $this->assertStringContainsString('Chapter 1 - The Road', $html);
        $this->assertStringNotContainsString('Ch. 1 · Chapter 1', $html);
    }

    public function test_reader_nav_prefixes_the_number_when_the_label_lacks_it(): void
    {
        $novel = $this->novel();
        $this->chapter($novel, 1, true, 'The Beginning');
        $chapter = $this->chapter($novel, 2);

        $this->get(route('chapters.show', $chapter->id))
            ->assertOk()
            ->assertSee('Ch. 1 · The Beginning');
    }

    // ---- Item 14: renames + breadcrumb -------------------------------------

    public function test_nav_uses_the_new_names_and_routes_are_unchanged(): void
    {
        $html = $this->get(route('novels.index'))->assertOk()->getContent();

        // Separate libraries: "Library" became "Novels" and "Manga" (same route, ?medium=).
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('novels.index', ['medium' => 'novel']), '#') . '" data-nav-medium="novel">Web Novels</a>#', $html);
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('novels.index', ['medium' => 'manga']), '#') . '" data-nav-medium="manga">Manga</a>#', $html);
        // Offline copies are "Offline" in the nav; "Downloads" is what the
        // scraper does (Activity). Same route and URL as before.
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('library'), '#') . '" title="[^"]*">Offline</a>#', $html);
        // (The owner's Manage › Downloads is the Usenet/torrent page, not offline copies.)
        $this->assertDoesNotMatchRegularExpression('#href="' . preg_quote(route('library'), '#') . '"[^>]*>Downloads#', $html);
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('downloads.index'), '#') . '" id="navDownloads">Downloads#', $html);
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('bookmarks.index'), '#') . '">Highlights</a>#', $html);
        $this->assertStringContainsString('<title>Web Novels · ', $html);
        $this->assertSame('/library', parse_url(route('library'), PHP_URL_PATH));
        $this->assertSame('/highlights', parse_url(route('bookmarks.index'), PHP_URL_PATH));

        $this->get(route('bookmarks.index'))->assertOk()->assertSee('<title>Highlights · ', false);
        $this->get(route('library'))->assertOk()->assertSee('<title>Offline · ', false);
    }

    public function test_offline_copies_are_called_offline_in_the_tab_bar_and_palette(): void
    {
        $html = $this->get(route('stats.index'))->assertOk()->getContent();

        // Tab bar "More" sheet.
        $this->assertMatchesRegularExpression('#href="' . preg_quote(route('library'), '#') . '" class="nv-sheet-item[^"]*" data-sheet-close\s*>.*?<span>Offline</span>#s', $html);
        // Command palette entry (JSON payload).
        preg_match('#<script type="application/json" id="paletteNav">(.*?)</script>#s', $html, $m);
        $nav = collect(json_decode($m[1], true)['nav']);
        $this->assertSame(route('library'), $nav->firstWhere('title', 'Offline')['url']);
        // "Downloads" is the Usenet / torrent page (Manage), never the offline copies.
        $this->assertSame(route('downloads.index'), $nav->firstWhere('title', 'Downloads')['url']);
        $this->assertStringContainsString('data-icon="wifi-off"', $html);
    }

    public function test_stats_zeros_are_muted_not_amber(): void
    {
        // Midday: reading between midnight and 4 am would also keep yesterday's streak (late-night grace).
        $this->travelTo(now()->setTime(12, 0));
        $html = $this->get(route('stats.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('value-amber', $html);
        // Six range tiles and the two streaks.
        $this->assertSame(8, preg_match_all('#class="dash-stat-value (is-duration )?text-muted"#', $html));

        $novel = $this->novel();
        $c = $this->chapter($novel, 1);
        $this->markRead($c);
        \Illuminate\Support\Facades\Cache::flush();

        $html = $this->get(route('stats.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="dash-stat-value value-amber">1<span class="dash-stat-unit">day</span></div>\s*<div class="dash-stat-label">Current streak#', $html);
        $this->assertMatchesRegularExpression('#class="dash-stat-value ">1</div>\s*<div class="dash-stat-label">Chapters read#', $html);
    }

    public function test_pending_chapter_kicker_has_no_dangling_separator(): void
    {
        $novel = $this->novel();
        $this->chapter($novel, 1);
        $pending = $this->chapter($novel, 2, false);

        $html = $this->get(route('chapters.show', $pending->id))->assertOk()->getContent();
        preg_match('#<p class="reader-kicker">(.*?)</p>#s', $html, $kicker);
        $this->assertNotEmpty($kicker);
        $this->assertStringContainsString('Not downloaded yet', $kicker[1]);
        $this->assertStringNotContainsString('data-mins', $kicker[1]);
        $this->assertMatchesRegularExpression('#Not downloaded yet</span>\s*$#', $kicker[1]);

        // A downloaded chapter still gets its minutes-left slot.
        $done = NovelChapter::where('novel_id', $novel->id)->where('chapter', 1)->first();
        $this->get(route('chapters.show', $done->id))->assertSee('data-mins', false);
    }

    public function test_system_pages_show_a_breadcrumb_and_mark_the_active_child(): void
    {
        $html = $this->get(route('commands.index'))->assertOk()->getContent();

        $this->assertStringContainsString('class="page-breadcrumb"', $html);
        $this->assertMatchesRegularExpression('#<li\s*>\s*<span>System</span>#', $html);
        $this->assertMatchesRegularExpression('#<li\s+aria-current="page"\s*>\s*<span>Commands</span>#', $html);
        $this->assertMatchesRegularExpression('#class="dropdown-item active"\s+aria-current="page"\s+href="' . preg_quote(route('commands.index'), '#') . '"#', $html);
    }

    // ---- Item 17: Health owns Needs-attention -------------------------------

    private function failingNovel(): Novel
    {
        $novel = $this->novel(['name' => 'Failing P2 Novel']);
        $novel->scrape_failures = 12;
        $novel->save();
        $this->chapter($novel, 1, false);

        return $novel;
    }

    public function test_dashboard_shows_a_summary_line_and_health_has_the_panel(): void
    {
        $this->failingNovel();

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="attentionSummary"', false)
            ->assertSee('Needs attention')
            ->assertSee('1 novel needs attention')
            ->assertSee(route('health.index') . '#attentionPanel', false)
            ->assertDontSee('id="attentionPanel"', false);

        $this->get(route('health.index'))
            ->assertOk()
            ->assertSee('id="attentionPanel"', false)
            ->assertSee('Failing P2 Novel')
            ->assertSee('Snooze 7 days')
            ->assertDontSee('toggle-pause', false);
    }

    public function test_snoozed_note_renders_on_both_pages(): void
    {
        $novel = $this->failingNovel();
        $novel->attention_ignored_until = now()->addDays(3);
        $novel->save();

        foreach (['home', 'health.index'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('attention-snoozed', false)
                ->assertSee('Failing P2 Novel');
        }
    }

    // ---- Item 20: /continue + manifest shortcuts ---------------------------

    public function test_continue_redirects_to_the_resume_point_or_home(): void
    {
        $this->get('/continue')->assertRedirect(route('home'));

        $novel = $this->novel();
        $c1 = $this->chapter($novel, 1);
        $c2 = $this->chapter($novel, 2);
        $this->markRead($c1);

        $this->get('/continue')->assertRedirect(route('chapters.show', $c2->id));
    }

    public function test_manifest_shortcuts_point_at_continue_with_distinct_icons(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertIsArray($manifest);

        $shortcuts = collect($manifest['shortcuts']);
        $this->assertSame('/continue', $shortcuts->firstWhere('name', 'Continue Reading')['url']);
        $this->assertNotNull($shortcuts->firstWhere('name', 'Offline'));

        $icons = $shortcuts->map(fn ($s) => $s['icons'][0]['src']);
        $this->assertCount(4, $icons->unique());
        foreach ($icons as $src) {
            $path = public_path(ltrim($src, '/'));
            $this->assertFileExists($path);
            [$w, $h] = getimagesize($path);
            $this->assertSame([96, 96], [$w, $h], $src);
        }
    }

    public function test_highlights_live_at_highlights_and_the_old_address_redirects_for_good(): void
    {
        $this->get('/highlights')->assertOk()->assertSee('<title>Highlights · ', false);
        $this->get('/bookmarks')->assertStatus(301)->assertRedirect(route('bookmarks.index'));
        $this->get('/bookmarks?novel=3&x=a%20b')->assertStatus(301)->assertRedirect(route('bookmarks.index') . '?novel=3&x=a%20b');
        // Saving and deleting stay where the reader and its offline queue send them.
        $this->assertSame('/bookmarks', parse_url(route('bookmarks.store'), PHP_URL_PATH));
        $this->assertSame('/bookmarks/5', parse_url(route('bookmarks.destroy', 5), PHP_URL_PATH));
    }
}
