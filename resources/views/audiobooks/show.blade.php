@extends('layouts.app')

@section('title', $detail['title'] . ' · Audiobook')

{{-- The web player (resources/js/audiobook-player.js): $detail is the API's
     audiobook detail (AudiobookPresenter::detail()), parts signed for this reader. --}}
@section('content')
@php
    // Rounded to the nearest minute: the slider below shows the seconds.
    $abDuration = \App\Audiobooks\AudiobookLibrary::humanLength((int) $detail['duration_ms']);
    // Tracks that are whole files are "parts", not chapters; with one track
    // there is nothing to skip to (audiobook-player-logic.js chapterSkipEnabled()).
    $abTrack = \App\Audiobooks\AudiobookLibrary::tracksAreParts($audiobook) ? 'part' : 'chapter';
    $abSkipOff = count($detail['chapters']) < 2;
    $fmt = function (int $ms) {
        $s = intdiv(max(0, $ms), 1000);
        return $s >= 3600 ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60) : sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    };
@endphp
<div class="ab-page" id="audiobookPlayer" data-audiobook="{{ $detail['id'] }}" data-ab-track="{{ $abTrack }}">
    <a href="{{ $detail['novel_id'] ? route('novels.show', $detail['novel_id']) : route('audiobooks.index') }}" class="back-link">
        <x-icon name="chevron-left" :size="14" :stroke="1.5" /> {{ $detail['novel_id'] ? 'The book' : 'Audiobooks' }}
    </a>

    {{-- In this order (a reader comes to listen): the header, the player, the
         chapters / parts and bookmarks, the reader's marks, and last, folded
         away, the owner's controls. On a phone the cover sits beside the title
         so Play is on the first screen. --}}
    <div class="ab-player">
        <div class="ab-cover">
            @if($detail['cover_url'])
                <img src="{{ $detail['cover_url'] }}" alt="Cover of {{ $detail['title'] }}">
            @else
                <span class="ab-cover-title">{{ $detail['title'] }}</span>
            @endif
        </div>

        <div class="ab-head">
            <span class="page-head-kicker">Audiobook</span>
            <h1 class="page-title mb-1">{{ $detail['title'] }}</h1>
            <p class="ab-meta">
                {{ $detail['author'] ?? 'Unknown author' }}
                @if($detail['narrator']) · read by {{ $detail['narrator'] }}@endif
                · {{ $abDuration }}
                @if($detail['year']) · {{ $detail['year'] }}@endif
                @include('audiobooks._language', ['language' => $audiobook->language, 'novelId' => $audiobook->novel_id])
                @if($seriesLabel ?? null) · <a href="{{ route('series.show', ['name' => $seriesName]) }}" class="ab-series-link"><span data-ab-series>{{ $seriesLabel }}</span></a>@endif
                {{-- Its Audible page, or a search there (App\Services\CatalogueLinks). --}}
                @foreach($detail['catalogue_links'] as $link) · <a href="{{ $link['url'] }}" class="ab-series-link" target="_blank" rel="noopener noreferrer">{{ $link['label'] }} ↗<span class="visually-hidden"> (opens in a new tab)</span></a>@endforeach
            </p>
            {{-- The book it belongs to (the owner's Change book is under Manage). --}}
            @if(($book ?? null) !== null)
                <p class="ab-meta ab-book-line" id="audiobookBookLine">
                    @if(($bookParts ?? 0) > 1)
                        One of {{ $bookParts }} audiobooks of <a href="{{ route('novels.show', $book->id) }}">“{{ $book->name }}”</a>
                    @else
                        Audiobook of <a href="{{ route('novels.show', $book->id) }}">“{{ $book->name }}”</a>
                    @endif
                </p>
            @endif
        </div>

        <div class="ab-console" id="audiobookConsole">
            <audio data-ab-audio preload="metadata"></audio>

            <p class="ab-now" data-ab-chapter-title aria-live="off"></p>
            {{-- The whole-book position; its caption is its accessible name. --}}
            <label for="abBookSlider" class="ab-slider-caption" data-ab-slider-caption>Book</label>
            <input type="range" class="ab-scrubber" id="abBookSlider" data-ab-scrubber min="0" max="{{ max(1, (int) $detail['duration_ms']) }}" step="1000" value="0">
            <div class="ab-times mono-num">
                <span data-ab-elapsed>0:00</span>
                <span data-ab-remaining>-{{ $fmt((int) $detail['duration_ms']) }}</span>
            </div>

            <div class="ab-controls" role="group" aria-label="Player">
                <button type="button" class="btn btn-secondary btn-sm" data-ab-prev-chapter aria-label="Previous {{ $abTrack }}" title="Previous {{ $abTrack }}" @if($abSkipOff) disabled aria-disabled="true" @endif><x-icon name="chevron-left" :size="14" /><x-icon name="chevron-left" :size="14" /></button>
                <button type="button" class="btn btn-secondary btn-sm" data-ab-skip="-30" aria-label="Back 30 seconds" title="Back 30 seconds">−30</button>
                <button type="button" class="btn btn-secondary btn-sm" data-ab-skip="-15" aria-label="Back 15 seconds" title="Back 15 seconds (←)">−15</button>
                <button type="button" class="btn btn-primary ab-play" data-ab-play aria-pressed="false" aria-label="Play" title="Play / pause (space)">
                    <x-icon name="play" :size="16" class="ab-icon-play" /><x-icon name="pause" :size="16" class="ab-icon-pause" />
                </button>
                <button type="button" class="btn btn-secondary btn-sm" data-ab-skip="15" aria-label="Forward 15 seconds" title="Forward 15 seconds (→)">+15</button>
                <button type="button" class="btn btn-secondary btn-sm" data-ab-skip="30" aria-label="Forward 30 seconds" title="Forward 30 seconds">+30</button>
                <button type="button" class="btn btn-secondary btn-sm" data-ab-next-chapter aria-label="Next {{ $abTrack }}" title="Next {{ $abTrack }}" @if($abSkipOff) disabled aria-disabled="true" @endif><x-icon name="chevron-right" :size="14" /><x-icon name="chevron-right" :size="14" /></button>
            </div>

            <div class="ab-options">
                <span>
                    <label for="abSpeed">Speed</label>
                    <select id="abSpeed" class="form-select form-select-sm" data-ab-speed><option value="1">1×</option></select>
                </span>
                <span>
                    <label for="abSleep">Sleep timer</label>
                    <select id="abSleep" class="form-select form-select-sm" data-ab-sleep>
                        <option value="">Off</option>
                        <option value="15">15 min</option>
                        <option value="30">30 min</option>
                        <option value="45">45 min</option>
                        <option value="60">60 min</option>
                        <option value="chapter">End of {{ $abTrack }}</option>
                    </select>
                </span>
                <span class="ab-sleep-status" data-ab-sleep-status></span>
            </div>
            <p class="visually-hidden" data-ab-status role="status" aria-live="polite"></p>
        </div>

        @if($detail['description'])
            <p class="ab-meta ab-description">{{ \Illuminate\Support\Str::limit($detail['description'], 600) }}</p>
        @endif
    </div>

    <div class="ab-panels">
        <section aria-labelledby="abChaptersTitle">
            <h2 class="panel-title" id="abChaptersTitle">{{ $abTrack === 'part' ? 'Parts' : 'Chapters' }} <span class="count-chip">{{ count($detail['chapters']) }}</span></h2>
            <ol class="ab-chapters" data-ab-chapters>
                @foreach($detail['chapters'] as $i => $c)
                    <li class="ab-chapter" data-ab-chapter="{{ $i }}">
                        <button type="button"><span>{{ $c['title'] }}</span><span class="ab-chapter-time mono-num">{{ $fmt((int) $c['start_ms']) }}</span></button>
                    </li>
                @endforeach
            </ol>
        </section>
        <section aria-labelledby="abBookmarksTitle">
            <h2 class="panel-title" id="abBookmarksTitle">Bookmarks</h2>
            <form class="ab-bookmark-form" data-ab-bookmark-form>
                <input type="text" name="note" class="form-control form-control-sm" maxlength="500" placeholder="Note (optional)" aria-label="Bookmark note">
                <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="bookmark" :size="14" /> Add bookmark</button>
            </form>
            <p class="ab-empty" data-ab-bookmarks-empty @if(count($detail['bookmarks']) > 0) hidden @endif>No bookmarks yet: add one to come back to a moment.</p>
            <ul class="ab-bookmarks" data-ab-bookmarks></ul>
        </section>
    </div>

    {{-- The reader's marks, only those that change something (ListeningProgress::markOffered()):
         Mark as finished the main one, Mark as unread quieter; audiobook-player.js
         switches them as the state changes (markOffered()). --}}
    @php
        $abFinished = $detail['progress'] !== null && $detail['progress']['finished'];
        $abOffer = \App\Audiobooks\ListeningProgress::markOffered($detail['progress']);
    @endphp
    <div class="ab-marks" id="audiobookMarks" role="group" aria-label="Mark this audiobook">
        <span class="ab-mark-state" data-ab-mark-state @unless($abFinished) hidden @endunless><x-icon name="check" :size="13" /> Finished</span>
        <button type="button" class="btn btn-secondary btn-sm" data-ab-mark="finished" @unless(in_array('finished', $abOffer, true)) hidden @endunless>Mark as finished</button>
        <button type="button" class="btn btn-ghost btn-sm" data-ab-mark="unread" @unless(in_array('unread', $abOffer, true)) hidden @endunless>Mark as unread</button>
    </div>

    {{-- The owner's controls, folded away at the end; open when what it shows
         is about them (the language just saved, or refused). --}}
    @can('admin')
        <details class="ab-manage" id="audiobookManage" @if(session('audiobookManaged') || $errors->has('language')) open @endif>
            <summary>Manage this audiobook</summary>
            <div class="ab-manage-body">
                @include('audiobooks._language_form')
                <p class="ab-manage-line">
                    <a href="{{ route('audiobooks.manage', ['for' => $detail['id'], 'return' => 'shelf']) }}#matchPanel" class="ab-book-match" data-ab-match>{{ ($book ?? null) !== null ? 'Change book' : 'Match to a book' }}</a>
                </p>
                {{-- Removing it (AudiobookController::remove()): one of several copies of the same
                     audiobook is removed from Manage's Duplicate copies, where the copy kept is named. --}}
                @if(!empty($duplicateGroup))
                    <p class="ab-notice ab-remove-line" id="audiobookDuplicate">
                        This is one of {{ count($duplicateGroup) }} copies of the same audiobook in the library.
                        <a href="{{ route('audiobooks.manage') }}#duplicates">Choose the one to keep under Duplicate copies.</a>
                    </p>
                @else
                    <form method="POST" action="{{ route('audiobooks.manage.remove', $audiobook->id) }}" class="ab-remove-line" id="audiobookRemoveForm"
                          data-confirm="Remove “{{ $detail['title'] }}” from the library? Its files ({{ \App\Audiobooks\AudiobookRemoval::size((int) $audiobook->size_bytes) }}) are deleted and cannot be brought back."
                          data-confirm-title="Remove from the library?" data-confirm-text="Remove">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-outline-danger">Remove from the library</button>
                    </form>
                @endif
            </div>
        </details>
    @endcan

    <script type="application/json" id="audiobookData">{!! json_encode($detail, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) !!}</script>
</div>
@endsection
