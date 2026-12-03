<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * One tabs look (the Downloads tabs', .nv-tabs in _views.scss): Downloads,
 * Readers (links, the current one aria-current="page"), Requests and the
 * Audiobook inbox (ARIA tablists, aria-selected). Each one row that scrolls
 * sideways on a phone ([data-scroll-strip]).
 */
class TabsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** The tab row whose opening tag matches $open, and its tabs' opening tags. */
    private function tabs(string $html, string $open): array
    {
        $this->assertSame(1, preg_match('#' . $open . '.*?</(nav|div)>#s', $html, $m), "no tab row {$open}");
        preg_match_all('#<(a|button) [^>]*class="nv-tab[ "][^>]*>#', $m[0], $tabs);
        $this->assertNotEmpty($tabs[0]);
        $this->assertStringNotContainsString('btn-secondary', $m[0]);
        $this->assertStringNotContainsString('segmented', $m[0]);

        return $tabs[0];
    }

    public function test_link_tabs_mark_the_current_page(): void
    {
        $tabs = $this->tabs($this->get(route('downloads.index', ['tab' => 'history']))->assertOk()->getContent(), '<nav class="nv-tabs" aria-label="Downloads" data-scroll-strip>');
        $this->assertSame(1, count(array_filter($tabs, fn ($t) => str_contains($t, 'aria-current="page"'))));
        $this->assertMatchesRegularExpression('#tab=history" class="nv-tab"\s+aria-current="page"#', implode("\n", $tabs));

        $tabs = $this->tabs($this->get(route('readers.index', ['medium' => 'manga']))->assertOk()->getContent(), '<nav class="nv-tabs" aria-label="Medium" data-scroll-strip>');
        $current = array_values(array_filter($tabs, fn ($t) => str_contains($t, 'aria-current="page"')));
        $this->assertCount(1, $current);
        $this->assertStringContainsString('data-medium-link="manga"', $current[0]);
    }

    public function test_tablists_mark_the_selected_tab(): void
    {
        $tabs = $this->tabs($this->get(route('requests.index'))->assertOk()->getContent(), '<div class="nv-tabs" role="tablist" aria-label="Requests" id="reqTabs" data-scroll-strip>');
        foreach ($tabs as $tab) {
            $this->assertStringContainsString('role="tab"', $tab);
        }
        $this->assertSame(1, count(array_filter($tabs, fn ($t) => str_contains($t, 'aria-selected="true"'))));

        $tabs = $this->tabs($this->get(route('audiobooks.manage', ['tab' => 'asked']))->assertOk()->getContent(), '<div class="nv-tabs" role="tablist" aria-label="Audiobook inbox" id="abManageTabs"[^>]*data-scroll-strip>');
        $selected = array_values(array_filter($tabs, fn ($t) => str_contains($t, 'aria-selected="true"')));
        $this->assertCount(1, $selected);
        $this->assertStringContainsString('data-page-tab="asked"', $selected[0]);
    }

    public function test_the_tabs_have_phone_sized_targets(): void
    {
        $css = file_get_contents(resource_path('css/_views.scss'));
        $phone = substr($css, strpos($css, "@media (max-width: 991.98px) {\n    .nv-tabs {"));
        $this->assertMatchesRegularExpression('#\.nv-tab \{[^}]*min-height: 44px;#', $phone);
    }
}
