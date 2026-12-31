<?php

namespace App\Jobs;

use App\Support\LongQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;

/**
 * "Scan now" on the Manage comics page (and a grab imported by hand, an
 * upload just in: only its entry):
 * `comics:scan` on the long jobs' queue (App\Support\LongQueue: `commands`
 * unless set). The scan takes its own lock, so it never runs twice at once
 * with the scheduled one.
 */
class ScanComics implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    /** $path: only this inbox entry (an upload just completed), else every settled one. */
    public function __construct(public ?string $path = null)
    {
        $this->onQueue(LongQueue::name());
    }

    public function handle(): void
    {
        Artisan::call('comics:scan', $this->path !== null && $this->path !== '' ? ['--path' => basename($this->path)] : []);
    }
}
