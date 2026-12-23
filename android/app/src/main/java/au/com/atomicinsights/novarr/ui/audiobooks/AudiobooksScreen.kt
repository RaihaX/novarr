package au.com.atomicinsights.novarr.ui.audiobooks

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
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
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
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
import au.com.atomicinsights.novarr.domain.AudiobookMark
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.OwnerWording
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.domain.SavedCopy
import au.com.atomicinsights.novarr.ui.AudiobookMatchRoute
import au.com.atomicinsights.novarr.ui.AudiobookUploadRoute
import au.com.atomicinsights.novarr.ui.BookSeriesRoute
import au.com.atomicinsights.novarr.ui.PlayerRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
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

    /** Long-press multi-select over audiobook ids; categories and read marks go to each one's book (novel_id). */
    val selection = SeriesSelection(app, viewModelScope)

    /** The selected audiobooks (those still listed). */
    fun chosen(): List<AudiobookSummary> = items.filter { it.id in selection.selection }

    /** Their books: what categories and read marks apply to (an audiobook without a matched book has none). */
    fun chosenBooks(): List<Int> = chosen().mapNotNull { it.novelId }.distinct()

    /**
     * Audiobooks of one book series are one tile, unless a search is on (it
     * may match only some of them) or a multi-select is (audiobooks are
     * selected one by one). Only what is loaded so far is grouped: a later
     * page can add to a tile.
     */
    val groupsBookSeries: Boolean get() = search.isBlank() && !selection.active

    /** The grid's tiles: [shown] grouped by book series when [groupsBookSeries], else one per audiobook. */
    fun tiles(shown: List<AudiobookSummary>): List<BookSeries.Tile<AudiobookSummary>> =
        if (groupsBookSeries) BookSeries.audiobooks(shown) else shown.map { BookSeries.Tile.Single(it) }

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
            result.value?.let(::show)
            fromCache = result.fromCache || (result.error != null && loaded)
            retry.ended(result.error)
            failure = if (!loaded) result.error?.userMessage ?: "Couldn't load audiobooks." else null
            app.load(OfflineStore.Key.continueListening) { it.continueListening() }.value?.let { continueItems = it }
        } else {
            val session = app.active
            try {
                session?.client?.audiobooks(page = 1, search = query)?.let(::show)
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
    }

    private fun show(result: AudiobooksPage) {
        items = result.audiobooks
        hasMore = result.hasMore
        page = result.page.coerceAtLeast(1)
        loaded = true
    }

    fun loadMore() {
        if (loadingMore || !hasMore) return
        loadingMore = true
        viewModelScope.launch {
            try {
                val next = app.active?.client?.audiobooks(page = page + 1, search = search.trim().ifEmpty { null })
                if (next != null) {
                    items = (items + next.audiobooks).distinctBy { it.id }
                    hasMore = next.hasMore
                    page = next.page.coerceAtLeast(page + 1)
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
            }
            loadingMore = false
        }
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
                    allSelected = selection.selection.allSelected(model.items.map { it.id }),
                    onClose = selection::exit,
                    onSelectAll = { selection.selectAll(model.items.map { it.id }) },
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
                    OutlinedTextField(
                        value = model.search,
                        onValueChange = model::updateSearch,
                        placeholder = { Text("Search audiobooks") },
                        leadingIcon = { Icon(Icons.Outlined.Search, contentDescription = null) },
                        trailingIcon = {
                            if (model.search.isNotEmpty()) {
                                IconButton(onClick = { model.updateSearch("") }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear search") }
                            }
                        },
                        singleLine = true,
                        shape = CircleShape,
                        modifier = Modifier.fillMaxWidth(),
                    )
                }
                if (SavedCopy.showsOfflinePill(model.fromCache, model.retry.fetchFailed, reachable)) {
                    item(span = full) { Box(contentAlignment = Alignment.Center) { OfflinePill() } }
                }
                // Uploads started on this device (nothing when there are none).
                if (model.search.isBlank()) item(span = full) { AudiobookUploadsList(inset = 0.dp) }
                if (model.search.isBlank() && continuing.isNotEmpty()) {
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
                        items(model.tiles(shownItems), key = { tile ->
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
                            item(span = full) {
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
