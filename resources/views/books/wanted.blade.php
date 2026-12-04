@extends('layouts.app')

{{--
    A book a reader asked for by title (NovelRequest::isWanted()): what they
    asked for, from the catalogues, and the owner's two ways out: upload the
    ePub they found (BookReviewController::upload → the usual review page,
    the reader's book as the first match), or decline.
--}}

@php
    $pending = $book->isPending();
    $links = collect($book->candidateList())->filter(fn($c) => !empty($c['url']))->unique('url')->take(4);
    $searchTerms = trim($book->title . ' ' . ($book->author ?? ''));
@endphp

@section('title', 'Find ' . $book->title)
@section('breadcrumb')
    <li aria-current="page"><span>{{ $book->title }}</span></li>
@endsection

@section('content')
<div class="book-review">
    <div class="book-review-top">
        <a href="{{ route('requests.index') }}" class="back-link">
            <x-icon name="chevron-left" :size="14" :stroke="1.5" /> Requests
        </a>
        @if(session('queue_left'))
            <span class="book-review-queue">{{ session('queue_left') }} {{ \Illuminate\Support\Str::plural('book', session('queue_left')) }} waiting</span>
        @endif
        @if(session('success_link'))
            <a href="{{ session('success_link') }}" class="book-review-queue">Open the book you just added</a>
        @endif
    </div>

    {{-- The server's checks, one way on every form: each field's under it, a summary here for several
         (or for one about no field, such as a refused upload). Only the fields the page shows. --}}
    <x-form-errors :fields="$pending ? ['epub' => 'wantedEpub', 'reason' => 'wantedDeclineReason'] : []" />

    @if(!$pending)
        <div class="alert alert-secondary" role="status">
            This request was {{ $book->displayStatus() }}{{ $book->decline_reason ? ': ' . $book->decline_reason : '.' }}
        </div>
    @endif

    {{-- Already in the library: say so first, with the one-click way out. --}}
    @if($pending && ($existing ?? null))
        <section class="book-existing" aria-labelledby="existingTitle">
            <div class="cover book-existing-cover">
                @if($existingCover)<img src="{{ $existingCover }}" alt="">@endif
            </div>
            <div class="book-existing-main">
                <h2 class="book-existing-title" id="existingTitle">Already in the library</h2>
                <p class="mb-2">
                    <a href="{{ route('novels.show', $existing->id) }}"><strong>{{ $existing->name }}</strong></a>{{ $existing->author ? ' · ' . $existing->author : '' }}
                    @if($existing->medium !== \App\Novel::MEDIUM_BOOK) · in Novels @endif
                </p>
                <p class="form-text mb-2">If it is the same book, mark the request ready: {{ $requester?->name ?? 'the reader' }} is told it is there to read, and Novarr stops looking for an ePub. If they wanted its audiobook, ask for that from the book’s page. If it is a different book or edition, carry on below.</p>
                <form method="POST" action="{{ route('books.review.use_existing', $book->id) }}" class="d-inline">
                    @csrf
                    <input type="hidden" name="novel_id" value="{{ $existing->id }}">
                    <button type="submit" class="btn btn-primary btn-sm">It’s this one: mark the request ready</button>
                </form>
                <a href="{{ route('novels.show', $existing->id) }}" class="btn btn-ghost btn-sm">Open it</a>
            </div>
        </section>
    @endif

    <section class="book-file-strip" aria-labelledby="wantedTitle">
        <div class="cover book-file-cover">
            @if($cover)<img src="{{ $cover }}" alt="Cover of {{ $book->title }}" referrerpolicy="no-referrer">@endif
        </div>
        <div class="book-file-main">
            <span class="page-head-kicker">Requested by {{ $requester?->name ?? 'someone' }}{{ $book->created_at ? ' · ' . $book->created_at->diffForHumans() : '' }}@if($followers > 0) · {{ $followers }} more {{ \Illuminate\Support\Str::plural('reader', $followers) }} want it too @endif</span>
            <h1 class="book-file-title" id="wantedTitle">{{ $book->title }}</h1>
            <p class="book-file-facts">{{ $book->author ?: 'Author unknown' }}</p>
            @if($book->note)
                <p class="book-file-note"><span class="req-row-label">{{ $requester?->name ? $requester->name . '’s' : 'Their' }} note:</span> {{ $book->note }}</p>
            @endif
            @if($book->description)
                <details class="book-file-inspect">
                    <summary>About the book</summary>
                    <div class="book-file-inspect-body"><p class="mb-0">{{ $book->description }}</p></div>
                </details>
            @endif
            @if($links->isNotEmpty())
                <p class="book-file-facts mb-0">
                    @foreach($links as $c)
                        <a href="{{ $c['url'] }}" target="_blank" rel="noopener noreferrer">{{ str_contains($c['url'], 'openlibrary.org') ? 'Open Library' : (str_contains($c['url'], 'google.') ? 'Google Books' : 'Catalogue') }}</a>@unless($loop->last) · @endunless
                    @endforeach
                    · <a href="https://www.goodreads.com/search?q={{ urlencode($searchTerms) }}" target="_blank" rel="noopener noreferrer">Goodreads</a>
                </p>
            @endif
        </div>
    </section>

    @if($pending)
        <div class="book-review-work">
            <section class="book-review-panel" aria-labelledby="uploadTitle">
                <h2 class="req-section-title" id="uploadTitle">Upload the ePub</h2>
                <p class="form-text">Found it? Upload its ePub (from Calibre, a store without DRM…). Next you check the details and cover, with this book as the first match, then add it: {{ $requester?->name ?? 'the reader' }}{{ $followers > 0 ? ' and the others who asked' : '' }} hear it is ready to read.</p>
                <form method="POST" action="{{ route('books.review.upload', $book->id) }}" enctype="multipart/form-data" class="book-wanted-upload" novalidate>
                    @csrf
                    <input type="file" name="epub" id="wantedEpub" accept=".epub,application/epub+zip" class="form-control @error('epub') is-invalid @enderror" required aria-label="The book's ePub file" @invalid('epub', 'wantedEpub')>
                    <button type="submit" class="btn btn-primary" data-busy-label="Uploading…">Upload and match</button>
                </form>
                <x-field-error field="epub" input="wantedEpub" />
                <p class="form-text mb-0">Up to {{ $maxMb }} MB.</p>
            </section>

            <aside class="book-review-panel book-decide" aria-labelledby="declineTitle">
                <h2 class="req-section-title" id="declineTitle">Can’t find it?</h2>
                <form method="POST" action="{{ route('books.review.decline', $book->id) }}" class="book-review-decline" novalidate>
                    @csrf
                    <div class="book-review-decline-row">
                        <input type="text" name="reason" id="wantedDeclineReason" class="form-control @error('reason') is-invalid @enderror" maxlength="500" placeholder="Reason (the reader sees it)" aria-label="Reason for declining" value="Couldn’t find an ePub of this book." @invalid('reason', 'wantedDeclineReason')>
                        <button type="submit" class="btn btn-ghost">Decline</button>
                    </div>
                    <x-field-error field="reason" input="wantedDeclineReason" />
                </form>
            </aside>
        </div>

        {{-- Owner: search Usenet & torrents for it (App\Downloads); grabbed automatically when a clear match turns up. --}}
        @if(\App\Downloads\Downloads::enabled())
            @php
                $wantedRow = \App\DownloadWanted::where('kind', 'ebook')->where('novel_request_id', $book->id)->first();
            @endphp
            <div class="book-review-panel mt-3">
                @if($book->isUnreleased())
                    {{-- Coming soon: nothing to search for before its day (the server refuses it too); uploading the ePub above still works. --}}
                    <p class="dl-wanted-line" id="wantedNotOutYet">{{ \App\Downloads\WantedList::notOutYetMessage($book) }}</p>
                @else
                @if($wantedRow)
                    <p class="dl-wanted-line" id="wantedStatus">
                        @if($wantedRow->monitored)
                            Novarr searches for it by itself{{ $wantedRow->last_searched_at ? ' · last searched ' . $wantedRow->last_searched_at->diffForHumans() : '' }}{{ $wantedRow->next_search_at ? ' · next ' . $wantedRow->next_search_at->diffForHumans() : '' }}.
                            @if($wantedRow->needs_choice) <strong>Needs your choice: {{ $wantedRow->results_count }} {{ \Illuminate\Support\Str::plural('result', $wantedRow->results_count) }}, none a clear match.</strong> @endif
                        @else
                            Not searched for automatically (unmonitored on the <a href="{{ route('downloads.index', ['tab' => 'wanted']) }}">Downloads</a> page).
                        @endif
                    </p>
                @endif
                @include('downloads._finder', [
                    'kind' => 'ebook',
                    'query' => \App\Downloads\DownloadSearch::defaultQuery($book, null),
                    'requestId' => $book->id,
                    'novelId' => null,
                    'grabs' => \App\DownloadGrab::where('novel_request_id', $book->id)->orderByDesc('id')->limit(10)->get(),
                    'finderId' => 'wantedFinder',
                    'autoSearch' => request()->boolean('search'),
                ])
                @endif
            </div>
        @endif
    @endif
</div>

<script>
    document.querySelector('.book-wanted-upload')?.addEventListener('submit', (event) => {
        const button = event.currentTarget.querySelector('[type=submit]');
        if (button) { button.disabled = true; button.textContent = button.dataset.busyLabel || 'Uploading…'; }
    });
</script>
@endsection
