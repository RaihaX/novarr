{{-- The shelf as a table (?view=table): $audiobooks (novel.file loaded; an AudiobookSeriesCard is a series' row), $progress (the reader's rows by
     audiobook id), $parts (AudiobookLibrary::novelParts()), $sort (the column it sorts gets aria-sort),
     $isOwner (a last column: Match to a book / Change book). It scrolls sideways in its own box. --}}
@php
    // The column each sort orders by (Recently listened and Series have none of their own).
    $sortedColumn = ['title' => ['title', 'ascending'], 'author' => ['author', 'ascending'], 'length' => ['length', 'descending'], 'progress' => ['progress', 'descending'], 'added' => ['added', 'descending']][$sort] ?? null;
    $ariaSort = fn(string $column) => $sortedColumn !== null && $sortedColumn[0] === $column ? 'aria-sort="' . $sortedColumn[1] . '"' : '';
@endphp
<div class="table-responsive ab-table-wrap" id="audiobooksTable" tabindex="0" role="region" aria-label="Audiobooks">
    <table class="table align-middle ab-table">
        <thead>
            <tr>
                <th scope="col"><span class="visually-hidden">Cover</span></th>
                <th scope="col" {!! $ariaSort('title') !!}>Title</th>
                <th scope="col" {!! $ariaSort('author') !!}>Author</th>
                <th scope="col">Narrator</th>
                <th scope="col" {!! $ariaSort('length') !!}>Length</th>
                <th scope="col" {!! $ariaSort('progress') !!}>Progress</th>
                <th scope="col">Book</th>
                <th scope="col" {!! $ariaSort('added') !!}>Added</th>
                @if($isOwner)
                    <th scope="col"><span class="visually-hidden">Matching</span></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach($audiobooks as $a)
                @if($a instanceof \App\Audiobooks\AudiobookSeriesCard)
                    {{-- A series: one row (its first audiobook's cover, the series, how many, total length,
                         how many finished), opening the series page. --}}
                    <tr class="ab-series-row" data-series="{{ $a->name }}">
                        <td class="ab-table-cover">
                            @if($thumb = $a->cover->coverUrl('sm'))
                                <span class="lib-series-thumb"><img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" class="cover-thumb"></span>
                            @else
                                <span class="ab-table-nocover" aria-hidden="true"><x-icon name="library" :size="14" /></span>
                            @endif
                        </td>
                        <td class="ab-table-title">
                            <a href="{{ $a->url() }}">{{ $a->name }}</a>
                            <span class="ab-table-muted">Series · {{ $a->count() }} audiobooks</span>
                        </td>
                        <td>{{ $a->cover->displayAuthor() ?? 'Unknown author' }}</td>
                        <td></td>
                        <td class="mono-num">{{ \App\Audiobooks\AudiobookLibrary::humanDuration($a->durationMs) }}</td>
                        <td>
                            @if($a->isFinished())
                                Finished
                            @else
                                <span class="ab-table-muted">{{ $a->finished }} of {{ $a->count() }} finished</span>
                            @endif
                        </td>
                        <td><a href="{{ $a->url() }}" class="ab-table-muted">Series page</a></td>
                        <td></td>
                        @if($isOwner)
                            <td></td>
                        @endif
                    </tr>
                    @continue
                @endif
                @php
                    $p = $progress[(int) $a->id] ?? null;
                    $rowTitle = $a->displayTitle();
                    $rowSeries = \App\Books\BookSeries::label(...array_values($a->effectiveSeries()));
                    $rowBook = $a->novel_id !== null ? $a->novel : null;
                    $rowParts = $rowBook !== null ? count($parts[(int) $a->novel_id] ?? []) : 0;
                    $rowFinished = $p && $p->finished_at !== null;
                    $rowStarted = $p && (int) $p->position_ms > 0;
                    $rowPercent = $rowStarted && $a->duration_ms > 0 ? (int) min(100, round($p->position_ms / $a->duration_ms * 100)) : 0;
                @endphp
                <tr data-id="{{ $a->id }}">
                    <td class="ab-table-cover">
                        @if($thumb = $a->coverUrl('sm'))
                            <img src="{{ $thumb }}" alt="" loading="lazy" decoding="async" class="cover-thumb">
                        @else
                            <span class="ab-table-nocover" aria-hidden="true"><x-icon name="headphones" :size="14" /></span>
                        @endif
                    </td>
                    <td class="ab-table-title">
                        <a href="{{ route('audiobooks.show', $a->id) }}">{{ $rowTitle }}</a>
                        @include('audiobooks._language', ['language' => $a->language, 'novelId' => $a->novel_id])
                        @if($rowSeries)
                            <span class="ab-table-muted">{{ $rowSeries }}</span>
                        @endif
                    </td>
                    <td>{{ $a->displayAuthor() ?? 'Unknown author' }}</td>
                    <td>{{ $a->narrator ?: '' }}</td>
                    <td class="mono-num">{{ \App\Audiobooks\AudiobookLibrary::humanDuration((int) $a->duration_ms) }}</td>
                    <td>
                        @if($rowFinished)
                            Finished
                        @elseif($rowStarted)
                            {{ $rowPercent }}% · {{ \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, (int) $a->duration_ms - (int) $p->position_ms)) }} left
                        @else
                            <span class="ab-table-muted">Not started</span>
                        @endif
                    </td>
                    <td>
                        @if($rowBook !== null)
                            <a href="{{ route('novels.show', $rowBook->id) }}">{{ $rowBook->name }}</a>
                            @if($rowParts > 1)
                                <span class="ab-table-muted">one of {{ $rowParts }}</span>
                            @endif
                        @else
                            <span class="ab-table-muted">No book</span>
                            @if($isOwner && $a->ebookAskedFor())
                                <span class="ab-table-muted" data-ebook-asked>ebook asked for</span>
                            @endif
                        @endif
                    </td>
                    <td class="mono-num">{{ $a->added_at?->format('j M Y') }}</td>
                    @if($isOwner)
                        <td>
                            <a href="{{ route('audiobooks.manage', ['for' => $a->id, 'return' => 'shelf']) }}#matchPanel" class="btn btn-ghost btn-sm" data-ab-match>{{ $rowBook !== null ? 'Change book' : 'Match to a book' }}<span class="visually-hidden">: {{ $rowTitle }}</span></a>
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
