@extends('layouts.app')

@php $title = count($pages) === 1 ? $pages[0]['name'] : $author; @endphp

@section('title', $title . ' · Series')

@section('breadcrumb')
    @include('partials.breadcrumb', ['trail' => [
        ['Books', route('novels.index', ['medium' => 'book'])],
        ['Series by author', route('series.authors')],
        [$title],
    ]])
@endsection

{{-- An author's page (SeriesController::authors() with ?author=,
     App\Books\AuthorPage): the library's series of theirs as cards, and under
     them the series Hardcover lists that the library lacks, with their books.
     An address naming co-authors shows each in turn ($pages); the ids of the
     second and later ones end in their number. The owner has Add, Search and
     "Add all" ($canAdd, off while requests are switched off) and says which
     Hardcover author it is. --}}
@section('content')
@php $isOwner = \Illuminate\Support\Facades\Gate::allows('admin'); @endphp
<div class="series-authors">
    @foreach($pages as $page)
        @php
            $n = $loop->first ? '' : '-' . $loop->iteration;
            $catalogue = $page['catalogue'];
            $held = count($page['library']);
            $others = count($page['more']) + count($page['minor']);
            // One h1 on the page: a co-author's name below the first is a heading under it.
            $heading = $loop->first ? 'h1' : 'h2';
        @endphp
        <section class="series-author-page" data-author-page="{{ $page['key'] }}" aria-labelledby="authorTitle{{ $n }}">
            <header class="page-head">
                <div class="page-head-titles">
                    <span class="page-head-kicker">Series by author</span>
                    <{{ $heading }} class="page-title mb-0" id="authorTitle{{ $n }}">{{ $page['name'] }}</{{ $heading }}>
                    <p class="page-head-sub mb-0" id="authorTotals{{ $n }}"><span class="mono-num">{{ number_format($held) }}</span> series in the library @if($catalogue['state'] === 'found' && $others > 0) · <span class="mono-num">{{ number_format($others) }}</span> more on Hardcover @endif</p>
                </div>
                @if($loop->first)
                    <div class="page-head-actions">
                        <a href="{{ route('series.authors') }}" class="btn btn-secondary" id="seriesAuthorsAll">All authors</a>
                    </div>
                @endif
            </header>

            @if($catalogue['state'] !== 'off' && ($isOwner || $catalogue['state'] !== 'hidden'))
                <div class="series-author-catalogue">
                    @if($catalogue['state'] === 'found')
                        <p class="series-source" id="authorCatalogueNote{{ $n }}">Series list from Hardcover: @if($catalogue['url'])<a href="{{ $catalogue['url'] }}" rel="noopener noreferrer" target="_blank">{{ $catalogue['name'] ?: $page['name'] }}</a>@else{{ $catalogue['name'] ?: $page['name'] }}@endif</p>
                        @if($catalogue['uncertain'])
                            <div class="series-author-uncertain" id="authorUncertain{{ $n }}">
                                <p class="mb-0">This author was picked by name alone: none of the library's books of {{ $page['name'] }} were found on that record, so it may be another writer of the same name.@if($isOwner) “Add all” is off until you say it is the right one.@endif</p>
                                @if($isOwner)
                                    <form method="POST" action="{{ route('series.authors.confirm') }}">
                                        @csrf
                                        <input type="hidden" name="author" value="{{ $page['name'] }}">
                                        <button type="submit" class="btn btn-primary btn-sm">This is the right author</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                    @elseif($catalogue['state'] === 'looking')
                        <p class="series-source" id="authorCatalogueNote{{ $n }}" role="status">Looking this author up on Hardcover. Reload in a minute.</p>
                    @elseif($catalogue['state'] === 'none')
                        <p class="series-source" id="authorCatalogueNote{{ $n }}">Hardcover lists no series for this author.</p>
                    @else
                        <p class="series-source" id="authorCatalogueNote{{ $n }}">Hardcover's list is hidden for this author.</p>
                    @endif
                    @if($isOwner)
                        <details class="series-edit" id="authorHardcover{{ $n }}">
                            <summary class="btn btn-ghost btn-sm">Hardcover author</summary>
                            <form method="POST" action="{{ route('series.authors.link') }}" class="series-edit-form">
                                @csrf
                                <input type="hidden" name="author" value="{{ $page['name'] }}">
                                <label for="authorAddress{{ $n }}" class="form-label">Hardcover author address</label>
                                <input type="text" id="authorAddress{{ $n }}" name="address" class="form-control" maxlength="500" required autocomplete="off" placeholder="https://hardcover.app/authors/…" aria-describedby="authorAddressHint{{ $n }}">
                                <p class="series-edit-hint" id="authorAddressHint{{ $n }}">Paste the author's page on Hardcover when the wrong author, or none, was picked.</p>
                                <button type="submit" class="btn btn-primary btn-sm">Use this author</button>
                            </form>
                            <div class="series-author-tools">
                                @if($catalogue['linked_by_owner'])
                                    <form method="POST" action="{{ route('series.authors.unlink') }}">
                                        @csrf
                                        <input type="hidden" name="author" value="{{ $page['name'] }}">
                                        <button type="submit" class="btn btn-secondary btn-sm">Back to automatic</button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('series.authors.refresh') }}">
                                    @csrf
                                    <input type="hidden" name="author" value="{{ $page['name'] }}">
                                    <button type="submit" class="btn btn-secondary btn-sm">Refresh from Hardcover</button>
                                </form>
                                <form method="POST" action="{{ route('series.authors.hide') }}">
                                    @csrf
                                    <input type="hidden" name="author" value="{{ $page['name'] }}">
                                    <button type="submit" class="btn btn-secondary btn-sm">{{ $catalogue['state'] === 'hidden' ? "Show Hardcover's list" : "Hide Hardcover's list" }}</button>
                                </form>
                            </div>
                        </details>
                    @endif
                </div>
            @endif

            @if($page['library'] !== [])
                <section id="authorLibrarySeries{{ $n }}" aria-labelledby="authorLibraryTitle{{ $n }}">
                    <h2 class="series-order-title" id="authorLibraryTitle{{ $n }}">In the library</h2>
                    <div class="series-cards">
                        @foreach($page['library'] as $card)
                            <article class="series-card" data-series-card>
                                <div class="series-card-cover">
                                    @if($card['novel'])
                                        {{-- The chapter count given: the cover never loads the chapters itself. --}}
                                        <x-cover :novel="$card['novel']" size="sm" :chapters="0" decorative />
                                    @else
                                        <span class="series-entry-nocover" aria-hidden="true"><x-brand-mark variant="mono" :size="16" /></span>
                                    @endif
                                </div>
                                <div class="series-card-body">
                                    <h3 class="series-card-title"><a href="{{ route('series.show', ['name' => $card['name']]) }}">{{ $card['name'] }}</a></h3>
                                    <p class="series-card-line">
                                        <span>@if($card['known'])<span class="mono-num">{{ number_format($card['held']) }}</span> of <span class="mono-num">{{ number_format($card['listed']) }}</span><span class="visually-hidden"> in your library</span>@else<span class="mono-num">{{ number_format($card['held']) }}</span> {{ $card['held'] === 1 ? 'book' : 'books' }}@endif @if($card['theirs'] < $card['works']) · <span class="mono-num">{{ number_format($card['theirs']) }}</span> by this author @endif</span>
                                        @if($card['completed'] === true)
                                            <span>Complete</span>
                                        @endif
                                        @if($card['hardcover_name'])
                                            <span>“{{ $card['hardcover_name'] }}” on Hardcover</span>
                                        @endif
                                    </p>
                                    @if($card['description'])
                                        <p class="series-card-description">{{ $card['description'] }}</p>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif

            @if($page['more'] !== [])
                <section id="authorMoreSeries{{ $n }}" aria-labelledby="authorMoreTitle{{ $n }}">
                    <h2 class="series-order-title" id="authorMoreTitle{{ $n }}">More on Hardcover</h2>
                    <div class="series-cards">
                        @foreach($page['more'] as $card)
                            @include('series._catalogue_card', ['authorName' => $page['name'], 'canAddAll' => $canAdd && !$catalogue['uncertain']])
                        @endforeach
                    </div>
                </section>
            @endif
            @if($page['minor'] !== [])
                <details class="series-author-minor" id="authorMinorSeries{{ $n }}">
                    <summary>{{ number_format(count($page['minor'])) }} more that hardly anyone on Hardcover has</summary>
                    <div class="series-cards">
                        @foreach($page['minor'] as $card)
                            @include('series._catalogue_card', ['authorName' => $page['name'], 'canAddAll' => $canAdd && !$catalogue['uncertain']])
                        @endforeach
                    </div>
                </details>
            @endif
        </section>
    @endforeach
</div>
@endsection
