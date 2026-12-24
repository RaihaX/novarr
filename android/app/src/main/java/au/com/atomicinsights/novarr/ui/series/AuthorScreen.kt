package au.com.atomicinsights.novarr.ui.series

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.CollectionsBookmark
import androidx.compose.material.icons.outlined.KeyboardArrowDown
import androidx.compose.material.icons.outlined.KeyboardArrowUp
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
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
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.CoroutineDispatcher
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AuthorCatalogueAnswer
import au.com.atomicinsights.novarr.api.WantedAnswer
import au.com.atomicinsights.novarr.api.WantedSeriesAnswer
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.Loaded
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.AuthorPage
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.ui.AuthorRoute
import au.com.atomicinsights.novarr.ui.BookSeriesRoute
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.RequestsRoute
import au.com.atomicinsights.novarr.ui.SeriesByAuthorRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.KeepPillInView
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.openInBrowser
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.theme.LocalEink

/** What [AuthorViewModel] uses of the app; tests have their own. */
interface AuthorSource {
    val serverAnswered: StateFlow<Int>

    /** There is a server to send an Add to. */
    val connected: Boolean
    suspend fun cached(author: String): AuthorCatalogueAnswer?
    suspend fun load(author: String): Loaded<AuthorCatalogueAnswer>
    suspend fun removeCached(author: String)
    suspend fun addWanted(title: String, author: String, coverUrl: String?): WantedAnswer
    suspend fun addWantedSeries(author: String, hardcoverId: Int): WantedSeriesAnswer
    fun noteSuccess()
    fun noteFailure(error: ApiError)
}

private class AppAuthorSource(private val app: AppModel) : AuthorSource {
    private val client get() = app.active?.client ?: throw ApiError.InvalidServerUrl
    override val serverAnswered get() = app.serverAnswered
    override val connected get() = app.active != null
    override suspend fun cached(author: String) = app.cached(OfflineStore.Key.authorCatalogue(author))
    override suspend fun load(author: String) = app.load(OfflineStore.Key.authorCatalogue(author)) { it.authorCatalogue(author) }
    override suspend fun removeCached(author: String) = app.removeCached(OfflineStore.Key.authorCatalogue(author))
    override suspend fun addWanted(title: String, author: String, coverUrl: String?) = client.addWanted(title, author, coverUrl)
    override suspend fun addWantedSeries(author: String, hardcoverId: Int) = client.addWantedSeries(author, hardcoverId)
    override fun noteSuccess() = app.noteSuccess()
    override fun noteFailure(error: ApiError) = app.noteFailure(error)
}

/**
 * An author's page (`GET /authors/catalogue`): the first person of [author]
 * the library has works of. The saved copy shows at once while the server is
 * asked. The owner's Add and Add all need the server: they are never queued.
 * The page is built on [background].
 */
