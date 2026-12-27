package au.com.atomicinsights.novarr.ui.library

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyGridItemSpanScope
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.CollectionsBookmark
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.SavedCopy
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.KeepPillInView
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.lists.LibraryNovels

/**
 * A comic collection's page data: the library list, as the Library showed it
 * (after a restart, the saved copy). Opening it asks the server nothing; the
 * library is fetched again when something was read or changed since, or on a pull.
 */
class CollectionViewModel(private val app: AppModel) : ViewModel() {
    val library = LibraryNovels(app, app.collectionLibrary)
    var refreshing by mutableStateOf(false)
        private set
    private var loadedRevision = app.readStateRevision.value

    init {
        app.collectionLibrary = null
    }

    /** On open and when coming back: fetches only when the read state or the library changed since the last load. */
    fun refreshIfChanged() = load(fetch = loadedRevision != app.readStateRevision.value)

    fun load(fetch: Boolean, pull: Boolean = false) = viewModelScope.launch {
        if (pull) refreshing = true
        if (fetch) loadedRevision = app.readStateRevision.value
        library.load(fetch)
        refreshing = false
    }
}

/**
 * A comic collection ("Buffy the Vampire Slayer"): the library's comics the
 * owner put in it, in collection order, as the Library's own covers, titled
 * without the collection's name ([BookSeries.collectionTitle]). Each opens its series. Selecting several is done in the Library (long-press the
 * collection's tile).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun CollectionScreen(nav: NavController, name: String) {
    val app = LocalApp.current
    val model = viewModel { CollectionViewModel(app) }
    val library = model.library
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val revision by app.readStateRevision.collectAsStateWithLifecycle()
    LaunchedEffect(revision) { model.refreshIfChanged() }
    ReloadWhenServerAnswers(library.retry, library.fromCache, showingError = library.failure != null) { model.load(fetch = true) }
    val members = remember(library.novels, name) { BookSeries.collectionMembers(library.novels.values, name) }
    val wide = isWide()

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(BookSeries.display(name) ?: "Collection", maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
            )
        },
    ) { padding ->
        PullToRefreshBox(
            isRefreshing = model.refreshing,
            onRefresh = { model.load(fetch = true, pull = true) },
            modifier = Modifier.fillMaxSize().padding(padding),
        ) {
            val offline = SavedCopy.showsOfflinePill(library.fromCache, library.retry.fetchFailed, reachable)
            val rows = rememberLazyGridState()
            KeepPillInView(offline, rows)
            LazyVerticalGrid(
                state = rows,
                columns = GridCells.Adaptive(if (wide) 150.dp else 104.dp),
                contentPadding = PaddingValues(horizontal = if (wide) 24.dp else 16.dp, vertical = 12.dp),
                horizontalArrangement = Arrangement.spacedBy(if (wide) 22.dp else 14.dp),
                verticalArrangement = Arrangement.spacedBy(20.dp),
                modifier = Modifier.fillMaxSize(),
            ) {
                val full: LazyGridItemSpanScope.() -> GridItemSpan = { GridItemSpan(maxLineSpan) }
                if (offline) item(span = full) { Box(contentAlignment = Alignment.Center) { OfflinePill() } }
                when {
                    !library.loaded && library.failure == null -> item(span = full) { CenteredProgress() }
                    !library.loaded -> item(span = full) {
                        LoadFailed("Collection unavailable", library.failure.orEmpty()) { model.load(fetch = true) }
                    }
                    // Renamed or emptied on the website since.
                    members.isEmpty() -> item(span = full) {
                        EmptyState("Nothing in this collection", "Its series may have been moved or removed.", Icons.Outlined.CollectionsBookmark)
                    }
                    else -> items(members, key = { it.id }) { novel ->
                        LibraryCell(novel, title = BookSeries.collectionTitle(novel.name, name)) { nav.navigate(NovelRoute(novel.id)) }
                    }
                }
            }
        }
    }
}
