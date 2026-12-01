<?php

namespace App\Services\Requests;

use App\Books\AuthorNames;
use App\Books\BookLookup;
use App\Comics\ComicVine;
use App\DownloadWanted;
use App\Downloads\WantedList;
use App\Novel;
use App\NovelRequest;
use App\Services\Discover;
use App\Sources\ComicCatalogueSource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The release day of a request ("Coming soon": NovelRequest::isUnreleased()),
 * in one place for `requests:release-dates` (daily), the lookup before a
 * request's first search (automatic or the owner's: App\Downloads\
 * WantedSearcher, the interactive search of DownloadController) and the
 * owner's hand-set date (PUT /api/v1/requests/{id}/release-date).
 *
 * Looked up (lookUp()) for a pending request the owner has not dated by
 * hand (release_date_by_owner), of these media only:
 *
 *   book       asked for by title (an uploaded book, with its file, never);
 *   audiobook  any;
 *   comic      the request's Comic Vine series first (its catalogue
 *              candidate's volume id, when Comic Vine has a key): the
 *              earliest full store_date of its first issues (the on-sale
 *              day; never cover_date, which runs about two months late);
 *              without one, or when Comic Vine gives nothing, the book
 *              catalogues as for a book (graphic novels are there).
 *
 * Novels and manga have no catalogue with dates: they get one only from
 * the owner.
 *
 * The book catalogues (BookLookup::candidates(), title + author): an entry
 * counts when its title is the request's (the same normalised title,
 * Discover::normalizeName(), whole or before a ": " subtitle) and its
 * authors do not contradict the request's (AuthorNames::compatible()); of
 * those, the earliest full date is the release day (a later edition's date
 * never makes a released book unreleased).
 *
 * apply(): only a full date is stored, a date is never replaced by
 * nothing, release_checked_at is set either way. When the day changes, the
 * request's wanted row moves with it (moveWanted()): held until a day still
 * ahead, or searched soon when the day it was held for is now past.
 */
class ReleaseDates
{
    /** Lookups a run of `requests:release-dates` (each asks every switched-on catalogue). */
    public const MAX_LOOKUPS = 20;

    /** A date still ahead is checked again after this many days (release days slip). */
    public const RECHECK_DAYS = 7;

    /** The media looked up on a catalogue (a book only when asked for by title: lookedUp()). */
    public const LOOKED_UP_MEDIA = [Novel::MEDIUM_BOOK, NovelRequest::MEDIUM_AUDIOBOOK, Novel::MEDIUM_COMIC];

    /** Is this request's release day looked up on a catalogue (its medium, pending, not dated by the owner)? */
    public static function lookedUp(NovelRequest $request): bool
    {
        if (!$request->isPending() || $request->release_date_by_owner) {
            return false;
        }

        return match ($request->medium) {
            NovelRequest::MEDIUM_AUDIOBOOK, Novel::MEDIUM_COMIC => true,
            Novel::MEDIUM_BOOK => $request->upload_path === null,
            default => false,
        };
    }

    /**
     * Should it be looked up before its first search (automatic, or the
     * owner's "Search now" / interactive search)? Looked up
     * at all, no date yet and never checked (config
     * novarr.requests.release_lookup_before_search, on by default).
     */
    public static function needsFirstLookup(NovelRequest $request): bool
    {
        return (bool) config('novarr.requests.release_lookup_before_search', true)
            && self::lookedUp($request)
            && $request->release_date === null
            && $request->release_checked_at === null;
    }

