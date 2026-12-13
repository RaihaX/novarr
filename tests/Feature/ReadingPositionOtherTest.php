<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\ReadingPosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * reading_positions.prev_*: the position another device left. A device
 * that has made itself the latest (the web reader records an open, the apps
 * a page turn) asks GET /api/v1/novels/{id}/position and gets `other`: where
 * the other device was, and whether that is further on (`ahead`), so "Jump
 * to latest" can still take it there.
 */
class ReadingPositionOtherTest extends TestCase
{
    use RefreshDatabase;

    private const KINDLE = ['X-Novarr-Device' => 'kindle_0001', 'X-Novarr-Device-Name' => 'Kindle'];
    private const PHONE = ['X-Novarr-Device' => 'iphone_0001', 'X-Novarr-Device-Name' => 'iPhone'];

    private Novel $novel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->novel = Novel::create(['name' => 'Other', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 3]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chapter(int $n): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $this->novel->id, 'chapter' => $n, 'book' => 0,
            'label' => "Chapter {$n}", 'url' => "https://example.test/novel/chapter-{$n}",
        ]);
        $chapter->forceFill(['status' => 1, 'description' => '<p>Text.</p>'])->save();

        return $chapter->fresh();
    }

    /** A position write from $device, a minute after the last one. */
    private function write(NovelChapter $chapter, int $progress, array $device, array $extra = []): void
    {
        Carbon::setTestNow(now()->addMinute());
        $this->postJson(route('api.v1.chapters.progress', $chapter->id), ['progress' => $progress] + $extra, $device)->assertOk();
    }

    private function ask(array $device = [])
    {
        return $this->getJson(route('api.v1.novels.position', $this->novel->id), $device)->assertOk();
    }

    private function row(): ReadingPosition
    {
        return ReadingPosition::where('novel_id', $this->novel->id)->firstOrFail();
    }

    public function test_the_device_that_is_latest_gets_the_other_devices_place(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);          // 10:01
        $this->write($one, 10, self::PHONE);           // 10:02
        Carbon::setTestNow('2026-12-05 10:05:00');

        $this->ask(self::PHONE)->assertExactJson([
            'position' => [
                'chapter_id' => $one->id, 'chapter_label' => 'Chapter 1', 'chapter_number' => '1',
                'progress' => 10, 'downloaded' => true, 'device_id' => 'iphone_0001', 'device_name' => 'iPhone',
                'at' => '2026-12-05T10:02:00+00:00', 'age_seconds' => 180,
            ],
            'other' => [
                'chapter_id' => $two->id, 'chapter_label' => 'Chapter 2', 'chapter_number' => '2',
                'progress' => 40, 'downloaded' => true, 'device_id' => 'kindle_0001', 'device_name' => 'Kindle',
                'at' => '2026-12-05T10:01:00+00:00', 'age_seconds' => 240,
                'ahead' => true,
            ],
            // The furthest place another device reached (ReadingDeviceFurthestTest).
            'furthest' => [
                'chapter_id' => $two->id, 'chapter_label' => 'Chapter 2', 'chapter_number' => '2',
                'progress' => 40, 'downloaded' => true, 'device_id' => 'kindle_0001', 'device_name' => 'Kindle',
                'at' => '2026-12-05T10:01:00+00:00', 'age_seconds' => 240,
                'ahead' => true,
            ],
        ]);

        // The Kindle is not the latest: no `other` for it.
        $this->ask(self::KINDLE)
            ->assertJsonPath('position.device_id', 'iphone_0001')
            ->assertJsonPath('other', null);
        // Nor for a request without a device id.
        $this->ask()->assertJsonPath('position.device_id', 'iphone_0001')->assertJsonPath('other', null);
    }

    public function test_ahead_follows_reading_order_and_progress(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);

        // The other device is in an earlier chapter.
        $this->write($one, 90, self::KINDLE);
        $this->write($two, 5, self::PHONE);
        $this->ask(self::PHONE)->assertJsonPath('other.chapter_id', $one->id)->assertJsonPath('other.ahead', false);

        // Same chapter, further in.
        $this->write($two, 60, self::KINDLE);
        $this->write($two, 30, self::PHONE);
        $this->ask(self::PHONE)->assertJsonPath('other.progress', 60)->assertJsonPath('other.ahead', true);

        // Same chapter, not as far.
        $this->write($two, 20, self::KINDLE);
        $this->write($two, 30, self::PHONE);
        $this->ask(self::PHONE)->assertJsonPath('other.progress', 20)->assertJsonPath('other.ahead', false);
    }

    public function test_prev_is_always_from_another_device(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);
        $this->write($one, 10, self::PHONE);

        // The same device again: prev stays the Kindle's.
        $this->write($one, 20, self::PHONE);
        $row = $this->row();
        $this->assertSame([$two->id, 40, 'kindle_0001', 'Kindle', '2026-12-05 10:01:00'],
            [$row->prev_novel_chapter_id, $row->prev_progress, $row->prev_device_id, $row->prev_device_name, $row->prev_recorded_at->format('Y-m-d H:i:s')]);
        $this->assertSame(['iphone_0001', 20], [$row->device_id, $row->progress]);

        // The Kindle again: prev is now the phone's (the old values, on every driver).
        $this->write($two, 50, self::KINDLE);
        $row = $this->row();
        $this->assertSame([$one->id, 20, 'iphone_0001', 'iPhone', '2026-12-05 10:03:00'],
            [$row->prev_novel_chapter_id, $row->prev_progress, $row->prev_device_id, $row->prev_device_name, $row->prev_recorded_at->format('Y-m-d H:i:s')]);
        $this->assertSame([$two->id, 50, 'kindle_0001'], [$row->novel_chapter_id, $row->progress, $row->device_id]);
        $this->ask(self::KINDLE)->assertJsonPath('other.device_id', 'iphone_0001')->assertJsonPath('other.ahead', false);
    }

    public function test_the_update_assigns_prev_before_the_columns_it_copies(): void
    {
        // MySQL / MariaDB evaluate SET left to right: prev_* must be assigned
        // before novel_chapter_id, progress, device_id, device_name and
        // recorded_at, or they would copy the new values. (SQLite reads the
        // old row either way, so the order itself is checked.)
        $one = $this->chapter(1);
        $this->write($one, 10, self::KINDLE);
        $updates = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'reading_positions')) {
                $updates[] = $query->sql;
            }
        });
        $this->write($one, 20, self::PHONE);

        $this->assertCount(1, $updates);
        // Identifier quotes differ by database (" on SQLite, ` on MySQL / MariaDB).
        $sql = str_replace('`', '"', $updates[0]);
        $set = substr($sql, stripos($sql, ' set ') + 5);
        $lastPrev = 0;
        foreach (['novel_chapter_id', 'progress', 'device_id', 'device_name', 'recorded_at'] as $column) {
            $prevAt = strpos($set, '"prev_' . $column . '" =');
            $this->assertNotFalse($prevAt, "prev_{$column} assigned");
            $lastPrev = max($lastPrev, $prevAt);
        }
        foreach (['novel_chapter_id', 'progress', 'device_id', 'device_name', 'recorded_at'] as $column) {
            $this->assertGreaterThan($lastPrev, strpos($set, '"' . $column . '" ='), "{$column} after every prev_*");
        }
    }

    public function test_an_older_replayed_write_changes_nothing(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);
        $this->write($one, 10, self::PHONE);
        $before = $this->row()->only(['novel_chapter_id', 'progress', 'device_id', 'recorded_at', 'prev_novel_chapter_id', 'prev_progress', 'prev_device_id', 'prev_recorded_at']);

        // A Kindle write queued 10 minutes ago, before the phone's.
        $this->write($two, 70, self::KINDLE, ['age' => 10 * 60_000]);

        $this->assertEquals($before, $this->row()->only(array_keys($before)));
    }

    public function test_a_write_without_a_device_id_counts_as_another_device_and_two_as_the_same(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);
        $this->write($one, 10, []);
        $this->assertSame('kindle_0001', $this->row()->prev_device_id);

        $this->write($one, 30, []);
        $this->assertSame('kindle_0001', $this->row()->prev_device_id, 'no id twice: the same');
        $this->assertSame($two->id, $this->row()->prev_novel_chapter_id);

        $this->write($two, 50, self::PHONE);
        $row = $this->row();
        $this->assertNull($row->prev_device_id);
        $this->assertSame([$one->id, 30], [$row->prev_novel_chapter_id, $row->prev_progress]);
    }

    public function test_a_gone_or_blacklisted_previous_chapter_gives_no_other(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);
        $this->write($one, 10, self::PHONE);
        $this->ask(self::PHONE)->assertJsonPath('other.chapter_id', $two->id);

        $two->forceFill(['blacklist' => 1])->saveQuietly();
        $this->ask(self::PHONE)->assertJsonPath('position.chapter_id', $one->id)->assertJsonPath('other', null);
        $two->forceFill(['blacklist' => 0])->saveQuietly();

        $two->delete();
        $this->ask(self::PHONE)->assertJsonPath('other', null);
        $two->restore();
        $this->ask(self::PHONE)->assertJsonPath('other.chapter_id', $two->id);

        $two->forceDelete();
        $this->ask(self::PHONE)->assertJsonPath('position.chapter_id', $one->id)->assertJsonPath('other', null);
    }

    public function test_opening_a_chapter_in_the_web_reader_keeps_the_kindles_place(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);

        Carbon::setTestNow(now()->addMinute());
        $this->withUnencryptedCookie('novarr_device', 'web_mac_01')
            ->withUnencryptedCookie('novarr_device_name', 'Web · Mac')
            ->get(route('chapters.show', $one->id))->assertOk();

        $row = $this->row();
        $this->assertSame(['web_mac_01', $one->id], [$row->device_id, $row->novel_chapter_id]);
        $this->assertSame(['kindle_0001', $two->id, 40], [$row->prev_device_id, $row->prev_novel_chapter_id, $row->prev_progress]);

        $this->flushHeaders();
        $this->ask(['X-Novarr-Device' => 'web_mac_01'])
            ->assertJsonPath('position.device_id', 'web_mac_01')
            ->assertJsonPath('other.device_id', 'kindle_0001')
            ->assertJsonPath('other.ahead', true);
    }
}
