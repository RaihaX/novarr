<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Markup the offline shell and page scripts depend on.
 */
class OfflineShellViewsTest extends TestCase
{
    public function test_offline_page_links_to_the_cached_downloads_page(): void
    {
        $html = $this->get('/offline')->assertOk()->getContent();

        $this->assertStringContainsString('href="' . route('library') . '"', $html);
        $this->assertStringNotContainsString('href="' . route('novels.index') . '" class="btn btn-primary"', $html);
    }

    public function test_offline_page_shows_the_offline_text_until_the_script_finds_the_server(): void
    {
        $html = $this->get('/offline')->assertOk()->getContent();

        // Without JS (or while really offline) the offline text is what shows.
        $this->assertMatchesRegularExpression('#<div data-offline-when="offline">\s*<h1 class="offline-title">You\'re offline</h1>#', $html);
        // The "back online" block waits hidden, with Home as its main action.
        $this->assertMatchesRegularExpression('#<div data-offline-when="online" hidden>.*?You\'re back online.*?href="' . preg_quote(route('home'), '#') . '" class="btn btn-primary">Home</a>.*?href="' . preg_quote(route('library'), '#') . '"#s', $html);
        // A same-origin address the service worker does not answer from its cache.
        $this->assertStringContainsString('data-offline-page data-probe-url="/up"', $html);
        $this->get('/up')->assertOk();
    }

    public function test_downloads_page_has_storage_usage_and_persistence_notes(): void
    {
        $html = $this->get('/library')->assertOk()->getContent();

        $this->assertStringContainsString('id="dlStorageNote"', $html);
        $this->assertStringContainsString('id="dlPersistNote"', $html);
        $this->assertStringContainsString('storageStatus', $html);
    }

    public function test_log_live_tail_stops_when_the_page_is_left(): void
    {
        $name = 'offline-shell-test.log';
        $path = storage_path('logs/' . $name);
        File::put($path, "[2026-11-14 12:00:00] local.INFO: hello\n");

        try {
            $html = $this->get(route('logs.show', $name))->assertOk()->getContent();
        } finally {
            File::delete($path);
        }

        foreach (['turbo:before-render', 'turbo:before-cache', 'pagehide'] as $event) {
            $this->assertStringContainsString("'{$event}', stopLive", $html);
        }
    }
}
