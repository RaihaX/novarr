package au.com.atomicinsights.novarr.ui.audiobooks

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyGridItemSpanScope
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.FilterList
import androidx.compose.material.icons.outlined.Headphones
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material.icons.outlined.Upload
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.AudiobooksPage
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.AudiobookFilter
import au.com.atomicinsights.novarr.domain.AudiobookMark
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.LibraryFilter
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.OwnerWording
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.domain.SavedCopy
import au.com.atomicinsights.novarr.ui.AudiobookMatchRoute
import au.com.atomicinsights.novarr.ui.AudiobookUploadRoute
import au.com.atomicinsights.novarr.ui.BookSeriesRoute
import au.com.atomicinsights.novarr.ui.PlayerRoute
import au.com.atomicinsights.novarr.ui.components.ActiveFilterChips
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.FiltersChip
import au.com.atomicinsights.novarr.ui.components.FiltersSheetFrame
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.SheetChoices
import au.com.atomicinsights.novarr.ui.components.SheetGenres
import au.com.atomicinsights.novarr.ui.components.SheetPicker
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.lists.SelectionEffects
import au.com.atomicinsights.novarr.ui.lists.SelectionTopBar
import au.com.atomicinsights.novarr.ui.lists.SeriesSelection
import au.com.atomicinsights.novarr.ui.lists.SetCategoriesSheet
import au.com.atomicinsights.novarr.ui.lists.rememberLongPress
import au.com.atomicinsights.novarr.ui.series.BookSeriesTile
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.runtime.remember
import androidx.lifecycle.compose.collectAsStateWithLifecycle

/** Every audiobook (paged, searchable) and "Continue listening"; the first page is saved for offline. */
class AudiobooksViewModel(private val app: AppModel) : ViewModel() {
    var items by mutableStateOf<List<AudiobookSummary>>(emptyList())
        private set
    var continueItems by mutableStateOf<List<AudiobookSummary>>(emptyList())
        private set
    var loaded by mutableStateOf(false)
        private set
    var hasMore by mutableStateOf(false)
        private set
    var loadingMore by mutableStateOf(false)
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
        private set
    private var page = 1
    private var searchJob: Job? = null

    /**
     * Every audiobook seen in the whole list (never only a search's answer):
     * what the Filters sheet offers is worked out from these, so searching
     * doesn't take a chosen filter away.
     */
    var known by mutableStateOf<List<AudiobookSummary>>(emptyList())
        private set

    /** The whole list was loaded to its end at least once, so a genre or narrator [known] lacks is on no audiobook. */
    var knowsAll by mutableStateOf(false)
        private set

    /** What is chosen in the Filters sheet, remembered; [AudiobookFilter.effective] says what is in effect. */
    var choices by mutableStateOf(AudiobookFilter.Choices())
        private set

    private var filtersOpen = false
    private var moreJob: Job? = null

    /** Counts the times the list started again from its first page: a later page of an earlier list is dropped. */
    private var listing = 0

    init {
        viewModelScope.launch {
            choices = AudiobookFilter.Choices.decoded(app.prefs.string("listen.choices"))
            loadRest()
        }
    }

    fun choose(change: (AudiobookFilter.Choices) -> AudiobookFilter.Choices) {
        choices = change(choices)
        viewModelScope.launch { app.prefs.setString("listen.choices", choices.encoded()) }
        loadRest()
    }

    /** The Filters sheet opened or closed: its options and counts are about the whole list. */
    fun filtersShown(open: Boolean) {
        filtersOpen = open
        loadRest()
    }

    /** The filters look at what is loaded, and the list comes a page at a time: with one chosen (or the sheet open) every page is needed. */
    private val needsAll: Boolean get() = filtersOpen || choices != AudiobookFilter.Choices()

    private fun loadRest() { if (needsAll) loadMore() }

    /** Long-press multi-select over audiobook ids; categories and read marks go to each one's book (novel_id). */
    val selection = SeriesSelection(app, viewModelScope)

    /** The selected audiobooks (those still listed). */
    fun chosen(): List<AudiobookSummary> = items.filter { it.id in selection.selection }

    /** Their books: what categories and read marks apply to (an audiobook without a matched book has none). */
    fun chosenBooks(): List<Int> = chosen().mapNotNull { it.novelId }.distinct()

