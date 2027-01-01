<?php

namespace Tests\Feature;

use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The edit page in the owner's words: titled by medium, plain labels, the
 * synopsis as text, and a book's or comic's form leaving the fields it does
 * not show as they were.
 */
class NovelEditFormTest extends TestCase
{
    use RefreshDatabase;

    /** Columns a book or comic form does not show (they belong to scraped series). */
    private const SCRAPE_COLUMNS = ['translator_url', 'chapter_url', 'alternative_url', 'novelupdates_url', 'novelupdates_match_score', 'origin_language', 'group_id'];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::put('dashboard_attention', [], 900);
        Bus::fake([\App\Jobs\PushBookToCalibre::class]);
        // The form's Group list (the series below are in group 1).
        \Illuminate\Support\Facades\DB::table('groups')->insert(['id' => 1, 'label' => 'Source', 'url' => 'https://group.test', 'created_at' => now()]);
    }

    private function series(string $name, array $attrs = []): Novel
    {
        return Novel::create(array_merge([
            'name' => $name,
            'author' => 'Plain Writer',
            'status' => 0,
            'group_id' => 1,
            'no_of_chapters' => 10,
        ], $attrs));
    }

    /**
     * The edit form's fields as a browser would send them unchanged: every
     * named input, select and textarea (checkboxes only when checked).
     */
    private function formData(string $html): array
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($dom);
        $form = $xpath->query('//form[@method="POST"][.//input[@name="_method"][@value="PUT"]]')->item(0);
        $this->assertNotNull($form, 'the edit form');

        $data = [];
        foreach ($xpath->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            $name = $field->getAttribute('name');
            $type = strtolower($field->getAttribute('type'));
            if ($field->nodeName === 'input' && $type === 'file') continue;
            if ($field->nodeName === 'input' && in_array($type, ['checkbox', 'radio'], true) && !$field->hasAttribute('checked')) continue;
            $value = match ($field->nodeName) {
                'textarea' => $field->textContent,
                'select' => ($xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0))?->getAttribute('value') ?? '',
                default => $field->getAttribute('value'),
            };
            if (str_ends_with($name, '[]')) $data[substr($name, 0, -2)][] = $value;
            else $data[$name] = $value;
        }

        return $data;
    }

    public function test_the_page_is_worded_by_medium(): void
    {
        $cases = [
            'web novel' => [$this->series('Frost Heir', ['translator_url' => 'https://source.test/frost']), 'Edit web novel', 'Web novel #'],
            'manga' => [$this->series('Ink Blade', ['medium' => 'manga', 'translator_url' => 'https://suwayomi.test/manga/3']), 'Edit manga', 'Manga #'],
            'book' => [$this->series('Defiant', ['medium' => 'book', 'translator_url' => 'book://library/abc']), 'Edit book', 'Book #'],
            'comic' => [$this->series('Saga', ['medium' => 'comic', 'translator_url' => 'comic://library/saga']), 'Edit comic', 'Comic #'],
        ];

        foreach ($cases as $medium => [$series, $heading, $kicker]) {
            $html = $this->get(route('novels.edit', $series->id))->assertOk()->getContent();
            $this->assertStringContainsString('<h1 class="page-title mb-0">' . $heading . '</h1>', $html, $medium);
            $this->assertStringContainsString($kicker . $series->id, $html, $medium);
            $this->assertStringNotContainsString('Edit novel', $html, $medium);
            foreach (['translator_url —', 'TOC scraping', 'novel:origin', 'score of', 'NovelArrow URLs', 'Chapter URL base'] as $developer) {
                $this->assertStringNotContainsString($developer, $html, "{$medium}: {$developer}");
            }
        }

        $novel = $this->get(route('novels.edit', $cases['web novel'][0]->id))->getContent();
        $this->assertStringContainsString('<label for="translator_url" class="form-label">Source page</label>', $novel);
        $this->assertStringContainsString('The page Novarr reads the chapter list from.', $novel);
        $this->assertStringContainsString('Chapter address prefix', $novel);
        $this->assertStringContainsString('name="novelupdates_url"', $novel);

        // A manga reads from its source but is never looked up on NovelUpdates.
        $manga = $this->get(route('novels.edit', $cases['manga'][0]->id))->getContent();
        $this->assertStringContainsString('name="translator_url"', $manga);
        $this->assertStringNotContainsString('name="novelupdates_url"', $manga);

        // A book and a comic: none of the scraping fields.
        foreach (['book', 'comic'] as $medium) {
            $html = $this->get(route('novels.edit', $cases[$medium][0]->id))->getContent();
            foreach (['translator_url', 'chapter_url', 'alternative_url', 'novelupdates_url'] as $field) {
                $this->assertStringNotContainsString('name="' . $field . '"', $html, "{$medium}: {$field}");
            }
        }
    }

    public function test_saving_says_the_medium(): void
    {
        $book = $this->series('Defiant', ['medium' => 'book', 'translator_url' => 'book://library/abc']);
        $this->put(route('novels.update', $book->id), ['name' => 'Defiant'])->assertRedirect(route('novels.show', $book->id))->assertSessionHas('status', 'Book updated.');

        $novel = $this->series('Frost Heir');
        $this->put(route('novels.update', $novel->id), ['name' => 'Frost Heir'])->assertSessionHas('status', 'Web novel updated.');
    }

    public function test_the_other_original_language_shows_only_for_translated_from_another_language(): void
    {
        $auto = $this->series('Auto Rain', ['origin' => 'translated', 'origin_language' => 'vi', 'origin_source' => 'inferred']);
        $this->assertMatchesRegularExpression('#id="originLanguageField"\s+hidden#', $this->get(route('novels.edit', $auto->id))->getContent());

        $mine = $this->series('Mine Rain', ['origin' => 'translated', 'origin_language' => 'vi', 'origin_source' => 'manual', 'origin_confidence' => 'high']);
        $html = $this->get(route('novels.edit', $mine->id))->getContent();
        $this->assertMatchesRegularExpression('#<option value="translated"\s+selected#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="originLanguageField"\s+hidden#', $html);

        // Saved with Auto (the hidden field still sent): the stored language is left alone.
        $this->put(route('novels.update', $auto->id), $this->formData($this->get(route('novels.edit', $auto->id))->getContent()))->assertRedirect();
        $this->assertSame(['vi', 'inferred'], [$auto->fresh()->origin_language, $auto->fresh()->origin_source]);
    }

    public function test_the_synopsis_is_edited_as_text_and_kept_when_unchanged(): void
    {
        $stored = "<p>The <em>heir</em> &amp; her sword.</p>\n<p>Book two<br>begins.</p>";
        $novel = $this->series('Frost Heir', ['description' => $stored, 'translator_url' => 'https://source.test/frost']);

        $html = $this->get(route('novels.edit', $novel->id))->getContent();
        $this->assertStringNotContainsString('&lt;p&gt;', $html, 'no markup in the textarea');
        $form = $this->formData($html);
        $this->assertSame("The heir & her sword.\n\nBook two\nbegins.", $form['description']);

        // Saved as shown (a browser sends \r\n): the stored HTML stays byte for byte.
        $form['description'] = str_replace("\n", "\r\n", $form['description']);
        $this->put(route('novels.update', $novel->id), $form)->assertRedirect();
        $this->assertSame($stored, $novel->fresh()->description);

        // Edited: escaped paragraphs.
        $form['description'] = "A new <b>start</b>.\r\n\r\nSecond line.";
        $this->put(route('novels.update', $novel->id), $form)->assertRedirect();
        $this->assertSame("<p>A new &lt;b&gt;start&lt;/b&gt;.</p>\n<p>Second line.</p>", $novel->fresh()->description);
    }

    public function test_saving_a_books_form_leaves_the_fields_it_does_not_show_as_they_were(): void
    {
        foreach (['book' => 'book://library/abc123', 'comic' => 'comic://library/saga'] as $medium => $url) {
            $series = $this->series("A {$medium}", [
                'medium' => $medium,
                'translator_url' => $url,
                'chapter_url' => 'https://old.test/chapters/',
                'alternative_url' => 'https://old.test/alt/',
                'novelupdates_url' => 'https://www.novelupdates.com/series/a-thing/',
                'novelupdates_match_score' => 0.42,
                'origin' => 'original',
                'origin_language' => 'en',
                'description' => '<p>Kept <i>as</i> is.</p>',
            ]);
            $before = $series->fresh()->only([...self::SCRAPE_COLUMNS, 'description']);

            $form = $this->formData($this->get(route('novels.edit', $series->id))->assertOk()->getContent());
            foreach (['translator_url', 'chapter_url', 'alternative_url', 'novelupdates_url', 'group_id'] as $field) {
                $this->assertArrayNotHasKey($field, $form, "{$medium}: {$field} is not on the form");
            }
            $form['name'] = "A {$medium} renamed";
            $this->put(route('novels.update', $series->id), $form)->assertRedirect()->assertSessionHasNoErrors();

            $after = $series->fresh();
            $this->assertSame("A {$medium} renamed", $after->name);
            $this->assertSame($before, $after->only([...self::SCRAPE_COLUMNS, 'description']), $medium);
        }
    }

    // --- Fiction or non-fiction (books) ---------------------------------------

    public function test_a_books_fiction_choice_is_saved_and_handed_back(): void
    {
        $book = $this->series('Defiant', ['medium' => 'book', 'translator_url' => 'book://library/abc']);
        $book->tags()->attach(\App\Tag::create(['name' => 'Fantasy'])->id);
        $form = fn(): array => $this->formData($this->get(route('novels.edit', $book->id))->assertOk()->getContent());

        $html = $this->get(route('novels.edit', $book->id))->assertOk()->getContent();
        $this->assertStringContainsString('Work it out from the genres', $html);
        $this->assertStringContainsString('Worked out from its genres: fiction.', $html);
        $this->assertSame('', $form()['fiction_override']);

        // Sent unchanged: still worked out.
        $this->put(route('novels.update', $book->id), $form())->assertRedirect();
        $this->assertNull($book->fresh()->fiction_override);

        $this->put(route('novels.update', $book->id), ['fiction_override' => '0'] + $form())->assertRedirect();
        $this->assertFalse($book->fresh()->fiction_override);
        $this->assertSame('0', $form()['fiction_override']);
        // What the tags say is still shown, and the tags are as they were.
        $this->get(route('novels.edit', $book->id))->assertSee('Worked out from its genres: fiction.');
        $this->assertSame(['Fantasy'], $book->tags()->pluck('name')->all());

        $this->put(route('novels.update', $book->id), ['fiction_override' => '1'] + $form())->assertRedirect();
        $this->assertTrue($book->fresh()->fiction_override);

        // An update that does not send it leaves it; blank hands it back.
        $this->put(route('novels.update', $book->id), ['name' => 'Defiant'])->assertRedirect();
        $this->assertTrue($book->fresh()->fiction_override);
        $this->put(route('novels.update', $book->id), ['fiction_override' => ''] + $form())->assertRedirect();
        $this->assertNull($book->fresh()->fiction_override);

        $this->put(route('novels.update', $book->id), ['fiction_override' => 'maybe'])->assertSessionHasErrors('fiction_override');
    }

    public function test_only_a_book_is_asked_whether_it_is_fiction(): void
    {
        foreach (['novel' => 'https://source.test/frost', 'manga' => 'https://suwayomi.test/manga/3', 'comic' => 'comic://library/saga'] as $medium => $url) {
            $series = $this->series("A {$medium}", ['medium' => $medium, 'translator_url' => $url]);
            $this->get(route('novels.edit', $series->id))->assertOk()->assertDontSee('name="fiction_override"', false);
            $this->put(route('novels.update', $series->id), ['name' => "A {$medium}", 'fiction_override' => '0'])->assertRedirect();
            $this->assertNull($series->fresh()->fiction_override, $medium);
        }
    }
}
