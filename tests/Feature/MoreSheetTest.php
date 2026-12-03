<?php

namespace Tests\Feature;

use App\Http\Controllers\DownloadController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The phone tab bar's More sheet (partials/tabbar): Manage and System fold
 * away (closed unless they hold the current page; resources/js/more-sheet.js
 * applies the remembered state), their waiting count sits on the header, and
 * Sign out is set apart at the end.
 */
class MoreSheetTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private function sheet(string $html): string
    {
        $this->assertMatchesRegularExpression('#<div class="nv-sheet" id="moreSheet".*#s', $html);
        preg_match('#<div class="nv-sheet" id="moreSheet".*#s', $html, $m);

        return $m[0];
    }

    /** One group's markup, from its wrapper to its list's end, or null. */
    private function group(string $sheet, string $name): ?string
    {
        return preg_match('#<div class="nv-sheet-group" data-sheet-group="' . $name . '".*?</ul>\s*</div>#s', $sheet, $m) ? $m[0] : null;
    }

    public function test_manage_and_system_are_closed_groups_with_a_header_button(): void
    {
        $sheet = $this->sheet($this->get(route('stats.index'))->assertOk()->getContent());

        foreach (['Manage' => 'manage', 'System' => 'system'] as $title => $name) {
            $group = $this->group($sheet, $name);
            $this->assertNotNull($group, $name);
            $this->assertStringNotContainsString('data-sheet-group-current', $group);
            $this->assertMatchesRegularExpression('#<button type="button" class="nv-sheet-group-toggle" id="moreSheet' . $title . '" data-sheet-group-toggle aria-expanded="false" aria-controls="moreSheet' . $title . 'List">\s*<span>' . $title . '</span>#', $group);
            $this->assertMatchesRegularExpression('#<ul class="nv-sheet-list" id="moreSheet' . $title . 'List" aria-labelledby="moreSheet' . $title . '"\s+hidden\s*>#', $group);
        }
        // The reader's destinations are not a group: always shown.
        $this->assertMatchesRegularExpression('#<h2 class="nv-sheet-title" id="moreSheetTitle">More</h2>\s*<ul class="nv-sheet-list">#', $sheet);
        $this->assertStringContainsString('href="' . route('stats.index') . '"', $sheet);
    }

    public function test_the_group_holding_the_current_page_starts_open(): void
    {
        $sheet = $this->sheet($this->get(route('settings.index'))->assertOk()->getContent());

        $system = $this->group($sheet, 'system');
        $this->assertStringContainsString('data-sheet-group="system"  data-sheet-group-current', $system);
        $this->assertStringContainsString('aria-expanded="true" aria-controls="moreSheetSystemList"', $system);
        $this->assertDoesNotMatchRegularExpression('#id="moreSheetSystemList"[^>]*hidden#', $system);
        $this->assertMatchesRegularExpression('#class="nv-sheet-item is-active"[^>]*aria-current="page"#', $system);

        $manage = $this->group($sheet, 'manage');
        $this->assertStringContainsString('aria-expanded="false"', $manage);
        $this->assertMatchesRegularExpression('#id="moreSheetManageList"[^>]*hidden#', $manage);
    }

    public function test_a_closed_group_shows_its_waiting_total_on_the_header(): void
    {
        Cache::put(DownloadController::NAV_ATTENTION_CACHE, 3, 60);
        $manage = $this->group($this->sheet($this->get(route('stats.index'))->getContent()), 'manage');
        $this->assertMatchesRegularExpression('#<span>Manage</span>\s*<span class="nav-count chip-mono chip-mono-pending"><span class="visually-hidden">, </span>3<span class="visually-hidden"> need you</span></span>#', $manage);
        // The row keeps its own note.
        $this->assertStringContainsString('3 need you</span>', $manage);

        Cache::put(DownloadController::NAV_ATTENTION_CACHE, 0, 60);
        $sheet = $this->sheet($this->get(route('stats.index'))->getContent());
        $this->assertMatchesRegularExpression('#<span>Manage</span>\s*<svg#', $this->group($sheet, 'manage'));
        $this->assertStringNotContainsString('nav-count', $this->group($sheet, 'system'));
    }

    public function test_sign_out_comes_last_after_a_gap_in_the_danger_style(): void
    {
        $owner = $this->enableSignIn();
        $sheet = $this->sheet($this->withBrowser($this->webSignIn($owner->username, self::OWNER_PASSWORD))->get('/')->assertOk()->getContent());

        $this->assertMatchesRegularExpression('#data-theme-toggle.*?</ul>\s*(?:\{\{--.*?--\}\}\s*)?<div class="nv-sheet-sep nv-sheet-sep-end" role="presentation"></div>\s*<ul class="nv-sheet-list">\s*<li>\s*<form method="POST" action="' . preg_quote(route('logout'), '#') . '"#s', $sheet);
        $this->assertMatchesRegularExpression('#<button type="submit" class="nv-sheet-item nv-sheet-item-danger">.*?<span>Sign out</span>#s', $sheet);
        // Nothing after it.
        $this->assertMatchesRegularExpression('#<span>Sign out</span>\s*</button>\s*</form>\s*</li>\s*</ul>\s*</div>\s*</div>#', $sheet);
        $this->assertNotNull($this->group($sheet, 'manage'));
    }

    public function test_a_reader_has_no_groups_and_sign_out_still_set_apart(): void
    {
        $this->enableSignIn();
        $this->makeReader();
        $sheet = $this->sheet($this->withBrowser($this->webSignIn('sam', self::READER_PASSWORD))->get('/')->assertOk()->getContent());

        $this->assertStringNotContainsString('data-sheet-group', $sheet);
        $this->assertStringNotContainsString('nv-sheet-group-toggle', $sheet);
        $this->assertStringNotContainsString('href="' . route('downloads.index') . '"', $sheet);
        $this->assertStringNotContainsString('href="' . route('settings.index') . '"', $sheet);
        // Their destinations, Account among them, then Theme, then Sign out on its own.
        foreach (['Want to read', 'Favourites', 'Upload a book', 'Account'] as $label) {
            $this->assertStringContainsString('<span>' . $label . '</span>', $sheet, $label);
        }
        $this->assertSame(2, substr_count($sheet, 'class="nv-sheet-sep'), 'one rule before Theme, one before Sign out');
        $this->assertSame(1, substr_count($sheet, 'nv-sheet-sep-end'));
        $this->assertMatchesRegularExpression('#nv-sheet-sep-end.*?<span>Sign out</span>#s', $sheet);
    }
}
