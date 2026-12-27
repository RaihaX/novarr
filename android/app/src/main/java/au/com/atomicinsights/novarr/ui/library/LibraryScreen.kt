package au.com.atomicinsights.novarr.ui.library

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.automirrored.outlined.Label
import androidx.compose.material.icons.outlined.MoreVert
import androidx.compose.material3.PrimaryScrollableTabRow
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.ui.semantics.stateDescription
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet
import au.com.atomicinsights.novarr.domain.Categories
import au.com.atomicinsights.novarr.ui.CategoriesRoute
import au.com.atomicinsights.novarr.ui.lists.SelectedMark
import au.com.atomicinsights.novarr.ui.lists.SelectionEffects
import au.com.atomicinsights.novarr.ui.lists.SelectionTopBar
import au.com.atomicinsights.novarr.ui.lists.SeriesSelection
import au.com.atomicinsights.novarr.ui.lists.SetCategoriesSheet
import au.com.atomicinsights.novarr.ui.lists.rememberLongPress
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.ui.graphics.SolidColor
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.material3.Button
import androidx.compose.material3.InputChip
import androidx.compose.material3.TextButton
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.FormatQuote
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.CollectionsBookmark
import androidx.compose.material.icons.outlined.FilterList
import androidx.compose.material.icons.outlined.Search
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.semantics.heading
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilterChip
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.PrimaryTabRow
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Surface
import androidx.compose.material3.Tab
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.ui.platform.LocalContext
import au.com.atomicinsights.novarr.ShareEpubActivity
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.ReadingList
import au.com.atomicinsights.novarr.domain.ReadingLists
import au.com.atomicinsights.novarr.ui.lists.seriesCount
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.LibraryFilter
import au.com.atomicinsights.novarr.domain.LibraryFilter.Filter
import au.com.atomicinsights.novarr.domain.LibraryFilter.Shelf
import au.com.atomicinsights.novarr.domain.LibraryFilter.Sort
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.ui.BookSeriesRoute
import au.com.atomicinsights.novarr.ui.CollectionRoute
import au.com.atomicinsights.novarr.ui.HighlightsRoute
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.SeriesByAuthorRoute
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.KeepPillInView
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.OriginBadge
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.domain.Origin
import au.com.atomicinsights.novarr.domain.SavedCopy
import au.com.atomicinsights.novarr.ui.components.ProgressLine
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.series.BookSeriesTile

class LibraryViewModel(private val app: AppModel) : ViewModel() {
    var novels by mutableStateOf<List<NovelSummary>>(emptyList())
        private set
    var loaded by mutableStateOf(false)
        private set
    var failure by mutableStateOf<String?>(null)
        private set
    var fromCache by mutableStateOf(false)
        private set

    /** Loads again when the server answers after a failed fetch. */
    val retry = SavedCopyRetry(app.serverAnswered)

    var refreshing by mutableStateOf(false)
        private set
    var search by mutableStateOf("")
    /** The chosen shelf, remembered; see [shelf] for the one in effect. */
    var shelfChoice by mutableStateOf(Shelf.NOVELS)
        private set
    var filter by mutableStateOf(Filter.ALL)
        private set
    var sort by mutableStateOf(Sort.LAST_READ)
        private set

    /**
     * The chosen category tab ([Categories.Tab.key]: "all", "none" or a
     * category's id), remembered like the other filters. 1.16 kept a list
     * id (or "" for all series) under the same key, so its choice carries over.
     */
    var tabKey by mutableStateOf("all")
        private set

    /** Long-press multi-select and its actions. */
    val selection = SeriesSelection(app, viewModelScope)

    /** The chosen Origin option, remembered like the other filters; ignored while the filter is hidden. */
    var originChoice by mutableStateOf(Origin.Filter.ALL)
        private set
    private var loadedRevision = -1
    private var loadedAt = 0L

    /** The server knows comics (meta `comics`, saved): the Comics tab is offered. */
    var comicsOffered by mutableStateOf(app.comicsOffered.value)
        private set

