@extends('layouts.app')

@section('title', request('q') ? 'Search: ' . request('q') : 'Search')

@section('content')
<h1 class="page-title mb-4">Search</h1>

<form method="GET" action="{{ route('search.index') }}" class="search-form">
    <div class="input-group">
        <input type="search" name="q" class="form-control" value="{{ $q }}" placeholder="Search series, chapter titles and text…" aria-label="Search the library" autofocus>
        @if($novelFilter)
            <input type="hidden" name="novel" value="{{ $novelFilter->id }}">
        @endif
        <button type="submit" class="btn btn-primary">Search</button>
    </div>
    <div class="form-text mt-2">Matches series titles and authors, then the text of downloaded chapters.</div>
</form>

@if($novelFilter)
    <div class="mb-4">
        <span class="filter-chip">
            Within: {{ $novelFilter->name }}
            <a href="{{ route('search.index', ['q' => $q]) }}" class="filter-chip-clear" title="Search all series" aria-label="Remove series filter">&times;</a>
        </span>
    </div>
@endif

@php $novels = $novels ?? collect(); @endphp
@if($q === '')
    <div class="empty-state">
        <x-brand-mark variant="mono" :size="40" class="empty-state-mark" />
        <div class="empty-state-title">Search your library</div>
        <p class="empty-state-body">Enter a term above to find series by title or author, and matches across the text of every downloaded chapter.</p>
    </div>
@elseif($results->isEmpty() && $novels->isEmpty())
    <div class="empty-state">
        <x-brand-mark variant="mono" :size="40" class="empty-state-mark" />
        <div class="empty-state-title">No matches</div>
        <p class="empty-state-body">Nothing matched &ldquo;{{ $q }}&rdquo;{{ $novelFilter ? ' in ' . $novelFilter->name : '' }}. Try a shorter phrase, or check the chapter is downloaded.</p>
    </div>
@else
    {{-- Novels: title / author matches, the same set the navbar suggests --}}
    @if($novels->isNotEmpty())
        <section class="search-section" aria-labelledby="searchNovelsTitle">
            <h2 class="search-section-title" id="searchNovelsTitle">Series <span class="count-chip">{{ number_format(max($novelsTotal ?? 0, $novels->count())) }}</span></h2>
            @php $moreSeries = ($novelsTotal ?? 0) > $novels->count(); @endphp
            <div class="card stack-card {{ $moreSeries ? 'mb-2' : 'mb-4' }}">
                @foreach($novels as $novel)
                    <a href="{{ route('novels.show', $novel->id) }}" class="stack-row search-novel-row">
                        <span class="search-novel-main">
                            <span class="result-title">{{ $novel->name }}</span>
                            <span class="search-novel-meta">{{ $novel->author ?: 'Unknown author' }}</span>
                        </span>
                        <span class="search-novel-side">
                            <span class="result-num">{{ number_format($novel->downloaded_chapters_count ?? 0) }} {{ $novel->isComic() ? \App\Http\Helpers\LibraryMedium::unit($novel->medium, (int) ($novel->downloaded_chapters_count ?? 0)) : 'ch' }}</span>
                            <x-status :state="\App\Enums\NovelState::forNovel($novel)" publication />
                        </span>
                    </a>
                @endforeach
            </div>
            {{-- The first few series; the rest on request (?series=all, capped). --}}
            @if($moreSeries)
                @if($allSeries ?? false)
                    <p class="mono-muted mb-4">Showing the first {{ number_format($novels->count()) }} of {{ number_format($novelsTotal) }} series. Try a longer search to narrow them down.</p>
                @else
                    <p class="mb-4"><a href="{{ route('search.index', ['q' => $q, 'series' => 'all']) }}" id="searchShowAllSeries">Show all {{ number_format($novelsTotal) }}</a></p>
                @endif
            @endif
        </section>
    @endif

    <section class="search-section" aria-labelledby="searchChaptersTitle">
        {{-- Simple pagination: no total is counted (a COUNT over FULLTEXT hits took seconds), so a count shows only when every hit fits on this one page. --}}
        @php $exactCount = $paginator && $paginator->onFirstPage() && !$paginator->hasMorePages(); @endphp
        <h2 class="search-section-title" id="searchChaptersTitle">In chapters @if($exactCount)<span class="count-chip">{{ number_format($results->count()) }}</span>@endif</h2>

        @if($results->isEmpty())
            <p class="mono-muted mb-3">No chapter text matched &ldquo;{{ $q }}&rdquo;.</p>
        @else
            <p class="mono-muted mb-3">@if($exactCount){{ number_format($results->count()) }} matching {{ Str::plural('chapter', $results->count()) }}@else Matches {{ number_format($paginator->firstItem()) }}–{{ number_format($paginator->firstItem() + $results->count() - 1) }}@endif{{ $novelFilter ? '' : ' across ' . $grouped->count() . ' series on this page' }}{{ $paginator->hasMorePages() ? ' · more on the next page' : '' }}</p>

            @foreach($grouped as $novelName => $rows)
                <div class="card stack-card mb-3">
                    <div class="stack-head">
                        <a href="{{ route('novels.show', $rows->first()['novel']->id) }}" class="stack-head-title">{{ $novelName }}</a>
                        <span class="stack-head-count">{{ $rows->count() }} match{{ $rows->count() === 1 ? '' : 'es' }}</span>
                    </div>
                    @foreach($rows as $row)
                        <a href="{{ route('chapters.show', ['id' => $row['chapter']->id, 'lookup' => 1]) }}" class="stack-row">
                            <div class="d-flex justify-content-between align-items-baseline gap-3">
                                <span class="result-title">{{ Str::limit($row['chapter']->label ?: 'Chapter ' . $row['chapter']->chapter, 80) }}</span>
                                <span class="result-num">CH {{ $row['chapter']->chapter }}</span>
                            </div>
                            @if($row['snippet'])
                                <div class="result-snippet">{{ $row['snippet'] }}</div>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endforeach

            @if($paginator && $paginator->hasPages())
                <div class="mt-4">
                    {{ $paginator->links() }}
                </div>
            @endif
        @endif
    </section>
@endif
@endsection
