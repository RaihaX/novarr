<?php

namespace Tests\Feature;

use App\Novel;
use App\NovelChapter;
use App\ReadingDevicePosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/v1/novels/{id}/position → `furthest`: the furthest place another
 * device reached (reading_device_positions, ReadingPositions::furthest()),
 * whoever wrote last. The case that broke "Jump to latest": the iPhone read
 * on to chapter 5, then the Boox opened chapter 2 and became the latest.
 */
class ReadingDeviceFurthestTest extends TestCase
{
    use RefreshDatabase;

    private const BOOX = ['X-Novarr-Device' => 'a_boox_0001', 'X-Novarr-Device-Name' => 'Go Color 7'];
    private const PHONE = ['X-Novarr-Device' => 'i_phone_0001', 'X-Novarr-Device-Name' => 'iPhone'];
    private const KINDLE = ['X-Novarr-Device' => 'k_kindle_001', 'X-Novarr-Device-Name' => 'Kindle'];

    private Novel $novel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->novel = Novel::create(['name' => 'Far', 'status' => 0, 'group_id' => 1, 'no_of_chapters' => 6]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function chapter(int $n, int $book = 0, ?float $sortKey = null): NovelChapter
    {
        $chapter = NovelChapter::create([
            'novel_id' => $this->novel->id, 'chapter' => $n, 'book' => $book,
            'label' => "Chapter {$n}", 'url' => "https://example.test/far/{$book}/chapter-{$n}",
        ]);
        $chapter->forceFill(['status' => 1, 'description' => '<p>Text.</p>', 'sort_key' => $sortKey])->save();

        return $chapter->fresh();
    }

    private function write(NovelChapter $chapter, int $progress, array $device): void
    {
        Carbon::setTestNow(now()->addMinute());
        $this->postJson(route('api.v1.chapters.progress', $chapter->id), ['progress' => $progress], $device)->assertOk();
    }

    private function ask(array $device, array $query = [])
    {
        return $this->getJson(route('api.v1.novels.position', ['id' => $this->novel->id] + $query), $device)->assertOk();
    }

    public function test_the_boox_opening_an_old_chapter_still_finds_the_phone_further_on(): void
    {
        $two = $this->chapter(2);
        $five = $this->chapter(5);
        $this->write($five, 69, self::PHONE);
        $this->write($two, 28, self::BOOX); // the Boox is now the latest

        // The Boox, on chapter 2: the phone's chapter 5 is further on.
        $this->ask(self::BOOX, ['chapter' => $two->id, 'progress' => 28])
            ->assertJsonPath('position.device_id', 'a_boox_0001')
            ->assertJsonPath('furthest.chapter_id', $five->id)
            ->assertJsonPath('furthest.progress', 69)
            ->assertJsonPath('furthest.device_name', 'iPhone')
            ->assertJsonPath('furthest.ahead', true);

        // The phone, on chapter 5: the Boox's place is behind it, never "ahead".
        $this->ask(self::PHONE, ['chapter' => $five->id, 'progress' => 69])
            ->assertJsonPath('furthest.chapter_id', $two->id)
            ->assertJsonPath('furthest.ahead', false);
        // Without a place, against its own stored one.
        $this->ask(self::PHONE)->assertJsonPath('furthest.ahead', false);
    }

    public function test_the_furthest_of_several_devices_wins_not_the_newest(): void
    {
        $one = $this->chapter(1);
        $three = $this->chapter(3);
        $four = $this->chapter(4);
        $this->write($four, 10, self::KINDLE);
        $this->write($three, 90, self::PHONE);
        $this->write($one, 0, self::BOOX);

        $this->ask(self::BOOX, ['chapter' => $one->id])
            ->assertJsonPath('furthest.chapter_id', $four->id)
            ->assertJsonPath('furthest.device_name', 'Kindle')
            ->assertJsonPath('furthest.ahead', true);
    }

    public function test_reading_order_uses_books_and_sort_keys_and_progress(): void
    {
        $late = $this->chapter(9, 0, 9.0);
        $nextBook = $this->chapter(1, 1, 1.0);
        $this->write($late, 50, self::KINDLE);
        $this->write($nextBook, 5, self::PHONE);
        // A later book beats a higher chapter number in an earlier one.
        $this->ask(self::BOOX)->assertJsonPath('furthest.chapter_id', $nextBook->id)->assertJsonPath('furthest.ahead', true);

        // Same chapter: the higher progress.
        $this->write($nextBook, 70, self::KINDLE);
        $this->ask(self::BOOX)->assertJsonPath('furthest.device_name', 'Kindle')->assertJsonPath('furthest.progress', 70);
        $this->ask(self::BOOX, ['chapter' => $nextBook->id, 'progress' => 80])->assertJsonPath('furthest.ahead', false);
        $this->ask(self::BOOX, ['chapter' => $nextBook->id, 'progress' => 60])->assertJsonPath('furthest.ahead', true);
    }

    public function test_only_this_device_or_nobody_means_no_furthest(): void
    {
        $one = $this->chapter(1);
        $this->ask(self::BOOX)->assertJsonPath('furthest', null);
        $this->write($one, 40, self::BOOX);
        $this->ask(self::BOOX)->assertJsonPath('furthest', null);
        // Another device asking sees the Boox's place.
        $this->ask(self::PHONE)->assertJsonPath('furthest.device_id', 'a_boox_0001')->assertJsonPath('furthest.ahead', true);
    }

    public function test_a_device_moving_back_moves_its_own_row_and_older_replays_do_not(): void
    {
        $two = $this->chapter(2);
        $five = $this->chapter(5);
        $this->write($five, 50, self::PHONE);
        $this->write($two, 10, self::PHONE); // re-reading: the phone's own place is now chapter 2
        $row = ReadingDevicePosition::where('device_id', 'i_phone_0001')->sole();
        $this->assertSame([$two->id, 10], [$row->novel_chapter_id, $row->progress]);

        // An offline replay from before is not applied to the device row.
        $this->postJson(route('api.v1.chapters.progress', $five->id), ['progress' => 99, 'age' => 5 * 60 * 1000], self::PHONE)->assertOk();
        $this->assertSame($two->id, ReadingDevicePosition::where('device_id', 'i_phone_0001')->sole()->novel_chapter_id);
    }

    public function test_bad_query_values_are_ignored(): void
    {
        $five = $this->chapter(5);
        $this->write($five, 50, self::PHONE);
        $this->ask(self::BOOX, ['chapter' => 'abc', 'progress' => 900])->assertJsonPath('furthest.ahead', true);
    }

    public function test_the_web_reader_page_carries_the_furthest_place(): void
    {
        $two = $this->chapter(2);
        $five = $this->chapter(5);
        $this->write($five, 69, self::PHONE);
        Carbon::setTestNow(now()->addMinute());
        $this->withUnencryptedCookie('novarr_device', 'w_browser_001')
            ->get(route('chapters.show', $two->id))
            ->assertOk()
            ->assertSee('"furthest_position":{"chapter_id":' . $five->id, false);
    }

    public function test_the_migration_backfills_from_reading_positions(): void
    {
        $one = $this->chapter(1);
        $two = $this->chapter(2);
        $this->write($two, 40, self::KINDLE);
        $this->write($one, 10, self::PHONE);
        DB::table('reading_device_positions')->delete();

        $migration = require base_path('database/migrations/2026_12_18_000001_create_reading_device_positions_table.php');
        $migration->up();
        $migration->up(); // re-runnable

        $rows = ReadingDevicePosition::orderBy('device_id')->get(['device_id', 'novel_chapter_id', 'progress'])->toArray();
        $this->assertSame([
            ['device_id' => 'i_phone_0001', 'novel_chapter_id' => $one->id, 'progress' => 10],
            ['device_id' => 'k_kindle_001', 'novel_chapter_id' => $two->id, 'progress' => 40],
        ], $rows);
    }
}
