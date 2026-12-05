<?php

namespace Tests\Feature;

use App\Http\Controllers\PrivacyController;
use App\Support\RouteAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * GET /privacy (App\Http\Controllers\PrivacyController): public with sign-in
 * on and off, on the home network and the public address; the operator and
 * contact from config (novarr.privacy.*) or the fallback wording; the
 * sign-in history's real retention.
 */
class PrivacyPageTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const PUBLIC = 'http://read.example.com';

    public function test_the_route_is_public_and_throttled_like_the_android_page(): void
    {
        $route = Route::getRoutes()->getByName('privacy');

        $this->assertNotNull($route);
        $this->assertSame('privacy', $route->uri());
        $this->assertSame(RouteAccess::PUBLIC, RouteAccess::classify($route));
        $this->assertFalse(RouteAccess::needsSignInOn($route));
        $this->assertContains('throttle:novarr-download', $route->gatherMiddleware());
    }

    public function test_the_page_answers_without_signing_in_when_sign_in_is_on(): void
    {
        $this->enableSignIn();

        $this->asNobody()->get('/privacy')
            ->assertOk()
            ->assertSee('<title>Privacy · ', false)
            ->assertSee('id="delete"', false)
            ->assertSee('Last updated: ' . PrivacyController::LAST_UPDATED)
            // The guest shell: no navigation that needs a sign-in.
            ->assertDontSee('id="navSearchForm"', false);
    }

    public function test_the_page_answers_with_sign_in_off(): void
    {
        $this->asNobody()->get('/privacy')->assertOk()->assertSee('What is stored');
    }

    public function test_the_page_answers_on_the_public_address_with_sign_in_on_and_off(): void
    {
        config(['novarr.public_hosts' => ['read.example.com']]);

        // (The public host's headers prove the request counted as the public address.)
        $this->asNobody()->get(self::PUBLIC . '/privacy')->assertOk()->assertSee('What is stored')
            ->assertHeader('X-Robots-Tag', \App\Http\Middleware\HardenPublicAddress::ROBOTS);
        $this->asNobody()->get(self::PUBLIC . '/')->assertStatus(403);

        $this->enableSignIn();
        $this->asNobody()->get(self::PUBLIC . '/privacy')->assertOk()->assertSee('What is stored');
    }

    public function test_a_signed_in_reader_sees_it_too(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();

        $this->asSignedIn($reader)->get('/privacy')->assertOk()->assertSee('What is stored');
    }

    public function test_the_operator_and_an_email_contact_are_shown(): void
    {
        config(['novarr.privacy.operator' => 'Alex Example', 'novarr.privacy.contact' => 'privacy@example.com']);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('<strong id="privacyOperator">Alex Example</strong>', false)
            ->assertSee('href="mailto:privacy@example.com"', false)
            ->assertDontSee('id="privacyContactFallback"', false);
    }

    public function test_without_configuration_the_fallback_wording_is_used(): void
    {
        config(['novarr.privacy.operator' => null, 'novarr.privacy.contact' => null]);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('<strong id="privacyOperator">the person who runs this Novarr server</strong>', false)
            ->assertSee('ask the person who invited you')
            ->assertDontSee('mailto:', false)
            ->assertDontSee('id="privacyContactLink"', false);
    }

    public function test_a_url_contact_is_a_link(): void
    {
        config(['novarr.privacy.contact' => 'https://example.com/contact']);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('href="https://example.com/contact"', false)
            ->assertDontSee('mailto:', false);
    }

    public function test_a_contact_that_is_neither_is_shown_as_written_without_a_link(): void
    {
        config(['novarr.privacy.contact' => 'Ask Alex at the book club']);

        $this->get('/privacy')
            ->assertOk()
            ->assertSee('<span id="privacyContactText">Ask Alex at the book club</span>', false)
            ->assertDontSee('id="privacyContactLink"', false);
    }

    public function test_contact_parsing(): void
    {
        $this->assertNull(PrivacyController::contact(null));
        $this->assertNull(PrivacyController::contact('  '));
        $this->assertSame(['text' => 'a@b.co', 'href' => 'mailto:a@b.co'], PrivacyController::contact(' mailto:a@b.co '));
        $this->assertSame(['text' => 'http://x.test/p', 'href' => 'http://x.test/p'], PrivacyController::contact('http://x.test/p'));
        // Never a link to anything but http(s) or an email address.
        $this->assertSame(['text' => 'javascript:alert(1)', 'href' => null], PrivacyController::contact('javascript:alert(1)'));
    }

    public function test_the_configured_sign_in_history_days_are_printed(): void
    {
        config(['novarr.auth_log_days' => 45]);
        $this->get('/privacy')->assertOk()->assertSee('Sign-in records are kept for 45 days.');

        config(['novarr.auth_log_days' => 0]);
        $this->get('/privacy')->assertOk()
            ->assertSee('keeps sign-in records, and the internet addresses stored with your reading, until the operator removes them.')
            ->assertDontSee('Sign-in records are kept for');
    }

    public function test_the_sign_in_page_links_to_it(): void
    {
        $this->enableSignIn();

        $this->asNobody()->get('/login')->assertOk()
            ->assertSee('href="' . route('privacy') . '"', false);
    }
}
