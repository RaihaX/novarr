@extends('layouts.app')

{{-- Admin: Activity for searching Usenet & torrents (App\Downloads), Sonarr
     style: Queue (with live progress), History, Wanted, Blocklist, Settings
     (App\Http\Controllers\DownloadController::index()). --}}

@section('title', 'Downloads')

@section('content')
@php
    $h = fn ($bytes) => \App\Support\Bytes::human($bytes);
    $tabs = ['attention' => 'Needs you', 'queue' => 'Queue', 'seeding' => 'Seeding', 'history' => 'History', 'wanted' => 'Wanted', 'blocklist' => 'Blocklist', 'settings' => 'Settings'];
    $counts = ['attention' => \App\Http\Controllers\DownloadController::attentionCount($attention), 'queue' => $queue->count(), 'wanted' => $wanted->where('monitored', true)->count(), 'blocklist' => $blocklist->count()];
    // What a grab was for, by its kind: a request (audiobook, comic, book),
    // else the book its audiobook is for or the series whose missing issues it fills.
    $targetOf = function ($grab) {
        if ($grab->request && $grab->request->isAudiobook()) return ['Audiobook asked for: ' . $grab->request->title, route('audiobooks.manage', ['request' => $grab->request->id])];
        if ($grab->request && $grab->request->isComic()) return ['Comic asked for: ' . $grab->request->title, route('requests.index')];
        if ($grab->request) return ['Wanted: ' . $grab->request->title, route('books.review', $grab->request->id)];
        if ($grab->novel) return [match ($grab->kind) {
            'audiobook' => 'Audiobook of ' . $grab->novel->name,
            'comic' => 'Missing issues of ' . $grab->novel->name,
            default => \App\Downloads\Downloads::kindLabel($grab->kind) . ' for ' . $grab->novel->name,
        }, route('novels.show', $grab->novel->id)];
        return [null, null];
    };
@endphp
<div class="dl-page">
<div class="page-head">
    <div class="page-head-titles">
        <h1 class="page-title mb-0">Downloads</h1>
        <p class="page-head-sub mb-0">
            Books, audiobooks and comics from every Prowlarr indexer: usenet through NZBGet, torrents through Transmission (they keep seeding).
            @if($lastPoll) Last checked {{ \Carbon\Carbon::parse($lastPoll['at'])->diffForHumans() }}. @endif
            Searches today: <span class="mono-num" id="searchBudget">{{ $budget['used'] }} / {{ $budget['cap'] }}</span>.
        </p>
    </div>
    <div class="page-head-actions">
        <form method="POST" action="{{ route('downloads.poll') }}">
            @csrf
            <button type="submit" class="btn btn-secondary" id="pollNow"><x-icon name="refresh-cw" :size="14" /> Check now</button>
        </form>
    </div>
</div>

{{-- An inbox Novarr cannot read: why a completed download was not imported. --}}
@include('partials.inbox-warnings', ['inbox_problems' => $inbox_problems ?? []])

@unless($enabled)
    <div class="alert alert-warning" role="status" id="downloadsOff">
        Searching is off: set <code>NOVARR_PROWLARR_URL</code> and <code>NOVARR_PROWLARR_API_KEY</code>
        (and <code>NOVARR_NZBGET_URL</code> / <code>NOVARR_TRANSMISSION_URL</code> for the download clients).
    </div>
@endunless
@if($enabled && !$clients['nzbget'] && !$clients['transmission'])
    <div class="alert alert-warning" role="status">No download client is set up: results can be searched but not grabbed.</div>
@endif

<nav class="nv-tabs" aria-label="Downloads" data-scroll-strip>
    @foreach($tabs as $key => $label)
        <a href="{{ route('downloads.index', ['tab' => $key]) }}" class="nv-tab" @if($tab === $key) aria-current="page" @endif>
            {{ $label }}@if(isset($counts[$key]) && $counts[$key] > 0) <span class="count-chip">{{ $counts[$key] }}</span>@endif
        </a>
    @endforeach
