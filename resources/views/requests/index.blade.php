@extends('layouts.app')

{{--
    Reader requests (RequestsPageController). The page is a frame: every list
    and action goes through the JSON API (/api/v1/requests…) from
    resources/js/requests.js, with the session cookie. Three tabs under the
    page head (Find / My requests / To review: an ARIA tablist; the server
    paints $initialTab, requests.js switches and keeps ?tab= in the URL),
    holding three areas:
      A. find something to request (a search across every source of a medium;
         the picker starts on Books, or the reader's last choice), and under
         it the Discover shelf of that medium (popular / new / … lists,
         hidden until the browse call answers with lists)
      B. my requests (compact rows, filtered by state, ten at a time)
      C. requests to review — only when the list call answers can_decide
         (the admin, at home); the admin on the public address gets an
         explanation instead. Its tab is hidden until then.
    A heading that only repeats its tab's label is visually hidden (kept
    for screen readers).
--}}

@section('title', 'Requests')

@section('content')
<div class="requests-page" data-requests-page
     data-source-counts='@json($sourceCounts)'
     data-owner-away="{{ $ownerAway ? '1' : '0' }}"
     data-initial-tab="{{ $initialTab }}">

<div class="page-head">
    <div class="page-head-titles">
        <span class="page-head-kicker">Requests</span>
        <h1 class="page-title mb-0">Request a series</h1>
        <p class="page-head-sub mb-0">Ask for a book (or its audiobook), novel, manga or comic that isn’t in the library yet, or send a book you have as an ePub. The owner decides; you’ll see here when it’s ready to read.</p>
    </div>
    <div class="page-head-actions">
        <a href="{{ route('books.upload') }}" class="btn btn-secondary" id="reqUploadBook">Upload a book</a>
    </div>
</div>

