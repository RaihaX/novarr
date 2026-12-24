<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reader's request for a series (App\Services\Requests\Requests).
 *
 * status: pending → approved | declined. The displayed state adds
 * "available": an approved request whose series has downloaded a chapter
 * (available_at set by `requests:availability`).
 *
 * candidates: the per-source hits copied from the server's own search record
 * (never from the client), each {source, source_name, url, title, cover_url,
 * chapters, status} plus, for manga once ranked, the evaluation
 * (App\Services\Requests\CandidateRanking): languages, chapters_available,
 * highest_chapter, gaps, updated_at, error, reason. Best first.
 *
 * medium: novel | manga | book | comic (Novel::MEDIUM_*), or audiobook
 * (MEDIUM_AUDIOBOOK, here: an audiobook is not a series medium, so Novel has
 * no constant for it). An audiobook request is always wanted: it goes on the
 * downloads' wanted list (kind audiobook) and is fulfilled when its
 * audiobook arrives (a grab, an inbox drop-in, a reader's upload, the owner
 * pointing it at one: Requests::audiobookArrived()), approved and available
 * in one step; audiobook_id is that audiobook, novel_id its book when it is
 * matched to one (else null).
 *
 * release_date: the day the title comes out. A book (or its audiobook)
 * takes it from the catalogue when the search result gives a full date; a
 * book, an audiobook or a comic is looked up later too (`requests:
 * release-dates` daily, and once before its first automatic search:
 * App\Services\Requests\ReleaseDates; release_checked_at is when). The
 * owner can set it by hand for any medium (release_date_by_owner: no lookup
 * changes it again until the owner hands it back). A pending request whose
 * day is still ahead is unreleased (isUnreleased(), "Coming soon"): its
 * wanted row is held until that day, not searched or grabbed automatically
 * (App\Downloads\WantedSearcher).
 *
 * followers: readers who joined the request ("Me too",
 * App\NovelRequestFollower); they hear its decisions as the requester does.
 * Deleting a request deletes its followers (Requests::delete() and the
 * deleted hook below; a mass delete must remove them itself, as the User
 * hook does).
 */
class NovelRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_DECLINED = 'declined';

    /** The displayed state of an approved request whose series has a downloaded chapter. */
    public const STATUS_AVAILABLE = 'available';

    /** Requests that block another request for the same work. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_APPROVED];

    /**
     * An audiobook request's medium. Not a Novel::MEDIUM_* (an audiobook is
     * not a series in the library), so it lives here.
     */
    public const MEDIUM_AUDIOBOOK = 'audiobook';

    /** What a reader can search for and request by title (a book arrives as an upload instead). */
    public const MEDIA = [Novel::MEDIUM_NOVEL, Novel::MEDIUM_MANGA];

    protected $table = 'novel_requests';

    /**
     * Not a column: the library book an audiobook request made from that
     * book's page ("Ask for the audiobook", Requests::createAudiobookForBook())
     * is for. Set before the first save, so the created hook's wanted row is
     * bound to THAT book rather than to a book matched by title
     * (App\Downloads\WantedList::addRequest()).
     */
    public ?int $wantedBookId = null;

    /**
     * Not a column, never saved: when its wanted row is first searched, for
     * a book the owner added with many others (Requests::addWantedMany()).
     * Set before the first save, so the created hook's wanted row waits for
     * that time rather than being searched at once (App\Downloads\
     * WantedList::addRequest()). Null, or a time past: at once.
     */
    public ?\Illuminate\Support\Carbon $searchAt = null;

    /**
     * Not a column, never saved here: one of many books the owner added
     * together (Requests::addWantedMany()). Set before the first save, so
     * the created hook marks its wanted row (DownloadWanted::$bulk).
     */
    public bool $bulk = false;

    protected $guarded = ['id'];

    protected $casts = [
        'candidates' => 'array',
        'candidates_ranked_at' => 'datetime',
        'decided_at' => 'datetime',
        'available_at' => 'datetime',
        'requester_notified_at' => 'datetime',
        'upload_meta' => 'array',
        'audiobook_id' => 'integer',
        'release_date' => 'date',
        'release_checked_at' => 'datetime',
        'release_date_by_owner' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::deleted(function (self $request) {
            NovelRequestFollower::where('novel_request_id', $request->id)->delete();
            \App\Services\Requests\RequestCategories::forgetRequest((int) $request->id);
            // A cancelled book upload takes its parked file and cover with it.
            \App\Books\BookUploads::discard($request);
            // An audiobook request's wanted row goes with it (a book's own want stays).
            if ($request->isAudiobook()) {
                \App\Downloads\WantedList::dropRequest($request);
            }
        });
        // A wanted book (asked for by title), comic or audiobook goes on the
        // downloads' wanted list and is searched at once, when searching is set up.
        static::created(function (self $request) {
            if ($request->isWanted() && \App\Downloads\Downloads::enabled()) {
                try {
                    app(\App\Downloads\WantedList::class)->addRequest($request);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Downloads: request {$request->id} could not be put on the wanted list: " . $e->getMessage());
                }
            }
        });
    }

    public function followers(): HasMany
    {
        return $this->hasMany(NovelRequestFollower::class, 'novel_request_id');
    }

    /** Is $userId following (joined) this request? */
    public function isFollowedBy(int $userId): bool
    {
        return NovelRequestFollower::where('novel_request_id', $this->id)->where('user_id', $userId)->exists();
    }

    /** Displayed as pending or approved (not yet available): a reader may still join or leave it. */
    public function isOpenForFollowers(): bool
    {
        return in_array($this->displayStatus(), [self::STATUS_PENDING, self::STATUS_APPROVED], true);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class);
    }

    /** An audiobook request's audiobook, once it is here. */
    public function audiobook(): BelongsTo
    {
        return $this->belongsTo(Audiobook::class);
    }

    /** pending | approved | declined | available */
    public function displayStatus(): string
    {
        return $this->status === self::STATUS_APPROVED && $this->available_at !== null
            ? self::STATUS_AVAILABLE
            : (string) $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Coming soon: pending, with a release_date after today (the app's
     * timezone), whatever the medium (a novel or manga has one only when the
     * owner set it). Its wanted row, when it has one, is searched from that
     * day on (releaseStartsAt()), not before, by Novarr or by the owner
     * (App\Downloads\WantedList::heldRequestFor()). It does not count
     * towards the reader's pending limit while its day is ahead
     * (App\Services\Requests\Requests::countsTowardsLimit()).
     */
    public function isUnreleased(): bool
    {
        return $this->isPending()
            && $this->release_date !== null
            && $this->release_date->toDateString() > now()->toDateString();
    }

    /** The start of the release day (the app's timezone), or null without a release_date. */
    public function releaseStartsAt(): ?\Illuminate\Support\Carbon
    {
        return $this->release_date !== null
            ? \Illuminate\Support\Carbon::parse($this->release_date->toDateString(), config('app.timezone'))->startOfDay()
            : null;
    }

    /** @return array<int, array> */
    public function candidateList(): array
    {
        return array_values(array_filter((array) ($this->candidates ?? []), 'is_array'));
    }

    /** "manga" / "novel" / "book" / "comic" / "audiobook" for messages. */
    public function mediumLabel(): string
    {
        return match ($this->medium) {
            Novel::MEDIUM_MANGA => 'manga',
            Novel::MEDIUM_BOOK => 'book',
            Novel::MEDIUM_COMIC => 'comic',
            self::MEDIUM_AUDIOBOOK => 'audiobook',
            default => 'novel',
        };
    }

    /**
     * A book request: either an ePub a reader uploaded, or a book a reader
     * asked for from the catalogue (isWanted()) that the owner fulfils by
     * uploading its ePub. Both are matched and added on the review page.
     */
    public function isUpload(): bool
    {
        return $this->medium === Novel::MEDIUM_BOOK;
    }

    /**
     * A book asked for by title (from the catalogue): no file yet, the owner
     * finds and uploads it. A comic request is always wanted: it is
     * fulfilled by a download or a drop-in to the comics inbox
     * (App\Comics\ComicImporter approves it when its series arrives). So is
     * an audiobook request (fulfilled when its audiobook arrives,
     * Requests::audiobookArrived()). Only a book (isUpload()) is ever
     * fulfilled with an ePub: check isWantedBook() for that.
     */
    public function isWanted(): bool
    {
        if ($this->medium === Novel::MEDIUM_COMIC || $this->medium === self::MEDIUM_AUDIOBOOK) {
            return true;
        }

        return $this->medium === Novel::MEDIUM_BOOK && empty(((array) ($this->upload_meta ?? []))['sha1']);
    }

    /** A book asked for by title that still waits for its ePub (not a comic or an audiobook). */
    public function isWantedBook(): bool
    {
        return $this->isUpload() && $this->isWanted();
    }

    public function isComic(): bool
    {
        return $this->medium === Novel::MEDIUM_COMIC;
    }

    public function isAudiobook(): bool
    {
        return $this->medium === self::MEDIUM_AUDIOBOOK;
    }
}
