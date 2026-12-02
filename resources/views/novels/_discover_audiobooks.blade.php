{{--
    Discover's Audiobooks kind (resources/js/discover-audiobooks.js): Audible's
    Bestsellers / New & coming soon, a genre, a search, in the library's audiobook
    language, through GET /novels/discover/audiobooks; "Get audiobook" is
    POST /novels/discover/audiobooks {asin}. The cards are the request cards
    (disc-grid, req-card) so the four kinds look like one page; the genres
    arrive with the first answer.
--}}
<section class="discover-audiobooks" data-discover-audiobooks
         data-endpoint="{{ route('novels.discover.audiobooks') }}"
         data-store="{{ route('novels.discover.audiobooks.store') }}"
         aria-labelledby="abDiscoverTitle">
    <h2 class="visually-hidden" id="abDiscoverTitle">Audiobooks on Audible</h2>
    <div class="filter-bar mb-3">
        <div class="btn-group segmented" role="group" aria-label="List" id="abLists">
            @foreach(\App\Audiobooks\AudibleCatalogue::LIST_NAMES as $id => $name)
            <button type="button" class="btn btn-secondary{{ $loop->first ? ' active' : '' }}" data-list="{{ $id }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $name }}</button>
            @endforeach
        </div>
        {{-- Filled from the first answer's genres; hidden while there are none. --}}
        <select id="abGenre" class="form-select" aria-label="Genre" hidden>
            <option value="">All genres</option>
        </select>
        <form id="abSearch" class="d-flex gap-2 flex-nowrap" role="search" novalidate>
            <input type="search" id="abQuery" class="form-control" maxlength="100" autocomplete="off" enterkeyhint="search"
                   placeholder="Title or author…" aria-label="Search Audible by title or author">
            <button type="submit" class="btn btn-primary">Search</button>
        </form>
    </div>

    <p id="abStatus" class="library-status" role="status" aria-live="polite">Loading…</p>
    {{-- A failed load: the message and a Retry that runs the same load again. --}}
    <div id="abError" class="alert alert-warning req-discover-error" role="alert" hidden>
        <span class="ab-error-text"></span>
        <button type="button" class="btn btn-sm btn-secondary" id="abRetry">Retry</button>
    </div>
    <ul id="abResults" class="disc-grid req-grid mb-4" role="list" aria-label="Bestsellers" aria-busy="true"></ul>
    <div id="abMoreWrap" class="discover-more" hidden>
        <button type="button" id="abMore" class="btn btn-secondary">More</button>
    </div>

    {{-- One audiobook: the request card (cover, title, author, series, a muted line, synopsis, the action). --}}
    <template id="abCardTpl">
        <li class="disc-card req-card ab-card">
            <div class="disc-cover-wrap">
                <x-cover :novel="['name' => 'Title', 'author' => 'Author']" decorative />
            </div>
            <a class="disc-title req-card-title" target="_blank" rel="noopener noreferrer"></a>
            <div class="disc-meta"><span class="disc-author"></span></div>
            <p class="req-series" hidden></p>
            <p class="req-sources ab-meta"></p>
            <p class="disc-synopsis"></p>
            <div class="req-card-action"></div>
        </li>
    </template>
</section>
