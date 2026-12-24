<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something Novarr looks for by itself (App\Downloads\WantedList): a
 * reader's wanted book (kind ebook, novel_request_id), a wanted comic (kind
 * comic, novel_request_id), a book's audiobook (kind audiobook, novel_id),
 * a reader's audiobook request (kind audiobook, novel_request_id, and
 * novel_id too when a library book matches its title: isAudiobookRequest())
 * or a comic series' missing issues (kind comic, novel_id, no request:
 * App\Downloads\ComicIssueFinder). bulk: one of many books the owner added
 * together (App\Downloads\WantedList). See the migrations for the columns.
 */
class DownloadWanted extends Model
{
    protected $table = 'download_wanted';

    protected $guarded = ['id'];

    protected $casts = [
        'novel_request_id' => 'integer',
        'novel_id' => 'integer',
        'monitored' => 'boolean',
        'bulk' => 'boolean',
        'requested_by' => 'integer',
        'searches' => 'integer',
        'results_count' => 'integer',
        'needs_choice' => 'boolean',
        'last_searched_at' => 'datetime',
        'next_search_at' => 'datetime',
        'notified_at' => 'datetime',
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(NovelRequest::class, 'novel_request_id');
    }

    public function novel(): BelongsTo
    {
        return $this->belongsTo(Novel::class, 'novel_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * A comic series' missing issues (kind comic, novel_id, no request):
     * looked for by App\Downloads\ComicIssueFinder (`comics:fill-missing`).
     */
    public function isSeriesIssues(): bool
    {
        return $this->kind === DownloadGrab::KIND_COMIC && $this->novel_id && !$this->novel_request_id;
    }

    /** A reader's audiobook request (kind audiobook, bound to the request; maybe to a book too). */
    public function isAudiobookRequest(): bool
    {
        return $this->kind === DownloadGrab::KIND_AUDIOBOOK && $this->novel_request_id;
    }

    /** A book's own audiobook (kind audiobook, no request). */
    private function isBookAudiobook(): bool
    {
        return $this->kind === DownloadGrab::KIND_AUDIOBOOK && !$this->novel_request_id;
    }

    /** The book's (or the request's) title; a series' name for its missing issues. */
    public function title(): string
    {
        if ($this->isSeriesIssues()) {
            return $this->novel ? $this->novel->name . ' (missing issues)' : '(gone)';
        }

        return (string) ($this->isBookAudiobook() ? $this->novel?->name : $this->request?->title) ?: '(gone)';
    }

    public function author(): ?string
    {
        return $this->isBookAudiobook() || $this->isSeriesIssues() ? $this->novel?->author : $this->request?->author;
    }

    /**
     * Where its interactive search is: the wanted book's page, the book's
     * page, the series' "Find more issues", an audiobook request's search on
     * the audiobooks page (?request=), a comic request's on Manage comics
     * (?request=).
     */
    public function pageUrl(): ?string
    {
        if ($this->isAudiobookRequest()) {
            return route('audiobooks.manage', ['request' => $this->novel_request_id]) . '#audiobookSearch';
        }
        if ($this->kind === DownloadGrab::KIND_AUDIOBOOK) {
            return $this->novel_id ? route('novels.show', $this->novel_id) . '#findAudiobook' : null;
        }
        if ($this->isSeriesIssues()) {
            return route('novels.show', $this->novel_id) . '#findComics';
        }

        if ($this->kind === DownloadGrab::KIND_COMIC) {
            // A comic request has no review page (books.review is the Books
            // library's): its search is Manage comics', pointed at it.
            return route('comics.manage', array_filter(['request' => $this->novel_request_id])) . '#comicSearch';
        }

        return $this->novel_request_id ? route('books.review', $this->novel_request_id) : null;
    }

    /**
     * pageUrl() for "Choose" (Downloads → Needs you): with search=1, so the
     * page runs the search as it opens and the results to choose from are
     * there, instead of a search box that looks like nothing to choose.
     */
    public function chooseUrl(): ?string
    {
        $url = $this->pageUrl();
        if ($url === null) {
            return null;
        }
        [$page, $fragment] = array_pad(explode('#', $url, 2), 2, null);

        return $page . (str_contains($page, '?') ? '&' : '?') . 'search=1' . ($fragment !== null ? '#' . $fragment : '');
    }

    /** Its grab still in a client, or finished and not yet imported. */
    public function busyGrab(): ?DownloadGrab
    {
        if ($this->isSeriesIssues()) {
            return \App\Downloads\ComicIssueFinder::busyGrab((int) $this->novel_id);
        }

        return DownloadGrab::query()
            ->whereIn('status', [...DownloadGrab::ACTIVE, DownloadGrab::STATUS_COMPLETED])
            // An audiobook request's grabs: for the request, or for its book.
            ->when($this->isAudiobookRequest(),
                fn($q) => $q->where('kind', DownloadGrab::KIND_AUDIOBOOK)->where(fn($w) => $w->where('novel_request_id', $this->novel_request_id)
                    ->when($this->novel_id, fn($or) => $or->orWhere('novel_id', $this->novel_id))),
                fn($q) => $q->when($this->kind === DownloadGrab::KIND_AUDIOBOOK,
                    fn($q) => $q->where('kind', DownloadGrab::KIND_AUDIOBOOK)->where('novel_id', $this->novel_id),
                    fn($q) => $q->where('kind', $this->kind === DownloadGrab::KIND_COMIC ? DownloadGrab::KIND_COMIC : DownloadGrab::KIND_EBOOK)->where('novel_request_id', $this->novel_request_id)))
            ->orderByDesc('id')
            ->first();
    }
}
