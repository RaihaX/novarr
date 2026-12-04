{{--
    The Find panel of the request pages (resources/js/requests-find.js): a
    search across every source of a medium and, under it, the Discover shelf
    of that medium's charts. The Requests page includes it with the medium
    picker; Discover (novels/discover) includes it for Books and Comics with
    the medium fixed ($fixedMedium) and no picker. The cards' templates and
    the request dialogs are in requests/_find_templates.
      $fixedMedium  book | novel | manga | comic, or null (the picker)
--}}
@php
    $fixedMedium ??= null;
    $findTitle = $fixedMedium === null ? 'Find something to request' : 'Search ' . \App\Http\Helpers\LibraryMedium::plural($fixedMedium);
    $shelfNoun = \App\Http\Helpers\LibraryMedium::plural($fixedMedium ?? \App\Novel::MEDIUM_BOOK);
@endphp
{{-- A. Find something to request --}}
<section class="req-section" aria-labelledby="reqFindTitle">
    <div class="req-section-head">
        <h2 class="req-section-title" id="reqFindTitle">{{ $findTitle }}</h2>
    </div>
    <form id="reqSearchForm" class="filter-bar req-search" role="search" novalidate>
        {{-- Books (the default) also take a pasted Goodreads / Amazon / … link; requests-find.js keeps these in step with the medium. --}}
        <input type="search" id="reqQuery" name="q" class="form-control req-query" maxlength="2048" autocomplete="off"
               placeholder="Title, author, ISBN — or paste a Goodreads / Amazon link"
               aria-label="Title, author or ISBN to search for, or a Goodreads, Amazon, Hardcover, Google Books or Open Library link"
               aria-describedby="reqSearchHint" enterkeyhint="search">
        @if($fixedMedium === null)
        <div class="btn-group segmented" role="group" aria-label="Kind" id="reqMedium">
            <button type="button" class="btn btn-secondary active" data-medium="book" aria-pressed="true">Books</button>
            <button type="button" class="btn btn-secondary" data-medium="novel" aria-pressed="false">Web Novels</button>
            <button type="button" class="btn btn-secondary" data-medium="manga" aria-pressed="false">Manga</button>
            <button type="button" class="btn btn-secondary" data-medium="comic" aria-pressed="false">Comics</button>
        </div>
        @endif
        <button type="submit" class="btn btn-primary" id="reqSearchBtn">Search</button>
    </form>
    <p id="reqSearchHint" class="req-muted-line req-search-hint">New release not found? Paste its Goodreads, Amazon, Hardcover, Google Books or Open Library page.</p>
    <p class="req-free-link">
        <button type="button" class="req-linkbtn" data-req-freetext>Can’t find it? Request by title</button>
    </p>

    <p id="reqSearchStatus" class="library-status req-status" role="status" aria-live="polite"></p>
    {{-- Refusals (429 limits, failed / expired searches): the API's message, verbatim. --}}
    <div id="reqSearchError" class="alert alert-warning req-search-error" role="alert" hidden></div>
    <ul id="reqResults" class="disc-grid req-grid" role="list" aria-label="Search results"></ul>
    <p id="reqSkipped" class="req-muted-line" hidden></p>
</section>

{{-- A2. Discover: a shelf of the picked medium's lists (GET /api/v1/requests/browse?medium=).
     Hidden until the call answers with at least one list. --}}
<section class="req-section req-discover" id="reqDiscover" aria-labelledby="reqDiscoverTitle" hidden>
    <div class="req-section-head">
        {{-- With a book shelf or genre chosen, the heading says which and which chart ("Fantasy · Trending now", "All fiction · Most read"). --}}
        <h2 class="req-section-title" id="reqDiscoverTitle"><span id="reqDiscoverLead">Discover <span id="reqDiscoverNoun">{{ $shelfNoun }}</span></span><span id="reqDiscoverWhat" hidden></span></h2>
        {{-- One button per list, built from the answer's `lists`; left out with one list. --}}
        <div class="btn-group segmented req-discover-tabs" role="group" aria-label="Lists" id="reqDiscoverTabs" hidden></div>
    </div>
    {{-- Books only, once the answer carries `genres`: All books · Fiction · Non-fiction,
         then the chosen shelf's genres as chips. Built by requests-find.js. --}}
    <div class="req-book-shelves" id="reqBookShelves" hidden>
        <div class="btn-group segmented req-discover-tabs" role="group" aria-label="Shelf" id="reqBookShelf"></div>
        <div class="req-genre-chips" role="group" aria-label="Genre" id="reqGenreChips" hidden></div>
    </div>
    <div class="req-discover-sub">
        <p class="req-muted-line">Request anything that isn’t in the library yet.</p>
        {{-- Mouse and trackpad only (CSS); touch and keyboard scroll the rail itself. --}}
        <div class="req-rail-nav" id="reqRailNav" hidden>
            <button type="button" class="btn btn-sm btn-secondary req-rail-arrow" id="reqRailPrev" aria-label="Scroll left" aria-controls="reqRail">
                <x-icon name="chevron-left" :size="16" />
            </button>
            <button type="button" class="btn btn-sm btn-secondary req-rail-arrow" id="reqRailNext" aria-label="Scroll right" aria-controls="reqRail">
                <x-icon name="chevron-right" :size="16" />
            </button>
        </div>
    </div>
    <p id="reqDiscoverStatus" class="library-status req-status" role="status" aria-live="polite"></p>
    {{-- A failed load: the API's message, verbatim, and a Retry. --}}
    <div id="reqDiscoverError" class="alert alert-warning req-discover-error" role="alert" hidden>
        <span class="req-discover-error-text"></span>
        <button type="button" class="btn btn-sm btn-secondary" id="reqDiscoverRetry">Retry</button>
    </div>
    <ul id="reqRail" class="req-rail" role="list" aria-label="{{ ucfirst($shelfNoun) }} to request"></ul>
</section>
