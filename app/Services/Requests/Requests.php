<?php

namespace App\Services\Requests;

use App\BookAuthorCatalogue;
use App\Books\AuthorCatalogue;
use App\Audiobook;
use App\Audiobooks\AudiobookExistence;
use App\Audiobooks\AudiobookLibrary;
use App\Jobs\FindRequestCandidates;
use App\Jobs\RankRequestCandidates;
use App\Novel;
use App\NovelRequest;
use App\NovelRequestFollower;
use App\RequestNotification;
use App\Services\AddSeries;
use App\Services\Discover;
use App\Services\DuplicateSeries;
use App\Services\NovelCheck;
use App\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Making and deciding reader requests (App\NovelRequest). The API
 * (Api\V1\RequestController) validates input; every rule lives here and a
 * refusal is a RequestRefused (status, message, code).
 *
 * A request made from a search names the server's own search record and a
 * result key: its candidates are copied from that record, never from the
 * client. A request made from the Discover shelf (RequestBrowse) names a
 * list, a page and a group key the same way: its one candidate (the chart's
 * source) is copied from the server's cached page, and FindRequestCandidates
 * then looks the title up on every other source to fill the shortlist
 * before ranking. A free-text request keeps a title, an optional link and
 * note as plain text; the link is never fetched.
 *
 * Approving adds the series through AddSeries (as POST /api/v1/novels
 * does), then starts the chapter check (NovelCheck) so chapters download.
 *
 * An audiobook (format audiobook on a book result, or medium audiobook by
 * title) is its own request of medium audiobook (NovelRequest::
 * MEDIUM_AUDIOBOOK), alongside any request for the book: it is refused
 * in_library when the library has that audiobook (audiobookInLibrary()) and
 * no_audiobook when no audiobook of the title exists (App\Audiobooks\
 * AudiobookExistence), goes on the downloads' wanted list, and is approved and made available in
 * one step when its audiobook arrives (audiobookArrived()) or the owner
 * approves it with an audiobook of the library (audiobook_id).
 *
 * "Me too": asking for a work (same normalised title + medium) that someone
 * ELSE has already asked for — pending, or approved and not yet available —
 * makes the caller a follower of that request instead of a second request
 * (joined: true). A follower hears the same decisions as the requester,
 * sees the request in their own list and may leave it; joining tells the
 * owner nothing new and does not count against the pending cap. When the
 * requester cancels a pending request others joined, the oldest follower
 * becomes its requester and the request stays.
 */
class Requests
{
    public const CREATE_LOCK = 'novel_requests_create_lock';

    public const SEARCH_EXPIRED = 'This search has expired. Search again.';

    public const BROWSE_EXPIRED = 'This list has changed. Reload it and try again.';

    public const BUSY = 'Another request is being made right now. Try again in a moment.';

    /** The `format` of POST /api/v1/requests: the book itself (the default) or its audiobook. */
    public const FORMAT_EBOOK = 'ebook';
    public const FORMAT_AUDIOBOOK = 'audiobook';
    public const FORMATS = [self::FORMAT_EBOOK, self::FORMAT_AUDIOBOOK];

    /** The most books addWantedMany() takes at once. */
    public const ADD_MANY_MAX = 200;

    /** Set while audiobookArrived() runs: a save it causes never fulfils again (no recursion). */
    private static bool $fulfilling = false;

    /** @var ?array<string, list<string>> AuthorCatalogue::otherNames(), once read */
    private ?array $otherNames = null;

    /** The admin's "N pending" nav badge (pendingCount()); forgotten on every change. */
    public const PENDING_COUNT_CACHE = 'requests_pending_count';

    public function __construct(
        private RequestSearch $searches,
        private Discover $discover,
        private RequestNotifier $notifier,
    ) {
    }

    /**
     * A reader's pending title requests (series to find on a source): the
     * owner's Settings value, else NOVARR_REQUESTS_MAX_PENDING_PER_READER.
     * null = no limit (the setting is 0).
     */
    public static function maxPending(): ?int
    {
        $limit = (int) \App\Setting::get('requests_max_pending', config('novarr.requests.max_pending_per_reader', 5));

        return $limit <= 0 ? null : $limit;
    }

    /**
     * The requests of $query that count towards a reader's pending limit
     * (maxPending()), in SQL: pending title requests (every medium, and
     * books asked for by title: an uploaded book has its own limit,
     * maxPendingUploads()), less those not out yet (Coming soon,
     * NovelRequest::isUnreleased(): a release_date after today, the app's
     * timezone). A request whose day has come counts again.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<NovelRequest>  $query
     * @return \Illuminate\Database\Eloquent\Builder<NovelRequest>
     */
    public static function countsTowardsLimit(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('status', NovelRequest::STATUS_PENDING)
            ->where(fn($q) => $q->where('medium', '!=', Novel::MEDIUM_BOOK)->orWhereNull('upload_path'))
            ->where(fn($q) => $q->whereNull('release_date')->orWhereDate('release_date', '<=', now()->toDateString()));
    }

    /** Is $date ("Y-m-d", a new request's release day) after today, so the title is not out yet? */
    private static function comesOutLater(?string $date): bool
    {
        return $date !== null && $date !== '' && substr($date, 0, 10) > now()->toDateString();
    }

    /** A reader's uploaded books waiting for the owner (their own limit: a whole shelf can arrive at once). */
    public static function maxPendingUploads(): int
    {
        return max(1, (int) config('novarr.books.max_pending_uploads', 50));
    }

    /**
     * Pending requests from everyone: the admin's nav badge. One cached
     * count query, forgotten whenever a request is made, decided or removed
     * (and expiring on its own, should a change bypass this class).
     */
    public static function pendingCount(): int
    {
        return (int) Cache::remember(self::PENDING_COUNT_CACHE, 600, fn() => (int) NovelRequest::query()->toBase()
            ->where('status', NovelRequest::STATUS_PENDING)
            ->selectRaw('count(*) as pending_count')
            ->value('pending_count'));
    }

    public static function forgetPendingCount(): void
    {
        Cache::forget(self::PENDING_COUNT_CACHE);
    }

    public static function maxCandidates(): int
    {
        return max(1, (int) config('novarr.requests.max_candidates', 8));
    }

    /**
     * Can readers ask for audiobooks here (`audiobook_requests` of the API)?
     * Whenever requests are on: audiobooks have no switch of their own (the
     * Audiobooks pages always exist, and an audiobook can always arrive by
     * a drop-in to its inbox, even without Prowlarr).
     */
    public static function audiobookRequestsEnabled(): bool
    {
        return (bool) config('novarr.requests.enabled', true);
    }

    /**
     * The medium a request is made in: $medium for the book itself; for its
     * audiobook (FORMAT_AUDIOBOOK) the audiobook medium, which only a book
     * has.
     *
     * @throws RequestRefused 422 format_not_available (not a book), 422 audiobooks_unavailable
     */
    public static function mediumFor(string $medium, string $format): string
    {
        if ($medium === NovelRequest::MEDIUM_AUDIOBOOK) {
            $format = self::FORMAT_AUDIOBOOK;
        } elseif ($format !== self::FORMAT_AUDIOBOOK) {
            return $medium;
        } elseif ($medium !== Novel::MEDIUM_BOOK) {
            throw new RequestRefused(422, 'Only a book can be asked for as an audiobook.', 'format_not_available');
        }
        if (!static::audiobookRequestsEnabled()) {
            throw new RequestRefused(422, 'Audiobooks cannot be requested on this server.', 'audiobooks_unavailable');
        }

        return NovelRequest::MEDIUM_AUDIOBOOK;
    }

    /**
     * A request for one result of the caller's search (or, for a work
     * someone else asked for, joining theirs). $format audiobook: the
     * audiobook of a book result (mediumFor()).
     *
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 410 search_expired, 409 search_running, 422 unknown_result, 422 format_not_available, or
     *         as create()
     */
    public function createFromSearch(User $user, string $searchId, string $key, ?string $note, string $format = self::FORMAT_EBOOK): array
    {
        $search = $this->searches->find($searchId);
        if ($search === null) {
            throw new RequestRefused(410, self::SEARCH_EXPIRED, 'search_expired');
        }
        if ((int) $search['user_id'] !== (int) $user->id && !$user->isAdmin()) {
            throw new RequestRefused(410, self::SEARCH_EXPIRED, 'search_expired');
        }
        if ($search['status'] === 'running') {
            throw new RequestRefused(409, "The search hasn't finished yet.", 'search_running');
        }
        if ($search['status'] !== 'done') {
            throw new RequestRefused(410, 'This search failed. Search again.', 'search_expired');
        }

        $group = null;
        foreach ((array) ($search['groups'] ?? []) as $candidate) {
            if (($candidate['key'] ?? null) === $key) {
                $group = $candidate;
                break;
            }
        }
        if ($group === null) {
            throw new RequestRefused(422, 'That result is not part of this search.', 'unknown_result');
        }

        return $this->create($user, $this->fieldsFromGroup(static::mediumFor((string) $search['medium'], $format), $group, $note));
    }

    /**
     * A request for one result of a Discover shelf list (RequestBrowse), as
     * createFromSearch() is for a search result: the group is looked up on
     * the server's own page of the list (or another cached page of it),
     * never taken from the client. A new request's shortlist is then filled
     * from the other sources (FindRequestCandidates). A book shelf page of
     * a genre names it ($genre, App\Books\BookGenres), so the right page is
     * looked in.
     *
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 410 browse_expired, 503 busy, 422 format_not_available, or as create()
     */
    public function createFromBrowse(User $user, string $medium, string $list, int $page, string $key, ?string $note, string $format = self::FORMAT_EBOOK, ?string $genre = null): array
    {
        $requested = static::mediumFor($medium, $format);
        try {
            $group = app(RequestBrowse::class)->find($medium, $list, $page, $key, $genre);
        } catch (LockTimeoutException) {
            throw new RequestRefused(503, self::BUSY, 'busy');
        }
        if ($group === null) {
            throw new RequestRefused(410, self::BROWSE_EXPIRED, 'browse_expired');
        }

        return $this->create($user, $this->fieldsFromGroup($requested, $group, $note) + [
            'from_browse' => true,
            'alt_titles' => array_values(array_filter((array) ($group['alt_titles'] ?? []), 'is_string')),
        ]);
    }

