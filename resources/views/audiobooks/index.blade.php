@extends('layouts.app')

@section('title', 'Audiobooks')

{{-- Every audiobook (books' and standalone ones) and the reader's Continue
     listening first (App\Http\Controllers\AudiobookController::index(),
     App\Audiobooks\AudiobookShelf): filter chips with counts, a search, a
     sort, a Filters sheet (genre, fiction or non-fiction, narrator, length)
     and a grid / table toggle, in the Books library's pattern. --}}
@php
    // Every link keeps the others' state (search, chip, filters, sort, view; sort
    // and view explicit so a link never depends on the session) and drops
    // the page.
    $shelfState = ['q' => $q, 'filter' => $filter === 'all' ? null : $filter, 'sort' => $sort, 'view' => $view] + $filters;
    $shelfUrl = fn(array $over = []) => route('audiobooks.index', array_filter(array_merge($shelfState, $over), fn($v) => $v !== null && $v !== '' && $v !== []));
    $narrowed = $q !== '' || $filter !== 'all' || $filters;
    $chips = ['all' => 'All', 'listening' => 'Listening', 'unstarted' => 'Not started', 'finished' => 'Finished'];
    if ($isOwner) {
        $chips['nobook'] = 'No book';
    }
    // The filters behind the "Filters" control (App\Support\LibraryFilters):
    // its count, and one removable chip for each choice. The status chips
    // (All, Listening…) always show by themselves, so they are not counted.
    $filterCount = \App\Support\LibraryFilters::count($filters);
    $noFilters = array_fill_keys(array_diff(\App\Support\LibraryFilters::KEYS, ['filter']), null);
    $fictionChoices = ['fiction' => 'Fiction', 'nonfiction' => 'Non-fiction'];
    $lengthChoices = array_map(fn(array $l) => $l[0], \App\Audiobooks\AudiobookShelf::LENGTHS);
    $activeChips = [];
    foreach (\App\Support\LibraryFilters::active($filters) as $fKey) {
        if ($fKey === 'genre') {
            foreach ($filters['genre'] as $genre) {
                $activeChips[] = ['genre', 'Genre: ' . $genre, $shelfUrl(['genre' => array_values(array_diff($filters['genre'], [$genre]))])];
            }
            continue;
        }
        $activeChips[] = [$fKey, match ($fKey) {
            'fiction' => $fictionChoices[$filters['fiction']],
            'narrator' => 'Narrator: ' . $filters['narrator'],
            'length' => $lengthChoices[$filters['length']],
        }, $shelfUrl([$fKey => null])];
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
        <a href="{{ $shelfUrl(['filter' => 'nobook', 'q' => null] + $noFilters) }}">Show {{ $nobook === 1 ? 'it' : 'them' }}</a>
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
        @foreach(['filter' => $filter === 'all' ? null : $filter, 'view' => $view] + array_diff_key($filters, ['genre' => true]) as $k => $v)
            @if($v !== null)
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
        @endforeach
        @foreach($filters['genre'] ?? [] as $genre)
            <input type="hidden" name="genre[]" value="{{ $genre }}">
        @endforeach
        <input type="search" name="q" class="form-control lib-search" placeholder="Search audiobooks…" aria-label="Search audiobooks: title, author, narrator or series" value="{{ $q }}">
        @if($q !== '')
            <a href="{{ $shelfUrl(['q' => null]) }}" class="btn btn-ghost" aria-label="All: clear the search">All</a>
        @endif
        <label class="lib-sort lib-only-wide">
            <span class="visually-hidden">Sort by</span>
            <select name="sort" class="form-select" id="audiobooksSort" onchange="this.form.requestSubmit()">
                @foreach(\App\Audiobooks\AudiobookShelf::SORTS as $key => $label)
                    <option value="{{ $key }}" @selected($sort === $key)>Sort: {{ Str::lower($label) }}</option>
                @endforeach
            </select>
        </label>
        <noscript><button type="submit" class="btn btn-secondary">Apply</button></noscript>
        @if($total > 0)
        <button type="button" class="btn btn-secondary lib-filters-btn {{ $filterCount ? 'is-on' : '' }}" id="libFiltersOpen"
                data-sheet-open="#libFilters" aria-haspopup="dialog" aria-controls="libFilters" aria-expanded="false"
                data-filter-count="{{ $filterCount }}" @if($filterCount) aria-label="Filters, {{ $filterCount }} on" @endif>
            <x-icon name="filter" :size="14" /><span>Filters</span>
            @if($filterCount)<span class="lib-filters-count">· {{ $filterCount }}</span>@endif
        </button>
        @endif
        <div class="btn-group segmented lib-viewtoggle" role="group" aria-label="View">
            <a href="{{ $shelfUrl(['view' => 'grid']) }}" data-view-choice="grid" title="Grid"
               class="btn btn-secondary {{ $view === 'grid' ? 'active' : '' }}" @if($view === 'grid') aria-current="true" @endif>
                <x-icon name="layout-grid" :size="14" /><span class="lib-viewtoggle-label">Grid</span>
            </a>
            <a href="{{ $shelfUrl(['view' => 'table']) }}" data-view-choice="table" title="Table"
               class="btn btn-secondary {{ $view === 'table' ? 'active' : '' }}" @if($view === 'table') aria-current="true" @endif>
                <x-icon name="list" :size="14" /><span class="lib-viewtoggle-label">Table</span>
            </a>
        </div>
    </form>

    @if($activeChips)
        @include('partials.filter-chips', ['chips' => $activeChips])
    @endif
</div>

@if($total > 0)
{{-- The Filters sheet, as the Library's (resources/js/modal.js and
     library-filters.js). Applying keeps the search, chip, sort and view.
     Each filter is here only when some audiobook can answer it. --}}
<div class="nv-sheet lib-filter-sheet" id="libFilters" role="dialog" aria-modal="true" aria-labelledby="libFiltersTitle" hidden>
    <button type="button" class="nv-sheet-backdrop" data-sheet-close tabindex="-1" aria-label="Close"></button>
    <form method="GET" action="{{ route('audiobooks.index') }}" class="nv-sheet-panel lib-filter-panel" data-lib-filters>
        <div class="nv-sheet-handle" aria-hidden="true"></div>
        <h2 class="nv-sheet-title" id="libFiltersTitle">Filters</h2>
        @foreach(['q' => $q, 'filter' => $filter === 'all' ? null : $filter, 'view' => $view] as $k => $v)
            @if($v !== null && $v !== '')
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
        @endforeach

        <div class="lib-filter-body">
            @if($offers['genres'])
                @include('partials.filter-genre', ['genreCounts' => $offers['genres'], 'activeGenres' => $filters['genre'] ?? []])
            @endif
            @if($offers['fiction'])
                @include('partials.filter-choice', ['name' => 'fiction', 'legend' => 'Fiction or non-fiction', 'choices' => $fictionChoices, 'active' => $filters['fiction'] ?? null])
            @endif
            @if($offers['narrators'])
                @include('partials.filter-select', ['name' => 'narrator', 'legend' => 'Narrator', 'all' => 'All narrators', 'options' => $offers['narrators'], 'active' => $filters['narrator'] ?? null])
            @endif
            @if($offers['length'])
                @include('partials.filter-choice', ['name' => 'length', 'legend' => 'Length', 'choices' => $lengthChoices, 'active' => $filters['length'] ?? null])
            @endif

            {{-- Sort: inline in the toolbar from 768px; here on a phone. --}}
            <div class="lib-filter-group lib-only-phone">
                <label class="lib-filter-legend" for="libFilterSort">Sort</label>
                <select name="sort" id="libFilterSort" class="form-select">
                    @foreach(\App\Audiobooks\AudiobookShelf::SORTS as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="lib-filter-foot">
            <a href="{{ $shelfUrl($noFilters) }}" class="btn btn-ghost" data-filter-clear @unless($filterCount) aria-disabled="true" @endunless>Clear all</a>
            <button type="submit" class="btn btn-primary" data-filter-apply>Done</button>
        </div>
    </form>
</div>
@endif

@if($audiobooks->isEmpty())
    @if($total > 0)
        {{-- A search, a chip or a filter with no hits. --}}
        <x-empty id="audiobooksEmpty" icon="filter" title="No audiobook matches" :action="['href' => $shelfUrl(['q' => null, 'filter' => null] + $noFilters), 'label' => 'Clear filters']">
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
