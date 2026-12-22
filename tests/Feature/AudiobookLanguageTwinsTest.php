<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\AudiobookLanguage;
use App\Audiobooks\AudiobookLibrary;
use App\Novel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The language tag when a book has audiobooks in more than one language
 * (AudiobookLanguage::tagCode()): the German one says "German" as before,
 * and the English one beside it now says "English", on every page that
 * shows the tag and in the API's foreign_language (so the released apps
 * show it with no new release). The production case: "Starsight" with
 * "Starsight (ungekürzt)" in German.
 */
class AudiobookLanguageTwinsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const GERMAN = '<span class="ab-lang" data-ab-language="de" title="Not in the library\'s language: it answers no request">German</span>';

    private const ENGLISH = '<span class="ab-lang" data-ab-language="en" data-ab-language-library title="This book also has an audiobook in another language">English</span>';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        config(['novarr.downloads.language' => 'en', 'novarr.audiobooks.sources' => '']);
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        File::ensureDirectoryExists(AudiobookLibrary::inbox());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(dirname(AudiobookLibrary::inbox()));
        parent::tearDown();
    }

    private function book(string $name = 'Starsight', ?string $series = 'Skyward', ?float $index = 2): Novel
    {
        return Novel::create([
            'name' => $name, 'author' => 'Brandon Sanderson', 'status' => 1, 'group_id' => 1,
            'medium' => Novel::MEDIUM_BOOK, 'translator_url' => 'book://library/' . sha1($name . uniqid('', true)),
            'series' => $series, 'series_index' => $index, 'series_source' => $series !== null ? 'calibre' : null,
        ]);
    }

    private function audiobook(string $title, ?int $novelId, ?string $language, array $extra = []): Audiobook
    {
        return tap(new Audiobook(), fn(Audiobook $a) => $a->forceFill($extra + [
            'title' => $title, 'novel_id' => $novelId, 'language' => $language, 'author' => 'Brandon Sanderson',
            'fingerprint' => sha1($title . uniqid('', true)), 'status' => Audiobook::STATUS_READY,
            'dir' => 'x', 'duration_ms' => 51_907_390, 'size_bytes' => 1, 'added_at' => now(),
        ])->save());
    }

    /** The production case: a German and an English audiobook of one book. */
    private function starsight(?string $series = 'Skyward'): array
    {
        $book = $this->book('Starsight', $series, $series !== null ? 2 : null);
        $german = $this->audiobook('Starsight (ungekürzt)', $book->id, 'de', ['duration_ms' => 48_600_000]);
        $english = $this->audiobook('Starsight', $book->id, 'en');

        return [$book, $german, $english];
    }

    private function novelSummary(Novel $book): array
    {
        $token = $this->tokenFor($this->owner());

        return collect($this->asToken($token)->getJson('/api/v1/novels?medium=book')->assertOk()->json('novels'))->firstWhere('id', $book->id);
    }

    // --- The rule ----------------------------------------------------------------------

    public function test_the_rule_in_one_place(): void
    {
        $both = [7 => true];
        $this->assertSame('de', AudiobookLanguage::tagCode('de', 7, $both), 'another language: its own');
        $this->assertSame('de', AudiobookLanguage::tagCode('DE ', null, []), 'with no book too');
        $this->assertSame('en', AudiobookLanguage::tagCode('en', 7, $both), 'the library\'s beside one in another');
        $this->assertSame('en', AudiobookLanguage::tagCode(null, 7, $both), 'unknown counts as the library\'s');
        $this->assertNull(AudiobookLanguage::tagCode('en', 8, $both), 'a book in one language only');
        $this->assertNull(AudiobookLanguage::tagCode('en', null, $both), 'no book: never a twin');
        $this->assertSame('English', AudiobookLanguage::tag(null, 7, $both));
        $this->assertNull(AudiobookLanguage::tag('en', 8, $both));
    }

    public function test_the_set_of_books_comes_from_the_cached_map(): void
    {
        [$book] = $this->starsight();
        $other = $this->book('Skyward', 'Skyward', 1);
        $this->audiobook('Skyward', $other->id, 'en');

        $this->assertSame([$book->id => true], AudiobookLibrary::booksWithForeignAudiobook());
        // Warm: no query for it, nor for a tag.
        DB::enableQueryLog();
        DB::flushQueryLog();
        AudiobookLibrary::booksWithForeignAudiobook();
        $this->assertSame('English', AudiobookLanguage::tag('en', $book->id));
        $this->assertSame([], DB::getQueryLog());
        DB::disableQueryLog();
    }

    // --- The web -----------------------------------------------------------------------

    public function test_the_shelf_the_table_and_the_audiobook_page_tag_both(): void
    {
        // No series: the shelf shows every audiobook as its own tile (a series of two is one tile).
        [, $german, $english] = $this->starsight(null);
        // One in English on a book with nothing else, and one with no book: no tag.
        $alone = $this->audiobook('Skyward', $this->book('Skyward', null, null)->id, 'en');
        $standalone = $this->audiobook('Elantris', null, null);

        foreach (['grid', 'table'] as $view) {
            $html = $this->get(route('audiobooks.index', ['view' => $view]))->assertOk()->getContent();
            $this->assertSame(1, substr_count($html, self::GERMAN), $view);
            $this->assertSame(1, substr_count($html, self::ENGLISH), $view);
        }

        $this->assertStringContainsString(self::GERMAN, $this->get(route('audiobooks.show', $german->id))->assertOk()->getContent());
        $page = $this->get(route('audiobooks.show', $english->id))->assertOk()->getContent();
        $this->assertStringContainsString(self::ENGLISH, $page);
        $this->assertStringNotContainsString('class="ab-lang"', $this->get(route('audiobooks.show', $alone->id))->getContent());
        $this->assertStringNotContainsString('class="ab-lang"', $this->get(route('audiobooks.show', $standalone->id))->getContent());
    }

    public function test_the_series_page_tags_each_listen_link(): void
    {
        [, $german, $english] = $this->starsight();

        $html = $this->get(route('series.show', ['name' => 'Skyward']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, self::GERMAN));
        $this->assertSame(1, substr_count($html, self::ENGLISH));
        // Each inside its own Listen link.
        foreach ([[$german, self::GERMAN], [$english, self::ENGLISH]] as [$a, $tag]) {
            $link = strpos($html, 'href="' . route('audiobooks.show', $a->id) . '" class="series-work"');
            $this->assertNotFalse($link);
            $this->assertLessThan(strpos($html, '</a>', $link), strpos($html, $tag, $link));
        }
    }

    public function test_an_unknown_language_counts_as_the_librarys(): void
    {
        $book = $this->book();
        $this->audiobook('Starsight (ungekürzt)', $book->id, 'de');
        $unknown = $this->audiobook('Starsight', $book->id, null);

        $this->assertStringContainsString(self::ENGLISH, $this->get(route('audiobooks.show', $unknown->id))->getContent());
        $this->assertSame('English', collect($this->novelSummary($book)['audiobooks'])->firstWhere('id', $unknown->id)['foreign_language']);
    }

    public function test_two_in_the_librarys_language_are_not_tagged(): void
    {
        $book = $this->book();
        $one = $this->audiobook('Starsight', $book->id, 'en');
        $two = $this->audiobook('Starsight (2)', $book->id, null);

        $this->assertStringNotContainsString('class="ab-lang"', $this->get(route('audiobooks.index'))->getContent());
        $this->assertSame([null, null], array_column($this->novelSummary($book)['audiobooks'], 'foreign_language'));
        $this->assertNull($this->asToken($this->tokenFor($this->owner()))->getJson("/api/v1/audiobooks/{$one->id}")->json('audiobook.foreign_language'));
        $this->assertNotNull($two);
    }

    public function test_a_trashed_foreign_copy_does_not_tag_the_other(): void
    {
        [$book, $german, $english] = $this->starsight();
        $this->assertSame('English', AudiobookLanguage::tag('en', $book->id));

        // A soft delete forgets the map (Audiobook's deleted hook): no tag any more.
        $german->delete();
        $this->assertSame([], AudiobookLibrary::booksWithForeignAudiobook());
        $this->assertStringNotContainsString('class="ab-lang"', $this->get(route('audiobooks.show', $english->id))->getContent());
        $this->assertSame([null], array_column($this->novelSummary($book)['audiobooks'], 'foreign_language'));

        // Restored: both again.
        $german->restore();
        $this->assertStringContainsString(self::ENGLISH, $this->get(route('audiobooks.show', $english->id))->getContent());
    }

    public function test_the_cache_follows_a_language_change(): void
    {
        $book = $this->book();
        $first = $this->audiobook('Starsight (ungekürzt)', $book->id, 'en');
        $english = $this->audiobook('Starsight', $book->id, 'en');
        $this->assertNull(AudiobookLanguage::tag('en', $book->id), 'warm: none in another language');

        // The owner says the first is German (a save): the map is forgotten.
        $this->post(route('audiobooks.manage.language', $first->id), ['language' => 'de'])->assertRedirect();
        $this->assertSame('English', AudiobookLanguage::tag('en', $book->id));
        $this->assertStringContainsString(self::ENGLISH, $this->get(route('audiobooks.show', $english->id))->getContent());
    }

    // --- The API -----------------------------------------------------------------------

    public function test_the_three_api_shapes_carry_the_tag(): void
    {
        [$book, $german, $english] = $this->starsight();
        $token = $this->tokenFor($this->owner());

        // The audiobook summary (the list) and the detail.
        $list = collect($this->asToken($token)->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'))->keyBy('id');
        $this->assertSame(['de', 'German'], [$list[$german->id]['language'], $list[$german->id]['foreign_language']]);
        $this->assertSame(['en', 'English'], [$list[$english->id]['language'], $list[$english->id]['foreign_language']]);
        $detail = $this->asToken($token)->getJson("/api/v1/audiobooks/{$english->id}")->assertOk()->json('audiobook');
        $this->assertSame(['language', 'foreign_language', 'catalogue_links'], array_slice(array_keys($detail), -3), 'the key keeps its name and place');
        $this->assertSame(['en', 'English'], [$detail['language'], $detail['foreign_language']]);

        // The novel payload's audiobooks; Listen still opens the English one.
        $summary = $this->novelSummary($book);
        $this->assertSame($english->id, $summary['audiobook']['id']);
        $this->assertEqualsCanonicalizing([[$german->id, 'German'], [$english->id, 'English']], array_map(fn($a) => [$a['id'], $a['foreign_language']], $summary['audiobooks']));
    }
}