</nav>

@if($tab === 'attention')
{{-- Sonarr's warnings + manual import: everything that waits for the owner, with the one action that settles it. --}}
<section aria-labelledby="attentionTitle" class="dl-attention">
    <h2 class="panel-title visually-hidden" id="attentionTitle">Needs you</h2>
    @if(\App\Http\Controllers\DownloadController::attentionCount($attention) === 0)
        <x-empty id="attentionEmpty" icon="check" title="Nothing needs you">Novarr searches, downloads and adds by itself. Anything it is unsure about shows up here, with a line saying whether it has been downloaded yet.</x-empty>
    @endif

    @if($attention['uploads']->isNotEmpty())
        <h3 class="dl-attention-head">Audiobooks to approve <span class="count-chip">{{ $attention['uploads']->count() }}</span></h3>
        <p class="form-text">Uploaded by readers and checked by Novarr. Listen to a sample, then approve or decline each one.</p>
        <ul class="dl-grabs" id="audiobookUploadsToApprove">
            @foreach($attention['uploads'] as $u)
                @php $uProbe = (array) ($u->probe ?? []); @endphp
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $u->displayTitle() }}</span>
                        <span class="dl-grab-meta">{{ $uProbe['author'] ?? 'Unknown author' }}@if(!empty($uProbe['duration_ms'])) · {{ \App\Audiobooks\AudiobookLibrary::humanDuration((int) $uProbe['duration_ms']) }}@endif · {{ \App\Audiobooks\AudiobookUploads::human((int) $u->total_bytes) }} · uploaded by {{ $u->user?->name ?? 'a reader' }} · {{ $u->created_at?->diffForHumans() }}</span>
                        <span class="dl-grab-status">{{ !empty($uProbe['duplicate_of']) ? 'Already in the library? Check it' : 'Waiting for your review' }}</span>
                    </div>
                    <a class="btn btn-sm btn-primary" href="{{ route('audiobooks.uploads.review', $u->id) }}">Review</a>
                </li>
            @endforeach
        </ul>
    @endif

    @if($attention['unmatched']->isNotEmpty())
        <h3 class="dl-attention-head">Audiobooks to match <span class="count-chip">{{ $attention['unmatched']->count() }}</span></h3>
        <p class="form-text">These audiobooks are already on the server, but Novarr could not tell which book each one belongs to.</p>
        <ul class="dl-grabs">
            @foreach($attention['unmatched'] as $a)
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $a->title }}</span>
                        <span class="dl-grab-meta">{{ $a->author ?: 'Unknown author' }}{{ $a->narrator ? ' · read by ' . $a->narrator : '' }} · added {{ $a->created_at?->diffForHumans() }}@if($a->ebookAskedFor()) · <span data-ebook-asked>ebook asked for</span>@endif</span>
                        <span class="dl-grab-status">{{ $a->match_note ?: 'Which book is it?' }}</span>
                    </div>
                    <a class="btn btn-sm btn-primary" href="{{ route('audiobooks.manage', ['for' => $a->id]) }}#matchPanel">Match it</a>
                </li>
            @endforeach
        </ul>
    @endif

    @if($attention['review']->isNotEmpty())
        <h3 class="dl-attention-head" id="booksToCheck">Books to check and add <span class="count-chip">{{ $attention['review']->count() }}</span></h3>
        <p class="form-text">These files are already on the server, downloaded by Novarr or uploaded by a reader. Check each one is the right book before it joins the library.</p>
        <ul class="dl-grabs">
            @foreach($attention['review'] as $r)
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $r->title }}</span>
                        <span class="dl-grab-meta">{{ $r->author ?: 'Unknown author' }} · {{ $r->from_download ? 'downloaded' : 'uploaded by ' . ($r->requester?->name ?? 'a reader') }} · {{ $r->created_at?->diffForHumans() }}</span>
                        <span class="dl-grab-status">{{ $r->from_download ? 'Downloaded: check it is the right book' : 'Waiting for your review' }}</span>
                    </div>
                    <a class="btn btn-sm btn-primary" href="{{ route('books.review', $r->id) }}">Review and match</a>
                </li>
            @endforeach
        </ul>
    @endif

    {{-- Wanted titles whose search found results but no clear match: NOTHING is
         downloaded for these yet, which every line here says (they were read
         as downloads that could not be matched). --}}
    @if($attention['choice']->isNotEmpty())
        <h3 class="dl-attention-head" id="needsChoice">Not downloaded yet: pick a result <span class="count-chip">{{ $attention['choice']->count() }}</span></h3>
        <p class="form-text">Nothing has been downloaded for these. Novarr searched for each one and found results, but none was a clear enough match to download by itself, so it is waiting for you to pick the right one.</p>
        <ul class="dl-grabs" id="needsChoiceList">
            @foreach($attention['choice'] as $w)
                {{-- Where its interactive search is (DownloadWanted::pageUrl(): a comic request's is Manage comics, not the Books review). --}}
                @php
                    $url = $w->chooseUrl() ?? ($w->novel ? route('novels.show', $w->novel->id) : null);
                    $wTitle = $w->title() !== '(gone)' ? $w->title() : 'Wanted #' . $w->id;
                    $found = (int) $w->results_count;
                    // Who asked: the request's reader, or (a book's "want the audiobook") the row's own.
                    $asker = $w->request?->requester ?? $w->requester;
                @endphp
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $wTitle }}</span>
                        <span class="dl-grab-meta">{{ \App\Downloads\Downloads::kindLabel($w->kind) }}{{ $w->author() ? ' · ' . $w->author() : '' }}@if($asker) · asked for by {{ $asker->name }}@endif · {{ $w->last_searched_at ? 'searched ' . $w->last_searched_at->diffForHumans() : 'not searched yet' }}</span>
                        <span class="dl-grab-status">
                            @if($w->isSeriesIssues()) More than one series of this name was found, so Novarr did not guess. Nothing downloaded yet.
                            @elseif($found > 0) {{ number_format($found) }} {{ \Illuminate\Support\Str::plural('result', $found) }} found, none a clear match. Nothing downloaded yet.
                            @else Results found, none a clear match. Nothing downloaded yet.
                            @endif
                        </span>
                    </div>
                    @if($url)<a class="btn btn-sm btn-primary" href="{{ $url }}">See the results<span class="visually-hidden">: {{ $wTitle }}</span></a>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($attention['stuck']->isNotEmpty())
        <h3 class="dl-attention-head">Finished but not imported <span class="count-chip">{{ $attention['stuck']->count() }}</span></h3>
        <p class="form-text">Downloaded, but still not added to the library after 30 minutes.</p>
        <ul class="dl-grabs">
            @foreach($attention['stuck'] as $grab)
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $grab->title }}</span>
                        <span class="dl-grab-meta">{{ \App\Downloads\Downloads::kindLabel($grab->kind) }} · in the inbox as “{{ $grab->completed_path }}” · {{ $grab->updated_at?->diffForHumans() }}</span>
                    </div>
                    @include('downloads._import', ['grab' => $grab])
                </li>
            @endforeach
        </ul>
    @endif

    @if($attention['failed']->isNotEmpty())
        <div class="dl-attention-row">
            <h3 class="dl-attention-head">Failed this week <span class="count-chip">{{ $attention['failed']->count() }}</span></h3>
            <form method="POST" action="{{ route('downloads.failed.dismiss') }}" data-confirm="Dismiss every failed download of this week? They stay in History and their releases stay blocklisted.">
                @csrf
                <button type="submit" class="btn btn-sm btn-secondary" id="dismissAllFailed" aria-label="Dismiss all failed downloads of this week">Dismiss all</button>
            </form>
        </div>
        <p class="form-text">A failure leaves this list by itself once the book or audiobook arrives another way. Dismissing only hides it here: it stays in History and its release stays blocklisted.</p>
        <ul class="dl-grabs" id="failedThisWeek">
            @foreach($attention['failed'] as $grab)
                @php [$targetLabel, $targetUrl] = $targetOf($grab); @endphp
                <li class="dl-grab">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $grab->title }}</span>
                        <span class="dl-grab-meta"><span class="dl-badge dl-badge-{{ $grab->protocol }}">{{ $grab->protocol === 'torrent' ? 'Torrent' : 'Usenet' }}</span> {{ $grab->indexer }} · {{ $grab->updated_at?->diffForHumans() }}@if($targetLabel) · <a href="{{ $targetUrl }}">{{ $targetLabel }}</a>@endif</span>
                        <span class="dl-grab-status dl-status-failed">{{ $grab->error }}</span>
                    </div>
                    @if($targetUrl)<a class="btn btn-sm btn-secondary" href="{{ $targetUrl }}">Search again</a>@endif
                    <form method="POST" action="{{ route('downloads.grabs.dismiss', $grab->id) }}">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-secondary" aria-label="Dismiss the failed download of “{{ $grab->title }}”">Dismiss</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endif

