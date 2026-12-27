{{--
    Empty-state for the novels list. Distinguishes a genuinely empty library
    (first-run onboarding CTA) from a chip / filter that matched nothing
    (chip-specific copy, offer the whole library back).
    The empty state (<x-empty>) spans the full width inside the grid and sits
    in a cell in the table view.
--}}
@php
    $filter ??= 'all';
    $medium ??= \App\Novel::MEDIUM_NOVEL;
    $mediumNoun = \App\Http\Helpers\LibraryMedium::noun($medium);
    $mediumPlural = \App\Http\Helpers\LibraryMedium::plural($medium);
    $chipCopy = [
        'reading' => ['Nothing in progress', 'Novels you have started and not finished show up here.'],
        'new' => ['You’re caught up', 'No chapters have arrived since you last read. New ones land here as the scraper finds them.'],
        'unstarted' => ['Nothing left to start', ucfirst($mediumPlural) . ' you have not started reading show up here.'],
        'attention' => ['Nothing needs attention', 'Every source is scraping normally.'],
        'offline' => ['Nothing downloaded on this device', 'Open a novel and choose “Download for offline” to keep its chapters in this browser.'],
        'finished' => ['No finished novels yet', 'Novels you have read to the last known chapter show up here.'],
    ];
    $activeList ??= null;
    $onlyChip = isset($chipCopy[$filter]) && !request('search') && !request()->filled('status') && !request()->filled('tag') && !$activeList;
    // A reading list on its own (no chip, search, tag or status): its own copy.
    $onlyList = $activeList && $filter === 'all' && !request('search') && !request()->filled('status') && !request()->filled('tag');
    $otherMedium = $medium === \App\Novel::MEDIUM_MANGA ? \App\Novel::MEDIUM_NOVEL : \App\Novel::MEDIUM_MANGA;
    $isBooks = $medium === \App\Novel::MEDIUM_BOOK;
    $isComics = $medium === \App\Novel::MEDIUM_COMIC;
@endphp
{{-- One empty state (<x-empty>): a title, one explanation line, one action and a quiet link. --}}
@if($onlyList)
    @if($activeList['other'] > 0)
        <x-empty :title="'No ' . $mediumPlural . ' in “' . $activeList['name'] . '” yet'"
                 :action="['href' => route('novels.index', ['medium' => $otherMedium, 'list' => $activeList['id']]), 'label' => 'Show ' . \App\Http\Helpers\LibraryMedium::title($otherMedium)]"
                 :secondary="['href' => route('novels.index', ['medium' => $medium]), 'label' => 'Show all ' . $mediumPlural]">
            This list has {{ number_format($activeList['other']) }} {{ \App\Http\Helpers\LibraryMedium::countNoun($otherMedium, $activeList['other']) }} in the {{ \App\Http\Helpers\LibraryMedium::title($otherMedium) }} library.
        </x-empty>
    @else
        <x-empty :title="'No ' . $mediumPlural . ' in “' . $activeList['name'] . '” yet'"
                 :action="['href' => route('novels.index', ['medium' => $medium]), 'label' => 'Show all ' . $mediumPlural]">
            Open a series and use its <strong>Categories</strong> button to add it here.
        </x-empty>
    @endif
@elseif($onlyChip)
    <x-empty :title="$chipCopy[$filter][0]" :action="['href' => route('novels.index', ['medium' => $medium]), 'label' => 'Show all ' . $mediumPlural]">
        {{ $chipCopy[$filter][1] }}
    </x-empty>
@elseif($hasFilters)
    <x-empty :title="'No ' . $mediumPlural . ' match those filters'" icon="filter" :action="['href' => route('novels.index', ['medium' => $medium]), 'label' => 'Clear filters']">
        Try a different search or tag, or clear the filters to see the whole library.
    </x-empty>
@elseif($isBooks)
    {{-- Anyone can send a book: the owner matches and approves it. --}}
    <x-empty title="No books yet" :action="['href' => route('books.upload'), 'label' => 'Upload a book']">
        Upload an ePub (from Calibre, a publisher or a store without DRM). @owner You then match it @else The owner matches it @endowner to the right book, with its details and cover, and it can be read here, in the apps and on KOReader.
    </x-empty>
@elseif($isComics)
    {{-- Comics come in through the comics inbox: downloaded, or dropped in by the owner. --}}
    @php
        $requestComic = config('novarr.requests.enabled', true) ? ['href' => route('requests.index', ['medium' => 'comic']), 'label' => 'Request a comic'] : null;
        $comicsInbox = \Illuminate\Support\Facades\Gate::allows('admin') ? ['href' => route('comics.manage'), 'label' => 'Comics inbox'] : null;
    @endphp
    <x-empty title="No comics yet" :action="$requestComic ?? $comicsInbox" :secondary="$requestComic ? $comicsInbox : null">
        Comics and graphic novels arrive through the comics inbox: downloaded from a request, or a CBZ, CBR or PDF @owner you upload there. @else dropped in by the owner. @endowner Ask for one and it shows up here.
    </x-empty>
@elsecannot('admin')
    {{-- A reader cannot add series: a friendly "nothing yet" instead. --}}
    <x-empty title="Nothing here yet">
        No {{ $mediumPlural }} have been added to this library yet. Check back later.
    </x-empty>
@else
    <x-empty title="Your library is empty"
             :action="['href' => route('novels.discover', ['medium' => $medium]), 'label' => 'Add your first ' . $mediumNoun]"
             :secondary="['href' => route('novels.create', ['medium' => $medium]), 'label' => 'Add manually']">
        Add a {{ $medium === \App\Novel::MEDIUM_MANGA ? 'manga' : 'web novel' }} and Novarr will fetch its metadata and cover, then keep scraping new chapters for you.
    </x-empty>
@endif