    /**
     * create()'s fields for a result group: the server's own hits, one per
     * source, in search order. A book (or its audiobook) also takes the
     * group's release_date (a full date the catalogue gave, "Y-m-d"; null
     * otherwise): a day still ahead makes the request a pre-order
     * (NovelRequest::isUnreleased()).
     */
    private function fieldsFromGroup(string $medium, array $group, ?string $note): array
    {
        return [
            'medium' => $medium,
            'title' => (string) $group['title'],
            'author' => $group['author'] ?? null,
            'cover_url' => $group['cover_url'] ?? null,
            'description' => $group['description'] ?? null,
            'note' => $note,
            'link' => null,
            'candidates' => static::candidatesFromHits((array) ($group['hits'] ?? []), static::maxCandidates()),
            'release_date' => in_array($medium, [Novel::MEDIUM_BOOK, NovelRequest::MEDIUM_AUDIOBOOK], true)
                ? \App\Books\BookLookup::fullDate(isset($group['release_date']) ? (string) $group['release_date'] : null)
                : null,
        ];
    }

    /**
     * A book's details a hit may carry (a pasted book link's, RequestSearch::
     * askLink(); a catalogue hit's release_date), kept on its candidate when set.
     */
    public const BOOK_DETAIL_FIELDS = ['isbn', 'isbn10', 'series', 'series_index', 'language', 'year', 'release_date'];

    /**
     * Result hits (RequestSearch::group()) → request candidates, at most
     * $limit. Also used by FindRequestCandidates for the other sources' hits.
     * A hit's book details (BOOK_DETAIL_FIELDS) follow the usual fields, only
     * when the hit has them, so other candidates keep their shape.
     */
    public static function candidatesFromHits(array $hits, int $limit): array
    {
        $candidates = [];
        foreach (array_slice(array_values($hits), 0, max(0, $limit)) as $hit) {
            $candidate = [
                'source' => (string) $hit['source'],
                'source_name' => (string) $hit['source_name'],
                'url' => (string) $hit['url'],
                'title' => (string) $hit['title'],
                'cover_url' => $hit['cover_url'] ?? null,
                'chapters' => $hit['chapters'] ?? null,
                'status' => $hit['status'] ?? null,
            ];
            foreach (self::BOOK_DETAIL_FIELDS as $field) {
                if (isset($hit[$field]) && $hit[$field] !== '') {
                    $candidate[$field] = $hit[$field];
                }
            }
            $candidates[] = $candidate;
        }

        return $candidates;
    }

    /**
     * A request for something no search found: plain text for the owner (or,
     * for a work someone else asked for, joining theirs). Medium audiobook,
     * or book with $format audiobook: an audiobook request.
     *
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 422 format_not_available, or as create()
     */
    public function createFreeText(User $user, string $title, string $medium, ?string $link, ?string $note, string $format = self::FORMAT_EBOOK): array
    {
        return $this->create($user, [
            'medium' => static::mediumFor($medium, $format),
            'title' => $title,
            'author' => null,
            'cover_url' => null,
            'description' => null,
            'note' => $note,
            'link' => $link,
            'candidates' => [],
        ]);
    }

    /**
     * The owner's "Add" (a missing book on its series' page): the book goes
     * straight on the wanted list. It is a pending book request of the
     * owner's own, made by create() and so searched like any wanted book,
     * with nothing to choose, rank or announce. A title with an open request
     * that is not available yet, whoever made it, is wanted already: that
     * request is answered (added: false), and the owner does not follow it.
     * One whose author contradicts $author (OwnerAdd::isBy()) is another
     * book, and does not count.
     * A $coverUrl that is not http(s) is left out. $searchAt: when a new
     * one is first searched (NovelRequest::$searchAt); null: at once.
     *
     * @return array{request: NovelRequest, added: bool}
     *
     * @throws RequestRefused 403 forbidden (not the owner), 422 invalid_title, 409 in_library, 503 busy
     */
    public function addWanted(User $owner, string $title, ?string $author = null, ?string $coverUrl = null, ?\Illuminate\Support\Carbon $searchAt = null): array
    {
        static::refuseUnlessOwner($owner);

        return $this->addWantedBook($owner, $title, $author, $coverUrl, ['search_at' => $searchAt]);
    }

    /**
     * addWanted() once the owner is known. $how: create()'s search_at, bulk
     * and library_index.
     *
     * @return array{request: NovelRequest, added: bool}
     *
     * @throws RequestRefused
     */
    private function addWantedBook(User $owner, string $title, ?string $author, ?string $coverUrl, array $how): array
    {
        $author = static::clean($author);
        $normalized = Discover::normalizeName($title);
        $wanted = $normalized === '' ? null : static::openRequests($normalized, Novel::MEDIUM_BOOK)->orderBy('id')->get()
            ->first(fn(NovelRequest $r) => $r->displayStatus() !== NovelRequest::STATUS_AVAILABLE && $this->sameAuthor($r, $author));
        if ($wanted !== null) {
            return ['request' => $wanted, 'added' => false];
        }

        try {
            $made = $this->create($owner, $how + [
                'medium' => Novel::MEDIUM_BOOK,
                'title' => $title,
                'author' => $author,
                'cover_url' => preg_match('#^https?://#i', (string) $coverUrl) === 1 ? $coverUrl : null,
                'description' => null,
                'note' => null,
                'link' => null,
                'candidates' => [],
                'same_author_only' => true,
            ]);
        } catch (RequestRefused $e) {
            // Added twice at the same moment: the first one's request.
            $own = $e->errorCode === 'already_requested' ? NovelRequest::find((int) ($e->extra['request_id'] ?? 0)) : null;
            if ($own === null) {
                throw $e;
            }

            return ['request' => $own, 'added' => false];
        }
        if ($made['joined']) {
            // A reader asked at the same moment, and create() joined theirs: the owner follows nothing here.
            $this->leave($made['request'], $owner);
        }

        return ['request' => $made['request'], 'added' => !$made['joined']];
    }

    /**
     * Many books at once (a whole series), each through addWanted() in the
     * order given; one that is refused is told in `refused` and the rest go
     * on. Their first searches are spaced out (novarr.downloads.
     * add_many_spacing_minutes), so they do not use up the day's searches
     * that readers' requests share: the first new book is searched at once,
     * each further one that many minutes after the one before. While an
     * earlier lot is still waiting, the new ones queue behind it. A book
     * wanted already, or refused, takes no place. Spacing 0: all at once.
     * Their wanted rows are bulk (App\Downloads\WantedList): searched again
     * less often, after the others, and within a share of the day.
     *
     * The library is read once for them all, at the first book that needs it.
     *
     * last_search_at: the last new book's time; null when it was searched at
     * once, or nothing was added.
     *
     * @param  list<array{title: string, author?: ?string, cover_url?: ?string}>  $books
     * @return array{added: list<NovelRequest>, already: list<NovelRequest>, refused: list<array{title: string, message: string, code: string}>, spacing_minutes: int, last_search_at: ?\Illuminate\Support\Carbon}
     *
     * @throws RequestRefused 403 forbidden (not the owner), 422 too_many; nothing is added then
     */
    public function addWantedMany(User $owner, array $books): array
    {
        static::refuseUnlessOwner($owner);
        if (count($books) > self::ADD_MANY_MAX) {
            throw new RequestRefused(422, 'That is more than ' . self::ADD_MANY_MAX . ' books at once.', 'too_many');
        }

        $spacing = \App\Downloads\WantedList::addManySpacing();
        $added = $already = $refused = [];
        // The next new book's time; null: at once.
        $next = $spacing > 0 ? \App\Downloads\WantedList::firstSearchesEnd()?->copy()->addMinutes($spacing) : null;
        $last = null;
        $index = null;
        $library = function () use (&$index): array {
            return $index ??= $this->discover->libraryIndex();
        };
        foreach ($books as $book) {
            try {
                $made = $this->addWantedBook($owner, (string) $book['title'], $book['author'] ?? null, $book['cover_url'] ?? null,
                    ['search_at' => $next, 'bulk' => true, 'library_index' => $library]);
            } catch (RequestRefused $e) {
                $refused[] = ['title' => (string) $book['title'], 'message' => $e->getMessage(), 'code' => $e->errorCode];

                continue;
            }
            if (!$made['added']) {
                $already[] = $made['request'];

                continue;
            }
            $added[] = $made['request'];
            $last = $next;
            if ($spacing > 0) {
                $next = ($next ?? now())->copy()->addMinutes($spacing);
            }
        }

        return ['added' => $added, 'already' => $already, 'refused' => $refused, 'spacing_minutes' => $spacing, 'last_search_at' => $last];
    }

    /** @throws RequestRefused 403 forbidden */
    private static function refuseUnlessOwner(User $user): void
    {
        if (!$user->isAdmin()) {
            throw new RequestRefused(403, 'Only the owner can add a book straight to the wanted list.', 'forbidden');
        }
    }

