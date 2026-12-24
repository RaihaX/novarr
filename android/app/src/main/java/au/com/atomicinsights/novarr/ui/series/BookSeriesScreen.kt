package au.com.atomicinsights.novarr.ui.series

import au.com.atomicinsights.novarr.domain.TitleClamp
import au.com.atomicinsights.novarr.ui.components.CatalogueLinksLine
import au.com.atomicinsights.novarr.ui.components.ClampedTitle
import androidx.compose.foundation.BorderStroke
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
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.Headphones
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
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
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.ViewModel
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import au.com.atomicinsights.novarr.ui.components.LanguageBadge
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.ui.AuthorRoute
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.PlayerRoute
import au.com.atomicinsights.novarr.ui.RequestsRoute
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import au.com.atomicinsights.novarr.ui.theme.LocalEink

/**
 * A book series' page. It opens at once with the members the app already has
 * (the tile's, else the saved library and Listen lists), then asks the server
 * (`GET /series`) for the whole series and shows that instead. A 404 (no such
 * series, or a server from before the route) or any other refusal keeps the
 * local members without a word; only a network failure says so, quietly.
 */
class BookSeriesViewModel(private val app: AppModel, val name: String) : ViewModel() {
    private val key = BookSeries.key(name)

    var page by mutableStateOf(seedPage())
        private set

    /** The server's picture is shown (fresh or saved), not just the local members. */
    var full by mutableStateOf(false)
        private set

    /** The last load couldn't reach the server. */
    var offline by mutableStateOf(false)
        private set

    /** What [full] shows is the saved copy (the server couldn't be reached). */
    var fromCache by mutableStateOf(false)
        private set

    /** Loads again when the server answers after a failed fetch. */
    val retry = SavedCopyRetry(app.serverAnswered)
    var refreshing by mutableStateOf(false)
        private set

    /** The tile's members, handed over by the screen that opened this one. */
    private fun seedPage(): BookSeries.Page {
        val seed = key?.let { app.bookSeriesSeeds[it] }
        return BookSeries.localPage(name, seed?.first.orEmpty(), seed?.second.orEmpty())
    }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        if (!full) {
            // Fill in from the saved lists too (a restart loses the hand-over; Listen's tile knows no books).
            val seed = key?.let { app.bookSeriesSeeds[it] }
            val novels = seed?.first.orEmpty() + app.cached(OfflineStore.Key.novels).orEmpty()
            val audiobooks = seed?.second.orEmpty() + app.cached(OfflineStore.Key.audiobooks)?.audiobooks.orEmpty()
            val local = BookSeries.localPage(name, novels, audiobooks)
            if (!full) page = local
        }
        val result = app.load(OfflineStore.Key.bookSeries(name)) { it.bookSeries(name) }
        result.value?.let { detail ->
            val server = BookSeries.page(detail, name)
            // An answer without entries keeps the members shown under the server's header.
            page = if (server.rows.isEmpty()) server.copy(rows = page.rows, inLibrary = maxOf(server.inLibrary, page.rows.size)) else server
            full = true
        }
        fromCache = result.fromCache
        retry.fetchFailed = result.error != null
        offline = result.error?.isConnectivity == true
        refreshing = false
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun BookSeriesScreen(nav: NavController, name: String) {
    val app = LocalApp.current
    val model = viewModel { BookSeriesViewModel(app, name) }
    val requestsOffered by app.requestsOffered.collectAsStateWithLifecycle()
    val readRevision by app.readStateRevision.collectAsStateWithLifecycle()
    // On open, and when coming back from reading one of its books.
    LaunchedEffect(readRevision) { model.load() }
    // While either "Offline" line below shows.
    ReloadWhenServerAnswers(model.retry, model.offline && (model.fromCache || !model.full)) { model.load() }
    val page = model.page
    val wide = isWide()

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(page.name, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
            )
        },
    ) { padding ->
        PullToRefreshBox(
            isRefreshing = model.refreshing,
            onRefresh = { model.load(pull = true) },
            modifier = Modifier.fillMaxSize().padding(padding),
        ) {
            LazyColumn(
                contentPadding = PaddingValues(horizontal = if (wide) 24.dp else 16.dp, vertical = 12.dp),
                modifier = Modifier.fillMaxSize(),
            ) {
                item(key = "header") { BookSeriesHeader(page, onAuthor = authorOpener(nav), Modifier.readableWidth()) }
                when {
                    model.full && model.fromCache && model.offline -> item(key = "offline") {
                        Box(Modifier.fillMaxWidth().padding(top = 12.dp), contentAlignment = Alignment.Center) { OfflinePill() }
                    }
                    // Only the members this device has: no banner, just a line when the network failed.
                    !model.full && model.offline -> item(key = "offline") {
                        Text(
                            "Offline · showing the books on this device",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            modifier = Modifier.readableWidth().padding(top = 12.dp),
                        )
                    }
                }
                itemsIndexed(page.rows, key = { index, row -> "${index}:${row.novelId}:${row.title}" }) { index, row ->
                    Column(Modifier.readableWidth()) {
                        if (index > 0) HorizontalDivider()
                        BookSeriesRow(
                            row,
                            seriesAuthor = page.author,
                            requestsOffered = requestsOffered,
                            onOpen = {
                                when {
                                    row.novelId != null -> nav.navigate(NovelRoute(row.novelId))
                                    row.audiobooks.isNotEmpty() -> nav.navigate(PlayerRoute(row.audiobooks.first().audiobookId))
                                }
                            },
                            onListen = { nav.navigate(PlayerRoute(it)) },
                            onRequest = { query -> nav.navigate(RequestsRoute(query = query)) },
                        )
                    }
                }
            }
        }
    }
}

