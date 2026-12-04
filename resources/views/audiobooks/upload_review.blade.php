@extends('layouts.app')

{{-- The owner's review of an audiobook a reader uploaded
     (AudiobookUploadController::review()): what the files say, a sample of
     each, the suggested book (or another, searched), duplicates, and
     Approve / Decline. --}}

@php
    $pending = $upload->status === \App\AudiobookUpload::STATUS_PENDING;
    $duration = !empty($probe['duration_ms']) ? \App\Audiobooks\AudiobookLibrary::humanDuration((int) $probe['duration_ms']) : null;
    $chapters = (array) ($probe['chapters'] ?? []);
    $fmt = function (int $ms) {
        $s = intdiv(max(0, $ms), 1000);
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    };
@endphp

@section('title', 'Review ' . $upload->displayTitle())

@section('content')
<div class="book-review abu-review">
    <div class="book-review-top">
        <a href="{{ route('downloads.index', ['tab' => 'attention']) }}" class="back-link">
            <x-icon name="chevron-left" :size="14" :stroke="1.5" /> Needs you
        </a>
        @if($pending && $queueLeft > 1)
            <span class="book-review-queue">{{ $queueLeft }} audiobooks waiting</span>
        @endif
        @if(session('success_link'))
            <a href="{{ session('success_link') }}" class="book-review-queue">Open the audiobook you just added</a>
        @endif
    </div>

    {{-- The server's checks, one way on every form: a field's under it, a summary here for several
         (or for one about no field, such as a refused add). Only the fields the page shows. --}}
    <x-form-errors :fields="$pending ? ['reason' => 'declineReason'] : []" />

    @if(!$pending)
        <div class="alert {{ $upload->status === 'approved' ? 'alert-success' : 'alert-secondary' }}" role="status" id="uploadDecided">
            @switch($upload->status)
                @case('approved')
                    This audiobook is in the library.
                    @if($imported && !$imported->trashed()) <a href="{{ route('audiobooks.show', $imported->id) }}">Open “{{ $imported->title }}”</a>@endif
                    @break
                @case('declined')
                    This upload was declined{{ $upload->decline_reason ? ': ' . $upload->decline_reason : '.' }} Its files were deleted.
                    @break
                @case('failed')
                    This upload failed: {{ $upload->error ?: 'the files could not be used.' }}
                    @break
                @default
                    This upload is not finished yet ({{ strtolower($upload->statusLabel()) }}).
            @endswitch
        </div>
    @endif

    @if($pending && $duplicate)
        <section class="book-existing" aria-labelledby="duplicateTitle" id="uploadDuplicate">
            <div class="book-existing-main">
                @if($duplicate->trashed())
                    {{-- Removed before: adding it puts it back (AudiobookUploads::approve()); it has no page to link to. --}}
                    <h2 class="book-existing-title" id="duplicateTitle">Removed from the library before</h2>
                    <p class="mb-2">These are the same files as “{{ $duplicate->title }}”, which was removed from the library{{ $duplicate->deleted_at ? ' on ' . $duplicate->deleted_at->format('j M Y') : '' }}. Adding it puts it back, and anyone who had started it picks up where they left off.</p>
                @else
                    <h2 class="book-existing-title" id="duplicateTitle">Already in the library</h2>
                    <p class="mb-2">These are the same files as <a href="{{ route('audiobooks.show', $duplicate->id) }}"><strong>{{ $duplicate->title }}</strong></a>{{ $duplicate->novel ? ' (the audiobook of “' . $duplicate->novel->name . '”)' : '' }}.</p>
                    <form method="POST" action="{{ route('audiobooks.uploads.use_existing', $upload->id) }}" class="d-inline">
                        @csrf
                        <input type="hidden" name="audiobook_id" value="{{ $duplicate->id }}">
                        <button type="submit" class="btn btn-primary btn-sm">Use the existing one</button>
                    </form>
                    <span class="form-text">{{ $uploader?->name ?? 'The reader' }} is told it is in the library, and these files are deleted.</span>
                @endif
            </div>
        </section>
    @endif

    {{-- The files at a glance --}}
    <section class="book-file-strip" aria-labelledby="fileTitle">
        <div class="cover book-file-cover {{ $cover ? '' : 'abu-cover-empty' }}">
            @if($cover)
                <img src="{{ $cover }}" alt="The files’ cover">
            @else
                <x-icon name="headphones" :size="24" :stroke="1.5" />
                <span class="visually-hidden">No cover in the files</span>
            @endif
        </div>
        <div class="book-file-main">
            <span class="page-head-kicker">Uploaded by {{ $uploader?->name ?? 'someone' }}{{ $upload->created_at ? ' · ' . $upload->created_at->diffForHumans() : '' }}</span>
            <h1 class="book-file-title" id="fileTitle">{{ $probe['title'] ?? $upload->displayTitle() }}</h1>
            <p class="book-file-facts">
                {{ $probe['author'] ?? 'No author in the files' }}
                · {{ !empty($probe['narrator']) ? 'read by ' . $probe['narrator'] : 'no narrator in the files' }}
                @if($duration) · {{ $duration }} @endif
                · {{ (int) ($probe['parts'] ?? $audioFiles->count()) }} {{ \Illuminate\Support\Str::plural('file', (int) ($probe['parts'] ?? $audioFiles->count())) }}
                · {{ (int) ($probe['chapter_count'] ?? count($chapters)) }} {{ \Illuminate\Support\Str::plural('chapter', (int) ($probe['chapter_count'] ?? count($chapters))) }}{{ !empty($probe['embedded_chapters']) ? '' : ' (one per file)' }}
                · {{ \App\Audiobooks\AudiobookUploads::human((int) $upload->total_bytes) }}
                @if(!empty($probe['year'])) · {{ $probe['year'] }} @endif
            </p>
            @if($upload->note)
                <p class="book-file-note"><span class="req-row-label">{{ $uploader?->name ? $uploader->name . '’s' : 'Their' }} note:</span> {{ $upload->note }}</p>
            @endif
            {{-- One of several books sent as one upload (AudiobookUploads::split()): the others still there,
                 a link to review each one waiting, the rest named with how they ended. --}}
            @if($bundleOthers->isNotEmpty())
                <p class="book-file-note" id="uploadBundle">
                    Uploaded together with {{ $bundleOthers->count() }} other {{ \Illuminate\Support\Str::plural('audiobook', $bundleOthers->count()) }}{{ $bundleFolder ? ' from “' . $bundleFolder . '”' : '' }}:
                    @foreach($bundleOthers as $other)
                        @if($other->status === \App\AudiobookUpload::STATUS_PENDING)
                            <a href="{{ route('audiobooks.uploads.review', $other->id) }}">{{ $other->displayTitle() }}</a>@else{{ $other->displayTitle() }} ({{ strtolower($other->statusLabel(true)) }})@endif{{ $loop->last ? '.' : ',' }}
                    @endforeach
                </p>
            @endif

            @if($pending && $audioFiles->isNotEmpty())
                <div class="abu-sample">
                    <span class="req-row-label">Sample (30 seconds):</span>
                    @php $first = $audioFiles->first(); @endphp
                    <audio controls preload="none" src="{{ route('audiobooks.uploads.sample', [$upload->id, $first['index']]) }}#t=0,30" id="uploadSample" aria-label="Sample of {{ $first['name'] }}"></audio>
                </div>
            @endif

            <details class="book-file-inspect">
                <summary>Files and chapters</summary>
                <div class="book-file-inspect-body">
                    <ol class="book-file-labels" aria-label="Files">
                        @foreach($audioFiles as $f)
                            <li>
                                {{ $f['name'] }} <span class="text-muted">({{ \App\Audiobooks\AudiobookUploads::human((int) $f['size']) }})</span>
                                @if($pending && !empty($f['path']))
                                    · <a href="{{ route('audiobooks.uploads.sample', [$upload->id, $f['index']]) }}" target="_blank" rel="noopener">play</a>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                    @if($chapters !== [])
                        <ol class="book-file-labels" aria-label="Chapters">
                            @foreach(array_slice($chapters, 0, 60) as $c)
                                <li><span class="mono-num">{{ $fmt((int) $c['start_ms']) }}</span> {{ $c['title'] }}</li>
                            @endforeach
                            @if(count($chapters) > 60)<li class="text-muted">… and {{ count($chapters) - 60 }} more</li>@endif
                        </ol>
                    @endif
                    @if(!empty($probe['description']))
                        <blockquote class="book-file-excerpt">{{ \Illuminate\Support\Str::limit($probe['description'], 600) }}</blockquote>
                    @endif
                </div>
            </details>
        </div>
    </section>

    @if($pending)
    <div class="book-review-work">
        <section class="book-review-panel" aria-labelledby="whichBookTitle">
            <h2 class="req-section-title" id="whichBookTitle">Which book is it?</h2>
            {{-- Where "Use this" goes: the same page with that book chosen (and the search kept). --}}
            @php
                $use = fn($book) => route('audiobooks.uploads.review', array_filter([$upload->id, 'novel_id' => $book->id, 'q' => $searched ? $q : null]));
            @endphp
            {{-- The search first, then ONE list under it: the suggestion (and the chosen book) on top,
                 the books found after them. One list, so a series reads whole: with the suggestion
                 set apart above the search box, "book 2" looked missing from the books found. --}}
            <form method="GET" action="{{ route('audiobooks.uploads.review', $upload->id) }}" class="abu-search" role="search">
                <label for="uploadBookSearch" class="form-label">Search your library</label>
                <div class="abu-search-row">
                    <input type="search" name="q" id="uploadBookSearch" class="form-control" placeholder="Title, author or both" value="{{ $q }}">
                    {{-- A new search keeps the book already chosen. --}}
                    @if($chosen && (!$suggested || $chosen->id !== $suggested->id))
                        <input type="hidden" name="novel_id" value="{{ $chosen->id }}">
                    @endif
                    <button type="submit" class="btn btn-secondary"><x-icon name="search" :size="14" /> Search</button>
                </div>
                {{-- What is searched: an audiobook is linked to an ebook the library has, not to a catalogue's entry. --}}
                <span class="form-text" id="uploadSearchScope">Only ebooks in your library are listed: an audiobook is linked to a book you have.</span>
            </form>

            @if($picks->isEmpty() && !$searched)
                <p class="form-text mb-0" id="uploadNoBook">
                    Your library has no ebook with this title and author, so there is no book to link it to yet.
                    Search in case it is under another name. Otherwise add it standalone: on its page,
                    “Match to a book” lets you ask Novarr to find the ebook, and links the two when it arrives.
                </p>
            @endif

            @if($picks->isNotEmpty() || $searched)
                <ul class="book-review-matches" aria-label="Books to choose from" id="uploadBooks">
                    @foreach($picks as $p)
                        @include('audiobooks._upload_match', [
                            'book' => $p,
                            'note' => $suggested && $p->id === $suggested->id ? ($upload->novel_id ? 'Uploaded for this book' : 'Novarr suggests') : null,
                            'link' => $use($p),
                            'isChosen' => $chosen && $chosen->id === $p->id,
                            'hasAudiobook' => isset($linked[$p->id]),
                        ])
                    @endforeach
                    @if($searched)
                        @if($closest)
                            <li class="book-match-empty" data-search-closest>No book matches every word of “{{ $q }}”. Closest:</li>
                        @endif
                        @forelse($results as $r)
                            @include('audiobooks._upload_match', [
                                'book' => $r,
                                'note' => null,
                                'link' => $use($r),
                                'isChosen' => $chosen && $chosen->id === $r->id,
                                'hasAudiobook' => isset($linked[$r->id]),
                            ])
                        @empty
                            <li class="book-match-empty" id="uploadNoResults">
                                @if($found > 0)
                                    Nothing else in your library matches “{{ $q }}”.
                                @else
                                    No ebook in your library matches “{{ $q }}”. Try fewer words, or the author’s surname.
                                    If the library does not have the book, add the audiobook standalone: on its page,
                                    “Match to a book” lets you ask Novarr to find the ebook.
                                @endif
                            </li>
                        @endforelse
                    @endif
                </ul>
            @endif
        </section>

        <aside class="book-review-panel book-review-apply abu-decide" aria-labelledby="decideTitle">
            <h2 class="req-section-title" id="decideTitle">Add it</h2>
            @if($chosen)
                <div class="abu-decide-book" id="uploadChosen">
                    <x-cover :novel="$chosen" size="sm" decorative class="abu-match-cover" />
                    <p class="mb-0">As the audiobook of <strong>{{ $chosen->name }}</strong>{{ $chosen->author ? ' · ' . $chosen->author : '' }}.</p>
                </div>
                @if($bookAudiobooks->count() === 1)
                    <div class="alert alert-warning" role="status" id="bookHasAudiobook">
                        “{{ $chosen->name }}” already has an audiobook: <a href="{{ route('audiobooks.show', $bookAudiobook->id) }}">{{ $bookAudiobook->title }}</a>.
                        Replace it with this one (the old one is removed from the library, its files kept), add this one as another part (a collection whose stories each have an audiobook), or keep the existing one.
                    </div>
                @elseif($bookAudiobooks->count() > 1)
                    <div class="alert alert-warning" role="status" id="bookHasAudiobook">
                        “{{ $chosen->name }}” already has {{ $bookAudiobooks->count() }} audiobooks:
                        @foreach($bookAudiobooks as $part)<a href="{{ route('audiobooks.show', $part->id) }}">{{ $part->title }}</a>{{ $loop->last ? '.' : ', ' }}@endforeach
                        Add this one as another part, or keep one of them.
                    </div>
                @endif
                {{-- The ways to add it to this book, side by side: the usual one first. --}}
                <div class="abu-actions">
                    {{-- Replace only a book's one audiobook; with several, add another part or keep one. --}}
                    @if($bookAudiobooks->count() <= 1)
                        <form method="POST" action="{{ route('audiobooks.uploads.approve', $upload->id) }}">
                            @csrf
                            <input type="hidden" name="novel_id" value="{{ $chosen->id }}">
                            @if($bookAudiobook)
                                <input type="hidden" name="replace" value="1">
                                <button type="submit" class="btn btn-primary" id="approveReplace">Replace it with this one</button>
                            @else
                                <button type="submit" class="btn btn-primary" id="approveBtn">Add to the library</button>
                            @endif
                        </form>
                    @endif
                    @if($bookAudiobooks->isNotEmpty())
                        <form method="POST" action="{{ route('audiobooks.uploads.approve', $upload->id) }}">
                            @csrf
                            <input type="hidden" name="novel_id" value="{{ $chosen->id }}">
                            <input type="hidden" name="add" value="1">
                            <button type="submit" class="btn {{ $bookAudiobooks->count() > 1 ? 'btn-primary' : 'btn-secondary' }}" id="approveAdd">Add as another part</button>
                        </form>
                        <form method="POST" action="{{ route('audiobooks.uploads.use_existing', $upload->id) }}">
                            @csrf
                            <input type="hidden" name="audiobook_id" value="{{ $bookAudiobook->id }}">
                            <button type="submit" class="btn btn-secondary">Keep the existing one{{ $bookAudiobooks->count() > 1 ? ' (' . $bookAudiobook->title . ')' : '' }}</button>
                        </form>
                    @endif
                </div>
            @endif
            @unless($chosen)
                <p class="form-text mb-0">No book is chosen. Choose one, or add it on its own.</p>
            @endunless
            <form method="POST" action="{{ route('audiobooks.uploads.approve', $upload->id) }}" class="abu-standalone">
                @csrf
                <input type="hidden" name="standalone" value="1">
                <button type="submit" class="btn {{ $chosen ? 'btn-secondary btn-sm' : 'btn-primary' }}" id="approveStandalone">Add it standalone (no book)</button>
                <span class="form-text">It gets its own page under Audiobooks, linked to no book.</span>
            </form>

            <form method="POST" action="{{ route('audiobooks.uploads.decline', $upload->id) }}" class="abu-decline" novalidate>
                @csrf
                <label for="declineReason" class="form-label">Decline (the reader sees the reason)</label>
                <textarea name="reason" id="declineReason" class="form-control mb-2 @error('reason') is-invalid @enderror" rows="2" maxlength="500" placeholder="Optional: poor sound, wrong book, incomplete…" @invalid('reason', 'declineReason')></textarea>
                <x-field-error field="reason" input="declineReason" class="mb-2" />
                <button type="submit" class="btn btn-danger btn-sm" id="declineBtn">Decline and delete the files</button>
            </form>
        </aside>
    </div>
    @endif
</div>
@endsection