class AuthorViewModel(
    private val app: AuthorSource,
    private val author: String,
    private val background: CoroutineDispatcher = Dispatchers.Default,
) : ViewModel() {
    /** Null until there is something to show. */
    var page by mutableStateOf<AuthorPage.Page?>(null)
        private set

    /** Why there is nothing to show. */
    var failure by mutableStateOf<String?>(null)
        private set

    /** The library has nothing by this author: the server's words for it. */
    var unknown by mutableStateOf<String?>(null)
        private set

    /** The last load couldn't reach the server. */
    var offline by mutableStateOf(false)
        private set
    var fromCache by mutableStateOf(false)
        private set
    var refreshing by mutableStateOf(false)
        private set

    /** The series whose books show ([AuthorPage.Card.id]), and whether the minor ones do: kept here, so scrolling away keeps them. */
    var expanded by mutableStateOf(setOf<String>())
        private set
    var minorShown by mutableStateOf(false)
        private set

    /** Books being added ([AuthorPage.Entry.id]) and series being added whole ([AuthorPage.Card.id]). */
    var adding by mutableStateOf(setOf<String>())
        private set

    /** The series Add all asks about. */
    var confirming by mutableStateOf<AuthorPage.Card?>(null)

    /** A line for the snackbar; the screen clears it once shown. */
    var notice by mutableStateOf<String?>(null)

    /** Loads again when the server answers after a failed fetch. */
    val retry = SavedCopyRetry(app.serverAnswered)
    private var loadedAt = 0L

    /** How often this screen changed the wanted list: an answer asked for before the last change is not shown. */
    private var changes = 0

    /** On open and on coming back: not asked for again within a minute, unless something may have changed. */
    fun loadIfStale() {
        if (System.currentTimeMillis() - loadedAt > 60_000) load()
    }

    /** On the way to Requests: what is asked for there shows here on coming back. */
    fun leavingForRequests() {
        loadedAt = 0
    }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        if (page == null) {
            val saved = app.cached(author)?.let { prepare(it) }
            // Another load may have been quicker.
            if (saved != null && page == null) {
                page = saved
                fromCache = true
            }
        }
        var result: Loaded<AuthorCatalogueAnswer>
        var loaded: AuthorPage.Page?
        do {
            val before = changes
            result = app.load(author)
            // The saved copy is on screen already when there is one.
            loaded = result.value?.takeIf { !result.fromCache || page == null }?.let { prepare(it) }
            // Something was added meanwhile: this answer would bring its Add back.
        } while (result.error == null && changes != before)
        val error = result.error
        if (error != null && Requests.code(error) == AuthorPage.UNKNOWN_AUTHOR_CODE) {
            // Nothing by them any more: a saved copy would be of books that are gone.
            page = null
            unknown = Requests.message(error)
            app.removeCached(author)
        } else {
            loaded?.let { page = it }
            unknown = null
        }
        // While the author is being looked up, the next visit asks again.
        if (error == null && page?.state != AuthorPage.State.LOOKING) loadedAt = System.currentTimeMillis()
        fromCache = error != null && page != null
        failure = error?.takeIf { page == null && unknown == null }?.let(::message)
        offline = error?.isConnectivity == true
        retry.ended(error)
        refreshing = false
    }

    private suspend fun prepare(answer: AuthorCatalogueAnswer) = withContext(background) { AuthorPage.page(answer, author) }

    private fun message(error: ApiError) =
        if (error is ApiError.Http && error.status == 404) "This Novarr server doesn't offer authors' pages yet. Update the server to see them here."
        else error.userMessage

    fun toggleBooks(card: AuthorPage.Card) {
        expanded = if (card.id in expanded) expanded - card.id else expanded + card.id
    }

    fun toggleMinor() {
        minorShown = !minorShown
    }

    /** The owner's Add: the book onto the wanted list. */
    fun add(entry: AuthorPage.Entry) = send(entry.id) {
        val answer = app.addWanted(entry.title, entry.author, entry.coverUrl)
        app.noteSuccess()
        changes++
        page = page?.let { AuthorPage.added(it, entry.id, answer.label) }
        notice = answer.message ?: answer.label ?: AuthorPage.ON_WANTED_LIST
    }

    /** The owner's Add all, once confirmed: the series' missing books onto the wanted list. */
    fun addAll(card: AuthorPage.Card) {
        confirming = null
        val name = page?.name ?: return
        val hardcoverId = card.hardcoverId ?: return
        send(card.id) {
            val answer = try {
                app.addWantedSeries(name, hardcoverId).also { app.noteSuccess() }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                if (error is ApiError.Http && AuthorPage.isAnswer(error.status)) throw e
                // No answer, or only a gateway's: some may have been added. The reload finds out whether the server is there.
                null
            } finally {
                changes++
            }
            notice = if (answer == null) AuthorPage.ADD_ALL_NO_ANSWER else answer.message ?: "Added to the wanted list."
            // The button waits for the new figures.
            load().join()
        }
    }

    private fun send(id: String, block: suspend () -> Unit) {
        if (!app.connected || id in adding) return
        adding = adding + id
        viewModelScope.launch {
            try {
                block()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val error = ApiError.from(e)
                app.noteFailure(error)
                notice = Requests.message(error)
                // The book arrived, or the author became uncertain, since the page was loaded: show it so.
                when (Requests.code(error)) {
                    AuthorPage.IN_LIBRARY_CODE, AuthorPage.AUTHOR_UNCERTAIN_CODE -> load()
                }
            } finally {
                adding = adding - id
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AuthorScreen(nav: NavController, author: String) {
    val app = LocalApp.current
    val model = viewModel { AuthorViewModel(AppAuthorSource(app), author) }
    val requestsOffered by app.requestsOffered.collectAsStateWithLifecycle()
    LaunchedEffect(Unit) { model.loadIfStale() }
    val offline = model.fromCache && model.offline
    ReloadWhenServerAnswers(model.retry, offline, showingError = model.failure != null) { model.load() }
    val snackbar = remember { SnackbarHostState() }
    LaunchedEffect(model.notice) {
        model.notice?.let { snackbar.showSnackbar(it) }
        model.notice = null
    }
    val page = model.page
    val edge = if (isWide()) 24.dp else 16.dp
    val list = rememberLazyListState()
    KeepPillInView(offline, list)

    fun findInRequests(entry: AuthorPage.Entry) {
        model.leavingForRequests()
        nav.navigate(RequestsRoute(query = AuthorPage.query(entry)))
    }

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(page?.name ?: author, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
                actions = {
                    TextButton(onClick = { nav.navigate(SeriesByAuthorRoute) }) { Text("All authors") }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        val rows = remember(page, model.expanded, model.minorShown) {
            page?.let { AuthorPage.rows(it, model.expanded, model.minorShown) }.orEmpty()
        }
        PullToRefreshBox(
            isRefreshing = model.refreshing,
            onRefresh = { model.load(pull = true) },
            modifier = Modifier.fillMaxSize().padding(padding),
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
                val unknown = model.unknown
                when {
                    page != null -> {
                        item(key = "header") {
                            AuthorHeader(page, Modifier.readableWidth(), onAuthor = { nav.navigate(AuthorRoute(it)) })
                        }
                        items(rows, key = { it.id }, contentType = { it::class }) { row ->
                            Column(Modifier.readableWidth()) {
                                when (row) {
                                    is AuthorPage.Row.Heading -> SectionHeading(row.text)
                                    is AuthorPage.Row.Library -> {
                                        if (!row.first) HorizontalDivider()
                                        LibraryCard(row.held) { nav.navigate(BookSeriesRoute(row.held.series.name)) }
                                    }
                                    is AuthorPage.Row.Series -> {
                                        if (!row.first) HorizontalDivider()
                                        CatalogueCard(row.card, page.canAdd)
                                    }
                                    is AuthorPage.Row.Books -> Fold("Books", row.expanded, spoken = "Books of ${row.card.name}") { model.toggleBooks(row.card) }
                                    is AuthorPage.Row.Book -> BookRow(
                                        row.entry,
                                        AuthorPage.offer(row.entry, page.canAdd, requestsOffered),
                                        adding = row.entry.id in model.adding || row.card.id in model.adding,
                                        onOpen = row.entry.novelId?.takeIf { row.entry.inLibrary }?.let { id -> { nav.navigate(NovelRoute(id)) } },
                                        onOpenSet = row.entry.inSet?.novelId?.let { id -> { nav.navigate(NovelRoute(id)) } },
                                        onAdd = { model.add(row.entry) },
                                        onFind = { findInRequests(row.entry) },
                                    )
                                    is AuthorPage.Row.AddAll -> {
                                        val adding = row.card.id in model.adding
                                        val label = AuthorPage.addAllLabel(row.card)
                                        Box(Modifier.padding(top = 4.dp, bottom = 12.dp)) {
                                            SeriesButton(
                                                if (adding) "Adding…" else label,
                                                outlined = true,
                                                enabled = !adding,
                                                spoken = "$label: ${row.card.name}".takeUnless { adding },
                                            ) { model.confirming = row.card }
                                        }
                                    }
                                    is AuthorPage.Row.AddAllOff -> Text(
                                        AuthorPage.ADD_ALL_OFF,
                                        style = MaterialTheme.typography.bodySmall,
                                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                                        modifier = Modifier.padding(top = 4.dp, bottom = 12.dp),
                                    )
                                    is AuthorPage.Row.Minor -> {
                                        HorizontalDivider(Modifier.padding(top = 12.dp))
                                        Fold(AuthorPage.minorLabel(row.count), row.expanded) { model.toggleMinor() }
                                    }
                                }
                            }
                        }
                    }
                    unknown != null -> item(key = "unknown") { EmptyState(unknown, null, Icons.Outlined.CollectionsBookmark) }
                    model.failure != null -> item(key = "failed") {
                        LoadFailed("Couldn't load this author", model.failure.orEmpty()) { model.load() }
                    }
                    else -> item(key = "loading") { CenteredProgress() }
                }
            }
        }
    }

    model.confirming?.let { card ->
        AlertDialog(
            onDismissRequest = { model.confirming = null },
            title = { Text(AuthorPage.ADD_ALL_TITLE) },
            text = { Text(AuthorPage.addAllText(card, page?.addAllNote)) },
            confirmButton = { TextButton(onClick = { model.addAll(card) }) { Text("Add all") } },
            dismissButton = { TextButton(onClick = { model.confirming = null }) { Text("Cancel") } },
        )
    }
}

/** The totals, the field's other people, and where Hardcover's list comes from (or why there is none). */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun AuthorHeader(page: AuthorPage.Page, modifier: Modifier = Modifier, onAuthor: (String) -> Unit) {
    val context = LocalContext.current
    val muted = MaterialTheme.colorScheme.onSurfaceVariant
    Column(modifier.padding(top = 4.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Text(AuthorPage.totals(page), style = MaterialTheme.typography.bodySmall, color = muted)
        if (page.also.isNotEmpty()) {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                Text("Also named:", style = MaterialTheme.typography.bodyMedium, color = muted, modifier = Modifier.padding(vertical = 8.dp))
                page.also.forEach { name ->
                    Text(
                        name,
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.primary,
                        modifier = Modifier
                            .clickable(role = Role.Button, onClickLabel = "Show the author's page") { onAuthor(name) }
                            .padding(vertical = 8.dp),
                    )
                }
            }
        }
        AuthorPage.stateNote(page)?.let { note ->
            val url = page.catalogueUrl?.takeIf { page.state == AuthorPage.State.FOUND }
            Text(
                if (url != null) "$note ↗" else note,
                style = MaterialTheme.typography.bodySmall,
                color = if (url != null) MaterialTheme.colorScheme.primary else muted,
                modifier = (if (url != null) Modifier.clickable(role = Role.Button) { openInBrowser(context, url) } else Modifier)
                    .padding(vertical = 4.dp)
                    .semantics { contentDescription = if (url != null) "$note, opens in your browser" else note },
            )
        }
        AuthorPage.uncertainNote(page)?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = muted) }
    }
}

@Composable
private fun SectionHeading(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.titleMedium,
        modifier = Modifier.padding(top = 20.dp, bottom = 4.dp).semantics { heading() },
    )
}

