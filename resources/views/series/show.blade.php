@extends('layouts.app')

@section('title', $series['name'] . ' · Series')

@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [
        ['Books', route('novels.index', ['medium' => 'book'])],
        ['Series', route('series.authors')],
        [$series['name']],
    ]])
@endsection

{{-- One BOOK series (App\Http\Controllers\SeriesController, App\Books\SeriesPage):
     what the catalogue knows of it, then its reading order, a row per entry
     with the library's book and audiobooks side by side, a missing one muted
     with a Request link to the Requests page's search (for the owner: Add,
     straight on the wanted list, with Search beside it for that search, or
     "On the wanted list" once it has an open request: $wantedTitles; $canAdd
     is off while requests are switched off), and each run of
     numbers no book holds (SeriesPage::gaps()) as one quiet gap row with a
     link to look for them. $reading is the Library's per-book index,
     $listening the reader's audiobook rows. --}}
@section('content')
@php
    // An entry listed twice (the same number and title) is one row (SeriesPage::collapsed()); the API keeps both.
    $entries = \App\Books\SeriesPage::collapsed($series['entries']);
    $isOwner = \Illuminate\Support\Facades\Gate::allows('admin');
    $description = (string) ($series['description'] ?? '');
    // A long description shows its first lines, with More (the page script; without it, all of it).
    $longDescription = mb_strlen($description) > 420 || substr_count($description, "\n") > 3;
    $blank = ['read' => 0, 'new' => 0, 'total' => 0, 'percent' => 0, 'finished' => false];
    $seriesAuthor = (string) ($series['author'] ?? '');
    // Each person of the author line, a link to their series; none ("Various") is plain text.
    $seriesPeople = \App\Books\AuthorNames::listed($seriesAuthor);
    // The book list is the owner's (App\Books\SeriesList), kept by refreshes.
    $ownersList = $series['info']?->entries_edited_at !== null;
    $fromHardcover = $series['source'] === \App\BookSeriesInfo::SOURCE_HARDCOVER && $series['url'];
    $gaps = $series['gaps'];
    // "3 of 9 in your library": the rows shown and every number of a gap, on one basis (SeriesPage::libraryLine()).
    $line = \App\Books\SeriesPage::libraryLine($entries, $gaps);
    $missing = $line['listed'] - $line['held'];
    // The search for a gap: the series' name (and the number, for one book), then its author.
    $gapQuery = fn(array $gap) => trim(preg_replace('/\s+/u', ' ', $series['name'] . ($gap['count'] === 1 ? ' ' . $gap['from'] : '') . ' ' . $seriesAuthor));
@endphp
<div class="series-page" data-series="{{ $series['name'] }}">
    {{-- No description: the source line and Edit sit just under the header, with no empty space above them. --}}
    <header class="page-head series-head @if($description === '' && ($isOwner || $ownersList || $catalogueLinks !== [])) is-tight @endif">
        <div class="page-head-titles">
            <span class="page-head-kicker">Book series</span>
            <h1 class="page-title mb-0" id="seriesTitle">{{ $series['name'] }}</h1>
            @if($seriesAuthor !== '')
                <p class="series-author mb-0" id="seriesAuthor">@forelse($seriesPeople as $person)@if(!$loop->first), @endif<a href="{{ route('series.authors', ['author' => $person]) }}" title="Every series by {{ $person }} in your library">{{ $person }}</a>@empty{{ $seriesAuthor }}@endforelse</p>
            @endif
            <p class="page-head-sub mb-0 series-facts" id="seriesFacts">
                {{-- The catalogue's own "N books" counts its main books only: beside this line it read as a contradiction. --}}
                @if($series['completed'] !== null)
                    <span title="Publication status: {{ $series['completed'] ? 'complete' : 'ongoing' }}">{{ $series['completed'] ? 'Complete' : 'Ongoing' }}</span>
                @endif
                <span id="seriesHeld"><span class="mono-num">{{ number_format($line['held']) }}</span> of <span class="mono-num">{{ number_format($line['listed']) }}</span> in your library</span>
                @if($missing > 0)
                    <span id="seriesMissing"><span class="mono-num">{{ number_format($missing) }}</span> not in your library</span>
                @endif
            </p>
        </div>
        <div class="page-head-actions">
            <a href="{{ route('novels.index', ['medium' => 'book', 'series' => $series['name']]) }}" class="btn btn-secondary" id="seriesLibraryLink">In the library</a>
            @if($isOwner)
                <form method="POST" action="{{ route('series.refresh') }}" class="d-inline">
                    @csrf
                    <input type="hidden" name="name" value="{{ $series['name'] }}">
                    <button type="submit" class="btn btn-secondary" id="seriesRefresh" @disabled(!$hardcover)
                            @unless($hardcover) title="Hardcover is not set up (NOVARR_HARDCOVER_TOKEN)" @endunless>Refresh from Hardcover</button>
                </form>
            @endif
        </div>
    </header>

    @if($description !== '' || $isOwner || $ownersList || $catalogueLinks !== [])
        <section class="series-about" aria-label="About the series">
            @if($description !== '')
                <div class="series-description" id="seriesDescription" @if($longDescription) data-series-clamp @endif>
                    <p class="series-description-text" id="seriesDescriptionText">{!! nl2br(e($description)) !!}</p>
                    @if($longDescription)
                        <button type="button" class="btn btn-ghost btn-sm series-more" aria-expanded="true" aria-controls="seriesDescriptionText" hidden>Less</button>
                    @endif
                </div>
            @endif
            @if($fromHardcover)
                @php $ownersWords = $series['info']?->description_edited_at !== null; @endphp
                <p class="series-source" id="seriesSource">From <a href="{{ $series['url'] }}" rel="noopener noreferrer" target="_blank">Hardcover</a>{{ $ownersWords ? ' · description by the owner' : '' }}{{ $ownersList ? ' · book list by the owner' : '' }}</p>
            @elseif($ownersList)
                <p class="series-source" id="seriesListSource">Book list by the owner</p>
            @endif
            {{-- No Hardcover page of its own: a search there, for every reader (App\Services\CatalogueLinks). --}}
            @if($catalogueLinks !== [])
                <p class="series-source" id="seriesCatalogue">@foreach($catalogueLinks as $link)@if(!$loop->first) · @endif<a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer">{{ $link['label'] }} ↗<span class="visually-hidden"> (opens in a new tab)</span></a>@endforeach</p>
            @endif
            @if($isOwner)
                <details class="series-edit" id="seriesEditDescription">
                    <summary class="btn btn-ghost btn-sm">Edit description</summary>
                    <form method="POST" action="{{ route('series.description') }}" class="series-edit-form">
                        @csrf
                        <input type="hidden" name="name" value="{{ $series['name'] }}">
                        <label for="seriesDescriptionInput" class="form-label">Description</label>
                        <textarea id="seriesDescriptionInput" name="description" rows="6" class="form-control" maxlength="10000">{{ $description }}</textarea>
                        <p class="series-edit-hint">Kept when the series is refreshed. Leave it empty to take Hardcover's again.</p>
                        <button type="submit" class="btn btn-primary btn-sm">Save description</button>
                    </form>
                </details>
            @endif
        </section>
    @endif

    <section aria-labelledby="seriesOrderTitle">
        <h2 class="series-order-title" id="seriesOrderTitle">Reading order</h2>
        <ol class="series-order" role="list" id="seriesOrder">
            @foreach(\App\Books\SeriesPage::withGaps($entries, $gaps) as $row)
                @if(isset($row['gap']))
                    @php
                        $gap = $row['gap'];
                        $single = $gap['count'] === 1;
                        $range = $single ? (string) $gap['from'] : $gap['from'] . '–' . $gap['to'];
                    @endphp
                    <li class="series-entry is-gap" data-gap="{{ $gap['from'] }}-{{ $gap['to'] }}">
                        <span class="series-entry-number mono-num">{{ $range }}</span>
                        {{-- No cover: the range takes the number's and the cover's columns (_series.scss), so the text lines up with the other rows. --}}
                        <div class="series-entry-body">
                            <h3 class="series-entry-title">{{ $single ? 'Book' : 'Books' }} {{ $range }}</h3>
                            <p class="series-entry-meta"><span class="series-entry-state">{{ $single ? 'Not in the library' : number_format($gap['count']) . ' books not in the library' }}</span></p>
                            <a href="{{ route('requests.index', ['medium' => 'book', 'q' => $gapQuery($gap)]) }}" class="btn btn-secondary btn-sm series-request" data-gap-search>{{ $single ? 'Look for it' : 'Look for them' }}<span class="visually-hidden">: {{ $single ? 'book ' . $gap['from'] : 'books ' . $gap['from'] . ' to ' . $gap['to'] }} of {{ $series['name'] }}</span></a>
                        </div>
                    </li>
                    @continue
                @endif
                @php
                    $entry = $row['entry'];
                    $novel = $entry['novel'];
                    $number = \App\Books\BookSeries::formatIndex($entry['position']);
                    $entryAuthor = (string) ($entry['author'] ?? '');
                    $showAuthor = $entryAuthor !== '' && !\App\Books\AuthorNames::compatible($entryAuthor, $seriesAuthor !== '' ? $seriesAuthor : $entryAuthor);
                @endphp
                <li class="series-entry {{ $entry['in_library'] ? 'is-owned' : 'is-missing' }}" data-entry @if($novel) data-novel="{{ $novel->id }}" @endif>
                    <span class="series-entry-number mono-num" @if($number === null) aria-hidden="true" @endif>{{ $number ?? '' }}</span>
                    <div class="series-entry-cover">
                        @if($novel)
                            {{-- The chapter count given: the cover never loads the chapters itself. --}}
                            <x-cover :novel="$novel" size="sm" :chapters="(int) ($reading[$novel->id]['total'] ?? 0)" decorative />
                        @elseif($entry['cover_url'])
                            <img src="{{ $entry['cover_url'] }}" alt="" loading="lazy" decoding="async" class="series-entry-img">
                        @else
                            <span class="series-entry-nocover" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></span>
                        @endif
                    </div>
                    <div class="series-entry-body">
                        <h3 class="series-entry-title">
                            @if($number !== null)<span class="visually-hidden">Book {{ $number }}: </span>@endif
                            @if($novel)
                                <a href="{{ route('novels.show', $novel->id) }}">{{ $entry['title'] }}</a>
                            @else
                                {{ $entry['title'] }}
                            @endif
                        </h3>
                        <p class="series-entry-meta">
                            @if($showAuthor){{ $entryAuthor }}@endif
                            @if($showAuthor && $entry['year']) · @endif
                            @if($entry['year'])<span class="mono-num">{{ $entry['year'] }}</span>@endif
                            @if(!$entry['in_library'])<span class="series-entry-state">Not in the library</span>@endif
                        </p>
                        @if($entry['in_library'])
                            <div class="series-entry-works">
                                {{-- The book, and any other copy of it (a row listed twice, collapsed). --}}
                                @foreach(array_filter([$novel, ...$entry['more_novels']]) as $novel)
                                    @php
                                        $r = $reading[$novel->id] ?? $blank;
                                        [$sub, $tone] = match (true) {
                                            $r['finished'] => ['Finished', 'tone-success'],
                                            $r['read'] === 0 => ['Not started', 'tone-muted'],
                                            default => [number_format($r['read']) . ' / ' . number_format($r['total']) . ' read', ''],
                                        };
                                    @endphp
                                    <a href="{{ route('novels.show', $novel->id) }}" class="series-work" data-work="book">
                                        <x-icon name="book-open" :size="14" /> <span>Book</span>
                                        <span class="series-work-state {{ $tone }}" data-reading="{{ $r['read'] }}/{{ $r['total'] }}">{{ $sub }}</span>
                                    </a>
                                @endforeach
                                @php $novel = $entry['novel']; @endphp
                                @foreach($entry['audiobooks'] as $a)
                                    @php
                                        $p = $listening[(int) $a->id] ?? null;
                                        $state = match (true) {
                                            $p !== null && $p->finished_at !== null => 'Finished',
                                            $p !== null && (int) $p->position_ms > 0 => \App\Audiobooks\AudiobookLibrary::humanDuration(max(0, (int) $a->duration_ms - (int) $p->position_ms)) . ' left',
                                            default => \App\Audiobooks\AudiobookLibrary::humanDuration((int) $a->duration_ms),
                                        };
                                        $abTitle = $a->displayTitle();
                                    @endphp
                                    <a href="{{ route('audiobooks.show', $a->id) }}" class="series-work" data-work="audiobook">
                                        <x-icon name="headphones" :size="14" /> <span>Listen</span>
                                        @if(count($entry['audiobooks']) > 1 || $novel === null || $abTitle !== $entry['title'])<span class="series-work-name">{{ $abTitle }}</span>@endif
                                        {{-- Its language tag (another language, or the library's beside one in another) inside its own Listen link, so it is clear which copy it describes. --}}
                                        @include('audiobooks._language', ['language' => $a->language, 'novelId' => $a->novel_id])
                                        <span class="series-work-state">{{ $state }}</span>
                                        <span class="visually-hidden">: the audiobook of {{ $entry['title'] }}</span>
                                    </a>
                                @endforeach
                            </div>
                        @elseif($canAdd && isset($wantedTitles[$wantedKey = \App\Services\Discover::normalizeName((string) $entry['title'])]))
                            <span class="series-entry-wanted" data-wanted>{{ \App\Http\Controllers\SeriesController::wantedLabel($wantedTitles[$wantedKey]) }}</span>
                        @elseif($canAdd)
                            {{-- resources/js/series-want.js adds it without a page load. --}}
                            <div class="series-entry-actions">
                                <form method="POST" action="{{ route('series.want') }}" class="series-want" data-want>
                                    @csrf
                                    <input type="hidden" name="title" value="{{ $entry['title'] }}">
                                    <input type="hidden" name="author" value="{{ $entryAuthor !== '' ? $entryAuthor : $seriesAuthor }}">
                                    @if($entry['cover_url'])<input type="hidden" name="cover_url" value="{{ $entry['cover_url'] }}">@endif
                                    <button type="submit" class="btn btn-primary btn-sm" data-want-add>Add<span class="visually-hidden">: {{ $entry['title'] }} to the wanted list</span></button>
                                </form>
                                <a href="{{ route('requests.index', ['medium' => 'book', 'q' => $entry['request_query']]) }}" class="btn btn-secondary btn-sm series-request" data-request>Search<span class="visually-hidden">: {{ $entry['title'] }}</span></a>
                            </div>
                        @else
                            <a href="{{ route('requests.index', ['medium' => 'book', 'q' => $entry['request_query']]) }}" class="btn btn-secondary btn-sm series-request" data-request>Request<span class="visually-hidden">: {{ $entry['title'] }}</span></a>
                        @endif
                    </div>
                </li>
            @endforeach
        </ol>
        @if($gaps !== [])
            <p class="series-source" id="seriesGapsNote">
                @if($ownersList && !empty($series['info']?->entries))
                    A gap is a number no book has, in the library or in the book list, so its title is not known.
                @elseif($hardcover && !empty($series['info']?->entries))
                    A gap is a number no book has, in the library or in Hardcover's list, so its title is not known.
                @else
                    Gaps are worked out from the book numbers: no catalogue lists this series' books.
                @endif
            </p>
        @endif
        @if($isOwner)
            <details class="series-edit" id="seriesEditEntries">
                <summary class="btn btn-ghost btn-sm">Edit the book list</summary>
                <form method="POST" action="{{ route('series.entries') }}" class="series-edit-form">
                    @csrf
                    <input type="hidden" name="name" value="{{ $series['name'] }}">
                    <label for="seriesEntriesInput" class="form-label">Book list</label>
                    <textarea id="seriesEntriesInput" name="entries" rows="12" class="form-control" maxlength="60000">{{ \App\Books\SeriesList::format(is_array($series['info']?->entries) ? $series['info']->entries : []) }}</textarea>
                    <p class="series-edit-hint">One book per line, with its number: "27. Title" or "Title (SF27)". Kept when the series is refreshed; leave it empty to take Hardcover's list again.</p>
                    <button type="submit" class="btn btn-primary btn-sm">Save book list</button>
                </form>
            </details>
        @endif
        @if($series['info']?->checked_at === null && $isOwner && $hardcover)
            <p class="series-source" id="seriesNotChecked">Hardcover has not been asked about this series yet: it is being looked up.</p>
        @endif
    </section>
</div>
@endsection

@push('scripts')
<script>
// A long description: its first lines, and More / Less (aria-expanded).
(function () {
    const box = document.querySelector('[data-series-clamp]');
    if (!box) return;
    const text = box.querySelector('.series-description-text');
    const btn = box.querySelector('.series-more');
    const set = (open) => {
        text.classList.toggle('is-clamped', !open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        btn.textContent = open ? 'Less' : 'More';
    };
    btn.hidden = false;
    set(false);
    btn.addEventListener('click', () => set(btn.getAttribute('aria-expanded') !== 'true'));
})();
</script>
@endpush