@if($tab === 'seeding')
<section aria-labelledby="seedingTitle">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <h2 class="panel-title mb-0" id="seedingTitle">Seeding</h2>
        <form method="POST" action="{{ route('downloads.seed_forever') }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-secondary">Seed all without limit</button>
        </form>
    </div>
    <p class="form-text">Torrents Novarr grabbed, as Transmission reports them now. They seed with no ratio or idle limit (your other torrents keep Transmission's own limits). Imported files are copies, so the torrent's files stay in place.</p>
    @if($seeding['error'])<div class="alert alert-warning" role="status">Transmission did not answer: {{ $seeding['error'] }}</div>@endif
    @if($seeding['rows'] === [])
        <x-empty id="seedingEmpty" icon="download" title="No torrents yet" />
    @else
        <div class="table-responsive">
            <table class="table align-middle table-responsive-cards mb-0" id="seedingTable">
                <thead><tr><th>Torrent</th><th>State</th><th class="stg-num">Ratio</th><th class="stg-num">Uploaded</th><th class="stg-num">Seeding for</th><th class="stg-num">Peers</th><th>Limit</th></tr></thead>
                <tbody>
                    @foreach($seeding['rows'] as $row)
                        @php
                            $t = $row['torrent']; $g = $row['grab'];
                            $states = [0 => 'Stopped', 1 => 'Checking', 2 => 'Checking', 3 => 'Waiting', 4 => 'Downloading', 5 => 'Waiting to seed', 6 => 'Seeding'];
                            $secs = (int) ($t['secondsSeeding'] ?? 0);
                        @endphp
                        <tr>
                            <td class="cell-primary"><strong>{{ $t['name'] ?? $g->title }}</strong>
                                <span class="stg-meta">{{ $g->indexer }} · {{ \App\Downloads\Downloads::kindLabel($g->kind) }} · Novarr: {{ $g->status }}</span></td>
                            <td data-label="State">{{ $t ? (($t['error'] ?? 0) ? 'Error: ' . ($t['errorString'] ?? '') : ($states[(int) ($t['status'] ?? 0)] ?? '?')) : 'Not in Transmission' }}</td>
                            <td class="stg-num mono-figure" data-label="Ratio">{{ $t ? number_format(max(0, (float) ($t['uploadRatio'] ?? 0)), 2) : '—' }}</td>
                            <td class="stg-num" data-label="Uploaded">{{ $t ? $h((int) ($t['uploadedEver'] ?? 0)) : '—' }}</td>
                            <td class="stg-num" data-label="Seeding for">{{ $t ? ($secs >= 86400 ? floor($secs / 86400) . ' d ' : '') . floor(($secs % 86400) / 3600) . ' h' : '—' }}</td>
                            <td class="stg-num" data-label="Peers">{{ $t ? (int) ($t['peersGettingFromUs'] ?? 0) : '—' }}</td>
                            <td data-label="Limit">{{ $t ? ((int) ($t['seedRatioMode'] ?? 0) === 2 ? 'None' : 'Transmission default') : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endif

@if($tab === 'queue')
<section aria-labelledby="queueTitle" data-grab-watch>
    <h2 class="panel-title visually-hidden" id="queueTitle">Queue</h2>
    @if($queue->isEmpty())
        <x-empty id="queueEmpty" icon="download" title="Nothing is downloading" />
    @else
        <ul class="dl-grabs" id="downloadQueue">
            @foreach($queue as $grab)
                @php [$targetLabel, $targetUrl] = $targetOf($grab); @endphp
                <li class="dl-grab" data-grab-id="{{ $grab->id }}" data-status="{{ $grab->status }}">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $grab->title }}</span>
                        <span class="dl-grab-meta">
                            <span class="dl-badge dl-badge-{{ $grab->protocol }}">{{ $grab->protocol === 'torrent' ? 'Torrent' : 'Usenet' }}</span>
                            {{ \App\Downloads\Downloads::kindLabel($grab->kind) }} · {{ $grab->indexer }} · {{ $h($grab->size) }}{{ $grab->auto ? ' · grabbed automatically' : '' }}
                            @if($targetLabel) · <a href="{{ $targetUrl }}">{{ $targetLabel }}</a>@endif
                        </span>
                        <span class="dl-grab-status" data-grab-status role="status">{{ \App\Downloads\Downloads::statusLine($grab) }}</span>
                    </div>
                    <progress class="dl-grab-bar" max="100" value="{{ (int) $grab->progress }}" data-grab-progress aria-label="Download progress" @if($grab->status !== 'downloading') hidden @endif></progress>
                    <a class="btn btn-sm btn-secondary" data-grab-next href="#" hidden>Open</a>
                    <form method="POST" action="{{ route('downloads.grabs.fail', $grab->id) }}" data-confirm="Mark “{{ $grab->title }}” failed? It is blocklisted and its book searched again (the client keeps its copy).">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-ghost">Mark failed &amp; search again</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif

    @if($recent->isNotEmpty())
        <h2 class="panel-title mt-4" id="recentTitle">Recently finished</h2>
        <ul class="dl-grabs" id="downloadRecent">
            @foreach($recent as $grab)
                @php [$targetLabel, $targetUrl] = $targetOf($grab); $p = $grab->present(); @endphp
                <li class="dl-grab" data-status="{{ $grab->status }}">
                    <div class="dl-grab-body">
                        <span class="dl-grab-title">{{ $grab->title }}</span>
                        <span class="dl-grab-meta">
                            <span class="dl-badge dl-badge-{{ $grab->protocol }}">{{ $grab->protocol === 'torrent' ? 'Torrent' : 'Usenet' }}</span>
                            {{ \App\Downloads\Downloads::kindLabel($grab->kind) }} · {{ $grab->updated_at?->diffForHumans() }}
                            @if($targetLabel) · <a href="{{ $targetUrl }}">{{ $targetLabel }}</a>@endif
                        </span>
                        <span class="dl-grab-status {{ $grab->status === 'failed' ? 'dl-status-failed' : 'dl-status-done' }}">{{ $p['status_line'] }}</span>
                    </div>
                    @if($p['next_url'])<a class="btn btn-sm btn-secondary" href="{{ $p['next_url'] }}">Open</a>@endif
                    @if($grab->status === 'failed' && $grab->completed_path)
                        @include('downloads._import', ['grab' => $grab])
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endif

@if($tab === 'history')
<section aria-labelledby="historyTitle" class="dl-history">
    <h2 class="panel-title visually-hidden" id="historyTitle">History</h2>
    @php
        // One release per row (App\Downloads\DownloadHistory); the filters are plain links and a GET form.
        $hf = $historyFilters;
        $hUrl = fn (array $change) => route('downloads.index', array_filter(
            array_merge(['tab' => 'history', 'state' => $hf['state'], 'kind' => $hf['kind'], 'q' => $hf['q']], $change),
            fn ($v) => $v !== null && $v !== ''
        ));
        $hKinds = ['ebook' => 'Book', 'audiobook' => 'Audiobook', 'comic' => 'Comic'];
        $hChip = fn ($row) => match ($row->state) {
            \App\Downloads\DownloadHistory::IMPORTED => 'downloaded',
            \App\Downloads\DownloadHistory::FAILED, \App\Downloads\DownloadHistory::BLOCKLISTED => 'failed',
            \App\Downloads\DownloadHistory::IN_PROGRESS => 'queued',
            default => $row->latest?->event === \App\DownloadEvent::NEEDS_CHOICE ? 'attention' : 'paused',
        };
    @endphp
    <div class="dl-hist-filters">
        <nav class="dl-hist-filter" aria-label="Show by state">
            <span class="dl-hist-filter-label" aria-hidden="true">State</span>
            <div class="btn-group segmented">
                <a href="{{ $hUrl(['state' => null]) }}" class="btn btn-secondary {{ $hf['state'] === null ? 'active' : '' }}" @if($hf['state'] === null) aria-current="true" @endif>All</a>
                @foreach(\App\Downloads\DownloadHistory::STATE_FILTERS as $value => $label)
                    <a href="{{ $hUrl(['state' => $value]) }}" class="btn btn-secondary {{ $hf['state'] === $value ? 'active' : '' }}" @if($hf['state'] === $value) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </div>
        </nav>
        <nav class="dl-hist-filter" aria-label="Show by kind">
            <span class="dl-hist-filter-label" aria-hidden="true">Kind</span>
            <div class="btn-group segmented">
                <a href="{{ $hUrl(['kind' => null]) }}" class="btn btn-secondary {{ $hf['kind'] === null ? 'active' : '' }}" @if($hf['kind'] === null) aria-current="true" @endif>All</a>
                @foreach(\App\Downloads\DownloadHistory::KIND_FILTER_LABELS as $value => $label)
                    <a href="{{ $hUrl(['kind' => $value]) }}" class="btn btn-secondary {{ $hf['kind'] === $value ? 'active' : '' }}" @if($hf['kind'] === $value) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </div>
        </nav>
        <form method="GET" action="{{ route('downloads.index') }}" class="dl-hist-search" role="search" aria-label="History">
            <input type="hidden" name="tab" value="history">
            @if($hf['state'])<input type="hidden" name="state" value="{{ $hf['state'] }}">@endif
            @if($hf['kind'])<input type="hidden" name="kind" value="{{ $hf['kind'] }}">@endif
            <label class="visually-hidden" for="historySearch">Search the history by title</label>
            <input type="search" class="form-control" id="historySearch" name="q" value="{{ $hf['q'] }}" placeholder="Search titles" maxlength="200">
            <button type="submit" class="btn btn-secondary">Search</button>
        </form>
    </div>

    @if($history->isEmpty())
        @if($hf['state'] || $hf['kind'] || $hf['q'])
            <x-empty id="historyEmpty" icon="filter" title="Nothing matches" :action="['href' => route('downloads.index', ['tab' => 'history']), 'label' => 'Clear filters']">Try a different search, or clear the filters to see the whole history.</x-empty>
        @else
            <x-empty id="historyEmpty" icon="scroll-text" title="Nothing yet">Every release Novarr grabs is listed here, with what became of it.</x-empty>
        @endif
    @else
        <div class="dl-hist-head" aria-hidden="true"><span>Release</span><span>Kind</span><span>For</span><span>State</span><span>When</span></div>
        <ul class="dl-hist-list" id="downloadHistory">
            @foreach($history as $row)
                @php [$targetLabel, $targetUrl] = $row->grab ? $targetOf($row->grab) : [null, null]; $at = $row->latest?->created_at; @endphp
                <li data-state="{{ $row->state }}" data-release="{{ $row->key }}">
                    <details class="dl-hist-item">
                        <summary class="dl-hist-sum">
                            <span class="dl-hist-title">{{ $row->title }}</span>
                            <span class="dl-hist-kind">{{ $hKinds[$row->kind ?? ''] ?? '' }}</span>
                            <span class="dl-hist-for">{{ $targetLabel }}</span>
                            <span class="dl-hist-state"><x-status :state="$hChip($row)">{{ $row->label }}</x-status></span>
                            <span class="dl-hist-when">@if($at)<time datetime="{{ $at->toIso8601String() }}" title="{{ $at->format('j M Y, H:i') }}">{{ $at->diffForHumans() }}</time>@endif</span>
                        </summary>
                        <div class="dl-hist-body">
                            @if($targetUrl)<p class="dl-hist-target">For <a href="{{ $targetUrl }}">{{ $targetLabel }}</a></p>@endif
                            <ol class="dl-hist-timeline" aria-label="What happened">
                                @foreach($row->events as $event)
                                    <li class="dl-hist-event" data-event="{{ $event->event }}">
                                        <time class="dl-hist-event-at" datetime="{{ $event->created_at?->toIso8601String() }}">{{ $event->created_at?->format('j M Y, H:i') }}</time>
                                        <span class="dl-hist-event-label">{{ $event->label() }}</span>
                                        @if($event->message)<span class="dl-hist-event-msg">{{ $event->message }}</span>@endif
                                    </li>
                                @endforeach
                            </ol>
                        </div>
                    </details>
                </li>
            @endforeach
        </ul>
        <div class="dl-hist-pages">{{ $history->links() }}</div>
    @endif
</section>
@endif

@if($tab === 'wanted')
<section aria-labelledby="wantedTitle">
    <h2 class="panel-title visually-hidden" id="wantedTitle">Wanted</h2>
    <p class="form-text">Every book, comic and audiobook a reader asked for by title, and every book whose audiobook is wanted. Novarr searches for each by itself (after 1 h, 6 h, 24 h, then every 3 days) and grabs a clear match; the rest wait for your choice. A title that is not out yet waits under Coming soon: nothing is searched for it before its release day. If that day is wrong, change it with Release date on the Requests page.</p>
    @if($wanted->isEmpty())
        <x-empty id="wantedEmpty" icon="search" title="Nothing is wanted" />
    @else
        @php
            // Held for a release day ("Coming soon": the request is not out
            // yet) below the others, soonest first; the rest keep their order.
            $isSoon = fn($row) => $row->novel_request_id && $row->request?->isUnreleased();
            $soon = $wanted->filter($isSoon)->sortBy(fn($row) => $row->request->release_date->toDateString() . sprintf('|%010d', $row->id))->values();
            $current = $wanted->reject($isSoon)->values();
        @endphp
        @if($current->isNotEmpty())
        <ul class="ab-list" id="wantedList">
            @foreach($current as $row)
                @include('downloads._wanted_row', ['row' => $row])
            @endforeach
        </ul>
        @endif
        @if($soon->isNotEmpty())
        <h3 class="dl-attention-head mt-3" id="wantedSoonTitle">Coming soon <span class="count-chip">{{ $soon->count() }}</span></h3>
        <p class="form-text">Not out yet: nothing is searched for or grabbed before each one's release day. To change a day, use Release date on the <a href="{{ route('requests.index') }}">Requests</a> page.</p>
        <ul class="ab-list" id="wantedSoonList" aria-labelledby="wantedSoonTitle">
            @foreach($soon as $row)
                @include('downloads._wanted_row', ['row' => $row])
            @endforeach
        </ul>
        @endif
    @endif
</section>
@endif

@if($tab === 'blocklist')
<section aria-labelledby="blocklistTitle">
    <h2 class="panel-title visually-hidden" id="blocklistTitle">Blocklist</h2>
    <p class="form-text">Releases that failed: never grabbed automatically again (a manual Grab still can). Remove one to let it be grabbed again.</p>
    @if($blocklist->isEmpty())
        <x-empty id="blocklistEmpty" icon="check" title="Nothing is blocklisted" />
    @else
        <ul class="ab-list" id="blocklist">
            @foreach($blocklist as $block)
                <li class="ab-row">
                    <div class="ab-row-body">
                        <span class="ab-row-title">{{ $block->title }}</span>
                        <span class="ab-row-meta">{{ $block->indexer }} · {{ $block->created_at?->diffForHumans() }}@if($block->reason) · {{ $block->reason }}@endif</span>
                    </div>
                    <form method="POST" action="{{ route('downloads.blocklist.destroy', $block->id) }}">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-ghost">Remove &amp; retry</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endif

@if($tab === 'settings')
<section aria-labelledby="settingsTitle" class="dl-settings">
    <h2 class="panel-title" id="settingsTitle">Automation</h2>
    <form method="POST" action="{{ route('downloads.settings') }}" class="card"><div class="card-body">
        @csrf
        <div class="form-check"><input type="checkbox" class="form-check-input" id="autoSearch" name="auto_search" value="1" @checked($settings['auto_search'])><label class="form-check-label" for="autoSearch">Search the wanted list by itself</label></div>
        <div class="form-check"><input type="checkbox" class="form-check-input" id="autoGrab" name="auto_grab" value="1" @checked($settings['auto_grab'])><label class="form-check-label" for="autoGrab">Grab a clear match by itself (exact title and author, an allowed format, a plausible size, nothing odd in its name)</label></div>
        <div class="form-check mb-3"><input type="checkbox" class="form-check-input" id="autoApprove" name="auto_approve" value="1" @checked($settings['auto_approve'])><label class="form-check-label" for="autoApprove">Add a downloaded ePub at once when its own title and author are the wanted book's</label></div>
        <div class="row g-3">
            <div class="col-sm-4">
                <label class="form-label" for="preferProtocol">Try first</label>
                <select class="form-select" id="preferProtocol" name="prefer_protocol">
                    <option value="usenet" @selected($settings['prefer_protocol'] === 'usenet')>Usenet, then torrents</option>
                    <option value="torrent" @selected($settings['prefer_protocol'] === 'torrent')>Torrents, then usenet</option>
                </select>
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="minSeeders">Torrents need at least</label>
                <input type="number" class="form-control" id="minSeeders" name="min_seeders" min="0" max="1000" value="{{ $settings['min_seeders'] }}">
                <span class="form-text">seeders to be grabbed by itself</span>
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="searchesPerDay">Searches a day</label>
                <input type="number" class="form-control" id="searchesPerDay" name="searches_per_day" min="0" max="10000" value="{{ $settings['searches_per_day'] }}">
                <span class="form-text">automatic ones stop there (indexers limit API calls)</span>
            </div>
        </div>
        <p class="form-text mt-3 mb-2">Formats grabbed by themselves: ebooks {{ implode(', ', config('novarr.downloads.formats.ebook')) }} (never pdf); audiobooks {{ implode(', ', config('novarr.downloads.formats.audiobook')) }}; comics {{ implode(', ', config('novarr.downloads.formats.comic', [])) }} (a single issue or volume before a pack). A download that does not move for {{ config('novarr.downloads.stall_hours') }} hours is failed and replaced.</p>
        <button type="submit" class="btn btn-primary">Save</button>
    </div></form>
</section>
@endif
</div>
@endsection
