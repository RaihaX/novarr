<?php

namespace Tests\Feature;

use App\Bookmark;
use App\Console\Commands\NovelScraper;
use App\Group;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\NovelChapter;
use App\ReadingDevicePosition;
use App\ReadingPosition;
use App\User;
use Illuminate\Console\OutputStyle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * "Remove duplicates" on the series page (App\Services\DuplicateChapters):
 * only real copies go, they stay gone after the next TOC sync, and what
 * readers did on them moves to the copy that stays.
 */
class RemoveDuplicatesTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const BASE = 'https://example.test/novel/';

    private function novel(): Novel
    {
        $group = new Group();
        $group->label = 'Example';
        $group->url = 'https://example.test';
        $group->save();

        return Novel::create(['name' => 'Twice Told', 'status' => 0, 'group_id' => $group->id, 'no_of_chapters' => 3]);
    }

    private function chapter(Novel $novel, float $number, string $label, ?string $slug, bool $downloaded = false, int $book = 0): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $novel->id, 'chapter' => $number, 'book' => $book, 'label' => $label,
            'url' => $slug === null ? null : self::BASE . $slug,
        ]);
        $chapter->forceFill(['status' => $downloaded ? 1 : 0])->save();

        return $chapter;
    }

    private function removeDuplicates(Novel $novel, int $removed, int $left): void
    {
        $this->postJson(route('novels.remove_duplicates', $novel->id))
            ->assertOk()
            ->assertExactJson(['success' => true, 'removed' => $removed, 'left' => $left]);
    }

    private function visible(NovelChapter $chapter): bool
    {
        return NovelChapter::whereKey($chapter->id)->where('blacklist', 0)->exists();
    }

    private function sync(Novel $novel, array $entries): array
    {
        $command = new NovelScraper();
        $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput()));

        return $command->syncTableOfContents($novel, array_map(
            fn($e) => ['chapter' => $e[0], 'label' => $e[1], 'url' => self::BASE . $e[2]],
            $entries
        ));
    }

    public function test_copies_of_the_same_page_are_soft_deleted_keeping_the_downloaded_one(): void
    {
        $novel = $this->novel();
        $novel->forceFill(['toc_fingerprint' => 'abc'])->save();
        $pending = $this->chapter($novel, 1, 'Chapter 1', 'c-1');
        $downloaded = $this->chapter($novel, 1, 'Chapter 1: Renamed', 'c-1', downloaded: true);
        $later = $this->chapter($novel, 1, 'Chapter 1', 'c-1', downloaded: true);
        $single = $this->chapter($novel, 2, 'Chapter 2', 'c-2');

        $this->removeDuplicates($novel, 2, 0);

        $this->assertSoftDeleted($pending);
        $this->assertSoftDeleted($later);
        $this->assertTrue($this->visible($downloaded));
        $this->assertTrue($this->visible($single));
        $this->assertNull($novel->fresh()->toc_fingerprint);

        $this->removeDuplicates($novel, 0, 0);
    }

    public function test_a_copy_under_another_url_is_blacklisted_and_stays_away_after_the_next_sync(): void
    {
        $novel = $this->novel();
        // The copy that goes has the lower id: the sync sees it first.
        $copy = $this->chapter($novel, 5, "chapter  5 the GATE ", 'c-5-old');
        $kept = $this->chapter($novel, 5, 'Chapter 5 The Gate', 'c-5', downloaded: true);

        $this->removeDuplicates($novel, 1, 0);

        $this->assertTrue($this->visible($kept));
        $this->assertNotSoftDeleted($copy);
        $this->assertSame(1, (int) $copy->fresh()->blacklist);

        $counts = $this->sync($novel, [[5, 'Chapter 5 The Gate', 'c-5-old'], [5, 'Chapter 5 The Gate', 'c-5']]);

        $this->assertSame(0, $counts['created']);
        $this->assertSame(2, NovelChapter::withTrashed()->where('novel_id', $novel->id)->count());
        $this->assertSame(1, (int) $copy->fresh()->blacklist);
        $this->assertTrue($this->visible($kept));
        $this->assertTrue($kept->fresh()->status, 'not queued for download again');
        $this->assertSame(self::BASE . 'c-5', $kept->fresh()->url);
    }

    public function test_a_soft_deleted_copy_is_not_created_again_by_the_next_sync(): void
    {
        $novel = $this->novel();
        $kept = $this->chapter($novel, 1, 'Chapter 1', 'c-1', downloaded: true);
        $this->chapter($novel, 1, 'Chapter 1', 'c-1');
        $this->removeDuplicates($novel, 1, 0);

        $this->assertSame(0, $this->sync($novel, [[1, 'Chapter 1', 'c-1']])['created']);
        $this->assertSame([$kept->id], NovelChapter::where('novel_id', $novel->id)->pluck('id')->all());
    }

    public function test_split_chapters_sharing_a_number_stay_and_their_own_copies_go(): void
    {
        $novel = $this->novel();
        $one = $this->chapter($novel, 12, 'Chapter 12 (1)', 'c-12-1', downloaded: true);
        $two = $this->chapter($novel, 12, 'Chapter 12 (2)', 'c-12-2', downloaded: true);
        $twoAgain = $this->chapter($novel, 12, 'Chapter 12 (2)', 'c-12-2b');
        $otherBook = $this->chapter($novel, 12, 'Chapter 12 (1)', 'b2-12', book: 2);

        $this->removeDuplicates($novel, 1, 1);

        $this->assertTrue($this->visible($one));
        $this->assertTrue($this->visible($two));
        $this->assertTrue($this->visible($otherBook));
        $this->assertFalse($this->visible($twoAgain));
    }

    public function test_unnumbered_entries_are_copies_only_when_they_are_the_same_page(): void
    {
        $novel = $this->novel();
        $rows = [
            $this->chapter($novel, 0, "Author's note", 'note-1'),
            $this->chapter($novel, 0, "Author's note", 'note-2'),
            $this->chapter($novel, 0, 'Prologue', 'prologue'),
            // No page at all: nothing says these two are the same.
            $this->chapter($novel, 0, 'Special', null),
            $this->chapter($novel, 0, 'Special', null),
        ];
        $samePage = $this->chapter($novel, 0, 'Prologue (edited)', 'prologue');

        $this->removeDuplicates($novel, 1, 4);

        foreach ($rows as $row) {
            $this->assertTrue($this->visible($row), $row->label);
        }
        $this->assertSoftDeleted($samePage);
    }

    public function test_what_a_reader_did_on_a_removed_copy_moves_to_the_kept_one(): void
    {
        $novel = $this->novel();
        $kept = $this->chapter($novel, 3, 'Chapter 3', 'c-3', downloaded: true);
        $copy = $this->chapter($novel, 3, 'Chapter 3', 'c-3b', downloaded: true);
        $sam = $this->makeReader();
        $this->setReadState($copy, ['read_at' => '2026-11-10 08:00:00', 'progress' => 45, 'progress_at' => '2026-11-11 08:00:00'], $sam);
        $highlight = Bookmark::create(['user_id' => $sam->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $copy->id, 'excerpt' => 'A line']);
        $position = ReadingPosition::create([
            'user_id' => $sam->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $copy->id, 'progress' => 45,
            'device_id' => 'phone-0001', 'recorded_at' => '2026-11-11 08:00:00',
        ]);
        DB::table('reading_positions')->where('id', $position->id)->update(['prev_novel_chapter_id' => $copy->id]);
        $device = ReadingDevicePosition::create([
            'user_id' => $sam->id, 'novel_id' => $novel->id, 'device_id' => 'phone-0001', 'novel_chapter_id' => $copy->id,
            'progress' => 45, 'recorded_at' => '2026-11-11 08:00:00',
        ]);
        $cache = CacheHelper::libraryReadingKey($sam->id);
        Cache::put($cache, 'old');

        $this->removeDuplicates($novel, 1, 0);

        $state = $this->readStateOf($kept, $sam);
        $this->assertSame('2026-11-10 08:00:00', $state->read_at->format('Y-m-d H:i:s'));
        $this->assertSame(45, $state->progress);
        $this->assertNull($this->readStateOf($copy, $sam));
        $this->assertNull($this->readStateOf($kept), 'nobody else gained a row');
        $this->assertSame($kept->id, (int) $highlight->fresh()->novel_chapter_id);
        $this->assertSame($kept->id, (int) $position->fresh()->novel_chapter_id);
        $this->assertSame($kept->id, (int) $position->fresh()->prev_novel_chapter_id);
        $this->assertSame($kept->id, (int) $device->fresh()->novel_chapter_id);
        $this->assertNull(Cache::get($cache));
    }

    public function test_a_reader_with_state_on_both_copies_keeps_one_merged_row(): void
    {
        $novel = $this->novel();
        $kept = $this->chapter($novel, 3, 'Chapter 3', 'c-3', downloaded: true);
        $copies = [
            $this->chapter($novel, 3, 'Chapter 3', 'c-3', downloaded: true),
            $this->chapter($novel, 3, 'Chapter 3', 'c-3b'),
        ];
        $at = fn(int $day) => "2026-11-{$day} 08:00:00";
        $owner = $this->owner();
        $sam = $this->makeReader();
        $kim = $this->makeReader('kim', 'Kim');

        // Read on both (the earlier date counts), further on later on a copy.
        $this->setReadState($kept, ['read_at' => $at(12), 'progress' => 100, 'progress_at' => $at(12)], $owner);
        $this->setReadState($copies[0], ['read_at' => $at(10), 'progress' => 30, 'progress_at' => $at(14)], $owner);
        $this->setReadState($copies[1], ['read_at' => $at(11), 'progress' => 60, 'progress_at' => $at(13)], $owner);
        // Read on the copy only; the kept row has the newer position.
        $this->setReadState($kept, ['progress' => 20, 'progress_at' => $at(15)], $sam);
        $this->setReadState($copies[0], ['read_at' => $at(10), 'progress' => 100, 'progress_at' => $at(10)], $sam);
        // Marked by hand on the kept row, really being read on the copy.
        $this->setReadState($kept, ['read_at' => $at(10), 'progress' => 100, 'progress_at' => $at(10)], $kim);
        DB::table('chapter_reads')->where('user_id', $kim->id)->where('novel_chapter_id', $kept->id)->update(['manual' => true, 'bulk' => true]);
        $this->setReadState($copies[1], ['progress' => 50, 'progress_at' => $at(16)], $kim);

        $this->removeDuplicates($novel, 2, 0);

        $this->assertMerged($kept, $owner, $at(10), 30, $at(14));
        $this->assertMerged($kept, $sam, $at(10), 20, $at(15));
        $this->assertMerged($kept, $kim, $at(10), 50, $at(16));
        $this->assertFalse($this->readStateOf($kept, $kim)->manual, 'the position is real reading');
        $this->assertTrue($this->readStateOf($kept, $kim)->bulk, 'the read mark was a bulk one');
        $this->assertSame(3, DB::table('chapter_reads')->where('novel_id', $novel->id)->count());
    }

    private function assertMerged(NovelChapter $chapter, User $user, string $readAt, int $progress, string $progressAt): void
    {
        $row = $this->readStateOf($chapter, $user);
        $this->assertSame(
            [$readAt, $progress, $progressAt],
            [$row->read_at?->format('Y-m-d H:i:s'), $row->progress, $row->progress_at?->format('Y-m-d H:i:s')],
            $user->name
        );
    }

    public function test_readers_cannot_remove_duplicates(): void
    {
        $novel = $this->novel();
        $this->chapter($novel, 1, 'Chapter 1', 'c-1');
        $copy = $this->chapter($novel, 1, 'Chapter 1', 'c-1');
        $this->enableSignIn();

        $this->asSignedIn($this->makeReader())
            ->postJson(route('novels.remove_duplicates', $novel->id))->assertForbidden();

        $this->assertTrue($this->visible($copy));
    }
}
