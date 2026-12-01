<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\ListeningProgress;
use App\Audiobooks\ListeningTime;
use App\Http\Controllers\Api\V1\StatsController;
use App\Novel;
use App\Services\ReaderStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Listening time from the clients' played_ms (App\Audiobooks\ListeningTime
 * mode 1: clamped by the wall clock, no per-write cap, spread back over the
 * hours it covers) and the Stats "Listening now" list (ReaderStats
 * listening_now, GET /api/v1/stats, /stats).
 */
class ListeningPlayedTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Australia/Perth']);
        date_default_timezone_set('Australia/Perth');
        // Friday 27 Nov 2026, 10:00 in Perth.
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00', 'Australia/Perth'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-27 10:00:00', 'Australia/Perth'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function audiobook(string $title, ?Novel $novel = null, int $durationMs = 36_000_000, string $author = 'Narrated'): Audiobook
    {
        $book = new Audiobook();
        $book->forceFill([
            'title' => $title, 'author' => $author, 'duration_ms' => $durationMs, 'novel_id' => $novel?->id,
            'status' => Audiobook::STATUS_READY, 'fingerprint' => sha1($title), 'dir' => 'x',
        ])->save();

        return $book;
    }

    private function at(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-27 ' . $time, 'Australia/Perth');
    }

    private function total(int $userId, string $column = 'seconds'): int
    {
        return (int) DB::table('listening_activity')->where('user_id', $userId)->sum($column);
    }

    /** @return array<string, int>  "day hour" => seconds */
    private function buckets(int $userId): array
    {
        $out = [];
        foreach (DB::table('listening_activity')->where('user_id', $userId)->orderBy('day')->orderBy('hour')->get() as $row) {
            $out[substr((string) $row->day, 0, 10) . ' ' . (int) $row->hour] = (int) $row->seconds;
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // played_ms

    public function test_played_ms_after_a_previous_write_is_clamped_by_the_wall_clock_and_slack(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Played');
        $progress = app(ListeningProgress::class);

        $progress->record($reader->id, $book, 0, 1.0, null, $this->at('08:00:00'));
        $this->assertSame(0, $this->total($reader->id));
        // 30 s played in a minute: 30 s.
        $progress->record($reader->id, $book, 30_000, 1.0, null, $this->at('08:01:00'), null, 30_000);
        $this->assertSame(30, $this->total($reader->id));
        // More than the minute that passed: the minute + slack.
        $progress->record($reader->id, $book, 120_000, 1.0, null, $this->at('08:02:00'), null, 90_000);
        $this->assertSame(30 + 60 + ListeningTime::SLACK_SECONDS, $this->total($reader->id));
        // Nothing played (a seek forward, a mark as finished): nothing, however far the position moved.
        $progress->record($reader->id, $book, 3_000_000, 1.0, true, $this->at('08:03:00'), null, 0);
        $this->assertSame(92, $this->total($reader->id));
        // Fractions of a second are dropped.
        $progress->record($reader->id, $book, 3_000_000, 1.0, null, $this->at('08:04:00'), null, 1_999);
        $this->assertSame(93, $this->total($reader->id));
    }

    public function test_the_first_write_counts_its_played_ms_up_to_a_day(): void
    {
        $reader = $this->makeReader();
        $progress = app(ListeningProgress::class);

        // Started offline: 90 minutes played, the first write at 09:30.
        $progress->record($reader->id, $this->audiobook('Offline'), 5_400_000, 1.0, null, $this->at('09:30:00'), null, 5_400_000);
        $this->assertSame(['2026-11-27 8' => 3600, '2026-11-27 9' => 1800], $this->buckets($reader->id));

        // A day at most (the API refuses more; record() clamps anyway).
        $other = $this->makeReader('kim', 'Kim');
        $progress->record($other->id, $this->audiobook('Long'), 1000, 1.0, null, $this->at('09:30:00'), null, 90_000_000);
        $this->assertSame(ListeningTime::MAX_PLAYED_SECONDS, $this->total($other->id));
    }

    public function test_two_hours_offline_in_one_write_are_credited_whole_with_no_per_write_cap(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Long drive');
        $progress = app(ListeningProgress::class);

        $progress->record($reader->id, $book, 10_000, 1.0, null, $this->at('07:00:00'));
        $progress->record($reader->id, $book, 10_000 + 7_200_000, 1.0, null, $this->at('09:00:00'), null, 7_200_000);
        $this->assertSame(7200, $this->total($reader->id));
        $this->assertGreaterThan(ListeningTime::MAX_SECONDS_PER_WRITE, $this->total($reader->id));
        $this->assertSame(['2026-11-27 7' => 3600, '2026-11-27 8' => 3600], $this->buckets($reader->id));
    }

    public function test_a_rewind_listened_again_counts(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Again');
        $progress = app(ListeningProgress::class);

        $progress->record($reader->id, $book, 600_000, 1.0, null, $this->at('08:00:00'));
        // Back 90 s, then 60 s listened: the position is 30 s behind where it was.
        $progress->record($reader->id, $book, 570_000, 1.0, null, $this->at('08:01:05'), null, 60_000);
        $this->assertSame(60, $this->total($reader->id));
    }

    public function test_a_resent_write_adds_at_most_the_slack_and_a_stale_one_nothing(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Twice');
        $progress = app(ListeningProgress::class);

        $progress->record($reader->id, $book, 0, 1.0, null, $this->at('08:00:00'));
        $progress->record($reader->id, $book, 60_000, 1.0, null, $this->at('08:01:00'), null, 60_000);
        $this->assertSame(60, $this->total($reader->id));
        // The same write again (no answer reached the client): same time, so the slack at most.
        // (MariaDB changes no row for an identical write and calls it stale: nothing added;
        // sqlite applies it: the slack.)
        $progress->record($reader->id, $book, 60_000, 1.0, null, $this->at('08:01:00'), null, 60_000);
        $afterResend = $this->total($reader->id);
        $this->assertGreaterThanOrEqual(60, $afterResend);
        $this->assertLessThanOrEqual(60 + ListeningTime::SLACK_SECONDS, $afterResend);
        // An older write is stale and adds nothing.
        $result = $progress->record($reader->id, $book, 30_000, 1.0, null, $this->at('08:00:30'), null, 600_000);
        $this->assertTrue($result['stale']);
        $this->assertSame($afterResend, $this->total($reader->id));
    }

    public function test_book_time_is_the_played_time_at_its_speed(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Fast');
        $progress = app(ListeningProgress::class);

        $progress->record($reader->id, $book, 0, 1.8, null, $this->at('08:00:00'));
        $progress->record($reader->id, $book, 180_000, 1.8, null, $this->at('08:02:00'), null, 100_000);
        $this->assertSame(100, $this->total($reader->id));
        $this->assertSame(180, $this->total($reader->id, 'audio_seconds'));
        // Stats show the real time.
        $this->assertSame(100, app(ReaderStats::class)->fresh($reader->id, 30)['headline']['listening_seconds']);
    }

    public function test_the_spread_splits_backwards_over_the_hours_with_exact_sums(): void
    {
        $pick = fn(array $parts) => array_map(fn($p) => [$p['day'], $p['hour'], $p['seconds'], $p['audio_seconds']], $parts);

        // Within one hour.
        $this->assertSame([['2026-11-27', 14, 600, 900]], $pick(ListeningTime::spread($this->at('14:20:00'), 600, 900)));
        // Two hours ending 14:20: 40 min in 12, 60 in 13, 20 in 14.
        $this->assertSame([
            ['2026-11-27', 12, 2400, 4800], ['2026-11-27', 13, 3600, 7200], ['2026-11-27', 14, 1200, 2400],
        ], $pick(ListeningTime::spread($this->at('14:20:00'), 7200, 14400)));
        // Across midnight into the previous day.
        $this->assertSame([['2026-11-26', 23, 1200, 1200], ['2026-11-27', 0, 600, 600]], $pick(ListeningTime::spread($this->at('00:10:00'), 1800, 1800)));
        // Listening that ends on the hour belongs to the hour before.
        $this->assertSame([['2026-11-27', 13, 30, 30]], $pick(ListeningTime::spread($this->at('14:00:00'), 30, 30)));
        // A UTC time is bucketed in the app timezone (06:20 UTC is 14:20 in Perth).
        $this->assertSame([['2026-11-27', 14, 60, 60]], $pick(ListeningTime::spread(CarbonImmutable::parse('2026-11-27 06:20:00', 'UTC'), 60, 60)));
        // Nothing to spread.
        $this->assertSame([], ListeningTime::spread($this->at('14:20:00'), 0, 0));

        // Book time in the same proportions, adding up exactly.
        $parts = ListeningTime::spread($this->at('14:20:07'), 7201, 12961);
        $this->assertSame(7201, array_sum(array_column($parts, 'seconds')));
        $this->assertSame(12961, array_sum(array_column($parts, 'audio_seconds')));
        foreach ($parts as $p) {
            $this->assertEqualsWithDelta($p['seconds'] * 12961 / 7201, $p['audio_seconds'], 1.0);
        }
        $this->assertSame([2394, 3600, 1207], array_column($parts, 'seconds'));
    }

    public function test_the_api_takes_played_ms_within_its_bounds(): void
    {
        $reader = $this->makeReader();
        $this->enableSignIn();
        $token = $this->tokenFor($reader);
        $book = $this->audiobook('Through the API');
        $url = "/api/v1/audiobooks/{$book->id}/progress";

        foreach ([-1, 86_400_001, 'abc', 1.5] as $bad) {
            $this->asToken($token)->putJson($url, ['position_ms' => 1000, 'speed' => 1, 'played_ms' => $bad])
                ->assertStatus(422)->assertJsonValidationErrors('played_ms');
        }
        $this->assertSame(0, DB::table('audiobook_progress')->count());

        $this->asToken($token)->putJson($url, ['position_ms' => 60_000, 'speed' => 1, 'recorded_at' => '2026-11-27T00:00:00Z', 'played_ms' => 86_400_000])
            ->assertOk()->assertJsonPath('stale', false);
        $this->assertSame(ListeningTime::MAX_PLAYED_SECONDS, $this->total($reader->id));

        // null is as absent: the position rule (15 s moved in 15 s).
        $this->asToken($token)->putJson($url, ['position_ms' => 75_000, 'speed' => 1, 'recorded_at' => '2026-11-27T00:00:15Z', 'played_ms' => null])->assertOk();
        $this->assertSame(86400 + 15, $this->total($reader->id));

        // A rewind with 10 s played, through the API, shows in the stats.
        $this->asToken($token)->putJson($url, ['position_ms' => 5_000, 'speed' => 1, 'recorded_at' => '2026-11-27T00:00:30Z', 'played_ms' => 10_000])->assertOk();
        $this->assertSame(86400 + 25, $this->total($reader->id));
    }

    // ------------------------------------------------------------------
    // listening_now

    private function place(int $userId, Audiobook $book, int $positionMs, string $updatedAt, float $speed = 1.0, ?string $finishedAt = null): void
    {
        DB::table('audiobook_progress')->insert([
            'user_id' => $userId, 'audiobook_id' => $book->id, 'position_ms' => $positionMs, 'speed' => $speed,
            'finished_at' => $finishedAt, 'updated_at' => $updatedAt,
        ]);
    }

    public function test_listening_now_lists_up_to_three_started_unfinished_audiobooks_newest_first(): void
    {
        $reader = $this->makeReader();
        $other = $this->makeReader('kim', 'Kim');
        $novel = Novel::create(['name' => 'The Final Empire (Mistborn 1)', 'author' => 'A', 'status' => 1, 'group_id' => 1, 'no_of_chapters' => 0]);

        $matched = $this->audiobook('Mistborn audio', $novel, 21_060_000, 'Brandon Sanderson');
        $this->place($reader->id, $matched, 16_080_000, '2026-11-27 09:30:00', 1.8);
        $full = $this->audiobook('At the very end', null, 10_000);
        $this->place($reader->id, $full, 10_000, '2026-11-27 09:00:00');
        $unknown = $this->audiobook('No duration', null, 0);
        $this->place($reader->id, $unknown, 5_000, '2026-11-27 08:00:00');
        $older = $this->audiobook('Fourth', null, 10_000);
        $this->place($reader->id, $older, 1_000, '2026-11-20 08:00:00');
        // Left out: finished, never started (position 0), deleted, someone else's.
        $done = $this->audiobook('Finished', null, 10_000);
        $this->place($reader->id, $done, 5_000, '2026-11-27 09:50:00', 1.0, '2026-11-27 09:50:00');
        $zero = $this->audiobook('Opened', null, 10_000);
        $this->place($reader->id, $zero, 0, '2026-11-27 09:55:00');
        $gone = $this->audiobook('Deleted', null, 10_000);
        $this->place($reader->id, $gone, 5_000, '2026-11-27 09:56:00');
        $gone->delete();
        $this->place($other->id, $this->audiobook('Theirs', null, 10_000), 5_000, '2026-11-27 09:57:00');

        $now = app(ReaderStats::class)->fresh($reader->id, 30)['listening_now'];
        $this->assertSame([$matched->id, $full->id, $unknown->id], array_column($now, 'audiobook_id'));
        $this->assertSame([
            'audiobook_id' => $matched->id,
            'title' => 'The Final Empire (Mistborn 1)',
            'author' => 'Brandon Sanderson',
            'novel_id' => $novel->id,
            'position_ms' => 16_080_000,
            'duration_ms' => 21_060_000,
            'percent' => 76, // 76.35… rounded down
            'speed' => 1.8,
            'updated_at' => '2026-11-27T01:30:00Z',
        ], $now[0]);
        // At the very end but not finished: 99, never 100. Unknown duration: 0. No match: the audiobook's own title.
        $this->assertSame(['At the very end', 99, null], [$now[1]['title'], $now[1]['percent'], $now[1]['novel_id']]);
        $this->assertSame([0, 0], [$now[2]['percent'], $now[2]['duration_ms']]);

        // When those are finished, the fourth moves up.
        DB::table('audiobook_progress')->where('audiobook_id', $full->id)->update(['finished_at' => '2026-11-27 09:00:00']);
        $this->assertSame([$matched->id, $unknown->id, $older->id], array_column(app(ReaderStats::class)->fresh($reader->id, 30)['listening_now'], 'audiobook_id'));
        // Nothing started: [].
        $this->assertSame([], app(ReaderStats::class)->fresh($this->makeReader('lee', 'Lee')->id, 30)['listening_now']);
    }

    public function test_listening_now_is_the_last_key_of_the_api_answer(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $token = $this->tokenFor($reader);

        $json = $this->asToken($token)->getJson('/api/v1/stats')->assertOk()->json();
        $this->assertSame('listening_now', array_key_last($json));
        $this->assertSame(StatsController::KEYS, array_keys($json));
        $this->assertSame([], $json['listening_now']);

        $book = $this->audiobook('Now playing', null, 3_600_000);
        $this->place($reader->id, $book, 1_800_000, '2026-11-27 09:00:00', 1.5);
        \Illuminate\Support\Facades\Cache::flush();
        $json = $this->asToken($token)->getJson('/api/v1/stats')->assertOk()->json();
        $this->assertSame(['audiobook_id', 'title', 'author', 'novel_id', 'position_ms', 'duration_ms', 'percent', 'speed', 'updated_at'], array_keys($json['listening_now'][0]));
        $this->assertSame(50, $json['listening_now'][0]['percent']);
        $this->assertEquals(1.5, $json['listening_now'][0]['speed']);
    }

    public function test_the_web_page_shows_listening_now_only_when_there_is_some(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $this->assertStringNotContainsString('Listening now', $this->asSignedIn($reader)->get('/stats')->assertOk()->getContent());

        // 4 h 28 min of 5 h 51 min at 1.8x: 1 h 23 min of the book left, about 46 min.
        $book = $this->audiobook('The Well of Ascension', null, 21_060_000, 'Brandon Sanderson');
        $this->place($reader->id, $book, 16_080_000, '2026-11-27 09:30:00', 1.8);
        \Illuminate\Support\Facades\Cache::flush();
        $html = $this->asSignedIn($reader)->get('/stats')->assertOk()->getContent();
        foreach (['Listening now', 'The Well of Ascension', 'Brandon Sanderson', '4 h 28 min of 5 h 51 min · 76%', 'At 1.8× the rest takes about 46 min.', route('audiobooks.show', $book->id)] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }

        // At 1x there is no speed note.
        DB::table('audiobook_progress')->update(['speed' => 1]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertStringNotContainsString('the rest takes about', $this->asSignedIn($reader)->get('/stats')->assertOk()->getContent());
    }
}
