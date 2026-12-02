<?php

namespace App\Jobs;

use App\Comics\ComicLibrary;
use App\Comics\ComicMetadata;
use App\Comics\ComicVine;
use App\Http\Helpers\CacheHelper;
use App\Novel;
use App\NovelChapter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Identify a comic series that was just added (a reader source's series, an
 * approved request's) against Comic Vine (App\Comics\ComicIdentity through
 * ComicMetadata::fill(): the run, and the details it fills). Queued a few
 * minutes after the add (Novel::booted()), after the commit, so the add
 * never waits for Comic Vine and never fails because of it.
 *
 * A series whose issue list has not arrived yet (its source's table of
 * contents is fetched after the add) is tried again a little later, a few
 * times: the issue count is the best evidence there is. Comic Vine off,
 * down or over its hourly limit: nothing is recorded, and `comics:identify`
 * (daily) tries the series again. A series the importer made is identified
 * by the import itself.
 */
class IdentifyComic implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Minutes after the add before it is identified (its issue list arrives meanwhile). */
    public const DELAY_MINUTES = 5;

    /** Tries waiting for the issue list before identifying without it. */
    public const WAITS = 3;

    public int $tries = self::WAITS + 1;

    public int $timeout = 120;

    public function __construct(public int $novelId)
    {
    }

    /** Queue it for a series just added (or just made a comic). Never throws. */
    public static function queueFor(Novel $novel): void
    {
        if (!ComicVine::enabled() || !$novel->isComic() || $novel->comicvine_checked_at !== null || ComicLibrary::isComicUrl($novel->translator_url)) {
            return;
        }
        try {
            static::dispatch((int) $novel->id)->delay(now()->addMinutes(self::DELAY_MINUTES))->afterCommit();
        } catch (\Throwable $e) {
            Log::info("Comics: identifying series {$novel->id} not queued (comics:identify will): " . $e->getMessage());
        }
    }

    public function handle(ComicMetadata $metadata): void
    {
        $novel = Novel::find($this->novelId);
        if ($novel === null || !$novel->isComic() || $novel->comicvine_checked_at !== null || !ComicVine::enabled()) {
            return;
        }
        $young = $novel->created_at !== null && $novel->created_at->gt(now()->subHours(2));
        if ($young && $this->attempts() <= self::WAITS && !NovelChapter::where('novel_id', $novel->id)->exists()) {
            $this->release(15 * 60);

            return;
        }
        try {
            $metadata->fill($novel, null, ComicMetadata::firstPage($novel));
            CacheHelper::clearNovelCache((int) $novel->id);
        } catch (\Throwable $e) {
            Log::warning("Comics: identifying series {$novel->id} failed (comics:identify tries again): " . $e->getMessage());
        }
    }
}