{{-- The tabs. The badges are filled by requests.js (My requests: in progress;
     To review: waiting), and their number is put in the tab's aria-label in words. --}}
@php
    $reqTabs = [
        'find' => ['label' => 'Find', 'shown' => true],
        'mine' => ['label' => 'My requests', 'shown' => true],
        // Shown by requests.js once the list call answers can_decide.
        'review' => ['label' => 'To review', 'shown' => $ownerAway],
    ];
@endphp
{{-- The bar scrolls sideways on a narrow screen (the tablist never wraps). --}}
<div class="req-tabs-bar">
    <div class="btn-group segmented req-tabs" role="tablist" aria-label="Requests" id="reqTabs">
        @foreach($reqTabs as $key => $t)
            <button type="button" role="tab" class="btn btn-secondary{{ $initialTab === $key ? ' active' : '' }}" id="reqTab-{{ $key }}" data-req-tab="{{ $key }}"
                    aria-controls="reqPanel-{{ $key }}" aria-selected="{{ $initialTab === $key ? 'true' : 'false' }}" tabindex="{{ $initialTab === $key ? '0' : '-1' }}"@unless($t['shown']) hidden @endunless>{{ $t['label'] }}@if($key !== 'find') <span class="req-tab-badge" data-req-tab-badge="{{ $key }}" aria-hidden="true" hidden></span>@endif</button>
        @endforeach
    </div>
</div>

{{-- Find: A and A2. --}}
<div class="req-panel" role="tabpanel" id="reqPanel-find" aria-labelledby="reqTab-find" tabindex="0" data-req-panel="find"@if($initialTab !== 'find') hidden @endif>

{{-- A. Find something to request --}}
<section class="req-section" aria-labelledby="reqFindTitle">
    <div class="req-section-head">
        <h2 class="req-section-title" id="reqFindTitle">Find something to request</h2>
    </div>
    <form id="reqSearchForm" class="filter-bar req-search" role="search" novalidate>
        {{-- Books (the default) also take a pasted Goodreads / Amazon / … link; requests.js keeps these in step with the picker. --}}
        <input type="search" id="reqQuery" name="q" class="form-control req-query" maxlength="2048" autocomplete="off"
               placeholder="Title, author, ISBN — or paste a Goodreads / Amazon link"
               aria-label="Title, author or ISBN to search for, or a Goodreads, Amazon, Hardcover, Google Books or Open Library link"
               aria-describedby="reqSearchHint" enterkeyhint="search">
        <div class="btn-group segmented" role="group" aria-label="Kind" id="reqMedium">
            <button type="button" class="btn btn-secondary active" data-medium="book" aria-pressed="true">Books</button>
            <button type="button" class="btn btn-secondary" data-medium="novel" aria-pressed="false">Web Novels</button>
            <button type="button" class="btn btn-secondary" data-medium="manga" aria-pressed="false">Manga</button>
            <button type="button" class="btn btn-secondary" data-medium="comic" aria-pressed="false">Comics</button>
        </div>
        <button type="submit" class="btn btn-primary" id="reqSearchBtn">Search</button>
    </form>
    <p id="reqSearchHint" class="req-muted-line req-search-hint">New release not found? Paste its Goodreads, Amazon, Hardcover, Google Books or Open Library page.</p>
    <p class="req-free-link">
        <button type="button" class="req-linkbtn" data-req-freetext>Can’t find it? Request by title</button>
    </p>

    <p id="reqSearchStatus" class="library-status req-status" role="status" aria-live="polite"></p>
    {{-- Refusals (429 limits, failed / expired searches): the API's message, verbatim. --}}
    <div id="reqSearchError" class="alert alert-warning req-search-error" role="alert" hidden></div>
    <ul id="reqResults" class="disc-grid req-grid" role="list" aria-label="Search results"></ul>
    <p id="reqSkipped" class="req-muted-line" hidden></p>
</section>

{{-- A2. Discover: a shelf of the picked medium's lists (GET /api/v1/requests/browse?medium=).
     Hidden until the call answers with at least one list. --}}
<section class="req-section req-discover" id="reqDiscover" aria-labelledby="reqDiscoverTitle" hidden>
    <div class="req-section-head">
        <h2 class="req-section-title" id="reqDiscoverTitle">Discover <span id="reqDiscoverNoun">books</span></h2>
        {{-- One button per list, built from the answer's `lists`; left out with one list. --}}
        <div class="btn-group segmented req-discover-tabs" role="group" aria-label="Lists" id="reqDiscoverTabs" hidden></div>
    </div>
    <div class="req-discover-sub">
        <p class="req-muted-line">Request anything that isn’t in the library yet.</p>
        {{-- Mouse and trackpad only (CSS); touch and keyboard scroll the rail itself. --}}
        <div class="req-rail-nav" id="reqRailNav" hidden>
            <button type="button" class="btn btn-sm btn-secondary req-rail-arrow" id="reqRailPrev" aria-label="Scroll left" aria-controls="reqRail">
                <x-icon name="chevron-left" :size="16" />
            </button>
            <button type="button" class="btn btn-sm btn-secondary req-rail-arrow" id="reqRailNext" aria-label="Scroll right" aria-controls="reqRail">
                <x-icon name="chevron-right" :size="16" />
            </button>
        </div>
    </div>
    <p id="reqDiscoverStatus" class="library-status req-status" role="status" aria-live="polite"></p>
    {{-- A failed load: the API's message, verbatim, and a Retry. --}}
    <div id="reqDiscoverError" class="alert alert-warning req-discover-error" role="alert" hidden>
        <span class="req-discover-error-text"></span>
        <button type="button" class="btn btn-sm btn-secondary" id="reqDiscoverRetry">Retry</button>
    </div>
    <ul id="reqRail" class="req-rail" role="list" aria-label="Books to request"></ul>
</section>

</div>

{{-- My requests: B. --}}
<div class="req-panel" role="tabpanel" id="reqPanel-mine" aria-labelledby="reqTab-mine" tabindex="0" data-req-panel="mine"@if($initialTab !== 'mine') hidden @endif>

{{-- B. My requests --}}
<section class="req-section" aria-labelledby="reqMineTitle">
    <div class="req-section-head">
        <h2 class="req-section-title visually-hidden" id="reqMineTitle">My requests</h2>
        <span class="req-section-note" id="reqPendingUsed" aria-live="polite"></span>
    </div>
    {{-- By state, with counts (built by requests.js once the list is loaded). --}}
    <div class="btn-group segmented req-mine-filters" role="group" aria-label="Show requests" id="reqMineFilters" hidden></div>
    @if($audiobookUploads->isNotEmpty())
        {{-- Audiobooks the reader uploaded (server-rendered; Cancel / Remove through the chunk API). --}}
        <h3 class="req-subtitle" id="reqUploadsTitle">Audiobooks you uploaded</h3>
        <ul class="req-list req-list-compact abu-mine" role="list" aria-labelledby="reqUploadsTitle" id="reqAudiobookUploads">
            @foreach($audiobookUploads as $up)
                <li class="req-row" data-upload-row="{{ $up->id }}">
                    <div class="req-row-body">
                        <div class="req-row-head">
                            <span class="req-row-title">{{ $up->displayTitle() }}</span>
                            <span class="badge badge-muted req-medium">Audiobook</span>
                            <span class="badge badge-{{ $up->statusTone() }} req-status-badge">{{ $up->statusLabel() }}</span>
                        </div>
                        <p class="req-row-meta">
                            {{ \App\Audiobooks\AudiobookUploads::human((int) $up->total_bytes) }} · {{ count((array) $up->files) }} {{ \Illuminate\Support\Str::plural('file', count((array) $up->files)) }} · uploaded {{ $up->created_at?->diffForHumans() }}
                            @if($up->status === 'uploading' && $up->total_bytes > 0) · {{ (int) floor($up->received_bytes / $up->total_bytes * 100) }}% sent @endif
                        </p>
                        @if($up->status === 'declined' && $up->decline_reason)
                            <p class="req-row-detail">Reason: {{ $up->decline_reason }}</p>
                        @elseif(in_array($up->status, ['failed', 'uploading'], true) && $up->error)
                            <p class="req-row-detail">{{ $up->error }}</p>
                        @endif
                        <div class="req-row-actions">
                            @if($up->status === 'approved' && $up->audiobook && !$up->audiobook->trashed())
                                <a href="{{ route('audiobooks.show', $up->audiobook_id) }}" class="btn btn-sm btn-primary">Listen</a>
                            @elseif($up->status === 'uploading')
                                <a href="{{ route('audiobooks.upload', $up->novel_id ? ['novel_id' => $up->novel_id] : []) }}" class="btn btn-sm btn-secondary">Carry on</a>
                            @endif
                            @if(in_array($up->status, ['uploading', 'pending'], true))
                                <button type="button" class="btn btn-sm btn-ghost" data-upload-cancel="{{ $up->id }}">Cancel</button>
                            @elseif(in_array($up->status, ['declined', 'failed'], true))
                                <button type="button" class="btn btn-sm btn-ghost" data-upload-cancel="{{ $up->id }}">Remove</button>
                            @endif
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    <p id="reqMineStatus" class="library-status req-status" role="status" aria-live="polite">Loading…</p>
    <ul id="reqMine" class="req-list req-list-compact" role="list" aria-labelledby="reqMineTitle"></ul>
    <div class="req-more" hidden id="reqMineMoreWrap">
        <button type="button" class="btn btn-secondary" id="reqMineMore">Show more</button>
        <button type="button" class="btn btn-ghost" id="reqMineOlder" hidden>Show older</button>
    </div>
</section>

</div>

{{-- To review: C, or the explanation for the owner on the public address. --}}
<div class="req-panel" role="tabpanel" id="reqPanel-review" aria-labelledby="reqTab-review" tabindex="0" data-req-panel="review"@if($initialTab !== 'review') hidden @endif>

{{-- C. Requests to review (the admin at home). --}}
@if($ownerAway)
<section class="req-section" aria-labelledby="reqAwayTitle" id="reqAway">
    <div class="req-section-head">
        <h2 class="req-section-title visually-hidden" id="reqAwayTitle">Requests to review</h2>
    </div>
    <div class="alert alert-secondary req-away" role="note">
        Approving and declining requests is only available on your home network (or over Tailscale), like every admin feature. Open Novarr there to review them.
    </div>
</section>
@endif
<section class="req-section" aria-labelledby="reqReviewTitle" id="reqReview" hidden>
    <div class="req-section-head">
        <h2 class="req-section-title visually-hidden" id="reqReviewTitle">Requests to review</h2>
        <div class="btn-group segmented" role="group" aria-label="Show" id="reqReviewTabs">
            <button type="button" class="btn btn-secondary active" data-review-tab="pending" aria-pressed="true">To review <span class="req-tab-count" id="reqReviewCount"></span></button>
            <button type="button" class="btn btn-secondary" data-review-tab="decided" aria-pressed="false">Decided</button>
        </div>
    </div>
    <p id="reqReviewStatus" class="library-status req-status" role="status" aria-live="polite"></p>
    <ul id="reqReviewList" class="req-list" role="list" aria-labelledby="reqReviewTitle"></ul>
    <div class="req-more" hidden id="reqReviewMoreWrap">
        <button type="button" class="btn btn-secondary" id="reqReviewMore">Show more</button>
    </div>
</section>

</div>

{{-- ---- Templates (cloned and filled by resources/js/requests.js) ---- --}}

{{-- A search result: the Discover card, with its one action below. --}}
<template id="reqResultTpl">
    <li class="disc-card req-card">
        <div class="disc-cover-wrap">
            <x-cover :novel="['name' => 'Title', 'author' => 'Author']" decorative />
        </div>
        <span class="disc-title req-card-title"></span>
        <div class="disc-meta"><span class="disc-author"></span></div>
        <p class="req-series" hidden></p>
        <p class="req-sources"></p>
        <p class="disc-synopsis"></p>
        <div class="req-card-action"></div>
    </li>
</template>

{{-- A shelf card: cover, title, author, one muted line, the action. No synopsis
     (the request dialog shows it). --}}
<template id="reqShelfTpl">
    <li class="disc-card req-card req-shelf-card">
        <div class="disc-cover-wrap req-shelf-cover">
            <x-cover :novel="['name' => 'Title', 'author' => 'Author']" decorative />
        </div>
        <span class="disc-title req-card-title"></span>
        <div class="disc-meta"><span class="disc-author"></span></div>
        <p class="req-shelf-meta"></p>
        <div class="req-card-action"></div>
    </li>
</template>

{{-- A request row (my requests, review, decided). --}}
<template id="reqRowTpl">
    <li class="req-row">
        <div class="req-row-cover">
            <x-cover :novel="['name' => 'Title']" size="sm" decorative />
        </div>
        <div class="req-row-body">
            <p class="req-row-who"></p>
            <div class="req-row-head">
                <span class="req-row-title"></span>
                <span class="badge badge-muted req-medium"></span>
                <span class="badge req-status-badge"></span>
            </div>
            <p class="req-row-meta"></p>
            <p class="req-row-joined"></p>
            <p class="req-row-also"></p>
            <p class="req-row-detail"></p>
            <p class="disc-synopsis req-row-synopsis"></p>
            <p class="req-row-note"></p>
            <p class="req-row-link"></p>
            <div class="req-row-decide"></div>
            <div class="req-row-actions"></div>
        </div>
    </li>
</template>

{{-- ---- Dialogs (Bootstrap modals: focus trapped, Esc closes) ---- --}}

{{-- Request a search result or a shelf card: an optional note. A shelf card
     also shows its synopsis and meta line (the card has no room for them). --}}
<div class="modal fade" id="reqNoteDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqNoteTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqNoteForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqNoteTitle">Request</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="req-dialog-subject" id="reqNoteSubject"></p>
                <p class="req-dialog-meta" id="reqNoteMeta" hidden></p>
                <p class="req-dialog-synopsis" id="reqNoteSynopsis" hidden></p>
                {{-- A book, when audiobooks can be asked for: Book and / or Audiobook (requests.js fills it;
                     one request per format, a box that cannot be asked for disabled with why). --}}
                <fieldset class="mb-3" id="reqNoteFormats" hidden>
                    <legend class="form-label">Ask for</legend>
                    <div class="req-radio-row" id="reqNoteFormatList"></div>
                </fieldset>
                <label class="form-label" for="reqNoteText">Note for the owner <span class="text-muted">(optional)</span></label>
                <textarea class="form-control" id="reqNoteText" name="note" rows="3" maxlength="500" aria-describedby="reqNoteCount"></textarea>
                <div class="form-text" id="reqNoteCount">0 / 500</div>
                <div class="alert alert-danger req-dialog-error mt-3 mb-0" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Request</button>
            </div>
        </form>
    </div>
</div>

{{-- Request by title (free text). --}}
<div class="modal fade" id="reqFreeDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqFreeTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqFreeForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqFreeTitle">Request by title</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="reqFreeName">Title</label>
                    <input type="text" class="form-control" id="reqFreeName" name="title" maxlength="255" required autocomplete="off">
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label">Kind</legend>
                    <div class="req-radio-row">
                        <label class="req-radio"><input type="radio" name="medium" value="book" checked> Book</label>
                        <label class="req-radio"><input type="radio" name="medium" value="novel"> Web Novel</label>
                        <label class="req-radio"><input type="radio" name="medium" value="manga"> Manga</label>
                        <label class="req-radio"><input type="radio" name="medium" value="comic"> Comic</label>
                        <label class="req-radio"><input type="radio" name="medium" value="audiobook"> Audiobook</label>
                    </div>
                </fieldset>
                <div class="mb-3">
                    <label class="form-label" for="reqFreeLink">Link <span class="text-muted">(optional)</span></label>
                    <input type="url" class="form-control" id="reqFreeLink" name="link" maxlength="2048" inputmode="url" placeholder="https://" aria-describedby="reqFreeLinkHelp">
                    <div class="form-text" id="reqFreeLinkHelp">Where you read about it. The owner sees it as text; it is never opened for you.</div>
                </div>
                <label class="form-label" for="reqFreeNote">Note for the owner <span class="text-muted">(optional)</span></label>
                <textarea class="form-control" id="reqFreeNote" name="note" rows="3" maxlength="500" aria-describedby="reqFreeCount"></textarea>
                <div class="form-text" id="reqFreeCount">0 / 500</div>
                <div class="alert alert-danger req-dialog-error mt-3 mb-0" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Request</button>
            </div>
        </form>
    </div>
</div>

{{-- Decline (admin): an optional reason, shown to the reader. --}}
{{-- The owner fulfils an audiobook request with an audiobook already in the
     library (POST approve {audiobook_id}); those of its title come first. --}}
<div class="modal fade" id="reqAudiobookDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqAudiobookTitle">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" id="reqAudiobookForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqAudiobookTitle">Use an audiobook in the library</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="req-dialog-subject" id="reqAudiobookSubject"></p>
                <label class="form-label" for="reqAudiobookFind">Audiobook</label>
                <input type="search" class="form-control" id="reqAudiobookFind" autocomplete="off" maxlength="200" placeholder="Title or author…" aria-describedby="reqAudiobookHelp">
                <div class="form-text" id="reqAudiobookHelp">The request is approved with it, and its readers are told they can listen.</div>
                <ul class="req-cands-list req-lib-matches mt-2" id="reqAudiobookList" role="list" aria-live="polite"></ul>
                <div class="alert alert-danger req-dialog-error mt-3 mb-0" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Use this audiobook</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="reqDeclineDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqDeclineTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqDeclineForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqDeclineTitle">Decline request</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="req-dialog-subject" id="reqDeclineSubject"></p>
                <label class="form-label" for="reqDeclineReason">Reason <span class="text-muted">(optional, shown to the reader)</span></label>
                <textarea class="form-control" id="reqDeclineReason" name="reason" rows="3" maxlength="500" aria-describedby="reqDeclineCount"></textarea>
                <div class="form-text" id="reqDeclineCount">0 / 500</div>
                <div class="alert alert-danger req-dialog-error mt-3 mb-0" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger">Decline</button>
            </div>
        </form>
    </div>
</div>

{{-- The owner dates a pending request by hand ("Coming soon"): PUT /api/v1/requests/{id}/release-date. --}}
<div class="modal fade" id="reqReleaseDialog" tabindex="-1" aria-hidden="true" aria-labelledby="reqReleaseTitle">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="reqReleaseForm" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="reqReleaseTitle">Release date</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="req-dialog-subject" id="reqReleaseSubject"></p>
                <p class="form-text mt-0" id="reqReleaseNow"></p>
                <label class="form-label" for="reqReleaseDate">Comes out on</label>
                <input type="date" class="form-control" id="reqReleaseDate" name="release_date" aria-describedby="reqReleaseHelp">
                <div class="form-text" id="reqReleaseHelp">Until that day it waits under Coming soon, and Novarr doesn’t search for it or download it.</div>
                <div class="alert alert-danger req-dialog-error mt-3 mb-0" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-ghost me-auto" id="reqReleaseAuto" hidden>Use the catalogue’s date</button>
                <button type="button" class="btn btn-outline-secondary" id="reqReleaseOut">It’s out</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

</div>
@endsection
