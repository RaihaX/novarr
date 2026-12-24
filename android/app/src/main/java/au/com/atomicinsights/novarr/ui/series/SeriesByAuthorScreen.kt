package au.com.atomicinsights.novarr.ui.series

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.outlined.CollectionsBookmark
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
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
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.SeriesByAuthorAnswer
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.SeriesByAuthor
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.ui.AuthorRoute
import au.com.atomicinsights.novarr.ui.BookSeriesRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.KeepPillInView
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.library.SearchPill

/**
 * Every book series under its authors (`GET /series/authors`). The saved
 * copy shows at once while the server is asked.
 */
class SeriesByAuthorViewModel(private val app: AppModel) : ViewModel() {
    /** Null until there is something to show. */
    var page by mutableStateOf<SeriesByAuthor.Page?>(null)
        private set

    /** Why there is nothing to show. */
    var failure by mutableStateOf<String?>(null)
        private set

    /** The last load couldn't reach the server. */
    var offline by mutableStateOf(false)
        private set
    var fromCache by mutableStateOf(false)
        private set
    var refreshing by mutableStateOf(false)
        private set
    var query by mutableStateOf("")

    /** Loads again when the server answers after a failed fetch. */
    val retry = SavedCopyRetry(app.serverAnswered)
    private var loadedAt = 0L

    /** On open and on coming back from a series: the whole list is not asked for again within a minute. */
    fun loadIfStale() {
        if (System.currentTimeMillis() - loadedAt > 60_000) load()
    }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        val key = OfflineStore.Key.seriesByAuthor
        if (page == null) {
            app.cached(key)?.let { page = prepare(it); fromCache = true }
        }
        val result = app.load(key) { it.seriesByAuthor() }
        // The saved copy is on screen already when there is one.
        result.value?.takeIf { !result.fromCache || page == null }?.let { page = prepare(it) }
        if (result.value != null && !result.fromCache) loadedAt = System.currentTimeMillis()
        fromCache = result.error != null && page != null
        failure = result.error?.takeIf { page == null }?.let(::message)
        offline = result.error?.isConnectivity == true
        retry.ended(result.error)
        refreshing = false
    }

    /** Folding a big library's names is kept off the main thread. */
    private suspend fun prepare(answer: SeriesByAuthorAnswer) = withContext(Dispatchers.Default) { SeriesByAuthor.page(answer) }

    private fun message(error: ApiError) =
        if (error is ApiError.Http && error.status == 404) "This Novarr server doesn't offer series by author yet. Update the server to see them here."
        else error.userMessage
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SeriesByAuthorScreen(nav: NavController) {
    val app = LocalApp.current
    val model = viewModel { SeriesByAuthorViewModel(app) }
    LaunchedEffect(Unit) { model.loadIfStale() }
    val offline = model.fromCache && model.offline
    ReloadWhenServerAnswers(model.retry, offline, showingError = model.failure != null) { model.load() }
    val page = model.page
    val edge = if (isWide()) 24.dp else 16.dp
    val list = rememberLazyListState()
    KeepPillInView(offline, list)

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text("Series by author", maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
            )
        },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            // Above the list, not in it: the find field stays in reach however far down the authors are.
            if (page != null && page.totalSeries > 0) {
                Column(
                    Modifier.readableWidth().padding(horizontal = edge).padding(top = 4.dp, bottom = 8.dp),
                    verticalArrangement = Arrangement.spacedBy(8.dp),
                ) {
                    Text(SeriesByAuthor.totals(page), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    SearchPill(
                        model.query,
                        // What is found starts at the top, wherever the list was.
                        onChange = { model.query = it; list.requestScrollToItem(0) },
                        Modifier.fillMaxWidth(),
                        placeholder = "Find an author or a series…",
                        label = "Find an author or a series",
                    )
                }
            }
            val rows = remember(page, model.query) { SeriesByAuthor.rows(SeriesByAuthor.find(page?.authors.orEmpty(), model.query)) }
            PullToRefreshBox(
                isRefreshing = model.refreshing,
                onRefresh = { model.load(pull = true) },
                modifier = Modifier.fillMaxSize(),
            ) {
                LazyColumn(
                    state = list,
                    contentPadding = PaddingValues(start = edge, end = edge, bottom = 24.dp),
                    modifier = Modifier.fillMaxSize(),
                ) {
                    if (offline) {
                        item(key = "offline") {
                            Box(Modifier.fillMaxWidth().padding(top = 8.dp), contentAlignment = Alignment.Center) { OfflinePill() }
                        }
                    }
                    when {
                        page == null && model.failure != null -> item(key = "failed") {
                            LoadFailed("Couldn't load series by author", model.failure.orEmpty()) { model.load() }
                        }
                        page == null -> item(key = "loading") { CenteredProgress() }
                        page.totalSeries == 0 -> item(key = "empty") {
                            EmptyState("No book series in your library yet.", null, Icons.Outlined.CollectionsBookmark)
                        }
                        rows.isEmpty() -> item(key = "none") {
                            Text(
                                "Nothing matches.",
                                style = MaterialTheme.typography.bodyMedium,
                                color = MaterialTheme.colorScheme.onSurfaceVariant,
                                modifier = Modifier.readableWidth().padding(vertical = 16.dp),
                            )
                        }
                        else -> items(rows, key = { it.id }, contentType = { it is SeriesByAuthor.Row.Heading }) { row ->
                            when (row) {
                                is SeriesByAuthor.Row.Heading -> AuthorHeading(row.author, Modifier.readableWidth()) {
                                    nav.navigate(AuthorRoute(row.author.name))
                                }
                                is SeriesByAuthor.Row.Line -> Column(Modifier.readableWidth()) {
                                    if (!row.first) HorizontalDivider()
                                    AuthorSeriesRow(row.series) { nav.navigate(BookSeriesRoute(row.series.name)) }
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}

/** The author's name and how many series are listed under it; it opens the author's page ("Unknown author" has none). */
@Composable
private fun AuthorHeading(author: SeriesByAuthor.Author, modifier: Modifier = Modifier, onOpen: () -> Unit) {
    Row(
        modifier
            .padding(top = 12.dp)
            .then(if (author.known) Modifier.clickable(role = Role.Button, onClickLabel = "Show the author's page", onClick = onOpen) else Modifier)
            .padding(top = 8.dp, bottom = 4.dp)
            .semantics(mergeDescendants = true) { heading() },
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(Modifier.weight(1f)) {
            Text(author.name, style = MaterialTheme.typography.titleMedium)
            Text(
                SeriesByAuthor.seriesCount(author.series.size),
                style = MaterialTheme.typography.labelMedium,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
        if (author.known) {
            Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
}

/** A series: its name and how much of it the library has. */
@Composable
private fun AuthorSeriesRow(series: SeriesByAuthor.Series, onOpen: () -> Unit) {
    Column(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClickLabel = "Open", onClick = onOpen)
            .heightIn(min = 56.dp)
            .padding(vertical = 8.dp),
        verticalArrangement = Arrangement.spacedBy(2.dp, Alignment.CenterVertically),
    ) {
        Text(series.name, style = MaterialTheme.typography.bodyLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
        Text(
            SeriesByAuthor.line(series),
            style = MaterialTheme.typography.bodySmall,
            // A complete series stands out, as on the website and in the iPhone app.
            color = if (series.complete) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.semantics { contentDescription = SeriesByAuthor.spokenLine(series) },
        )
    }
}
