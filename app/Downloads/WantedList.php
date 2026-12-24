<?php

namespace App\Downloads;

use App\Audiobook;
use App\Audiobooks\AudiobookExistence;
use App\DownloadGrab;
use App\DownloadWanted;
use App\Jobs\SearchWanted;
use App\Novel;
use App\NovelRequest;
use App\User;
use Illuminate\Support\Collection;

/**
 * The wanted list: what Novarr looks for by itself (App\DownloadWanted).
 *
 *   ebooks      every pending wanted book request (NovelRequest::isWanted())
 *               is monitored automatically: added when the request is made
 *               (NovelRequest's created hook → addRequest()) and by sync();
 *               dropped once the request has its ePub or is decided.
 *   comics      every pending comic request (kind comic): added and
 *               dropped like a wanted book; found → `comics:scan` imports
 *               it and approves the request. A comic row bound to a series
 *               (novel_id, no request) is that series' missing issues:
 *               kept and searched by App\Downloads\ComicIssueFinder
 *               (`comics:fill-missing`), not by due() / sync() here.
 *   audiobooks  a book is monitored when the owner turns on "Want the
 *               audiobook" on its page (older rows may carry requested_by:
 *               a reader's ask before it became a request), and only when
 *               an audiobook of it exists (App\Audiobooks\
 *               AudiobookExistence). Dropped once
 *               the book has an audiobook (Audiobook's saved hook →
 *               audiobookArrived()) or the owner unmonitors it; one in
 *               another language than the library's does not count
 *               (bookHasAudiobook(), App\Audiobooks\ForeignAudiobooks).
 *               Every pending audiobook REQUEST (NovelRequest of medium
 *               audiobook, a title that may not be in the library) is
 *               monitored too, added and dropped like a wanted book: its row
 *               carries novel_request_id, and novel_id as well when a book
 *               of the library matches its title (then the grab and the
 *               import link the audiobook to that book; a reader's "Ask
 *               for the audiobook" on a book's page is such a request,
 *               bound to that book explicitly); a book's own row is reused
 *               for it rather than a second one, and handed back to the
 *               book when the request goes (dropRequest()). Found →
 *               Requests::audiobookArrived() approves the request.
 *
 * A new item is searched at once (the App\Jobs\SearchWanted job), then on
 * the backoff (nextSearch()); `downloads:search-wanted` does the due ones.
 * Books the owner adds many at a time are spaced out instead: each waits for
 * its own first search time (NovelRequest::$searchAt), and that command does it.
 * Their rows are marked bulk (from NovelRequest::$bulk, for good), so that a
 * whole series does not use up the searches of the others: they are searched
 * again on a slower backoff (nextSearchOf()), come after every single row
 * (due()), and that command stops searching them once they have used their
 * share of the day (SearchBudget::bulkAvailable()); the owner's "Search now"
 * is not held back.
 * A request that is not out yet (NovelRequest::isUnreleased(), "Coming
 * soon": a book, an audiobook or a comic) is held instead: its row's next
 * search is the release day (heldUntil()), and nothing is searched for or
 * grabbed before then automatically (every automatic search goes through
 * App\Downloads\WantedSearcher, which checks heldUntil(); a comic request's
 * Suwayomi match is not added either, Requests::findComic()). A request made
 * without a date is looked up once before its first automatic search, and
 * `requests:release-dates` moves the day daily when the catalogue's date
 * slips; the owner can set the day by hand (App\Services\Requests\
 * ReleaseDates). The owner's searches are refused for it too ("Search now",
 * the interactive search and its Grab: heldRequestFor(), notOutYetMessage());
 * the owner changes the day with Release date on the Requests page, or
 * fulfils the request by hand (an ePub upload, an audiobook of the library,
 * the inboxes). A held row has nothing to choose (needs_choice cleared).
 * The owner can unmonitor an item (an ebook, a comic or an audiobook
 * request stays a pending request, its row just not searched by itself; a
 * book's audiobook is dropped) or monitor it again.
 */
