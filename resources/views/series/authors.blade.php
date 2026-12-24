@extends('layouts.app')

@section('title', 'Series by author')

@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [
        ['Books', route('novels.index', ['medium' => 'book'])],
        ['Series by author'],
    ]])
@endsection

{{-- Every BOOK series under its authors (SeriesController::authors(),
     App\Books\SeriesIndex), as a table ($rows: one per author and series,
     sorted by $sort and $dir) or a grid of authors ($covers: each author's
     first series' first book, by series key). How much of a series the
     library has is the series page's own figures. A co-written series is
     under each of its authors, whose name opens the author's page
     (series.author). $notFound: ?author= names nobody the library has, so
     everybody is shown, with a word about it. --}}
@section('content')
@php
    // The letter bar: each initial that has authors, to its first author. A to Z, then #.
    $letters = [];
    foreach ($authors as $a) {
        $letters[$a['initial']] ??= $a['anchor'];
    }
    uksort($letters, fn($a, $b) => [$a === '#', $a] <=> [$b === '#', $b]);
    // In another order a letter's authors are not together: its link sorts the table by author first.
    $letterUrl = $view === 'grid' || ($sort === 'author' && $dir === 'asc')
        ? ''
        : request()->fullUrlWithQuery(['view' => $view, 'sort' => 'author', 'dir' => 'asc']);

    $fold = fn(string $name) => \App\Books\SeriesIndex::fold($name);
    $columns = ['author' => 'Author', 'series' => 'Series', 'held' => 'In library', 'total' => 'Total'];
@endphp
<div class="series-authors" data-view="{{ $view }}">
    <header class="page-head">
        <div class="page-head-titles">
            <span class="page-head-kicker">Books</span>
            <h1 class="page-title mb-0" id="seriesAuthorsTitle">Series by author</h1>
            <p class="page-head-sub mb-0"><span id="seriesAuthorsTotals"><span class="mono-num">{{ number_format($totalSeries) }}</span> series · <span class="mono-num">{{ number_format($totalAuthors) }}</span> {{ $totalAuthors === 1 ? 'author' : 'authors' }}</span></p>
        </div>
        <div class="page-head-actions lib-tools">
            @if($totalSeries > 0)
                <div class="btn-group segmented lib-viewtoggle" role="group" aria-label="View">
                    <a href="{{ request()->fullUrlWithQuery(['view' => 'grid']) }}" data-view-choice="grid" title="Grid"
                       class="btn btn-secondary {{ $view === 'grid' ? 'active' : '' }}" @if($view === 'grid') aria-current="true" @endif>
                        <x-icon name="layout-grid" :size="14" /><span class="lib-viewtoggle-label">Grid</span>
                    </a>
                    <a href="{{ request()->fullUrlWithQuery(['view' => 'table']) }}" data-view-choice="table" title="Table"
                       class="btn btn-secondary {{ $view === 'table' ? 'active' : '' }}" @if($view === 'table') aria-current="true" @endif>
                        <x-icon name="list" :size="14" /><span class="lib-viewtoggle-label">Table</span>
                    </a>
                </div>
            @endif
            <a href="{{ route('novels.index', ['medium' => 'book']) }}" class="btn btn-secondary">All books</a>
        </div>
    </header>

    @if($totalSeries === 0)
        <x-empty title="No book series in your library yet." id="seriesAuthorsEmpty" />
    @else
        @if($notFound)
            <p class="series-authors-note" id="seriesAuthorsNotFound" role="status">No series by “{{ $author }}” in your library.</p>
        @endif
        {{-- Needs the page script, which shows it. --}}
        <div class="series-authors-find" id="seriesAuthorsFindBox" hidden>
            <input type="search" id="seriesAuthorsFind" class="form-control" placeholder="Find an author or a series…" aria-label="Find an author or a series" autocomplete="off">
            <p id="seriesAuthorsFound" class="visually-hidden" aria-live="polite"></p>
        </div>
        <nav class="series-authors-letters" id="seriesAuthorsLetters" aria-label="Jump to a letter">
            @foreach($letters as $letter => $anchor)
                <a href="{{ $letterUrl }}#{{ $anchor }}">{{ $letter }}</a>
            @endforeach
        </nav>
        <p class="series-authors-note" id="seriesAuthorsNone" hidden>Nothing matches.</p>

        @if($view === 'grid')
            <div class="series-cards" id="seriesAuthorsList">
                @foreach($authors as $a)
                    @php
                        $cover = $covers[$a['series'][0]['key']] ?? null;
                        $books = array_sum(array_column($a['series'], 'theirs'));
                        $more = array_slice(array_column($a['series'], 'name'), 3);
                    @endphp
                    <article class="series-author-card series-card" id="{{ $a['anchor'] }}" data-author="{{ $fold($a['name']) }}" data-series="{{ implode(' ', array_map($fold, array_column($a['series'], 'name'))) }}">
                        <div class="series-card-cover">
                            @if($cover)
                                {{-- The chapter count given: the cover never loads the chapters itself. --}}
                                <x-cover :novel="$cover" size="sm" :chapters="0" decorative />
                            @else
                                <span class="series-entry-nocover" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></span>
                            @endif
                        </div>
                        <div class="series-card-body">
                            <h2 class="series-card-title">
                                @if($a['key'] !== '')
                                    <a href="{{ route('series.authors', ['author' => $a['name']]) }}" data-author-name>{{ $a['name'] }}</a>
                                @else
                                    {{ $a['name'] }}
                                @endif
                            </h2>
                            <p class="series-card-line">
                                <span><span class="mono-num">{{ number_format(count($a['series'])) }}</span> series</span>
                                <span><span class="mono-num">{{ number_format($books) }}</span> {{ $books === 1 ? 'book' : 'books' }} in the library</span>
                            </p>
                            <ul class="series-author-names" role="list">
                                @foreach(array_slice($a['series'], 0, 3) as $s)
                                    <li><a href="{{ route('series.show', ['name' => $s['name']]) }}" data-series-name>{{ $s['name'] }}</a></li>
                                @endforeach
                                @if($more !== [])
                                    {{-- The names not shown, as written, for the find box. --}}
                                    <li class="series-author-more" data-names="{{ implode(' ', $more) }}">+{{ number_format(count($more)) }} more</li>
                                @endif
                            </ul>
                        </div>
                    </article>
                @endforeach
            </div>
        @else
            <div class="series-authors-tablewrap" id="seriesAuthorsList">
                <table class="table table-hover align-middle series-authors-table">
                    <caption class="visually-hidden">Every book series under its authors, with how many of its books are in the library</caption>
                    <thead>
                        <tr>
                            @foreach($columns as $key => $label)
                                <th scope="col" class="col-{{ $key }}" @if($sort === $key) aria-sort="{{ $dir === 'asc' ? 'ascending' : 'descending' }}" @endif><a href="{{ request()->fullUrlWithQuery(['sort' => $key, 'dir' => $sort === $key && $dir === 'asc' ? 'desc' : 'asc']) }}">{{ $label }}@if($sort === $key)<x-icon name="chevron-down" :size="12" />@endif</a></th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @php $anchored = []; @endphp
                        @foreach($rows as ['author' => $a, 'series' => $s])
                            {{-- An author's first row carries their anchor. --}}
                            <tr class="series-authors-row{{ $s['known'] && $s['held'] === $s['listed'] ? ' is-complete' : '' }}"@if(!isset($anchored[$a['anchor']])) id="{{ $a['anchor'] }}"@endif data-author="{{ $fold($a['name']) }}" data-series="{{ $fold($s['name']) }}">
                                <td class="col-author">
                                    @if($a['key'] !== '')
                                        <a href="{{ route('series.authors', ['author' => $a['name']]) }}" data-author-name>{{ $a['name'] }}</a>
                                    @else
                                        {{ $a['name'] }}
                                    @endif
                                </td>
                                <td class="col-series">
                                    <a href="{{ route('series.show', ['name' => $s['name']]) }}" data-series-name>{{ $s['name'] }}</a>
                                    @if($s['theirs'] < $s['works'])
                                        <span class="series-author-theirs">· <span class="mono-num">{{ number_format($s['theirs']) }}</span> by this author</span>
                                    @endif
                                </td>
                                <td class="col-held mono-figure">{{ number_format($s['held']) }}</td>
                                <td class="col-total mono-figure">@if($s['known']){{ number_format($s['listed']) }}@else<span aria-hidden="true">—</span><span class="visually-hidden">not known</span>@endif</td>
                            </tr>
                            @php $anchored[$a['anchor']] = true; @endphp
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
@endsection

@push('scripts')
<script>
(function () {
    const page = document.querySelector('.series-authors');
    if (!page) return;
@include('partials._remember_view_js')
    if (rememberView(page, 'novarr.seriesAuthorsView')) return;

    // The find box: the authors it names with all their series, else the series it names under their
    // authors: rows of the table, or cards of the grid (one per author).
    const input = document.getElementById('seriesAuthorsFind');
    if (!input) return;
    const grid = page.dataset.view === 'grid';
    const list = document.getElementById('seriesAuthorsList');
    const letters = document.getElementById('seriesAuthorsLetters');
    const found = document.getElementById('seriesAuthorsFound');
    const none = document.getElementById('seriesAuthorsNone');
    // As the data attributes are folded (SeriesIndex::fold()): lower case, no accents. The letters NFD
    // leaves whole and a phone keyboard's curly quotes are written out.
    const whole = { 'ł': 'l', 'ø': 'o', 'đ': 'd', 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', '‘': "'", '’': "'", '“': '"', '”': '"' };
    const fold = (text) => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[łøđßæœ‘’“”]/g, (c) => whole[c]).replace(/\s+/g, ' ').trim();
    // The names as written too: a name in another script is folded to Latin letters, or to nothing.
    const names = (folded, item, selector) => [folded, ...Array.from(item.querySelectorAll(selector),
        (el) => fold(el.dataset.names ?? el.textContent))].join('\n');
    const items = Array.from(list.querySelectorAll('[data-author][data-series]'), (item) => ({
        item,
        author: names(item.dataset.author, item, '[data-author-name]'),
        series: names(item.dataset.series, item, '[data-series-name], [data-names]'),
        // A co-written series has a row under each of its authors, and is one series.
        link: item.querySelector('[data-series-name]').href,
    }));
    const count = (n, one, many) => n + ' ' + (n === 1 ? one : many);
    const apply = () => {
        const query = fold(input.value);
        const authors = new Set();
        const series = new Set();
        items.forEach(({ item, author, series: titles, link }) => {
            item.hidden = !author.includes(query) && !titles.includes(query);
            if (item.hidden) return;
            authors.add(author);
            series.add(link);
        });
        letters.hidden = query !== '';
        none.hidden = authors.size > 0;
        list.hidden = authors.size === 0;
        const people = count(authors.size, 'author', 'authors');
        found.textContent = query === '' ? '' : (grid ? people : count(series.size, 'series', 'series') + ' by ' + people);
    };
    document.getElementById('seriesAuthorsFindBox').hidden = false;
    input.addEventListener('input', apply);
    // Back to the page with the box still filled by the browser.
    if (input.value !== '') apply();
})();
</script>
@endpush