    /**
     * A reader's "Ask for the audiobook" on a book's page (web and API,
     * DownloadController): an audiobook request for THAT library book —
     * title its name, author and cover its own — whose wanted row is bound
     * to the book explicitly (NovelRequest::$wantedBookId), not matched by
     * title. Every rule of create() applies: someone else's open request
     * for the title is joined ("Me too"), the caller's own is refused
     * (already_requested), the pending cap holds, and the owner hears of a
     * new one through its "new request" notification. Made on the wanted
     * list even while Prowlarr is not set up (as the book's own want always
     * was), so the binding is kept.
     *
     * $details: what a catalogue knows of the recording (Discover's "Get
     * audiobook": cover_url, description, link, release_date), kept on the
     * request in place of the book's own when given. $knownToExist: the
     * caller has the audiobook's own catalogue record, so whether one exists
     * is not asked (create()).
     *
     * @param  array{cover_url?: ?string, description?: ?string, link?: ?string, release_date?: ?string}  $details
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 422 not_a_book, 409 has_audiobook, or as create() (422 no_audiobook among them)
     */
    public function createAudiobookForBook(User $user, Novel $novel, array $details = [], bool $knownToExist = false): array
    {
        if (!$novel->isBook()) {
            throw new RequestRefused(422, 'Only a book can have an audiobook.', 'not_a_book');
        }
        // One in another language is not it (App\Audiobooks\AudiobookLanguage): a reader may still ask.
        if (\App\Downloads\WantedList::bookHasAudiobook((int) $novel->id)) {
            throw new RequestRefused(409, 'This book has its audiobook already.', 'has_audiobook');
        }
        $novel->loadMissing('file');
        $details = array_filter(array_intersect_key($details, array_flip(['cover_url', 'description', 'link', 'release_date'])), fn($v) => $v !== null && $v !== '');
        $made = $this->create($user, $details + [
            'medium' => static::mediumFor(Novel::MEDIUM_BOOK, self::FORMAT_AUDIOBOOK),
            'title' => (string) $novel->name,
            'author' => trim((string) $novel->author) !== '' ? (string) $novel->author : null,
            'cover_url' => $novel->coverUrl('md'),
            'description' => null,
            'note' => null,
            'link' => null,
            'candidates' => [],
            'wanted_book_id' => (int) $novel->id,
            'known_to_exist' => $knownToExist,
        ]);
        if (!$made['joined'] && !\App\Downloads\Downloads::enabled()) {
            // The created hook puts it on the list only when searching is set up.
            try {
                app(\App\Downloads\WantedList::class)->addRequest($made['request']);
            } catch (\Throwable $e) {
                Log::warning("Request {$made['request']->id}: not put on the wanted list: " . $e->getMessage());
            }
        }

        return $made;
    }

    /** The note on a request made by "Ask for the ebook" (createBookForAudiobook()). */
    public const AUDIOBOOK_EBOOK_NOTE = 'For the audiobook already in the library';

    /**
     * The owner's "Ask for the ebook" on the match page of an audiobook whose
     * book the library does not have: a wanted-book request (as one typed in
     * on the Requests page, by title with a known author), so Novarr looks
     * for the ePub and downloads it the usual way (the created hook puts it
     * on the wanted list). Title: $title, else the audiobook's cleaned title
     * (AudiobookMatcher::cleanTitle()); author: $author, else the
     * audiobook's; its cover and description come along.
     *
     * The audiobook remembers the request (book_request_id): when the
     * request is approved with a book (the download, the owner's upload or
     * "use the library's"), the audiobook is matched to that book
     * (approve()). When the owner matches the audiobook to a book of the
     * library by hand first, the request is approved with that book
     * (audiobookMatchedByHand()). Someone else's open request for the same
     * book is joined as usual (joined: true) and the audiobook waits on it;
     * so does the caller's own pending one (create() refuses that as
     * already_requested: here it is what the audiobook should wait on).
     *
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 409 not_unmatched (it has a book), 409 already_asked
     *                        (it waits on a request already), 409 in_library
     *                        {novel_id} (the library has the book: nothing is
     *                        made), or as create()
     */
    public function createBookForAudiobook(User $user, Audiobook $audiobook, ?string $title = null, ?string $author = null): array
    {
        if ($audiobook->novel_id !== null) {
            throw new RequestRefused(409, "\u{201C}{$audiobook->title}\u{201D} already has its book.", 'not_unmatched');
        }
        if ($audiobook->book_request_id !== null && NovelRequest::whereKey($audiobook->book_request_id)->where('status', NovelRequest::STATUS_PENDING)->exists()) {
            throw new RequestRefused(409, "The ebook of \u{201C}{$audiobook->title}\u{201D} was asked for already.", 'already_asked', [
                'request_id' => (int) $audiobook->book_request_id,
            ]);
        }

        $title = trim((string) $title) !== '' ? trim((string) $title) : \App\Audiobooks\AudiobookMatcher::cleanTitle((string) $audiobook->title);
        $author = trim((string) $author) !== '' ? trim((string) $author) : (trim((string) $audiobook->author) !== '' ? (string) $audiobook->author : null);
        $fields = [
            'medium' => Novel::MEDIUM_BOOK,
            'title' => $title,
            'author' => $author,
            'cover_url' => $audiobook->coverUrl('md'),
            'description' => trim((string) $audiobook->description) !== '' ? (string) $audiobook->description : null,
            'note' => self::AUDIOBOOK_EBOOK_NOTE,
            'link' => null,
            'candidates' => [],
        ];

        try {
            $made = $this->create($user, $fields);
        } catch (RequestRefused $e) {
            // The caller asked for this book already: the audiobook waits on that request.
            $own = $e->errorCode === 'already_requested' && isset($e->extra['request_id'])
                ? NovelRequest::whereKey((int) $e->extra['request_id'])->where('status', NovelRequest::STATUS_PENDING)->first()
                : null;
            if ($own === null) {
                throw $e;
            }
            $made = ['request' => $own, 'joined' => true];
        }

        // Quietly: binding it is not a change to the audiobook (no request is fulfilled by it).
        $audiobook->forceFill(['book_request_id' => (int) $made['request']->id])->saveQuietly();

        return $made;
    }

