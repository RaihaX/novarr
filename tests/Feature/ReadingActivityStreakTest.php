<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\Services\ReaderStats;
use App\Services\ReadingActivity;
use App\Services\ReadingStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Any reading keeps a streak (App\Services\ReadingActivity): part of a
 * chapter, a re-read of a finished one and a single hand mark all count, on
 * the day they happened; bulk marks never do. The same days drive /stats
 * and the API (ReaderStats), the old per-reader page (ReadingStats) and
 * Readers (ReaderActivity), and the migration backfills them.
 */
class ReadingActivityStreakTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private int $chapterNo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Australia/Perth']);
        date_default_timezone_set('Australia/Perth');
        $this->at('2026-11-27 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Australia/Perth'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'Australia/Perth'));
    }

    private function series(string $name, string $medium = Novel::MEDIUM_MANGA): Novel
    {
        $novel = Novel::create(['name' => $name, 'author' => 'A', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $novel->forceFill(['medium' => $medium])->save();

        return $novel;
    }

    private function chapter(Novel $novel): NovelChapter
    {
        $n = ++$this->chapterNo;
        $chapter = NovelChapter::create(['novel_id' => $novel->id, 'chapter' => $n, 'book' => 0, 'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/{$n}"]);
        $chapter->forceFill(['status' => 1, 'download_date' => now()])->save();

        return $chapter;
    }

    /** A position write from the app at $time (Perth). */
    private function progress(string $token, NovelChapter $chapter, string $time, int $progress, bool $read = false): void
    {
        $this->at($time);
        $body = ['progress' => $progress] + ($read ? ['read' => true] : []);
        $this->asToken($token)->postJson("/api/v1/chapters/{$chapter->id}/progress", $body)->assertOk();
    }

    private function headline(int $userId): array
    {
        $this->at('2026-11-27 10:00:00');

        return app(ReaderStats::class)->fresh($userId, 30)['headline'];
    }

    public function test_reading_part_of_a_chapter_keeps_the_streak(): void
    {
        $reader = $this->makeReader();
        $this->enableSignIn();
        $token = $this->tokenFor($reader);
        // One very long chapter, read over three days and never finished.
        $long = $this->chapter($this->series('Long Chapter'));
        $this->progress($token, $long, '2026-11-24 19:00:00', 10);
        $this->progress($token, $long, '2026-11-25 12:00:00', 40);
        $this->progress($token, $long, '2026-11-26 21:00:00', 92);

        $h = $this->headline($reader->id);
        $this->assertSame(3, $h['current_streak']);
        $this->assertSame(0, $h['chapters_today']);
        $this->assertFalse($h['active_today']);
        $this->assertNull(DB::table('chapter_reads')->where('novel_chapter_id', $long->id)->value('read_at'));
    }

    public function test_re_reading_a_finished_chapter_counts_on_the_day_it_was_read_again(): void
    {
        $reader = $this->makeReader();
        $this->enableSignIn();
        $token = $this->tokenFor($reader);
        $chapter = $this->chapter($this->series('Again'));
        $this->progress($token, $chapter, '2026-11-25 20:00:00', 100, read: true);
        $this->progress($token, $chapter, '2026-11-26 12:37:00', 100);
        $this->progress($token, $chapter, '2026-11-27 08:00:00', 30);

        $h = $this->headline($reader->id);
        // 25, 26 and today (the read time stays 25 Nov).
        $this->assertSame(3, $h['current_streak']);
        $this->assertTrue($h['active_today']);
        $this->assertSame(0, $h['chapters_today']);
        $this->assertStringStartsWith('2026-11-25', (string) DB::table('chapter_reads')->where('novel_chapter_id', $chapter->id)->value('read_at'));
    }

    public function test_reading_before_four_am_keeps_the_day_before(): void
    {
        $reader = $this->makeReader();
        $this->enableSignIn();
        $token = $this->tokenFor($reader);
        $chapter = $this->chapter($this->series('Night'));
        $this->progress($token, $chapter, '2026-11-25 18:00:00', 20);
        // 00:10 on 26 Nov keeps 25 Nov and is 26 Nov's own reading too.
        $this->progress($token, $chapter, '2026-11-26 00:10:00', 50);

        $this->assertSame(2, $this->headline($reader->id)['current_streak']);
        // Only one row per reader, day, hour and series, however many writes.
        $this->progress($token, $chapter, '2026-11-26 00:20:00', 55);
        $this->assertSame(2, (int) DB::table('reading_activity')->where('user_id', $reader->id)->where('day', '2026-11-26')->value('events'));
    }

    public function test_bulk_marks_are_not_reading(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Bulk');
        $this->chapter($novel);
        $this->chapter($novel);
        $this->at('2026-11-26 12:00:00');
        $marked = app(\App\Services\ReadState::class)->markMany(NovelChapter::where('novel_id', $novel->id), true, now(), userId: $reader->id);
        $this->assertSame(2, $marked);

        $this->assertSame(0, DB::table('reading_activity')->count());
        $this->assertSame(0, $this->headline($reader->id)['current_streak']);
    }

    public function test_any_listening_keeps_the_streak(): void
    {
        $reader = $this->makeReader();
        $book = new \App\Audiobook();
        $book->forceFill(['title' => 'Short', 'author' => 'N', 'duration_ms' => 3_600_000, 'status' => \App\Audiobook::STATUS_READY, 'fingerprint' => 'x', 'dir' => 'x'])->save();
        app(\App\Audiobooks\ListeningTime::class)->add($reader->id, $book->id, CarbonImmutable::parse('2026-11-26 20:10:00', 'Australia/Perth'), 7, 13);

        $this->assertSame(1, $this->headline($reader->id)['current_streak']);
    }

    public function test_the_old_page_and_readers_count_any_reading(): void
    {
        $owner = $this->enableSignIn();
        $reader = $this->makeReader();
        $token = $this->tokenFor($reader);
        $chapter = $this->chapter($this->series('Everywhere'));
        $this->progress($token, $chapter, '2026-11-25 12:00:00', 30);
        $this->progress($token, $chapter, '2026-11-26 12:00:00', 60);

        $this->at('2026-11-27 10:00:00');
        $this->assertSame(2, app(ReadingStats::class)->fresh($reader->id)['streak']);
        $response = $this->asSignedIn($owner)->get(route('readers.index'))->assertOk();
        $this->assertSame(2, $response->viewData('overview')['readers'][$reader->id]['streak']);
        // Kept to the medium asked for: no web novel reading.
        $novels = $this->asSignedIn($owner)->get(route('readers.index', ['medium' => Novel::MEDIUM_NOVEL]))->assertOk();
        $this->assertSame(0, $novels->viewData('overview')['readers'][$reader->id]['streak']);
    }

    public function test_rows_go_with_their_reader_and_series(): void
    {
        $reader = $this->makeReader();
        $kept = $this->series('Kept');
        $gone = $this->series('Gone');
        ReadingActivity::record($reader->id, $kept->id, now());
        ReadingActivity::record($reader->id, $gone->id, now());
        $gone->forceDelete();
        $this->assertSame([$kept->id], DB::table('reading_activity')->pluck('novel_id')->map(fn($id) => (int) $id)->all());
        $reader->delete();
        $this->assertSame(0, DB::table('reading_activity')->count());
    }

    public function test_a_write_from_a_clock_running_ahead_is_today(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Ahead');
        ReadingActivity::record($reader->id, $novel->id, CarbonImmutable::parse('2026-11-28 09:00:00', 'Australia/Perth'));
        $this->assertSame('2026-11-27', substr((string) DB::table('reading_activity')->value('day'), 0, 10));
    }

    public function test_the_migration_backfills_from_reads_and_positions(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Backfill');
        $a = $this->chapter($novel);
        $b = $this->chapter($novel);
        $c = $this->chapter($novel);
        DB::table('chapter_reads')->insert([
            // Finished on 23 Nov, read again on 24 Nov.
            ['user_id' => $reader->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $a->id, 'read_at' => '2026-11-23 20:00:00', 'progress' => 100, 'progress_at' => '2026-11-24 12:37:05', 'bulk' => false, 'manual' => false],
            // Part of a chapter at 00:10 on 26 Nov (keeps 25 Nov).
            ['user_id' => $reader->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $b->id, 'read_at' => null, 'progress' => 92, 'progress_at' => '2026-11-26 00:10:51', 'bulk' => false, 'manual' => false],
            // A bulk mark: not reading.
            ['user_id' => $reader->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $c->id, 'read_at' => '2026-11-20 10:00:00', 'progress' => 100, 'progress_at' => '2026-11-20 10:00:00', 'bulk' => true, 'manual' => true],
        ]);
        DB::table('reading_activity')->delete();

        $migration = require database_path('migrations/2027_01_02_000001_create_reading_activity_table.php');
        $migration->up();

        $days = DB::table('reading_activity')->orderBy('day')->pluck('day')->map(fn($d) => substr((string) $d, 0, 10))->unique()->values()->all();
        $this->assertSame(['2026-11-23', '2026-11-24', '2026-11-26'], $days);
        // 23, 24, 25 (grace), 26: a streak ending yesterday.
        $this->assertSame(4, $this->headline($reader->id)['current_streak']);
    }
}