/** A row that folds what is under it away. [spoken]: [label] read out, when it alone doesn't say of what. */
@Composable
private fun Fold(label: String, expanded: Boolean, spoken: String = label, onToggle: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClickLabel = if (expanded) "Collapse" else "Expand", onClick = onToggle)
            .heightIn(min = 48.dp)
            .semantics { stateDescription = if (expanded) "Expanded" else "Collapsed" },
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(8.dp),
    ) {
        Text(
            label,
            style = MaterialTheme.typography.labelLarge,
            modifier = Modifier.weight(1f, fill = false).semantics { contentDescription = spoken },
        )
        Icon(
            if (expanded) Icons.Outlined.KeyboardArrowUp else Icons.Outlined.KeyboardArrowDown,
            contentDescription = null,
            tint = MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
}

/** A series' cover beside its name, [line] and description. */
@Composable
private fun SeriesCard(name: String, coverUrl: String?, description: String?, modifier: Modifier = Modifier, line: @Composable () -> Unit) {
    Row(modifier.fillMaxWidth().padding(vertical = 10.dp), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        Cover(coverUrl, name, Modifier.width(56.dp))
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(name, style = MaterialTheme.typography.titleSmall, maxLines = 2, overflow = TextOverflow.Ellipsis)
            line()
            description?.let {
                Text(
                    it,
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    maxLines = 3,
                    overflow = TextOverflow.Ellipsis,
                )
            }
        }
    }
}

