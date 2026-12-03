<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Services\ResumePoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The series page's Continue button, its row label ("Up next" / "In
 * progress"), its refresh after a read change and a book's section names.
 * Which chapter is the shared rule's (App\Services\ResumePoint,
 * ResumePointTest); this is how the page shows it.
 */
class SeriesPageTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, NovelChapter> */
    private array $ch = [];

    private Novel $novel;

    public function test_a_read_chapter_looked_at_again_is_not_up_next(): void
    {
        // Mynoghra (/novels/152): 1 and 2.1 read four days ago, 1 opened
        // again today and left at once (progress 0). The next unread is 2.2.
        $this->series([1, 2.1, 2.2], Novel::MEDIUM_MANGA);
        $this->state('c1', ['read_at' => now()->subDays(4), 'progress' => 0, 'progress_at' => now()->subMinutes(5)]);
        $this->state('c2.1', ['read_at' => now()->subDays(4)->addSecond(), 'progress' => 100, 'progress_at' => now()->subDays(4)->addSecond()]);

        $this->assertContinue(ResumePoint::NEXT, 'c2.2');
        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('Continue at chapter 2', $html);
        $this->assertSame(1, substr_count($html, '<span class="ch-current">'));
        $this->assertStringContainsString('<span class="ch-current">Up next</span>', $this->row($html, 'c2.2'));
        $this->assertStringNotContainsString('ch-current', $this->row($html, 'c1'));
    }

    public function test_a_chapter_being_re_read_is_in_progress_not_up_next(): void
    {
        $this->series([1, 2, 3]);
        $this->state('c1', ['read_at' => now()->subDays(2), 'progress' => 100, 'progress_at' => now()->subDays(2)]);
        $this->state('c2', ['read_at' => now()->subDays(2), 'progress' => 100, 'progress_at' => now()->subDays(2)]);
        // Chapter 1 opened again and scrolled to 30 %: a re-read.
        $this->state('c1', ['read_at' => now()->subDays(2), 'progress' => 30, 'progress_at' => now()->subMinutes(5)]);

        $this->assertContinue(ResumePoint::RESUME, 'c1');
        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('Continue at chapter 1', $html);
        $this->assertStringContainsString('<span class="ch-current">In progress</span>', $this->row($html, 'c1'));
        $this->assertStringNotContainsString('Up next', $html);
        $this->assertStringContainsString('data-continue-label="In progress"', $html);
    }

    public function test_a_chapter_in_progress_and_not_read_is_in_progress(): void
    {
        $this->series([1, 2, 3], Novel::MEDIUM_MANGA);
        $this->state('c1', ['read_at' => now()->subHours(3), 'progress' => 100, 'progress_at' => now()->subHours(3)]);
        $this->state('c2', ['read_at' => null, 'progress' => 50, 'progress_at' => now()->subMinutes(10)]);

        $this->assertContinue(ResumePoint::RESUME, 'c2');
        $this->get(route('novels.show', $this->novel->id))->assertSee('<span class="ch-current">In progress</span>', false);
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
            ->assertDontSee('<span class="ch-current">', false);
    }

    public function test_nothing_read_starts_at_the_first_chapter_up_next(): void
    {
        $this->series([1, 2.1, 2.2]);

        $this->assertContinue(ResumePoint::START, 'c1');
        $html = $this->get(route('novels.show', $this->novel->id))->assertSee('Start reading')->getContent();
        $this->assertStringContainsString('<span class="ch-current">Up next</span>', $this->row($html, 'c1'));
    }

    public function test_reading_order_is_the_lists_not_creation_order(): void
    {
        // Created out of order: 2.2, 1, 2.1, 3. Read 1 and 2.1.
        $this->series([2.2, 1, 2.1, 3]);
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);
        $this->state('c2.1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $this->assertContinue(ResumePoint::NEXT, 'c2.2');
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

    // ---- Long lists: open where the reader is --------------------------

    public function test_a_long_series_opens_its_list_on_the_page_holding_the_resume_row(): void
    {
        // web-reader #7: 572 read rows above the reader. Here 120 chapters, 1..72 read.
        $this->series(range(1, 120));
        foreach (range(1, 72) as $n) {
            $this->state("c{$n}", ['read_at' => now()->subHour(), 'progress' => 100]);
        }

        $this->assertContinue(ResumePoint::NEXT, 'c73');
        $res = $this->get(route('novels.show', $this->novel->id))->assertOk();
        $this->assertSame(2, $res->viewData('chapters')->currentPage());
        $html = $res->getContent();
        $this->assertStringContainsString('<span class="ch-current">Up next</span>', $this->row($html, 'c73'));
        $this->assertStringContainsString('data-page="2"', $html);
        // The pager still reaches page 1, by its number.
        $this->assertStringContainsString('page=1', $html);

        // A page asked for is the page shown (the pager, refresh()).
        $res = $this->get(route('novels.show', ['id' => $this->novel->id, 'page' => 1]))->assertOk();
        $this->assertSame(1, $res->viewData('chapters')->currentPage());
        $this->assertStringContainsString('data-page="1"', $res->getContent());
        $this->assertStringNotContainsString('id="ch-' . $this->ch['c73']->id . '"', $res->getContent());
    }

    public function test_a_caught_up_or_untouched_long_series_opens_at_the_top(): void
    {
        $this->series(range(1, 60));
        $this->assertSame(1, $this->get(route('novels.show', $this->novel->id))->viewData('chapters')->currentPage());

        foreach (range(1, 60) as $n) {
            $this->state("c{$n}", ['read_at' => now()->subHour(), 'progress' => 100]);
        }
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(1, $this->get(route('novels.show', $this->novel->id))->viewData('chapters')->currentPage());
    }

    // ---- Comics: issues ----------------------------------------------------

    public function test_a_comic_says_issue_and_shows_its_missing_issues_in_the_list(): void
    {
        $this->series([1, 2, 4, 7, 7.5], Novel::MEDIUM_COMIC);
        foreach ($this->ch as $chapter) {
            $chapter->forceFill(['unique_id' => 'comic:i:' . (float) $chapter->chapter])->saveQuietly();
        }
        // A one-off (annual) numbered after the last issue extends nothing.
        $annual = NovelChapter::create(['novel_id' => $this->novel->id, 'chapter' => 9, 'book' => 0, 'label' => 'Annual', 'url' => 'https://example.test/annual']);
        $annual->forceFill(['status' => 1, 'unique_id' => 'comic:t:annual'])->saveQuietly();
        $this->state('c1', ['read_at' => now()->subHour(), 'progress' => 100]);

        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringContainsString('Continue at issue 2', $html);
        $this->assertStringContainsString('Jump to issue 2', $html);
        $this->assertMatchesRegularExpression('#id="chaptersTitle">Issues <span#', $html);
        $this->assertStringContainsString('5 issues unread', $html);
        $this->assertStringContainsString('Read up to selected issue', $html);
        $this->assertStringContainsString('Mark all issues read', $html);
        $this->assertStringContainsString('data-unit="issue"', $html);
        $this->assertStringContainsString('data-units="issues"', $html);
        $this->assertStringContainsString('aria-label="Select issue 2"', $this->row($html, 'c2'));
        $this->assertStringContainsString('Check this series hourly', $html);
        $this->assertStringNotContainsString('this novel', $html);
        $this->assertStringNotContainsString('Continue at chapter', $html);

        // Each run once, just before the issue after it; 7.5 and the annual make no gap.
        $this->assertSame(2, substr_count($html, 'class="ch-gap-row"'));
        // The progress card counts them by the same rule: 3, 5 and 6 (not the annual's 8).
        $this->assertMatchesRegularExpression('#<span class="nv-issue-num tone-warning">3</span> missing from the numbering#', $html);
        $this->assertMatchesRegularExpression('#<tr class="ch-gap-row" data-gap="3-3">\s*<td colspan="\d">Issue 3 is not in the library</td>#', $html);
        $three = strpos($html, 'Issue 3 is not in the library');
        $this->assertTrue(strpos($html, 'id="ch-' . $this->ch['c2']->id . '"') < $three && $three < strpos($html, 'id="ch-' . $this->ch['c4']->id . '"'));
        $five = strpos($html, 'Issues 5–6 · 2 not in the library');
        $this->assertTrue(strpos($html, 'id="ch-' . $this->ch['c4']->id . '"') < $five && $five < strpos($html, 'id="ch-' . $this->ch['c7']->id . '"'));
    }

    public function test_the_comic_reader_says_issue_and_names_the_missing_issue_after_it(): void
    {
        $this->series([1, 2, 4], Novel::MEDIUM_COMIC);

        $html = $this->get(route('chapters.show', $this->ch['c2']->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-unit="issue"', $html);
        $this->assertStringContainsString('data-missing-next="Issue 3 is not in the library"', $html);
        $this->assertStringContainsString('aria-label="Next issue"', $html);

        // Nothing missing after issue 1.
        $html = $this->get(route('chapters.show', $this->ch['c1']->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-missing-next', $html);
    }

    public function test_a_web_novel_has_no_issue_rows_and_keeps_its_chapter_words(): void
    {
        $this->series([1, 2, 5]);

        $html = $this->get(route('novels.show', $this->novel->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('ch-gap-row', $html);
        $this->assertMatchesRegularExpression('#id="chaptersTitle">Chapters <span#', $html);
        $this->assertStringContainsString('data-unit="chapter"', $html);
        $this->assertStringContainsString('Check this series hourly', $html);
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
        return app(ResumePoint::class)->forNovel($this->novel->id, ['id'], $this->owner()->id);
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
