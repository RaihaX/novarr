@extends('layouts.app')

{{-- Admin: Manage audiobooks (App\Http\Controllers\AudiobookController::manage()).
     The header ("Scan now", totals, last scan) and the alerts, then either
     - ?for=: only the match panel of one audiobook (a book search to match it,
       or leave it standalone; a book with audiobooks takes another as a part;
       the collections it is probably a part of, $searchSuggestions; "Closest:" when
       no book has every word; "Ask for the ebook" without a book, or the line of
       the request it waits on, $askedEbook), with Back
       (to the shelf with return=shelf); or
     - three tabs, the site's one tabs look as the Requests page's tablist (.nv-tabs, resources/js/page-tabs.js;
       the server paints $tab, ?tab= keeps a choice): Inbox (waiting and failed
       entries, the duplicate copies with "Remove this copy", the seeding ones folded away), Asked for (pending audiobook
       requests, "mark ready" for one the library has: $inLibrary) and, with
       downloads on, Find a download (?request= for one request). --}}

@section('title', 'Audiobook inbox')
@section('content')
@php
    $h = fn ($bytes) => \App\Support\Bytes::human($bytes);
    $dur = fn ($ms) => \App\Audiobooks\AudiobookLibrary::humanDuration((int) $ms);
    $stateLabel = [
        \App\Audiobooks\AudiobookInbox::COPYING => 'Still copying',
        \App\Audiobooks\AudiobookInbox::SETTLING => 'Settling',
        \App\Audiobooks\AudiobookInbox::READY => 'Ready: next scan',
        \App\Downloads\AudiobookGrabs::DOWNLOADING => 'Downloading',
        \App\Downloads\AudiobookGrabs::SEEDING => 'Seeding',
    ];
    $last = $status['last_scan'];
@endphp
<div class="ab-page ab-manage">
<div class="page-head">
    <div class="page-head-titles">
        <h1 class="page-title mb-0">Audiobook inbox</h1>
        <p class="page-head-sub mb-0">
            Drop an audiobook (an <code>.m4b</code>, <code>.mp3</code>… file, or a folder of them) into
            <code>{{ $status['inbox'] }}</code>. Every ten minutes the ones whose copy has finished
            (unchanged for {{ $dur($status['settle_seconds'] * 1000) }}) are moved into <code>{{ $root }}</code> and matched to their book.
        </p>
    </div>
    <div class="page-head-actions">
        <a href="{{ route('audiobooks.index') }}" class="btn btn-secondary">Audiobooks</a>
        <form method="POST" action="{{ route('audiobooks.manage.scan') }}">
            @csrf
            <button type="submit" class="btn btn-primary" id="scanNow"><x-icon name="refresh-cw" :size="14" /> Scan now</button>
        </form>
    </div>
</div>

{{-- The layout shows the flashed success / error message (layouts.app): not repeated here. --}}
@if($status['problem'])<div class="alert alert-danger" role="alert" id="probeProblem">{{ $status['problem'] }} Nothing is imported until then; the inbox is left as it is.</div>@endif

<div class="ab-manage-totals" id="audiobookTotals">
    <span><span class="mono-num">{{ number_format($totals['count']) }}</span> {{ Str::plural('audiobook', $totals['count']) }}</span>
    <span><span class="mono-num">{{ number_format($totals['matched']) }}</span> matched to a book</span>
    <span>{{ $dur($totals['duration_ms']) }} of listening</span>
    <span>{{ $h($totals['size_bytes']) }}</span>
    <span>
        Last scan:
        @if($last)
            {{ \Carbon\Carbon::parse($last['at'])->diffForHumans() }}
            ({{ $last['imported'] }} imported, {{ $last['failed'] }} failed, {{ $last['waiting'] }} waiting)
        @else
            not yet
        @endif
    </span>
</div>

