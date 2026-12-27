<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Settings in named sections with a navigation, one form and one Save, a
 * save bar for unsaved changes (resources/js/settings.js), and the source
 * lists' Select all / Clear all.
 */
class SettingsSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const FORM_SECTIONS = [
        'settings-email-kindle' => 'Email &amp; Kindle',
        'settings-scraping' => 'Scraping',
        'settings-failure-snapshots' => 'Failure snapshots',
        'settings-requests' => 'Requests',
        'settings-notifications' => 'Notifications',
        'discover-sources' => 'Sources when adding',
    ];

    private function page(): string
    {
        return $this->get('/settings')->assertOk()->getContent();
    }

    /** The links of one navigation ([data-settings-nav] of $class): href => text. */
    private static function navLinks(string $html, string $class): array
    {
        $start = strpos($html, '<nav class="' . $class);
        self::assertNotFalse($start, "no {$class} navigation");
        $nav = substr($html, $start, strpos($html, '</nav>', $start) - $start);
        preg_match_all('#<a(?: class="nv-tab")? href="\#([^"]+)">([^<]+)</a>#', $nav, $m);

        return array_combine($m[1], $m[2]);
    }

    public function test_each_section_has_an_id_a_heading_and_a_link_in_both_navigations(): void
    {
        $html = $this->page();
        // "Home" is here only while sign-in is off (then there is no Account page).
        $expected = self::FORM_SECTIONS + ['home' => 'Home', 'tailscaleCard' => 'Tailscale'];

        foreach (['nv-tabs settings-strip', 'settings-side-nav'] as $nav) {
            $this->assertSame($expected, self::navLinks($html, $nav), "{$nav}: one link per section, in page order");
        }
        $this->assertStringContainsString('aria-label="Settings sections" data-settings-nav data-scroll-strip>', $html, 'the strip scrolls sideways');

        foreach (self::FORM_SECTIONS as $id => $name) {
            $this->assertMatchesRegularExpression(
                '#<fieldset class="form-fieldset settings-section" id="' . $id . '" data-settings-section>\s*<legend><h2 class="settings-section-title">' . preg_quote($name, '#') . '</h2></legend>#',
                $html,
                "{$id}: a fieldset with a real heading",
            );
        }
        $this->assertStringContainsString('id="home" data-settings-section', $html);
        $this->assertStringContainsString('id="tailscaleCard" data-settings-section', $html);
        // No Apps section without an APK to offer.
        $this->assertStringNotContainsString('#appsCard', $html);
    }

    public function test_the_apps_card_is_a_section_when_an_apk_is_published(): void
    {
        $apk = tempnam(sys_get_temp_dir(), 'novarr-apk');
        file_put_contents($apk, 'apk');
        config(['novarr.android_apk_path' => $apk]);

        try {
            $html = $this->page();
        } finally {
            @unlink($apk);
        }

        $links = self::navLinks($html, 'settings-side-nav');
        $this->assertSame(['discover-sources', 'home', 'appsCard', 'tailscaleCard'], array_slice(array_keys($links), -4), 'after the form, in page order');
        $this->assertStringContainsString('id="appsCard" data-settings-section', $html);
    }

    public function test_the_form_has_exactly_one_primary_button_and_secondary_tests(): void
    {
        $html = $this->page();
        $form = substr($html, strpos($html, '<form method="POST" action="' . route('settings.update') . '" id="settingsForm"'));
        $form = substr($form, 0, strpos($form, '</form>'));

        $this->assertSame(1, preg_match_all('#class="btn btn-primary[ "]#', $form), 'only Save is primary');
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary">Save settings</button>', $form, 'the Save at the end of the form stays');
        foreach (['testEmail' => 'Send test email', 'testFlare' => 'Test FlareSolverr', 'testNotify' => 'Test notification'] as $id => $label) {
            $this->assertMatchesRegularExpression('#<button type="button" id="' . $id . '" class="btn btn-secondary" data-settings-test="[^"]+"[^>]*>' . $label . '</button>#', $form);
        }
        // They send what the form holds now, as before.
        $this->assertStringContainsString('data-settings-test="' . route('settings.test_flaresolverr') . '" data-sends="flaresolverr_url"', $form);
        $this->assertStringContainsString('data-settings-test="' . route('settings.test_notification') . '" data-sends="notification_webhook_url"', $form);
    }

    public function test_each_test_button_sits_in_the_section_it_tests(): void
    {
        $html = $this->page();
        $section = function (string $id) use ($html): string {
            $start = strpos($html, 'id="' . $id . '"');
            $this->assertNotFalse($start, $id);

            return substr($html, $start, strpos($html, '</fieldset>', $start) - $start);
        };
        $tests = [
            'settings-email-kindle' => ['testEmail', 'settings.test_email', null, 'summary_email'],
            'settings-scraping' => ['testFlare', 'settings.test_flaresolverr', 'flaresolverr_url', 'flaresolverr_url'],
            'settings-notifications' => ['testNotify', 'settings.test_notification', 'notification_webhook_url', 'notification_webhook_url'],
        ];
        foreach ($tests as $sectionId => [$button, $route, $sends, $field]) {
            $body = $section($sectionId);
            // Under the field it tests, with the same route and what it sends.
            $this->assertGreaterThan(strpos($body, 'id="' . $field . '"'), strpos($body, 'id="' . $button . '"'), $button);
            $this->assertMatchesRegularExpression('#id="' . $button . '" class="btn btn-secondary" data-settings-test="' . preg_quote(route($route), '#') . '"' . ($sends ? ' +data-sends="' . $sends . '"' : '(?! *data-sends)') . '#', $body);
            // Not a field: no name, so the save bar never counts it.
            $this->assertMatchesRegularExpression('#<button type="button" id="' . $button . '"(?![^>]*\bname=)[^>]*aria-describedby="' . $button . 'Help"#', $body);
            $this->assertStringContainsString('id="' . $button . 'Help"', $body);
        }
        // None left in the form's closing actions.
        $actions = substr($html, strpos($html, '<div class="form-actions">'));
        $actions = substr($actions, 0, strpos($actions, '</div>'));
        $this->assertStringNotContainsString('data-settings-test', $actions);
    }

    public function test_the_save_bar_is_hidden_outside_the_form_and_submits_it(): void
    {
        $html = $this->page();
        $bar = substr($html, strpos($html, '<div class="settings-savebar"'));
        $bar = substr($bar, 0, strpos($bar, '</div>'));

        $this->assertStringContainsString('id="settingsSaveBar" role="region" aria-label="Unsaved changes" hidden>', $bar);
        $this->assertStringContainsString('You have unsaved changes', $bar);
        $this->assertStringContainsString('<button type="submit" form="settingsForm" class="btn btn-primary btn-sm">Save settings</button>', $bar);
        $this->assertStringContainsString('<button type="button" class="btn btn-ghost btn-sm" data-settings-discard>Discard</button>', $bar);
        $this->assertGreaterThan(strpos($html, '</form>'), strpos($html, 'id="settingsSaveBar"'), 'not inside the form');
    }

    public function test_the_page_has_no_inline_script_and_its_routes_are_data(): void
    {
        $this->assertStringNotContainsString('<script', File::get(resource_path('views/settings/index.blade.php')));

        $html = $this->page();
        $this->assertStringContainsString('data-status-url="' . route('settings.tailscale_status') . '"', $html);
        $this->assertStringContainsString('data-serve-url="' . route('settings.tailscale_serve') . '"', $html);
        $this->assertStringContainsString('data-funnel-url="' . route('settings.tailscale_funnel') . '"', $html);
        $this->assertStringNotContainsString('style="max-width: 16rem;"', $html, 'the source filter is styled from the stylesheet');
    }

    public function test_after_a_failed_save_the_first_error_is_inside_its_section(): void
    {
        $html = $this->from('/settings')->followingRedirects()
            ->post('/settings', ['scrape_min_delay' => '100', 'scrape_max_delay' => '50', 'max_run_minutes' => '150'])
            ->assertOk()->getContent();

        // The page opens at the section holding the first aria-invalid field (settings.js).
        $first = strpos($html, 'aria-invalid="true"');
        $this->assertNotFalse($first);
        $before = substr($html, 0, $first);
        $section = strrpos($before, 'data-settings-section');
        $this->assertStringContainsString('id="settings-scraping" data-settings-section', substr($before, $section - 40));
        $this->assertStringContainsString('<a href="#', $html, 'the summary links to the first field');
    }
}
