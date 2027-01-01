@extends('layouts.app')

@php
    use App\Http\Helpers\LibraryMedium;

    $originChips ??= [];
    $readingLists ??= [];
    $activeList ??= null;
    $activeOrigin ??= null;
    $originCounts ??= [];
    $activeSeries ??= null;
    $activeSeriesCount ??= 0;
    $hasFilters = request('search') || $narrowing['active'] || request()->filled('tag') || $filter !== 'all' || $activeList || $activeOrigin || $activeSeries !== null;
    $libraryTitle = LibraryMedium::title($medium);
    $mediumNoun = LibraryMedium::noun($medium);
    // Chip / toggle links keep every other query parameter and the library
    // (medium, explicit so a link never depends on the session), drop the page.
    $chipUrl = fn(string $f) => request()->fullUrlWithQuery(['filter' => $f === 'all' ? null : $f, 'ids' => null, 'page' => null, 'medium' => $medium]);
    // Switching library keeps the view and sort only.
    $mediumUrl = fn(string $m) => route('novels.index', ['medium' => $m, 'view' => $view, 'sort' => $sort]);
    $chips = [
        'all' => ['All', null, null],
        'reading' => ['Reading', null, null],
        'new' => ['New ' . LibraryMedium::unit($medium, 2), $chipCounts['new'], 'tone-pending'],
        // Nothing read by this reader yet: same order as the apps' filters.
        'unstarted' => ['Not started', null, null],
        'attention' => ['Needs attention', $chipCounts['attention'], 'tone-warning'],
        'offline' => ['Offline', null, null],
        'finished' => ['Finished', null, null],
    ];
    if (!\Illuminate\Support\Facades\Gate::allows('admin')) {
        unset($chips['attention']);
    }
    // A manga's (or comic's) page images are not saved for offline reading on the web.
    if (in_array($medium, \App\Novel::PAGED_MEDIA, true)) {
        unset($chips['offline']);
    }
    // Comics arrive whole from the comics inbox: nothing is scraped.
    $isComics = $medium === \App\Novel::MEDIUM_COMIC;
    if ($isComics) {
        unset($chips['attention']);
    }
    // A book arrives whole: never new chapters, nothing to download.
    $isBooks = $medium === \App\Novel::MEDIUM_BOOK;
    if ($isBooks) {
        unset($chips['new'], $chips['attention']);
    }
    // Books with an audiobook (App\Audiobooks).
    if ($isBooks) {
        $chips['audiobooks'] = ['Audiobooks', $chipCounts['audiobooks'] ?? null, null];
    }
    // Translated / Original only exist in the Novels library.
    foreach (['translated' => 'Translated', 'original' => 'Original'] as $originKey => $originLabel) {
        if (in_array($originKey, $originChips, true)) {
            $chips[$originKey] = [$originLabel, $chipCounts[$originKey] ?? null, null];
        }
    }
    $sorts = ['read' => 'Last read', 'name' => 'Name', 'updated' => 'Updated', 'progress' => 'Progress'];
    $mediums = ['novel' => 'Web Novels', 'manga' => 'Manga', 'book' => 'Books', 'comic' => 'Comics'];
    $activeTagName ??= null;
    // The filters behind the "Filters" control (App\Support\LibraryFilters):
    // its count, and one removable chip each under the toolbar.
    $narrowed = $narrowing['active'];
    $filterState = ['filter' => $filter, 'list' => $activeList['id'] ?? null, 'tag' => $activeTag, 'origin' => $activeOrigin] + $narrowed;
    $filterCount = \App\Support\LibraryFilters::count($filterState);
    $removeUrl = fn(array $drop) => request()->fullUrlWithQuery(array_fill_keys($drop, null) + ['page' => null, 'medium' => $medium]);
    $fictionChoices = ['fiction' => 'Fiction', 'nonfiction' => 'Non-fiction'];
    $statusChoices = ['1' => 'Completed', '0' => 'Ongoing'];
    $inSeriesChoices = ['yes' => 'In a series', 'no' => 'Standalone'];
    // [filter key, label, the URL without it]; each genre is a chip of its own.
    $activeChips = [];
    foreach (\App\Support\LibraryFilters::active($filterState) as $fKey) {
        if ($fKey === 'genre') {
            foreach ($narrowed['genre'] as $genre) {
                $others = array_values(array_diff($narrowed['genre'], [$genre]));
                $activeChips[] = ['genre', 'Genre: ' . $genre, request()->fullUrlWithQuery(['genre' => $others ?: null, 'page' => null, 'medium' => $medium])];
            }
            continue;
        }
        $activeChips[] = [$fKey, ...match ($fKey) {
            'filter' => [$chips[$filter][0] ?? ucfirst($filter), $removeUrl(['filter', 'ids'])],
            'list' => ['Category: ' . $activeList['name'], $removeUrl(['list'])],
            'fiction' => [$fictionChoices[$narrowed['fiction']], $removeUrl(['fiction'])],
            'status' => [$statusChoices[$narrowed['status']], $removeUrl(['status'])],
            'in_series' => [$inSeriesChoices[$narrowed['in_series']], $removeUrl(['in_series'])],
            'publisher' => ['Publisher: ' . $narrowed['publisher'], $removeUrl(['publisher'])],
            'tag' => ['Tag: ' . ($activeTagName ?? 'unknown'), $removeUrl(['tag'])],
            'origin' => ['Origin: ' . ($activeOrigin === 'unknown' ? 'Unknown' : \App\Novel::originCountryName(strtoupper($activeOrigin))), $removeUrl(['origin'])],
        }];
    }
    $clearAllUrl = $removeUrl([...\App\Support\LibraryFilters::KEYS, 'ids']);
@endphp

@section('title', $libraryTitle)