    /**
     * The requests `requests:release-dates` looks up this run, at most
     * MAX_LOOKUPS, oldest release_checked_at first (never checked first): no
     * release_date and never checked, or a date still ahead last checked
     * more than RECHECK_DAYS ago. $ids: those requests only (pending, a
     * looked-up medium, not dated by the owner), checked or not.
     *
     * @param  int[]  $ids
     * @return Collection<int, NovelRequest>
     */
    public function due(array $ids = []): Collection
    {
        $query = NovelRequest::where('status', NovelRequest::STATUS_PENDING)
            ->where('release_date_by_owner', false)
            // A book asked for by title (no file yet), an audiobook or a comic.
            ->where(fn($q) => $q->whereIn('medium', [NovelRequest::MEDIUM_AUDIOBOOK, Novel::MEDIUM_COMIC])
                ->orWhere(fn($b) => $b->where('medium', Novel::MEDIUM_BOOK)->whereNull('upload_path')));

        $ids = array_values(array_filter(array_map('intval', $ids)));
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

    /**
     * The release day the catalogues give ("Y-m-d"), or null when none
     * gives a full date. A comic asks Comic Vine first (see the class
     * comment).
     *
     * @throws \Throwable  a catalogue failed (the callers log it)
     */
    public function lookUp(NovelRequest $request): ?string
    {
        if ($request->isComic() && ($volumeId = self::comicVineVolume($request)) !== null && ComicVine::enabled()) {
            $date = app(ComicVine::class)->firstStoreDate($volumeId);
            if ($date !== null) {
                return $date;
            }
        }

        return $this->fromBookCatalogues($request);
    }

    /** The Comic Vine series a comic request was made from (its catalogue candidate's page), or null. */
    public static function comicVineVolume(NovelRequest $request): ?int
    {
        foreach ($request->candidateList() as $candidate) {
            if (($candidate['source'] ?? null) !== ComicCatalogueSource::KEY) {
                continue;
            }
            if (($id = ComicVine::volumeIdFromUrl(isset($candidate['url']) ? (string) $candidate['url'] : null)) !== null) {
                return $id;
            }
        }

        return null;
    }

    /** The earliest full release date of the book catalogues' entries that are this request's title; null when none gives one. */
    private function fromBookCatalogues(NovelRequest $request): ?string
    {
        $wanted = Discover::normalizeName((string) $request->title);
        $dates = [];
        foreach (app(BookLookup::class)->candidates(['title' => (string) $request->title, 'author' => (string) $request->author], 10) as $candidate) {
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
     * Store what a lookup found: $found, or the date the request had when
     * nothing was found (never a date replaced by nothing);
     * release_checked_at now. Its wanted row moves when the day changed.
     *
     * @return array{old: ?string, new: ?string}
     */
    public function apply(NovelRequest $request, ?string $found): array
    {
        $old = $request->release_date?->toDateString();
        $new = $found ?? $old;
        $wasHeld = $request->isUnreleased();
        $request->forceFill(['release_date' => $new, 'release_checked_at' => now()])->saveQuietly();
        if ($new !== $old) {
            $this->moveWanted($request, $wasHeld);
        }

        return ['old' => $old, 'new' => $new];
    }

    /**
     * Look up and store, never throwing: a failed lookup is logged and the
     * request marked checked (it is not looked up again until the daily
     * command's turn). Returns the stored release day (or null).
     */
    public function check(NovelRequest $request): ?string
    {
        try {
            $found = $this->lookUp($request);
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: its release date could not be looked up: " . $e->getMessage());
            $request->forceFill(['release_checked_at' => now()])->saveQuietly();

            return $request->release_date?->toDateString();
        }

        return $this->apply($request, $found)['new'];
    }

    /**
     * The owner dates a pending request by hand: $date ("Y-m-d"), or null
     * for "it's out" (never held, never looked up again). No lookup changes
     * it after this (release_date_by_owner) until useCatalogues().
     *
     * @throws RequestRefused 409 not_pending
     */
    public function setByOwner(NovelRequest $request, ?string $date): NovelRequest
    {
        $this->refuseUnlessPending($request);
        $wasHeld = $request->isUnreleased();
        $request->forceFill(['release_date' => $date, 'release_date_by_owner' => true])->saveQuietly();
        $this->moveWanted($request, $wasHeld, true);

        return $request;
    }

    /**
     * The owner hands the date back to the catalogues: the date is kept,
     * and the next lookup decides again (release_checked_at cleared).
     *
     * @throws RequestRefused 409 not_pending
     */
    public function useCatalogues(NovelRequest $request): NovelRequest
    {
        $this->refuseUnlessPending($request);
        $wasHeld = $request->isUnreleased();
        $request->forceFill(['release_date_by_owner' => false, 'release_checked_at' => null])->saveQuietly();
        $this->moveWanted($request, $wasHeld, true);

        return $request;
    }

    /** @throws RequestRefused */
    private function refuseUnlessPending(NovelRequest $request): void
    {
        if (!$request->isPending()) {
            throw new RequestRefused(409, 'Only a pending request can have its release date changed.', 'not_pending', ['status' => $request->displayStatus()]);
        }
    }

    /**
     * The request's wanted rows after its day changed: held until a day
     * still ahead; searched soon when it was held and its day is now past
     * ($now: at once, the search job queued when automatic search is on,
     * WantedList::searchSoon(); else due for the next scheduled search).
     */
    public function moveWanted(NovelRequest $request, bool $wasHeld, bool $now = false): void
    {
        foreach (DownloadWanted::where('novel_request_id', $request->id)->get() as $row) {
            $row->setRelation('request', $request);
            if ($request->isUnreleased()) {
                // Held: nothing is searched or grabbed before its day, so
                // results found earlier are not the owner's to choose now.
                $row->forceFill(['next_search_at' => $request->releaseStartsAt(), 'needs_choice' => false])->save();
            } elseif ($wasHeld) {
                if ($now && $row->monitored) {
                    app(WantedList::class)->searchSoon($row);
                } else {
                    $row->forceFill(['next_search_at' => now()])->save();
                }
            }
        }
    }
}
