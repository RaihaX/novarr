<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Services\ReadingPositions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * POST /chapters/{id}/read: the web reader's single "Mark read" buttons (the
 * read toggle, "Mark read & continue", "Mark read" when the next chapter is
 * not downloaded). They used to post chapters/bulk-read, which stores a bulk
 * row (no reading day); now a mark is a real read that counts as activity,
 * still marked by hand (manual), and unread clears the chapter as before.
 */
class WebSetReadTest extends TestCase
{
    use RefreshDatabase;

    private const BROWSER = ['X-Novarr-Device' => 'browser-device-1', 'X-Novarr-Device-Name' => 'Firefox on Mac'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chapter(): NovelChapter
    {
        $novel = Novel::create(['name' => 'Binge', 'author' => 'Someone', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id, 'chapter' => 1, 'book' => 0,
            'label' => 'Chapter 1', 'url' => "https://example.test/{$novel->id}/c-1",
        ]);
        $chapter->forceFill(['status' => 1])->save();

        return $chapter;
    }

    public function test_a_single_mark_read_is_a_real_read_that_counts_as_activity(): void
    {
        Carbon::setTestNow('2026-12-05 20:00:00');
        $chapter = $this->chapter();

        $this->postJson(route('chapters.read', $chapter->id), ['read' => true], self::BROWSER)
            ->assertOk()
            ->assertJson(['success' => true, 'read' => true]);

        $row = $this->readStateOf($chapter);
        $this->assertSame('2026-12-05 20:00:00', $row->read_at->format('Y-m-d H:i:s'));
        $this->assertFalse((bool) $row->bulk);
        $this->assertTrue((bool) $row->manual, 'marked by hand, as the bulk mark was');
        $this->assertSame(100, (int) $row->progress);
        $this->assertSame('Firefox on Mac', $row->device);

        $this->get(route('stats.index'))
            ->assertOk()
            ->assertViewHas('s', fn($s) => $s['headline']['chapters_read'] === 1
                && $s['headline']['chapters_today'] === 1
                && $s['headline']['current_streak'] === 1);

        // A mark read is "finished it here": this browser's latest place.
        $position = app(ReadingPositions::class)->latest((int) $chapter->novel_id);
        $this->assertSame((int) $chapter->id, (int) $position['chapter_id']);
        $this->assertSame('browser-device-1', $position['device_id']);
    }

    public function test_mark_unread_clears_the_chapter(): void
    {
        $chapter = $this->chapter();
        $this->postJson(route('chapters.read', $chapter->id), ['read' => true])->assertOk();

        $this->postJson(route('chapters.read', $chapter->id), ['read' => false])
            ->assertOk()
            ->assertJson(['success' => true, 'read' => false]);

        $row = $this->readStateOf($chapter);
        $this->assertNull($row->read_at);
        $this->assertNull($row->progress);
        $this->assertFalse((bool) $row->bulk);
    }

    public function test_a_replayed_mark_carries_its_age(): void
    {
        Carbon::setTestNow('2026-12-05 00:30:00');
        $chapter = $this->chapter();

        $this->postJson(route('chapters.read', $chapter->id), ['read' => true, 'age' => 90 * 60_000])->assertOk();

        $this->assertSame('2026-12-04 23:00:00', $this->readAtOf($chapter)->format('Y-m-d H:i:s'));
    }

    public function test_the_route_takes_no_csrf_token_like_its_siblings(): void
    {
        // The offline queue replays without the page's (possibly rotated) token.
        $chapter = $this->chapter();
        $middleware = app(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $request = \Illuminate\Http\Request::create('/chapters/' . $chapter->id . '/read', 'POST');
        $inExcept = (new \ReflectionMethod($middleware, 'inExceptArray'))->invoke($middleware, $request);

        $this->assertTrue($inExcept);
    }
}