@if($searchFor)
{{-- Matching one audiobook to a book, alone on the page (?return=shelf: opened from the shelf, every form carries it back). --}}
@php $abReturn = request('return') === 'shelf'; @endphp
<p class="ab-manage-back">
    <a href="{{ $abReturn ? route('audiobooks.index', \App\Audiobook::whereNull('novel_id')->exists() ? ['filter' => 'nobook'] : []) : route('audiobooks.manage') }}" id="matchBack"><x-icon name="chevron-left" :size="14" /> Back{{ $abReturn ? ' to Audiobooks' : '' }}</a>
</p>
<section aria-labelledby="matchTitle" class="mb-4" id="matchPanel">
    <h2 class="panel-title" id="matchTitle">Which book is “{{ $searchFor->title }}”?</h2>
    <p class="ab-empty">{{ $searchFor->author ?? 'No author in its tags' }} · {{ $dur($searchFor->duration_ms) }} · from “{{ $searchFor->source_name }}”@if($searchFor->match_note) · {{ ucfirst($searchFor->match_note) }}@endif</p>
    <div class="ab-match-tools">
        <a href="{{ route('audiobooks.show', $searchFor->id) }}" class="btn btn-sm btn-ghost">Play</a>
        {{-- Only here now that the manage page has no list of audiobooks: return= brings it back to this panel. --}}
        @include('audiobooks._lookup', ['a' => $searchFor, 'lookupReturn' => $abReturn ? 'shelf' : 'match'])
    </div>
    <form method="GET" action="{{ route('audiobooks.manage') }}" class="ab-search" role="search">
        <input type="hidden" name="for" value="{{ $searchFor->id }}">
        @if($abReturn)<input type="hidden" name="return" value="shelf">@endif
        <input type="search" name="q" class="form-control" placeholder="Title or series" aria-label="Title of the book" value="{{ $q }}">
        {{-- Its own parameter (AudiobookMatcher::searchBooksDetailed()'s $author): filled in from the audiobook, empty searches by title alone. --}}
        <input type="search" name="author" class="form-control ab-search-author" placeholder="Author" aria-label="Author of the book" value="{{ $qAuthor }}">
        <button type="submit" class="btn btn-secondary">Search books</button>
    </form>
    @if($searchSuggestions->isNotEmpty())
        {{-- Named after its series: probably a collection it is a part of (AudiobookMatcher::suggestions()). --}}
        <ul class="ab-list" id="matchSuggestions">
            @foreach($searchSuggestions as $book)
                <li class="ab-row" data-suggested-book="{{ $book->id }}">
                    <div class="ab-row-cover">@if($c = $book->coverUrl('sm'))<img src="{{ $c }}" alt="" loading="lazy">@endif</div>
                    <div class="ab-row-body">
                        <span class="ab-row-title">Looks like part of “{{ $book->name }}”</span>
                        <span class="ab-row-meta">{{ $book->author ?: 'Unknown author' }} · named after its series, {{ $searchFor->series }}</span>
                    </div>
                    <div class="ab-row-actions">
                        <form method="POST" action="{{ route('audiobooks.manage.match', $searchFor->id) }}">
                            @csrf
                            @if($abReturn)<input type="hidden" name="return" value="shelf">@endif
                            <input type="hidden" name="novel_id" value="{{ $book->id }}">
                            <button type="submit" class="btn btn-sm btn-primary">Add it to that book</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @if($closest)
        {{-- No book has every word: the closest instead (AudiobookMatcher::searchBooksDetailed()). --}}
        <p class="ab-empty" id="matchClosest">No book matches every word of “{{ $q }}”{{ $qAuthor !== '' ? ' by ' . $qAuthor : '' }}. Closest:</p>
    @endif
    <ul class="ab-list" id="matchResults">
        @forelse($results as $book)
            @php
                // The book's audiobooks in listening order, this one apart.
                $bookParts = $parts[$book->id] ?? [];
                $isMine = collect($bookParts)->contains('id', $searchFor->id);
                $others = array_values(array_filter($bookParts, fn ($p) => $p['id'] !== $searchFor->id));
            @endphp
            <li class="ab-row">
                <div class="ab-row-cover">@if($c = $book->coverUrl('sm'))<img src="{{ $c }}" alt="" loading="lazy">@endif</div>
                <div class="ab-row-body">
                    <span class="ab-row-title">{{ $book->name }}</span>
                    <span class="ab-row-meta">{{ $book->author ?: 'Unknown author' }}@if($book->series) · {{ $book->series }}@endif</span>
                    @if(!$isMine && $others !== [])
                        <span class="ab-row-meta">Has {{ count($others) }} {{ Str::plural('audiobook', count($others)) }}: {{ implode(', ', array_column($others, 'title')) }}</span>
                    @endif
                </div>
                <div class="ab-row-actions">
                    @if($isMine)
                        <span class="ab-row-meta">Matched</span>
                    @else
                        <form method="POST" action="{{ route('audiobooks.manage.match', $searchFor->id) }}">
                            @csrf
                            @if($abReturn)<input type="hidden" name="return" value="shelf">@endif
                            <input type="hidden" name="novel_id" value="{{ $book->id }}">
                            <button type="submit" class="btn btn-sm {{ $others !== [] || $closest ? 'btn-secondary' : 'btn-primary' }}">{{ $others !== [] ? 'Add as another part' : 'It’s this one' }}</button>
                        </form>
                    @endif
                </div>
            </li>
        @empty
            <li class="ab-row"><span class="ab-row-meta">No book in the library matches “{{ $q }}”{{ $qAuthor !== '' ? ' by ' . $qAuthor : '' }}.</span></li>
        @endforelse
    </ul>
    @if($searchFor->novel_id === null)
        {{-- Its ebook is not in the library: ask for it (AudiobookController::askEbook(), a wanted book Novarr looks
             for); the audiobook is matched to it when it arrives. While that request waits, only a line saying so. --}}
        @if($askedEbook)
            <p class="ab-empty" id="askEbookWaiting">
                Ebook asked for: “{{ $askedEbook->title }}”. This audiobook is matched to it when it arrives.
                <a href="{{ route('requests.index') }}">See Requests</a>
            </p>
        @else
            @php $askPrimary = $results->isEmpty() || $closest; @endphp
            <ul class="ab-list" id="askEbook">
                <li class="ab-row">
                    <form method="POST" action="{{ route('audiobooks.manage.ask_ebook', $searchFor->id) }}" class="d-flex flex-wrap gap-2 align-items-center w-100">
                        @csrf
                        @if($abReturn)<input type="hidden" name="return" value="shelf">@endif
                        <x-form-errors class="w-100 mb-0" :fields="['title' => 'askEbookTitle', 'author' => 'askEbookAuthor']" />
                        <div class="ab-row-body">
                            <span class="ab-row-title">Not in the library?</span>
                            <span class="ab-row-meta">Novarr looks for the ebook, and matches this audiobook to it when it arrives.</span>
                        </div>
                        <div>
                            <label for="askEbookTitle" class="visually-hidden">Title of the ebook</label>
                            <input type="text" name="title" id="askEbookTitle" class="form-control form-control-sm @error('title') is-invalid @enderror" maxlength="255" placeholder="Title"
                                   value="{{ old('title', \App\Audiobooks\AudiobookMatcher::cleanTitle((string) $searchFor->title)) }}" @invalid('title', 'askEbookTitle')>
                            <x-field-error field="title" input="askEbookTitle" />
                        </div>
                        <div>
                            <label for="askEbookAuthor" class="visually-hidden">Author of the ebook</label>
                            <input type="text" name="author" id="askEbookAuthor" class="form-control form-control-sm @error('author') is-invalid @enderror" maxlength="255" placeholder="Author"
                                   value="{{ old('author', $searchFor->author) }}" @invalid('author', 'askEbookAuthor')>
                            <x-field-error field="author" input="askEbookAuthor" />
                        </div>
                        <button type="submit" class="btn btn-sm {{ $askPrimary ? 'btn-primary' : 'btn-secondary' }}">Ask for the ebook</button>
                    </form>
                </li>
            </ul>
        @endif
    @endif
    <form method="POST" action="{{ route('audiobooks.manage.match', $searchFor->id) }}" class="d-flex gap-2 align-items-center">
        @csrf
        @if($abReturn)<input type="hidden" name="return" value="shelf">@endif
        <input type="hidden" name="standalone" value="1">
        <button type="submit" class="btn btn-secondary btn-sm">Leave it standalone</button>
        <span class="ab-row-meta">It plays with its own title, author and cover.</span>
    </form>
</section>
@else
@php
    // The tabs, in order (AudiobookController::MANAGE_TABS); Find a download only with downloads on.
    // Each count is in the tab's name in words; the badge itself is hidden from screen readers.
    // Duplicate copies count as something to look at (AudiobookDuplicates).
    $inboxCount = count($pending) + count($status['failed']) + count($duplicates);
    $abTabs = array_filter([
        'inbox' => ['label' => 'Inbox', 'count' => $inboxCount, 'words' => $inboxCount . ' to look at'],
        'asked' => ['label' => 'Asked for', 'count' => $waiting->count(), 'words' => $waiting->count() . ' waiting'],
        'find' => $downloads ? ['label' => 'Find a download', 'count' => 0, 'words' => ''] : null,
    ]);
@endphp
{{-- One row that scrolls sideways on a narrow screen (scroll-strip.js). --}}
<div class="nv-tabs" role="tablist" aria-label="Audiobook inbox" id="abManageTabs" data-page-tabs data-page-tab-keys="{{ implode(',', array_keys($abTabs)) }}" data-scroll-strip>
        @foreach($abTabs as $key => $t)
            <button type="button" role="tab" class="nv-tab{{ $tab === $key ? ' active' : '' }}" id="abTab-{{ $key }}" data-page-tab="{{ $key }}"
                    aria-controls="abPanel-{{ $key }}" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" tabindex="{{ $tab === $key ? '0' : '-1' }}"@if($t['count'] > 0) aria-label="{{ $t['label'] }}, {{ $t['words'] }}"@endif>{{ $t['label'] }}@if($t['count'] > 0) <span class="count-chip" data-tab-count="{{ $key }}" aria-hidden="true">{{ $t['count'] }}</span>@endif</button>
        @endforeach
</div>

{{-- Inbox: waiting entries (with what happens next), failed ones, the seeding ones folded away. --}}
<div class="req-panel ab-manage-panel" role="tabpanel" id="abPanel-inbox" aria-labelledby="abTab-inbox" tabindex="0" data-page-panel="inbox"@if($tab !== 'inbox') hidden @endif>
    @if($unmatchedCount > 0)
        <p class="ab-notice" id="audiobooksNoBookLine">
            {{ $unmatchedCount === 1 ? '1 audiobook has' : number_format($unmatchedCount) . ' audiobooks have' }} no book yet.
            <a href="{{ route('audiobooks.index', ['filter' => 'nobook']) }}">Match {{ $unmatchedCount === 1 ? 'it' : 'them' }} on the Audiobooks page.</a>
        </p>
    @endif

    {{-- Shown while something waits, and as the empty line when the inbox has nothing at all. --}}
    @if(count($pending) > 0 || (count($status['failed']) === 0 && count($seeding) === 0))
    <section aria-labelledby="inboxTitle">
        <h2 class="panel-title" id="inboxTitle">In the inbox <span class="count-chip">{{ count($pending) }}</span></h2>
        @if(count($pending) === 0)
            <p class="ab-empty">Nothing waiting.</p>
        @else
            <ul class="ab-list" id="inboxPending">
                @foreach($pending as $p)
                    <li class="ab-row" data-inbox-entry="{{ $p['name'] }}">
                        <div class="ab-row-body">
                            <span class="ab-row-title">{{ $p['name'] }}</span>
                            <span class="ab-row-meta">
                                {{ $p['kind'] === 'folder' ? 'Folder' : 'File' }} · {{ $p['audio_files'] }} audio {{ Str::plural('file', $p['audio_files']) }} · {{ $h($p['size_bytes']) }}
                                @if(!empty($p['note'])) · {{ $p['note'] }}@endif
                            </span>
                            {{-- What happens next (AudiobookInbox::nextStep()), so a wait does not look stuck. --}}
                            @if(!empty($p['next']))<span class="ab-row-meta ab-inbox-next" data-inbox-next>{{ $p['next'] }}.</span>@endif
                        </div>
                        <span class="chip-mono {{ $p['state'] === \App\Audiobooks\AudiobookInbox::READY ? 'chip-mono-success' : 'chip-mono-pending' }}">{{ $stateLabel[$p['state']] ?? $p['state'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
    @endif

    @if(count($status['failed']) > 0)
    <section aria-labelledby="failedTitle">
        <h2 class="panel-title" id="failedTitle">Not imported <span class="count-chip">{{ count($status['failed']) }}</span></h2>
        <p class="ab-empty">Moved to <code>{{ $status['inbox'] }}/_failed</code> with the reason beside it; nothing was deleted. Fix it, then Retry puts it back in the inbox; Delete removes one you do not need.</p>
        <ul class="ab-list" id="inboxFailed">
            @foreach($status['failed'] as $f)
                <li class="ab-row">
                    <div class="ab-row-body">
                        <span class="ab-row-title">{{ $f['name'] }}</span>
                        <span class="ab-row-meta">{{ $f['reason'] }}@if($f['failed_at']) · {{ \Carbon\Carbon::createFromTimestamp($f['failed_at'])->diffForHumans() }}@endif</span>
                    </div>
                    <div class="ab-row-actions">
                        <form method="POST" action="{{ route('audiobooks.manage.retry') }}" class="d-inline">
                            @csrf
                            <input type="hidden" name="name" value="{{ $f['name'] }}">
                            <button type="submit" class="btn btn-sm btn-secondary">Retry<span class="visually-hidden">: {{ $f['name'] }}</span></button>
                        </form>
                        {{-- For good: the files and the reason leave the failed folder (asked first). --}}
                        <form method="POST" action="{{ route('audiobooks.manage.discard') }}" class="d-inline"
                              data-confirm="Delete “{{ $f['name'] }}” from the failed folder? Its files are deleted for good. This cannot be undone." data-confirm-title="Delete it?" data-confirm-text="Delete">
                            @csrf
                            <input type="hidden" name="name" value="{{ $f['name'] }}">
                            <button type="submit" class="btn btn-sm btn-outline-danger" data-failed-delete>Delete<span class="visually-hidden">: {{ $f['name'] }}</span></button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
    @endif

    @if(count($duplicates) > 0)
    {{-- The same audiobook held twice (App\Audiobooks\AudiobookDuplicates): the same ASIN, or the same book and
         length, in one language. "Remove this copy" deletes its files; the listeners' places move to the copy kept
         (the group's oldest other copy, App\Audiobooks\AudiobookRemoval). --}}
    <section aria-labelledby="duplicatesTitle" id="duplicates">
        <h2 class="panel-title" id="duplicatesTitle">Duplicate copies <span class="count-chip">{{ count($duplicates) }}</span></h2>
        <p class="ab-empty">The same audiobook is in the library more than once. Keep one copy: removing another deletes its files, and its listeners' places, bookmarks and listening time move to the copy kept.</p>
        @foreach($duplicates as $group)
            @php
                $first = $group[0];
                $groupLanguage = \App\Audiobooks\AudiobookLanguage::name(\App\Audiobooks\AudiobookDuplicates::language($first->language));
            @endphp
            <div class="ab-dup-group" data-duplicate-group="{{ implode(',', array_map(fn ($a) => $a->id, $group)) }}">
                <h3 class="ab-dup-title">{{ $first->displayTitle() }}</h3>
                <p class="ab-row-meta">{{ $first->displayAuthor() ?? 'Unknown author' }} · {{ $groupLanguage }} · {{ count($group) }} copies</p>
                <ul class="ab-list">
                    @foreach($group as $copy)
                        @php
                            $info = $duplicateDetails[$copy->id] ?? ['source' => 'from the inbox', 'listeners' => 0];
                            // Kept: the group's oldest copy other than this one.
                            $keeper = collect($group)->first(fn ($a) => $a->id !== $copy->id);
                            $copySize = \App\Audiobooks\AudiobookRemoval::size((int) $copy->size_bytes);
                            $copyParts = (int) ($copy->parts_count ?? 0);
                        @endphp
                        <li class="ab-row" data-duplicate-copy="{{ $copy->id }}">
                            <div class="ab-row-body">
                                <span class="ab-row-title"><a href="{{ route('audiobooks.show', $copy->id) }}">{{ $copy->title }}</a> <span class="ab-row-meta d-inline">#{{ $copy->id }}</span></span>
                                <span class="ab-row-meta">
                                    Added {{ $copy->added_at ? \App\Audiobooks\AudiobookRemoval::day($copy->added_at) : 'at an unknown time' }}, {{ $info['source'] }}@if($copy->source_name) (“{{ $copy->source_name }}”)@endif
                                </span>
                                <span class="ab-row-meta">
                                    {{ $copySize }} · {{ $copyParts }} {{ Str::plural('part', $copyParts) }} · {{ $dur($copy->duration_ms) }}
                                    · {{ $info['listeners'] === 0 ? 'no listener has a place in it' : ($info['listeners'] === 1 ? '1 listener has a place in it' : $info['listeners'] . ' listeners have a place in it') }}
                                </span>
                            </div>
                            @if($keeper)
                                <form method="POST" action="{{ route('audiobooks.manage.remove', $copy->id) }}" class="ab-row-actions"
                                      data-confirm="Remove this copy of “{{ $copy->title }}” ({{ $copySize }})? Its files are deleted and cannot be brought back. Listening positions move to the other copy."
                                      data-confirm-title="Remove this copy?" data-confirm-text="Remove">
                                    @csrf
                                    <input type="hidden" name="keep" value="{{ $keeper->id }}">
                                    <button type="submit" class="btn btn-sm btn-secondary">Remove this copy</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    </section>
    @endif

    @if(count($seeding) > 0)
        {{-- Imported already; the torrent stays only to seed: nothing to do, so folded away. --}}
        <details class="ab-seeding" id="inboxSeeding">
            <summary>{{ count($seeding) }} imported already, still seeding</summary>
            <ul class="ab-list">
                @foreach($seeding as $p)
                    <li class="ab-row" data-inbox-entry="{{ $p['name'] }}">
                        <div class="ab-row-body">
                            <span class="ab-row-title">{{ $p['name'] }}</span>
                            <span class="ab-row-meta">
                                {{ $p['kind'] === 'folder' ? 'Folder' : 'File' }} · {{ $p['audio_files'] }} audio {{ Str::plural('file', $p['audio_files']) }} · {{ $h($p['size_bytes']) }}
                                @if(!empty($p['note'])) · {{ $p['note'] }}@endif
                            </span>
                        </div>
                        <span class="chip-mono chip-mono-pending">{{ $stateLabel[$p['state']] ?? $p['state'] }}</span>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif
</div>

{{-- Asked for: the readers' audiobook requests waiting to arrive. --}}
<div class="req-panel ab-manage-panel" role="tabpanel" id="abPanel-asked" aria-labelledby="abTab-asked" tabindex="0" data-page-panel="asked"@if($tab !== 'asked') hidden @endif>
    <section aria-labelledby="audiobookRequestsTitle">
        <h2 class="panel-title visually-hidden" id="audiobookRequestsTitle">Asked for by readers</h2>
        @if($waiting->isEmpty())
            <p class="ab-empty">No reader is waiting for an audiobook.</p>
        @else
            <p class="ab-empty">Approved by themselves when an audiobook of the same title arrives (downloaded, dropped into the inbox, or matched to their book).</p>
            <ul class="ab-list" id="audiobookRequests">
                @foreach($waiting as $req)
                    @php $have = $inLibrary[$req->id]['audiobook'] ?? null; @endphp
                    <li class="ab-row" data-request="{{ $req->id }}">
                        <div class="ab-row-body">
                            <span class="ab-row-title">{{ $req->title }}</span>
                            <span class="ab-row-meta">{{ $req->author ?: 'Audiobook' }} · asked {{ $req->created_at?->diffForHumans() }}@if($req->isUnreleased()) · <span class="wanted-held">not out yet: out {{ $req->release_date->format('j M Y') }}</span>@endif</span>
                            @if($have)
                                {{-- The library has it already (Requests::libraryAudiobooksFor()). --}}
                                <span class="ab-row-meta ab-in-library" data-in-library="{{ $have->id }}">Already in the library: <a href="{{ route('audiobooks.show', $have->id) }}">{{ $have->title }}</a></span>
                            @endif
                        </div>
                        <div class="ab-row-actions">
                            @if($have)
                                <form method="POST" action="{{ route('audiobooks.manage.request_ready', $req->id) }}">
                                    @csrf
                                    <input type="hidden" name="audiobook_id" value="{{ $have->id }}">
                                    <button type="submit" class="btn btn-sm btn-primary">It’s in the library: mark ready</button>
                                </form>
                            @endif
                            {{-- Not out yet (Coming soon): nothing to search for before its day. --}}
                            @if($downloads && !$req->isUnreleased())
                                <a class="btn btn-sm btn-secondary" href="{{ route('audiobooks.manage', ['request' => $req->id, 'search' => 1]) }}#audiobookSearch">Choose<span class="visually-hidden">: {{ $req->title }}</span></a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>

@if($downloads)
{{-- Find a download: search Usenet & torrents for an audiobook (App\Downloads), and the recent audiobook downloads;
     ?request= searches for a reader's audiobook request (a grab is bound to it, and to its book when one matched). --}}
<div class="req-panel ab-manage-panel" role="tabpanel" id="abPanel-find" aria-labelledby="abTab-find" tabindex="0" data-page-panel="find"@if($tab !== 'find') hidden @endif>
<div id="audiobookSearch">
    @if($requestFor && $requestFor->isUnreleased())
        {{-- Coming soon: nothing to search for before its day (the server refuses it too). --}}
        <p class="alert alert-info" role="status" id="audiobookNotOutYet">{{ \App\Downloads\WantedList::notOutYetMessage($requestFor) }}</p>
        <p class="form-text"><a href="{{ route('audiobooks.manage', ['tab' => 'find']) }}#audiobookSearch">Search for another audiobook</a></p>
    @else
    @include('downloads._finder', [
        'kind' => 'audiobook',
        'query' => $requestFor ? \App\Downloads\DownloadSearch::defaultQuery($requestFor, null, 'audiobook') : '',
        'requestId' => $requestFor?->id,
        'novelId' => $requestFor ? $requestBookId : null,
        'grabs' => $requestFor
            ? \App\DownloadGrab::where('kind', 'audiobook')->where('novel_request_id', $requestFor->id)->orderByDesc('id')->limit(15)->get()
            : \App\DownloadGrab::where('kind', 'audiobook')->orderByDesc('id')->limit(15)->get(),
        'heading' => $requestFor ? "Search for the audiobook of \u{201C}{$requestFor->title}\u{201D}" : 'Search for an audiobook',
        'finderId' => 'audiobookManageFinder',
        'autoSearch' => $requestFor !== null && request()->boolean('search'),
    ])
    @endif
    <p class="form-text"><a href="{{ route('downloads.index') }}">All downloads</a> · <a href="{{ route('downloads.index', ['tab' => 'wanted']) }}">Wanted audiobooks</a></p>
</div>
</div>
@endif
@endif
</div>
@endsection
