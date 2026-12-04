<?php

namespace Tests\Feature;

use App\Novel;
use App\Support\FieldErrors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Server-side validation errors look and behave the same on every form
 * (App\Support\FieldErrors, components/field-error and form-errors): the
 * field has is-invalid, aria-invalid and aria-describedby pointing at its
 * message right under it; several errors add a focused summary at the top
 * that links to the first; the browser's own bubbles are off (novalidate).
 */
class ValidationStyleTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** The input with this id: invalid, described by its message, which sits right after it. */
    private function assertFieldError(string $html, string $inputId, string $message, ?string $also = null): void
    {
        $describedBy = trim(($also ? $also . ' ' : '') . $inputId . '-error');
        $this->assertMatchesRegularExpression('#<(input|select|textarea)\b[^>]*\bid="' . $inputId . '"[^>]*class="[^"]*\bis-invalid\b[^"]*"[^>]*aria-invalid="true" aria-describedby="' . $describedBy . '"#s', $html, $inputId);
        $this->assertMatchesRegularExpression('#<div class="invalid-feedback d-block" id="' . $inputId . '-error">\s*' . preg_quote(e($message), '#') . '#', $html, $inputId);
    }

    private function assertSummary(string $html, int $count, string $firstId): void
    {
        $this->assertMatchesRegularExpression('#<div class="alert alert-danger form-errors-summary[^"]*" role="alert" tabindex="-1" autofocus data-form-errors>\s*There are ' . $count . ' problems with this form\.\s*<a href="\#' . $firstId . '" class="alert-link">Go to the first</a>#', $html);
    }

    public function test_edit_series(): void
    {
        $novel = Novel::create(['name' => 'Edit Me', 'status' => 1, 'group_id' => 1, 'translator_url' => 'https://example.test/edit-me']);
        $edit = route('novels.edit', $novel->id);

        $html = $this->get($edit)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<form method="POST" action="' . preg_quote(route('novels.update', $novel->id), '#') . '" enctype="multipart/form-data" novalidate>#', $html);
        $this->assertStringNotContainsString('data-form-errors', $html);
        $this->assertStringNotContainsString('is-invalid', $html);
        // Help text stays described without an error.
        $this->assertStringContainsString('aria-describedby="translatorUrlHelp"', $html);

        $html = $this->from($edit)->followingRedirects()
            ->put(route('novels.update', $novel->id), ['name' => '', 'translator_url' => 'not a link'])->getContent();
        $this->assertSummary($html, 2, 'name');
        $this->assertFieldError($html, 'name', 'The name field is required.');
        $this->assertFieldError($html, 'translator_url', 'The source page format is invalid.', 'translatorUrlHelp');
        // Said once each: under its field, not also in a list above the form.
        $this->assertSame(1, substr_count($html, 'The name field is required.'));
    }

    public function test_add_series_with_one_error_has_no_summary(): void
    {
        $create = route('novels.create');
        $this->assertStringContainsString('novalidate', $this->get($create)->assertOk()->getContent());

        $html = $this->from($create)->followingRedirects()->post(route('novels.store'), ['name' => ''])->getContent();
        $this->assertFieldError($html, 'name', 'The name field is required.');
        $this->assertStringNotContainsString('data-form-errors', $html);
    }

    public function test_settings(): void
    {
        $html = $this->from(route('settings.index'))->followingRedirects()
            ->post(route('settings.update'), ['max_run_minutes' => '500', 'snapshots_days' => '0'])->getContent();
        $this->assertSummary($html, 2, 'max_run_minutes');
        $this->assertFieldError($html, 'max_run_minutes', 'The max run length can be 140 minutes at most.');
        $this->assertFieldError($html, 'snapshots_days', 'The snapshot retention must be at least 1.');
        // The old banner is gone: the summary says it once.
        $this->assertStringNotContainsString('Please correct the highlighted fields below.', $html);
    }

    public function test_book_upload(): void
    {
        $upload = route('books.upload');
        $html = $this->from($upload)->followingRedirects()->post(route('books.upload.store'), [])->getContent();
        $this->assertFieldError($html, 'epub', 'Choose an ePub file to upload.', 'epubHelp');
        $this->assertStringContainsString('class="book-upload-form" novalidate>', $html);
        // Not also in a block above the form.
        $this->assertSame(1, substr_count($html, 'Choose an ePub file to upload.'));
    }

    public function test_readers_page_forms_with_their_own_error_bags(): void
    {
        $this->asSignedIn($this->enableSignIn());
        $users = route('settings.users');

        $html = $this->from($users)->followingRedirects()->post(route('settings.users.store'), ['name' => '', 'username' => '', 'password' => 'short'])->getContent();
        $this->assertSummary($html, 3, 'add-name');
        $this->assertFieldError($html, 'add-name', 'Enter a name.');
        $this->assertFieldError($html, 'add-password', \App\Support\AccountRules::PASSWORD_SHORT);
        $this->assertStringContainsString('action="' . route('settings.users.store') . '" novalidate>', $html);

        $html = $this->from($users)->followingRedirects()->post(route('settings.users.invites.store'), ['name' => 'Sam', 'email' => 'nope'])->getContent();
        $this->assertFieldError($html, 'invite-email', \App\Support\AccountRules::EMAIL_FORMAT);
        // The other forms on the page are not marked.
        $this->assertStringNotContainsString('id="add-name-error"', $html);
    }

    public function test_the_helper(): void
    {
        $errors = (new ViewErrorBag())->put('default', new MessageBag(['epub.1' => ['Only ePub files (.epub) can be added.'], 'name' => ['Required.']]))
            ->put('password', new MessageBag(['password' => ['Too short.']]));

        $this->assertSame('aria-invalid="true" aria-describedby="name-error"', FieldErrors::attributes($errors, 'name', 'name'));
        $this->assertSame('aria-describedby="help"', FieldErrors::attributes($errors, 'author', 'author', 'help'));
        $this->assertSame('', FieldErrors::attributes($errors, 'author', 'author'));
        $this->assertSame('aria-invalid="true" aria-describedby="help new_password-error"', FieldErrors::attributes($errors, 'password', 'new_password', 'help', 'password'));
        $this->assertSame('', FieldErrors::attributes($errors, 'password', 'new_password'), 'another bag');
        // An array field counts its items' errors.
        $this->assertSame(['Only ePub files (.epub) can be added.'], FieldErrors::messages($errors, 'epub'));
        $this->assertSame(['name' => 'Required.', 'epub' => 'Only ePub files (.epub) can be added.'], FieldErrors::forFields($errors, ['name', 'author', 'epub']));
        $this->assertSame('There is 1 problem with this form.', FieldErrors::summary(1));
        $this->assertSame('There are 2 problems with this form.', FieldErrors::summary(2));
        // A message for a field the form does not show is not lost.
        $this->assertSame(['Required.'], FieldErrors::others($errors, ['epub']));
        $this->assertSame([], FieldErrors::others($errors, ['epub', 'name']));
    }
}
