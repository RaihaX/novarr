{{-- A series Hardcover lists for an author that the library lacks
     (App\Books\AuthorPage, `more` / `minor`): its cover, how much of it the
     library has, its description, and its books, each in the library or with
     what the series page offers for a missing one. $card, $authorName,
     $canAdd (the owner, while requests are on), $canAddAll (and the author
     is not one picked by name alone: App\Books\AuthorPage::addAllRefusal()). --}}
@php
    $count = count($card['entries']);
    $toAdd = $card['to_add'];   // the missing ones not on the wanted list yet
    // What it costs, in the server's words (the apps show the same: add_all_note).
    $confirm = 'Add ' . number_format($toAdd) . ' ' . ($toAdd === 1 ? 'book' : 'books') . " of “{$card['name']}” to the wanted list? "
        . \App\Services\Requests\OwnerAdd::addAllNote();
@endphp
<article class="series-card" data-series-card data-hardcover="{{ $card['hardcover_id'] }}">
    <div class="series-card-cover">
        @if($card['cover_url'])
            <img src="{{ $card['cover_url'] }}" alt="" loading="lazy" decoding="async" class="series-entry-img">
        @else
            <span class="series-entry-nocover" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></span>
        @endif
    </div>
    <div class="series-card-body">
        <h3 class="series-card-title">{{ $card['name'] }}</h3>
        <p class="series-card-line">
            <span>@if($card['held'] > 0)<span class="mono-num">{{ number_format($card['held']) }}</span> of <span class="mono-num">{{ number_format($count) }}</span> in the library @else<span class="mono-num">{{ number_format($count) }}</span> {{ $count === 1 ? 'book' : 'books' }} · none in the library @endif</span>
            @if($card['in_sets'] > 0)
                <span data-in-sets><span class="mono-num">{{ number_format($card['in_sets']) }}</span> in a set of the library</span>
            @endif
            @if($canAdd && $card['missing'] - $card['in_sets'] > $toAdd)
                <span data-asked><span class="mono-num">{{ number_format($card['missing'] - $card['in_sets'] - $toAdd) }}</span> asked for</span>
            @endif
            @if($card['years'])
                <span class="mono-num">{{ $card['years'][0] === $card['years'][1] ? $card['years'][0] : $card['years'][0] . '–' . $card['years'][1] }}</span>
            @endif
            @if($card['completed'] === true)
                <span>Complete</span>
            @endif
            @if($card['url'])
                <a href="{{ $card['url'] }}" rel="noopener noreferrer" target="_blank">Hardcover<span class="visually-hidden">: {{ $card['name'] }} (opens in a new tab)</span></a>
            @endif
        </p>
        @if($card['description'])
            <p class="series-card-description">{{ $card['description'] }}</p>
        @endif
    </div>
    <details class="series-card-books">
        <summary>Books<span class="visually-hidden"> of {{ $card['name'] }}</span></summary>
        <ol class="series-card-list" role="list">
            @foreach($card['entries'] as $entry)
                @php $number = \App\Books\BookSeries::formatIndex($entry['position']); @endphp
                <li class="series-card-book {{ $entry['in_library'] ? 'is-owned' : 'is-missing' }}" data-entry>
                    <span class="series-card-number mono-num" @if($number === null) aria-hidden="true" @endif>{{ $number ?? '' }}</span>
                    <span class="series-card-name">
                        @if($entry['novel_id'])
                            <a href="{{ route('novels.show', $entry['novel_id']) }}">{{ $entry['title'] }}</a>
                        @else
                            {{ $entry['title'] }}
                        @endif
                        @if($entry['year'])<span class="series-card-year mono-num">{{ $entry['year'] }}</span>@endif
                        @if($entry['in_set'])
                            <span class="series-card-set" data-in-set>In the library's <a href="{{ route('novels.show', $entry['in_set']['novel_id']) }}">{{ $entry['in_set']['title'] }}</a></span>
                        @endif
                    </span>
                    @if($entry['in_library'])
                        <span class="series-card-state">In the library</span>
                    @else
                        @include('series._missing_actions', [
                            'title' => $entry['title'],
                            'author' => $entry['authors'][0] ?? $authorName,
                            'coverUrl' => $entry['cover_url'],
                            'requestQuery' => $entry['request_query'],
                            'wanted' => $entry['wanted'],
                        ])
                    @endif
                </li>
            @endforeach
        </ol>
    </details>
    @if($canAdd && !$canAddAll && $toAdd > 0)
        <p class="series-card-all series-card-all-off" data-want-all-off>Say above that this is the right author to add all {{ number_format($toAdd) }}.</p>
    @endif
    @if($canAddAll && $toAdd > 0)
        <form method="POST" action="{{ route('series.want_all') }}" class="series-card-all" data-want-all
              data-confirm="{{ $confirm }}" data-confirm-title="Add the missing books?" data-confirm-text="Add all" data-confirm-danger="0">
            @csrf
            <input type="hidden" name="author" value="{{ $authorName }}">
            <input type="hidden" name="hardcover_id" value="{{ $card['hardcover_id'] }}">
            <button type="submit" class="btn btn-secondary btn-sm">{{ $toAdd === $card['missing'] - $card['in_sets'] ? 'Add all ' . number_format($toAdd) . ' missing' : 'Add the other ' . number_format($toAdd) }}<span class="visually-hidden">: {{ $card['name'] }}</span></button>
        </form>
    @endif
</article>