    /**
     * Audiobooks of one book series are one tile, unless a search or a filter
     * ([filtered]) is on (it may match only some of them) or a multi-select
     * is (audiobooks are selected one by one). Only what is loaded so far is grouped: a later
     * page can add to a tile.
     */
    fun groupsBookSeries(filtered: Boolean): Boolean = search.isBlank() && !filtered && !selection.active

    /** The grid's tiles: [shown] grouped by book series when [groupsBookSeries], else one per audiobook. */
    fun tiles(shown: List<AudiobookSummary>, filtered: Boolean): List<BookSeries.Tile<AudiobookSummary>> =
        if (groupsBookSeries(filtered)) BookSeries.audiobooks(shown) else shown.map { BookSeries.Tile.Single(it) }

    /** How many selected audiobooks have no book, so they are left out of categories and marks. */
    fun unmatched(): Int = chosen().count { it.novelId == null }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        val query = search.trim()
        if (!loaded && query.isEmpty()) {
            app.cached(OfflineStore.Key.audiobooks)?.let { show(it); fromCache = true }
            app.cached(OfflineStore.Key.continueListening)?.let { continueItems = it }
        }
        if (query.isEmpty()) {
            val result = app.load(OfflineStore.Key.audiobooks) { it.audiobooks(page = 1) }
            result.value?.let { show(it) }
            fromCache = result.fromCache || (result.error != null && loaded)
            retry.ended(result.error)
            failure = if (!loaded) result.error?.userMessage ?: "Couldn't load audiobooks." else null
            app.load(OfflineStore.Key.continueListening) { it.continueListening() }.value?.let { continueItems = it }
        } else {
            val session = app.active
            try {
                session?.client?.audiobooks(page = 1, search = query)?.let { show(it, query) }
                failure = null
                fromCache = false
                retry.ended(null)
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = au.com.atomicinsights.novarr.api.ApiError.from(e)
                failure = error.userMessage
                retry.ended(error)
            }
        }
        refreshing = false
        loadRest()
    }

    /** The first page of a list: of every audiobook, or of a [search]'s answer. */
    private fun show(result: AudiobooksPage, search: String? = null) {
        listing++
        items = result.audiobooks
        hasMore = result.hasMore
        page = result.page.coerceAtLeast(1)
        loaded = true
        listed = search
        if (search == null) learn(result)
    }

    /** What [items] is a search for; null for the whole list. The field can already say more than was searched. */
    private var listed: String? = null

    /** Adds a page of the whole list to [known]; complete, it is [items] exactly (audiobooks gone from the server go). */
    private fun learn(page: AudiobooksPage) {
        known = if (page.hasMore) (items + known).distinctBy { it.id } else items
        if (!page.hasMore) knowsAll = true
    }

    /** The next page, or every page left while a filter needs them ([needsAll]). A failure ends it ("Show more" stays). */
    fun loadMore() {
        if (moreJob?.isActive == true || !hasMore) return
        loadingMore = true
        moreJob = viewModelScope.launch {
            try {
                do { val went = loadNextPage() } while (went && hasMore && needsAll)
            } catch (e: Exception) {
                e.rethrowIfCancellation()
            }
            loadingMore = false
        }
    }

    /** False when there is no server to ask. */
    private suspend fun loadNextPage(): Boolean {
        val from = listing
        val next = app.active?.client?.audiobooks(page = page + 1, search = listed) ?: return false
        // The list started again meanwhile (a search, a refresh): this page belongs to the old one, so the new one's is next.
        if (from != listing) return if (hasMore) loadNextPage() else true
        items = (items + next.audiobooks).distinctBy { it.id }
        hasMore = next.hasMore
        page = next.page.coerceAtLeast(page + 1)
        if (listed == null) learn(next)
        return true
    }

    /** Searches as the reader types (a short pause first). */
    fun updateSearch(text: String) {
        search = text
        searchJob?.cancel()
        searchJob = viewModelScope.launch {
            delay(350)
            load()
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AudiobooksScreen(nav: NavController) {
    val app = LocalApp.current
    val model = viewModel { AudiobooksViewModel(app) }
    val wide = isWide()
    LaunchedEffect(Unit) { model.load() }
    ReloadWhenServerAnswers(model.retry, model.fromCache, showingError = !model.loaded && model.failure != null) { model.load() }
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val listsOffered by app.listsOffered.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val selection = model.selection
    SelectionEffects(selection, snackbar)
    val longPress = rememberLongPress(selection::longPress)
    // Marks made on this device (unread / finished) show at once over the server's progress.
    val marks by app.listening.marks.collectAsStateWithLifecycle()
    val marker = rememberAudiobookMarker(snackbar)
    val shownItems = AudiobookMarks.shown(model.items, marks)
    val continuing = AudiobookMarks.continuing(model.continueItems, marks)
    // The Filters sheet's choices narrow the list below; what they can be comes from every audiobook known.
    val known = remember(model.known, marks) { AudiobookMarks.shown(model.known, marks) }
    val offered = remember(known) { AudiobookFilter.offered(known) }
    val choices = AudiobookFilter.effective(model.choices, offered, partial = !model.knowsAll)
    val active = AudiobookFilter.active(choices)
    val visible = AudiobookFilter.apply(shownItems, choices)
    // Neither searched nor filtered: Continue listening and the uploads show above the list.
    val whole = model.search.isBlank() && active.isEmpty()
    var filtersSheet by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(filtersSheet) { model.filtersShown(filtersSheet) }
    LaunchedEffect(model.items) { selection.retain(model.items.map { it.id }) }
    LaunchedEffect(listsOffered) { if (listsOffered && !app.lists.loaded.value) app.lists.refresh() }
    // Back from Match to a book (opened from the selection's menu): the list again, so "Not matched" goes, and the confirmation.
    val matchOutcome by app.audiobookMatchOutcome.collectAsStateWithLifecycle()
    var matchNotice by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(matchOutcome) {
        val outcome = matchOutcome ?: return@LaunchedEffect
        app.audiobookMatchOutcome.value = null
        model.load()
        matchNotice = outcome.message.ifEmpty { null }
    }
    LaunchedEffect(matchNotice) {
        val notice = matchNotice ?: return@LaunchedEffect
        snackbar.showSnackbar(notice)
        matchNotice = null
    }

    /** Categories and marks apply to the matched books only; audiobooks without one are skipped, and the reader is told. */
    fun skippedNote(): String? = model.unmatched().takeIf { it > 0 }?.let {
        if (it == 1) "1 audiobook has no matching book, so it was left out." else "$it audiobooks have no matching book, so they were left out."
    }

    Scaffold(
        snackbarHost = { SnackbarHost(snackbar) },
        topBar = {
            if (selection.active) {
                val books = model.chosenBooks()
                // The selection's LISTENING progress (the icons above mark their books' chapters).
                val chosen = AudiobookMarks.shown(model.chosen(), marks)
                val offer = AudiobookMarks.offer(chosen.map { it.progress })
                fun markListening(mark: AudiobookMark) {
                    val targets = chosen
                        .filter { AudiobookMarks.offer(it.progress).let { o -> if (mark == AudiobookMark.Unread) o.unread else o.finished } }
                        .map { it.id to it.progress }
                    selection.exit()
                    marker.mark(targets, mark)
                }
                SelectionTopBar(
                    count = selection.selection.count,
                    allSelected = selection.selection.allSelected(visible.map { it.id }),
                    onClose = selection::exit,
                    onSelectAll = { selection.selectAll(visible.map { it.id }) },
                    // Disabled outright when none of the selection has a book.
                    categorise = if (listsOffered && books.isNotEmpty()) ({ skippedNote()?.let { selection.notice = it }; selection.openCategories(books) }) else null,
                    markRead = if (books.isNotEmpty()) ({ read -> skippedNote()?.let { selection.notice = it }; selection.markRead(read, books.toSet()) }) else null,
                    download = { selection.downloadAudiobooks(model.chosen()) },
                    removeDownload = { selection.removeAudiobookDownloads(model.chosen()) },
                    markReadLabels = "Mark book as read" to "Mark book as unread",
                    more = buildList {
                        if (offer.unread) add("Mark as unread" to { markListening(AudiobookMark.Unread) })
                        if (offer.finished) add("Mark as finished" to { markListening(AudiobookMark.Finished) })
                        // Owner, one audiobook with no book selected: match it.
                        model.chosen().singleOrNull()?.takeIf { app.isAdmin && AudiobookMatch.needsMatch(it) }?.let { one ->
                            add(AudiobookMatch.ACTION to {
                                selection.exit()
                                nav.navigate(AudiobookMatchRoute(one.id, one.title, one.authorOrNull.orEmpty(), one.durationMs))
                            })
                        }
                    },
                )
                return@Scaffold
            }
            TopAppBar(
                title = { Text("Listen") },
                actions = {
                    // Readers can upload an audiobook they have (the owner approves it).
                    IconButton(onClick = { nav.navigate(AudiobookUploadRoute()) }) {
                        Icon(Icons.Outlined.Upload, contentDescription = "Upload an audiobook")
                    }
                },
            )
        },
    ) { padding ->
        PullToRefreshBox(
            isRefreshing = model.refreshing,
            onRefresh = { model.load(pull = true) },
            modifier = Modifier.fillMaxSize().padding(padding),
        ) {
            LazyVerticalGrid(
                columns = GridCells.Adaptive(if (wide) 150.dp else 104.dp),
                contentPadding = PaddingValues(horizontal = if (wide) 24.dp else 16.dp, vertical = 12.dp),
                horizontalArrangement = Arrangement.spacedBy(if (wide) 22.dp else 14.dp),
                verticalArrangement = Arrangement.spacedBy(20.dp),
                modifier = Modifier.fillMaxSize(),
            ) {
                val full: LazyGridItemSpanScope.() -> GridItemSpan = { GridItemSpan(maxLineSpan) }
                item(span = full) {
                    Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            OutlinedTextField(
                                value = model.search,
                                onValueChange = model::updateSearch,
                                placeholder = { Text("Search audiobooks", maxLines = 1, overflow = TextOverflow.Ellipsis) },
                                leadingIcon = { Icon(Icons.Outlined.Search, contentDescription = null) },
                                trailingIcon = {
                                    if (model.search.isNotEmpty()) {
                                        IconButton(onClick = { model.updateSearch("") }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear search") }
                                    }
                                },
                                singleLine = true,
                                shape = CircleShape,
                                modifier = Modifier.weight(1f),
                            )
                            // Nothing to filter by (an empty list): no control.
                            if (offered.any) FiltersChip(active.size, "Filters") { filtersSheet = true }
                        }
                        if (active.isNotEmpty()) ActiveFilterChips(active) { choice -> model.choose { it.without(choice) } }
                    }
                }
                if (SavedCopy.showsOfflinePill(model.fromCache, model.retry.fetchFailed, reachable)) {
                    item(span = full) { Box(contentAlignment = Alignment.Center) { OfflinePill() } }
                }
                // Uploads started on this device (nothing when there are none).
                if (whole) item(span = full) { AudiobookUploadsList(inset = 0.dp) }
                if (whole && continuing.isNotEmpty()) {
                    item(span = full) {
                        Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                            Text("Continue listening", style = MaterialTheme.typography.titleLarge, modifier = Modifier.semantics { heading() })
                            ContinueListeningRow(
                                continuing,
                                wide,
                                onMark = { item, mark -> marker.mark(item.id, item.progress, mark) },
                            ) { nav.navigate(PlayerRoute(it.id)) }
                        }
                    }
                    item(span = full) {
                        Text("All audiobooks", style = MaterialTheme.typography.titleLarge, modifier = Modifier.semantics { heading() })
                    }
                }
                when {
                    !model.loaded && model.failure != null -> item(span = full) {
                        LoadFailed("Audiobooks unavailable", model.failure.orEmpty()) { model.load() }
                    }
                    !model.loaded -> item(span = full) { CenteredProgress() }
                    shownItems.isEmpty() -> item(span = full) {
                        EmptyState(
                            if (model.search.isBlank()) "No audiobooks yet" else "No audiobooks match",
                            if (model.search.isBlank()) OwnerWording.text(OwnerWording.Line.NO_AUDIOBOOKS, app.isAdmin)
                            else "Try another title, author or narrator.",
                            Icons.Outlined.Headphones,
                        )
                    }
                    else -> {
                        // While more pages load the answer may still come: only the spinner below, until they end.
                        if (visible.isEmpty() && !model.loadingMore) {
                            item(key = "nothing", span = full) {
                                val filters = active.joinToString(" · ") { it.label }
                                if (model.search.isBlank()) {
                                    EmptyState("Nothing here", "Nothing matches “$filters”.", Icons.Outlined.FilterList)
                                } else {
                                    EmptyState("No results", "Nothing matches “${model.search}” with “$filters”.", Icons.Outlined.Search)
                                }
                            }
                        }
                        items(model.tiles(visible, filtered = active.isNotEmpty()), key = { tile ->
                            when (tile) {
                                is BookSeries.Tile.Single -> tile.item.id
                                is BookSeries.Tile.Group -> "book-series:${tile.key}"
                            }
                        }) { tile ->
                            when (tile) {
                                is BookSeries.Tile.Single -> {
                                    val item = tile.item
                                    AudiobookTile(
                                        item,
                                        selected = item.id in selection.selection,
                                        onLongClick = { longPress(item.id) },
                                        notMatched = app.isAdmin && AudiobookMatch.needsMatch(item),
                                    ) {
                                        if (!selection.tap(item.id)) nav.navigate(PlayerRoute(item.id))
                                    }
                                }
                                // "3 audiobooks · 42 h 10 min", opening the series' page.
                                is BookSeries.Tile.Group -> BookSeriesTile(
                                    tile.name,
                                    tile.items.first().coverUrl,
                                    listOfNotNull(
                                        BookSeries.count(tile.items.size, "audiobook"),
                                        tile.items.sumOf { it.durationMs.coerceAtLeast(0) }.takeIf { it > 0 }?.let(ListeningSync::length),
                                    ).joinToString(" · "),
                                    BookSeries.listenProgress(tile.items),
                                    onLongClick = { selection.longPressAll(tile.items.map { it.id }) },
                                ) {
                                    app.bookSeriesSeeds[tile.key] = emptyList<au.com.atomicinsights.novarr.api.NovelSummary>() to tile.items
                                    nav.navigate(BookSeriesRoute(tile.name))
                                }
                            }
                        }
                        if (model.hasMore) {
                            // Keyed, so the message above coming and going never makes it a new row that asks again.
                            item(key = "more", span = full) {
                                LaunchedEffect(model.items.size) { model.loadMore() }
                                Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) {
                                    if (model.loadingMore) CenteredProgress() else TextButton(onClick = model::loadMore) { Text("Show more") }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
    if (filtersSheet) {
        ListenFiltersSheet(model, offered, choices, shownItems, onDismiss = { filtersSheet = false })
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
}

/**
 * Listen's filters, in the same sheet as the Library's: [choices] are those
 * in effect, [items] what is listed before them (a search's answer while
 * one is on), which the counts are of.
 */
@Composable
private fun ListenFiltersSheet(
    model: AudiobooksViewModel,
    offered: AudiobookFilter.Offered,
    choices: AudiobookFilter.Choices,
    items: List<AudiobookSummary>,
    onDismiss: () -> Unit,
) {
    fun count(choices: AudiobookFilter.Choices) = AudiobookFilter.count(items, choices)
    FiltersSheetFrame(
        canClear = AudiobookFilter.active(choices).isNotEmpty(),
        onClear = { model.choose { AudiobookFilter.Choices() } },
        onDismiss = onDismiss,
    ) {
        if (offered.progress) {
            SheetChoices("Progress", AudiobookFilter.Progress.entries, choices.progress, { it.title }, { count(choices.copy(progress = it)) }) { option ->
                model.choose { it.copy(progress = option) }
            }
        }
        if (offered.fiction) {
            SheetChoices("Fiction or non-fiction", LibraryFilter.Fiction.entries, choices.fiction, { it.title }, { count(choices.copy(fiction = it)) }) { option ->
                model.choose { it.copy(fiction = option) }
            }
        }
        if (offered.length) {
            SheetChoices("Length", AudiobookFilter.Length.entries, choices.length, { it.title }, { count(choices.copy(length = it)) }) { option ->
                model.choose { it.copy(length = option) }
            }
        }
        if (offered.narrators.isNotEmpty()) {
            SheetPicker("Narrator", offered.narrators, choices.narrator) { name -> model.choose { it.copy(narrator = name) } }
        }
        if (offered.genres.isNotEmpty()) {
            SheetGenres(
                offered.genres,
                choices.genres,
                count = { genre -> count(if (genre in choices.genres) choices else choices.toggled(genre)) },
                onToggle = { genre -> model.choose { it.toggled(genre) } },
            )
        }
    }
}
