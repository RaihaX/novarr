<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /readers/now and GET /activity/downloads feed their pages' refreshing
 * panels (partials/refresh-sections). Opened in the address bar they send a
 * person to the page instead of a bare fragment / raw JSON; the panels'
 * own requests always get the fragment / JSON (App\Support\PanelRequest).
 */
class PanelEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private const NAVIGATION = [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Dest' => 'document',
    ];

    /** What the panel script's fetch() sends (Sec-Fetch-* as a browser adds them). */
    private const PANEL = [
        'Accept' => 'application/json, text/html',
        'X-Novarr-Panel' => '1',
        'Sec-Fetch-Mode' => 'cors',
        'Sec-Fetch-Dest' => 'empty',
    ];

    public function test_opening_readers_now_in_the_address_bar_goes_to_the_readers_page(): void
    {
        $this->withHeaders(self::NAVIGATION)->get('/readers/now?medium=manga')
            ->assertRedirect(route('readers.index', ['medium' => 'manga']));
        // Sec-Fetch-Dest alone marks a navigation too.
        $this->withHeaders(['Sec-Fetch-Dest' => 'document'])->get('/readers/now')->assertRedirect(route('readers.index'));
    }

    public function test_the_readers_panel_refresh_still_gets_the_fragment(): void
    {
        $this->withHeaders(self::PANEL)->get('/readers/now')->assertOk()->assertSee('Nobody is reading right now.');
        // Without the marker, a background fetch (not a navigation) is a panel request too.
        $this->withHeaders(['Accept' => 'application/json, text/html', 'Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'])
            ->get('/readers/now')->assertOk()->assertSee('Nobody is reading right now.');
        // A browser that sends no Sec-Fetch-* headers: the fragment, as before.
        $this->get('/readers/now')->assertOk()->assertSee('Nobody is reading right now.');
    }

    public function test_opening_activity_downloads_in_the_address_bar_goes_to_the_activity_page(): void
    {
        $this->withHeaders(self::NAVIGATION)->get('/activity/downloads')->assertRedirect(route('activity.index'));
    }

    public function test_the_activity_panel_refresh_still_gets_json(): void
    {
        $this->withHeaders(self::PANEL)->get('/activity/downloads')->assertOk()->assertJsonStructure(['html']);
        // Asking for JSON, or the panel marker, wins even on a navigation-looking request.
        $this->withHeaders(self::NAVIGATION + ['X-Novarr-Panel' => '1'])->get('/activity/downloads')->assertOk()->assertJsonStructure(['html']);
        $this->withHeaders(['Sec-Fetch-Mode' => 'navigate'])->getJson('/activity/downloads')->assertOk()->assertJsonStructure(['html']);
        $this->withHeaders(['Sec-Fetch-Mode' => 'navigate', 'X-Requested-With' => 'XMLHttpRequest'])->get('/activity/downloads')->assertOk();
    }

    public function test_the_panel_script_marks_its_requests(): void
    {
        $html = $this->get(route('activity.index'))->assertOk()->getContent();
        $this->assertStringContainsString("'X-Novarr-Panel': '1'", $html);
    }
}