    init {
        viewModelScope.launch { app.comicsOffered.collect { comicsOffered = it } }
        viewModelScope.launch {
            app.prefs.string("library.shelf")?.let { v -> Shelf.entries.firstOrNull { it.name == v } }?.let { shelfChoice = it }
            app.prefs.string("library.filter")?.let { v -> Filter.entries.firstOrNull { it.name == v } }?.let { filter = it }
            app.prefs.string("library.sort")?.let { v -> Sort.entries.firstOrNull { it.name == v } }?.let { sort = it }
            app.prefs.string("library.list")?.let { tabKey = it.ifEmpty { "all" } }
            app.prefs.string("library.origin")?.let { v -> Origin.Filter.entries.firstOrNull { it.name == v } }?.let { originChoice = it }
        }
    }

    fun select(value: Shelf) { shelfChoice = value; save("library.shelf", value.name) }
    fun select(value: Filter) { filter = value; save("library.filter", value.name) }
    fun select(value: Sort) { sort = value; save("library.sort", value.name) }
    fun select(value: Origin.Filter) { originChoice = value; save("library.origin", value.name) }
    fun select(value: Categories.Tab) { tabKey = value.key; save("library.list", value.key) }
    private fun save(key: String, value: String) = viewModelScope.launch { app.prefs.setString(key, value) }

    /** The Filters sheet's "Clear all": every choice that hides series back to All (the sort stays). */
    fun clearFilters() { select(Filter.ALL); select(Origin.Filter.ALL) }

    /** The choices in effect that hide series: the Filters count and the removable chips. */
    val active: List<LibraryFilter.Active> get() = LibraryFilter.active(filter, origin)

    /** The tab in effect: a remembered category deleted elsewhere is All (null until the lists say). */
    fun tab(lists: List<ReadingList>): Categories.Tab? = Categories.Tab.from(tabKey, lists)

    /**
     * Mark as read / unread for the selection: the covers change at once
     * (and back on Undo or a refusal); the library is fetched again once
     * the server has it.
     */
    fun markRead(read: Boolean) {
        selection.markRead(read) { ids, value ->
            val before = novels.filter { it.id in ids }.associateBy { it.id }
            novels = novels.map { if (it.id in ids) Categories.marked(it, value) else it }
            // Undo: these series as they were (whatever else changed since stays).
            return@markRead { novels = novels.map { before[it.id] ?: it } }
        }
    }

    /** Books appears only when the library has a book; Comics when the server knows comics (or the library has one). */
    val shelves: List<Shelf> get() = LibraryFilter.shelves(novels, comicsOffered)

    /** The shelf shown: a remembered Books shelf with no books left falls back to Novels (the choice is kept). */
    val shelf: Shelf get() = LibraryFilter.effectiveShelf(shelfChoice, novels, comicsOffered)
    val onShelf: List<NovelSummary> get() = LibraryFilter.shelf(novels, shelf)

    /**
     * Offered only when some series in the loaded library has an origin (an
     * older server sends none), and never on Books (books have no origin).
     */
    val originOffered: Boolean get() = shelf != Shelf.BOOKS && Origin.offered(novels)
    val origin: Origin.Filter get() = if (originOffered) Origin.effective(originChoice, novels) else Origin.Filter.ALL
    fun visible(list: ReadingList?): List<NovelSummary> = LibraryFilter.apply(onShelf, filter, sort, search, list, origin)

    /** The grid's tiles: [visible] with book series (Books) and collections (Comics) as one tile each ([BookSeries.libraryTiles]). */
    fun tiles(visible: List<NovelSummary>): List<BookSeries.Tile<NovelSummary>> =
        BookSeries.libraryTiles(visible, shelf, search, filter, origin, selecting = selection.active)
    fun count(filter: Filter, list: ReadingList?) = LibraryFilter.count(onShelf, list, filter, origin)
    fun count(origin: Origin.Filter, list: ReadingList?) = LibraryFilter.count(onShelf, list, filter, origin)
    fun count(shelf: Shelf, list: ReadingList?) = ReadingLists.filter(LibraryFilter.shelf(novels, shelf), list).size