class WantedList
{
    /**
     * When the item searched $searches times is searched next: backoff_hours[n-1],
     * the last one repeating. $hours: another backoff (a series' missing comic
     * issues: novarr.comics.fill_backoff_hours).
     */
    public static function nextSearch(int $searches, ?array $hours = null): \Illuminate\Support\Carbon
    {
        $hours = array_values($hours ?? (array) config('novarr.downloads.backoff_hours', [1, 6, 24, 72])) ?: [72];
        $step = $hours[max(0, min($searches, count($hours)) - 1)] ?? end($hours);

        return now()->addMinutes((int) round(((float) $step) * 60));
    }

    /**
     * nextSearch() of this row once it was searched $searches times: on the
     * slower backoff (add_many_backoff_hours) for one of many books added
     * together.
     */
    public static function nextSearchOf(DownloadWanted $row, int $searches): \Illuminate\Support\Carbon
    {
        return self::nextSearch($searches, $row->bulk ? (array) config('novarr.downloads.add_many_backoff_hours', [24, 72, 168]) : null);
    }

    /**
     * The minutes between the first searches of books added many at a time:
     * add_many_spacing_minutes, and never so few that a day of them would be
     * more than their share of the day (SearchBudget::bulkPerDay(): 30 a day
     * is one every 48 minutes), so the time the owner is told holds. 0: all
     * at once, as set; the share still stops them (WantedSearcher).
     */
    public static function addManySpacing(): int
    {
        $spacing = max(0, (int) config('novarr.downloads.add_many_spacing_minutes', 30));
        $perDay = SearchBudget::bulkPerDay();

        return $spacing === 0 || $perDay <= 0 ? $spacing : max($spacing, (int) ceil(1440 / $perDay));
    }

    /** Bring the list in line with the requests and books: add the new wanted books, drop what is no longer wanted. */
    public function sync(): void
    {
        foreach ([Novel::MEDIUM_BOOK => DownloadGrab::KIND_EBOOK, Novel::MEDIUM_COMIC => DownloadGrab::KIND_COMIC] as $medium => $kind) {
            $wanted = NovelRequest::where('medium', $medium)
                ->where('status', NovelRequest::STATUS_PENDING)
                ->get()
                ->filter(fn(NovelRequest $r) => $r->isWanted());
            $have = DownloadWanted::where('kind', $kind)->pluck('novel_request_id')->all();
            foreach ($wanted as $request) {
                if (!in_array((int) $request->id, $have, true)) {
                    $this->row($kind, request: $request);
                }
            }
            // Request rows only: a comic row bound to a series (its missing
            // issues, App\Downloads\ComicIssueFinder) is kept in line there.
            DownloadWanted::where('kind', $kind)
                ->whereNotNull('novel_request_id')
                ->whereNotIn('novel_request_id', $wanted->pluck('id')->all() ?: [0])
                ->delete();
        }

        // Audiobook requests: a row each while pending; a row whose request
        // is gone or decided is dropped (a book's own want handed back).
        $wanted = NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)->where('status', NovelRequest::STATUS_PENDING)->get();
        $have = DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->whereNotNull('novel_request_id')->pluck('novel_request_id')->map(fn($id) => (int) $id)->all();
        foreach ($wanted as $request) {
            if (!in_array((int) $request->id, $have, true)) {
                $this->audiobookRequestRow($request);
            }
        }
        foreach (DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->whereNotNull('novel_request_id')
            ->whereNotIn('novel_request_id', $wanted->pluck('id')->all() ?: [0])->get() as $row) {
            self::release($row, null);
        }

