<?php

namespace Tests\Unit;

use App\Audiobooks\AudiobookInbox;
use App\Downloads\AudiobookGrabs;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What Manage audiobooks says happens next to a waiting inbox entry
 * (AudiobookInbox::nextStep(), pure) and when the next scheduled scan is
 * (secondsToNextScan(): the clock's 10-minute boundaries, the scheduler's
 * timezone).
 */
class AudiobookInboxNextStepTest extends TestCase
{
    /** [state, stable seconds, settle seconds, seconds to the next scan (null: unknown), expected] */
    public static function steps(): array
    {
        return [
            'copying' => [AudiobookInbox::COPYING, 0, 120, 360, 'Still being copied'],
            'copying, scan unknown' => [AudiobookInbox::COPYING, 0, 120, null, 'Still being copied'],
            'settling: the owner\'s case' => [AudiobookInbox::SETTLING, 60, 120, 360, 'Unchanged for 1 min; goes in once it has been still for 2 min (next scan in about 6 min)'],
            'settling, a part minute rounds down, the scan up' => [AudiobookInbox::SETTLING, 119, 120, 301, 'Unchanged for 1 min; goes in once it has been still for 2 min (next scan in about 6 min)'],
            'settling, just seen' => [AudiobookInbox::SETTLING, 5, 120, 360, 'Unchanged for under a minute; goes in once it has been still for 2 min (next scan in about 6 min)'],
            'settling, scan soon' => [AudiobookInbox::SETTLING, 60, 120, 59, 'Unchanged for 1 min; goes in once it has been still for 2 min (next scan in under a minute)'],
            'settling, scan unknown' => [AudiobookInbox::SETTLING, 60, 120, null, 'Unchanged for 1 min; goes in once it has been still for 2 min'],
            'settling, a long settle' => [AudiobookInbox::SETTLING, 3900, 7200, 600, 'Unchanged for 1 h 5 min; goes in once it has been still for 2 h (next scan in about 10 min)'],
            'settling, under a minute to settle' => [AudiobookInbox::SETTLING, 10, 30, 120, 'Unchanged for under a minute; goes in once it has been still for 30 s (next scan in about 2 min)'],
            'ready' => [AudiobookInbox::READY, 300, 120, 360, 'Goes in at the next scan, in about 6 min'],
            'ready, scan soon' => [AudiobookInbox::READY, 300, 120, 30, 'Goes in at the next scan, in under a minute'],
            'ready, scan unknown' => [AudiobookInbox::READY, 300, 120, null, 'Goes in at the next scan'],
            'downloading: its own note' => [AudiobookGrabs::DOWNLOADING, 0, 120, 360, null],
            'seeding: its own note' => [AudiobookGrabs::SEEDING, 0, 120, 360, null],
        ];
    }

    #[DataProvider('steps')]
    public function test_the_next_step_in_words(string $state, int $stable, int $settle, ?int $nextScan, ?string $expected): void
    {
        $this->assertSame($expected, AudiobookInbox::nextStep($state, $stable, $settle, $nextScan));
    }

    public function test_the_next_scan_is_the_next_ten_minute_boundary_of_the_clock(): void
    {
        config(['app.timezone' => 'Australia/Perth', 'app.schedule_timezone' => null]);
        $at = fn(string $time) => AudiobookInbox::secondsToNextScan(CarbonImmutable::parse($time, 'Australia/Perth'));

        $this->assertSame(10, AudiobookInbox::SCAN_EVERY_MINUTES);
        $this->assertSame(360, $at('2026-12-02 10:14:00'));
        $this->assertSame(1, $at('2026-12-02 10:19:59'));
        $this->assertSame(600, $at('2026-12-02 10:20:00'), 'on a boundary that scan is running: the next');
        $this->assertSame(570, $at('2026-12-02 23:50:30'));
        // A moment given in another timezone is read on the scheduler's clock.
        $this->assertSame(360, AudiobookInbox::secondsToNextScan(CarbonImmutable::parse('2026-12-02 02:14:00', 'UTC')));
    }

    public function test_a_half_hour_timezone_counts_its_own_boundaries(): void
    {
        // Kathmandu is UTC+5:45: its :00, :10 … are :15, :25 … in UTC.
        config(['app.timezone' => 'UTC', 'app.schedule_timezone' => 'Asia/Kathmandu']);
        $this->assertSame(60, AudiobookInbox::secondsToNextScan(CarbonImmutable::parse('2026-12-02 10:14:00', 'UTC')));
    }
}
