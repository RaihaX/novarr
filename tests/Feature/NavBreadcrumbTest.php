<?php

namespace Tests\Feature;

use App\Http\Controllers\DownloadController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Breadcrumbs agree with the menus (App\Support\Navigation): every page in
 * the owner's Manage and System menus, desktop and phone, shows the group it
 * sits under, then the menu entry marked current on it. And one word per
 * thing: Downloads (Usenet / torrents), Activity (chapter fetching), Offline.
 */
class NavBreadcrumbTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    /** [href, label] of each link in one desktop nav group. */
    private function desktopLinks(string $html, string $group): array
    {
        $this->assertSame(1, preg_match('#<li class="nav-item dropdown nav-group" data-nav-group="' . $group . '">.*?</ul>\s*</li>#s', $html, $m), "no {$group} group");
        preg_match_all('#<a class="dropdown-item[^"]*"[^>]*href="([^"]+)"[^>]*>([^<]+)#', $m[0], $links, PREG_SET_ORDER);

        return array_map(fn($l) => [html_entity_decode($l[1]), trim($l[2])], $links);
    }

    /** [href, label] of each link in one More sheet group. */
    private function sheetLinks(string $html, string $group): array
    {
        $this->assertSame(1, preg_match('#data-sheet-group="' . $group . '".*?</ul>#s', $html, $m), "no {$group} sheet group");
        preg_match_all('#<a href="([^"]+)" class="nv-sheet-item[^"]*".*?<span>([^<]+)</span>#s', $m[0], $links, PREG_SET_ORDER);

        return array_map(fn($l) => [html_entity_decode($l[1]), trim($l[2])], $links);
    }

    /** The breadcrumb's items as text, or [] without one. */
    private function crumbs(string $html): array
    {
        if (!preg_match('#<nav class="page-breadcrumb" aria-label="Breadcrumb">\s*<ol>(.*?)</ol>#s', $html, $m)) {
            return [];
        }
        preg_match_all('#<li[^>]*>(.*?)</li>#s', $m[1], $items);

        return array_map(fn($i) => trim(html_entity_decode(strip_tags($i))), $items[1]);
    }

    /** The desktop menu entry marked current on a page, or null. */
    private function currentEntry(string $html): ?string
    {
        return preg_match('#<a class="dropdown-item active"\s+aria-current="page"\s+href="[^"]+"[^>]*>([^<]+)#', $html, $m) ? trim($m[1]) : null;
    }

    public function test_every_manage_and_system_page_shows_its_menu_group_and_entry(): void
    {
        $home = $this->get('/')->assertOk()->getContent();
        $walked = 0;
        foreach (['manage' => 'Manage', 'system' => 'System'] as $group => $label) {
            foreach (['desktop' => $this->desktopLinks($home, $group), 'sheet' => $this->sheetLinks($home, $group)] as $where => $links) {
                $this->assertNotEmpty($links, "{$where} {$group} is empty");
                foreach ($links as [$href, $entry]) {
                    $page = $this->get(strtok($href, '#'))->assertOk()->getContent();
                    $crumbs = $this->crumbs($page);
                    $this->assertSame($label, $crumbs[0] ?? null, "{$where} {$entry} ({$href}): breadcrumb " . implode(' / ', $crumbs));
                    // The second crumb is the entry the menu marks on that
                    // page (Books to check opens the Downloads page).
                    $this->assertSame($this->currentEntry($page), $crumbs[1] ?? null, "{$where} {$entry} ({$href})");
                    $walked++;
                }
            }
        }
        $this->assertGreaterThanOrEqual(30, $walked);
    }

    public function test_the_inbox_pages_go_by_their_menu_names(): void
    {
        foreach (['audiobooks.manage' => 'Audiobook inbox', 'comics.manage' => 'Comics inbox'] as $route => $name) {
            $page = $this->get(route($route))->assertOk()->getContent();
            $this->assertSame($name, $this->currentEntry($page), $route);
            $this->assertSame(['Manage', $name], $this->crumbs($page), $route);
            $this->assertStringContainsString('<title>' . $name . ' · ', $page);
            $this->assertMatchesRegularExpression('#<h1 class="page-title[^"]*">' . $name . '</h1>#', $page);
            $this->assertStringNotContainsString('Manage audiobooks', $page);
            $this->assertStringNotContainsString('Manage comics', $page);
        }
        // Links to them elsewhere say the same name.
        $this->get(route('audiobooks.index'))->assertOk()->assertSee('id="manageAudiobooksLink">Audiobook inbox</a>', false);
    }

    public function test_deeper_pages_continue_the_trail_from_their_entry(): void
    {
        $this->assertSame(['System', 'Settings', 'Users'], $this->crumbs($this->get(route('settings.users'))->assertOk()->getContent()));
        $this->assertSame(['System', 'Readers', 'History'], $this->crumbs($this->get(route('readers.history'))->assertOk()->getContent()));
        // The entry's link keeps the history page's medium.
        $this->get(route('readers.history', ['medium' => 'comic']))->assertSee('<li><a href="' . e(route('readers.index', ['medium' => 'comic'])) . '">Readers</a></li>', false);
        $this->assertSame(['Manage', 'Comics inbox', 'Upload'], $this->crumbs($this->get(route('comics.upload'))->assertOk()->getContent()));
        // Downloads is under Manage, not "System / Health".
        $downloads = $this->get(route('downloads.index'))->assertOk()->getContent();
        $this->assertSame(['Manage', 'Downloads'], $this->crumbs($downloads));
        $this->assertStringNotContainsString('System · Downloads', $downloads);
        // A page outside the menus keeps its own trail, with no group.
        $this->assertSame([], $this->crumbs($this->get(route('favourites'))->assertOk()->getContent()));
    }

    public function test_readers_get_no_owner_breadcrumb_on_the_upload_page(): void
    {
        $this->enableSignIn();
        $this->makeReader();
        $html = $this->withBrowser($this->webSignIn('sam', self::READER_PASSWORD))->get(route('books.upload'))->assertOk()->getContent();
        $this->assertSame([], $this->crumbs($html));
    }

    public function test_manage_lists_books_to_check_and_upload_an_audiobook_everywhere(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $check = route('downloads.index', ['tab' => 'attention']) . '#booksToCheck';
        foreach ([$this->desktopLinks($html, 'manage'), $this->sheetLinks($html, 'manage')] as $links) {
            $this->assertContains([$check, 'Books to check'], $links);
            $this->assertContains([route('audiobooks.upload'), 'Upload an audiobook'], $links);
        }
        preg_match('#<script type="application/json" id="paletteNav">(.*?)</script>#s', $html, $m);
        $nav = collect(json_decode($m[1], true)['nav']);
        $this->assertSame($check, $nav->firstWhere('title', 'Books to check')['url']);
        $this->assertSame(route('audiobooks.upload'), $nav->firstWhere('title', 'Upload an audiobook')['url']);
        $this->assertSame('Manage', $nav->firstWhere('title', 'Downloads')['meta']);
        $this->assertSame('System', $nav->firstWhere('title', 'Activity')['meta']);
    }

    public function test_books_to_check_shows_its_count_without_counting_it_twice(): void
    {
        Cache::put(DownloadController::NAV_ATTENTION_CACHE, 3, 60);
        Cache::put(DownloadController::NAV_BOOKS_TO_CHECK_CACHE, 2, 60);
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="navBooksToCheck">Books to check<span class="nav-count[^"]*"><span class="visually-hidden">, </span>2<span class="visually-hidden"> to check</span>#', $html);
        // The two books are inside Downloads' 3: Manage says 3, not 5.
        $this->assertMatchesRegularExpression('#id="manageDropdown"[^>]*>Manage<span class="nav-count[^"]*"><span class="visually-hidden">, </span>3<#', $html);
        $this->assertMatchesRegularExpression('#id="moreSheetManage"[^>]*>\s*<span>Manage</span>\s*<span class="nav-count[^"]*"><span class="visually-hidden">, </span>3<#', $html);
        $this->assertStringContainsString('<span class="nv-sheet-item-meta">2 to check</span>', $html);

        Cache::put(DownloadController::NAV_BOOKS_TO_CHECK_CACHE, 0, 60);
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="navBooksToCheck">Books to check</a>#', $html);
    }

    public function test_the_books_to_check_count_is_the_needs_you_list(): void
    {
        \App\NovelRequest::create(['user_id' => \App\Support\CurrentReader::ownerId(), 'medium' => \App\Novel::MEDIUM_BOOK, 'title' => 'Dune',
            'normalized_title' => \App\Services\Discover::normalizeName('Dune'), 'candidates' => [],
            'status' => \App\NovelRequest::STATUS_PENDING, 'upload_path' => 'books/uploads/dune.epub']);
        $this->assertSame(1, DownloadController::attentionCounts()['review']);
        $this->get(route('downloads.index'))->assertOk()->assertSee('<h3 class="dl-attention-head" id="booksToCheck">Books to check and add', false);
        $this->assertSame(1, Cache::get(DownloadController::NAV_BOOKS_TO_CHECK_CACHE));
    }

    public function test_activity_and_offline_have_their_own_names(): void
    {
        $activity = $this->get(route('activity.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<h1 class="page-title mb-0">Activity</h1>', $activity);
        $this->assertStringContainsString('Chapters being fetched from the sources, and what is waiting.', $activity);
        $this->assertStringNotContainsString('Downloads &amp; queue', $activity);
        $this->assertStringNotContainsString('Downloads by source', $activity);

        $offline = $this->get(route('library'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Offline · ', $offline);
        $this->assertStringContainsString('<h1 class="page-title mb-0">Offline</h1>', $offline);
        $this->assertStringContainsString('Saved on this device', $offline);
        $this->assertDoesNotMatchRegularExpression('#<h1[^>]*>Downloads#', $offline);
    }
}