/** One of the library's series; it opens the series' page. */
@Composable
private fun LibraryCard(held: AuthorPage.Held, onOpen: () -> Unit) {
    SeriesCard(
        held.series.name,
        held.coverUrl,
        held.description,
        Modifier.clickable(role = Role.Button, onClickLabel = "Open", onClick = onOpen),
    ) {
        Text(
            AuthorPage.libraryLine(held),
            style = MaterialTheme.typography.bodySmall,
            // All of it in the library stands out, as in the Series by author list.
            color = if (held.series.complete) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.semantics { contentDescription = AuthorPage.spokenLibraryLine(held) },
        )
    }
}

/** A series Hardcover lists; its books and Add all are rows of their own under it. */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun CatalogueCard(card: AuthorPage.Card, canAdd: Boolean) {
    val context = LocalContext.current
    val style = MaterialTheme.typography.bodySmall
    SeriesCard(card.name, card.coverUrl, card.description) {
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(
                AuthorPage.moreLine(card, canAdd),
                style = style,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(vertical = 4.dp).semantics { contentDescription = AuthorPage.spokenMoreLine(card, canAdd) },
            )
            card.url?.let { url ->
                Text(
                    "Hardcover ↗",
                    style = style,
                    color = MaterialTheme.colorScheme.primary,
                    modifier = Modifier
                        .clickable { openInBrowser(context, url) }
                        .padding(vertical = 4.dp)
                        .semantics { contentDescription = "${card.name} on Hardcover, opens in your browser" },
                )
            }
        }
    }
}