@Composable
private fun BookSeriesHeader(page: BookSeries.Page, onAuthor: ((String) -> Unit)?, modifier: Modifier = Modifier) {
    var expanded by rememberSaveable { mutableStateOf(false) }
    var overflows by rememberSaveable { mutableStateOf(false) }
    Column(verticalArrangement = Arrangement.spacedBy(8.dp), modifier = modifier.padding(top = 8.dp, bottom = 12.dp)) {
        ClampedTitle(page.name, lines = TitleClamp.SERIES_LINES, style = MaterialTheme.typography.headlineSmall)
        page.author?.let { AuthorLine(it, onAuthor) }
        // "4 books · Complete · 3 in your library": each part only when known.
        val facts = listOfNotNull(
            page.booksCount?.let { BookSeries.count(it, "book") },
            page.completed?.let { if (it) "Complete" else "Ongoing" },
            page.inLibrary.takeIf { it > 0 }?.let { "$it in your library" },
        )
        if (facts.isNotEmpty()) {
            Text(facts.joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        page.description?.let { about ->
            Column {
                Text(
                    about,
                    style = MaterialTheme.typography.bodyMedium.copy(fontFamily = BrandFonts.Literata),
                    maxLines = if (expanded) Int.MAX_VALUE else 4,
                    overflow = TextOverflow.Ellipsis,
                    onTextLayout = { if (!expanded) overflows = it.hasVisualOverflow },
                )
                // Only when there is more to show (or to fold away again).
                if (overflows || expanded) {
                    TextButton(onClick = { expanded = !expanded }, contentPadding = PaddingValues(0.dp)) { Text(if (expanded) "Less" else "More") }
                }
            }
        }
        CatalogueLinksLine(page.catalogueLinks)
    }
}

/**
 * Leads to the author's page, for [AuthorLine]; null on a server without it
 * (meta `series_authors`). Several people ("Ada Wren, Bo Lark") go whole:
 * the server tells them apart.
 */
@Composable
internal fun authorOpener(nav: NavController): ((String) -> Unit)? {
    val offered by LocalApp.current.seriesAuthorsOffered.collectAsStateWithLifecycle()
    return if (offered) { author -> nav.navigate(AuthorRoute(author)) } else null
}

/** The author under a title: a link to their page with [onOpen], else plain text. */
@Composable
internal fun AuthorLine(author: String, onOpen: ((String) -> Unit)?) {
    if (onOpen == null) {
        Text(author, style = MaterialTheme.typography.titleSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
    } else {
        Text(
            author,
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier
                .clickable(role = Role.Button, onClickLabel = "Show the author's page") { onOpen(author) }
                .padding(vertical = 4.dp),
        )
    }
}

/**
 * One book of the series: its number, cover, title, the author when not the
 * series', the year. In the library: the row opens it, with a Listen button
 * per audiobook. Missing: muted, with Request (when the server takes requests).
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun BookSeriesRow(
    row: BookSeries.Row,
    seriesAuthor: String?,
    requestsOffered: Boolean,
    onOpen: () -> Unit,
    onListen: (Int) -> Unit,
    onRequest: (String) -> Unit,
) {
    val eink = LocalEink.current
    val muted = !row.inLibrary
    val position = BookSeries.position(row.position)
    Row(
        Modifier
            .fillMaxWidth()
            .then(if (row.inLibrary) Modifier.clickable(onClickLabel = "Open", onClick = onOpen) else Modifier)
            .heightIn(min = 72.dp)
            .padding(vertical = 10.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Text(
            position.orEmpty(),
            style = MaterialTheme.typography.titleMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.End,
            maxLines = 1,
            modifier = Modifier.width(32.dp).semantics { contentDescription = position?.let { "Book $it" } ?: "" },
        )
        // Missing books are faded; e-ink has no greys to fade to, so the "Not in your library" line says it.
        Cover(row.coverUrl, row.title, Modifier.width(56.dp).then(if (muted && !eink) Modifier.alpha(0.5f) else Modifier))
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text(
                row.title,
                style = MaterialTheme.typography.titleSmall,
                color = if (muted) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
            val details = listOfNotNull(
                row.author?.takeIf { BookSeries.showsAuthor(row, seriesAuthor) },
                row.year?.toString(),
            )
            if (details.isNotEmpty()) {
                Text(details.joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
            if (muted) {
                Text("Not in your library", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            val request = row.requestQuery?.takeIf { muted && requestsOffered }
            if (row.audiobooks.isNotEmpty() || request != null) {
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(4.dp), modifier = Modifier.padding(top = 4.dp)) {
                    row.audiobooks.forEachIndexed { index, listen ->
                        // One audiobook: "Listen"; several (a collection recorded story by story): each by its title.
                        val label = if (row.audiobooks.size == 1) "Listen" else listen.title ?: "Part ${index + 1}"
                        SeriesButton(label, outlined = eink, icon = true) { onListen(listen.audiobookId) }
                        // An audiobook not in the library's language: its language beside its button.
                        LanguageBadge(listen.foreignLanguage, Modifier.align(Alignment.CenterVertically))
                    }
                    request?.let { query -> SeriesButton("Request", outlined = true) { onRequest(query) } }
                }
            }
        }
    }
}

/** A compact button: tonal, or outlined (always on e-ink, where a tint would be a grey smudge). [spoken]: its label read out, when [label] alone doesn't say which book. */
@Composable
internal fun SeriesButton(
    label: String,
    outlined: Boolean,
    icon: Boolean = false,
    enabled: Boolean = true,
    spoken: String? = null,
    onClick: () -> Unit,
) {
    val named = if (spoken != null) Modifier.semantics { contentDescription = spoken } else Modifier
    val padding = PaddingValues(horizontal = 14.dp, vertical = 6.dp)
    val content: @Composable () -> Unit = {
        if (icon) {
            Icon(Icons.Outlined.Headphones, contentDescription = null, modifier = Modifier.padding(end = 6.dp).width(18.dp))
        }
        Text(label, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
    if (outlined) {
        OutlinedButton(
            onClick = onClick,
            enabled = enabled,
            contentPadding = padding,
            border = BorderStroke(1.dp, MaterialTheme.colorScheme.outline),
            modifier = named.heightIn(min = ButtonDefaults.MinHeight),
        ) { content() }
    } else {
        FilledTonalButton(onClick = onClick, enabled = enabled, contentPadding = padding, modifier = named) { content() }
    }
}