@section('content')
<div class="lib-page" data-view="{{ $view }}" data-filter="{{ $filter }}" @if($offlinePending) data-offline-pending @endif>
<div class="page-head lib-head">
    <div class="page-head-titles">
        <h1 class="page-title mb-0">{{ $libraryTitle }}</h1>
        <p class="lib-summary mb-0">
            <span class="mono-num">{{ number_format($chipCounts['all']) }}</span> {{ LibraryMedium::countNoun($medium, $chipCounts['all']) }}
            @unless($isBooks)
            · <span class="mono-num">{{ number_format($totals['downloaded']) }}</span> {{ LibraryMedium::unit($medium, 2) }} downloaded
            @endunless
            @if($totals['queued'] > 0)
                · <span class="mono-num">{{ number_format($totals['queued']) }}</span> queued
            @endif
            @if($hasFilters)
                · showing <span class="mono-num">{{ number_format($novels->total()) }}</span>
            @endif
        </p>
    </div>
    <div class="page-head-actions">
        @if($isBooks)
            {{-- Anyone can send a book; the owner matches and approves it. --}}
            @can('admin')
                @if(\App\Books\CalibreWeb::enabled())
                    <a href="{{ route('books.calibre') }}" class="btn btn-secondary">Import from Calibre</a>
                @endif
            @endcan
            <a href="{{ route('series.authors') }}" class="btn btn-secondary" id="seriesByAuthorLink">Series by author</a>
            {{-- Every audiobook (books' and standalone ones); the owner's inbox / matching page. --}}
            <a href="{{ route('audiobooks.index') }}" class="btn btn-secondary" id="audiobooksLink"><x-icon name="headphones" :size="14" /> Audiobooks</a>
            @can('admin')
                <a href="{{ route('audiobooks.manage') }}" class="btn btn-secondary">Audiobook inbox</a>
            @endcan
            <a href="{{ route('books.upload') }}" class="btn btn-primary">+ Upload a book</a>
        @elseif($isComics)
            {{-- Comics come in through the comics inbox (downloads or drop-in); readers request them. --}}
            @can('admin')
                <a href="{{ route('comics.manage') }}" class="btn btn-secondary">Comics inbox</a>
            @endcan
            @if(config('novarr.requests.enabled', true))
                <a href="{{ route('requests.index', ['medium' => 'comic']) }}" class="btn btn-primary">+ Request a comic</a>
            @endif
        @else
            @can('admin')
            <a href="{{ route('novels.discover', ['medium' => $medium]) }}" class="btn btn-primary">+ Add {{ $mediumNoun }}</a>
            @endcan
        @endif
        @if($view === 'grid')
            <button type="button" class="btn btn-secondary" id="libSelect" aria-pressed="false">Select</button>
        @endif
    </div>
</div>

<div class="lib-toolbar">
    {{-- From 768px the status chips keep their own row; on a phone they are
         in the Filters sheet with everything else (one toolbar row). --}}
    <nav class="lib-chips lib-only-wide" aria-label="Filter library" data-scroll-strip>
        @foreach($chips as $key => [$label, $count, $tone])
            <a href="{{ $chipUrl($key) }}" class="lib-chip {{ $filter === $key ? 'is-on' : '' }}" data-chip="{{ $key }}"
               @if($filter === $key) aria-current="page" @endif>
                {{ $label }}
                @if($count)
                    <span class="lib-chip-count {{ $tone }}">{{ number_format($count) }}</span>
                @elseif($key === 'offline')
                    <span class="lib-chip-count" data-offline-count hidden></span>
                @endif
            </a>
        @endforeach
    </nav>

    {{-- Phone: the library switch is navigation, not a filter: its own
         compact row (scrolls sideways if it does not fit), never in the sheet. --}}
    <nav class="lib-mediums lib-only-phone" aria-label="Library" data-scroll-strip>
        @foreach($mediums as $mKey => $mLabel)
            <a href="{{ $mediumUrl($mKey) }}" class="lib-chip {{ $medium === $mKey ? 'is-on' : '' }}" @if($medium === $mKey) aria-current="page" @endif>{{ $mLabel }}</a>
        @endforeach
    </nav>

    {{-- One row: search, (from 768px) library switch and sort, the Filters
         control and the view toggle. The filters themselves are in the
         sheet below; the hidden fields carry them through a search. --}}
    <form method="GET" action="{{ route('novels.index') }}" class="lib-tools" role="search">
        @foreach(['filter' => $filter === 'all' ? null : $filter, 'ids' => request('ids'), 'view' => $view, 'medium' => $medium, 'series' => $activeSeries, 'list' => $activeList['id'] ?? null, 'tag' => $activeTag, 'origin' => $activeOrigin] + array_diff_key($narrowed, ['genre' => true]) as $k => $v)
            @if($v !== null && $v !== '' && is_scalar($v))
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
        @endforeach
        @foreach($narrowed['genre'] ?? [] as $genre)
            <input type="hidden" name="genre[]" value="{{ $genre }}">
        @endforeach
        <input type="search" name="search" aria-label="Search {{ LibraryMedium::plural($medium) }}" class="form-control lib-search" placeholder="Search {{ LibraryMedium::plural($medium) }}…" value="{{ request('search') }}">
        {{-- Library: Novels or Manga, remembered in the session; switching
             keeps the view and sort and starts the filters over. --}}
        <div class="btn-group segmented lib-medium lib-only-wide" role="group" aria-label="Library">
            @foreach($mediums as $mKey => $mLabel)
                <a href="{{ $mediumUrl($mKey) }}" data-medium="{{ $mKey }}"
                   class="btn btn-secondary {{ $medium === $mKey ? 'active' : '' }}" @if($medium === $mKey) aria-current="true" @endif>{{ $mLabel }}</a>
            @endforeach
        </div>
        <label class="lib-sort lib-only-wide">
            <span class="visually-hidden">Sort by</span>
            <select name="sort" class="form-select" onchange="this.form.requestSubmit()">
                @foreach($sorts as $key => $label)
                    <option value="{{ $key }}" @selected($sort === $key)>Sort: {{ Str::lower($label) }}</option>
                @endforeach
            </select>
        </label>
        <button type="button" class="btn btn-secondary lib-filters-btn {{ $filterCount ? 'is-on' : '' }}" id="libFiltersOpen"
                data-sheet-open="#libFilters" aria-haspopup="dialog" aria-controls="libFilters" aria-expanded="false"
                data-filter-count="{{ $filterCount }}" @if($filterCount) aria-label="Filters, {{ $filterCount }} on" @endif>
            <x-icon name="filter" :size="14" /><span>Filters</span>
            @if($filterCount)<span class="lib-filters-count">· {{ $filterCount }}</span>@endif
        </button>
        <div class="btn-group segmented lib-viewtoggle" role="group" aria-label="View">
            <a href="{{ request()->fullUrlWithQuery(['view' => 'grid', 'page' => null, 'medium' => $medium]) }}" data-view-choice="grid" title="Grid"
               class="btn btn-secondary {{ $view === 'grid' ? 'active' : '' }}" @if($view === 'grid') aria-current="true" @endif>
                <x-icon name="layout-grid" :size="14" /><span class="lib-viewtoggle-label">Grid</span>
            </a>
            <a href="{{ request()->fullUrlWithQuery(['view' => 'table', 'page' => null, 'medium' => $medium]) }}" data-view-choice="table" title="Table"
               class="btn btn-secondary {{ $view === 'table' ? 'active' : '' }}" @if($view === 'table') aria-current="true" @endif>
                <x-icon name="list" :size="14" /><span class="lib-viewtoggle-label">Table</span>
            </a>
        </div>
    </form>

    @if($activeChips)
        @include('partials.filter-chips', ['chips' => $activeChips])
    @endif
</div>

{{-- The Filters sheet (resources/js/modal.js; resources/js/library-filters.js
     labels its button and closes it when nothing changed). Every filter, and
     on a phone the sort; applying keeps the search, library,
     view and series. Same query parameters as the old inline controls. --}}
<div class="nv-sheet lib-filter-sheet" id="libFilters" role="dialog" aria-modal="true" aria-labelledby="libFiltersTitle" hidden>
    <button type="button" class="nv-sheet-backdrop" data-sheet-close tabindex="-1" aria-label="Close"></button>
    <form method="GET" action="{{ route('novels.index') }}" class="nv-sheet-panel lib-filter-panel" data-lib-filters>
        <div class="nv-sheet-handle" aria-hidden="true"></div>
        <h2 class="nv-sheet-title" id="libFiltersTitle">Filters</h2>
        @foreach(['search' => request('search'), 'view' => $view, 'medium' => $medium, 'series' => $activeSeries] as $k => $v)
            @if($v !== null && $v !== '' && is_scalar($v))
                <input type="hidden" name="{{ $k }}" value="{{ $v }}">
            @endif
        @endforeach

        <div class="lib-filter-body">
            <fieldset class="lib-filter-group">
                <legend class="lib-filter-legend">Show</legend>
                <div class="lib-filter-pills">
                    @foreach($chips as $key => [$label, $count, $tone])
                        <input type="radio" class="btn-check" name="filter" value="{{ $key === 'all' ? '' : $key }}" id="libFilter-{{ $key }}" @checked($filter === $key)>
                        <label class="lib-chip" for="libFilter-{{ $key }}">
                            {{ $label }}@if($count) <span class="lib-chip-count {{ $tone }}">{{ number_format($count) }}</span>@endif
                        </label>
                    @endforeach
                </div>
            </fieldset>

            @if(!empty($readingLists))
                <div class="lib-filter-group">
                    <label class="lib-filter-legend" for="libFilterList">Category</label>
                    <select name="list" id="libFilterList" class="form-select lib-list">
                        <option value="">All series</option>
                        @foreach($readingLists as $rl)
                            <option value="{{ $rl['id'] }}" data-name="{{ $rl['name'] }}" data-count="{{ $rl['count'] }}" @selected($activeList && $activeList['id'] === $rl['id'])>{{ $rl['name'] }} ({{ number_format($rl['count']) }})</option>
                        @endforeach
                    </select>
                </div>
            @endif

            {{-- Worked out from the series themselves (NovelController::libraryNarrowing()):
                 each is here only when this library can answer it. --}}
            @if($narrowing['genres'])
                @include('partials.filter-genre', ['genreCounts' => $narrowing['genres'], 'activeGenres' => $narrowed['genre'] ?? []])
            @endif
            @if($narrowing['fiction'])
                @include('partials.filter-choice', ['name' => 'fiction', 'legend' => 'Fiction or non-fiction', 'choices' => $fictionChoices, 'active' => $narrowed['fiction'] ?? null])
            @endif
            @if($narrowing['status_offered'])
                @include('partials.filter-choice', ['name' => 'status', 'legend' => 'Series status', 'choices' => $statusChoices, 'active' => $narrowed['status'] ?? null])
            @endif
            @if($narrowing['in_series'])
                @include('partials.filter-choice', ['name' => 'in_series', 'legend' => 'Series', 'choices' => $inSeriesChoices, 'active' => $narrowed['in_series'] ?? null])
            @endif
            @if($narrowing['publishers'])
                @include('partials.filter-select', ['name' => 'publisher', 'legend' => 'Publisher', 'all' => 'All publishers', 'options' => $narrowing['publishers'], 'active' => $narrowed['publisher'] ?? null])
            @endif

            @if($tags->isNotEmpty())
                {{-- This library's tags only, junk left out (App\Support\LibraryTags);
                     the type-to-filter box is resources/js/tagpicker.js'. --}}
                <fieldset class="lib-filter-group lib-tag-filter" data-tag-filter>
                    <legend class="lib-filter-legend">Tag</legend>
                    @if($tags->count() > 8)
                        <input type="search" class="form-control tag-picker-search" placeholder="Filter tags…" aria-label="Filter the tags">
                    @endif
                    <div class="tag-picker-options lib-tag-options">
                        <label class="tag-picker-option lib-tag-all" data-tag-keep>
                            <input type="radio" class="form-check-input" name="tag" value="" @checked((string) $activeTag === '')>
                            <span>All tags</span>
                        </label>
                        @foreach($tags as $tag)
                            <label class="tag-picker-option">
                                <input type="radio" class="form-check-input" name="tag" value="{{ $tag->id }}" @checked((string) $activeTag === (string) $tag->id)>
                                <span>{{ $tag->name }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
            @endif

            {{-- Origin country (?origin=); counts are this library's series
                 (Novel::originCountry()). --}}
            @if(!empty($originCounts) && !$isBooks)
                <div class="lib-filter-group">
                    <label class="lib-filter-legend" for="libFilterOrigin">Origin</label>
                    <select name="origin" id="libFilterOrigin" aria-label="Filter by origin" class="form-select lib-origin">
                        <option value="">All origins</option>
                        @foreach(['jp' => 'JP', 'kr' => 'KR', 'cn' => 'CN', 'en' => 'EN'] as $oKey => $oCode)
                            <option value="{{ $oKey }}" @selected($activeOrigin === $oKey)>{{ \App\Novel::originCountryName($oCode) }} ({{ number_format($originCounts[$oKey] ?? 0) }})</option>
                        @endforeach
                        <option value="unknown" @selected($activeOrigin === 'unknown')>Unknown ({{ number_format($originCounts['unknown'] ?? 0) }})</option>
                    </select>
                </div>
            @endif

            {{-- Sort: inline in the toolbar from 768px; here on a phone. --}}
            <div class="lib-filter-group lib-only-phone">
                <label class="lib-filter-legend" for="libFilterSort">Sort</label>
                <select name="sort" id="libFilterSort" class="form-select">
                    @foreach($sorts as $key => $label)
                        <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="lib-filter-foot">
            <a href="{{ $clearAllUrl }}" class="btn btn-ghost" data-filter-clear @unless($filterCount) aria-disabled="true" @endunless>Clear all</a>
            <button type="submit" class="btn btn-primary" data-filter-apply>Done</button>
        </div>
    </form>
</div>

@if($activeList)
    {{-- The chosen reading list: its name and count, Rename (inline) and
         Delete (confirmation dialog) — resources/js/lists.js. The built-in
         "Want to read" and "Favourites" have neither (they can't be renamed
         or deleted), but link to their every-medium page. --}}
    @php $builtInList = ($activeList['kind'] ?? null) !== null; @endphp
    <section class="lib-listbar" {!! $builtInList ? '' : 'data-list-bar ' !!}data-list-id="{{ $activeList['id'] }}" aria-labelledby="libListTitle">
        <div class="lib-listbar-head">
            <x-icon :name="($activeList['kind'] ?? null) === \App\ReadingList::KIND_FAVOURITES ? 'heart' : 'bookmark'" :size="16" class="lib-listbar-icon" />
            <h2 class="lib-listbar-title" id="libListTitle" data-list-title>{{ $activeList['name'] }}</h2>
            <span class="lib-listbar-count"><span class="mono-num">{{ number_format($activeList['count']) }}</span> {{ LibraryMedium::countNoun($medium, $activeList['count']) }}</span>
        </div>
        <div class="lib-listbar-actions">
            @if($builtInList)
            <a href="{{ route($activeList['kind'] === \App\ReadingList::KIND_FAVOURITES ? 'favourites' : 'want_to_read') }}" class="btn btn-ghost btn-sm">Every medium</a>
            @else
            <button type="button" class="btn btn-ghost btn-sm" data-list-rename aria-expanded="false" aria-controls="libListRename">
                <x-icon name="pencil" :size="13" />Rename
            </button>
            <button type="button" class="btn btn-ghost btn-sm lib-listbar-delete" data-list-delete>
                <x-icon name="trash-2" :size="13" />Delete category
            </button>
            @endif
            <a href="{{ request()->fullUrlWithQuery(['list' => null, 'page' => null, 'medium' => $medium]) }}" class="btn btn-ghost btn-sm">Show all</a>
        </div>
        @unless($builtInList)
        <form class="lib-listbar-form" id="libListRename" data-list-rename-form hidden novalidate>
            <label for="libListName" class="visually-hidden">New name for the category</label>
            <input type="text" id="libListName" class="form-control form-control-sm" maxlength="{{ \App\ReadingList::MAX_NAME }}" autocomplete="off">
            <button type="submit" class="btn btn-sm btn-primary">Save</button>
            <button type="button" class="btn btn-sm btn-secondary" data-list-rename-cancel>Cancel</button>
        </form>
        @endunless
        <p class="lists-error" id="libListError" data-list-error role="alert" hidden></p>
        <p class="visually-hidden" data-list-status role="status" aria-live="polite"></p>
    </section>
@endif

@if($activeSeries !== null)
    {{-- One series of the Books library (?series=): its books in series
         order (series_index, then name). In Comics, one collection and its
         comic series; it has no page of its own. --}}
    <section class="lib-listbar lib-seriesbar" aria-labelledby="libSeriesTitle">
        <div class="lib-listbar-head">
            <x-icon name="library" :size="16" class="lib-listbar-icon" />
            <h2 class="lib-listbar-title" id="libSeriesTitle"><span class="lib-seriesbar-kicker">{{ $isComics ? 'Collection:' : 'Series:' }}</span> {{ $activeSeries }}</h2>
            <span class="lib-listbar-count">· <span class="mono-num">{{ number_format($activeSeriesCount) }}</span> {{ $isComics ? 'series' : Str::plural('book', $activeSeriesCount) }}</span>
        </div>
        <div class="lib-listbar-actions">
            @unless($isComics)
            <a href="{{ route('series.show', ['name' => $activeSeries]) }}" class="btn btn-secondary btn-sm" id="libSeriesPageLink">Series page</a>
            @endunless
            <a href="{{ request()->fullUrlWithQuery(['series' => null, 'page' => null, 'search' => null, 'medium' => $medium]) }}" class="btn btn-ghost btn-sm">
                <x-icon name="chevron-left" :size="13" />All {{ LibraryMedium::plural($medium) }}
            </a>
        </div>
    </section>
@endif

<div id="bulkBar" class="novels-bulk-bar">
    <span id="bulkCount" class="bulk-count"></span>
    <button type="button" id="bulkCategories" class="btn btn-secondary" data-bulk-categories>Set categories</button>
    <button type="button" id="bulkRead" class="btn btn-secondary">Mark as read</button>
    <button type="button" id="bulkUnread" class="btn btn-secondary">Mark as unread</button>
    @can('admin')
    <button type="button" id="bulkComplete" class="btn btn-secondary">Mark complete</button>
    <button type="button" id="bulkDelete" class="btn btn-outline-danger">Delete</button>
    @endcan
    <button type="button" id="bulkClear" class="btn btn-ghost ms-auto">Clear selection</button>
</div>

@if($offlinePending)
    <p class="library-status" id="libOfflineStatus">
        <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>Checking what is downloaded on this device…
    </p>
@elseif($view === 'grid')
    {{-- Cover-forward grid: whole-tile links, reading progress on the cover's
         bottom edge, a corner flag only for exceptions. --}}
    @if($novels->isEmpty())
        @include('novels._empty', ['hasFilters' => $hasFilters, 'filter' => $filter, 'medium' => $medium])
    @else
        @php
            $blank = ['read' => 0, 'new' => 0, 'total' => 0, 'percent' => 0, 'finished' => false];
            // Shelves (default sort, no filter): this page's tiles grouped,
            // keeping the sort order inside each shelf. Reading = at least one
            // chapter read with chapters left; Finished = every chapter on the
            // source read (the "Finished" chip); Not started = nothing read.
            // Otherwise one flat, untitled list.
            if ($shelved) {
                $shelves = ['reading' => [], 'unstarted' => [], 'finished' => []];
                foreach ($novels as $novel) {
                    $r = $novel instanceof \App\Books\SeriesCard ? $novel->reading($reading) : ($reading[$novel->id] ?? $blank);
                    $shelves[$r['finished'] ? 'finished' : ($r['read'] > 0 ? 'reading' : 'unstarted')][] = $novel;
                }
                $shelves = array_filter($shelves);
            } else {
                $shelves = ['all' => $novels->all()];
            }
            $shelfNames = ['reading' => 'Reading', 'unstarted' => 'Not started', 'finished' => 'Finished'];
            $tileIndex = 0;
        @endphp
        <div class="lib-fit" data-lib-fit>
        <div class="lib-shelves lib-fit-body" id="libGrid">
            @foreach($shelves as $shelf => $shelfNovels)
                <section class="lib-shelf" @if($shelved) aria-labelledby="shelf-{{ $shelf }}" @endif>
                    @if($shelved)
                        <h2 class="lib-shelf-title" id="shelf-{{ $shelf }}">{{ $shelfNames[$shelf] }} <span class="lib-shelf-count">{{ count($shelfNovels) }}</span></h2>
                    @endif
                    <ul class="lib-grid" role="list">
                        @foreach($shelfNovels as $novel)
                            @if($novel instanceof \App\Books\SeriesCard)
                                @php
                                    // A series: one card (its first book's cover on a
                                    // small stack, "N BOOKS"), opening the series page.
                                    // A collection of comics: the same, "N SERIES",
                                    // opening the collection's view (SeriesCard::url()).
                                    $card = $novel;
                                    $cr = $card->reading($reading);
                                    [$sub, $subTone] = match (true) {
                                        // A collection's comics got new issues: said first, as on a comic's own tile.
                                        $cr['new'] > 0 => [number_format($cr['new']) . ' NEW', 'tone-pending'],
                                        $cr['finished'] => ['FINISHED', 'tone-success'],
                                        $cr['read'] === 0 => ['NOT STARTED', 'tone-muted'],
                                        default => [$cr['books_finished'] . ' / ' . $card->count() . ' READ', ''],
                                    };
                                    $eager = $tileIndex++ < 6;
                                @endphp
                                <li class="lib-tile lib-tile-series" data-series="{{ $card->name }}">
                                    <a href="{{ $card->url() }}" class="lib-tile-link"
                                       title="{{ $card->name }} — {{ $card->kind() }} of {{ $card->count() }} {{ $card->unit() }}">
                                        <span class="lib-series-stack">
                                            <x-cover :novel="$card->cover" :progress="$cr['percent']" :eager="$eager" :chip="$card->count() . ' ' . strtoupper($card->unit())" decorative />
                                        </span>
                                        <span class="lib-tile-title" title="{{ $card->name }}">{{ $card->name }}</span>
                                        <span class="lib-tile-sub {{ $subTone }}">{{ $sub }}</span>
                                        <span class="lib-tile-origin"><span class="lib-tile-origin-text">{{ $card->cover->author ?: 'Unknown author' }}</span></span>
                                    </a>
                                </li>
                                @continue
                            @endif
                            @php
                                $r = $reading[$novel->id] ?? $blank;
                                // Download figure for the tooltip — same definition as the
                                // table and the novel page (NovelHealth::downloadProgress).
                                $prog = \App\Services\NovelHealth::downloadProgress(
                                    (int) ($novel->downloaded_chapters_count ?? 0),
                                    (int) ($novel->source_chapters_count ?? $novel->chapters_count ?? 0),
                                    (int) ($novel->no_of_chapters ?? 0)
                                );
                                $attention = isset($attentionIds[$novel->id]);
                                $flag = match (true) {
                                    $attention && ((int) $novel->scrape_failures >= 3 || (int) $novel->toc_failures >= 2) => \App\Enums\NovelState::Failed,
                                    $attention => \App\Enums\NovelState::Attention,
                                    !$novel->status && (bool) $novel->paused_at => \App\Enums\NovelState::Paused,
                                    default => null,
                                };
                                [$sub, $subTone] = match (true) {
                                    $r['new'] > 0 => [number_format($r['new']) . ' NEW', 'tone-pending'],
                                    $r['finished'] => ['FINISHED', 'tone-success'],
                                    $r['read'] === 0 => ['NOT STARTED', 'tone-muted'],
                                    default => [number_format($r['read']) . ' / ' . number_format($r['total']), ''],
                                };
                                // The origin moves off the cover into the caption:
                                // "TRANSLATED · ZH" becomes "Translated · ZH".
                                // First screenful across all shelves loads eagerly.
                                $eager = $tileIndex++ < 6;
                                $originChip = $novel->originChip();
                                $origin = null;
                                if ($originChip) {
                                    $parts = explode(' · ', $originChip);
                                    $parts[0] = ucfirst(strtolower($parts[0]));
                                    $origin = implode(' · ', $parts);
                                }
                            @endphp
                            <li class="lib-tile" data-id="{{ $novel->id }}">
                                <a href="{{ route('novels.show', $novel->id) }}" class="lib-tile-link"
                                   title="{{ $novel->name }} — {{ number_format($prog['downloaded']) }} of {{ number_format($prog['total']) }} · {{ $prog['percent'] }}% downloaded">
                                    <x-cover :novel="$novel" :progress="$r['percent']" :flag="$flag" :chapters="$prog['total']" :eager="$eager" :chip="$novel->isManga() ? 'MANGA' : ($novel->isComic() ? 'COMIC' : null)" decorative />
                                    {{-- In a collection's own view the collection is named above: "Season 8", not the whole name (SeriesCard::titleInCollection()). --}}
                                    <span class="lib-tile-title" title="{{ $novel->name }}">{{ $isComics && $activeSeries !== null ? \App\Books\SeriesCard::titleInCollection((string) $novel->name, $activeSeries) : $novel->name }}</span>
                                    <span class="lib-tile-sub {{ $subTone }}" data-reading="{{ $r['read'] }}/{{ $r['total'] }}">{{ $sub }}</span>
                                    @if($origin || $novel->originCountry())
                                        <span class="lib-tile-origin"><x-origin :novel="$novel" />@if($origin)<span class="lib-tile-origin-text">{{ $origin }}</span>@endif</span>
                                    @endif
                                    @if($isBooks && (string) $novel->series !== '')
                                        {{-- Listed on its own (a search, a series' view, or the
                                             series' only book here): where it sits in its series. --}}
                                        @php $seriesNo = \App\Books\BookSeries::formatIndex($novel->series_index); @endphp
                                        <span class="lib-tile-origin lib-tile-seriesline"><span class="lib-tile-origin-text">{{ $activeSeries !== null ? ($seriesNo !== null ? "Book {$seriesNo}" : 'Unnumbered') : \App\Books\BookSeries::label($novel->series, $novel->series_index) }}</span></span>
                                    @endif
                                </a>
                                <input type="checkbox" class="form-check-input novel-check lib-tile-check" value="{{ $novel->id }}" aria-label="Select {{ $novel->name }}" tabindex="-1">
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
        @if($novels->hasPages())
            <div class="lib-fit-foot">
                {{ $novels->appends(array_merge(request()->query(), ['medium' => $medium]))->links() }}
            </div>
        @endif
        </div>
    @endif
@else
<div class="dash-panel lib-fit" data-lib-fit>
    {{-- Below 900px the table collapses to the novel-row list (handoff) --}}
    <div class="novels-list">
        @forelse($novels as $novel)
            @if($novel instanceof \App\Books\SeriesCard)
                {{-- A series: one row (its first book's cover, "<Series> · N books"), opening the series page; a collection of comics likewise ("· N series"). --}}
                @php $cr = $novel->reading($reading); @endphp
                <div class="novel-row lib-series-row" data-series="{{ $novel->name }}">
                    <a href="{{ $novel->url() }}" class="novel-row-link">
                        @if($thumb = $novel->cover->coverUrl('sm'))
                            <span class="lib-series-thumb"><img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" class="cover-thumb"></span>
                        @else
                            <div class="cover-placeholder" aria-hidden="true"><x-icon name="library" :size="16" /></div>
                        @endif
                        <div class="novel-row-body">
                            <div class="novel-row-title">{{ $novel->name }} · {{ $novel->count() }} {{ $novel->unit() }}</div>
                            <div class="novel-row-meta">{{ $novel->cover->author ?? 'Unknown author' }} · {{ $novel->kind() }}</div>
                            <div class="novel-row-counts">{{ $cr['books_finished'] }} of {{ $novel->count() }} {{ $novel->unit() }} finished · read {{ number_format($cr['read']) }} of {{ number_format($cr['total']) }} · {{ $cr['percent'] }}%</div>
                            <div class="novel-row-progress" aria-hidden="true"><span class="bar-reading" style="width: {{ $cr['percent'] }}%"></span></div>
                        </div>
                    </a>
                </div>
                @continue
            @endif
            @php
                // One progress definition, shared with the novel page:
                // downloaded ÷ chapters known to the source (NovelHealth).
                $prog = \App\Services\NovelHealth::downloadProgress(
                    (int) ($novel->downloaded_chapters_count ?? 0),
                    (int) ($novel->source_chapters_count ?? $novel->chapters_count ?? 0),
                    (int) ($novel->no_of_chapters ?? 0)
                );
                $total = $prog['total'];
                $downloaded = $prog['downloaded'];
                $pct = $prog['percent'];
                $isCompleted = (bool) $novel->status;
                $isPaused = !$isCompleted && $novel->paused_at;
                $progState = \App\Services\NovelHealth::progressState($pct, $isCompleted, (bool) $isPaused, isset($attentionIds[$novel->id]));
                $barClass = \App\Enums\NovelState::from($progState)->barClass();
                // Reading progress, from the same cached index as the grid.
                $r = $reading[$novel->id] ?? ['read' => 0, 'total' => 0, 'percent' => 0];
            @endphp
            <div class="novel-row">
                <input type="checkbox" class="form-check-input novel-check flex-shrink-0" value="{{ $novel->id }}" aria-label="Select {{ $novel->name }}">
                <a href="{{ route('novels.show', $novel->id) }}" class="novel-row-link">
                    @if($thumb = $novel->coverUrl('sm'))
                        <img src="{{ $thumb }}" alt="Cover of {{ $novel->name }}" loading="lazy" decoding="async" class="cover-thumb">
                    @else
                        <div class="cover-placeholder" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></div>
                    @endif
                    <div class="novel-row-body">
                        <div class="novel-row-title">{{ $novel->name }} <x-origin :novel="$novel" class="align-text-bottom" /></div>
                        <div class="novel-row-meta">{{ $novel->author ?? 'Unknown author' }}@if($isBooks && (string) $novel->series !== '') · {{ \App\Books\BookSeries::label($novel->series, $novel->series_index) }}@endif</div>
                        <div class="novel-row-counts">Read {{ number_format($r['read']) }} of {{ number_format($r['total']) }} · {{ $r['percent'] }}%</div>
                        <div class="novel-row-progress" aria-hidden="true"><span class="bar-reading" style="width: {{ $r['percent'] }}%"></span></div>
                        <div class="novel-row-counts">Downloaded {{ number_format($downloaded) }} of {{ number_format($total) }} on source · {{ $pct }}%</div>
                        <div class="novel-row-progress" aria-hidden="true"><span class="{{ $barClass }}" style="width: {{ $pct }}%"></span></div>
                    </div>
                    <x-status :state="\App\Enums\NovelState::forNovel($novel)" publication />
                </a>
            </div>
        @empty
            @include('novels._empty', ['hasFilters' => $hasFilters, 'filter' => $filter, 'medium' => $medium])
        @endforelse
    </div>

    {{-- 900px and up: the full table (handoff §4 column recipe) --}}
    <div class="table-responsive novels-table lib-fit-body">
        <table class="table table-hover table-novels align-middle">
            <caption class="visually-hidden">Novels in the library</caption>
            <thead>
                <tr>
                    <th class="col-select"><input type="checkbox" id="selectAll" class="form-check-input" aria-label="Select all novels"></th>
                    <th class="col-cover"><span class="visually-hidden">Cover</span></th>
                    <th>Name</th>
                    <th class="col-author">Author</th>
                    {{-- Grouped by series (the whole Books library), a series is a row of its
                         own and a lone book names its series under its title: no column.
                         A search and a series' own view list books flat, with the column. --}}
                    @php $seriesColumn = $isBooks && !($groupedBySeries ?? false); @endphp
                    @if($seriesColumn)
                        <th class="col-series">Series</th>
                    @endif
                    <th class="col-status">Status</th>
                    <th class="col-read">Read</th>
                    <th class="col-progress">Downloaded</th>
                    <th class="col-chapters">{{ ucfirst(LibraryMedium::unit($medium, 2)) }}</th>
                    <th class="col-actions"><span class="visually-hidden">Actions</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse($novels as $novel)
                    @if($novel instanceof \App\Books\SeriesCard)
                        {{-- A series: one row with its books' reading figures (SeriesCard::reading()), opening the series page; a collection of comics likewise. --}}
                        @php $cr = $novel->reading($reading); @endphp
                        <tr class="lib-series-row" data-series="{{ $novel->name }}">
                            <td class="col-select"></td>
                            <td class="col-cover">
                                @if($thumb = $novel->cover->coverUrl('sm'))
                                    <span class="lib-series-thumb"><img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" class="cover-thumb"></span>
                                @else
                                    <div class="cover-placeholder" aria-hidden="true"><x-icon name="library" :size="16" /></div>
                                @endif
                            </td>
                            <td>
                                <a href="{{ $novel->url() }}" class="novel-name">{{ $novel->name }}</a>
                                <span class="text-muted">· <span class="mono-num">{{ $novel->count() }}</span> {{ $novel->unit() }}</span>
                            </td>
                            <td class="col-author">{{ $novel->cover->author ?? '—' }}</td>
                            @if($seriesColumn)<td class="col-series"><a href="{{ $novel->url() }}" class="lib-series-cell">Series page</a></td>@endif
                            <td class="col-status">
                                @if($cr['finished'])
                                    <span class="tone-success">Finished</span>
                                @else
                                    <span class="text-muted">{{ $cr['books_finished'] }} of {{ $novel->count() }} finished</span>
                                @endif
                            </td>
                            <td class="col-read" title="{{ number_format($cr['read']) }} of {{ number_format($cr['total']) }} {{ LibraryMedium::unit($medium, 2) }} read">
                                <div class="progress-inline">
                                    <div class="progress progress-reading" role="progressbar" aria-label="{{ ucfirst(LibraryMedium::unit($medium, 2)) }} read" aria-valuenow="{{ $cr['percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuetext="{{ number_format($cr['read']) }} of {{ number_format($cr['total']) }} read">
                                        <div class="progress-bar" style="width: {{ $cr['percent'] }}%"></div>
                                    </div>
                                    <span class="progress-value" data-read-percent>{{ $cr['percent'] }}%</span>
                                </div>
                            </td>
                            <td class="col-progress"></td>
                            <td class="col-chapters"></td>
                            <td class="col-actions"></td>
                        </tr>
                        @continue
                    @endif
                    @php
                        // One progress definition, shared with the novel page:
                        // downloaded ÷ chapters known to the source (NovelHealth).
                        $prog = \App\Services\NovelHealth::downloadProgress(
                            (int) ($novel->downloaded_chapters_count ?? 0),
                            (int) ($novel->source_chapters_count ?? $novel->chapters_count ?? 0),
                            (int) ($novel->no_of_chapters ?? 0)
                        );
                        $total = $prog['total'];
                        $downloaded = $prog['downloaded'];
                        $pct = $prog['percent'];
                        $isCompleted = (bool) $novel->status;
                        $isPaused = !$isCompleted && $novel->paused_at;
                        $progState = \App\Services\NovelHealth::progressState($pct, $isCompleted, (bool) $isPaused, isset($attentionIds[$novel->id]));
                        $barClass = \App\Enums\NovelState::from($progState)->barClass();
                        $r = $reading[$novel->id] ?? ['read' => 0, 'total' => 0, 'percent' => 0];
                    @endphp
                    <tr>
                        <td class="col-select"><input type="checkbox" class="form-check-input novel-check" value="{{ $novel->id }}" aria-label="Select {{ $novel->name }}"></td>
                        <td class="col-cover">
                            @if($thumb = $novel->coverUrl('sm'))
                                <img src="{{ $thumb }}" alt="Cover of {{ $novel->name }}" loading="lazy" decoding="async" class="cover-thumb">
                            @else
                                <div class="cover-placeholder" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></div>
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('novels.show', $novel->id) }}" class="novel-name">{{ $novel->name }}</a>
                            <x-origin :novel="$novel" class="ms-1 align-text-bottom" />
                            {{-- Grouped by series: a book that is the only one of its series here names it under its title. --}}
                            @if($isBooks && !$seriesColumn && (string) $novel->series !== '')
                                <span class="lib-series-under"><a href="{{ route('series.show', ['name' => $novel->series]) }}" class="lib-series-cell">{{ $novel->series }}</a>@if(($underNo = \App\Books\BookSeries::formatIndex($novel->series_index)) !== null) <span class="mono-num">#{{ $underNo }}</span>@endif</span>
                            @endif
                        </td>
                        <td class="col-author">{{ $novel->author ?? '—' }}</td>
                        @if($seriesColumn)
                            <td class="col-series">
                                @if((string) $novel->series !== '')
                                    <a href="{{ route('novels.index', ['medium' => $medium, 'series' => $novel->series, 'view' => $view]) }}" class="lib-series-cell">{{ $novel->series }}</a>@if(($seriesNo = \App\Books\BookSeries::formatIndex($novel->series_index)) !== null) <span class="mono-num text-muted">#{{ $seriesNo }}</span>@endif
                                @else
                                    —
                                @endif
                            </td>
                        @endif
                        <td class="col-status">
                            <x-status :state="\App\Enums\NovelState::forNovel($novel)" publication />
                        </td>
                        <td class="col-read" title="{{ number_format($r['read']) }} of {{ number_format($r['total']) }} {{ LibraryMedium::unit($medium, 2) }} read">
                            <div class="progress-inline">
                                <div class="progress progress-reading" role="progressbar" aria-label="{{ ucfirst(LibraryMedium::unit($medium, 2)) }} read" aria-valuenow="{{ $r['percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-valuetext="{{ number_format($r['read']) }} of {{ number_format($r['total']) }} read">
                                    <div class="progress-bar" style="width: {{ $r['percent'] }}%"></div>
                                </div>
                                <span class="progress-value" data-read-percent>{{ $r['percent'] }}%</span>
                            </div>
                        </td>
                        <td class="col-progress" title="{{ number_format($downloaded) }} of {{ number_format($total) }} on source downloaded">
                            <div class="progress-inline">
                                <div class="progress" role="progressbar" aria-label="Downloaded {{ LibraryMedium::unit($medium, 2) }}" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100">
                                    <div class="progress-bar {{ $barClass }}" style="width: {{ $pct }}%"></div>
                                </div>
                                <span class="progress-value" data-progress-percent>{{ $pct }}%</span>
                            </div>
                        </td>
                        <td class="col-chapters" title="Downloaded of {{ LibraryMedium::unit($medium, 2) }} on source">{{ number_format($downloaded) }} / {{ number_format($total) }}</td>
                        <td class="col-actions">
                            @can('admin')
                            <span class="row-actions">
                                <button type="button" class="btn btn-outline-success novel-complete-btn" data-id="{{ $novel->id }}" data-completed="{{ $novel->status ? 1 : 0 }}" data-paused="{{ $novel->paused_at ? 1 : 0 }}" title="{{ $novel->status ? 'Mark active' : 'Mark complete' }}" aria-label="Toggle complete">
                                    <x-icon name="check" :size="14" />
                                </button>
                                <button type="button" class="btn btn-outline-danger novel-delete-btn" data-id="{{ $novel->id }}" data-name="{{ $novel->name }}" title="Delete novel" aria-label="Delete {{ $novel->name }}">
                                    <x-icon name="trash-2" :size="14" />
                                </button>
                            </span>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $seriesColumn ? 10 : 9 }}">@include('novels._empty', ['hasFilters' => $hasFilters, 'filter' => $filter, 'medium' => $medium])</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if($novels->hasPages())
        <div class="dash-panel-foot">
            {{ $novels->appends(array_merge(request()->query(), ['medium' => $medium]))->links() }}
        </div>
    @endif
</div>

@endif
</div>
@endsection

@push('scripts')
<script>
(function(){
    const page = document.querySelector('.lib-page');
    if (!page) return;

    // --- Remember Grid/Table ---
@include('partials._remember_view_js')
    if (rememberView(page, 'novarr.libraryView')) return;

    // --- Offline chip: what's downloaded lives in this browser's IndexedDB. ---
    const withLibrary = (fn) => {
        if (window.Novarr?.getLibrary) fn();
        else window.addEventListener('load', fn, { once: true });
    };
    withLibrary(() => {
        window.Novarr?.getLibrary?.().then((novels) => {
            const ids = novels.map(n => n.id).filter(Boolean);
            const count = document.querySelector('[data-offline-count]');
            if (count && ids.length) {
                count.textContent = ids.length;
                count.hidden = false;
            }
            if (page.hasAttribute('data-offline-pending')) {
                const p = new URLSearchParams(location.search);
                p.set('ids', ids.join(','));
                const url = `${location.pathname}?${p}`;
                window.Turbo ? Turbo.visit(url, { action: 'replace' }) : location.replace(url);
            }
        }).catch(() => {});
    });

    // --- Bulk selection (table checkboxes, or the grid's Select mode) ---
    const bulkBar = document.getElementById('bulkBar');
    const selectAll = document.getElementById('selectAll');
    const grid = document.getElementById('libGrid');
    const selectBtn = document.getElementById('libSelect');
    const checks = () => [...document.querySelectorAll('.novel-check')];
    // The mobile card list and desktop table both render a checkbox per novel,
    // so dedupe by value.
    const selected = () => [...new Set(checks().filter(c => c.checked).map(c => c.value))];

    // --- The list fills the rest of the window and scrolls inside it, so
    // the filters and search above stay in view. CSS applies the height on
    // desktop only; phones keep the normal page scroll.
    const fitEl = document.querySelector('[data-lib-fit]');
    function fitList() {
        if (!fitEl) return;
        const top = fitEl.getBoundingClientRect().top + window.scrollY;
        const gap = parseFloat(getComputedStyle(document.getElementById('main-content')).paddingBottom) || 0;
        fitEl.style.setProperty('--lib-fit-h', `${Math.max(0, Math.floor(window.innerHeight - top - gap))}px`);
    }
    fitList();
    window.addEventListener('resize', fitList);
    document.addEventListener('turbo:before-cache', () => window.removeEventListener('resize', fitList), { once: true });
    document.fonts?.ready.then(fitList);

    function refreshBulkBar() {
        const n = selected().length;
        if (bulkBar) {
            bulkBar.classList.toggle('is-active', n > 0);
            document.getElementById('bulkCount').textContent = `${n} selected`;
            fitList();
        }
        if (selectAll) {
            selectAll.checked = n > 0 && n === checks().length;
            selectAll.indeterminate = n > 0 && n < checks().length;
        }
        grid?.querySelectorAll('.lib-tile').forEach(t =>
            t.classList.toggle('is-selected', !!t.querySelector('.novel-check')?.checked));
    }

    function setSelecting(on) {
        if (!grid) return;
        grid.classList.toggle('is-selecting', on);
        selectBtn?.setAttribute('aria-pressed', String(on));
        if (selectBtn) selectBtn.textContent = on ? 'Done' : 'Select';
        grid.querySelectorAll('.lib-tile-check').forEach(c => c.tabIndex = on ? 0 : -1);
        if (!on) checks().forEach(c => c.checked = false);
        refreshBulkBar();
    }
    selectBtn?.addEventListener('click', () => setSelecting(!grid.classList.contains('is-selecting')));

    // Long-press (touch) or right-click a tile: Select mode with that tile
    // selected (Mihon-style; docs/plans/categories-and-home.md).
    function selectTile(tile) {
        const box = tile?.querySelector('.novel-check');
        if (!box) return false;
        if (!grid.classList.contains('is-selecting')) setSelecting(true);
        box.checked = true;
        refreshBulkBar();
        navigator.vibrate?.(15);
        return true;
    }
    let pressTimer = null;
    let pressed = false;
    grid?.addEventListener('contextmenu', (e) => {
        const tile = e.target.closest('.lib-tile');
        if (tile && selectTile(tile)) e.preventDefault();
    });
    grid?.addEventListener('pointerdown', (e) => {
        if (e.pointerType !== 'touch') return;
        const tile = e.target.closest('.lib-tile');
        if (!tile) return;
        pressed = false;
        clearTimeout(pressTimer);
        pressTimer = setTimeout(() => { pressed = selectTile(tile); }, 500);
    });
    ['pointerup', 'pointercancel', 'pointermove'].forEach((type) => grid?.addEventListener(type, (e) => {
        if (type === 'pointermove' && Math.abs(e.movementX) + Math.abs(e.movementY) < 4) return;
        clearTimeout(pressTimer);
    }));
    // The click that ends a long-press must not open the series or untick it.
    grid?.addEventListener('click', (e) => {
        if (!pressed) return;
        pressed = false;
        e.preventDefault();
        e.stopImmediatePropagation();
    }, true);

    // In Select mode a tile click toggles its checkbox instead of navigating.
    grid?.addEventListener('click', (e) => {
        if (!grid.classList.contains('is-selecting')) return;
        const tile = e.target.closest('.lib-tile');
        if (!tile || e.target.classList.contains('novel-check')) return;
        const box = tile.querySelector('.novel-check');
        // A series card has no checkbox: it still opens the series.
        if (!box) return;
        e.preventDefault();
        box.checked = !box.checked;
        refreshBulkBar();
    });

    checks().forEach(c => c.addEventListener('change', refreshBulkBar));
    selectAll?.addEventListener('change', () => {
        checks().forEach(c => c.checked = selectAll.checked);
        refreshBulkBar();
    });
    document.getElementById('bulkClear')?.addEventListener('click', () => {
        checks().forEach(c => c.checked = false);
        refreshBulkBar();
    });

    // Same classes the x-status component renders (App\Enums\NovelState::badgeClass()):
    // completed and paused are muted, active the success triad; the title as NovelState::publicationTitle().
    function badgeFor(completed, paused) {
        if (completed) return ['badge badge-completed', 'Completed', 'Publication status: complete'];
        if (paused) return ['badge badge-paused', 'Paused', ''];
        return ['badge badge-active', 'Active', 'Publication status: ongoing'];
    }

    // Update a table row's status badge + complete button in place, so list
    // actions don't trigger a full-page reload.
    function setNovelComplete(btn, completed) {
        const paused = btn.dataset.paused === '1';
        btn.dataset.completed = completed ? '1' : '0';
        btn.title = completed ? 'Mark active' : 'Mark complete';

        const cell = btn.closest('tr')?.querySelector('td.col-status');
        if (!cell) return;
        let badge = cell.querySelector('.badge');
        if (!badge) {
            badge = document.createElement('span');
            cell.appendChild(badge);
        }
        const [cls, label, title] = badgeFor(completed, paused);
        badge.className = cls;
        badge.textContent = label;
        if (title) badge.title = title; else badge.removeAttribute('title');
    }

    async function bulkAction(action) {
        const ids = selected();
        if (!ids.length) return;

        if (action === 'delete' && !await Novarr.confirmDialog(
            `Delete ${ids.length} novel(s) and all of their chapters? You can restore them from the Trash.`,
            { title: 'Delete novels', confirmText: 'Delete', danger: true }
        )) return;
        if (action === 'complete' && !await Novarr.confirmDialog(
            `Mark ${ids.length} novel(s) as complete?`,
            { title: 'Mark complete', confirmText: 'Mark complete' }
        )) return;

        if (action === 'read' && !await Novarr.confirmDialog(
            `Mark every chapter of ${ids.length} series as read?`,
            { title: 'Mark as read', confirmText: 'Mark as read' }
        )) return;
        if (action === 'unread' && !await Novarr.confirmDialog(
            `Mark every chapter of ${ids.length} series as unread? Your reading progress in them is cleared.`,
            { title: 'Mark as unread', confirmText: 'Mark as unread', danger: true }
        )) return;

        try {
            const { data } = await Novarr.api('POST', '{{ route('novels.bulk') }}', { action, ids });

            if (data.success) {
                const boxes = checks().filter(c => c.checked);
                if (action === 'delete') {
                    boxes.forEach(c => (c.closest('tr') ?? c.closest('.novel-row') ?? c.closest('.lib-tile'))?.remove());
                    Novarr.showToast(`Deleted ${ids.length} novel(s).`, 'success');
                } else if (action === 'read' || action === 'unread') {
                    // Reload so the Read column, shelves and chip counts all
                    // show the server's numbers; the toast follows the reload.
                    const message = `Marked ${Number(data.chapters || 0).toLocaleString()} chapter(s) ${action} in ${ids.length} series.`;
                    if (window.Turbo) {
                        document.addEventListener('turbo:load', () => Novarr.showToast(message, 'success'), { once: true });
                        Turbo.visit(location.href, { action: 'replace' });
                    } else {
                        location.reload();
                    }
                    return;
                } else {
                    boxes.forEach(c => {
                        const cbtn = c.closest('tr')?.querySelector('.novel-complete-btn');
                        if (cbtn) setNovelComplete(cbtn, true);
                        c.checked = false;
                    });
                    Novarr.showToast(`Marked ${ids.length} novel(s) complete.`, 'success');
                }
                refreshBulkBar();
            } else {
                Novarr.showToast(data.message || 'Bulk action failed.', 'danger');
            }
        } catch (err) {
            Novarr.showToast('Error: ' + err.message, 'danger');
        }
    }

    document.getElementById('bulkDelete')?.addEventListener('click', () => bulkAction('delete'));
    document.getElementById('bulkComplete')?.addEventListener('click', () => bulkAction('complete'));
    document.getElementById('bulkRead')?.addEventListener('click', () => bulkAction('read'));
    document.getElementById('bulkUnread')?.addEventListener('click', () => bulkAction('unread'));

    // --- Toggle complete (table rows) ---
    document.querySelectorAll('.novel-complete-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.preventDefault();
            btn.disabled = true;
            try {
                const { data } = await Novarr.api('POST', `/novels/${btn.dataset.id}/toggle-complete`);
                if (data.success) {
                    setNovelComplete(btn, data.completed);
                    Novarr.showToast(data.completed ? 'Marked complete.' : 'Marked active.', 'success');
                } else {
                    Novarr.showToast('Failed to update.', 'danger');
                }
            } catch (err) {
                Novarr.showToast('Error: ' + err.message, 'danger');
            } finally {
                btn.disabled = false;
            }
        });
    });

    // --- Single delete (table rows) ---
    document.querySelectorAll('.novel-delete-btn').forEach(btn => {
        btn.addEventListener('click', async (e) => {
            e.preventDefault();
            const name = btn.dataset.name;

            const ok = await Novarr.confirmDialog(
                `Delete "${name}" and all of its chapters? You can restore it from the Trash.`,
                { title: 'Delete novel', confirmText: 'Delete', danger: true }
            );
            if (!ok) return;

            btn.disabled = true;

            try {
                const { data } = await Novarr.api('DELETE', `/novels/${btn.dataset.id}`);

                if (data.success) {
                    btn.closest('tr')?.remove();
                    Novarr.showToast(`Deleted "${name}".`, 'success');
                } else {
                    btn.disabled = false;
                    Novarr.showToast('Failed to delete novel.', 'danger');
                }
            } catch (err) {
                btn.disabled = false;
                Novarr.showToast('Error: ' + err.message, 'danger');
            }
        });
    });

})();
</script>
@endpush
