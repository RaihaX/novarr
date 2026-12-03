{{-- One audiobook on a shelf: $a (App\Audiobook, novel.file loaded), $p (the reader's progress row or null),
     $isOwner (the owner sees an audiobook without a book flagged, with "Match to a book" beside the tile's link). --}}
@php
    $abTitle = $a->displayTitle();
    $abPercent = $p && $a->duration_ms > 0 ? (int) min(100, round($p->position_ms / $a->duration_ms * 100)) : 0;
    $abFinished = $p && $p->finished_at !== null;
    $abLength = \App\Audiobooks\AudiobookLibrary::humanDuration((int) $a->duration_ms);
    // Its BOOK series: its book's, else its own (Audiobook::effectiveSeries()).
    $abSeries = \App\Books\BookSeries::label(...array_values($a->effectiveSeries()));
    $abAuthor = $a->displayAuthor();
    $abNoBook = ($isOwner ?? false) && $a->novel_id === null;
@endphp
<li class="ab-item">
    <a href="{{ route('audiobooks.show', $a->id) }}" class="home-tile" aria-label="{{ $abTitle }}, audiobook, {{ $abLength }}{{ $abFinished ? ', finished' : ($abPercent > 0 ? ', ' . $abPercent . '% listened' : '') }}">
        <div class="home-cover has-chip">
            @if($cover = $a->coverUrl('sm'))
                <img src="{{ $cover }}" alt="" loading="lazy" decoding="async">
            @else
                <span class="home-cover-title">{{ $abTitle }}</span>
            @endif
            <span class="ab-chip"><x-icon name="headphones" :size="11" />Audio</span>
            @if($abNoBook)
                {{-- The owner's flag: waiting to be matched, or left standalone on purpose. --}}
                <span class="ab-badge" data-ab-badge>{{ $a->status === \App\Audiobook::STATUS_UNMATCHED ? 'Unmatched' : 'No book' }}</span>
            @endif
            @if($abPercent > 0 || $abFinished)
                <span class="home-cover-edge"><i style="width: {{ $abFinished ? 100 : $abPercent }}%"></i></span>
            @endif
        </div>
        <span class="home-tile-title" title="{{ $abTitle }}">{{ $abTitle }}</span>
        @include('audiobooks._language', ['language' => $a->language, 'novelId' => $a->novel_id])
        @if($abSeries)
            <span class="home-tile-meta ab-tile-series">{{ $abSeries }}</span>
        @endif
        <span class="home-tile-meta">
            @if($abFinished)
                Finished
            @elseif($p && $p->position_ms > 0)
                {{ \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, (int) $a->duration_ms - (int) $p->position_ms)) }} left
            @else
                {{ $abAuthor !== null ? $abAuthor . ' · ' . $abLength : $abLength }}
            @endif
        </span>
    </a>
    @if($abNoBook)
        <a href="{{ route('audiobooks.manage', ['for' => $a->id, 'return' => 'shelf']) }}#matchPanel" class="ab-tile-match" data-ab-match>Match to a book<span class="visually-hidden">: {{ $abTitle }}</span></a>
        @if($a->ebookAskedFor())
            <span class="home-tile-meta" data-ebook-asked>ebook asked for</span>
        @endif
    @endif
</li>
