<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\ListeningBackfill;
use App\Services\ReaderStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The one-time listening backfill (App\Audiobooks\ListeningBackfill, run by
 * the 2026_12_21_000001 migration): real seconds converted to book time at
 * the reader's speed, listening from before listening_activity existed
 * topped up from unfinished positions, and a second run adding nothing.
 */
class ListeningBackfillTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Australia/Perth']);
        date_default_timezone_set('Australia/Perth');
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Australia/Perth'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function audiobook(string $title): Audiobook
    {
        $book = new Audiobook();
        $book->forceFill([
            'title' => $title, 'author' => 'Narrated', 'duration_ms' => 36_000_000,
            'status' => Audiobook::STATUS_READY, 'fingerprint' => sha1($title), 'dir' => 'x',
        ])->save();

        return $book;
    }

    /** A row as written before audio_seconds existed (real seconds only). */
    private function row(int $userId, Audiobook $book, string $day, int $hour, int $seconds, int $audio = 0): void
    {
        DB::table('listening_activity')->insert(['user_id' => $userId, 'day' => $day, 'hour' => $hour, 'audiobook_id' => $book->id, 'seconds' => $seconds, 'audio_seconds' => $audio]);
    }

    private function progress(int $userId, Audiobook $book, int $positionMs, ?float $speed, ?string $finishedAt = null, ?string $updatedAt = '2026-11-30 21:40:00'): void
    {
        DB::table('audiobook_progress')->insert([
            'user_id' => $userId, 'audiobook_id' => $book->id, 'position_ms' => $positionMs, 'speed' => $speed ?? 1,
            'finished_at' => $finishedAt, 'updated_at' => $updatedAt,
        ]);
        if ($speed === null) {
            DB::table('audiobook_progress')->where('user_id', $userId)->where('audiobook_id', $book->id)->update(['speed' => 0]);
        }
    }

    /** @return array<string, array{0: int, 1: int}> "day h" => [seconds, audio_seconds] */
    private function rows(int $userId, Audiobook $book): array
    {
        $out = [];
        foreach (DB::table('listening_activity')->where('user_id', $userId)->where('audiobook_id', $book->id)->orderBy('day')->orderBy('hour')->get() as $r) {
            $out[substr((string) $r->day, 0, 10) . ' ' . (int) $r->hour] = [(int) $r->seconds, (int) $r->audio_seconds];
        }

        return $out;
    }

    public function test_rows_are_converted_at_the_readers_current_speed(): void
    {
        $reader = $this->makeReader();
        $fast = $this->audiobook('Fast');
        $none = $this->audiobook('No progress');
        $zero = $this->audiobook('Zero speed');
        $done = $this->audiobook('Already');
        // Positions small enough that no top-up applies.
        $this->progress($reader->id, $fast, 1000, 1.5);
        $this->progress($reader->id, $zero, 1000, null);
        $this->row($reader->id, $fast, '2026-12-01', 9, 100);
        $this->row($reader->id, $fast, '2026-12-01', 10, 15);
        $this->row($reader->id, $none, '2026-12-01', 9, 40);
        $this->row($reader->id, $zero, '2026-12-01', 9, 50);
        // Already in book time: left as it is.
        $this->row($reader->id, $done, '2026-12-01', 9, 60, 90);

        app(ListeningBackfill::class)->convert();

        // 15 × 1.5 = 22.5 rounds to 23.
        $this->assertSame(['2026-12-01 9' => [100, 150], '2026-12-01 10' => [15, 23]], $this->rows($reader->id, $fast));
        $this->assertSame(['2026-12-01 9' => [40, 40]], $this->rows($reader->id, $none));
        $this->assertSame(['2026-12-01 9' => [50, 50]], $this->rows($reader->id, $zero));
        $this->assertSame(['2026-12-01 9' => [60, 90]], $this->rows($reader->id, $done));
    }

    public function test_listening_before_the_log_tops_up_the_earliest_row(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Started early');
        // 2000 s into the book at 2x; 400 s of the book logged.
        $this->progress($reader->id, $book, 2_000_500, 2.0);
        $this->row($reader->id, $book, '2026-12-02', 8, 100);
        $this->row($reader->id, $book, '2026-12-01', 22, 50);
        $this->row($reader->id, $book, '2026-12-01', 21, 50);

        app(ListeningBackfill::class)->run();

        // missing = 2000 − 400 = 1600 → the earliest hour (1 Dec, 21:00), 800 real.
        $this->assertSame([
            '2026-12-01 21' => [50 + 800, 100 + 1600],
            '2026-12-01 22' => [50, 100],
            '2026-12-02 8' => [100, 200],
        ], $this->rows($reader->id, $book));
    }

    public function test_a_position_without_any_row_gets_one_in_the_hour_of_its_write(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Never logged');
        // Stored in the app timezone (Perth): 30 Nov 23:40 is that day's hour 23.
        $this->progress($reader->id, $book, 900_000, 1.5, null, '2026-11-30 23:40:00');

        app(ListeningBackfill::class)->run();

        $this->assertSame(['2026-11-30 23' => [600, 900]], $this->rows($reader->id, $book));
    }

    public function test_finished_small_and_unstarted_positions_are_left_alone(): void
    {
        $reader = $this->makeReader();
        $finished = $this->audiobook('Marked finished');
        $small = $this->audiobook('Just under');
        $edge = $this->audiobook('Just at');
        $unstarted = $this->audiobook('Unstarted');
        $this->progress($reader->id, $finished, 30_000_000, 1.0, '2026-12-01 10:00:00');
        // 100 logged + 299 missing: under the threshold.
        $this->progress($reader->id, $small, 399_999, 1.0);
        $this->row($reader->id, $small, '2026-12-01', 9, 100, 100);
        // 100 logged + exactly 300 missing: topped up.
        $this->progress($reader->id, $edge, 400_000, 1.0);
        $this->row($reader->id, $edge, '2026-12-01', 9, 100, 100);
        $this->progress($reader->id, $unstarted, 0, 1.0);

        app(ListeningBackfill::class)->run();

        $this->assertSame([], $this->rows($reader->id, $finished));
        $this->assertSame(['2026-12-01 9' => [100, 100]], $this->rows($reader->id, $small));
        $this->assertSame(['2026-12-01 9' => [100 + ListeningBackfill::TOP_UP_MIN_SECONDS, 100 + ListeningBackfill::TOP_UP_MIN_SECONDS]], $this->rows($reader->id, $edge));
        $this->assertSame([], $this->rows($reader->id, $unstarted));
    }

    public function test_a_second_run_and_the_migration_again_add_nothing(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Twice');
        $lone = $this->audiobook('Lone');
        $this->progress($reader->id, $book, 5_000_000, 1.25);
        $this->row($reader->id, $book, '2026-12-01', 9, 400);
        $this->progress($reader->id, $lone, 1_000_000, 1.0);

        app(ListeningBackfill::class)->run();
        $after = [$this->rows($reader->id, $book), $this->rows($reader->id, $lone)];
        $this->assertSame(5000, array_sum(array_column($after[0], 1)));
        $this->assertSame(1000, array_sum(array_column($after[1], 1)));

        app(ListeningBackfill::class)->run();
        (require database_path('migrations/2026_12_21_000001_add_audio_seconds_to_listening_activity.php'))->up();

        $this->assertSame($after, [$this->rows($reader->id, $book), $this->rows($reader->id, $lone)]);
    }

    public function test_the_production_case_reaches_the_books_position(): void
    {
        $reader = $this->makeReader();
        $other = $this->makeReader('alex', 'Alex');
        $book = $this->audiobook('The reported book');
        $this->progress($reader->id, $book, 13_142_113, 1.80);
        // Eleven rows, 5852 real seconds; the earliest 27 Nov hour 20 with 321 s.
        $this->row($reader->id, $book, '2026-11-27', 20, 321);
        foreach (range(1, 10) as $i) {
            $this->row($reader->id, $book, sprintf('2026-11-%02d', 28 + intdiv($i, 4)), 8 + $i, $i === 10 ? 554 : 553);
        }
        $this->assertSame(5852, (int) DB::table('listening_activity')->where('user_id', $reader->id)->sum('seconds'));
        // Someone else's listening is not theirs.
        $this->row($other->id, $book, '2026-11-27', 20, 100);

        app(ListeningBackfill::class)->run();

        $rows = $this->rows($reader->id, $book);
        $this->assertCount(11, $rows);
        $this->assertSame(13142, array_sum(array_column($rows, 1)));
        // Converted rows: 578 + 9 × 995 + 997 = 10530; the earliest takes the other 2612.
        $this->assertSame([321 + 1451, 578 + 2612], $rows['2026-11-27 20']);
        $this->assertSame(9 * 995 + 997, array_sum(array_column($rows, 1)) - $rows['2026-11-27 20'][1]);
        $this->assertSame(['2026-11-27 20' => [100, 100]], $this->rows($other->id, $book));

        // Real time: 5852 logged + round(2612 / 1.8) = 1451 from before the log.
        $this->assertSame(5852 + 1451, array_sum(array_column($rows, 0)));

        // Stats show real time (about 2.0 h), not the 3.65 h of the book.
        $s = app(ReaderStats::class)->fresh($reader->id, 30);
        $this->assertSame(7303, $s['headline']['listening_seconds']);
        $this->assertSame(2.03, round($s['headline']['listening_seconds'] / 3600, 2));
    }
}
