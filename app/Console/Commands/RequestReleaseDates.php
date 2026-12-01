<?php

namespace App\Console\Commands;

use App\Books\AuthorNames;
use App\Books\BookLookup;
use App\DownloadWanted;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Daily (routes/console.php): the release day of pending requests for a
 * book or an audiobook (pre-orders, NovelRequest::isUnreleased()), looked
 * up on the book catalogues (App\Books\BookLookup::candidates(), title +
 * author). Chosen, at most MAX_LOOKUPS a run, oldest release_checked_at
 * first (never checked first):
 *
 *   - a request with no release_date that was never checked;
 *   - a request whose release_date is still ahead and was last checked
 *     more than RECHECK_DAYS ago (pre-orders slip).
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
 *   --id=*     these requests only (pending, book or audiobook), checked
 *              or not
 *   --dry-run  say what would change, change nothing
 */
class RequestReleaseDates extends Command
{
    /** Lookups a run (each asks every switched-on catalogue). */
    public const MAX_LOOKUPS = 20;

    /** A pre-order's date is checked again after this many days. */
    public const RECHECK_DAYS = 7;

    protected $signature = 'requests:release-dates {--id=* : Only these requests} {--dry-run : Report, change nothing}';

    protected $description = 'Look up the release day of pending book and audiobook requests (pre-orders are not searched before it).';

    public function handle(BookLookup $lookup): int
    {
        $dry = (bool) $this->option('dry-run');
        $changed = 0;
        $checked = 0;
        foreach ($this->due() as $request) {
            $checked++;
            try {
                $date = $this->releaseDate($lookup, $request);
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

            $wasHeld = $request->isUnreleased();
            $request->forceFill(['release_date' => $new, 'release_checked_at' => now()])->saveQuietly();
            if ($new !== $old) {
                $changed++;
                $this->moveWanted($request->fresh() ?? $request, $wasHeld);
            }
        }

        $this->info(($dry ? '[dry run] ' : '') . "Checked {$checked}; {$changed} release date(s) changed.");

        return self::SUCCESS;
    }

    /** The requests to look up this run. */
    private function due(): \Illuminate\Support\Collection
    {
        $query = NovelRequest::where('status', NovelRequest::STATUS_PENDING)
            // A book asked for by title (no file yet), or an audiobook.
            ->where(fn($q) => $q->where('medium', NovelRequest::MEDIUM_AUDIOBOOK)
                ->orWhere(fn($b) => $b->where('medium', Novel::MEDIUM_BOOK)->whereNull('upload_path')));

        $ids = array_values(array_filter(array_map('intval', (array) $this->option('id'))));
        if ($ids !== []) {
            return $query->whereIn('id', $ids)->orderBy('id')->get();
        }

        return $query
            ->where(fn($q) => $q->where(fn($never) => $never->whereNull('release_date')->whereNull('release_checked_at'))
                ->orWhere(fn($ahead) => $ahead->whereDate('release_date', '>', now()->toDateString())
                    ->where(fn($c) => $c->whereNull('release_checked_at')->orWhere('release_checked_at', '<', now()->subDays(self::RECHECK_DAYS)))))
            ->orderByRaw('release_checked_at IS NOT NULL')
            ->orderBy('release_checked_at')
            ->orderBy('id')
            ->limit(self::MAX_LOOKUPS)
            ->get();
    }

    /** The earliest full release date of the catalogue entries that are this request's book; null when none gives one. */
    private function releaseDate(BookLookup $lookup, NovelRequest $request): ?string
    {
        $wanted = Discover::normalizeName((string) $request->title);
        $dates = [];
        foreach ($lookup->candidates(['title' => (string) $request->title, 'author' => (string) $request->author], 10) as $candidate) {
            $title = (string) ($candidate['title'] ?? '');
            $titles = [Discover::normalizeName($title), Discover::normalizeName((string) preg_replace('/\s*:\s.*$/u', '', $title))];
            if (!in_array($wanted, $titles, true)) {
                continue;
            }
            if (!AuthorNames::compatible($request->author, implode(', ', (array) ($candidate['authors'] ?? [])))) {
                continue;
            }
            $date = BookLookup::fullDate(isset($candidate['release_date']) ? (string) $candidate['release_date'] : null);
            if ($date !== null) {
                $dates[] = $date;
            }
        }
        sort($dates);

        return $dates[0] ?? null;
    }

    /**
     * The request's wanted row after its day changed: held until a day
     * still ahead; searched soon when it was held and its day is now past.
     */
    private function moveWanted(NovelRequest $request, bool $wasHeld): void
    {
        foreach (DownloadWanted::where('novel_request_id', $request->id)->get() as $row) {
            if ($request->isUnreleased()) {
                $row->forceFill(['next_search_at' => $request->releaseStartsAt()])->save();
            } elseif ($wasHeld) {
                $row->forceFill(['next_search_at' => now()])->save();
            }
        }
    }
}
