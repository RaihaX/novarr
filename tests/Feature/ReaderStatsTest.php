<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Audiobooks\ListeningProgress;
use App\Audiobooks\ListeningTime;
use App\Http\Controllers\Api\V1\StatsController;
use App\Novel;
use App\NovelChapter;
use App\Services\ReaderStats;
use App\Support\RouteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * Stats 2.0 (App\Services\ReaderStats, GET /api/v1/stats, /stats): figures
 * from seeded reads and listening, bulk marks kept out of activity, own data
 * only, day/hour bucketing in the app timezone, listening-seconds
 * accounting (ListeningTime caps) and the API's shape.
 */
class ReaderStatsTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private int $chapterNo = 0;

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

    private function series(string $name, string $medium = Novel::MEDIUM_NOVEL, bool $complete = false, array $tags = []): Novel
    {
        $novel = Novel::create(['name' => $name, 'author' => 'A', 'status' => $complete ? 1 : 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $novel->forceFill(['medium' => $medium])->save();
        foreach ($tags as $tag) {
            $id = DB::table('tags')->where('name', $tag)->value('id') ?? DB::table('tags')->insertGetId(['name' => $tag]);
            DB::table('novel_tag')->insert(['novel_id' => $novel->id, 'tag_id' => $id]);
        }

        return $novel;
    }

    private function chapter(Novel $novel, ?int $words = 1000): NovelChapter
    {
        $n = ++$this->chapterNo;
        $chapter = NovelChapter::create(['novel_id' => $novel->id, 'chapter' => $n, 'book' => 0, 'label' => "Chapter {$n}", 'url' => "https://example.test/{$novel->id}/{$n}"]);
        $chapter->forceFill(['status' => 1, 'download_date' => now()])->save();
        if ($words !== null) {
            $chapter->description = '<p>' . str_repeat('word ', 10) . '</p>';
            $chapter->save();
            DB::table('chapter_texts')->where('novel_chapter_id', $chapter->id)->update(['word_count' => $words]);
        }

        return $chapter;
    }

    private function read(int $userId, NovelChapter $chapter, string $at, bool $bulk = false): void
    {
        DB::table('chapter_reads')->insert([
            'user_id' => $userId, 'novel_id' => $chapter->novel_id, 'novel_chapter_id' => $chapter->id,
            'read_at' => $at, 'progress' => 100, 'progress_at' => $at, 'bulk' => $bulk, 'manual' => $bulk,
        ]);
    }

    private function audiobook(string $title, ?Novel $novel = null, int $durationMs = 36_000_000): Audiobook
    {
        $book = new Audiobook();
        $book->forceFill([
            'title' => $title, 'author' => 'Narrated', 'duration_ms' => $durationMs, 'novel_id' => $novel?->id,
            'status' => Audiobook::STATUS_READY, 'fingerprint' => sha1($title), 'dir' => 'x',
        ])->save();

        return $book;
    }

    /** $userId listened $seconds (real time) to $book at 2x: twice that of the book is recorded, and Stats shows real time. */
    private function listen(int $userId, Audiobook $book, string $day, int $hour, int $seconds): void
    {
        app(ListeningTime::class)->add($userId, $book->id, CarbonImmutable::parse(sprintf('%s %02d:10:00', $day, $hour), 'Australia/Perth'), $seconds, $seconds * 2);
    }

    // ------------------------------------------------------------------

    public function test_the_api_answers_the_documented_shape_for_each_range(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $token = $this->tokenFor($reader);

        $json = $this->asToken($token)->getJson('/api/v1/stats')->assertOk()->json();
        $this->assertSame(StatsController::KEYS, array_keys($json));
        $this->assertSame(30, $json['range']);
        $this->assertCount(30, $json['daily']);
        $this->assertSame('2026-11-27', $json['today']);
        $this->assertSame('2026-11-27', end($json['daily'])['date']);
        $this->assertSame(['date', 'chapters', 'words', 'listening_seconds'], array_keys($json['daily'][0]));
        $this->assertSame([
            'chapters_read', 'words_read', 'series_finished', 'books_finished', 'audiobooks_finished', 'listening_seconds',
            'current_streak', 'best_streak', 'active_today', 'chapters_today', 'words_today', 'listening_seconds_today',
            'chapters_week', 'listening_seconds_week', 'chapters_per_day', 'words_per_day', 'listening_minutes_per_day',
            'series_finished_by_medium',
        ], array_keys($json['headline']));
        $this->assertSame([
            'days', 'chapters', 'words', 'listening_seconds', 'active_days',
            'series_finished', 'books_finished', 'audiobooks_finished', 'series_finished_by_medium',
        ], array_keys($json['range_totals']));
        $this->assertSame(['novel' => 0, 'manga' => 0, 'book' => 0, 'comic' => 0], $json['headline']['series_finished_by_medium']);
        $this->assertSame(['novel' => 0, 'manga' => 0, 'book' => 0, 'comic' => 0], $json['range_totals']['series_finished_by_medium']);
        $this->assertSame(['start', 'chapters', 'words', 'listening_seconds'], array_keys($json['weekly'][0]));
        $this->assertSame(['start', 'end', 'max_minutes', 'days'], array_keys($json['heatmap']));
        $this->assertSame(['date', 'chapters', 'minutes', 'level'], array_keys($json['heatmap']['days'][0]));
        $this->assertSame(['medium', 'label', 'chapters', 'words', 'listening_seconds', 'minutes', 'share'], array_keys($json['by_medium'][0]));
        $this->assertSame(['novel', 'manga', 'book', 'audiobook', 'comic'], array_column($json['by_medium'], 'medium'));
        $this->assertCount(24, $json['hours']);
        $this->assertSame(['hour', 'chapters', 'minutes'], array_keys($json['hours'][0]));
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], array_column($json['weekdays'], 'label'));
        $this->assertSame([
            'year', 'chapters', 'words', 'listening_seconds', 'series_finished', 'books_finished', 'audiobooks_finished',
            'active_days', 'top_genre', 'top_series', 'busiest_month',
        ], array_keys($json['year']));
        $this->assertSame(['key', 'title', 'detail', 'earned', 'progress', 'current', 'target'], array_keys($json['milestones'][0]));
        $this->assertSame([], $json['top_series']);
        $this->assertSame([], $json['top_audiobooks']);

        // Heatmap: from a Monday 52 weeks back to today, one cell a day.
        $start = CarbonImmutable::parse($json['heatmap']['start']);
        $this->assertSame(1, (int) $start->format('N'));
        $this->assertSame('2026-11-27', $json['heatmap']['end']);
        $this->assertCount($start->diffInDays(CarbonImmutable::parse('2026-11-27')) + 1, $json['heatmap']['days']);

        $this->assertCount(90, $this->asToken($token)->getJson('/api/v1/stats?range=90')->assertOk()->json('daily'));
        $year = $this->asToken($token)->getJson('/api/v1/stats?range=365')->assertOk()->json();
        $this->assertCount(365, $year['daily']);
        $this->assertSame('2025-11-28', $year['daily'][0]['date']);
        // Anything else is the default range.
        $this->assertSame(30, $this->asToken($token)->getJson('/api/v1/stats?range=7')->assertOk()->json('range'));
    }

    public function test_it_is_a_reader_route_and_needs_a_sign_in(): void
    {
        $this->assertContains('api.v1.stats', RouteAccess::READER_ROUTES);
        $this->enableSignIn();
        $this->asNobody()->getJson('/api/v1/stats')->assertUnauthorized();
        $reader = $this->makeReader();
        $this->asSignedIn($reader)->get('/stats')->assertOk()->assertSee('Your stats');
    }

    public function test_figures_from_reads_and_listening_are_the_readers_own(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $other = $this->makeReader('kim', 'Kim');
        $fantasy = $this->series('Shadow Slave', Novel::MEDIUM_NOVEL, false, ['Fantasy', 'Action']);
        $manga = $this->series('Solo Levelling', Novel::MEDIUM_MANGA, false, ['Action']);
        $book = $this->series('Mistborn', Novel::MEDIUM_BOOK, false, ['Fantasy']);

        // Today: two novel chapters (2,000 + 3,000 words) and a manga chapter.
        $this->read($reader->id, $this->chapter($fantasy, 2000), '2026-11-27 08:15:00');
        $this->read($reader->id, $this->chapter($fantasy, 3000), '2026-11-27 09:05:00');
        $this->read($reader->id, $this->chapter($manga, null), '2026-11-27 09:30:00');
        // Yesterday and the day before: the book (both chapters: it's finished).
        $this->read($reader->id, $this->chapter($book, 5000), '2026-11-26 21:00:00');
        $this->read($reader->id, $this->chapter($book, 5000), '2026-11-25 07:00:00');
        // A bulk catch-up: in the all-time totals, never activity.
        $this->read($reader->id, $this->chapter($fantasy, 4000), '2026-11-27 09:59:00', bulk: true);
        // Someone else's reading is not ours.
        $this->read($other->id, $this->chapter($fantasy, 9000), '2026-11-27 08:00:00');

        $audio = $this->audiobook('The Final Empire', $book);
        $this->listen($reader->id, $audio, '2026-11-27', 7, 1800);
        $this->listen($reader->id, $audio, '2026-11-20', 22, 3600);
        $this->listen($other->id, $audio, '2026-11-27', 7, 999);
        DB::table('audiobook_progress')->insert(['user_id' => $reader->id, 'audiobook_id' => $audio->id, 'position_ms' => 1, 'speed' => 1, 'finished_at' => '2026-11-27 07:40:00', 'updated_at' => '2026-11-27 07:40:00']);

        $s = app(ReaderStats::class)->fresh($reader->id, 30);
        $h = $s['headline'];

        // All-time totals include the bulk mark (the other reader's 9,000 never).
        $this->assertSame(6 + 0, $h['chapters_read']);
        $this->assertSame(2000 + 3000 + 0 + 5000 + 5000 + 4000, $h['words_read']);
        // Activity leaves it out.
        $this->assertSame(3, $h['chapters_today']);
        $this->assertSame(5000, $h['words_today']);
        $this->assertSame(1800, $h['listening_seconds_today']);
        $this->assertSame(5, $h['chapters_week']);
        $this->assertSame(5400, $h['listening_seconds']);
        $this->assertSame(1800, $h['listening_seconds_week']); // the 20th is 8 days back
        $this->assertSame(3, $h['current_streak']);
        $this->assertTrue($h['active_today']);
        $this->assertSame(1, $h['series_finished']);
        $this->assertSame(1, $h['books_finished']);
        $this->assertSame(1, $h['audiobooks_finished']);
        $this->assertSame(round(5 / 30, 1), $h['chapters_per_day']);

        $this->assertSame([
            'days' => 30, 'chapters' => 5, 'words' => 15000, 'listening_seconds' => 5400, 'active_days' => 4,
            'series_finished' => 1, 'books_finished' => 1, 'audiobooks_finished' => 1,
            'series_finished_by_medium' => ['novel' => 0, 'manga' => 0, 'book' => 1, 'comic' => 0],
        ], $s['range_totals']);
        $today = end($s['daily']);
        $this->assertSame(['date' => '2026-11-27', 'chapters' => 3, 'words' => 5000, 'listening_seconds' => 1800], $today);

        // By medium: minutes = words / 250, 5 a manga chapter, real listening.
        $media = array_column($s['by_medium'], null, 'medium');
        $this->assertSame([2, 20], [$media['novel']['chapters'], $media['novel']['minutes']]);
        $this->assertSame([1, 5], [$media['manga']['chapters'], $media['manga']['minutes']]);
        $this->assertSame([2, 40], [$media['book']['chapters'], $media['book']['minutes']]);
        $this->assertSame([5400, 90], [$media['audiobook']['listening_seconds'], $media['audiobook']['minutes']]);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($s['by_medium'], 'share')), 0.001);

        // Genres: Fantasy = novel 20 + book 40 + its audiobook 90 minutes.
        $this->assertSame(['name' => 'Fantasy', 'chapters' => 4, 'minutes' => 150], $s['top_genres'][0]);
        $this->assertSame(['name' => 'Action', 'chapters' => 3, 'minutes' => 25], $s['top_genres'][1]);

        $this->assertSame(['Shadow Slave', 'Mistborn', 'Solo Levelling'], array_column($s['top_series'], 'name')); // ties: latest read first
        $this->assertSame('2026-11-26T13:00:00Z', $s['top_series'][1]['last_read_at']);
        $this->assertSame([['id' => $audio->id, 'title' => 'The Final Empire', 'author' => 'Narrated', 'novel_id' => $book->id, 'listening_seconds' => 5400]], $s['top_audiobooks']);

        // Time of day and weekday (Friday the 27th, Thursday 26th, Wednesday 25th, Friday 20th).
        $this->assertSame(2, $s['hours'][9]['chapters']);
        $this->assertSame(50, $s['hours'][7]['minutes']); // 07:00 book chapter (20 min) + 30 min listening
        $this->assertSame(60, $s['hours'][22]['minutes']);
        $this->assertSame([0, 0, 1, 1, 3, 0, 0], array_column($s['weekdays'], 'chapters'));
        // Fridays: 25 min reading + 30 + 60 min listening.
        $this->assertSame([0, 0, 20, 20, 115, 0, 0], array_column($s['weekdays'], 'minutes'));

        // Year in review.
        $this->assertSame(5, $s['year']['chapters']);
        $this->assertSame('Fantasy', $s['year']['top_genre']);
        $this->assertSame(['month' => '2026-11', 'label' => 'November', 'chapters' => 5], $s['year']['busiest_month']);
        $this->assertSame(1, $s['year']['series_finished']);

        // Heatmap: shades against the busiest day (the 20th, 60 min); today is
        // 5,000 words = 20 min + a manga chapter 5 + 30 listening.
        $cells = array_column($s['heatmap']['days'], null, 'date');
        $this->assertSame(60, $s['heatmap']['max_minutes']);
        $this->assertSame(['date' => '2026-11-27', 'chapters' => 3, 'minutes' => 55, 'level' => 4], $cells['2026-11-27']);
        $this->assertSame(4, $cells['2026-11-20']['level']);
        $this->assertSame(2, $cells['2026-11-25']['level']);
        $this->assertSame(0, $cells['2026-11-21']['level']);

        // Milestones.
        $earned = array_column(array_filter($s['milestones'], fn($m) => $m['earned']), 'key');
        $this->assertSame(['first_chapter', 'series_1', 'audiobook_1'], $earned);

        // The other reader sees only theirs.
        $theirs = app(ReaderStats::class)->fresh($other->id, 30)['headline'];
        $this->assertSame([1, 9000, 0], [$theirs['chapters_read'], $theirs['words_read'], $theirs['series_finished']]);
    }

    public function test_days_and_hours_are_in_the_app_timezone(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Late Night');
        // 23:30 Perth on the 26th is 15:30 UTC: still the 26th, hour 23.
        $this->read($reader->id, $this->chapter($novel), '2026-11-26 23:30:00');
        // 00:20 Perth on the 27th is 16:20 UTC on the 26th: the 27th, hour 0.
        $this->read($reader->id, $this->chapter($novel), '2026-11-27 00:20:00');

        $s = app(ReaderStats::class)->fresh($reader->id, 30);
        $days = array_column($s['daily'], 'chapters', 'date');
        $this->assertSame(1, $days['2026-11-26']);
        $this->assertSame(1, $days['2026-11-27']);
        $this->assertSame(1, $s['hours'][23]['chapters']);
        $this->assertSame(1, $s['hours'][0]['chapters']);
        $this->assertSame('Australia/Perth', $s['timezone']);

        // Listening at 06:30 UTC lands at 14:00 local.
        $book = $this->audiobook('Local');
        app(ListeningTime::class)->add($reader->id, $book->id, CarbonImmutable::parse('2026-11-27 06:30:00', 'UTC'), 120, 180);
        $row = DB::table('listening_activity')->first();
        $this->assertSame(['2026-11-27', 14, 120, 180], [substr((string) $row->day, 0, 10), (int) $row->hour, (int) $row->seconds, (int) $row->audio_seconds]);
        // The same hour adds to both figures; nothing at all adds nothing.
        app(ListeningTime::class)->add($reader->id, $book->id, CarbonImmutable::parse('2026-11-27 06:50:00', 'UTC'), 10, 18);
        app(ListeningTime::class)->add($reader->id, $book->id, CarbonImmutable::parse('2026-11-27 06:55:00', 'UTC'), 0, 0);
        $row = DB::table('listening_activity')->first();
        $this->assertSame([130, 198], [(int) $row->seconds, (int) $row->audio_seconds]);
        $this->assertSame(1, DB::table('listening_activity')->count());
    }

    public function test_streaks_count_reading_or_a_minute_of_listening(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Streaky');
        $book = $this->audiobook('Streak audio');
        // Best: 5 days in October; current: yesterday + the day before (today not yet).
        foreach (['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04', '2026-10-05', '2026-11-25'] as $d) {
            $this->read($reader->id, $this->chapter($novel), "{$d} 12:00:00");
        }
        $this->listen($reader->id, $book, '2026-11-26', 20, 60);
        // 59 seconds is not a day of listening.
        $this->listen($reader->id, $book, '2026-11-24', 20, 59);

        $h = app(ReaderStats::class)->fresh($reader->id, 30)['headline'];
        $this->assertSame(2, $h['current_streak']);
        $this->assertSame(5, $h['best_streak']);
        $this->assertFalse($h['active_today']);
    }

    public function test_late_night_reading_or_listening_keeps_the_previous_days_streak(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Night Owl');
        $book = $this->audiobook('Night audio');
        // 23 Nov read in the day; 24 Nov nothing until a listen at 1 am on 25
        // Nov; 25 Nov nothing more until a read at 3:30 am on 26 Nov; 26 Nov
        // read in the day. Today (27 Nov, 10:00) nothing yet.
        $this->read($reader->id, $this->chapter($novel), '2026-11-23 18:00:00');
        $this->listen($reader->id, $book, '2026-11-25', 1, 300);
        $this->read($reader->id, $this->chapter($novel), '2026-11-26 03:30:00');
        $this->read($reader->id, $this->chapter($novel), '2026-11-26 19:00:00');

        $h = app(ReaderStats::class)->fresh($reader->id, 30)['headline'];
        // 23, 24 (by the 1 am listen), 25 (its own listen, and the 3:30 am read), 26.
        $this->assertSame(4, $h['current_streak']);
        $this->assertSame(4, $h['best_streak']);
        // Streaks only: the chart days stay on the clock (no activity on 24 Nov).
        $daily = collect(app(ReaderStats::class)->fresh($reader->id, 30)['daily'])->keyBy('date');
        $this->assertSame(0, $daily['2026-11-24']['chapters']);
        $this->assertSame(0, $daily['2026-11-24']['listening_seconds']);
    }

    public function test_late_night_grace_ends_at_four_and_needs_a_minute_of_listening(): void
    {
        $reader = $this->makeReader();
        $novel = $this->series('Early Bird');
        $book = $this->audiobook('Early audio');
        $this->read($reader->id, $this->chapter($novel), '2026-11-24 18:00:00');
        // 4:00 on 26 Nov is morning: it does not keep 25 Nov.
        $this->read($reader->id, $this->chapter($novel), '2026-11-26 04:00:00');
        // 59 seconds before 4 am on 25 Nov does not keep 24 Nov either (it has its own read).
        $this->listen($reader->id, $book, '2026-11-25', 2, 59);
        // Bulk marks before 4 am are no activity.
        $this->read($reader->id, $this->chapter($novel), '2026-11-25 01:00:00', bulk: true);

        $h = app(ReaderStats::class)->fresh($reader->id, 30)['headline'];
        $this->assertSame(1, $h['current_streak']); // 26 Nov only
        $this->assertSame(1, $h['best_streak']);
    }

    public function test_listening_seconds_are_counted_from_progress_deltas_with_caps(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Paced', null, 10 * 3600 * 1000);
        $progress = app(ListeningProgress::class);
        $t0 = CarbonImmutable::parse('2026-11-27 08:00:00', 'Australia/Perth');
        $total = fn() => (int) DB::table('listening_activity')->where('user_id', $reader->id)->sum('seconds');
        $audio = fn() => (int) DB::table('listening_activity')->where('user_id', $reader->id)->sum('audio_seconds');

        // The first write has nothing to compare with.
        $progress->record($reader->id, $book, 0, 1.0, null, $t0);
        $this->assertSame(0, $total());
        $this->assertSame(0, $audio());
        // 15 s of playing at 1x.
        $progress->record($reader->id, $book, 15_000, 1.0, null, $t0->addSeconds(15));
        $this->assertSame(15, $total());
        $this->assertSame(15, $audio());
        // 15 s at 1.5x moves 22.5 s of audio: 15 s listened, 22 s of the book.
        $progress->record($reader->id, $book, 37_500, 1.5, null, $t0->addSeconds(30));
        $this->assertSame(30, $total());
        $this->assertSame(37, $audio());
        // Paused for an hour, then 15 s more: only the 15 s.
        $progress->record($reader->id, $book, 52_500, 1.0, null, $t0->addSeconds(3630));
        $this->assertSame(45, $total());
        $this->assertSame(52, $audio());
        // A seek an hour ahead 10 s later: at most the 10 s (+ the clock slack).
        $progress->record($reader->id, $book, 52_500 + 3_600_000, 1.0, null, $t0->addSeconds(3640));
        $this->assertSame(45 + 10 + ListeningTime::SLACK_SECONDS, $total());
        $this->assertSame(52 + 10 + ListeningTime::SLACK_SECONDS, $audio());
        // Going back adds nothing.
        $progress->record($reader->id, $book, 10_000, 1.0, null, $t0->addSeconds(3660));
        $this->assertSame(57, $total());
        $this->assertSame(64, $audio());
        // A stale (older) replayed write adds nothing.
        $progress->record($reader->id, $book, 900_000, 1.0, null, $t0->addSeconds(100));
        $this->assertSame(57, $total());
        $this->assertSame(64, $audio());
        // Offline for 2 hours of real listening, replayed in one write: capped.
        $progress->record($reader->id, $book, 10_000 + 7_200_000, 1.0, null, $t0->addSeconds(3660 + 7200));
        $this->assertSame(57 + ListeningTime::MAX_SECONDS_PER_WRITE, $total());
        $this->assertSame(64 + ListeningTime::MAX_SECONDS_PER_WRITE, $audio());

        // Pure function edge cases.
        $this->assertSame(0, ListeningTime::listenedSeconds(5000, $t0, 9000, $t0->subSeconds(5), 1.0));
        $this->assertSame(2, ListeningTime::listenedSeconds(0, $t0, 60_000, $t0, 1.0));
        $this->assertSame(20, ListeningTime::listenedSeconds(0, $t0, 60_000, $t0->addSeconds(30), 3.0));
    }

    public function test_audio_seconds_are_the_same_clamps_in_book_time(): void
    {
        $t0 = CarbonImmutable::parse('2026-11-27 08:00:00', 'Australia/Perth');
        // 15 s of wall clock at 1.8x moves 27 s of the book: 15 real, 27 audio.
        $this->assertSame(15, ListeningTime::listenedSeconds(0, $t0, 27_000, $t0->addSeconds(15), 1.8));
        $this->assertSame(27, ListeningTime::audioSeconds(0, $t0, 27_000, $t0->addSeconds(15), 1.8));
        // A seek forward: at most (wall + slack) × speed of the book.
        $this->assertSame((int) floor((10 + ListeningTime::SLACK_SECONDS) * 1.8), ListeningTime::audioSeconds(0, $t0, 3_600_000, $t0->addSeconds(10), 1.8));
        // The cap per write, in book time.
        $this->assertSame((int) floor(ListeningTime::MAX_SECONDS_PER_WRITE * 1.8), ListeningTime::audioSeconds(0, $t0, 7_200_000, $t0->addSeconds(7200), 1.8));
        $this->assertSame(ListeningTime::MAX_SECONDS_PER_WRITE, ListeningTime::listenedSeconds(0, $t0, 7_200_000, $t0->addSeconds(7200), 1.8));
        // Going back, standing still and a negative wall clock add nothing.
        $this->assertSame(0, ListeningTime::audioSeconds(9000, $t0, 5000, $t0->addSeconds(15), 1.8));
        $this->assertSame(0, ListeningTime::audioSeconds(5000, $t0, 5000, $t0->addSeconds(15), 1.8));
        $this->assertSame(0, ListeningTime::audioSeconds(5000, $t0, 9000, $t0->subSeconds(5), 1.8));
        // Speed is clamped as in listenedSeconds(): 0 means 1x, 10x is MAX_SPEED.
        $this->assertSame(2, ListeningTime::audioSeconds(0, $t0, 60_000, $t0, 0.0));
        $this->assertSame((int) floor(32 * ListeningProgress::MAX_SPEED), ListeningTime::audioSeconds(0, $t0, 3_600_000, $t0->addSeconds(30), 10.0));
    }

    public function test_stats_show_real_time_when_listening_faster(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Fast', null, 10 * 3600 * 1000);
        $progress = app(ListeningProgress::class);
        $t0 = CarbonImmutable::parse('2026-11-27 08:00:00', 'Australia/Perth');
        // Four writes 15 s apart at 2x: 45 s of real time, 90 s of the book.
        foreach ([0, 1, 2, 3] as $i) {
            $progress->record($reader->id, $book, $i * 30_000, 2.0, null, $t0->addSeconds($i * 15));
        }
        $this->assertSame(45, (int) DB::table('listening_activity')->sum('seconds'));
        // Book time is recorded beside it, shown nowhere.
        $this->assertSame(90, (int) DB::table('listening_activity')->sum('audio_seconds'));

        $s = app(ReaderStats::class)->fresh($reader->id, 30);
        $this->assertSame(45, $s['headline']['listening_seconds']);
        $this->assertSame(45, $s['headline']['listening_seconds_today']);
        $this->assertSame(45, $s['range_totals']['listening_seconds']);
        $this->assertSame(45, $s['top_audiobooks'][0]['listening_seconds']);
        $this->assertSame(45, array_column($s['daily'], 'listening_seconds', 'date')['2026-11-27']);
    }

    public function test_the_api_endpoint_records_listening_through_progress_writes(): void
    {
        $reader = $this->makeReader();
        $this->enableSignIn();
        $token = $this->tokenFor($reader);
        $book = $this->audiobook('Through the API');
        $this->asToken($token)->putJson("/api/v1/audiobooks/{$book->id}/progress", ['position_ms' => 60_000, 'speed' => 1, 'recorded_at' => '2026-11-27T01:00:00Z'])->assertOk();
        $this->asToken($token)->putJson("/api/v1/audiobooks/{$book->id}/progress", ['position_ms' => 75_000, 'speed' => 1, 'recorded_at' => '2026-11-27T01:00:15Z'])->assertOk();
        $json = $this->asToken($token)->getJson('/api/v1/stats')->assertOk()->json();
        $this->assertSame(15, $json['headline']['listening_seconds']);
        $this->assertSame(15, $json['headline']['listening_seconds_today']);
    }

    public function test_listening_rows_go_with_their_reader_and_audiobook(): void
    {
        $reader = $this->makeReader();
        $book = $this->audiobook('Gone');
        $this->listen($reader->id, $book, '2026-11-27', 8, 100);
        $book->forceDelete();
        $this->assertSame(0, DB::table('listening_activity')->count());
        $other = $this->audiobook('Kept');
        $this->listen($reader->id, $other, '2026-11-27', 8, 100);
        $reader->delete();
        $this->assertSame(0, DB::table('listening_activity')->count());
    }

    public function test_each_headline_has_its_range_value_and_finished_series_add_up(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $token = $this->tokenFor($reader);
        // Finished long ago (March): all time only. Finished this month: in every range.
        $old = $this->series('Old Saga', Novel::MEDIUM_NOVEL, true);
        $this->read($reader->id, $this->chapter($old, 1000), '2026-03-02 12:00:00');
        $manga = $this->series('Done Manga', Novel::MEDIUM_MANGA, true);
        $this->read($reader->id, $this->chapter($manga, null), '2026-11-20 12:00:00');
        $book = $this->series('Short Book', Novel::MEDIUM_BOOK);
        $this->read($reader->id, $this->chapter($book, 2000), '2026-10-10 12:00:00'); // 48 days back: 90 days and the year
        // An ongoing series is not finished, whatever is read.
        $ongoing = $this->series('Ongoing');
        $this->chapter($ongoing);
        $this->read($reader->id, $this->chapter($ongoing, 500), '2026-11-27 08:00:00');
        // A bulk mark: all time only, as every activity figure leaves it out.
        $this->read($reader->id, $this->chapter($ongoing, 700), '2026-11-27 08:00:00', bulk: true);
        // Audiobooks finished: their own count, never part of series finished.
        $audio = $this->audiobook('Heard', $book);
        $this->listen($reader->id, $audio, '2026-11-27', 7, 600);
        $this->listen($reader->id, $audio, '2026-06-01', 7, 1200);
        DB::table('audiobook_progress')->insert(['user_id' => $reader->id, 'audiobook_id' => $audio->id, 'position_ms' => 1, 'speed' => 1, 'finished_at' => '2026-06-01 07:40:00', 'updated_at' => '2026-06-01 07:40:00']);

        $json = $this->asToken($token)->getJson('/api/v1/stats')->assertOk()->json();
        $h = $json['headline'];
        $rt = $json['range_totals'];
        // All time.
        $this->assertSame([5, 3, 1, 1800], [$h['chapters_read'], $h['series_finished'], $h['audiobooks_finished'], $h['listening_seconds']]);
        $this->assertSame(['novel' => 1, 'manga' => 1, 'book' => 1, 'comic' => 0], $h['series_finished_by_medium']);
        $this->assertSame($h['series_finished'], array_sum($h['series_finished_by_medium']));
        // The last 30 days.
        $this->assertSame([2, 1, 0, 0, 600], [$rt['chapters'], $rt['series_finished'], $rt['books_finished'], $rt['audiobooks_finished'], $rt['listening_seconds']]);
        $this->assertSame(['novel' => 0, 'manga' => 1, 'book' => 0, 'comic' => 0], $rt['series_finished_by_medium']);

        $quarter = $this->asToken($token)->getJson('/api/v1/stats?range=90')->assertOk()->json('range_totals');
        $this->assertSame([2, 1], [$quarter['series_finished'], $quarter['books_finished']]);
        $this->assertSame(['novel' => 0, 'manga' => 1, 'book' => 1, 'comic' => 0], $quarter['series_finished_by_medium']);
        $year = $this->asToken($token)->getJson('/api/v1/stats?range=365')->assertOk()->json('range_totals');
        $this->assertSame([4, 3, 1, 1800], [$year['chapters'], $year['series_finished'], $year['audiobooks_finished'], $year['listening_seconds']]);
        $this->assertSame($year['series_finished'], array_sum($year['series_finished_by_medium']));
        // The range never changes the all-time figures.
        $perDay = array_flip(['chapters_per_day', 'words_per_day', 'listening_minutes_per_day']);
        $this->assertSame(array_diff_key($h, $perDay), array_diff_key($this->asToken($token)->getJson('/api/v1/stats?range=365')->json('headline'), $perDay));
    }

    public function test_the_page_tiles_follow_the_range_with_all_time_underneath(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $manga = $this->series('Done Manga', Novel::MEDIUM_MANGA, true);
        $this->read($reader->id, $this->chapter($manga, null), '2026-11-20 12:00:00');
        $book = $this->series('Short Book', Novel::MEDIUM_BOOK);
        $this->read($reader->id, $this->chapter($book, 2000), '2026-10-10 12:00:00');
        $audio = $this->audiobook('Heard', $book);
        $this->listen($reader->id, $audio, '2026-11-27', 7, 4 * 3600 + 37 * 60);
        $this->listen($reader->id, $audio, '2026-06-01', 7, 3600);
        DB::table('audiobook_progress')->insert(['user_id' => $reader->id, 'audiobook_id' => $audio->id, 'position_ms' => 1, 'speed' => 1, 'finished_at' => '2026-06-01 07:40:00', 'updated_at' => '2026-06-01 07:40:00']);

        $tile = fn(string $html, string $label) => preg_match('#<div class="dash-stat-value[^"]*">((?:(?!</div>).)*)</div>\s*<div class="dash-stat-label">' . preg_quote($label, '#') . '</div>(.*?)</div>\s*</div>#s', $html, $m)
            ? [trim(strip_tags($m[1])), trim(preg_replace('/\s+/', ' ', strip_tags($m[2])))] : null;

        $html = $this->asSignedIn($reader)->get('/stats?range=30')->assertOk()->getContent();
        $this->assertStringContainsString('The last 30 days', $html);
        $this->assertSame(['1', '2 all time'], $tile($html, 'Chapters read'));
        $this->assertSame(['4 h 37 min', '5 h 37 min all time'], $tile($html, 'Time listened'));
        $this->assertSame(['1', '1 manga 2 all time'], $tile($html, 'Series &amp; books finished'));
        $this->assertSame(['0', '1 all time'], $tile($html, 'Audiobooks finished'));
        // Streaks stand apart, after the ranged tiles.
        $this->assertGreaterThan(strpos($html, 'Audiobooks finished'), strpos($html, 'whatever the range'));
        $this->assertSame(['1day', 'Today done'], $tile($html, 'Current streak'));

        $html = $this->asSignedIn($reader)->get('/stats?range=90')->assertOk()->getContent();
        $this->assertSame(['2', '2 all time'], $tile($html, 'Chapters read'));
        $this->assertSame(['2', '1 manga · 1 book 2 all time'], $tile($html, 'Series &amp; books finished'));

        $html = $this->asSignedIn($reader)->get('/stats?range=365')->assertOk()->getContent();
        $this->assertSame(['1', '1 all time'], $tile($html, 'Audiobooks finished'));
        $this->assertSame(['5 h 37 min', '5 h 37 min all time'], $tile($html, 'Time listened'));
        // The heatmap says what it covers, whatever the range.
        $this->assertStringContainsString('Activity in the last 12 months', $html);
        // No decimal hours anywhere on the page.
        $this->assertDoesNotMatchRegularExpression('#\d\.\d\s*(<span class="dash-stat-unit">)?h\b#', $html);
    }

    public function test_the_web_page_draws_the_charts_with_seeded_data(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $novel = $this->series('Shadow Slave', Novel::MEDIUM_NOVEL, false, ['Fantasy']);
        $this->read($reader->id, $this->chapter($novel, 2500), '2026-11-27 08:15:00');

        $html = $this->asSignedIn($reader)->get('/stats?range=90')->assertOk()->getContent();
        foreach (['Your stats', 'stats-heatmap', 'Chapters per day', 'By medium', 'Shadow Slave', 'Fantasy', 'Milestones', '2026 so far'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('aria-current="page"', $html);
    }

    public function test_a_year_of_weeks_is_labelled_by_month_and_the_days_as_before(): void
    {
        $this->enableSignIn();
        $reader = $this->makeReader();
        $novel = $this->series('Shadow Slave', Novel::MEDIUM_NOVEL, false, ['Fantasy']);
        $this->read($reader->id, $this->chapter($novel, 2500), '2026-11-27 08:15:00');
        $axes = function (string $html): array {
            preg_match_all('#<div class="bar-chart-x([^"]*)"[^>]*>(.*?)</div>#s', $html, $m, PREG_SET_ORDER);

            return array_map(function (array $axis) {
                preg_match_all('#<span class="([^"]*)">([^<]*)</span>#', $axis[2], $spans, PREG_SET_ORDER);

                return ['class' => trim($axis[1]), 'spans' => array_map(fn($s) => [trim($s[1]), trim($s[2])], $spans)];
            }, $m);
        };

        // 1 year: a month name under each month's first week, nothing else; every other one hidden on a phone.
        $html = $this->asSignedIn($reader)->get('/stats?range=365')->assertOk()->getContent();
        $weekly = array_slice($axes($html), 0, 2);
        $this->assertCount(2, $weekly, 'chapters and listening per week');
        foreach ($weekly as $axis) {
            $this->assertSame('is-ticks', $axis['class']);
            $shown = array_values(array_filter($axis['spans'], fn($s) => $s[1] !== ''));
            $this->assertSame(['Dec', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov'], array_column($shown, 1));
            $this->assertSame(['is-shown', 'is-shown is-alt'], array_values(array_unique(array_column($shown, 0))));
            $this->assertCount(53, $axis['spans'], 'one slot per week: every bar is still there');
        }
        // Each bar keeps its own date in its hover text (the labels only changed).
        $this->assertSame(106, substr_count($html, 'title="Week of '));
        $this->assertStringContainsString('title="Week of 23 Nov: 1 chapters', $html);

        // 30 days: every fifth day and the last, but not the 25th (23 Nov),
        // which would touch the right-aligned last label.
        $thirty = $axes($this->asSignedIn($reader)->get('/stats?range=30')->assertOk()->getContent());
        foreach (array_slice($thirty, 0, 2) as $daily) {
            $this->assertSame('', $daily['class']);
            $this->assertCount(30, $daily['spans']);
            $this->assertSame(['29 Oct', '3 Nov', '8 Nov', '13 Nov', '18 Nov', '27 Nov'], array_values(array_filter(array_column($daily['spans'], 1))));
            $this->assertSame([0, 5, 10, 15, 20, 29], array_keys(array_filter(array_column($daily['spans'], 1))));
            $this->assertSame('is-shown is-last', $daily['spans'][29][0]);
        }
        // Hour of day keeps 18 beside 23 (wide columns: clear 1); the weekday chart labels every bar.
        [$hours, $weekdays] = array_slice($thirty, 2, 2);
        $this->assertSame(['00', '06', '12', '18', '23'], array_values(array_filter(array_column($hours['spans'], 1), fn($l) => $l !== '')));
        $this->assertSame(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], array_column($weekdays['spans'], 1));

        // 90 days: every fifteenth day and the last, not the 75th.
        $ninety = array_slice($axes($this->asSignedIn($reader)->get('/stats?range=90')->assertOk()->getContent()), 0, 2);
        foreach ($ninety as $daily) {
            $this->assertCount(90, $daily['spans']);
            $this->assertSame([0, 15, 30, 45, 60, 89], array_keys(array_filter(array_column($daily['spans'], 1))));
            $this->assertSame(['30 Aug', '14 Sep', '29 Sep', '14 Oct', '29 Oct', '27 Nov'], array_values(array_filter(array_column($daily['spans'], 1))));
        }
    }
}
