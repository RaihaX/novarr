{{--
    Command palette — ⌘K / Ctrl-K, "/", the navbar search field or the phone
    Search tab. Behaviour: resources/js/palette.js; styles: _palette.scss.
    Hosted in an .nv-sheet so the focus trap / inert / Esc plumbing is shared
    (resources/js/modal.js).
--}}
@php
    $paletteNav = [
        ['title' => 'Home', 'url' => route('home'), 'icon' => 'house', 'keywords' => 'dashboard start continue reading'],
        ['title' => 'Web Novels', 'url' => route('novels.index', ['medium' => 'novel']), 'icon' => 'library', 'keywords' => 'library novels books'],
        ['title' => 'Manga', 'url' => route('novels.index', ['medium' => 'manga']), 'icon' => 'library', 'keywords' => 'library manga manhwa'],
        ['title' => 'Books', 'url' => route('novels.index', ['medium' => 'book']), 'icon' => 'library', 'keywords' => 'library books epub calibre'],
        ['title' => 'Comics', 'url' => route('novels.index', ['medium' => 'comic']), 'icon' => 'library', 'keywords' => 'library comics graphic novels cbz cbr'],
        ['title' => 'Upload a book', 'url' => route('books.upload'), 'icon' => 'plus', 'keywords' => 'upload epub book add calibre'],
        ['title' => 'Discover', 'url' => route('novels.discover'), 'icon' => 'compass', 'keywords' => 'browse find new add'],
        ['title' => 'Add a novel', 'url' => route('novels.create', ['medium' => 'novel']), 'icon' => 'plus', 'keywords' => 'new create add novel'],
        ['title' => 'Add a manga', 'url' => route('novels.create', ['medium' => 'manga']), 'icon' => 'plus', 'keywords' => 'new create add manga comic'],
        ['title' => 'Offline', 'url' => route('library'), 'icon' => 'wifi-off', 'meta' => 'Saved on this device', 'keywords' => 'offline saved device'],
        ['title' => 'Highlights', 'url' => route('bookmarks.index'), 'icon' => 'highlighter', 'keywords' => 'bookmarks notes quotes'],
        ['title' => 'Stats', 'url' => route('stats.index'), 'icon' => 'chart-column', 'keywords' => 'statistics reading streak charts'],
        ['title' => 'Search page', 'url' => route('search.index'), 'icon' => 'search', 'keywords' => 'full text search chapters'],
    ];
    // Readers (sign-in on): no admin pages and no commands — filtered here,
    // on the server, so the page never carries them.
    $paletteAdmin = Gate::allows('admin');
    if (!$paletteAdmin) {
        $paletteAdminUrls = [route('novels.discover'), route('novels.create', ['medium' => 'novel']), route('novels.create', ['medium' => 'manga'])];
        $paletteNav = array_values(array_filter($paletteNav, fn($n) => !in_array($n['url'], $paletteAdminUrls, true)));
    }
    // The owner's Manage and System entries, as the menus list them
    // (App\Support\Navigation; none for a reader), before "Search page".
    // Upload a book and the two Add entries are above already.
    $paletteOwner = [];
    foreach (\App\Support\Navigation::groups() as $paletteGroup) {
        foreach ($paletteGroup['links'] as $l) {
            if (!in_array($l['key'], ['upload-book', 'add-series'], true)) {
                $paletteOwner[] = ['title' => $l['label'], 'url' => $l['href'], 'icon' => $l['icon'], 'meta' => $paletteGroup['label'], 'keywords' => $l['keywords']];
            }
        }
    }
    array_splice($paletteNav, count($paletteNav) - 1, 0, $paletteOwner);
    // Reader requests: everyone, while the feature is on.
    if ($requestsOn ?? false) {
        $paletteNav[] = ['title' => 'Requests', 'url' => route('requests.index'), 'icon' => 'inbox',
            'meta' => !empty($requestsPending) ? $requestsPending . ' pending' : null, 'keywords' => 'request ask suggest wishlist approve decline'];
    }
    if (!empty($navUser)) {
        $paletteNav[] = ['title' => 'Account', 'url' => route('account'), 'icon' => 'user', 'keywords' => 'account password devices link kindle sign out profile'];
    }
    $paletteIcons = ['book-open', 'file-text', 'arrow-right', 'search', 'refresh-cw', 'download', 'sun', 'moon', 'sun-moon',
        'house', 'library', 'compass', 'plus', 'highlighter', 'chart-column', 'activity', 'terminal', 'scroll-text', 'heart-pulse', 'settings', 'wifi-off', 'user', 'inbox', 'users', 'headphones', 'layout-grid'];
@endphp
<div class="nv-sheet palette" id="palette" role="dialog" aria-modal="true" aria-label="Command palette" hidden>
    <div class="nv-sheet-backdrop" data-sheet-close></div>
    <div class="nv-sheet-panel palette-panel">
        <div class="palette-field">
            <x-icon name="search" :size="18" />
            <input type="text" id="paletteInput" class="palette-input"
                   role="combobox" aria-expanded="false" aria-controls="paletteList" aria-autocomplete="list"
                   aria-label="Search novels, chapters, commands"
                   placeholder="Novel, “ascending 142”, or a command…"
                   autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false" enterkeyhint="go">
            <span class="palette-spinner" aria-hidden="true"></span>
            <kbd class="kbd-hint" aria-hidden="true">esc</kbd>
        </div>
        <div class="palette-list" id="paletteList" role="listbox" aria-label="Results"></div>
        <div class="palette-foot">
            <span class="palette-foot-keys"><kbd class="kbd-hint">↑</kbd><kbd class="kbd-hint">↓</kbd> move</span>
            <span><kbd class="kbd-hint">↵</kbd> open</span>
            <span class="palette-foot-keys"><kbd class="kbd-hint">tab</kbd> next group</span>
            <a class="palette-foot-all" href="{{ route('search.index') }}" data-sheet-close>Full search</a>
        </div>
    </div>
    <script type="application/json" id="paletteNav">@json(['nav' => $paletteNav, 'searchUrl' => route('search.index'), 'commands' => $paletteAdmin])</script>
    <template id="paletteIcons">
        @foreach($paletteIcons as $ico)
            <span data-icon="{{ $ico }}"><x-icon :name="$ico" :size="16" /></span>
        @endforeach
    </template>
</div>