/**
 * A book of a series: its number, title, year and the set that holds it
 * ([onOpenSet] opens that), and at the end what [offer] says. The owner's
 * two buttons go under the title on a phone, where they would leave it no
 * room.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun BookRow(
    entry: AuthorPage.Entry,
    offer: AuthorPage.Offer,
    adding: Boolean,
    onOpen: (() -> Unit)?,
    onOpenSet: (() -> Unit)?,
    onAdd: () -> Unit,
    onFind: () -> Unit,
) {
    val eink = LocalEink.current
    val wide = isWide()
    val muted = MaterialTheme.colorScheme.onSurfaceVariant
    val addAndSearch: @Composable () -> Unit = {
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            SeriesButton(if (adding) "Adding…" else "Add", outlined = eink, enabled = !adding, spoken = if (adding) "Adding ${entry.title}" else "Add ${entry.title} to the wanted list", onClick = onAdd)
            SeriesButton("Search", outlined = true, spoken = "Search for ${entry.title}", onClick = onFind)
        }
    }
    Row(
        Modifier
            .fillMaxWidth()
            .then(if (onOpen != null) Modifier.clickable(role = Role.Button, onClickLabel = "Open", onClick = onOpen) else Modifier)
            .heightIn(min = 48.dp)
            .padding(vertical = 6.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(
            entry.number.orEmpty(),
            style = MaterialTheme.typography.bodyMedium,
            color = muted,
            textAlign = TextAlign.End,
            maxLines = 1,
            modifier = Modifier.width(32.dp).semantics { contentDescription = entry.number?.let { "Book $it" }.orEmpty() },
        )
        Column(Modifier.weight(1f)) {
            Text(entry.title, style = MaterialTheme.typography.bodyMedium)
            entry.year?.let { Text(it.toString(), style = MaterialTheme.typography.labelSmall, color = muted) }
            AuthorPage.setNote(entry)?.let { note ->
                Text(
                    note,
                    style = MaterialTheme.typography.labelSmall,
                    color = if (onOpenSet != null) MaterialTheme.colorScheme.primary else muted,
                    modifier = if (onOpenSet != null) {
                        Modifier.clickable(role = Role.Button, onClickLabel = "Open", onClick = onOpenSet).padding(vertical = 4.dp)
                    } else {
                        Modifier
                    },
                )
            }
            if (offer is AuthorPage.Offer.Add && !wide) addAndSearch()
        }
        when (offer) {
            is AuthorPage.Offer.Said -> Text(
                offer.text,
                style = MaterialTheme.typography.labelSmall,
                color = muted,
                textAlign = TextAlign.End,
                modifier = Modifier.widthIn(max = 120.dp),
            )
            AuthorPage.Offer.Add -> if (wide) addAndSearch()
            AuthorPage.Offer.Request -> SeriesButton("Request", outlined = true, spoken = "Request ${entry.title}", onClick = onFind)
            AuthorPage.Offer.Nothing -> Unit
        }
    }
}
