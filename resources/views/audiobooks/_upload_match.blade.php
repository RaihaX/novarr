{{-- One book the owner can choose on the review of an uploaded audiobook
     (audiobooks/upload_review): its cover, what tells it apart from its
     neighbours (author, place in its series, an audiobook it already has)
     and the choice. The chosen book says so instead of offering itself again.

     $book    Novel (with `file` loaded, for the cover)
     $note    optional line above the title: why this row is here
     $link    where "Use this" goes
     $isChosen, $hasAudiobook --}}
@php
    $series = \App\Books\BookSeries::label($book->series, $book->series_index);
@endphp
<li class="abu-match {{ $isChosen ? 'is-chosen' : '' }}" data-match-row @if($isChosen) data-match-chosen @endif>
    <x-cover :novel="$book" size="sm" decorative class="abu-match-cover" />
    <div class="book-match-body">
        @if(!empty($note))<span class="abu-match-note">{{ $note }}</span>@endif
        <a href="{{ route('novels.show', $book->id) }}" class="book-match-title abu-match-title">{{ $book->name }}</a>
        <span class="book-match-meta">{{ $book->author ?: 'Unknown author' }}{{ $series ? ' · ' . $series : '' }}</span>
        @if($hasAudiobook)
            <span class="book-match-meta abu-match-has"><x-icon name="headphones" :size="12" /> Has an audiobook already</span>
        @endif
    </div>
    @if($isChosen)
        <span class="abu-match-chosen"><x-icon name="check" :size="14" /> Chosen</span>
    @else
        <a href="{{ $link }}" class="btn btn-sm btn-secondary" aria-label="Use {{ $book->name }}">Use this</a>
    @endif
</li>
