<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Validation messages name a field the way its form labels it, never by
 * its internal key: "The source page format is invalid.", not "The
 * translator url format is invalid." (resources/lang/en/validation.php
 * attributes; a key labelled differently per form named where it is checked).
 */
class ValidationNamesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * Every message: no underscore, none of the form's internal keys (as
     * Laravel would spell them: "translator url"), and the named ones as expected.
     *
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $keys
     */
    private function assertPlain(array $errors, array $keys): void
    {
        $this->assertNotSame([], $errors, 'the form refused something');
        foreach ($errors as $field => $messages) {
            foreach ($messages as $message) {
                $this->assertStringNotContainsString('_', $message, "{$field}: {$message}");
                foreach ($keys as $key) {
                    // Its words only inside its label ("daily summary time" may say "summary time").
                    $spelled = str_replace('_', ' ', $key);
                    $label = (string) trans("validation.attributes.{$key}");
                    if (str_contains($key, '_')) {
                        $this->assertStringNotContainsStringIgnoringCase($spelled, str_ireplace($label, '', $message), "{$field}: {$message}");
                    }
                }
            }
        }
    }

    /** @return array<string, list<string>> */
    private function sessionErrors(string $bag = 'default'): array
    {
        return session('errors')->getBag($bag)->messages();
    }

    public function test_edit_series(): void
    {
        $novel = Novel::create(['name' => 'Edit Me', 'status' => 1, 'group_id' => 1, 'translator_url' => 'https://example.test/edit-me']);
        $input = [
            'name' => 'Edit Me', 'translator_url' => 'not a link', 'novelupdates_url' => 'nope', 'chapter_url' => 'nope',
            'alternative_url' => 'nope', 'no_of_chapters' => '-1', 'group_id' => '999', 'language_id' => '999',
            'origin_language' => 'xx', 'series_index' => '-2',
        ];
        $this->from(route('novels.edit', $novel->id))->put(route('novels.update', $novel->id), $input)->assertRedirect();

        $errors = $this->sessionErrors();
        $this->assertPlain($errors, array_keys($input));
        $this->assertSame(['The source page format is invalid.'], $errors['translator_url']);
        $this->assertSame(['The total chapters must be at least 0.'], $errors['no_of_chapters']);
        $this->assertSame(['The number in series must be at least 0.'], $errors['series_index']);
        $this->assertSame(['The selected original language is invalid.'], $errors['origin_language']);
    }

    public function test_settings(): void
    {
        $input = [
            'kindle_email' => 'nope', 'summary_email' => 'nope', 'flaresolverr_url' => 'nope', 'summary_time' => '25:99',
            'notification_webhook_url' => 'nope', 'scrape_min_delay' => '9999', 'scrape_fastest_delay' => 'x', 'min_chapter_words' => '1',
            'max_chapters_per_novel_per_run' => '9999', 'max_parallel_lanes' => '0', 'snapshots_keep_per_novel' => '99',
            'snapshots_days' => '0', 'requests_max_pending' => '-1',
        ];
        $this->from(route('settings.index'))->post(route('settings.update'), $input)->assertRedirect();

        $errors = $this->sessionErrors();
        $this->assertPlain($errors, array_keys($input));
        $this->assertSame(['The snapshot retention must be at least 1.'], $errors['snapshots_days']);
        $this->assertSame(['The FlareSolverr URL format is invalid.'], $errors['flaresolverr_url']);
        $this->assertSame(['The Kindle email must be a valid email address.'], $errors['kindle_email']);
    }

    public function test_the_owner_approving_a_request_with_a_bad_page(): void
    {
        $owner = $this->enableSignIn();
        $request = NovelRequest::create(['user_id' => $owner->id, 'title' => 'Wanted', 'normalized_title' => 'wanted', 'medium' => 'novel', 'status' => 'pending']);

        $response = $this->asToken($this->tokenFor($owner))
            ->postJson("/api/v1/requests/{$request->id}/approve", ['url' => 'not a link', 'novel_id' => 'x'])->assertStatus(422);

        $errors = $response->json('errors');
        $this->assertPlain($errors, ['novel_id']);
        $this->assertSame(['The series page format is invalid.'], $errors['url']);
        $this->assertSame(['The series must be an integer.'], $errors['novel_id']);
    }

    public function test_every_attribute_name_is_plain(): void
    {
        foreach ((array) trans('validation.attributes') as $key => $name) {
            $this->assertMatchesRegularExpression('/^[A-Za-z][A-Za-z0-9 \-]*$/', $name, $key);
            $message = Validator::make([$key => 'x'], [$key => 'integer'])->errors()->first();
            $this->assertStringNotContainsString('_', $message, $key);
        }
    }
}
