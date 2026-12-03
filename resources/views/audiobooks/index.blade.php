@extends('layouts.app')

@section('title', 'Audiobooks')

{{-- Every audiobook (books' and standalone ones) and the reader's Continue
     listening first (App\Http\Controllers\AudiobookController::index(),
     App\Audiobooks\AudiobookShelf): filter chips with counts, a search, a
     sort and a grid / table toggle, in the Books library's pattern. --}}
@php
    // Every link keeps the others' state (search, filter, sort, view; sort
    // and view explicit so a link never depends on the session) and drops
    // the page.
    $shelfState = ['q' => $q, 'filter' => $filter === 'all' ? null : $filter, 'sort' => $sort, 'view' => $view];
    $shelfUrl = fn(array $over = []) => route('audiobooks.index', array_filter(array_merge($shelfState, $over), fn($v) => $v !== null && $v !== ''));
    $narrowed = $q !== '' || $filter !== 'all';
    $chips = ['all' => 'All', 'listening' => 'Listening', 'unstarted' => 'Not started', 'finished' => 'Finished'];
    if ($isOwner) {
        $chips['nobook'] = 'No book';
    }
@endphp

@section('content')
<div class="ab-page" data-view="{{ $view }}" data-filter="{{ $filter }}">
<div class="page-head">
    <div class="page-head-titles">
        <span class="page-head-kicker">Books · Listen</span>
        <h1 class="page-title mb-0">Audiobooks</h1>
        <p class="page-head-sub mb-0" id="audiobooksCount">
            @if($total > 0)
                @if($narrowed)
                    <span class="mono-num">{{ number_format($shown) }}</span> of <span class="mono-num">{{ number_format($total) }}</span> {{ Str::plural('audiobook', $total) }}.
                @else
                    <span class="mono-num">{{ number_format($total) }}</span> {{ Str::plural('audiobook', $total) }}.
                @endif
            @else
                @owner Audiobooks you add show here, with the book they belong to. @else Audiobooks the owner adds show here, with the book they belong to. @endowner
            @endif
        </p>
    </div>
    <div class="page-head-actions">
        <a href="{{ route('novels.index', ['medium' => 'book']) }}" class="btn btn-secondary">Books</a>
        @if(\App\Audiobooks\AudiobookUploads::enabled())
            <a href="{{ route('audiobooks.upload') }}" class="btn btn-secondary" id="uploadAudiobookLink">Upload an audiobook</a>
        @endif
        @can('admin')
            <a href="{{ route('audiobooks.manage') }}" class="btn btn-secondary" id="manageAudiobooksLink">Audiobook inbox</a>
        @endcan
    </div>
</div>

@if(count($continue) > 0)
    <section class="home-section" aria-labelledby="continueListeningTitle" id="continue-listening">
        <div class="home-section-head">
            <h2 class="home-section-title" id="continueListeningTitle">Continue listening</h2>
        </div>
        <ul class="ab-grid" role="list">
            @foreach($continue as $c)
                <li class="ab-item">
                    <a href="{{ route('audiobooks.show', $c['id']) }}" class="home-tile" aria-label="Continue {{ $c['title'] }}">
                        <div class="home-cover has-chip">
                            @if($c['cover_url'])
                                <img src="{{ $c['cover_url'] }}" alt="" loading="lazy" decoding="async">
                            @else
                                <span class="home-cover-title">{{ $c['title'] }}</span>
                            @endif
                            <span class="ab-chip"><x-icon name="headphones" :size="11" />Audio</span>
                            @php $cp = $c['duration_ms'] > 0 ? (int) min(100, round($c['progress']['position_ms'] / $c['duration_ms'] * 100)) : 0; @endphp
                            <span class="home-cover-edge"><i style="width: {{ $cp }}%"></i></span>
                        </div>
                        <span class="home-tile-title" title="{{ $c['title'] }}">{{ $c['title'] }}</span>
                        <span class="home-tile-meta">{{ \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, $c['duration_ms'] - $c['progress']['position_ms'])) }} left</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </section>
@endif

{{-- The owner's one quiet line: audiobooks not linked to a book (the whole library), and how many wait for a decision. --}}
@if($isOwner && $nobook > 0 && $filter !== 'nobook')
    <p class="ab-notice" id="audiobooksNoBookNotice">
        @if($nobook === 1)
            1 audiobook is not linked to a book.
        @else
            {{ number_format($nobook) }} audiobooks are not linked to a book.
        @endif
        @if($unmatched > 0)
            @if($nobook === 1)
                It is waiting for you to decide.
            @else
                {{ number_format($unmatched) }} of them {{ $unmatched === 1 ? 'is' : 'are' }} waiting for you to decide.
            @endif
        @endif
        <a href="{{ $shelfUrl(['filter' => 'nobook', 'q' => null]) }}">Show {{ $nobook === 1 ? 'it' : 'them' }}</a>
    </p>
@endif

{{-- Chips, search, sort and view: the Books library's toolbar (.lib-toolbar). --}}
<div class="lib-toolbar ab-toolbar mb-4">
    <nav class="lib-chips" aria-label="Filter audiobooks">
        @foreach($chips as $key => $label)
            <a href="{{ $shelfUrl(['filter' => $key === 'all' ? null : $key]) }}" class="lib-chip {{ $filter === $key ? 'is-on' : '' }}" data-chip="{{ $key }}"
               @if($filter === $key) aria-current="page" @endif>
                {{ $label }}
                <span class="lib-chip-count">{{ number_format($counts[$key] ?? 0) }}</span>
            </a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('audiobooks.index') }}" class="lib-tools" role="search">
        @foreach(['filter' => $filter === 'all' ? null : $filter, 'view' => $view] as $k => $v)
            @if($v !== null)
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
        @endforeach
        <input type="search" name="q" class="form-control lib-search" placeholder="Search audiobooks…" aria-label="Search audiobooks: title, author, narrator or series" value="{{ $q }}">
        @if($q !== '')
            <a href="{{ $shelfUrl(['q' => null]) }}" class="btn btn-ghost" aria-label="All: clear the search">All</a>
        @endif
        <label class="lib-sort">
            <span class="visually-hidden">Sort by</span>
            <select name="sort" class="form-select" id="audiobooksSort" onchange="this.form.requestSubmit()">
                @foreach(\App\Audiobooks\AudiobookShelf::SORTS as $key => $label)
                    <option value="{{ $key }}" @selected($sort === $key)>Sort: {{ Str::lower($label) }}</option>
                @endforeach
            </select>
        </label>
        <noscript><button type="submit" class="btn btn-secondary">Apply</button></noscript>
        <div class="btn-group segmented lib-viewtoggle" role="group" aria-label="View">
            <a href="{{ $shelfUrl(['view' => 'grid']) }}" data-view-choice="grid"
               class="btn btn-secondary {{ $view === 'grid' ? 'active' : '' }}" @if($view === 'grid') aria-current="true" @endif>
                <x-icon name="layout-grid" :size="14" /> Grid
            </a>
            <a href="{{ $shelfUrl(['view' => 'table']) }}" data-view-choice="table"
               class="btn btn-secondary {{ $view === 'table' ? 'active' : '' }}" @if($view === 'table') aria-current="true" @endif>
                <x-icon name="list" :size="14" /> Table
            </a>
        </div>
    </form>
</div>

@if($audiobooks->isEmpty())
    @if($total > 0)
        {{-- A search or a chip with no hits. --}}
        <x-empty id="audiobooksEmpty" icon="filter" title="No audiobook matches" :action="['href' => $shelfUrl(['q' => null, 'filter' => null]), 'label' => 'Clear filters']">
            Try a different search, or clear the filters to see every audiobook.
        </x-empty>
    @else
        {{-- The owner's way to the Audiobook inbox is in the page head already. --}}
        <x-empty id="audiobooksEmpty" icon="headphones" title="No audiobooks yet">
            @can('admin')
                Drop an <code>.m4b</code> or <code>.mp3</code> file (or a folder of them) into <code>{{ \App\Audiobooks\AudiobookLibrary::inbox() }}</code>: it is imported within about ten minutes, and matched to its book.
            @else
                The owner has not added any yet. Check back later.
            @endcan
        </x-empty>
    @endif
@else
    @if($view === 'table')
        @include('audiobooks._table')
    @else
        <ul class="ab-grid" role="list" id="audiobooksGrid">
            @foreach($audiobooks as $a)
                @if($a instanceof \App\Audiobooks\AudiobookSeriesCard)
                    @include('audiobooks._series_tile', ['card' => $a])
                @else
                    @include('audiobooks._tile', ['a' => $a, 'p' => $progress[(int) $a->id] ?? null, 'isOwner' => $isOwner])
                @endif
            @endforeach
        </ul>
    @endif
    {{-- Pages keep the search, filter, sort and view. --}}
    @if($page > 1 || $has_more)
        <nav class="d-flex gap-2" aria-label="Pages">
            @if($page > 1)
                <a class="btn btn-secondary" rel="prev" href="{{ $shelfUrl(['page' => $page - 1 > 1 ? $page - 1 : null]) }}">Previous</a>
            @endif
            @if($has_more)
                <a class="btn btn-secondary" rel="next" href="{{ $shelfUrl(['page' => $page + 1]) }}">Next</a>
            @endif
        </nav>
    @endif
@endif
</div>
@endsection