    /**
     * A BOOK request approved with $novelId: the audiobooks that waited on it
     * ("Ask for the ebook", createBookForAudiobook()) are matched to that
     * book (AudiobookMatcher::match()), unless the book has an audiobook
     * already: then, as an automatic match never links a second one, the
     * audiobook stays unmatched with that note for the owner to decide. A
     * refused match leaves it unmatched with the reason as its note. Every
     * one is released from the request (book_request_id cleared), also one
     * matched meanwhile (BookLibrary::import()'s re-check). Never throws:
     * the approval stands whatever happens here.
     */
    private function matchWaitingAudiobooks(NovelRequest $request, int $novelId): void
    {
        try {
            $waiting = Audiobook::where('book_request_id', $request->id)->get();
            foreach ($waiting as $audiobook) {
                try {
                    if ($audiobook->novel_id === null) {
                        $this->matchWaitingAudiobook($audiobook, $novelId);
                    }
                } catch (\Throwable $e) {
                    Log::warning("Request {$request->id}: audiobook {$audiobook->id} was not matched to book {$novelId}: " . $e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: its audiobooks were not matched to book {$novelId}: " . $e->getMessage());
        }
        static::releaseAudiobooks($request);
    }

    /** One audiobook of matchWaitingAudiobooks(). */
    private function matchWaitingAudiobook(Audiobook $audiobook, int $novelId): void
    {
        $matcher = app(\App\Audiobooks\AudiobookMatcher::class);
        // Why it was not linked, as its note. Only on one still waiting for the owner: an audiobook
        // the owner left standalone meanwhile keeps that choice (its status is not put back to unmatched).
        $leave = function (string $why) use ($audiobook): void {
            if ($audiobook->status === Audiobook::STATUS_UNMATCHED) {
                $audiobook->forceFill(['match_note' => $why])->saveQuietly();
            }
        };
        if (Audiobook::where('novel_id', $novelId)->whereKeyNot($audiobook->id)->exists()) {
            $leave(\App\Audiobooks\AudiobookMatcher::NOTE_ALREADY_LINKED);

            return;
        }
        if (($refused = $matcher->match($audiobook, $novelId)) !== null) {
            $leave($refused);
        }
    }

    /**
     * The audiobooks that waited on $request are no longer bound to it (it
     * was decided, cancelled or deleted): an unmatched one offers "Ask for
     * the ebook" again. Never throws.
     */
    private static function releaseAudiobooks(NovelRequest $request): void
    {
        try {
            // A plain update: releasing changes nothing else of the audiobook (no save hooks).
            Audiobook::withTrashed()->where('book_request_id', $request->id)->update(['book_request_id' => null]);
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: its audiobooks were not released: " . $e->getMessage());
        }
    }

    /**
     * The owner matched $audiobook to a book of the library by hand (the
     * match page, web or API) while it still waited on its "Ask for the
     * ebook" request (createBookForAudiobook()): nobody needs that ePub
     * any more, so the request is approved with the matched book, as the
     * owner's "use the library's book" does (approve() with novel_id: made
     * available, its readers told, the other audiobooks waiting on it
     * matched and released). Returns that request; null when there was
     * nothing to close. A request that is gone or no longer pending only
     * loses this audiobook's binding. Called only after a match to a book
     * (not standalone, not an automatic match). Never throws: the match
     * stands whatever happens here.
     */
    public function audiobookMatchedByHand(Audiobook $audiobook, User $admin): ?NovelRequest
    {
        $requestId = $audiobook->book_request_id;
        if ($requestId === null || $audiobook->novel_id === null) {
            return null;
        }

        try {
            $request = NovelRequest::find((int) $requestId);
            if ($request === null || !$request->isPending() || !$request->isUpload()) {
                // Quietly: releasing it changes nothing else of the audiobook (no save hooks).
                $audiobook->forceFill(['book_request_id' => null])->saveQuietly();

                return null;
            }

            return $this->approve($request, $admin, ['novel_id' => (int) $audiobook->novel_id])['request'];
        } catch (\Throwable $e) {
            // A RequestRefused included: the request stays as it was.
            Log::warning("Audiobook {$audiobook->id}: its ebook request {$requestId} was not closed after the match: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Discover's "Get audiobook" (the owner, Audiobooks kind): an audiobook
     * request for one product of Audible's catalogue (App\Audiobooks\
     * AudibleCatalogue::item(), read from Audible by its ASIN, never from
     * the page), made as a book result's audiobook is on the Requests page
     * (create(): the same refusals, joining, limit and notification), with
     * Audible's title, author, cover, description and release day (a day
     * still ahead makes it a pre-order) and its store page as the link (the
     * ASIN is in it). It goes on the wanted list, is searched and downloaded
     * like any audiobook request, and is fulfilled when its audiobook
     * arrives (audiobookArrived()). Audible lists it, so whether it exists
     * is never asked (known_to_exist).
     *
     * When the library has the BOOK of that title and author
     * (BookLibrary::existing()), the request is the one that book's "Ask for
     * the audiobook" makes (createAudiobookForBook(): bound to the book on
     * the wanted list, its audiobook linked to it on arrival), with
     * Audible's details kept.
     *
     * @param  array{title: string, author: ?string, cover_url: ?string, description: ?string, url: ?string, release_date: ?string}  $item
     * @return array{request: NovelRequest, joined: bool, book_id: ?int}
     *
     * @throws RequestRefused 409 in_library {audiobook_id, novel_id}, or as create() / createAudiobookForBook()
     */
    public function createAudiobookFromCatalogue(User $user, array $item): array
    {
        $fields = [
            'medium' => static::mediumFor(NovelRequest::MEDIUM_AUDIOBOOK, self::FORMAT_AUDIOBOOK),
            'title' => (string) $item['title'],
            'author' => isset($item['author']) && trim((string) $item['author']) !== '' ? (string) $item['author'] : null,
            'cover_url' => $item['cover_url'] ?? null,
            'description' => $item['description'] ?? null,
            'note' => null,
            'link' => $item['url'] ?? null,
            'candidates' => [],
            'release_date' => \App\Books\BookLookup::fullDate(isset($item['release_date']) ? (string) $item['release_date'] : null),
        ];
        // The audiobook in the library already: said as such (with its id), before anything is tied to a book.
        $this->refuseIfAudiobookInLibrary($fields);

        $book = \App\Books\BookLibrary::existing($fields['title'], $fields['author']);
        if ($book !== null) {
            $made = $this->createAudiobookForBook($user, $book, [
                'cover_url' => $fields['cover_url'],
                'description' => $fields['description'],
                'link' => $fields['link'],
                'release_date' => $fields['release_date'],
            ], true);

            return $made + ['book_id' => (int) $book->id];
        }

        return $this->create($user, $fields + ['known_to_exist' => true]) + ['book_id' => null];
    }

    /**
     * A book a reader uploaded (App\Books\BookUploads): a pending request of
     * medium 'book' whose parked file is set by the caller. Unlike a title
     * request it never joins another request or is refused by title: an
     * uploaded file's own title can be anything (a "dump" ePub), so only
     * the owner's match decides what it is. The pending limit still applies.
     *
     * @param  array{title: string, author: ?string, cover_url: ?string, description: ?string, upload_path: string, upload_meta: array}  $fields
     *
     * @throws RequestRefused 429 pending_limit, 503 busy
     */
    public function createUpload(User $user, array $fields, ?string $note): NovelRequest
    {
        $title = trim($fields['title']) !== '' ? trim($fields['title']) : 'Untitled book';
        $normalized = Discover::normalizeName($title) ?: 'untitled book';

        try {
            $request = Cache::lock(self::CREATE_LOCK, 10)->block(5, function () use ($user, $fields, $title, $normalized, $note) {
                $limit = static::maxPending();
                if (!$user->isAdmin() && $limit !== null
                    && NovelRequest::where('user_id', $user->id)->where('status', NovelRequest::STATUS_PENDING)->where('medium', Novel::MEDIUM_BOOK)->whereNotNull('upload_path')->count() >= static::maxPendingUploads()) {
                    throw new RequestRefused(429, 'You have ' . static::maxPendingUploads() . ' books waiting for the owner already. Wait for some to be added, or cancel one.', 'pending_limit', ['limit' => static::maxPendingUploads()]);
                }

                return NovelRequest::create([
                    'user_id' => (int) $user->id,
                    'medium' => Novel::MEDIUM_BOOK,
                    'title' => mb_substr($title, 0, 255),
                    'normalized_title' => mb_substr($normalized, 0, 255),
                    'author' => $fields['author'] !== null ? (mb_substr(trim($fields['author']), 0, 255) ?: null) : null,
                    'cover_url' => $fields['cover_url'],
                    'description' => $fields['description'],
                    'note' => static::clean($note),
                    'link' => null,
                    'status' => NovelRequest::STATUS_PENDING,
                    'candidates' => [],
                    'upload_path' => $fields['upload_path'],
                    'upload_meta' => $fields['upload_meta'],
                ]);
            });
        } catch (LockTimeoutException) {
            throw new RequestRefused(503, self::BUSY, 'busy');
        }

        static::forgetPendingCount();
        $this->notify(fn() => $this->notifier->created($request), $request);

        return $request;
    }

    /**
     * Mark an approved request whose series is readable now as available
     * (a book is complete the moment it is added), telling the requester.
     */
    public function markAvailableNow(NovelRequest $request): void
    {
        $updated = NovelRequest::whereKey($request->id)
            ->where('status', NovelRequest::STATUS_APPROVED)
            ->whereNull('available_at')
            ->update(['available_at' => now()]);
        if ($updated === 1) {
            $this->becameAvailable($request);
        }
    }

    /**
     * The one way a title request is made. An audiobook must exist
     * (refuseIfNoAudiobook()) unless $fields say known_to_exist (never
     * stored), or it is not out yet (comesOutLater(): it is held until its
     * day anyway, and Audible may not list it before).
     *
     * Also never stored, the owner's Add only: same_author_only (an open
     * request whose author contradicts this one's is another book: neither
     * joined nor in the way), search_at and bulk (NovelRequest::$searchAt,
     * $bulk), and library_index (a closure giving Discover::libraryIndex(),
     * read once for many books).
     *
     * @return array{request: NovelRequest, joined: bool}
     *
     * @throws RequestRefused 422 invalid_title, 422 no_audiobook (an audiobook nobody made), 409 in_library,
     *         409 already_requested, 429 pending_limit, 503 busy
     */
    private function create(User $user, array $fields): array
    {
        $fields['title'] = trim((string) $fields['title']);
        $fields['note'] = static::clean($fields['note'] ?? null);
        $fields['link'] = static::clean($fields['link'] ?? null);
        $normalized = Discover::normalizeName($fields['title']);
        if ($normalized === '') {
            throw new RequestRefused(422, 'Give the title of the series.', 'invalid_title');
        }
        // Before the lock: it asks Audible.
        if ($fields['medium'] === NovelRequest::MEDIUM_AUDIOBOOK && empty($fields['known_to_exist'])
            && !static::comesOutLater($fields['release_date'] ?? null)) {
            $this->refuseIfNoAudiobook($fields, $normalized);
        }

        try {
            $made = Cache::lock(self::CREATE_LOCK, 10)->block(5, function () use ($user, $fields, $normalized) {
                $open = static::openRequests($normalized, $fields['medium'])->orderBy('id')->get();
                if (!empty($fields['same_author_only'])) {
                    $open = $open->filter(fn(NovelRequest $r) => $this->sameAuthor($r, $fields['author']))->values();
                }
                // Approving adds the series at once, but until a chapter is
                // downloaded the request is the useful thing to join.
                $downloading = $open->contains(fn(NovelRequest $r) => $r->displayStatus() === NovelRequest::STATUS_APPROVED);
                if ($fields['medium'] === NovelRequest::MEDIUM_AUDIOBOOK) {
                    $this->refuseIfAudiobookInLibrary($fields);
                } elseif (!$downloading) {
                    $this->refuseIfInLibrary($fields);
                }
                $joined = $this->joinIfRequested($user, $open);
                if ($joined !== null) {
                    return ['request' => $joined, 'joined' => true];
                }

                // A title not out yet (Coming soon) never counts towards the
                // limit: a new one is never refused for it (its day known
                // now and ahead), and the reader's own count leaves out the
                // pending ones whose day is still ahead (countsTowardsLimit()).
                $limit = static::maxPending();
                if (!$user->isAdmin() && $limit !== null && !static::comesOutLater($fields['release_date'] ?? null)
                    && static::countsTowardsLimit(NovelRequest::where('user_id', $user->id))->count() >= $limit) {
                    throw new RequestRefused(429, 'You have ' . $limit . ' requests waiting already. Wait for the owner to decide on one, or cancel one.', 'pending_limit', ['limit' => $limit]);
                }

                $request = new NovelRequest([
                    'user_id' => (int) $user->id,
                    'medium' => $fields['medium'],
                    'title' => mb_substr($fields['title'], 0, 255),
                    'normalized_title' => mb_substr($normalized, 0, 255),
                    'author' => $fields['author'] !== null ? mb_substr(trim((string) $fields['author']), 0, 255) ?: null : null,
                    'cover_url' => $fields['cover_url'],
                    'description' => $fields['description'],
                    'note' => $fields['note'],
                    'link' => $fields['link'],
                    'status' => NovelRequest::STATUS_PENDING,
                    'candidates' => $fields['candidates'],
                    'release_date' => $fields['release_date'] ?? null,
                ]);
                // A book's "Ask for the audiobook": its wanted row is bound to that book (the created hook).
                $request->wantedBookId = isset($fields['wanted_book_id']) ? (int) $fields['wanted_book_id'] : null;
                // One of many added together: its first search waits for its turn (the created hook).
                $request->searchAt = $fields['search_at'] ?? null;
                $request->bulk = !empty($fields['bulk']);
                $request->save();

                return ['joined' => false, 'request' => $request];
            });
        } catch (LockTimeoutException) {
            throw new RequestRefused(503, self::BUSY, 'busy');
        }

        if ($made['joined']) {
            // The owner already knows of this request: nothing to announce or rank.
            return $made;
        }

        $request = $made['request'];
        static::forgetPendingCount();
        $this->notify(fn() => $this->notifier->created($request), $request);

        if (!empty($fields['from_browse']) && !in_array($request->medium, [Novel::MEDIUM_BOOK, Novel::MEDIUM_COMIC, NovelRequest::MEDIUM_AUDIOBOOK], true)) {
            // (A book, or its audiobook, has one source, the catalogue: nothing more to find.)
            // One candidate so far: the other sources first, then the ranking.
            $this->queueFindCandidates($request, (array) ($fields['alt_titles'] ?? []));
        } elseif ($request->medium === Novel::MEDIUM_MANGA && $request->candidateList() !== []) {
            $this->queueRanking($request);
        } elseif ($request->medium === Novel::MEDIUM_COMIC && \App\Comics\SuwayomiComicFinder::enabled()) {
            // Look it up on the Suwayomi comic sources; a clear match is
            // added and downloaded (FindRequestCandidates → findComic()).
            $this->queueFindCandidates($request);
        }

        return $made;
    }

    /**
     * The open requests (pending or approved) for a work.
     *
     * @return \Illuminate\Database\Eloquent\Builder<NovelRequest>
     */
    private static function openRequests(string $normalized, string $medium): \Illuminate\Database\Eloquent\Builder
    {
        return NovelRequest::where('normalized_title', $normalized)
            ->where('medium', $medium)
            ->whereIn('status', NovelRequest::OPEN_STATUSES);
    }

    /**
     * May this request be for a book by $author? (OwnerAdd::isBy(); an
     * unknown author on either side: yes.) Under either of the author's
     * names, the library's or Hardcover's (namesOf()).
     */
    private function sameAuthor(NovelRequest $request, ?string $author): bool
    {
        return OwnerAdd::isBy($request->author, $author !== null ? $this->namesOf($author) : []);
    }

    /**
     * An author's name, and the other one when Hardcover knows them under
     * another than the library does ("Cixin Liu" for the library's "Liu
     * Cixin": AuthorCatalogue::otherNames(), read once). A book asked for
     * under one name is the library's book under the other.
     *
     * @return list<string>
     */
    private function namesOf(string $author): array
    {
        $this->otherNames ??= AuthorCatalogue::otherNames();

        return [$author, ...($this->otherNames[BookAuthorCatalogue::keyOf($author)] ?? [])];
    }

    /**
     * An audiobook that does not exist (AudiobookExistence) cannot be asked
     * for, by anybody. One in the library is said to be there first, and a
     * title with an open request is let through: the caller joins it, or is
     * told it is theirs (create()). Never called for a title not out yet.
     *
     * @throws RequestRefused 409 in_library, 422 no_audiobook
     */
    private function refuseIfNoAudiobook(array $fields, string $normalized): void
    {
        $this->refuseIfAudiobookInLibrary($fields);
        if (static::openRequests($normalized, $fields['medium'])->exists()) {
            return;
        }
        $author = $fields['author'] ?? null;
        if (app(AudiobookExistence::class)->exists($fields['title'], $author) === false) {
            throw new RequestRefused(422, AudiobookExistence::refusal($fields['title'], $author), 'no_audiobook');
        }
    }

    /** @throws RequestRefused 409 in_library */
    private function refuseIfInLibrary(array $fields): void
    {
        $match = $this->libraryMatch($fields, (string) $fields['medium'], isset($fields['library_index']) ? ($fields['library_index'])() : null);

        if ($match !== null) {
            $novel = Novel::find($match['id']);
            throw new RequestRefused(409, $novel !== null ? DuplicateSeries::message($novel) : 'This series is already in the library.', 'in_library', ['novel_id' => (int) $match['id']]);
        }
    }

    /**
     * The library series a request's work is, in $medium: one of its
     * candidates (same source page, else same title), else its title
     * (DuplicateSeries; a book also across a trailing series note, when the
     * request's author does not contradict the book's); null when the
     * library does not have it.
     *
     * Among books a candidate counts only when its title can be the
     * requested one (DuplicateSeries::sameBookTitle()): a catalogue asked for
     * a title it does not have answers with the author's other books. The
     * other media keep every candidate, since a series is often listed under
     * a translated title.
     *
     * @return ?array{id: int, by: string}
     */
    private function libraryMatch(array $fields, string $medium, ?array $library = null): ?array
    {
        $library ??= $this->discover->libraryIndex();
        $author = isset($fields['author']) && trim((string) $fields['author']) !== '' ? (string) $fields['author'] : null;
        // Under the name given, then under the author's other one (namesOf()): the library may spell them as Hardcover does not.
        foreach ($author !== null && $medium === Novel::MEDIUM_BOOK ? $this->namesOf($author) : [$author] as $name) {
            foreach ((array) ($fields['candidates'] ?? []) as $candidate) {
                if ($medium === Novel::MEDIUM_BOOK
                    && !DuplicateSeries::sameBookTitle((string) $fields['title'], (string) $candidate['title'], isset($candidate['series']) ? (string) $candidate['series'] : null)) {
                    continue;
                }
                $match = $this->discover->libraryMatch(['name' => $candidate['title'], 'url' => $candidate['url'], 'author' => $name], $library, $medium);
                if ($match !== null) {
                    return $match;
                }
            }
            $match = app(DuplicateSeries::class)->match($library, $medium, [(string) $fields['title']], null, $name);
            if ($match !== null) {
                return $match;
            }
        }

        return null;
    }

    /**
     * The book of the library an audiobook request's title is (the matching
     * a book request uses), or null: its wanted row and its audiobook are
     * linked to that book (App\Downloads\WantedList).
     */
    public function libraryBookFor(NovelRequest $request): ?int
    {
        $match = $this->libraryMatch(['title' => (string) $request->title, 'author' => $request->author, 'candidates' => $request->candidateList()], Novel::MEDIUM_BOOK);

        return $match !== null ? (int) $match['id'] : null;
    }

    /**
     * The library's book each of these requests already names: only for a
     * pending book asked for by title (NovelRequest::isWantedBook(): no ePub
     * yet), matched as a new request is (libraryMatch(): the same title, a
     * trailing series note apart) and only when the authors do not
     * contradict (App\Books\AuthorNames::compatible()), since a title alone
     * can be two books. One library query for the whole page; none when no
     * request qualifies. The owner's request list and a request's own page
     * say "Already in the library" from it.
     *
     * @param  iterable<NovelRequest>  $requests
     * @return array<int, int>  request id => novel id
     */
    public function libraryBooksFor(iterable $requests): array
    {
        $wanted = [];
        foreach ($requests as $request) {
            if ($request->isPending() && $request->isWantedBook()) {
                $wanted[] = $request;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $library = $this->discover->libraryIndex();
        $found = [];
        foreach ($wanted as $request) {
            $match = $this->libraryMatch(['title' => (string) $request->title, 'author' => $request->author, 'candidates' => $request->candidateList()], Novel::MEDIUM_BOOK, $library);
            $book = $match !== null ? ($library['books'][(int) $match['id']] ?? null) : null;
            if ($book !== null && \App\Books\AuthorNames::compatible($request->author, $book['author'])) {
                $found[(int) $request->id] = (int) $match['id'];
            }
        }

        return $found;
    }

    /**
     * The library's audiobook each of these pending audiobook requests
     * already is: the "Asked for" tab's "Already in the library" (Manage
     * audiobooks) and every automatic fulfilment (fulfilFromLibrary(),
     * audiobookArrived()) read it, so the rule lives here only.
     *
     * A match is an audiobook whose title, or original_title (the files'
     * long form), equals the request's title with its series note taken off
     * (App\Books\TitleNaming::split(): "ReDawn (Skyward Flight: Novella 2)"
     * is "ReDawn"; the title as asked counts too), compared with
     * TitleNaming::titleKey(), and whose author (its book's, else its own:
     * audiobookAuthor()) does not contradict the request's
     * (AuthorNames::compatible()). An audiobook of the book the request is
     * tied to (its novel_id, else its wanted row's) is a match too.
     *
     * sure: exactly one audiobook matches by title, and both the request
     * and that audiobook name an author (compatible ones): only then is a
     * request fulfilled without the owner (the book-tied match alone, a
     * request without an author, or two audiobooks of the title leave it to
     * the owner's "mark ready").
     *
     * Two queries for any number of requests (their wanted rows, the
     * library); none when no request qualifies.
     *
     * @param  iterable<NovelRequest>  $requests
     * @return array<int, array{audiobook: Audiobook, sure: bool}>  request id => the audiobook to offer
     */
    public function libraryAudiobooksFor(iterable $requests): array
    {
        $wanted = [];
        foreach ($requests as $request) {
            if ($request->isAudiobook() && $request->isPending()) {
                $wanted[(int) $request->id] = $request;
            }
        }
        if ($wanted === []) {
            return [];
        }

        // The book each request is tied to: its own, else its wanted row's.
        $boundBooks = \App\DownloadWanted::where('kind', \App\DownloadGrab::KIND_AUDIOBOOK)
            ->whereIn('novel_request_id', array_keys($wanted))->whereNotNull('novel_id')
            ->pluck('novel_id', 'novel_request_id')->all();

        // The library once, keyed by title (own and original), its book's author beside it.
        $byTitle = [];
        $byBook = [];
        // Not one in another language: it answers no request.
        $rows = \App\Audiobooks\AudiobookLanguage::inLibraryLanguage(Audiobook::query())
            ->leftJoin('novels', 'novels.id', '=', 'audiobooks.novel_id')
            ->orderBy('audiobooks.id')
            ->get(['audiobooks.*', 'novels.author as novel_author']);
        foreach ($rows as $audiobook) {
            foreach (array_unique([
                \App\Books\TitleNaming::titleKey((string) $audiobook->title),
                \App\Books\TitleNaming::titleKey((string) $audiobook->original_title),
            ]) as $key) {
                if ($key !== '') {
                    $byTitle[$key][] = $audiobook;
                }
            }
            if ($audiobook->novel_id !== null) {
                $byBook[(int) $audiobook->novel_id][] = $audiobook;
            }
        }

        $found = [];
        foreach ($wanted as $id => $request) {
            $titleMatches = [];
            foreach (static::requestTitleKeys((string) $request->title) as $key) {
                foreach ($byTitle[$key] ?? [] as $audiobook) {
                    $author = static::audiobookAuthor($audiobook->author, $audiobook->novel_author);
                    if (\App\Books\AuthorNames::compatible($request->author, $author)) {
                        $titleMatches[(int) $audiobook->id] = [$audiobook, $author];
                    }
                }
            }
            $bookId = $request->novel_id ?? ($boundBooks[$id] ?? null);
            $offer = $titleMatches !== [] ? reset($titleMatches)[0] : ($bookId !== null ? ($byBook[(int) $bookId][0] ?? null) : null);
            if ($offer === null) {
                continue;
            }
            $sure = count($titleMatches) === 1
                && \App\Books\AuthorNames::people((string) $request->author) !== []
                && \App\Books\AuthorNames::people((string) reset($titleMatches)[1]) !== [];
            $found[$id] = ['audiobook' => $offer, 'sure' => $sure];
        }

        return $found;
    }

    /**
     * An audiobook request's title as libraryAudiobooksFor() compares it:
     * as asked, and with its series note taken off (TitleNaming::split()).
     *
     * @return list<string>  TitleNaming::titleKey()s, none empty
     */
    private static function requestTitleKeys(string $title): array
    {
        return array_values(array_unique(array_filter([
            \App\Books\TitleNaming::titleKey($title),
            \App\Books\TitleNaming::titleKey(\App\Books\TitleNaming::split($title)['title']),
        ], fn(string $key) => $key !== '')));
    }

    /**
     * The sweep: every pending audiobook request whose audiobook the library
     * already has, surely (libraryAudiobooksFor()'s sure), is fulfilled with
     * it (audiobookArrived(): approved, available, its readers told once).
     * Run at the end of every `audiobooks:scan`, so a request is closed even
     * when nothing new arrives for it. Returns how many were fulfilled.
     */
    public function fulfilFromLibrary(): int
    {
        $pending = NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)
            ->where('status', NovelRequest::STATUS_PENDING)->orderBy('id')->get();
        $count = 0;
        foreach ($this->libraryAudiobooksFor($pending) as $requestId => $match) {
            if ($match['sure']) {
                $count += $this->audiobookArrived($match['audiobook'], $requestId);
            }
        }

        return $count;
    }

    /**
     * The pending audiobook requests whose sure match (libraryAudiobooksFor())
     * is this audiobook. The library is read only when a request's title
     * could be this audiobook's.
     *
     * @return list<int>  request ids
     */
    private function requestsSurelyFor(Audiobook $audiobook): array
    {
        $keys = array_filter([
            \App\Books\TitleNaming::titleKey((string) $audiobook->title),
            \App\Books\TitleNaming::titleKey((string) $audiobook->original_title),
        ], fn(string $key) => $key !== '');
        $candidates = NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)
            ->where('status', NovelRequest::STATUS_PENDING)->orderBy('id')->get()
            ->filter(fn(NovelRequest $r) => array_intersect(static::requestTitleKeys((string) $r->title), $keys) !== []);
        if ($candidates->isEmpty()) {
            return [];
        }

        $ids = [];
        foreach ($this->libraryAudiobooksFor($candidates) as $requestId => $match) {
            if ($match['sure'] && (int) $match['audiobook']->id === (int) $audiobook->id) {
                $ids[] = (int) $requestId;
            }
        }

        return $ids;
    }

    /**
     * Every audiobook of the library (not removed) by normalised title
     * (Discover::normalizeName()): its own title, its original_title (the
     * files' long form before the library's naming: a request for
     * "Evershore: Skyward Flight: Novella 3" still finds "Evershore") and,
     * when it is matched, its book's name; every audiobook of a title, the oldest first, each
     * with its author (its book's, else its own: audiobookAuthor(), what
     * audiobookFor() compares). One statement.
     *
     * @return array<string, list<array{id: int, author: ?string}>>  normalised title => audiobooks
     */
    public static function audiobookIndex(): array
    {
        $index = [];
        // Not one in another language (App\Audiobooks\AudiobookLanguage): the work is not in the library yet.
        $rows = \App\Audiobooks\AudiobookLanguage::inLibraryLanguage(Audiobook::query())
            ->leftJoin('novels', 'novels.id', '=', 'audiobooks.novel_id')
            ->orderBy('audiobooks.id')
            ->get(['audiobooks.id', 'audiobooks.title', 'audiobooks.original_title', 'audiobooks.author', 'novels.name as novel_name', 'novels.author as novel_author']);
        foreach ($rows as $row) {
            $entry = ['id' => (int) $row->id, 'author' => static::audiobookAuthor($row->author, $row->novel_author)];
            $keys = [Discover::normalizeName((string) $row->title), Discover::normalizeName((string) $row->original_title), Discover::normalizeName((string) $row->novel_name)];
            foreach (array_unique($keys) as $key) {
                if ($key !== '') {
                    $index[$key][] = $entry;
                }
            }
        }

        return $index;
    }

    /**
     * The audiobook of $index (audiobookIndex()) a work of this normalised
     * title by $author is: the oldest of that title whose author does not
     * contradict $author (App\Books\AuthorNames::compatible(): an unknown
     * author on either side never does). Null when none.
     */
    public static function audiobookFor(array $index, string $normalizedTitle, ?string $author): ?int
    {
        foreach ($index[$normalizedTitle] ?? [] as $entry) {
            if (\App\Books\AuthorNames::compatible($author, $entry['author'])) {
                return (int) $entry['id'];
            }
        }

        return null;
    }

    /**
     * An audiobook's author for matching: its book's when it is matched to
     * one (the book's is the vetted one; tags often name a narrator or
     * nothing useful), else its own (tags), as Audiobook::displayAuthor()
     * shows it; null when neither names one.
     */
    public static function audiobookAuthor(?string $own, ?string $book): ?string
    {
        foreach ([$book, $own] as $author) {
            if (trim((string) $author) !== '') {
                return trim((string) $author);
            }
        }

        return null;
    }

    /**
     * The audiobook of the library an audiobook request's work already is,
     * or null: one of the same normalised title (its own, or its book's
     * name), else the audiobook of the library book that matches the title
     * (as a book request is matched). Matched by title, so the audiobook's
     * author (its book's, else its own) must not contradict the request's
     * (audiobookFor()): the same title by another author is another book.
     */
    public function audiobookInLibrary(array $fields): ?Audiobook
    {
        $author = isset($fields['author']) ? (string) $fields['author'] : null;
        $id = static::audiobookFor(static::audiobookIndex(), Discover::normalizeName((string) $fields['title']), $author);
        if ($id === null && ($book = $this->libraryMatch($fields, Novel::MEDIUM_BOOK)) !== null) {
            $id = AudiobookLibrary::novelMap()[(int) $book['id']]['id'] ?? null;
            if ($id !== null) {
                $audiobook = Audiobook::with('novel')->find($id);
                if ($audiobook === null || \App\Audiobooks\AudiobookLanguage::isForeign($audiobook) || !\App\Books\AuthorNames::compatible($author, static::audiobookAuthor($audiobook->author, $audiobook->novel?->author))) {
                    $id = null;
                }
            }
        }

        return $id !== null ? Audiobook::find($id) : null;
    }

    /** @throws RequestRefused 409 in_library {audiobook_id, novel_id} */
    private function refuseIfAudiobookInLibrary(array $fields): void
    {
        $audiobook = $this->audiobookInLibrary($fields);
        if ($audiobook !== null) {
            throw new RequestRefused(409, "The audiobook of \u{201C}{$fields['title']}\u{201D} is already in the library.", 'in_library', [
                'audiobook_id' => (int) $audiobook->id,
                'novel_id' => $audiobook->novel_id !== null ? (int) $audiobook->novel_id : null,
            ]);
        }
    }

    /**
     * The open requests for this work ($open: pending or approved, oldest
     * first), if any, decide what asking for it does:
     *   - already available (approved, a chapter downloaded) → 409 in_library;
     *   - the caller's own → 409 already_requested (by_me);
     *   - someone else's → the caller joins it (again, harmlessly, when they
     *     already follow it): returned.
     * Null when nobody has asked for it (a new request is made).
     *
     * @throws RequestRefused
     */
    private function joinIfRequested(User $user, \Illuminate\Support\Collection $open): ?NovelRequest
    {
        if ($open->isEmpty()) {
            return null;
        }

        $available = $open->first(fn(NovelRequest $r) => $r->displayStatus() === NovelRequest::STATUS_AVAILABLE);
        if ($available !== null && $available->isAudiobook()) {
            throw new RequestRefused(409, "The audiobook of \u{201C}{$available->title}\u{201D} is already in the library.", 'in_library', [
                'audiobook_id' => $available->audiobook_id !== null ? (int) $available->audiobook_id : null,
                'novel_id' => $available->novel_id !== null ? (int) $available->novel_id : null,
            ]);
        }
        if ($available !== null) {
            $novel = $available->novel_id !== null ? Novel::find($available->novel_id) : null;
            throw new RequestRefused(409, $novel !== null ? DuplicateSeries::message($novel) : 'This series is already in the library.', 'in_library', ['novel_id' => $available->novel_id !== null ? (int) $available->novel_id : null]);
        }

        $mine = $open->first(fn(NovelRequest $r) => (int) $r->user_id === (int) $user->id);
        if ($mine !== null) {
            $state = $mine->isPending() ? 'waiting for a decision' : 'already approved';
            throw new RequestRefused(409, "You have already requested this ({$state}).", 'already_requested', [
                'by_me' => true,
                'status' => $mine->displayStatus(),
                'request_id' => (int) $mine->id,
            ]);
        }

        // Joining is idempotent: one already followed is answered as joined again.
        $followed = NovelRequestFollower::whereIn('novel_request_id', $open->pluck('id'))->where('user_id', (int) $user->id)->value('novel_request_id');
        if ($followed !== null) {
            return $open->first(fn(NovelRequest $r) => (int) $r->id === (int) $followed);
        }

        $request = $open->first();
        NovelRequestFollower::insertOrIgnore([
            'novel_request_id' => (int) $request->id,
            'user_id' => (int) $user->id,
            'created_at' => now(),
        ]);

        return $request;
    }

    /**
     * A reader stops following a request they joined. True when they were
     * following it.
     */
    public function leave(NovelRequest $request, User $user): bool
    {
        RequestCategories::forgetReader((int) $request->id, (int) $user->id);

        return NovelRequestFollower::where('novel_request_id', $request->id)->where('user_id', (int) $user->id)->delete() > 0;
    }

    /**
     * The requester cancels their pending request: deleted, unless others
     * joined it — then the oldest follower becomes the requester and the
     * request stays (one follower fewer). True when it was handed over.
     * Deleted, it releases the audiobooks that waited on it (delete());
     * handed over, they keep waiting on it.
     *
     * @throws RequestRefused 503 busy
     */
    public function cancel(NovelRequest $request): bool
    {
        try {
            $handedOver = Cache::lock(self::CREATE_LOCK, 10)->block(5, function () use ($request) {
                $next = NovelRequestFollower::where('novel_request_id', $request->id)->orderBy('created_at')->orderBy('id')->first();
                if ($next === null) {
                    return false;
                }
                // The leaving requester's chosen categories go with them.
                RequestCategories::forgetReader((int) $request->id, (int) $request->user_id);
                $request->forceFill(['user_id' => (int) $next->user_id])->save();
                $next->delete();

                return true;
            });
        } catch (LockTimeoutException) {
            throw new RequestRefused(503, self::BUSY, 'busy');
        }

        if (!$handedOver) {
            $this->delete($request);
        }

        return $handedOver;
    }

    /**
     * Approve a pending request: add the series and start downloading.
     * $data: candidate (index into the shortlist), force, url + title (an
     * admin-supplied source), novel_id (a series the admin added). An
     * audiobook request only takes audiobook_id (an audiobook of the
     * library: it is fulfilled with it, audiobookArrived()); novel is then
     * its book, or null for a standalone audiobook.
     *
     * @return array{request: NovelRequest, novel: ?Novel, created: bool}
     *
     * @throws RequestRefused
     */
    public function approve(NovelRequest $request, User $admin, array $data): array
    {
        if (!$request->isPending()) {
            throw new RequestRefused(409, 'Only a pending request can be approved.', 'not_pending', ['status' => $request->displayStatus()]);
        }

        // An audiobook arrives by itself (a download, the audiobooks inbox, a
        // reader's upload) and fulfils its request; the owner may also point
        // it at an audiobook already in the library.
        if ($request->isAudiobook()) {
            if (!isset($data['audiobook_id'])) {
                throw new RequestRefused(422, 'A requested audiobook is added when it is downloaded or dropped into the audiobooks inbox, or approve it with an audiobook already in the library.', 'audiobook_inbox', [
                    'manage_url' => route('audiobooks.manage', ['request' => $request->id], false),
                ]);
            }
            $audiobook = Audiobook::find((int) $data['audiobook_id']);
            if ($audiobook === null) {
                throw new RequestRefused(422, 'That audiobook is not in the library.', 'unknown_audiobook');
            }
            if (\App\Audiobooks\AudiobookLanguage::isForeign($audiobook)) {
                throw new RequestRefused(422, 'That audiobook is in ' . \App\Audiobooks\AudiobookLanguage::name($audiobook->language) . ': it does not answer this request.', 'unknown_audiobook');
            }
            $this->audiobookArrived($audiobook, (int) $request->id, $admin);
            $fresh = $request->fresh() ?? $request;
            if ($fresh->isPending()) {
                // audiobookArrived() logged why (it never throws).
                throw new RequestRefused(503, 'The request could not be approved right now. Try again in a moment.', 'busy');
            }

            return ['request' => $fresh, 'novel' => $fresh->novel_id !== null ? Novel::find($fresh->novel_id) : null, 'created' => false];
        }

        // An uploaded book is added from its file, on its review page (App\Books\BookUploads).
        if ($request->isUpload() && !isset($data['novel_id'])) {
            throw new RequestRefused(422, $request->isWanted()
                ? 'A requested book is added by uploading its ePub on its review page.'
                : 'An uploaded book is matched and added on its review page.', 'review_upload', [
                'review_url' => route('books.review', $request->id, false),
            ]);
        }

        // A comic arrives through the comics inbox (a download or a drop-in),
        // which approves its request; the owner may also point it at a comic
        // series already in the library (novel_id), or add it from a
        // Suwayomi comic source (a url, or a candidate, on the server).
        if ($request->isComic() && !isset($data['novel_id'])
            && \App\Sources\SuwayomiSource::mangaId(isset($data['url'])
                ? (string) $data['url']
                : (string) ($request->candidateList()[(int) ($data['candidate'] ?? 0)]['url'] ?? '')) === null) {
            throw new RequestRefused(422, 'A requested comic is added when it is downloaded or dropped into the comics inbox, or approve it with a comic series already in the library.', 'comic_import', [
                'manage_url' => route('comics.manage', [], false),
            ]);
        }

        if (isset($data['novel_id'])) {
            $novel = Novel::find((int) $data['novel_id']);
            if ($novel === null) {
                throw new RequestRefused(422, 'That series is not in the library.', 'unknown_novel');
            }

            $request = $this->markApproved($request, $admin, $novel);
            if ($request->isUpload() && $novel->isBook()) {
                // A book is complete the moment it is there: its readers are told now.
                $this->markAvailableNow($request);
                $request = $request->refresh();
            }
            if ($request->isUpload()) {
                // "Ask for the ebook": the audiobooks waiting on this book are matched to it (never fails the approval).
                $this->matchWaitingAudiobooks($request, (int) $novel->id);
            }

            return ['request' => $request, 'novel' => $novel, 'created' => false];
        }

        if (isset($data['url'])) {
            $title = trim((string) ($data['title'] ?? '')) ?: (string) $request->title;
            $url = (string) $data['url'];
        } else {
            $candidates = $request->candidateList();
            if ($candidates === []) {
                throw new RequestRefused(422, 'This request has no source to add it from. Send the url of the series (and a title), or the novel_id of a series you added yourself.', 'needs_source');
            }
            $index = (int) ($data['candidate'] ?? 0);
            if (!isset($candidates[$index])) {
                throw new RequestRefused(422, 'There is no candidate ' . $index . ' on this request.', 'unknown_candidate');
            }
            $title = trim((string) ($candidates[$index]['title'] ?? '')) ?: (string) $request->title;
            $url = (string) $candidates[$index]['url'];
        }

        try {
            $outcome = app(AddSeries::class)->add($title, $url, (bool) ($data['force'] ?? false));
        } catch (LockTimeoutException) {
            throw new RequestRefused(503, \App\Http\Controllers\Api\V1\AddNovelController::LOCK_BUSY, 'busy');
        }

        if ($outcome['result'] === AddSeries::DUPLICATE) {
            throw new RequestRefused(409, DuplicateSeries::message($outcome['novel']), 'duplicate', [
                'duplicate' => DuplicateSeries::describe($outcome['novel']),
            ]);
        }

        $novel = $outcome['novel'];
        $created = $outcome['result'] === AddSeries::CREATED;
        $request = $this->markApproved($request, $admin, $novel);

        if ($created) {
            // The chapter list, then a first download (as "check for new chapters").
            try {
                app(NovelCheck::class)->start($novel);
            } catch (\Throwable $e) {
                Log::warning("Request {$request->id}: the chapter check for novel {$novel->id} did not start: " . $e->getMessage());
            }
        }

        return ['request' => $request, 'novel' => $novel, 'created' => $created];
    }

    private function markApproved(NovelRequest $request, User $admin, Novel $novel): NovelRequest
    {
        $request->forceFill([
            'status' => NovelRequest::STATUS_APPROVED,
            'novel_id' => (int) $novel->id,
            'decided_by' => (int) $admin->id,
            'decided_at' => now(),
            'decline_reason' => null,
        ])->save();
        static::forgetPendingCount();

        $this->notify(fn() => $this->notifier->approved($request), $request);

        return $request;
    }

    /** @throws RequestRefused */
    public function decline(NovelRequest $request, User $admin, ?string $reason): NovelRequest
    {
        if (!$request->isPending()) {
            throw new RequestRefused(409, 'Only a pending request can be declined.', 'not_pending', ['status' => $request->displayStatus()]);
        }

        $request->forceFill([
            'status' => NovelRequest::STATUS_DECLINED,
            'decided_by' => (int) $admin->id,
            'decided_at' => now(),
            'decline_reason' => static::clean($reason),
        ])->save();
        static::forgetPendingCount();
        // The audiobooks waiting on it offer "Ask for the ebook" again.
        static::releaseAudiobooks($request);
        // A declined audiobook request is no longer looked for.
        if ($request->isAudiobook()) {
            \App\Downloads\WantedList::dropRequest($request);
        }
        // A declined upload's parked file is not kept.
        if ($request->isUpload()) {
            \App\Books\BookUploads::discard($request);
            $request->forceFill(['upload_path' => null])->saveQuietly();
        }

        $this->notify(fn() => $this->notifier->declined($request), $request);

        return $request;
    }

    /**
     * Remove a request, its feed items and its followers; the audiobooks
     * that waited on it ("Ask for the ebook") are released.
     */
    public function delete(NovelRequest $request): void
    {
        static::releaseAudiobooks($request);
        RequestNotification::where('novel_request_id', $request->id)->delete();
        NovelRequestFollower::where('novel_request_id', $request->id)->delete();
        RequestCategories::forgetRequest((int) $request->id);
        $request->delete();
        static::forgetPendingCount();
    }

    /**
     * Re-evaluate a manga shortlist in the background, on the `commands`
     * queue (as AddSeries queues novel:metadata): ranking makes one slow
     * source call per candidate and can take minutes, which must not hold a
     * web worker after the response. The job records its own failures; on
     * the sync queue it runs here, and nothing it throws fails the request.
     */
    public function queueRanking(NovelRequest $request): void
    {
        try {
            Bus::dispatch((new RankRequestCandidates((int) $request->id))->onQueue('commands'));
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: ranking not queued: " . $e->getMessage());
        }
    }

    /**
     * Fill a request made from the Discover shelf with the other sources'
     * hits for its title, then rank it (FindRequestCandidates), on the
     * `commands` queue. Asking every source takes up to a minute, so on the
     * sync queue (local development) it runs after the response rather than
     * holding the reader's POST. Nothing it throws fails the request.
     */
    public function queueFindCandidates(NovelRequest $request, array $altTitles = []): void
    {
        try {
            $job = new FindRequestCandidates((int) $request->id, array_values($altTitles));
            if (config('queue.default') === 'sync') {
                Bus::dispatchAfterResponse($job);
            } else {
                Bus::dispatch($job->onQueue('commands'));
            }
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: finding candidates not queued: " . $e->getMessage());
        }
    }

    /**
     * A pending comic request looked up on the Suwayomi comic sources
     * (App\Comics\SuwayomiComicFinder): the matches not yet on it are added
     * to its candidates, and with novarr.suwayomi.comic_auto_add a clear
     * match is approved on the owner's behalf: the series is added as a
     * comic and its issues start downloading (approve()), never while the
     * request is not out yet (NovelRequest::isUnreleased(), its release day
     * looked up first when it never was: ReleaseDates). Returns the
     * approval's outcome, or null when nothing was added. Nothing it meets
     * is thrown: a failure is logged and the request stays pending (the
     * Usenet / torrent wanted list keeps looking).
     *
     * @return ?array{request: NovelRequest, novel: Novel, created: bool}
     */
    public function findComic(NovelRequest $request): ?array
    {
        if (!$request->isComic() || !$request->isPending() || !\App\Comics\SuwayomiComicFinder::enabled()) {
            return null;
        }

        $found = app(\App\Comics\SuwayomiComicFinder::class)->find($request);
        $candidates = $request->candidateList();
        $have = array_flip(array_map(fn(array $c) => (string) ($c['url'] ?? ''), $candidates));
        $new = array_values(array_filter($found['matches'], fn(array $m) => !isset($have[$m['url']])));
        $room = static::maxCandidates() - count($candidates);
        if ($new !== [] && $room > 0) {
            $request->candidates = array_merge($candidates, static::candidatesFromHits(array_map(
                fn(array $m) => $m + ['chapters' => null, 'status' => $m['year'] !== null ? (string) $m['year'] : null],
                $new
            ), $room));
            $request->save();
        }

        $pick = $found['pick'];
        if ($pick === null) {
            Log::info("Request {$request->id}: comic " . ($found['matches'] === [] ? 'not found' : 'found in several runs, left to the owner') . ' on the Suwayomi comic sources');
            return null;
        }
        if (!config('novarr.suwayomi.comic_auto_add', true)) {
            return null;
        }
        // Not out yet ("Coming soon"): never added, so nothing downloads
        // before its release day (looked up first when it never was).
        if (ReleaseDates::needsFirstLookup($request)) {
            app(ReleaseDates::class)->check($request);
        }
        if ($request->isUnreleased()) {
            Log::info("Request {$request->id}: comic found on {$pick['source_name']} but not out until {$request->release_date->toDateString()}; left to the owner");

            return null;
        }
        $owner = User::where('role', User::ROLE_ADMIN)->orderBy('id')->first();
        if ($owner === null) {
            return null;
        }

        try {
            $outcome = $this->approve($request, $owner, ['url' => $pick['url'], 'title' => $pick['title']]);
            Log::info("Request {$request->id}: comic added from {$pick['source_name']} as novel {$outcome['novel']->id}; its issues are downloading");

            return $outcome;
        } catch (RequestRefused $e) {
            Log::warning("Request {$request->id}: the comic match on {$pick['source_name']} was not added: " . $e->getMessage());
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: adding the comic from {$pick['source_name']} failed: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Approved requests whose series has a downloaded chapter become
     * available (once): available_at is set and the requester told. Not an
     * audiobook request: it is available the moment it is approved
     * (audiobookArrived()), whatever its book's chapters.
     * Returns how many became available.
     */
    public function markAvailable(): int
    {
        $count = 0;
        $candidates = NovelRequest::where('status', NovelRequest::STATUS_APPROVED)
            ->where('medium', '!=', NovelRequest::MEDIUM_AUDIOBOOK)
            ->whereNull('available_at')
            ->whereNotNull('novel_id')
            ->whereExists(fn($q) => $q->selectRaw('1')->from('novel_chapters')
                ->whereColumn('novel_chapters.novel_id', 'novel_requests.novel_id')
                ->where('novel_chapters.status', 1)
                ->where('novel_chapters.blacklist', 0)
                ->whereNull('novel_chapters.deleted_at'))
            ->get();

        foreach ($candidates as $request) {
            // Only the run that sets it tells anyone.
            $updated = NovelRequest::whereKey($request->id)->whereNull('available_at')->update(['available_at' => now()]);
            if ($updated !== 1) {
                continue;
            }
            $count++;
            $this->becameAvailable($request);
        }

        return $count;
    }

    /**
     * An audiobook is here (imported from the inbox, a grab, a reader's
     * upload the owner approved, a new match to a book, or the owner's
     * approve with audiobook_id): every PENDING audiobook request it answers
     * is approved and available in one step — the one $requestId names (its
     * grab's, the owner's choice), those of the same normalised title as
     * the audiobook's own (or its original_title) or its book's name whose author does not
     * contradict the audiobook's (App\Books\AuthorNames::compatible(): its
     * book's author, else its own), and those whose wanted row is bound to
     * its book (whatever their author, as $requestId's), and those it surely
     * answers by libraryAudiobooksFor()'s rule ("ReDawn (Skyward Flight:
     * Novella 2)" by its authors is "ReDawn"). Each gets audiobook_id, novel_id (its book, or
     * null), decided_by ($decider, else the owner, as ComicImporter does),
     * available_at now; its wanted row goes; its readers hear ONE "ready to
     * listen" (no "approved" first). An approved request of this audiobook
     * whose book is new gets the book's id (and its readers' categories).
     *
     * Idempotent (only pending requests move, one update each) and never
     * throws: a failure is logged. Not re-entered while it runs (a save it
     * causes, Audiobook's saved hook, does nothing); a removed audiobook
     * fulfils nothing. Returns how many requests it fulfilled.
     */
    public function audiobookArrived(Audiobook $audiobook, ?int $requestId = null, ?User $decider = null): int
    {
        // One in another language than the library's answers no request (App\Audiobooks\AudiobookLanguage).
        if (self::$fulfilling || !$audiobook->exists || $audiobook->trashed() || \App\Audiobooks\AudiobookLanguage::isForeign($audiobook)) {
            return 0;
        }
        self::$fulfilling = true;
        try {
            return $this->fulfilAudiobookRequests($audiobook, $requestId, $decider);
        } catch (\Throwable $e) {
            Log::warning("Audiobook {$audiobook->id}: its requests were not fulfilled: " . $e->getMessage());

            return 0;
        } finally {
            self::$fulfilling = false;
        }
    }

    private function fulfilAudiobookRequests(Audiobook $audiobook, ?int $requestId, ?User $decider): int
    {
        $book = $audiobook->novel_id !== null ? Novel::find($audiobook->novel_id) : null;
        $titles = array_values(array_unique(array_filter([
            Discover::normalizeName((string) $audiobook->title),
            Discover::normalizeName((string) $audiobook->original_title),
            $book !== null ? Discover::normalizeName((string) $book->name) : '',
        ])));
        $bound = $book !== null
            ? \App\DownloadWanted::where('kind', \App\DownloadGrab::KIND_AUDIOBOOK)->where('novel_id', $book->id)->whereNotNull('novel_request_id')->pluck('novel_request_id')->all()
            : [];
        // And those it surely answers by the "Already in the library" rule
        // (a title with its series note taken off, both authors named and
        // agreeing, no other audiobook of the title: libraryAudiobooksFor()).
        $ids = array_values(array_filter(array_map('intval', array_merge([$requestId], $bound, $this->requestsSurelyFor($audiobook)))));

        // Already fulfilled by this audiobook, now matched to a book: the book too.
        if ($book !== null) {
            foreach (NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)->where('audiobook_id', $audiobook->id)
                ->where('status', NovelRequest::STATUS_APPROVED)->whereNull('novel_id')->get() as $done) {
                if (NovelRequest::whereKey($done->id)->whereNull('novel_id')->update(['novel_id' => (int) $book->id]) === 1) {
                    $this->applyCategories($done);
                }
            }
        }

        // Matched by title only: the audiobook's author (its book's, else
        // its own) must not contradict the request's. The explicit ones
        // ($ids: its grab's or the owner's choice, bound to its book) are
        // taken whatever the author.
        $author = static::audiobookAuthor($audiobook->author, $book?->author);
        $pending = NovelRequest::where('medium', NovelRequest::MEDIUM_AUDIOBOOK)
            ->where('status', NovelRequest::STATUS_PENDING)
            ->where(fn($q) => $q->whereIn('normalized_title', $titles ?: [''])->orWhereIn('id', $ids ?: [0]))
            ->orderBy('id')
            ->get()
            ->filter(fn(NovelRequest $r) => in_array((int) $r->id, $ids, true) || \App\Books\AuthorNames::compatible($r->author, $author))
            ->values();
        if ($pending->isEmpty()) {
            return 0;
        }

        $decider ??= User::find(\App\Support\CurrentReader::ownerId());
        $count = 0;
        foreach ($pending as $request) {
            // Only the run that moves it tells anyone.
            $updated = NovelRequest::whereKey($request->id)->where('status', NovelRequest::STATUS_PENDING)->update([
                'status' => NovelRequest::STATUS_APPROVED,
                'audiobook_id' => (int) $audiobook->id,
                'novel_id' => $book?->id,
                'decided_by' => $decider?->id,
                'decided_at' => now(),
                'decline_reason' => null,
                'available_at' => now(),
            ]);
            if ($updated !== 1) {
                continue;
            }
            $count++;
            \App\Downloads\WantedList::dropRequest($request);
            static::forgetPendingCount();
            Log::info("Request {$request->id}: its audiobook arrived (#{$audiobook->id}); approved and available");
            $this->becameAvailable($request);
        }

        return $count;
    }

    /** The categories its readers chose, for a request whose series is known now. */
    private function applyCategories(NovelRequest $request): void
    {
        try {
            RequestCategories::apply($request->fresh() ?? $request);
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: the chosen categories were not applied: " . $e->getMessage());
        }
    }

    /**
     * Once, as a request becomes available (markAvailable(),
     * markAvailableNow(), audiobookArrived()): the series goes into the categories its readers
     * chose (RequestCategories), then they are told.
     */
    private function becameAvailable(NovelRequest $request): void
    {
        $fresh = $request->fresh() ?? $request;
        $this->applyCategories($fresh);
        $this->notify(fn() => $this->notifier->available($fresh), $request);
    }

    /** A notification never fails the request (each channel also guards itself). */
    private function notify(\Closure $send, NovelRequest $request): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            Log::warning("Request {$request->id}: a notification failed: " . $e->getMessage());
        }
    }

    private static function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }
}
