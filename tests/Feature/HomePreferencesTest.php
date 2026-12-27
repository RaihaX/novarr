<?php

namespace Tests\Feature;

use App\Novel;
use App\ReadingList;
use App\Services\ReadingLists;
use App\Support\RouteAccess;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Hiding parts of Home, per account (docs/plans/categories-and-home.md): the
 * "Create your first category" card (users.home_category_prompt_off_at) and
 * the Want to read / Favourites shelves (reading_lists.hidden_on_home), from
 * the web's "Home" card and the API. Sign-in off (every call is the owner)
 * unless a test turns it on.
 */
class HomePreferencesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const CARD = 'id="first-category"';

    private const WANTED = 'id="want-to-read-section"';

    private const FAVOURITES = 'id="favourites-section"';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function novel(string $name = 'Home Novel'): Novel
    {
        return Novel::create(['name' => $name, 'status' => 0, 'group_id' => 1, 'medium' => Novel::MEDIUM_NOVEL]);
    }

    private function home(): string
    {
        // A test shares one container across requests; a real request starts
        // with its own CurrentReader (and so the account as stored).
        $this->app->forgetScopedInstances();

        return $this->get('/')->assertOk()->getContent();
    }

    private function hide(User $user, string $kind): void
    {
        ReadingLists::setHiddenOnHome(ReadingLists::builtIn((int) $user->id, $kind), true);
    }

    /** Whether the switch #$id is on in $html (fails when it is not there). */
    private function switchOn(string $html, string $id): bool
    {
        $this->assertSame(1, preg_match('/<input type="checkbox"[^>]*id="' . $id . '"[^>]*>/', $html, $m), $id);

        return str_contains($m[0], 'checked');
    }

    // --- Web Home ------------------------------------------------------------

    public function test_home_shows_the_card_and_want_to_read_by_default(): void
    {
        $html = $this->home();
        $this->assertStringContainsString(self::CARD, $html);
        $this->assertStringContainsString(self::WANTED, $html);
        // Looking makes no list.
        $this->assertSame(0, ReadingList::count());
    }

    public function test_each_is_hidden_by_its_own_flag(): void
    {
        $owner = $this->owner();
        $owner->setCategoryPrompt(false);
        $html = $this->home();
        $this->assertStringNotContainsString(self::CARD, $html);
        $this->assertStringContainsString(self::WANTED, $html);

        $owner->setCategoryPrompt(true);
        $this->hide($owner, ReadingList::KIND_WANT_TO_READ);
        $html = $this->home();
        $this->assertStringContainsString(self::CARD, $html);
        $this->assertStringNotContainsString(self::WANTED, $html);
    }

    public function test_a_hidden_want_to_read_with_series_is_left_out_too(): void
    {
        ReadingLists::setWantToRead((int) $this->owner()->id, $this->novel('Wanted One')->id, true);
        $this->hide($this->owner(), ReadingList::KIND_WANT_TO_READ);

        $response = $this->get('/')->assertOk();
        $response->assertDontSee(self::WANTED, false)->assertDontSee('Wanted One');
        // The list itself is untouched.
        $this->assertCount(1, ReadingLists::wantToReadIds((int) $this->owner()->id));
    }

    public function test_hidden_favourites_are_left_out_of_the_first_run_layout(): void
    {
        ReadingLists::setFavourite((int) $this->owner()->id, $this->novel('Loved One')->id, true);
        $this->assertStringContainsString(self::FAVOURITES, $this->home());

        $this->hide($this->owner(), ReadingList::KIND_FAVOURITES);
        $html = $this->home();
        $this->assertStringNotContainsString('is-categories-first', $html);
        $this->assertStringNotContainsString(self::FAVOURITES, $html);
    }

    public function test_with_categories_a_hidden_shelf_also_leaves_customise_home(): void
    {
        $owner = $this->owner();
        ReadingLists::create((int) $owner->id, 'Manhwa');
        ReadingLists::setFavourite((int) $owner->id, $this->novel()->id, true);

        $html = $this->home();
        $this->assertStringContainsString('is-categories-first', $html);
        foreach ([self::WANTED, self::FAVOURITES, 'data-home-toggle="want_to_read"', 'data-home-toggle="favourites"'] as $part) {
            $this->assertStringContainsString($part, $html);
        }

        $this->hide($owner, ReadingList::KIND_WANT_TO_READ);
        $html = $this->home();
        $this->assertStringNotContainsString(self::WANTED, $html);
        $this->assertStringNotContainsString('data-home-toggle="want_to_read"', $html);
        $this->assertStringContainsString(self::FAVOURITES, $html);
        $this->assertStringContainsString('data-home-toggle="favourites"', $html);

        $this->hide($owner, ReadingList::KIND_FAVOURITES);
        $html = $this->home();
        $this->assertStringNotContainsString(self::FAVOURITES, $html);
        $this->assertStringNotContainsString('data-home-toggle="favourites"', $html);
        // The browser's own two stay.
        $this->assertStringContainsString('data-home-toggle="continue"', $html);
        $this->assertStringContainsString('data-home-toggle="listening"', $html);
    }

    // --- API -----------------------------------------------------------------

    public function test_the_api_reads_and_writes_the_category_prompt(): void
    {
        $this->getJson('/api/v1/meta')->assertJsonPath('home_prefs', true);
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('category_prompt', true);

        $this->patchJson('/api/v1/home/preferences', ['category_prompt' => false])->assertOk()->assertExactJson(['category_prompt' => false]);
        $this->getJson('/api/v1/home')->assertJsonPath('category_prompt', false);
        $this->assertStringNotContainsString(self::CARD, $this->home());

        // Hiding it again keeps when it was first hidden.
        $first = $this->owner()->fresh()->home_category_prompt_off_at;
        $this->assertNotNull($first);
        $this->travel(1)->hours();
        $this->patchJson('/api/v1/home/preferences', ['category_prompt' => false])->assertOk();
        $this->assertTrue($first->equalTo($this->owner()->fresh()->home_category_prompt_off_at));

        $this->patchJson('/api/v1/home/preferences', ['category_prompt' => true])->assertOk()->assertExactJson(['category_prompt' => true]);
        $this->getJson('/api/v1/home')->assertJsonPath('category_prompt', true);
    }

    public function test_the_api_refuses_a_missing_or_unreadable_value(): void
    {
        foreach ([[], ['category_prompt' => null], ['category_prompt' => 'maybe'], ['category_prompt' => [true]]] as $body) {
            $this->patchJson('/api/v1/home/preferences', $body)->assertStatus(422)
                ->assertJsonStructure(['message', 'errors' => ['category_prompt']]);
        }
        $this->assertNull($this->owner()->fresh()->home_category_prompt_off_at);
    }

    public function test_the_choices_are_each_readers_own(): void
    {
        $this->enableSignIn();
        $sam = $this->makeReader();
        $kim = $this->makeReader('kim', 'Kim');

        $this->asToken($this->tokenFor($sam))->patchJson('/api/v1/home/preferences', ['category_prompt' => false])->assertOk();
        $this->hide($sam, ReadingList::KIND_WANT_TO_READ);

        $this->asToken($this->tokenFor($sam))->getJson('/api/v1/home')->assertJsonPath('category_prompt', false);
        $this->asToken($this->tokenFor($kim))->getJson('/api/v1/home')->assertJsonPath('category_prompt', true);

        $this->asSignedIn($sam);
        $html = $this->home();
        $this->assertStringNotContainsString(self::CARD, $html);
        $this->assertStringNotContainsString(self::WANTED, $html);
        $this->asSignedIn($kim);
        $html = $this->home();
        $this->assertStringContainsString(self::CARD, $html);
        $this->assertStringContainsString(self::WANTED, $html);
    }

    // --- The "Home" card -----------------------------------------------------

    public function test_a_reader_sets_and_clears_all_three_on_the_account_page(): void
    {
        $this->enableSignIn();
        $sam = $this->makeReader();
        $kim = $this->makeReader('kim', 'Kim');
        $ids = ['home_category_prompt', 'home_want_to_read', 'home_favourites'];

        $this->asSignedIn($sam);
        $html = $this->get('/account')->assertOk()->assertSee('action="' . route('home.preferences') . '"', false)->getContent();
        foreach ($ids as $id) {
            $this->assertTrue($this->switchOn($html, $id), $id);
        }

        // Nothing ticked: all three off.
        $this->from('/account')->post('/home/preferences')
            ->assertRedirect(url('/account') . '#home')->assertSessionHas('status', 'Your Home choices are saved.');
        $html = $this->get('/account')->assertOk()->assertSee('Your Home choices are saved.')->getContent();
        foreach ($ids as $id) {
            $this->assertFalse($this->switchOn($html, $id), $id);
        }
        $html = $this->home();
        $this->assertStringNotContainsString(self::CARD, $html);
        $this->assertStringNotContainsString(self::WANTED, $html);

        // One of them back on: only that one.
        $this->from('/account')->post('/home/preferences', ['want_to_read' => '1'])->assertRedirect(url('/account') . '#home');
        $html = $this->get('/account')->getContent();
        $this->assertSame([false, true, false], array_map(fn($id) => $this->switchOn($html, $id), $ids));

        $this->from('/account')->post('/home/preferences', ['category_prompt' => '1', 'want_to_read' => '1', 'favourites' => '1'])
            ->assertRedirect(url('/account') . '#home');
        $this->assertTrue($sam->fresh()->showsCategoryPrompt());
        $this->assertSame(0, ReadingList::where('user_id', $sam->id)->where('hidden_on_home', true)->count());

        // Nobody else's changed.
        $this->assertTrue($kim->fresh()->showsCategoryPrompt());
        $this->assertSame(0, ReadingList::where('user_id', $kim->id)->count());
    }

    public function test_saying_shown_makes_no_list_and_a_bad_value_changes_nothing(): void
    {
        $this->post('/home/preferences', ['category_prompt' => '1', 'want_to_read' => '1', 'favourites' => '1'])->assertRedirect();
        $this->assertSame(0, ReadingList::count());

        $this->post('/home/preferences', ['want_to_read' => 'maybe'])->assertSessionHasErrors('want_to_read');
        $this->assertSame(0, ReadingList::count());
        $this->assertTrue($this->owner()->fresh()->showsCategoryPrompt());
    }

    public function test_with_sign_in_off_the_owner_has_the_card_in_settings(): void
    {
        $this->get('/account')->assertNotFound();
        $html = $this->get('/settings')->assertOk()->assertSee('href="#home"', false)->getContent();
        $this->assertTrue($this->switchOn($html, 'home_category_prompt'));

        $this->from('/settings')->post('/home/preferences', ['favourites' => '1'])
            ->assertRedirect(url('/settings') . '#home')->assertSessionHas('status');
        $html = $this->get('/settings')->assertOk()->getContent();
        $this->assertFalse($this->switchOn($html, 'home_category_prompt'));
        $this->assertFalse($this->switchOn($html, 'home_want_to_read'));
        $this->assertTrue($this->switchOn($html, 'home_favourites'));
        $this->assertStringNotContainsString(self::CARD, $this->home());

        // With sign-in on it is on the Account page instead.
        $owner = $this->enableSignIn();
        $this->asSignedIn($owner)->get('/settings')->assertOk()->assertDontSee('id="home_category_prompt"', false);
        $this->get('/account')->assertOk()->assertSee('id="home_category_prompt"', false);
    }

    public function test_without_a_referring_page_it_goes_to_the_page_with_the_card(): void
    {
        $this->post('/home/preferences')->assertRedirect(route('settings.index') . '#home');
        $this->enableSignIn();
        $sam = $this->makeReader();
        $this->asSignedIn($sam)->post('/home/preferences')->assertRedirect(route('account') . '#home');
    }

    public function test_both_routes_are_reader_routes(): void
    {
        foreach (['home.preferences', 'api.v1.home.preferences'] as $name) {
            $this->assertSame(RouteAccess::READER, RouteAccess::classify(app('router')->getRoutes()->getByName($name)), $name);
        }
    }
}
