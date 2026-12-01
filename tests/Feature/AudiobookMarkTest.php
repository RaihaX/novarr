<?php

namespace Tests\Feature;

use App\Audiobook;
use App\Services\ReaderStats;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\UsesAccounts;
use Tests\TestCase;

/**
 * "Mark as unread" and "Mark as finished" for an audiobook: no endpoint of
 * their own, an ordinary PUT /api/v1/audiobooks/{id}/progress with the body
 * the web player and the phone apps share:
 *
 *   unread    {position_ms: 0, speed, finished: false, played_ms: 0}
 *   finished  {position_ms: <stored>, speed, finished: true, played_ms: 0}
 *
 * played_ms: 0 selects the played-time rule, so neither credits listening.
 * Pins what the reader then sees everywhere (continue, Stats' Listening now
 * and finished counts, the web shelves, the list items) and how later writes
 * from other devices are ordered against a mark.
 */
class AudiobookMarkTest extends TestCase
{
    use RefreshDatabase;
    use UsesAccounts;

    private const HOUR = 3_600_000;

    private User $reader;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Australia/Perth']);
        date_default_timezone_set('Australia/Perth');
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:00:00', 'Australia/Perth'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-27 10:00:00', 'Australia/Perth'));
        Cache::put('dashboard_attention', [], 900);

        $this->enableSignIn();
        $this->reader = $this->makeReader();
        $this->token = $this->tokenFor($this->reader);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function audiobook(string $title = 'A Court of Thorns and Roses', int $durationMs = 43_260_000): Audiobook
    {
        $book = new Audiobook();
        $book->forceFill([
            'title' => $title, 'author' => 'Sarah J. Maas', 'duration_ms' => $durationMs,
            'status' => Audiobook::STATUS_READY, 'fingerprint' => sha1($title), 'dir' => 'x',
        ])->save();

        return $book;
    }

    private function putProgress(Audiobook $book, array $body)
    {
        return $this->asToken($this->token)->putJson("/api/v1/audiobooks/{$book->id}/progress", $body)->assertOk();
    }

    private function markUnread(Audiobook $book, float $speed = 1)
    {
        return $this->putProgress($book, ['position_ms' => 0, 'speed' => $speed, 'finished' => false, 'played_ms' => 0]);
    }

    private function markFinished(Audiobook $book, int $storedPositionMs, float $speed = 1)
    {
        return $this->putProgress($book, ['position_ms' => $storedPositionMs, 'speed' => $speed, 'finished' => true, 'played_ms' => 0]);
    }

    /** The reader listens: a played_ms write $minutes after the last one. */
    private function listen(Audiobook $book, int $positionMs, int $playedMs, ?CarbonImmutable $at = null)
    {
        return $this->putProgress($book, ['position_ms' => $positionMs, 'speed' => 1, 'played_ms' => $playedMs] + ($at ? ['recorded_at' => $at->toIso8601String()] : []));
    }

    private function listened(): array
    {
        return [
            (int) DB::table('listening_activity')->where('user_id', $this->reader->id)->sum('seconds'),
            (int) DB::table('listening_activity')->where('user_id', $this->reader->id)->sum('audio_seconds'),
        ];
    }

    private function continueIds(): array
    {
        return array_column($this->asToken($this->token)->getJson('/api/v1/audiobooks/continue')->assertOk()->json('audiobooks'), 'id');
    }

    /** Stats through the API (the cached answer, as a client gets it). */
    private function stats(int $range = 30): array
    {
        return $this->asToken($this->token)->getJson("/api/v1/stats?range={$range}")->assertOk()->json();
    }

    private function listItem(Audiobook $book): array
    {
        $items = collect($this->asToken($this->token)->getJson('/api/v1/audiobooks')->assertOk()->json('audiobooks'));

        return $items->firstWhere('id', $book->id);
    }

    /** The reader opened the book to test it: a minute in (the request's "1 min of 12 h 1 min · 0%"). */
    private function openedToTest(Audiobook $book): void
    {
        $this->listen($book, 60_000, 60_000, Carbon::now()->toImmutable()->subMinutes(10));
    }

    public function test_mark_as_unread_forgets_the_place_everywhere(): void
    {
        $book = $this->audiobook();
        $this->openedToTest($book);
        $before = $this->listened();
        $this->assertSame([60, 60], $before);

        // Warm every cache the reader's places could come from.
        $this->assertSame([$book->id], $this->continueIds());
        foreach (ReaderStats::RANGES as $range) {
            $this->assertSame([$book->id], array_column($this->stats($range)['listening_now'], 'audiobook_id'));
        }
        $this->assertStringContainsString('1 min of 12 h 1 min · 0%', $this->asSignedIn($this->reader)->get('/stats')->assertOk()->getContent());

        $json = $this->markUnread($book)->json();
        $this->assertFalse($json['stale']);
        $this->assertSame(0, $json['progress']['position_ms']);
        $this->assertFalse($json['progress']['finished']);

        // Gone from continue and from Stats' Listening now (the cached answers too, every range).
        $this->assertSame([], $this->continueIds());
        foreach (ReaderStats::RANGES as $range) {
            $this->assertSame([], $this->stats($range)['listening_now']);
        }
        $this->assertStringNotContainsString('Listening now', $this->asSignedIn($this->reader)->get('/stats')->assertOk()->getContent());

        // The web shelves: no Continue listening on Audiobooks or Home; the tile reads as not started.
        $shelf = $this->asSignedIn($this->reader)->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Continue listening', $shelf);
        $this->assertStringNotContainsString(' left</span>', $shelf);
        $this->assertStringNotContainsString('% listened', $shelf);
        $this->assertStringNotContainsString('home-cover-edge', $shelf);
        $this->assertStringNotContainsString('continue-listening-section', $this->asSignedIn($this->reader)->get('/')->assertOk()->getContent());

        // The list item and the detail: at 0, not finished.
        $this->assertSame(['position_ms' => 0, 'finished' => false], array_intersect_key($this->listItem($book)['progress'], ['position_ms' => 1, 'finished' => 1]));
        $detail = $this->asToken($this->token)->getJson("/api/v1/audiobooks/{$book->id}")->assertOk()->json('audiobook.progress');
        $this->assertSame([0, false], [$detail['position_ms'], $detail['finished']]);

        // The player page offers Mark as finished only.
        $page = $this->asSignedIn($this->reader)->get(route('audiobooks.show', $book->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-ab-mark="unread"\s+hidden/', $page);
        $this->assertDoesNotMatchRegularExpression('/data-ab-mark="finished"\s+hidden/', $page);

        // No listening time for the mark.
        $this->assertSame($before, $this->listened());
    }

    public function test_mark_as_finished_keeps_the_place_and_counts_as_finished(): void
    {
        $book = $this->audiobook();
        $this->listen($book, 5 * self::HOUR, 30 * 60_000, Carbon::now()->toImmutable()->subMinutes(40));
        $before = $this->listened();
        $this->assertSame(0, $this->stats()['headline']['audiobooks_finished']);
        $this->assertSame(0, $this->stats(365)['year']['audiobooks_finished']);

        $json = $this->markFinished($book, 5 * self::HOUR, 1.5)->json();
        $this->assertSame([5 * self::HOUR, true, false], [$json['progress']['position_ms'], $json['progress']['finished'], $json['stale']]);
        $this->assertEquals(1.5, (float) DB::table('audiobook_progress')->value('speed'));

        $this->assertSame([], $this->continueIds());
        $stats = $this->stats();
        $this->assertSame([], $stats['listening_now']);
        $this->assertSame(1, $stats['headline']['audiobooks_finished']);
        $this->assertSame(1, $this->stats(365)['year']['audiobooks_finished']);
        $this->assertTrue(collect($stats['milestones'])->firstWhere('key', 'audiobook_1')['earned']);

        $this->assertTrue($this->listItem($book)['progress']['finished']);
        $shelf = $this->asSignedIn($this->reader)->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('Continue listening', $shelf);
        $this->assertStringContainsString(', finished"', $shelf);

        // The player page: shown as finished, Mark as unread offered, Mark as finished not.
        $page = $this->asSignedIn($this->reader)->get(route('audiobooks.show', $book->id))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/data-ab-mark-state\s+hidden/', $page);
        $this->assertMatchesRegularExpression('/data-ab-mark="finished"\s+hidden/', $page);
        $this->assertDoesNotMatchRegularExpression('/data-ab-mark="unread"\s+hidden/', $page);

        $this->assertSame($before, $this->listened());
    }

    public function test_a_book_never_started_can_be_marked_finished(): void
    {
        $book = $this->audiobook();
        $json = $this->markFinished($book, 0)->json();
        $this->assertSame([0, true], [$json['progress']['position_ms'], $json['progress']['finished']]);
        $this->assertSame(1, $this->stats()['headline']['audiobooks_finished']);
        $this->assertSame([0, 0], $this->listened());
        // The tile still reads as finished, with a full bar.
        $shelf = $this->asSignedIn($this->reader)->get(route('audiobooks.index'))->assertOk()->getContent();
        $this->assertStringContainsString(', finished"', $shelf);
        $this->assertStringContainsString('<i style="width: 100%">', $shelf);
    }

    public function test_neither_mark_adds_listening_time_even_long_after_the_last_write(): void
    {
        $book = $this->audiobook();
        // The last write was three days ago, two hours in.
        $this->listen($book, 2 * self::HOUR, 20 * 60_000, Carbon::now()->toImmutable()->subDays(3));
        $before = $this->listened();
        $this->assertSame([1200, 1200], $before);

        // Finished from where it is (a big forward jump would be credited by the position rule).
        $this->markFinished($book, 12 * self::HOUR);
        $this->assertSame($before, $this->listened());

        $this->travel(5)->hours();
        $this->markUnread($book);
        $this->assertSame($before, $this->listened());

        // And straight after another listen (a short wall clock since the last write).
        $this->travel(2)->minutes();
        $this->listen($book, 60_000, 60_000);
        $afterListen = $this->listened();
        $this->travel(1)->seconds();
        $this->markFinished($book, 60_000);
        $this->travel(1)->seconds();
        $this->markUnread($book);
        $this->assertSame($afterListen, $this->listened());
    }

    public function test_a_stale_write_does_not_bring_the_old_place_back_and_a_newer_one_does(): void
    {
        $book = $this->audiobook();
        $this->listen($book, 3 * self::HOUR, 60_000, Carbon::now()->toImmutable()->subMinutes(30));
        $this->markUnread($book);

        // The phone's queue replays a position it reached before the mark.
        $json = $this->listen($book, 3 * self::HOUR + 60_000, 60_000, Carbon::now()->toImmutable()->subMinutes(5))->json();
        $this->assertTrue($json['stale']);
        $this->assertSame([0, false], [$json['progress']['position_ms'], $json['progress']['finished']]);
        $this->assertSame([], $this->continueIds());
        $this->assertSame([], $this->stats()['listening_now']);

        // Same after Mark as finished: a stale finished: false cannot reopen it.
        $this->travel(1)->minutes();
        $this->markFinished($book, 0);
        $json = $this->putProgress($book, ['position_ms' => 7 * self::HOUR, 'speed' => 1, 'finished' => false, 'played_ms' => 0, 'recorded_at' => Carbon::now()->toImmutable()->subSeconds(30)->toIso8601String()])->json();
        $this->assertTrue($json['stale']);
        $this->assertSame([0, true], [$json['progress']['position_ms'], $json['progress']['finished']]);

        // The reader starts listening again later: that write wins, and it is in progress again.
        $this->travel(10)->minutes();
        $json = $this->putProgress($book, ['position_ms' => 90_000, 'speed' => 1, 'finished' => false, 'played_ms' => 90_000])->json();
        $this->assertFalse($json['stale']);
        $this->assertSame([90_000, false], [$json['progress']['position_ms'], $json['progress']['finished']]);
        $this->assertSame([$book->id], $this->continueIds());
        $this->assertSame([$book->id], array_column($this->stats()['listening_now'], 'audiobook_id'));
    }

    public function test_a_newer_write_after_mark_as_unread_brings_it_back_into_progress(): void
    {
        $book = $this->audiobook();
        $this->openedToTest($book);
        $this->markUnread($book);
        $this->assertSame([], $this->stats()['listening_now']);

        $this->travel(3)->minutes();
        $this->listen($book, 120_000, 120_000);
        $this->assertSame([$book->id], $this->continueIds());
        // The cached stats follow (not started -> started).
        $this->assertSame([$book->id], array_column($this->stats()['listening_now'], 'audiobook_id'));
    }

    public function test_unread_after_finished_clears_it_and_finished_after_unread_works(): void
    {
        $book = $this->audiobook();
        $this->listen($book, 6 * self::HOUR, 60_000, Carbon::now()->toImmutable()->subMinutes(5));

        $this->markFinished($book, 6 * self::HOUR);
        $this->assertSame(1, $this->stats()['headline']['audiobooks_finished']);

        $this->travel(1)->minutes();
        $json = $this->markUnread($book)->json();
        $this->assertSame([0, false], [$json['progress']['position_ms'], $json['progress']['finished']]);
        $this->assertNull(DB::table('audiobook_progress')->value('finished_at'));
        $this->assertSame(0, $this->stats()['headline']['audiobooks_finished']);
        $this->assertSame([], $this->continueIds());

        $this->travel(1)->minutes();
        $json = $this->markFinished($book, 0)->json();
        $this->assertSame([0, true], [$json['progress']['position_ms'], $json['progress']['finished']]);
        $this->assertSame(1, $this->stats()['headline']['audiobooks_finished']);
        $this->assertSame([], $this->continueIds());
    }

    public function test_marks_in_the_same_second_as_the_last_write_still_apply(): void
    {
        // The web player pauses (a save) and marks within the same second.
        $book = $this->audiobook();
        $this->listen($book, 600_000, 60_000);
        $this->assertFalse($this->markUnread($book)->json('stale'));
        $this->assertSame(0, DB::table('audiobook_progress')->value('position_ms'));
        $this->assertFalse($this->markFinished($book, 0)->json('stale'));
        $this->assertNotNull(DB::table('audiobook_progress')->value('finished_at'));
    }

    public function test_an_ordinary_position_write_keeps_the_cached_stats(): void
    {
        $book = $this->audiobook();
        $this->listen($book, 60_000, 60_000, Carbon::now()->toImmutable()->subMinutes(10));
        $this->assertSame(60_000, $this->stats()['listening_now'][0]['position_ms']);

        // Still started: the cached answer stands (Listening now may be up to CACHE_SECONDS behind).
        $this->travel(1)->minutes();
        $this->listen($book, 120_000, 60_000);
        $this->assertSame(60_000, $this->stats()['listening_now'][0]['position_ms']);
    }

    public function test_marks_are_each_readers_own(): void
    {
        $book = $this->audiobook();
        $this->openedToTest($book);
        $other = $this->makeReader('lee', 'Lee');
        $otherToken = $this->tokenFor($other);
        $this->asToken($otherToken)->putJson("/api/v1/audiobooks/{$book->id}/progress", ['position_ms' => 90_000, 'speed' => 1, 'played_ms' => 90_000])->assertOk();

        $this->markUnread($book);
        $this->assertSame([], $this->continueIds());
        $this->assertSame([$book->id], array_column($this->asToken($otherToken)->getJson('/api/v1/audiobooks/continue')->json('audiobooks'), 'id'));
    }
}