    fun refreshIfStale() {
        val stale = System.currentTimeMillis() - loadedAt > 60_000
        if (stale || loadedRevision != app.readStateRevision.value) load()
    }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        if (novels.isEmpty()) {
            // Show the saved copy straight away while the network request runs.
            app.cached(OfflineStore.Key.novels)?.let { novels = it; fromCache = true }
        }
        loadedRevision = app.readStateRevision.value
        // Lists come with the library refresh (and are saved for offline with it).
        val lists = launch { app.lists.refresh() }
        val result = app.load(OfflineStore.Key.novels) { it.novels() }
        result.value?.let { novels = it; loaded = true }
        // A series gone from the library is no longer selected.
        result.value?.let { fresh -> selection.retain(fresh.map { it.id }) }
        if (!result.fromCache && result.value != null) loadedAt = System.currentTimeMillis()
        failure = if (novels.isEmpty() && result.value == null) result.error?.userMessage ?: "Couldn't load the library." else null
        if (failure == null) loaded = true
        fromCache = result.fromCache || (result.error != null && novels.isNotEmpty())
        retry.ended(result.error)
        lists.join()
        refreshing = false
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun LibraryScreen(nav: NavController) {
    val app = LocalApp.current
    val model = viewModel { LibraryViewModel(app) }
    val revision by app.readStateRevision.collectAsStateWithLifecycle()
    LaunchedEffect(revision) { model.refreshIfStale() }
    ReloadWhenServerAnswers(model.retry, model.fromCache, showingError = model.failure != null) { model.load() }
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val wide = isWide()
    var overflow by remember { mutableStateOf(false) }
    var filtersSheet by rememberSaveable { mutableStateOf(false) }
    val listsOffered by app.listsOffered.collectAsStateWithLifecycle()
    val seriesAuthorsOffered by app.seriesAuthorsOffered.collectAsStateWithLifecycle()
    val listsState by app.lists.state.collectAsStateWithLifecycle()
    val listsLoaded by app.lists.loaded.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val meta by app.serverMeta.collectAsStateWithLifecycle()
    val bookUploadsOffered = meta?.bookUploads != null
    val context = LocalContext.current
    // "Upload a book": the chosen ePubs go to the share sheet's upload flow (ShareEpubActivity).
    val pickBooks = rememberLauncherForActivityResult(ActivityResultContracts.OpenMultipleDocuments()) { uris ->
        if (uris.isNotEmpty()) context.startActivity(ShareEpubActivity.uploadIntent(context, uris))
    }
    val selection = model.selection
    SelectionEffects(selection, snackbar)
    val longPress = rememberLongPress(selection::longPress)
    // Without categories on the server (or the chosen one deleted elsewhere): all series.
    val tab = if (listsOffered) model.tab(listsState.lists) ?: Categories.Tab.All else Categories.Tab.All
    val list = Categories.asList(tab, listsState.lists, model.novels)
    LaunchedEffect(listsLoaded, tab, model.tabKey) {
        if (listsLoaded && listsOffered && model.tab(listsState.lists) == null) model.select(Categories.Tab.All)
    }
    val visible = model.visible(list)
    val tiles = model.tiles(visible)

    Scaffold(
        snackbarHost = { SnackbarHost(snackbar) },
        topBar = {
            if (selection.active) {
                val chosen = model.novels.filter { it.id in selection.selection }
                SelectionTopBar(
                    count = selection.selection.count,
                    allSelected = selection.selection.allSelected(visible.map { it.id }),
                    onClose = selection::exit,
                    onSelectAll = { selection.selectAll(visible.map { it.id }) },
                    categorise = if (listsOffered) ({ selection.openCategories() }) else null,
                    markRead = model::markRead,
                    // Started from "Select" with nothing chosen yet: nothing to act on.
                    download = { selection.download(chosen) }.takeIf { chosen.isNotEmpty() },
                    removeDownload = { selection.removeDownloads(chosen.map { it.id }) }.takeIf { chosen.isNotEmpty() },
                    enabled = !selection.working && chosen.isNotEmpty(),
                )
                return@Scaffold
            }
            TopAppBar(
                title = { Text("Library") },
                actions = {
                    IconButton(onClick = { nav.navigate(HighlightsRoute()) }) {
                        Icon(Icons.Outlined.FormatQuote, contentDescription = "Highlights")
                    }
                    Box {
                        IconButton(onClick = { overflow = true }) { Icon(Icons.Outlined.MoreVert, contentDescription = "More") }
                        DropdownMenu(expanded = overflow, onDismissRequest = { overflow = false }) {
                            // Selection without the long-press: on, nothing chosen yet.
                            DropdownMenuItem(text = { Text("Select") }, onClick = { overflow = false; selection.start() })
                            // Book series are the Books shelf's; only on servers with the list (meta `series_authors`).
                            if (model.shelf == Shelf.BOOKS && seriesAuthorsOffered) {
                                DropdownMenuItem(text = { Text("Series by author") }, onClick = { overflow = false; nav.navigate(SeriesByAuthorRoute) })
                            }
                            if (listsOffered) {
                                DropdownMenuItem(text = { Text("Manage categories") }, onClick = { overflow = false; nav.navigate(CategoriesRoute) })
                            }
                            // Only on servers that take book uploads (meta `book_uploads`).
                            if (bookUploadsOffered) {
                                DropdownMenuItem(text = { Text("Upload a book") }, onClick = { overflow = false; pickBooks.launch(ShareEpubActivity.PICKER_TYPES) })
                            }
                        }
                    }
                },
            )
        },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            val shelves = model.shelves
            val shelfTabs: @Composable () -> Unit = {
                shelves.forEach { shelf ->
                    Tab(
                        selected = model.shelf == shelf,
                        onClick = { model.select(shelf) },
                        unselectedContentColor = MaterialTheme.colorScheme.onSurfaceVariant,
                        text = { Text(if (model.novels.isEmpty()) shelf.title else "${shelf.title} (${model.count(shelf, list)})", maxLines = 1) },
                    )
                }
            }
            val shelfIndex = shelves.indexOf(model.shelf).coerceAtLeast(0)
            // Four shelves (Comics and Books both offered) don't fit a phone's width with counts: they scroll.
            if (shelves.size > 3) {
                PrimaryScrollableTabRow(selectedTabIndex = shelfIndex, edgePadding = 0.dp) { shelfTabs() }
            } else {
                PrimaryTabRow(selectedTabIndex = shelfIndex) { shelfTabs() }
            }
            // The category tabs (Mihon style): All · each category in the reader's order · Uncategorised.
            if (listsOffered && listsState.lists.isNotEmpty()) {
                val tabs = Categories.tabs(listsState.lists)
                PrimaryScrollableTabRow(
                    selectedTabIndex = tabs.indexOfFirst { it.key == tab.key }.coerceAtLeast(0),
                    edgePadding = 16.dp,
                    divider = {},
                ) {
                    tabs.forEach { option ->
                        val count = if (model.novels.isEmpty()) null else model.count(model.shelf, Categories.asList(option, listsState.lists, model.novels))
                        Tab(
                            selected = option.key == tab.key,
                            onClick = { model.select(option) },
                            unselectedContentColor = MaterialTheme.colorScheme.onSurfaceVariant,
                            text = { Text(Categories.title(option) + (count?.let { " ($it)" } ?: ""), maxLines = 1, overflow = TextOverflow.Ellipsis) },
                        )
                    }
                }
            }
            // Search, and every other filter and the sort behind one "Filters" (the medium and category tabs stay).
            val active = model.active
            Row(
                Modifier.fillMaxWidth().padding(start = 16.dp, end = 12.dp, top = 4.dp, bottom = 4.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                SearchPill(model.search, onChange = { model.search = it }, Modifier.weight(1f))
                Spacer(Modifier.width(8.dp))
                FilterChip(
                    selected = active.isNotEmpty(),
                    onClick = { filtersSheet = true },
                    label = { Text(LibraryFilter.filtersLabel(active.size), maxLines = 1) },
                    leadingIcon = { Icon(Icons.Outlined.FilterList, contentDescription = null, modifier = Modifier.size(18.dp)) },
                    modifier = Modifier.semantics {
                        contentDescription = if (active.isEmpty()) "Filters and sort" else "Filters and sort, ${active.size} on"
                    },
                )
            }
            // Only with something chosen: one row of the choices, each removed with a tap.
            if (active.isNotEmpty()) {
                LazyRow(
                    contentPadding = PaddingValues(horizontal = 16.dp),
                    horizontalArrangement = Arrangement.spacedBy(8.dp),
                ) {
                    items(active, key = { it.label }) { choice ->
                        InputChip(
                            selected = true,
                            onClick = {
                                when (choice) {
                                    is LibraryFilter.Active.Status -> model.select(Filter.ALL)
                                    is LibraryFilter.Active.FromOrigin -> model.select(Origin.Filter.ALL)
                                }
                            },
                            label = { Text(choice.label, maxLines = 1) },
                            trailingIcon = { Icon(Icons.Outlined.Clear, contentDescription = null, modifier = Modifier.size(18.dp)) },
                            modifier = Modifier.semantics { contentDescription = "${choice.label}. Remove filter" },
                        )
                    }
                }
            }
            PullToRefreshBox(
                isRefreshing = model.refreshing,
                onRefresh = { model.load(pull = true) },
                modifier = Modifier.fillMaxSize(),
            ) {
                val offline = SavedCopy.showsOfflinePill(model.fromCache, model.retry.fetchFailed, reachable)
                val rows = rememberLazyGridState()
                KeepPillInView(offline, rows)
                LazyVerticalGrid(
                    state = rows,
                    columns = GridCells.Adaptive(if (wide) 150.dp else 104.dp),
                    // Little above the first covers: the search row already spaces them from the tabs.
                    contentPadding = PaddingValues(start = if (wide) 24.dp else 16.dp, end = if (wide) 24.dp else 16.dp, top = 4.dp, bottom = 12.dp),
                    horizontalArrangement = Arrangement.spacedBy(if (wide) 22.dp else 14.dp),
                    verticalArrangement = Arrangement.spacedBy(20.dp),
                    modifier = Modifier.fillMaxSize(),
                ) {
                    val full: (androidx.compose.foundation.lazy.grid.LazyGridItemSpanScope.() -> GridItemSpan) = { GridItemSpan(maxLineSpan) }
                    if (offline) {
                        item(span = full) { Box(contentAlignment = Alignment.Center) { OfflinePill() } }
                    }
                    val collections = model.shelf == Shelf.COMICS
                    when {
                        model.novels.isEmpty() && model.failure != null -> item(span = full) {
                            LoadFailed("Library unavailable", model.failure.orEmpty()) { model.load() }
                        }
                        model.novels.isEmpty() && !model.loaded -> item(span = full) { CenteredProgress() }
                        visible.isEmpty() -> item(span = full) { LibraryEmpty(model, list) }
                        else -> items(tiles, key = { tile ->
                            when (tile) {
                                is BookSeries.Tile.Single -> tile.item.id
                                is BookSeries.Tile.Group -> if (collections) "collection:${tile.key}" else "book-series:${tile.key}"
                            }
                        }) { tile ->
                            when (tile) {
                                is BookSeries.Tile.Single -> {
                                    val novel = tile.item
                                    LibraryCell(
                                        novel,
                                        selected = novel.id in selection.selection,
                                        onLongClick = { longPress(novel.id) },
                                    ) { if (!selection.tap(novel.id)) nav.navigate(NovelRoute(novel.id)) }
                                }
                                // Comics of one collection: its page is made from the library itself, never `GET /series`.
                                is BookSeries.Tile.Group -> if (collections) BookSeriesTile(
                                    tile.name,
                                    tile.items.first().coverUrl,
                                    seriesCount(tile.items.size),
                                    BookSeries.readProgress(tile.items),
                                    // Selects every comic of it; the grid then shows them one by one.
                                    onLongClick = { selection.longPressAll(tile.items.map { it.id }) },
                                    openLabel = "Open collection",
                                    selectLabel = "Select its series",
                                ) {
                                    app.collectionLibrary = AppModel.ShownLibrary(model.novels, model.fromCache)
                                    nav.navigate(CollectionRoute(tile.name))
                                } else BookSeriesTile(
                                    tile.name,
                                    tile.items.first().coverUrl,
                                    BookSeries.count(tile.items.size, "book"),
                                    BookSeries.readProgress(tile.items),
                                    // Selects every book of it; the grid then shows them one by one.
                                    onLongClick = { selection.longPressAll(tile.items.map { it.id }) },
                                ) {
                                    app.bookSeriesSeeds[tile.key] = tile.items to emptyList()
                                    nav.navigate(BookSeriesRoute(tile.name))
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    selection.categoriesFor?.let { ids ->
        SetCategoriesSheet(
            ids,
            onDismiss = { selection.categoriesFor = null },
            onDone = { failure ->
                selection.categoriesFor = null
                selection.exit()
                selection.notice = failure ?: "Categories saved."
            },
        )
    }

    if (filtersSheet) {
        FiltersSheet(model, list, onDismiss = { filtersSheet = false })
    }
}

@Composable
private fun LibraryEmpty(model: LibraryViewModel, list: ReadingList?) {
    val listReason = list?.let { ReadingLists.emptyReason(it, model.novels, model.onShelf) }
    when {
        model.search.isNotBlank() -> EmptyState(
            "No results",
            if (model.filter == Filter.ALL && model.origin == Origin.Filter.ALL) {
                "Nothing on this shelf matches “${model.search}”."
            } else {
                // A series may match the search but not the filters: say which ones are on.
                "Nothing on this shelf matches “${model.search}” with “${filters(model)}”."
            },
            Icons.Outlined.Search,
        )
        list != null && list.id == Categories.UNCATEGORISED_ID && listReason == ReadingLists.Empty.NoSeries -> EmptyState(
            "Everything has a category",
            "Every series in your library is in at least one category.",
            Icons.AutoMirrored.Outlined.Label,
        )
        list != null && listReason == ReadingLists.Empty.NoSeries -> EmptyState(
            "“${list.name}” is empty",
            when {
                list.isWantToRead -> "Open a series and tap the bookmark at the top, or long-press series under All and choose Set categories."
                list.isFavourites -> "Open a series and tap the heart at the top, or long-press series under All and choose Set categories."
                else -> "Long-press series under All and choose Set categories to put them here."
            },
            Icons.AutoMirrored.Outlined.Label,
        )
        list != null && listReason is ReadingLists.Empty.OtherShelf -> EmptyState(
            "No ${model.shelf.noun} in “${list.name}”",
            "Its ${seriesCount(listReason.count)} ${if (listReason.count == 1) "is" else "are"} on ${otherShelves(model, list)}.",
            Icons.AutoMirrored.Outlined.Label,
        )
        model.onShelf.isEmpty() -> EmptyState(
            "No ${model.shelf.noun} yet",
            "Add series on your Novarr server and they'll show up here.",
            Icons.Outlined.CollectionsBookmark,
        )
        list != null -> EmptyState("Nothing here", "Nothing in “${list.name}” matches “${filters(model)}”.", Icons.Outlined.FilterList)
        else -> EmptyState("Nothing here", "Nothing matches “${filters(model)}”.", Icons.Outlined.FilterList)
    }
}

/** "the Manga tab", or "the Manga and Books tabs": the other shelves holding [list]'s series. */
private fun otherShelves(model: LibraryViewModel, list: ReadingList): String {
    val others = model.shelves.filter { it != model.shelf && model.count(it, list) > 0 }.map { it.title }.ifEmpty { listOf("other") }
    return if (others.size == 1) "the ${others[0]} tab" else "the ${others.dropLast(1).joinToString(", ")} and ${others.last()} tabs"
}

/** "Reading", "Korean", or "Reading · Korean": the filters in effect, for the empty state. */
private fun filters(model: LibraryViewModel): String = listOfNotNull(
    model.filter.title.takeIf { model.filter != Filter.ALL || model.origin == Origin.Filter.ALL },
    model.origin.takeIf { it != Origin.Filter.ALL }?.let { if (it == Origin.Filter.UNKNOWN) "Unknown origin" else it.title },
).joinToString(" · ")

/**
 * The search field, 48 dp high rather than a text field's 56: with the tabs
 * above it, the first covers still start in the top third of a phone.
 * [label] is what it is announced as, [placeholder] what it shows when empty.
 */
@Composable
fun SearchPill(
    value: String,
    onChange: (String) -> Unit,
    modifier: Modifier = Modifier,
    placeholder: String = "Title or author",
    label: String = "Search title or author",
) {
    val colors = MaterialTheme.colorScheme
    BasicTextField(
        value = value,
        onValueChange = onChange,
        singleLine = true,
        textStyle = MaterialTheme.typography.bodyLarge.copy(color = colors.onSurface),
        cursorBrush = SolidColor(colors.primary),
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
        modifier = modifier.height(48.dp).semantics { contentDescription = label },
        decorationBox = { field ->
            Row(
                Modifier.fillMaxSize().border(1.dp, colors.outline, CircleShape).padding(start = 14.dp, end = 4.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                Icon(Icons.Outlined.Search, contentDescription = null, tint = colors.onSurfaceVariant)
                Spacer(Modifier.width(10.dp))
                Box(Modifier.weight(1f)) {
                    if (value.isEmpty()) {
                        // The field itself is announced as [label].
                        Text(
                            placeholder,
                            style = MaterialTheme.typography.bodyLarge,
                            color = colors.onSurfaceVariant,
                            maxLines = 1,
                            overflow = TextOverflow.Ellipsis,
                            modifier = Modifier.clearAndSetSemantics {},
                        )
                    }
                    field()
                }
                if (value.isNotEmpty()) {
                    IconButton(onClick = { onChange("") }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear search") }
                } else {
                    Spacer(Modifier.width(10.dp))
                }
            }
        },
    )
}

/**
 * Library's filters and sort in one sheet: the status, the origin (when
 * offered) and the order. A choice applies at once; "Clear all" puts the
 * filters back to All (the order stays: it hides nothing).
 */
@OptIn(ExperimentalMaterial3Api::class, ExperimentalLayoutApi::class)
@Composable
private fun FiltersSheet(model: LibraryViewModel, list: ReadingList?, onDismiss: () -> Unit) {
    NovarrBottomSheet(onDismissRequest = onDismiss, skipPartiallyExpanded = true) {
        Column(
            Modifier
                .readableWidth(640.dp)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 20.dp)
                .padding(bottom = 16.dp)
                .navigationBarsPadding(),
            verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text("Filters", style = MaterialTheme.typography.titleLarge, modifier = Modifier.weight(1f).semantics { heading() })
                TextButton(onClick = model::clearFilters, enabled = model.active.isNotEmpty()) { Text("Clear all") }
            }
            SheetGroup("Status") {
                Filter.entries.forEach { filter ->
                    FilterChip(
                        selected = model.filter == filter,
                        onClick = { model.select(filter) },
                        label = { Text(if (model.novels.isEmpty()) filter.title else "${filter.title} ${model.count(filter, list)}") },
                    )
                }
            }
            if (model.originOffered) {
                SheetGroup("Origin") {
                    Origin.Filter.entries.forEach { option ->
                        FilterChip(
                            selected = model.origin == option,
                            onClick = { model.select(option) },
                            label = { Text("${option.title} ${model.count(option, list)}") },
                        )
                    }
                }
            }
            SheetGroup("Sort by") {
                Sort.entries.forEach { sort ->
                    FilterChip(
                        selected = model.sort == sort,
                        onClick = { model.select(sort) },
                        label = { Text(sort.title) },
                    )
                }
            }
            Button(onClick = onDismiss, modifier = Modifier.fillMaxWidth().padding(top = 8.dp)) { Text("Done") }
        }
    }
}

/** A titled group of single-choice chips in the Filters sheet. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun SheetGroup(title: String, chips: @Composable () -> Unit) {
    Column {
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.padding(top = 8.dp, bottom = 4.dp).semantics { heading() },
        )
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) { chips() }
    }
}

/**
 * A series in a grid (Library, a category, Want to read). With
 * [onLongClick] it takes part in a multi-select: a long-press starts it and
 * [selected] marks the cover. [title]: a shorter name to show under the
 * cover; the series is still read out by its full name.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun LibraryCell(
    novel: NovelSummary,
    selected: Boolean = false,
    onLongClick: (() -> Unit)? = null,
    caption: String = novel.caption,
    title: String = novel.name,
    onClick: () -> Unit,
) {
    Column(
        Modifier
            .then(
                if (onLongClick != null) {
                    Modifier.combinedClickable(role = Role.Button, onClick = onClick, onLongClick = onLongClick, onLongClickLabel = "Select")
                } else {
                    Modifier.clickable(role = Role.Button, onClick = onClick)
                },
            )
            .semantics(mergeDescendants = true) { if (onLongClick != null) stateDescription = if (selected) "Selected" else "" },
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Box {
            Cover(novel.coverUrl, novel.name) {
                if (novel.chaptersRead > 0 && !novel.finished) {
                    Box(Modifier.align(Alignment.BottomCenter).padding(6.dp)) {
                        ProgressLine(novel.readFraction, color = Color.White, track = Color.Black.copy(alpha = 0.35f))
                    }
                }
                val unread = Categories.unread(novel)
                if (novel.chaptersRead > 0 && unread > 0) {
                    // Started series: how many chapters are left (Mihon's unread badge); new ones in the accent colour.
                    Surface(
                        shape = RoundedCornerShape(6.dp),
                        color = if (novel.chaptersNew > 0) MaterialTheme.colorScheme.primary else Color.Black.copy(alpha = 0.65f),
                        contentColor = if (novel.chaptersNew > 0) MaterialTheme.colorScheme.onPrimary else Color.White,
                        modifier = Modifier.align(Alignment.TopEnd).padding(5.dp),
                    ) {
                        Text(if (unread > 999) "999+" else unread.toString(), style = MaterialTheme.typography.labelSmall, modifier = Modifier.padding(horizontal = 5.dp, vertical = 1.dp))
                    }
                } else if (novel.chaptersNew > 0) {
                    Surface(
                        shape = CircleShape,
                        color = MaterialTheme.colorScheme.primary,
                        border = androidx.compose.foundation.BorderStroke(1.5.dp, Color.White),
                        modifier = Modifier.align(Alignment.TopEnd).padding(6.dp).size(12.dp),
                    ) {}
                }
            }
            SelectedMark(selected)
            // On the cover, so it never adds a line under it: bottom-right, clear of the progress line,
            // the new-chapters dot (top-right) and a placeholder's title (top-left) and mark (bottom-left).
            // Outside Cover, whose semantics are cleared, so the tile still reads "Korean" etc.
            OriginBadge(novel, Modifier.align(Alignment.BottomEnd).padding(end = 6.dp, bottom = 16.dp), onCover = true)
        }
        Text(
            title,
            style = MaterialTheme.typography.labelLarge,
            maxLines = 2,
            overflow = TextOverflow.Ellipsis,
            // As text, not a content description: that would replace the caption in the merged tile.
            modifier = if (title == novel.name) Modifier else Modifier.clearAndSetSemantics { text = AnnotatedString(novel.name) },
        )
        Text(
            caption,
            style = MaterialTheme.typography.labelSmall,
            color = if (novel.chaptersNew > 0) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}
