<?php

namespace App\Jobs;

use App\Console\Commands\ChapterScraper;
use App\Services\SeriesTrash;
use App\Support\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * "Delete permanently" on the Trash page: removes one claimed series
 * (App\Services\SeriesTrash::purge()) in the background, since a series can
 * have tens of thousands of chapters. A failure lands on Health and the
 * Trash page offers to start it again.
 */
class PurgeDeletedSeries implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(public int $novelId)
    {
        $this->onQueue(LongQueue::name());
    }

    public function handle(SeriesTrash $trash): void
    {
        $trash->purge($this->novelId);
    }

    public function failed(?\Throwable $e): void
    {
        // Killed at the timeout, the job never gave its lock back; a lock it
        // could not get is somebody else's.
        if (!$e instanceof LockTimeoutException) {
            ChapterScraper::novelLock($this->novelId)->forceRelease();
        }
        app(SeriesTrash::class)->purgeFailed($this->novelId);
    }
}
