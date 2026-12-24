@extends('layouts.app')

@section('title', 'Series by author')

@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => $filtered
        ? [
            ['Books', route('novels.index', ['medium' => 'book'])],
            ['Series by author', route('series.authors')],
            [count($authors) === 1 ? $authors[0]['name'] : $author],
        ]
        : [
            ['Books', route('novels.index', ['medium' => 'book'])],
            ['Series by author'],
        ]])
@endsection

{{-- Every BOOK series under its authors (SeriesController::authors(),
     App\Books\SeriesIndex): a heading per author, a row per series with how
     much of it the library has, by the series page's own figures. A
     co-written series is under each of its authors. $filtered: only the
     headings ?author= leads to; $notFound: it leads to none, so all of them
     are shown. The find box and the letter bar are the whole list's. --}}
@section('content')
@php
    // The letter bar: each initial that has authors, to its first heading. A to Z, then #.
    $letters = [];
    foreach ($authors as $a) {
        $letters[$a['initial']] ??= $a['anchor'];
    }
    uksort($letters, fn($a, $b) => [$a === '#', $a] <=> [$b === '#', $b]);
@endphp
<div class="series-authors">
    <header class="page-head">
        <div class="page-head-titles">
            <span class="page-head-kicker">Books</span>
            <h1 class="page-title mb-0" id="seriesAuthorsTitle">Series by author</h1>
            {{-- The whole library's totals: left out beside one author's series, where they would read as theirs. --}}
            @unless($filtered)
            <p class="page-head-sub mb-0"><span id="seriesAuthorsTotals"><span class="mono-num">{{ number_format($totalSeries) }}</span> series · <span class="mono-num">{{ number_format($totalAuthors) }}</span> {{ $totalAuthors === 1 ? 'author' : 'authors' }}</span></p>
            @endunless
        </div>
        <div class="page-head-actions">
            @if($filtered)
                <a href="{{ route('series.authors') }}" class="btn btn-secondary" id="seriesAuthorsAll">All authors</a>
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
        @unless($filtered)
            {{-- Needs the page script, which shows it. --}}
            <div class="series-authors-find" id="seriesAuthorsFindBox" hidden>
                <input type="search" id="seriesAuthorsFind" class="form-control" placeholder="Find an author or a series…" aria-label="Find an author or a series" autocomplete="off">
                <p id="seriesAuthorsFound" class="visually-hidden" aria-live="polite"></p>
            </div>
            <nav class="series-authors-letters" id="seriesAuthorsLetters" aria-label="Jump to a letter">
                @foreach($letters as $letter => $anchor)
                    <a href="#{{ $anchor }}">{{ $letter }}</a>
                @endforeach
            </nav>
            <p class="series-authors-note" id="seriesAuthorsNone" hidden>Nothing matches.</p>
        @endunless

        <div class="series-authors-list" id="seriesAuthorsList">
            @foreach($authors as $a)
                <section class="series-author-group" id="{{ $a['anchor'] }}" data-author="{{ \App\Books\SeriesIndex::fold($a['name']) }}" aria-labelledby="{{ $a['anchor'] }}-name">
                    <h2 class="series-author-name" id="{{ $a['anchor'] }}-name">
                        @if($a['key'] !== '')
                            <a href="{{ route('series.authors', ['author' => $a['name']]) }}">{{ $a['name'] }}</a>
                        @else
                            {{ $a['name'] }}
                        @endif
                        <span class="series-author-count"><span class="mono-num">{{ number_format(count($a['series'])) }}</span> series</span>
                    </h2>
                    <ul class="series-author-list" role="list">
                        @foreach($a['series'] as $s)
                            <li class="series-author-row @if($s['known'] && $s['held'] === $s['listed']) is-complete @endif" data-series="{{ \App\Books\SeriesIndex::fold($s['name']) }}">
                                <a class="series-author-series" href="{{ route('series.show', ['name' => $s['name']]) }}">{{ $s['name'] }}</a>
                                <span class="series-author-line">
                                    @if($s['known'])
                                        <span class="mono-num">{{ number_format($s['held']) }}</span> of <span class="mono-num">{{ number_format($s['listed']) }}</span><span class="visually-hidden"> in your library</span>
                                    @else
                                        <span class="mono-num">{{ number_format($s['held']) }}</span> {{ $s['held'] === 1 ? 'book' : 'books' }}
                                    @endif
                                    @if($s['theirs'] < $s['works'])
                                        <span class="series-author-theirs">· <span class="mono-num">{{ number_format($s['theirs']) }}</span> by this author</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
// The find box: the authors it names with all their series, else the series it names under their authors.
(function () {
    const input = document.getElementById('seriesAuthorsFind');
    if (!input) return;
    const letters = document.getElementById('seriesAuthorsLetters');
    const found = document.getElementById('seriesAuthorsFound');
    const none = document.getElementById('seriesAuthorsNone');
    // As the data attributes are folded (SeriesIndex::fold()): lower case, no accents. The letters NFD
    // leaves whole and a phone keyboard's curly quotes are written out.
    const whole = { 'ł': 'l', 'ø': 'o', 'đ': 'd', 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', '‘': "'", '’': "'", '“': '"', '”': '"' };
    const fold = (text) => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[łøđßæœ‘’“”]/g, (c) => whole[c]).replace(/\s+/g, ' ').trim();
    // The name as shown too: a name in another script is folded to Latin letters, or to nothing.
    const names = (folded, link) => folded + '\n' + fold(link ? link.textContent : '');
    const groups = Array.from(document.querySelectorAll('.series-author-group'), (section) => ({
        section,
        author: names(section.dataset.author, section.querySelector('.series-author-name a')),
        rows: Array.from(section.querySelectorAll('.series-author-row'), (row) => ({
            row,
            series: names(row.dataset.series, row.querySelector('.series-author-series')),
        })),
    }));
    const apply = () => {
        const query = fold(input.value);
        let shown = 0;
        groups.forEach(({ section, author, rows }) => {
            const theirs = author.includes(query);
            let any = false;
            rows.forEach(({ row, series }) => {
                row.hidden = !theirs && !series.includes(query);
                any = any || !row.hidden;
            });
            section.hidden = !any;
            shown += any ? 1 : 0;
        });
        letters.hidden = query !== '';
        none.hidden = shown > 0;
        found.textContent = query === '' ? '' : shown + (shown === 1 ? ' author shown' : ' authors shown');
    };
    document.getElementById('seriesAuthorsFindBox').hidden = false;
    input.addEventListener('input', apply);
    // Back to the page with the box still filled by the browser.
    if (input.value !== '') apply();
})();
</script>
@endpush
