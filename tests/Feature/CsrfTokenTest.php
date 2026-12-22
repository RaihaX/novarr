<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * GET /csrf-token (App\Http\Controllers\CsrfTokenController): what a tab
 * left open longer than its session asks for before sending a write again.
 */
class CsrfTokenTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    /** The framework skips the token check in tests; these need the real one. */
    private function enforceCsrf(): void
    {
        $this->app->bind(ValidateCsrfToken::class, fn($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_a_signed_in_reader_gets_the_token_and_it_is_never_stored(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();

        $response = $this->withBrowser($this->webSignIn('sam', self::READER_PASSWORD))->getJson('/csrf-token')->assertOk();

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($reader->id, $response->json('reader'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_the_token_is_accepted_by_the_next_write(): void
    {
        $this->enableSignIn();
        $this->makeReader();
        [$novel, $chapters] = $this->novelWithChapters('Token Novel', 1);
        $browser = $this->webSignIn('sam', self::READER_PASSWORD);
        $this->enforceCsrf();

        // A web route and one of the web UI's own API calls (ApiSession).
        $writes = [
            ['POST', route('novels.bulk'), ['action' => 'read', 'ids' => [$novel->id]]],
            ['POST', "/api/v1/chapters/{$chapters[1]->id}/read", ['read' => true]],
        ];
        foreach ($writes as [$method, $url, $body]) {
            $this->withBrowser($browser)->json($method, $url, $body, ['X-CSRF-TOKEN' => 'an-old-token'])->assertStatus(419);
            $token = $this->withBrowser($browser)->getJson('/csrf-token')->assertOk()->json('token');
            $this->withBrowser($browser)->json($method, $url, $body, ['X-CSRF-TOKEN' => $token])->assertOk();
        }
    }

    public function test_signed_out_is_refused_like_the_other_json_routes(): void
    {
        $this->enableSignIn();

        $this->asNobody()->getJson('/csrf-token')->assertStatus(401)
            ->assertJson(['code' => 'unauthenticated'])->assertJsonMissingPath('token');
    }

    public function test_with_sign_in_off_the_owner_gets_one(): void
    {
        $response = $this->getJson('/csrf-token')->assertOk();

        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($this->owner()->id, $response->json('reader'));
    }
}
