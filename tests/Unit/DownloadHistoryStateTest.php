<?php

namespace Tests\Unit;

use App\Downloads\DownloadHistory;
use PHPUnit\Framework\TestCase;

/**
 * Downloads → History: a release's state from the id of its latest event of
 * each sort (App\Downloads\DownloadHistory::state(); imported, failed,
 * blocklisted, under way; 0 = none).
 */
class DownloadHistoryStateTest extends TestCase
{
    public function test_the_latest_deciding_event_wins(): void
    {
        $this->assertSame(DownloadHistory::IN_PROGRESS, DownloadHistory::state(0, 0, 0, 1), 'grabbed only');
        $this->assertSame(DownloadHistory::IMPORTED, DownloadHistory::state(3, 0, 0, 2), 'grabbed, finished, imported');
        $this->assertSame(DownloadHistory::FAILED, DownloadHistory::state(0, 3, 0, 1), 'failed, Novarr\'s own problem (not blocklisted)');
        $this->assertSame(DownloadHistory::IMPORTED, DownloadHistory::state(9, 4, 3, 8), 'imported by hand after a failure');
        $this->assertSame(DownloadHistory::IN_PROGRESS, DownloadHistory::state(0, 4, 3, 7), 'finished again after a failure');
    }

    public function test_a_failure_whose_release_was_blocklisted_is_blocklisted(): void
    {
        // The blocklisting is logged just before its failure.
        $this->assertSame(DownloadHistory::BLOCKLISTED, DownloadHistory::state(0, 3, 2, 1));
        // An older blocklisting does not make a later failure blocklisted.
        $this->assertSame(DownloadHistory::FAILED, DownloadHistory::state(0, 9, 2, 5));
    }

    public function test_no_grab_event_is_other(): void
    {
        $this->assertSame(DownloadHistory::OTHER, DownloadHistory::state(0, 0, 0, 0));
    }
}
