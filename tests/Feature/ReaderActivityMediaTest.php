<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Novel;
use App\NovelChapter;
use App\Services\ReaderActivity;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * The Readers pages by medium (App\Services\ReaderActivity): web novels,
 * books, manga, comics and audiobooks, each in its unit; the ?medium= view
 * of every section; listening in active-today, streaks, sessions, history,
 * "reading now" and one reader's page.
 */
class ReaderActivityMediaTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const NOW = '2026-11-25 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::NOW));
    }

    private function read(NovelChapter $chapter, User $user, $at, bool $bulk = false): void
    {
        $this->markRead($chapter, $user, $at);
        DB::table('chapter_reads')->where('user_id', $user->id)->where('novel_chapter_id', $chapter->id)->update(['bulk' => $bulk]);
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

    /**
     * $user listened $seconds (real time) to $book in the hour $hour of $day
     * (a listening_activity row), at 2x: twice that of the book is recorded
     * (audio_seconds), so every figure below proves the pages show real time.
     */
    private function listen(User $user, Audiobook $book, string $day, int $hour, int $seconds): void
    {
        DB::table('listening_activity')->insert(['user_id' => $user->id, 'day' => $day, 'hour' => $hour, 'audiobook_id' => $book->id, 'seconds' => $seconds, 'audio_seconds' => $seconds * 2]);
    }

    private function progress(User $user, Audiobook $book, $at, int $positionMs = 3_600_000, ?string $device = 'Pixel 9'): void
    {
        DB::table('audiobook_progress')->insert([
            'user_id' => $user->id, 'audiobook_id' => $book->id, 'position_ms' => $positionMs, 'speed' => 1,
            'device' => $device, 'client' => 'Novarr app', 'ip' => '192.168.1.44', 'updated_at' => $at,
        ]);
    }

    /**
     * A seeded house: Sam reads every medium, the owner reads a novel and
     * listens; returns [owner, sam, series by medium => [novel, chapters], audiobook].
     */
    private function seedMedia(): array
    {
        $owner = $this->owner();
        $sam = $this->makeReader();
        $series = [];
        foreach ([Novel::MEDIUM_NOVEL => 'Web Saga', Novel::MEDIUM_BOOK => 'A Real Book', Novel::MEDIUM_MANGA => 'Ink Manga', Novel::MEDIUM_COMIC => 'Cape Comic'] as $medium => $name) {
            $series[$medium] = $this->novelWithChapters($name, 8, $medium);
        }

        // Web novel: Sam today 2, 3 days ago 1, 20 days ago 1, 50 days ago 1 (all-time 5). Owner: today 1.
        [, $n] = $series[Novel::MEDIUM_NOVEL];
        $this->read($n[1], $sam, now()->subHours(1));
        $this->read($n[2], $sam, now()->subHours(2));
        $this->read($n[3], $sam, now()->subDays(3));
        $this->read($n[4], $sam, now()->subDays(20));
        $this->read($n[5], $sam, now()->subDays(50));
        $this->read($n[1], $owner, now()->subHours(3));
        // Book: Sam 5 days ago 1, plus 2 bulk marks today (all-time only).
        [, $b] = $series[Novel::MEDIUM_BOOK];
        $this->read($b[1], $sam, now()->subDays(5));
        $this->read($b[2], $sam, now()->subMinutes(10), bulk: true);
        $this->read($b[3], $sam, now()->subMinutes(10), bulk: true);
        // Manga: Sam today 3; a read of a soft-deleted chapter counts nowhere.
        [, $m] = $series[Novel::MEDIUM_MANGA];
        $this->read($m[1], $sam, now()->subMinutes(50));
        $this->read($m[2], $sam, now()->subMinutes(45));
        $this->read($m[3], $sam, now()->subMinutes(40));
        $this->read($m[4], $sam, now()->subMinutes(35));
        $m[4]->delete();
        // Comic: the owner 10 days ago 2 issues.
        [, $c] = $series[Novel::MEDIUM_COMIC];
        $this->read($c[1], $owner, now()->subDays(10));
        $this->read($c[2], $owner, now()->subDays(10)->addMinutes(5));

        // Audiobook: the owner today 30 min (09:00) + 20 min (10:00), yesterday 1 h, 8 days ago 10 min, 40 days ago 1 h.
        $book = $this->audiobook('Heard It', $series[Novel::MEDIUM_BOOK][0]);
        $this->listen($owner, $book, '2026-11-25', 9, 1800);
        $this->listen($owner, $book, '2026-11-25', 10, 1200);
        $this->listen($owner, $book, '2026-11-24', 20, 3600);
        $this->listen($owner, $book, '2026-11-17', 7, 600);
        $this->listen($owner, $book, '2026-10-16', 7, 3600);
        // A deleted audiobook's listening counts nowhere.
        $gone = $this->audiobook('Gone Audio');
        $this->listen($sam, $gone, '2026-11-25', 11, 900);
        $gone->delete();

        return [$owner, $sam, $series, $book];
    }

    private function overview(?string $medium = null): array
    {
        return $this->get(route('readers.index', array_filter(['medium' => $medium])))->assertOk()->viewData('overview');
    }

    /** The medium switch marks $medium (and only it) as the current page. */
    private function assertCurrentMedium(string $medium, string $html): void
    {
        preg_match_all('/<a [^>]*data-medium-link="([a-z]+)"[^>]*>/', $html, $links, PREG_SET_ORDER);
        $this->assertCount(6, $links);
        $current = array_values(array_map(fn($l) => $l[1], array_filter($links, fn($l) => str_contains($l[0], 'aria-current="page"'))));
        $this->assertSame([$medium], $current);
    }

    private function figures(array $row): array
    {
        return array_intersect_key($row, array_flip(['today', 'week', 'month', 'total', 'readers']));
    }

    // ---- Figures by medium --------------------------------------------------

    public function test_by_medium_shows_each_medium_in_its_unit(): void
    {
        $this->seedMedia();
        $media = $this->overview()['media'];

        $this->assertSame(ReaderActivity::MEDIA, array_keys($media));
        $this->assertSame(['today' => 3, 'week' => 4, 'month' => 5, 'total' => 6, 'readers' => 2], $this->figures($media['novel']));
        $this->assertSame(['today' => 0, 'week' => 1, 'month' => 1, 'total' => 3, 'readers' => 1], $this->figures($media['book']));
        $this->assertSame(['today' => 3, 'week' => 3, 'month' => 3, 'total' => 3, 'readers' => 1], $this->figures($media['manga']));
        $this->assertSame(['today' => 0, 'week' => 0, 'month' => 2, 'total' => 2, 'readers' => 1], $this->figures($media['comic']));
        $this->assertSame(['today' => 3000, 'week' => 6600, 'month' => 7200, 'total' => 10800, 'readers' => 1], $this->figures($media['audiobook']));

        $html = $this->get(route('readers.index'))->assertOk()
            ->assertSee('id="byMedium"', false)
            ->assertSee('Web novels')->assertSee('Books')->assertSee('Manga')->assertSee('Comics')->assertSee('Audiobooks')
            ->getContent();
        preg_match('/id="byMedium".*?<\/table>/s', $html, $panel);
        $this->assertStringContainsString('2 <span class="reader-unit">issues</span>', $panel[0]);
        $this->assertStringContainsString('3 <span class="reader-unit">chapters</span>', $panel[0]);
        $this->assertStringContainsString('3 h', $panel[0]);          // all-time listening
        $this->assertStringContainsString('50 min', $panel[0]);       // today's listening
        $this->assertStringContainsString(route('readers.index', ['medium' => 'comic']), $panel[0]);
    }

    public function test_a_medium_nobody_used_keeps_its_row_with_muted_zeros(): void
    {
        $this->get(route('readers.index'))->assertOk();
        $media = $this->overview()['media'];
        foreach (ReaderActivity::MEDIA as $m) {
            $this->assertSame(['today' => 0, 'week' => 0, 'month' => 0, 'total' => 0, 'readers' => 0], $media[$m], $m);
        }
        $html = $this->get(route('readers.index'))->getContent();
        $this->assertSame(5, substr_count($html, 'class="is-unused"'));
    }

    public function test_all_view_tiles_and_readers_count_listening_separately(): void
    {
        [$owner, $sam] = $this->seedMedia();
        $o = $this->overview();

        // Reading tiles across the four reading media; listening apart.
        $this->assertSame(['active_today' => 2, 'accounts' => 2, 'today' => 6, 'week' => 8, 'month' => 11, 'listen_today' => 3000, 'listen_week' => 6600, 'listen_month' => 7200], $o['tiles']);

        $sf = $o['readers'][$sam->id];
        $this->assertSame([5, 7, 8, 11], [$sf['today'], $sf['week'], $sf['month'], $sf['total']]);
        $this->assertEquals(['novel' => 4, 'book' => 1, 'manga' => 3], $sf['month_by_medium']);
        $this->assertSame(0, $sf['listen_month']);

        $of = $o['readers'][$owner->id];
        $this->assertSame([1, 3, 3], [$of['today'], $of['month'], $of['total']]);
        $this->assertSame([3000, 6600, 7200, 10800], [$of['listen_today'], $of['listen_week'], $of['listen_month'], $of['listen_total']]);
        $this->assertEquals(['novel' => 1, 'comic' => 2], $of['month_by_medium']);

        $html = $this->get(route('readers.index'))->assertOk()->getContent();
        $this->assertStringContainsString('data-tile="listen-today">50 min', $html);
        // The per-medium mix under the 30-day figure, in words.
        preg_match('/data-reader="' . $sam->id . '".*?<\/tr>/s', $html, $row);
        $this->assertStringContainsString('Web novels 4', $row[0]);
        $this->assertStringContainsString('Manga 3', $row[0]);
        $this->assertStringNotContainsString('Comics', $row[0]);
        // The listening chart shows (someone listened), stacked like the reading one.
        $this->assertStringContainsString('id="listeningChart"', $html);
        $this->assertStringContainsString('Stacked bar chart of minutes listened per day', $html);
    }

    public function test_listening_counts_in_active_today_and_streaks(): void
    {
        $owner = $this->owner();
        $sam = $this->makeReader();
        $book = $this->audiobook('Streak Audio');
        // Sam only listens: today, yesterday, two days ago (streak 3). 30 s three days ago is too little.
        $this->listen($sam, $book, '2026-11-25', 8, 120);
        $this->listen($sam, $book, '2026-11-24', 8, 600);
        $this->listen($sam, $book, '2026-11-23', 8, 61);
        $this->listen($sam, $book, '2026-11-22', 8, 30);
        $this->listen($sam, $book, '2026-11-21', 8, 600);
        // The owner reads yesterday and listens today: streak 2.
        [, $c] = $this->novelWithChapters('Mixed Days', 2);
        $this->read($c[1], $owner, now()->subDay());
        $this->listen($owner, $book, '2026-11-25', 9, 300);

        $o = $this->overview();
        $this->assertSame(2, $o['tiles']['active_today']);
        $this->assertSame(3, $o['readers'][$sam->id]['streak']);
        $this->assertSame(2, $o['readers'][$owner->id]['streak']);

        // The audiobook view counts the same days.
        $this->assertSame(3, $this->overview('audiobook')['readers'][$sam->id]['streak']);
        // A reading view does not: the owner read only yesterday there.
        $this->assertSame(1, $this->overview('novel')['readers'][$owner->id]['streak']);
        $this->assertSame(0, $this->overview('novel')['tiles']['active_today']);
    }

    public function test_bulk_marks_stay_all_time_only_and_deleted_things_count_nowhere(): void
    {
        [, $sam] = $this->seedMedia();
        $book = $this->overview('book');
        // Two bulk marks today: in the all-time total, not today, not active today.
        $this->assertSame(['today' => 0, 'week' => 1, 'month' => 1, 'total' => 3], array_intersect_key($book['readers'][$sam->id], array_flip(['today', 'week', 'month', 'total'])));
        $this->assertSame(0, $book['tiles']['active_today']);

        // The soft-deleted manga chapter and the deleted audiobook are nowhere.
        $this->assertSame(3, $this->overview('manga')['readers'][$sam->id]['total']);
        $audio = $this->overview('audiobook');
        $this->assertSame(0, $audio['readers'][$sam->id]['listen_total']);
        // (The audiobook is shown by its book's name.)
        $this->assertSame(['A Real Book'], array_column($audio['popular_listened'], 'title'));
        $this->get(route('readers.index'))->assertDontSee('Gone Audio');
        $this->get(route('readers.history'))->assertDontSee('Gone Audio');
    }

    // ---- ?medium= -------------------------------------------------------------

    public function test_a_medium_view_filters_every_section(): void
    {
        [$owner, $sam, $series, $book] = $this->seedMedia();
        [, $mc] = $series[Novel::MEDIUM_MANGA];
        // Reading now: Sam on a manga page, the owner listening.
        \App\ReadingPosition::create(['user_id' => $sam->id, 'novel_id' => $mc[1]->novel_id, 'novel_chapter_id' => $mc[1]->id, 'progress' => 30, 'recorded_at' => now()->subMinute()]);
        $this->progress($owner, $book, now()->subMinutes(2));

        $response = $this->get(route('readers.index', ['medium' => 'manga']))->assertOk()
            ->assertSee('Ink Manga')
            ->assertDontSee('Web Saga')->assertDontSee('Cape Comic')->assertDontSee('id="byMedium"', false)
            ->assertDontSee('id="listeningChart"', false)->assertDontSee('Most listened')
            ->assertSee('Chapters today')
            ->assertSee(route('readers.history', ['medium' => 'manga']));
        $this->assertCurrentMedium('manga', $response->getContent());
        $o = $response->viewData('overview');
        $this->assertSame(['manga'], array_keys($o['media']));
        $this->assertSame([3, 3], [$o['tiles']['today'], $o['tiles']['month']]);
        $this->assertSame(['Ink Manga'], array_column($o['popular'], 'name'));
        $this->assertSame(0, $o['readers'][$owner->id]['month']);
        $this->assertNull($o['readers'][$owner->id]['last']);
        $this->assertSame('Ink Manga', $o['readers'][$sam->id]['last']['novel_name']);
        $this->assertCount(1, $response->viewData('now'));
        $this->assertCount(0, $response->viewData('listening'));
        $this->assertSame(['manga'], array_values(array_unique(array_column($response->viewData('recent'), 'medium'))));
        // The refresh keeps the medium.
        $this->assertStringContainsString('data-refresh-url="' . route('readers.now', ['medium' => 'manga']) . '"', $response->getContent());
        $this->get(route('readers.now', ['medium' => 'manga']))->assertOk()->assertSee('Ink Manga')->assertDontSee('LISTENING');

        // Comics count issues.
        $this->get(route('readers.index', ['medium' => 'comic']))->assertOk()
            ->assertSee('Issues in 30 days')->assertSee('Issues 1–2 (2 issues)');

        // Audiobooks: everything in time listened.
        $audio = $this->get(route('readers.index', ['medium' => 'audiobook']))->assertOk()
            ->assertSee('Listened today')->assertSee('Listening now')->assertSee('id="listeningChart"', false)
            ->assertDontSee('id="readingChart"', false)->assertDontSee('id="popularTable"', false)
            ->assertSee('id="popularListenedTable"', false)
            ->assertSee('data-figure="month">2 h', false)
            ->assertDontSee('Ink Manga');
        $this->assertCount(0, $audio->viewData('now'));
        $this->assertCount(1, $audio->viewData('listening'));
        $this->assertSame(['listen'], array_values(array_unique(array_column($audio->viewData('recent'), 'kind'))));
        $this->get(route('readers.now', ['medium' => 'audiobook']))->assertOk()->assertSee('A Real Book')->assertSee('1 LISTENING');
    }

    public function test_an_unknown_medium_means_all(): void
    {
        $this->seedMedia();
        $response = $this->get('/readers?medium=podcast')->assertOk()
            ->assertSee('id="byMedium"', false);
        $this->assertCurrentMedium('all', $response->getContent());
        $this->assertNull($response->viewData('medium'));
        $this->assertSame(ReaderActivity::MEDIA, array_keys($response->viewData('overview')['media']));
        $this->assertNull($this->get('/readers/history?medium[]=x')->assertOk()->viewData('medium'));
    }

    public function test_each_medium_view_is_cached_on_its_own(): void
    {
        [, $sam, $series] = $this->seedMedia();
        $this->assertSame(3, $this->overview('manga')['tiles']['today']);
        $this->assertSame(6, $this->overview()['tiles']['today']);
        $this->read($series[Novel::MEDIUM_MANGA][1][5], $sam, now()->subMinute());
        // Cached a minute, per view.
        $this->assertSame(3, $this->overview('manga')['tiles']['today']);
        $this->travel(ReaderActivity::CACHE_SECONDS + 1)->seconds();
        $this->assertSame(4, $this->overview('manga')['tiles']['today']);
        $this->assertTrue(Cache::has(\App\Http\Helpers\CacheHelper::readerActivityKey('manga')));
    }

    // ---- Popular ----------------------------------------------------------------

    public function test_most_read_carries_the_medium_and_most_listened_ranks_by_listeners_then_time(): void
    {
        [$owner, $sam, $series, $book] = $this->seedMedia();
        $other = $this->audiobook('Second Voice');
        $this->listen($sam, $other, '2026-11-20', 9, 300);
        $this->listen($owner, $other, '2026-11-20', 9, 300);

        $o = $this->overview();
        $this->assertSame(['Web Saga', 'Ink Manga', 'Cape Comic', 'A Real Book'], array_column($o['popular'], 'name'));
        $this->assertSame(['novel', 'manga', 'comic', 'book'], array_column($o['popular'], 'medium'));
        // Two listeners first, then time.
        $this->assertSame(['Second Voice', 'A Real Book'], array_column($o['popular_listened'], 'title'));
        $this->assertSame([2, 1], array_column($o['popular_listened'], 'listeners'));
        $this->assertSame([600, 7200], array_column($o['popular_listened'], 'seconds'));

        $html = $this->get(route('readers.index'))->assertOk()->getContent();
        preg_match('/id="popularTable".*?<\/table>/s', $html, $read);
        $this->assertStringContainsString('Comics</span>', $read[0]);
        $this->assertStringContainsString('<span class="reader-unit">issues</span>', $read[0]);
        preg_match('/id="popularListenedTable".*?<\/table>/s', $html, $listened);
        $this->assertStringContainsString('2 h', $listened[0]);
        $this->assertStringContainsString(route('audiobooks.show', $book->id), $listened[0]);
        $this->assertStringContainsString(e(route('readers.history', ['medium' => 'audiobook', 'novel' => $series[Novel::MEDIUM_BOOK][0]->id])), $listened[0]);
    }

    // ---- Listening sessions ---------------------------------------------------

    public function test_listening_sessions_merge_adjacent_hours_only(): void
    {
        $rows = [
            ['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-25', 'hour' => 1, 'seconds' => 600, 'title' => 'Book'],
            ['user_id' => 1, 'audiobook_id' => 8, 'day' => '2026-11-25', 'hour' => 0, 'seconds' => 60, 'title' => 'Other'],   // another book in between
            ['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-25', 'hour' => 0, 'seconds' => 3600, 'title' => 'Book'],
            ['user_id' => 2, 'audiobook_id' => 7, 'day' => '2026-11-24', 'hour' => 23, 'seconds' => 100, 'title' => 'Book'],  // another reader
            ['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-24', 'hour' => 23, 'seconds' => 1200, 'title' => 'Book'], // across midnight
            ['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-24', 'hour' => 21, 'seconds' => 300, 'title' => 'Book'],  // a gap of an hour
        ];
        $sessions = ReaderActivity::listeningSessions($rows);

        $this->assertSame([[1, 7, 5400, 3], [1, 8, 60, 1], [2, 7, 100, 1], [1, 7, 300, 1]],
            array_map(fn($s) => [$s['user_id'], $s['audiobook_id'], $s['seconds'], $s['hours']], $sessions));
        $this->assertSame('2026-11-24 23:00:00', $sessions[0]['started_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-25 01:59:59', $sessions[0]['ended_at']->format('Y-m-d H:i:s'));
        $this->assertSame('Listened 1 h 30 min', ReaderActivity::sessionChapters($sessions[0]));
        $this->assertSame('Listened 1 min', ReaderActivity::sessionChapters($sessions[1]));

        // The current hour ends now; a progress write inside the last hour is its end.
        $current = ReaderActivity::listeningSessions([['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-25', 'hour' => 12, 'seconds' => 60]]);
        $this->assertSame(self::NOW, $current[0]['ended_at']->format('Y-m-d H:i:s'));
        $written = ReaderActivity::listeningSessions([['user_id' => 1, 'audiobook_id' => 7, 'day' => '2026-11-25', 'hour' => 9, 'seconds' => 60, 'progress_at' => '2026-11-25 09:17:00']]);
        $this->assertSame('2026-11-25 09:17:00', $written[0]['ended_at']->format('Y-m-d H:i:s'));
    }

    public function test_recent_activity_and_history_mix_reading_and_listening(): void
    {
        [$owner, $sam] = $this->seedMedia();
        $recent = $this->get(route('readers.index'))->assertOk()
            ->assertSee('Listened 50 min')->assertSee('Not recorded')
            ->viewData('recent');
        // Newest first by when each ended: Sam's novel read (11:00), manga (11:25 newest), the owner's listening (10:59).
        $ends = array_map(fn($s) => $s['ended_at']->getTimestamp(), $recent);
        $sorted = $ends;
        rsort($sorted);
        $this->assertSame($sorted, $ends);
        $kinds = array_column($recent, 'kind');
        $this->assertContains('listen', $kinds);
        $this->assertContains('read', $kinds);

        // History: listening entries too; the medium filter keeps one.
        $all = $this->get(route('readers.history'))->assertOk()->assertSee('Listened 50 min')->assertSee('A Real Book');
        $this->assertContains('listen', array_column($all->viewData('sessions'), 'kind'));
        $audio = $this->get(route('readers.history', ['medium' => 'audiobook']))->assertOk()
            ->assertSee('<option value="audiobook" selected>', false);
        $this->assertSame(['listen'], array_values(array_unique(array_column($audio->viewData('sessions'), 'kind'))));
        $this->assertCount(4, $audio->viewData('sessions')); // today 09–10 merged, yesterday, 8 days, 40 days
        $comic = $this->get(route('readers.history', ['medium' => 'comic']))->assertOk();
        $this->assertSame(['comic'], array_values(array_unique(array_column($comic->viewData('sessions'), 'medium'))));
        // An address filter is reading only (listening has none); the reader filter applies to listening.
        $this->assertNotContains('listen', array_column($this->get(route('readers.history', ['ip' => '10.1.1.1']))->viewData('sessions'), 'kind'));
        $this->assertSame([], array_filter($this->get(route('readers.history', ['user' => $sam->id]))->viewData('sessions'), fn($s) => $s['kind'] === 'listen'));
        // The way back to Readers keeps the medium.
        $this->get(route('readers.history', ['medium' => 'comic']))->assertSee('href="' . route('readers.index', ['medium' => 'comic']) . '"', false);
    }

    public function test_history_pages_through_reads_and_listening_in_time_order(): void
    {
        $owner = $this->owner();
        $book = $this->audiobook('Long Listen');
        $novel = Novel::create(['name' => 'Paged Read', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 0]);
        $rows = [];
        // 80 reads, one every 2 hours from 13:00 two hours ago; 80 listening hours on the odd hours between.
        for ($n = 1; $n <= 80; $n++) {
            $chapter = NovelChapter::create(['novel_id' => $novel->id, 'chapter' => $n, 'book' => 0, 'label' => "Chapter {$n}", 'url' => "https://example.test/paged/{$n}"]);
            $rows[] = ['user_id' => $owner->id, 'novel_id' => $novel->id, 'novel_chapter_id' => $chapter->id, 'read_at' => now()->subHours(2 * $n)->setMinute(30), 'bulk' => false, 'manual' => false];
            $hour = now()->subHours(2 * $n + 1);
            $this->listen($owner, $book, $hour->toDateString(), (int) $hour->format('G'), 300);
        }
        DB::table('chapter_reads')->insert($rows);

        $first = $this->get(route('readers.history'))->assertOk();
        $this->assertTrue($first->viewData('rows')->hasMorePages());
        $items = $first->viewData('rows')->items();
        $this->assertCount(100, $items);
        // Alternating read, listen, read… newest first.
        $this->assertFalse(isset($items[0]->seconds));
        $this->assertTrue(isset($items[1]->seconds));
        $second = $this->get(route('readers.history', ['page' => 2]))->assertOk();
        $this->assertCount(60, $second->viewData('rows')->items());
        $this->assertFalse($second->viewData('rows')->hasMorePages());
        // 160 entries, none twice, none lost; each a session of its own (2 h apart).
        $this->assertCount(100, $first->viewData('sessions'));
        $this->assertCount(60, $second->viewData('sessions'));
        $this->assertStringContainsString('page=2', (string) $first->viewData('rows')->nextPageUrl());
    }

    // ---- Reading now, one reader ------------------------------------------------

    public function test_reading_now_marks_who_is_listening(): void
    {
        [$owner, $sam, , $book] = $this->seedMedia();
        $this->progress($owner, $book, now()->subMinutes(3), 5_400_000);
        $old = $this->audiobook('Old Listen');
        $this->progress($sam, $old, now()->subMinutes(30));

        $this->get(route('readers.now'))->assertOk()
            ->assertSee('data-listening-now="' . $owner->id . '"', false)
            ->assertSee('Listening')->assertSee('A Real Book')->assertSee('at 1 h 30 min')
            ->assertSee('15%')->assertSee('Pixel 9')->assertSee('3 min ago')
            ->assertSee('1 LISTENING')
            ->assertDontSee('Old Listen');
    }

    public function test_reader_page_breaks_down_by_medium_and_lists_listening(): void
    {
        [$owner, $sam, , $book] = $this->seedMedia();
        $this->progress($owner, $book, now()->subHours(1)->subMinutes(5), 1_800_000);

        $response = $this->get(route('readers.show', $owner->id))->assertOk()
            ->assertSee('id="byMedium"', false)
            ->assertSee(route('readers.history', ['user' => $owner->id, 'medium' => 'comic']))
            ->assertSee('data-position-kind="listen"', false)->assertSee('At 30 min')
            ->assertSee('Listened 50 min');
        $media = $response->viewData('media');
        $this->assertSame(['today' => 0, 'week' => 0, 'month' => 2, 'total' => 2], array_intersect_key($media['comic'], array_flip(['today', 'week', 'month', 'total'])));
        $this->assertSame(10800, $media['audiobook']['total']);
        $this->assertSame(0, $media['manga']['total']);
        // No "Readers" column on one reader's page.
        preg_match('/id="byMedium".*?<\/table>/s', $response->getContent(), $panel);
        $this->assertStringNotContainsString('data-label="Readers"', $panel[0]);

        // Sam's last activity on the dashboard is the newest of any medium (a manga read);
        // the owner's is the listening (its progress write, 10:55 today) — newer than their 09:00 novel read.
        $o = $this->overview();
        $this->assertSame('manga', $o['readers'][$sam->id]['last']['medium']);
        $last = $o['readers'][$owner->id]['last'];
        $this->assertSame(['listen', 'A Real Book', $book->id], [$last['kind'], $last['novel_name'], $last['audiobook_id']]);
        $this->assertSame('2026-11-25 10:55:00', $last['at']);
        $this->get(route('readers.index'))->assertSee(route('audiobooks.show', $book->id))->assertSee('Audiobooks · listened', false);
    }

    // ---- Discipline ------------------------------------------------------------

    public function test_the_overview_query_count_does_not_grow_with_readers_or_media(): void
    {
        $count = function (?string $medium) {
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('readers.index', array_filter(['medium' => $medium])))->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        [$owner, , $series, $book] = $this->seedMedia();
        $this->progress($owner, $book, now()->subMinute());
        $before = [];
        foreach ([null, 'novel', 'audiobook'] as $m) {
            $before[$m ?? 'all'] = $count($m);
        }

        foreach (['amy', 'ben', 'cat', 'dan'] as $i => $name) {
            $u = $this->makeReader($name, ucfirst($name));
            foreach ($series as [, $chapters]) {
                $this->read($chapters[6 + ($i % 2)], $u, now()->subMinutes(5 + $i));
            }
            $this->listen($u, $book, '2026-11-25', 8, 600);
            $this->progress($u, $book, now()->subMinutes(2));
        }
        foreach ([null, 'novel', 'audiobook'] as $m) {
            $this->assertSame($before[$m ?? 'all'], $count($m), 'view ' . ($m ?? 'all'));
        }
    }

    public function test_readers_still_cannot_open_the_pages(): void
    {
        $owner = $this->enableSignIn();
        $sam = $this->makeReader();
        $this->asSignedIn($sam);
        foreach ([route('readers.index', ['medium' => 'audiobook']), route('readers.now', ['medium' => 'manga']), route('readers.history', ['medium' => 'comic']), route('readers.show', $owner->id)] as $url) {
            $this->get($url)->assertForbidden();
        }
    }
}
