<?php

namespace App\Console\Commands;

use App\Services\Requests\ReleaseDates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily (routes/console.php): the release day of pending requests for a
 * book, an audiobook or a comic ("Coming soon", NovelRequest::isUnreleased()),
 * looked up by App\Services\Requests\ReleaseDates (the book catalogues,
 * App\Books\BookLookup::candidates(), title + author; a comic's Comic Vine
 * series first). Chosen, at most ReleaseDates::MAX_LOOKUPS a run, oldest
 * release_checked_at first (never checked first):
 *
 *   - a request with no release_date that was never checked;
 *   - a request whose release_date is still ahead and was last checked
 *     more than ReleaseDates::RECHECK_DAYS ago (release days slip).
 *
 * A request whose date the owner set by hand (release_date_by_owner) is
 * never chosen, nor a novel or manga (no catalogue gives their dates).
 *
 * A catalogue entry counts when its title is the request's (the same
 * normalised title, Discover::normalizeName(), whole or before a ": "
 * subtitle) and its authors do not contradict the request's
 * (App\Books\AuthorNames::compatible()); of those, the earliest full date
 * is the release day (a later edition's date never makes a released book
 * a pre-order). Only a full date is stored, and a date is never replaced
 * by nothing; release_checked_at is set either way. When the day changes,
 * the request's wanted row moves with it: held until a day still ahead,
 * or searched soon when the day it was held for is now past.
 *
 * A failed lookup is logged and the request marked checked; the run goes
 * on. Uploaded books (a file already) are never looked up.
 *
 *   --id=*     these requests only (pending, book, audiobook or comic, not
 *              dated by the owner), checked or not
 *   --dry-run  say what would change, change nothing
 */
class RequestReleaseDates extends Command
{
    /** Lookups a run (each asks every switched-on catalogue). */
    public const MAX_LOOKUPS = ReleaseDates::MAX_LOOKUPS;

    /** A pre-order's date is checked again after this many days. */
    public const RECHECK_DAYS = ReleaseDates::RECHECK_DAYS;

    protected $signature = 'requests:release-dates {--id=* : Only these requests} {--dry-run : Report, change nothing}';

    protected $description = 'Look up the release day of pending book, audiobook and comic requests (nothing is searched for before it).';

    public function handle(ReleaseDates $dates): int
    {
        $dry = (bool) $this->option('dry-run');
        $changed = 0;
        $checked = 0;
        foreach ($dates->due((array) $this->option('id')) as $request) {
            $checked++;
            try {
                $date = $dates->lookUp($request);
            } catch (\Throwable $e) {
                Log::warning("Request {$request->id}: its release date could not be looked up: " . $e->getMessage());
                $this->warn("#{$request->id} {$request->title}: lookup failed ({$e->getMessage()})");
                if (!$dry) {
                    $request->forceFill(['release_checked_at' => now()])->saveQuietly();
                }
                continue;
            }

            $old = $request->release_date?->toDateString();
            $new = $date ?? $old; // never a date replaced by nothing
            $line = "#{$request->id} {$request->title}: " . ($new === null ? 'no release date found' : 'out ' . $new) . ($new !== $old ? ' (was ' . ($old ?? 'unknown') . ')' : '');
            $this->line(($dry ? '[dry run] ' : '') . $line);
            if ($dry) {
                continue;
            }

            $dates->apply($request, $date);
            if ($new !== $old) {
                $changed++;
            }
        }

        $this->info(($dry ? '[dry run] ' : '') . "Checked {$checked}; {$changed} release date(s) changed.");

        return self::SUCCESS;
    }
}