        // A book's audiobook (no request): dropped once the book is gone or
        // has its audiobook. A request's row whose book went loses the book.
        foreach (DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->get() as $row) {
            $bookGone = $row->novel_id !== null && !Novel::whereKey($row->novel_id)->exists();
            if ($row->novel_request_id !== null) {
                if ($bookGone) {
                    $row->forceFill(['novel_id' => null])->save();
                }

                continue;
            }
            if ($row->novel_id === null || $bookGone || self::bookHasAudiobook((int) $row->novel_id)) {
                $row->delete();
            }
        }
    }

    /**
     * A new wanted book request: on the list, searched at once, or from
     * NovelRequest::$searchAt on when that is set (one of many added together,
     * whose row is marked bulk).
     */
    public function addRequest(NovelRequest $request): ?DownloadWanted
    {
        if (!$request->isPending() || !$request->isWanted()) {
            return null;
        }
        $kind = Grabber::kindForRequest($request);
        $row = DownloadWanted::where('kind', $kind)->where('novel_request_id', $request->id)->first()
            ?? ($kind === DownloadGrab::KIND_AUDIOBOOK ? $this->audiobookRequestRow($request) : $this->row($kind, request: $request));
        if ($request->bulk) {
            $row->bulk = true;   // saved by searchSoon()
        }
        $this->searchSoon($row, $request->searchAt);

        return $row;
    }

    /**
     * An audiobook request's row: bound to the request and, when a book of
     * the library matches its title and has no audiobook yet, to that book
     * too (the grab and the import then link the audiobook to it). A
     * request made from a book's page ("Ask for the audiobook":
     * NovelRequest::$wantedBookId) is bound to that book, not matched by
     * title. The book's own row (the owner's switch, an older reader's
     * ask) is reused when it has no request yet, rather than a second row.
     */
    private function audiobookRequestRow(NovelRequest $request): DownloadWanted
    {
        $bookId = $request->wantedBookId ?? app(\App\Services\Requests\Requests::class)->libraryBookFor($request);
        if ($bookId !== null && !self::bookHasAudiobook((int) $bookId)) {
            $existing = self::audiobookFor($bookId);
            if ($existing === null) {
                return DownloadWanted::create([
                    'kind' => DownloadGrab::KIND_AUDIOBOOK,
                    'novel_request_id' => $request->id,
                    'novel_id' => $bookId,
                    'monitored' => true,
                    'next_search_at' => $request->isUnreleased() ? $request->releaseStartsAt() : now(),
                ]);
            }
            if ($existing->novel_request_id === null) {
                // Held from now on when the request is not out yet.
                $existing->forceFill(['novel_request_id' => $request->id, 'monitored' => true]
                    + ($request->isUnreleased() ? ['next_search_at' => $request->releaseStartsAt(), 'needs_choice' => false] : []))->save();

                return $existing;
            }
        }

        return $this->row(DownloadGrab::KIND_AUDIOBOOK, request: $request);
    }

    /**
     * An audiobook request was decided, cancelled or fulfilled: its row goes
     * (release()). Called by the request's deleted hook and by Requests.
     */
    public static function dropRequest(NovelRequest $request): void
    {
        foreach (DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_request_id', $request->id)->get() as $row) {
            self::release($row, $request);
        }
    }

    /**
     * A request's audiobook row without its request: deleted, unless it was
     * the book's own want before the request came (a reader's "Ask for the
     * audiobook", requested_by, or a row older than the request): then it
     * stays the book's (novel_request_id cleared). Once the book has its
     * audiobook it goes either way.
     */
    private static function release(DownloadWanted $row, ?NovelRequest $request): void
    {
        $bookWanted = $row->novel_id !== null
            && ($row->requested_by !== null || ($request !== null && $row->created_at !== null && $request->created_at !== null && $row->created_at->lt($request->created_at)))
            && !self::bookHasAudiobook((int) $row->novel_id);
        if ($bookWanted) {
            $row->forceFill(['novel_request_id' => null])->save();

            return;
        }
        $row->delete();
    }

    /**
     * Want this book's audiobook (the owner's switch, or a reader asking:
     * $requestedBy). Searched at once when newly wanted.
     *
     * @throws DownloadFailed  not a book, it has an audiobook already, or (when newly wanted) no audiobook of it
     *         exists (AudiobookExistence)
     */
    public function monitorAudiobook(Novel $novel, ?User $requestedBy = null): DownloadWanted
    {
        if (!$novel->isBook()) {
            throw new DownloadFailed('Only a book can have an audiobook.');
        }
        if (self::bookHasAudiobook((int) $novel->id)) {
            throw new DownloadFailed('This book has its audiobook already.');
        }
        $row = self::audiobookFor((int) $novel->id);
        if (($row === null || !$row->monitored) && app(AudiobookExistence::class)->exists((string) $novel->name, $novel->author) === false) {
            throw new DownloadFailed(AudiobookExistence::refusal((string) $novel->name, $novel->author));
        }
        $new = $row === null;
        $row ??= $this->row(DownloadGrab::KIND_AUDIOBOOK, novel: $novel, requestedBy: $requestedBy);
        if (!$row->monitored) {
            $row->forceFill(['monitored' => true, 'next_search_at' => now()])->save();
            $new = true;
        }
        if ($requestedBy !== null && $row->requested_by === null) {
            $row->forceFill(['requested_by' => $requestedBy->id])->save();
        }
        if ($new) {
            $this->searchSoon($row);
        }

        return $row;
    }

    public function unmonitor(DownloadWanted $row): void
    {
        // A book's audiobook is dropped; a request's row stays (unmonitored)
        // while its request does.
        if ($row->kind === DownloadGrab::KIND_AUDIOBOOK && $row->novel_request_id === null) {
            $row->delete();

            return;
        }
        $row->forceFill(['monitored' => false])->save();
    }

    public function monitor(DownloadWanted $row): void
    {
        $row->forceFill(['monitored' => true, 'next_search_at' => now()])->save();
        $this->searchSoon($row);
    }

    /**
     * The book has its audiobook now: no longer wanted. A request's row for
     * that book goes too (Requests::audiobookArrived() fulfils its request
     * first: the Audiobook saved hook calls it before this).
     */
    public static function audiobookArrived(int $novelId): void
    {
        // One in another language (App\Audiobooks\AudiobookLanguage) is not the one wanted.
        if (!self::bookHasAudiobook($novelId)) {
            return;
        }
        DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_id', $novelId)->delete();
    }

    /**
     * Has the book its audiobook? One in the library's language, or of an
     * unknown one: a foreign-language audiobook leaves it wanted.
     */
    public static function bookHasAudiobook(int $novelId): bool
    {
        return \App\Audiobooks\AudiobookLanguage::inLibraryLanguage(Audiobook::where('novel_id', $novelId))->exists();
    }

    /**
     * bookHasAudiobook() for many books in one query: the ids of those that
     * have their audiobook (App\Downloads\SettledFailures).
     *
     * @param  int[]  $novelIds
     * @return list<int>
     */
    public static function booksWithAudiobook(array $novelIds): array
    {
        if ($novelIds === []) {
            return [];
        }

        return \App\Audiobooks\AudiobookLanguage::inLibraryLanguage(Audiobook::whereIn('novel_id', $novelIds))
            ->distinct()->pluck('novel_id')->map(fn($id) => (int) $id)->values()->all();
    }

    public static function audiobookFor(int $novelId): ?DownloadWanted
    {
        return DownloadWanted::where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_id', $novelId)->first();
    }

    /** The wanted row a grab belongs to (its request's, its book's audiobook), or null. */
    public static function forGrab(DownloadGrab $grab): ?DownloadWanted
    {
        if ($grab->wanted_id && ($row = DownloadWanted::find($grab->wanted_id)) !== null) {
            return $row;
        }
        // An audiobook grab for a request: that request's row first (it may carry the book too).
        if ($grab->novel_request_id && ($row = DownloadWanted::where('kind', $grab->kind)->where('novel_request_id', $grab->novel_request_id)->first()) !== null) {
            return $row;
        }
        if (in_array($grab->kind, [DownloadGrab::KIND_EBOOK, DownloadGrab::KIND_COMIC], true) && $grab->novel_request_id) {
            return DownloadWanted::where('kind', $grab->kind)->where('novel_request_id', $grab->novel_request_id)->first();
        }
        if ($grab->kind === DownloadGrab::KIND_AUDIOBOOK && $grab->novel_id) {
            return self::audiobookFor((int) $grab->novel_id);
        }

        return null;
    }

    /**
     * The monitored items whose search is due: the single ones before those
     * added many at a time (bulk), each soonest first.
     *
     * @return Collection<int, DownloadWanted>
     */
    public function due(int $limit): Collection
    {
        // A series' missing comic issues are searched by `comics:fill-missing`.
        return DownloadWanted::where('monitored', true)
            ->where(fn($q) => $q->where('kind', '!=', DownloadGrab::KIND_COMIC)->orWhereNotNull('novel_request_id'))
            ->where(fn($q) => $q->whereNull('next_search_at')->orWhere('next_search_at', '<=', now()))
            ->orderBy('bulk')
            ->orderByRaw('next_search_at IS NOT NULL')
            ->orderBy('next_search_at')
            ->orderBy('id')
            ->limit(max(0, $limit))
            ->get();
    }

    /**
     * Search it now (a queued job) when automatic searching is on; else it
     * waits for "Search now". A row held for a request that is not out yet
     * (heldUntil()) waits for its release day instead, and no job is queued.
     * With $notBefore still ahead, a row that is not held is due then: no job
     * either, `downloads:search-wanted` searches it once that time has come.
     */
    public function searchSoon(DownloadWanted $row, ?\Illuminate\Support\Carbon $notBefore = null): void
    {
        $later = self::heldUntil($row) ?? ($notBefore?->isFuture() ? $notBefore : null);
        $row->forceFill(['next_search_at' => $later ?? now()])->save();
        if ($later === null && DownloadProfile::autoSearch()) {
            SearchWanted::dispatch((int) $row->id);
        }
    }

    /**
     * When the last book still waiting for its first search is due (the end
     * of the queue Requests::addWantedMany() makes), or null when none waits.
     * A book held for its release day is not in that queue.
     */
    public static function firstSearchesEnd(): ?\Illuminate\Support\Carbon
    {
        return DownloadWanted::with('request')
            ->where('kind', DownloadGrab::KIND_EBOOK)
            ->where('searches', 0)
            ->whereNull('last_searched_at')
            ->where('next_search_at', '>', now())
            ->orderByDesc('next_search_at')
            ->get()
            ->first(fn(DownloadWanted $row) => self::heldUntil($row) === null)
            ?->next_search_at;
    }

    /**
     * The start of the release day of the row's request when it is not out
     * yet (NovelRequest::isUnreleased()): the row is not searched
     * automatically before then. Null for every other row (a book's own
     * audiobook has no request).
     */
    public static function heldUntil(DownloadWanted $row): ?\Illuminate\Support\Carbon
    {
        if (!$row->novel_request_id) {
            return null;
        }
        $request = $row->relationLoaded('request') ? $row->request : NovelRequest::find($row->novel_request_id);

        return $request !== null && $request->isUnreleased() ? $request->releaseStartsAt() : null;
    }

    /**
     * The request not out yet that an owner's search or grab for this target
     * is for (the interactive search's request_id / novel_id, a search's
     * stored target before its Grab): $request itself when it is unreleased;
     * for a book's audiobook ($novel, kind audiobook, no request), the
     * request its wanted row is bound to when that one is unreleased. Null
     * when nothing held is targeted (a free-text search, a comic series'
     * missing issues, a book's own audiobook).
     */
    public static function heldRequestFor(?NovelRequest $request, ?Novel $novel, string $kind): ?NovelRequest
    {
        if ($request !== null) {
            return $request->isUnreleased() ? $request : null;
        }
        if ($novel !== null && $kind === DownloadGrab::KIND_AUDIOBOOK) {
            $row = self::audiobookFor((int) $novel->id);
            $bound = $row?->novel_request_id ? NovelRequest::find($row->novel_request_id) : null;

            return $bound !== null && $bound->isUnreleased() ? $bound : null;
        }

        return null;
    }

    /**
     * What the owner is told when they search for (or grab) a title that is
     * not out yet: when it is searched, and how to change that day.
     */
    public static function notOutYetMessage(NovelRequest $request): string
    {
        return "\u{201C}{$request->title}\u{201D} isn't out yet: it is searched from " . $request->release_date->format('j M Y')
            . '. If that day is wrong, change it with Release date on the Requests page.';
    }

    private function row(string $kind, ?NovelRequest $request = null, ?Novel $novel = null, ?User $requestedBy = null): DownloadWanted
    {
        return DownloadWanted::create([
            'kind' => $kind,
            'novel_request_id' => $request?->id,
            'novel_id' => $novel?->id,
            'monitored' => true,
            'requested_by' => $requestedBy?->id,
            'next_search_at' => $request !== null && $request->isUnreleased() ? $request->releaseStartsAt() : now(),
        ]);
    }
}
