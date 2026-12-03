<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Services\ResumePoint;
use App\Services\SeriesContinue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The series page's Continue chapter and "Up next" (App\Services\
 * SeriesContinue): a chapter the list shows as read is never it.
 */
class SeriesContinueTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, NovelChapter> */
    private array $ch = [];

    private Novel $novel;

    public function test_manga_with_part_chapters_continues_at_the_first_unread_after_the_furthest_read(): void
    {
        // Mynoghra: 1 and 2.1 read; 1 was opened again (a position on a read
        // chapter, the most recent activity). The next unread is 2.2.
        $this->series([1, 2.1, 2.2], Novel::MEDIUM_MANGA);
        $this->state('c1', ['read_at' => now()->subHours(2), 'progress' => 20, 'progress_at' => now()->subMinutes(5)]);
        $this->state('c2.1', ['read_at' => now()->subHour(), 'progress' => 100, 'progress_at' => now()->subHour()]);

        $this->assertContinue(ResumePoint::NEXT, 'c2.2');
        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('Continue at chapter 1<', $html);
        $this->assertSame(1, substr_count($html, '<span class="ch-current">Up next</span>'));
        $this->assertStringContainsString('<span class="ch-current">Up next</span>', $this->row($html, 'c2.2'));
        $this->assertStringNotContainsString('Up next', $this->row($html, 'c1'));
    }

    public function test_a_read_chapter_with_a_stale_position_is_not_resumed(): void
    {
        $this->series([1, 2, 3]);
        $this->state('c1', ['read_at' => now()->subHours(3), 'progress' => 100, 'progress_at' => now()->subHours(3)]);
        // Marked read on open in the web reader, then left at 40 %.
        $this->state('c2', ['read_at' => now()->subHour(), 'progress' => 40, 'progress_at' => now()->subMinutes(30)]);

        $this->assertContinue(ResumePoint::NEXT, 'c3');
    }

    public function test_a_chapter_in_progress_and_not_read_is_resumed(): void
    {
        $this->series([1, 2, 3], Novel::MEDIUM_MANGA);
        $this->state('c1', ['read_at' => now()->subHours(3), 'progress' => 100, 'progress_at' => now()->subHours(3)]);
        $this->state('c2', ['read_at' => null, 'progress' => 50, 'progress_at' => now()->subMinutes(10)]);

        $this->assertContinue(ResumePoint::RESUME, 'c2');
    }

    public function test_gaps_continue_after_the_furthest_read(): void
    {
        $this->series([1, 2, 3, 4]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->state('c3', ['read_at' => now()->subHours(2), 'progress' => 100]);

        $this->assertContinue(ResumePoint::NEXT, 'c4');
    }

    public function test_only_earlier_chapters_unread_continues_at_the_first_of_them(): void
    {
        $this->series([1, 2, 3]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->state('c3', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->assertContinue(ResumePoint::NEXT, 'c2');
    }

    public function test_everything_read_is_all_caught_up(): void
    {
        $this->series([1, 2]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->state('c2', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->assertSame(['chapter' => null, 'kind' => ResumePoint::CAUGHT_UP], $this->point());
        $this->get(route('novels.show', $this->novel->id))->assertOk()
            ->assertViewHas('continue_chapter_id', null)
            ->assertSee('All caught up')
            ->assertDontSee('Up next');
    }

    public function test_nothing_read_starts_at_the_first_chapter(): void
    {
        $this->series([1, 2.1, 2.2]);

        $this->assertContinue(ResumePoint::START, 'c1');
        $this->get(route('novels.show', $this->novel->id))->assertSee('Start reading');
    }

    public function test_reading_order_is_the_lists_not_creation_order(): void
    {
        // Created out of order: 2.2, 1, 2.1, 3. Read 1 and 2.1.
        $this->series([2.2, 1, 2.1, 3]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->state('c2.1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->assertContinue(ResumePoint::NEXT, 'c2.2');
    }

    public function test_not_downloaded_and_blacklisted_chapters_are_skipped(): void
    {
        $this->series([1, 2, 3, 4]);
        $this->ch['c2']->forceFill(['status' => 0])->saveQuietly();
        $this->ch['c3']->forceFill(['blacklist' => 1])->saveQuietly();
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->assertContinue(ResumePoint::NEXT, 'c4');
    }

    public function test_a_position_write_moves_the_page_at_once(): void
    {
        $this->series([1, 2, 3]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->assertContinue(ResumePoint::NEXT, 'c2'); // warms the page's cache

        // An app reads 40 % into chapter 3 (no read mark): resume it.
        $this->postJson("/api/v1/chapters/{$this->ch['c3']->id}/progress", ['progress' => 40])->assertOk();

        $this->assertContinue(ResumePoint::RESUME, 'c3');
    }

    public function test_after_mark_unread_the_page_shows_the_new_state(): void
    {
        // web-readers #20: /novels/8, chapter 3 marked unread.
        $this->series([1, 2, 3]);
        foreach (['c1', 'c2', 'c3'] as $key) {
            $this->state($key, ['read_at' => now()->subHour(), 'progress' => 100]);
        }
        $this->get(route('novels.show', $this->novel->id))->assertOk()
            ->assertSee('<span class="nv-progress-pct">100%</span>', false)
            ->assertSee('All caught up')
            ->assertSee('<span id="nvContinue" hidden></span>', false);

        // What the page's script posts, then fetches again.
        $this->postJson(route('chapters.bulk_read'), ['ids' => [$this->ch['c3']->id], 'read' => false])->assertOk()->assertJson(['success' => true]);

        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('<span class="nv-progress-pct">67%</span>', $html);
        $this->assertStringContainsString('2 of 3 read', $html);
        $this->assertStringContainsString('1 chapter unread', $html);
        $this->assertMatchesRegularExpression('#data-state-filter="unread" aria-pressed="false">Unread <span class="nv-chip-count">1</span>#', $html);
        $this->assertMatchesRegularExpression('#<a href="[^"]+" class="btn btn-primary nv-continue" id="nvContinue">#', $html);
        $this->assertStringContainsString('Continue at chapter 3', $html);
        $this->assertStringContainsString('id="nvJump"', $html);
        $this->assertStringContainsString('<span class="ch-current">Up next</span>', $this->row($html, 'c3'));
    }

    // ---- Books: sections named by title -------------------------------

    public function test_a_book_names_its_sections_by_title_not_number(): void
    {
        $this->series([1, 2, 3], Novel::MEDIUM_BOOK);
        $this->ch['c1']->forceFill(['label' => 'Books by Brandon Sanderson'])->saveQuietly();
        $this->ch['c2']->forceFill(['label' => 'Prologue'])->saveQuietly();
        $this->ch['c3']->forceFill(['label' => 'Chapter 1'])->saveQuietly();

        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('Start: Books by Brandon Sanderson', $html);

        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        \Illuminate\Support\Facades\Cache::flush(); // written past ReadState
        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();

        $this->assertStringContainsString('Continue: Prologue', $html);
        $this->assertStringContainsString('Jump to Prologue', $html);
        $this->assertStringNotContainsString('chapter 2', $html);
        // No number column: the title is the label.
        $this->assertStringNotContainsString('<th style="width: 84px">Ch.</th>', $html);
        $this->assertStringNotContainsString('class="ch-num"', $html);
        $this->assertStringContainsString('data-num-col="0"', $html);
        $this->assertStringContainsString('aria-label="Select Prologue"', $this->row($html, 'c2'));
        // Counts stay counts.
        $this->assertStringContainsString('1 of 3 read', $html);
    }

    public function test_a_book_section_without_a_title_is_a_section_number(): void
    {
        $this->series([1, 2], Novel::MEDIUM_BOOK);
        $this->ch['c2']->forceFill(['label' => ''])->saveQuietly();
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->get(route('novels.show', $this->novel->id))->assertOk()
            ->assertSee('Continue: section 2')
            ->assertDontSee('Continue at chapter 2');
    }

    public function test_a_web_novel_keeps_its_chapter_numbers(): void
    {
        $this->series([1, 2, 3]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('Continue at chapter 2', $html);
        $this->assertStringContainsString('Jump to chapter 2', $html);
        $this->assertStringContainsString('<th style="width: 84px">Ch.</th>', $html);
        $this->assertStringContainsString('aria-label="Select chapter 2"', $this->row($html, 'c2'));
    }

    // ---------------------------------------------------------------------

    private function series(array $numbers, string $medium = Novel::MEDIUM_NOVEL): void
    {
        $this->novel = Novel::create(['name' => 'Continue Series', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => count($numbers), 'medium' => $medium]);
        foreach ($numbers as $n) {
            $chapter = NovelChapter::create([
                'novel_id' => $this->novel->id, 'chapter' => $n, 'book' => 0,
                'label' => "Chapter {$n}", 'url' => "https://example.test/{$this->novel->id}/{$n}",
            ]);
            $chapter->forceFill(['status' => 1, 'download_date' => now()->subDay(), 'page_count' => $medium === Novel::MEDIUM_MANGA ? 20 : null])->saveQuietly();
            $this->ch["c{$n}"] = $chapter;
        }
    }

    private function state(string $key, array $row): void
    {
        $this->setReadState($this->ch[$key], $row + ['progress_at' => $row['read_at'] ?? now()]);
    }

    private function point(): ?array
    {
        return app(SeriesContinue::class)->forNovel($this->novel->id, ['id'], $this->owner()->id);
    }

    private function assertContinue(string $kind, string $key): void
    {
        $point = $this->point();
        $this->assertSame([$kind, $this->ch[$key]->id], [$point['kind'] ?? null, $point['chapter']?->id], "{$kind} {$key}");
        $this->get(route('novels.show', $this->novel->id))->assertOk()
            ->assertViewHas('continue_chapter_id', $this->ch[$key]->id);
    }

    private function row(string $html, string $key): string
    {
        $id = $this->ch[$key]->id;
        $this->assertSame(1, preg_match('#<tr [^>]*id="ch-' . $id . '".*?</tr>#s', $html, $m));

        return $m[0];
    }
}
