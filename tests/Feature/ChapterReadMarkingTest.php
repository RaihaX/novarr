<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Opening a chapter in the web reader does not mark it read (the reader JS
 * marks it once read, resources/js/reader/read-mark-logic.js); background
 * fetches (prefetch, offline download, continuous reading) never do.
 */
class ChapterReadMarkingTest extends TestCase
{
    use RefreshDatabase;

    private function downloadedChapter(): NovelChapter
    {
        $novel = Novel::create([
            'name' => 'Read Marking Test',
            'status' => 0,
            'group_id' => 1,
            'no_of_chapters' => 2,
        ]);

        $chapter = NovelChapter::create([
            'novel_id' => $novel->id,
            'chapter' => 1,
            'book' => 0,
            'label' => 'Chapter 1',
            'url' => 'https://example.test/novel/chapter-1',
        ]);
        $chapter->description = '<p>Once upon a time.</p>';
        $chapter->status = 1;
        $chapter->save();

        return $chapter->fresh();
    }

    public function test_plain_get_does_not_mark_the_chapter_read(): void
    {
        $chapter = $this->downloadedChapter();

        $this->get(route('chapters.show', $chapter->id))
            ->assertOk()
            ->assertSee('"read":false', false);

        $this->assertNull($this->readAtOf($chapter));
    }

    public function test_turbo_prefetch_does_not_mark_the_chapter_read(): void
    {
        $chapter = $this->downloadedChapter();

        $this->get(route('chapters.show', $chapter->id), ['X-Sec-Purpose' => 'prefetch'])->assertOk();

        $this->assertNull($this->readAtOf($chapter));
    }

    #[DataProvider('backgroundRequests')]
    public function test_other_background_fetches_do_not_mark_the_chapter_read(array $headers, string $query): void
    {
        $chapter = $this->downloadedChapter();

        $this->get(route('chapters.show', $chapter->id) . $query, $headers)->assertOk();

        $this->assertNull($this->readAtOf($chapter));
    }

    public static function backgroundRequests(): array
    {
        return [
            'Sec-Purpose' => [['Sec-Purpose' => 'prefetch;prerender'], ''],
            'Purpose' => [['Purpose' => 'prefetch'], ''],
            'offline download' => [['X-Novarr-Fetch' => 'offline'], ''],
            'continuous reading' => [['X-Novarr-Fetch' => 'continuous'], ''],
            'query flag' => [[], '?prefetch=1'],
        ];
    }

    public function test_progress_endpoint_marks_read_on_view(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), ['read' => true])
            ->assertOk()
            ->assertJson(['success' => true, 'read' => true]);

        $state = $this->readStateOf($chapter);
        $this->assertNotNull($state->read_at);
        $this->assertNull($state->progress);
    }

    public function test_progress_endpoint_still_requires_progress_without_read(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), [])
            ->assertStatus(422);

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), ['progress' => 40])
            ->assertOk();

        $state = $this->readStateOf($chapter);
        $this->assertSame(40, (int) $state->progress);
        $this->assertNull($state->read_at);
    }

    public function test_web_position_at_the_end_does_not_mark_read_by_itself(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), ['progress' => 100, 'auto_read' => false])
            ->assertOk()
            ->assertJson(['success' => true, 'read' => false]);

        $state = $this->readStateOf($chapter);
        $this->assertSame(100, (int) $state->progress);
        $this->assertNull($state->read_at);
    }

    public function test_web_position_beacon_form_field_also_holds_the_mark(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->post(route('chapters.progress', $chapter->id), ['progress' => '100', 'auto_read' => '0'])
            ->assertOk();

        $this->assertNull($this->readAtOf($chapter));
    }

    public function test_a_position_at_the_end_without_the_flag_still_marks_read_for_the_apps(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), ['progress' => 100])
            ->assertOk()
            ->assertJson(['success' => true, 'read' => true]);

        $this->assertNotNull($this->readAtOf($chapter));
    }

    public function test_the_reader_mark_with_auto_read_off_still_marks_read(): void
    {
        $chapter = $this->downloadedChapter();

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)
            ->postJson(route('chapters.progress', $chapter->id), ['progress' => 100, 'read' => true, 'auto_read' => false])
            ->assertOk()
            ->assertJson(['success' => true, 'read' => true]);
    }
}
