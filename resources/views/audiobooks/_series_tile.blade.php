{{-- A BOOK series on the shelf (App\Audiobooks\AudiobookSeriesCard): its first audiobook's cover on a
     stack, the series, how many audiobooks, their total length and how many the reader finished;
     it opens the series page. --}}
@php
    $cardLength = \App\Audiobooks\AudiobookLibrary::humanDuration($card->durationMs);
    $cardState = $card->isFinished() ? 'Finished' : ($card->finished > 0 ? $card->finished . ' of ' . $card->count() . ' finished' : null);
@endphp
<li class="ab-item ab-item-series" data-series="{{ $card->name }}">
    <a href="{{ $card->url() }}" class="home-tile" aria-label="{{ $card->name }}, series of {{ $card->count() }} audiobooks, {{ $cardLength }}{{ $cardState ? ', ' . Str::lower($cardState) : '' }}">
        <div class="ab-series-stack"><div class="home-cover has-chip">
            @if($cover = $card->cover->coverUrl('sm'))
                <img src="{{ $cover }}" alt="" loading="lazy" decoding="async">
            @else
                <span class="home-cover-title">{{ $card->name }}</span>
            @endif
            <span class="ab-chip"><x-icon name="headphones" :size="11" />{{ $card->count() }} audiobooks</span>
            @if($card->finished > 0)
                <span class="home-cover-edge"><i style="width: {{ (int) round($card->finished / max(1, $card->count()) * 100) }}%"></i></span>
            @endif
        </div></div>
        <span class="home-tile-title" title="{{ $card->name }}">{{ $card->name }}</span>
        <span class="home-tile-meta ab-tile-series">{{ $card->count() }} audiobooks · {{ $cardLength }}</span>
        @if($cardState)
            <span class="home-tile-meta">{{ $cardState }}</span>
        @endif
    </a>
</li>
