<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * novel:normalize_labels --dedupe removes the same rows as "Remove
 * duplicates" on the series page (App\Services\DuplicateChapters), over one
 * series or all of them.
 */
class NormalizeLabelsDedupeTest extends TestCase
{
    use RefreshDatabase;

    private function novel(string $name): Novel
    {
        return Novel::create(['name' => $name, 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 3]);
    }

    private function chapter(Novel $novel, float $number, string $label, string $slug, bool $downloaded = false): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id, 'chapter' => $number, 'book' => 0, 'label' => $label,
            'url' => "https://example.test/{$novel->id}/{$slug}",
        ]);
        $chapter->forceFill(['status' => $downloaded ? 1 : 0])->save();

        return $chapter;
    }

    /**
     * A series with a copy of the same page, a copy under another URL, a
     * split chapter and two notes without a number.
     *
     * @return array<string, NovelChapter>
     */
    private function series(string $name): array
    {
        $novel = $this->novel($name);

        return [
            'samePage' => $this->chapter($novel, 1, 'Chapter 1 - Dawn', 'c-1'),
            'kept' => $this->chapter($novel, 1, 'Chapter 1 - Dawn', 'c-1', downloaded: true),
            'otherPage' => $this->chapter($novel, 1, 'Chapter 1 - Dawn', 'c-1b'),
            'partOne' => $this->chapter($novel, 12, 'Chapter 12 (1)', 'c-12-1'),
            'partTwo' => $this->chapter($novel, 12, 'Chapter 12 (2)', 'c-12-2'),
            'noteOne' => $this->chapter($novel, 0, "Author's note", 'note-a'),
            'noteTwo' => $this->chapter($novel, 0, "Author's note", 'note-b'),
        ];
    }

    private function dedupe(array $arguments): string
    {
        $this->assertSame(0, Artisan::call('novel:normalize_labels', $arguments + ['--dedupe' => true]));

        return Artisan::output();
    }

    private function assertCopiesGone(array $rows): void
    {
        $this->assertSoftDeleted($rows['samePage']);
        $this->assertSame(1, (int) NovelChapter::findOrFail($rows['otherPage']->id)->blacklist);
        foreach (['kept', 'partOne', 'partTwo', 'noteOne', 'noteTwo'] as $name) {
            $this->assertTrue(NovelChapter::whereKey($rows[$name]->id)->where('blacklist', 0)->exists(), $name);
        }
    }

    public function test_a_dry_run_lists_the_plan_and_changes_nothing(): void
    {
        $rows = $this->series('Dry');
        $this->setReadState($rows['otherPage'], ['progress' => 30, 'progress_at' => now()]);
        $tables = ['novels', 'novel_chapters', 'chapter_reads'];
        $dump = fn() => array_map(fn($t) => DB::table($t)->get()->map(fn($r) => (array) $r)->all(), $tables);
        $before = $dump();

        $output = $this->dedupe(['novel' => $rows['kept']->novel_id, '--dry-run' => true]);

        $this->assertSame($before, $dump());
        $this->assertStringContainsString('Would delete: Chapter 1 - Chapter 1 - Dawn (Pending)' . PHP_EOL, $output);
        $this->assertStringContainsString('Would hide: Chapter 1 - Chapter 1 - Dawn (Pending) [different URL]', $output);
        $this->assertSame(2, substr_count($output, "Keeping: #{$rows['kept']->id} Chapter 1 - Dawn (Downloaded)"));
        $this->assertStringContainsString('Different chapters sharing a number, left alone: 2', $output);
        $this->assertStringContainsString('Total duplicate chapters to remove: 2', $output);
    }

    public function test_a_run_over_all_series_removes_only_true_copies_and_moves_reader_state(): void
    {
        $one = $this->series('One');
        $two = $this->series('Two');
        $this->setReadState($one['samePage'], ['read_at' => '2026-11-10 08:00:00', 'progress' => 100, 'progress_at' => '2026-11-10 08:00:00']);
        $this->setReadState($two['otherPage'], ['progress' => 30, 'progress_at' => '2026-11-11 08:00:00']);

        $output = $this->dedupe([]);

        $this->assertCopiesGone($one);
        $this->assertCopiesGone($two);
        $this->assertSame('2026-11-10 08:00:00', $this->readAtOf($one['kept'])->format('Y-m-d H:i:s'));
        $this->assertSame(30, $this->progressOf($two['kept']));
        $this->assertSame(2, substr_count($output, 'Deleted duplicate: '));
        $this->assertSame(2, substr_count($output, 'Hid duplicate: '));
        $this->assertStringContainsString('left alone: 4', $output);
        $this->assertStringContainsString('Total duplicate chapters removed: 4', $output);

        $this->assertStringContainsString('No duplicate chapters found.', $this->dedupe([]));
    }

    public function test_one_series_leaves_the_others_alone(): void
    {
        $one = $this->series('One');
        $two = $this->series('Two');

        $this->dedupe(['novel' => $one['kept']->novel_id]);

        $this->assertCopiesGone($one);
        $this->assertNotSoftDeleted($two['samePage']);
        $this->assertSame(0, (int) $two['otherPage']->fresh()->blacklist);
    }
}
