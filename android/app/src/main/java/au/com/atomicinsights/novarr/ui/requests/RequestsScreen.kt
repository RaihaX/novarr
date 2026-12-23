package au.com.atomicinsights.novarr.ui.requests

import au.com.atomicinsights.novarr.ui.components.CatalogueLinksLine
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookUploadsList
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.SystemClock
import android.widget.Toast
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.material3.FilterChip
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.outlined.OpenInNew
import androidx.compose.material.icons.automirrored.outlined.PlaylistAdd
import androidx.compose.material.icons.outlined.Check
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.CloudOff
import androidx.compose.material.icons.outlined.Inbox
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material.icons.outlined.TaskAlt
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledTonalButton
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.PrimaryTabRow
import androidx.compose.material3.RadioButton
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Surface
import androidx.compose.material3.Tab
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.delay
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.RequestCandidate
import au.com.atomicinsights.novarr.api.SearchResult
import au.com.atomicinsights.novarr.domain.BookGenres
import au.com.atomicinsights.novarr.domain.Categories
import au.com.atomicinsights.novarr.domain.ComingSoon
import au.com.atomicinsights.novarr.domain.DecidedRequests
import au.com.atomicinsights.novarr.domain.DecidedRequests.ReviewList
import au.com.atomicinsights.novarr.domain.OwnerWording
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.ui.lists.AddToCategorySheet
import au.com.atomicinsights.novarr.ui.lists.SetCategoriesSheet
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.composed
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.customActions
import au.com.atomicinsights.novarr.domain.Requests.CardAction
import au.com.atomicinsights.novarr.domain.RequestFormats
import au.com.atomicinsights.novarr.domain.RequestFormats.Format
import au.com.atomicinsights.novarr.domain.Requests.Medium
import au.com.atomicinsights.novarr.domain.Requests.Section
import au.com.atomicinsights.novarr.domain.Requests.Status
import au.com.atomicinsights.novarr.domain.RetryAfter
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.PlayerRoute
import au.com.atomicinsights.novarr.ui.RequestsRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import au.com.atomicinsights.novarr.ui.theme.success

/**
 * Reader requests: search every source for a novel or manga and request it,
 * follow your requests, and (the owner, on the home network) review
 * everyone's. Only offered when the server's meta says `requests: true`.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun RequestsScreen(nav: NavController, route: RequestsRoute) {
    val app = LocalApp.current
    val model = viewModel { RequestsViewModel(app, Section.from(route.section), route.query) }
    val offered by app.requestsOffered.collectAsStateWithLifecycle()
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val feedRevision by app.requestFeed.revision.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }

    // Polling (the search, a shortlist being ranked) runs only while this screen is started.
    LifecycleStartEffect(Unit) {
        model.setVisible(true)
        app.requestsScreenVisible(true)
        onStopOrDispose {
            model.setVisible(false)
            app.requestsScreenVisible(false)
        }
    }
    // First load, and again whenever the feed brought news (a decision, a new request).
    LaunchedEffect(feedRevision) { model.loadLists() }
    LaunchedEffect(reachable) { if (reachable) model.serverIsBack() }
    LaunchedEffect(model.notice) {
        model.notice?.let { snackbar.showSnackbar(it) }
        model.notice = null
    }

    val decidesElsewhere = model.listsLoaded && Requests.decidesElsewhere(app.isAdmin, model.canDecide)
    val sections = buildList {
        add(Section.SEARCH)
        add(Section.MINE)
        if (model.canDecide || decidesElsewhere) add(Section.REVIEW)
    }
    val current = model.section.takeIf { it in sections } ?: if (model.section == Section.REVIEW && !model.listsLoaded) Section.MINE else Section.SEARCH

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text("Requests") },
                navigationIcon = {
                    if (nav.previousBackStackEntry != null) {
                        IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                    }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding)) {
            if (!offered) {
                EmptyState("Requests are off", "This server doesn't take requests right now.", Icons.Outlined.Inbox, Modifier.padding(top = 40.dp))
                return@Column
            }
            PrimaryTabRow(selectedTabIndex = sections.indexOf(current).coerceAtLeast(0)) {
                sections.forEach { section ->
                    Tab(
                        selected = current == section,
                        onClick = { model.section = section },
                        unselectedContentColor = MaterialTheme.colorScheme.onSurfaceVariant,
                        text = { Text(tabTitle(section, model)) },
                    )
                }
            }
            if (!reachable) {
                OfflinePill(Modifier.align(Alignment.CenterHorizontally).padding(top = 10.dp), text = "Offline · requests need a connection")
            }
            when (current) {
                Section.SEARCH -> SearchPart(model, reachable, nav)
                Section.MINE -> MinePart(model, reachable, nav)
                Section.REVIEW -> ReviewPart(model, reachable, decidesElsewhere, nav)
            }
        }
    }

    Sheets(model, reachable)
    Dialogs(model)
}

private fun tabTitle(section: Section, model: RequestsViewModel): String = when (section) {
    Section.SEARCH -> "Search"
    Section.MINE -> "My requests"
    Section.REVIEW -> if (model.review.isEmpty()) "To review" else "To review (${model.review.size})"
}

// Search

/** What the cards need for "Add to category": whether the server has categories, the reader's lists (badge names), and the haptic long-press. */
private class CardCategories(val offered: Boolean, val lists: List<au.com.atomicinsights.novarr.api.ReadingList>, val longPress: (() -> Unit) -> Unit)

@Composable
private fun rememberCardCategories(): CardCategories {
    val app = LocalApp.current
    val offered by app.listsOffered.collectAsStateWithLifecycle()
    val state by app.lists.state.collectAsStateWithLifecycle()
    LaunchedEffect(offered) { if (offered && !app.lists.loaded.value) app.lists.refresh() }
    val haptics = LocalHapticFeedback.current
    return CardCategories(offered, state.lists) { open ->
        haptics.performHapticFeedback(HapticFeedbackType.LongPress)
        open()
    }
}

@Composable
private fun SearchPart(model: RequestsViewModel, online: Boolean, nav: NavController) {
    val wide = isWide()
    val categories = rememberCardCategories()
    // Counts down Retry-After; re-enables the button when it has passed.
    var now by remember { mutableLongStateOf(SystemClock.elapsedRealtime()) }
    LaunchedEffect(model.blockedUntil) {
        while (model.blockedUntil != null) {
            now = SystemClock.elapsedRealtime()
            if (!model.isBlocked(now)) {
                model.unblock()
                break
            }
            delay(500)
        }
    }
    val wait = RetryAfter.remaining(model.blockedUntil, now)
    val canSearch = model.query.isNotBlank() && !model.searching && wait == 0L
    val focus = LocalFocusManager.current
    fun search() {
        // The keyboard goes so the results can be seen.
        focus.clearFocus()
        model.startSearch()
    }

    LazyColumn(
        Modifier.fillMaxSize(),
        contentPadding = PaddingValues(horizontal = if (wide) 28.dp else 16.dp, vertical = 12.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        item(key = "form") {
            Column(Modifier.readableWidth(), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                MediumSwitch(model.medium, model.mediums, Modifier.fillMaxWidth()) { model.selectMedium(it) }
                OutlinedTextField(
                    value = model.query,
                    onValueChange = { model.query = it.take(Requests.queryLimit(it)) },
                    label = { Text(if (model.medium.takesLinks) "Title, author, ISBN or link" else "Title") },
                    placeholder = { Text(Requests.placeholder(model.medium), maxLines = 2, overflow = TextOverflow.Ellipsis) },
                    leadingIcon = { Icon(Icons.Outlined.Search, contentDescription = null) },
                    trailingIcon = {
                        if (model.query.isNotEmpty()) {
                            IconButton(onClick = { model.query = "" }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear title") }
                        }
                    },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                    keyboardActions = KeyboardActions(onSearch = { if (canSearch) search() }),
                    modifier = Modifier.fillMaxWidth(),
                )
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                    Box(Modifier.weight(1f)) {
                        Requests.queryHint(model.medium, model.query)?.let {
                            Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                        }
                    }
                    Button(
                        onClick = ::search,
                        enabled = canSearch,
                        modifier = Modifier.semantics { if (wait > 0) stateDescription = "Available in $wait seconds" },
                    ) {
                        Text(if (wait > 0) "Wait ${wait}s" else "Search")
                    }
                }
            }
        }

        val search = model.search
        // The Discover shelf: first while no search is on screen, else after the results.
        val shelfFirst = search == null && !model.searching
        if (shelfFirst) {
            item(key = "shelf") { DiscoverShelf(model, online, nav, Modifier.readableWidth()) }
        }
        when {
            model.searchError != null -> item(key = "error") {
                Text(
                    model.searchError.orEmpty(),
                    color = MaterialTheme.colorScheme.error,
                    style = MaterialTheme.typography.bodyMedium,
                    modifier = Modifier.readableWidth().semantics { liveRegion = LiveRegionMode.Polite },
                )
            }
            model.searching -> item(key = "running") {
                Column(Modifier.readableWidth().semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite }, verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    LinearProgressIndicator(Modifier.fillMaxWidth())
                    Text(
                        search?.query?.let { "Searching every source for “$it”…" } ?: "Starting the search…",
                        style = MaterialTheme.typography.bodyMedium,
                    )
                    if (model.slow) {
                        Text(
                            "Some sources are slow. A search can take up to a minute and a half.",
                            style = MaterialTheme.typography.bodySmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
            }
            search?.isFailed == true -> item(key = "failed") {
                Text(
                    search.message ?: "The search failed.",
                    color = MaterialTheme.colorScheme.error,
                    modifier = Modifier.readableWidth(),
                )
            }
        }

        // A refused new search (such as "Search is busy") keeps the last results under its message.
        if (search != null && search.isDone) {
            val skippedNames = search.skippedSources.map { it.sourceName.ifBlank { it.source } }
            // With no results the empty state names the sources it missed itself.
            if (search.results.isNotEmpty()) Requests.skippedLabel(skippedNames)?.let { skipped ->
                item(key = "skipped") {
                    Text(skipped, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.readableWidth())
                }
            }
            if (search.results.isEmpty()) {
                item(key = "empty") {
                    val empty = Requests.emptySearch(search.query, skippedNames, model.isOwner)
                    Column(Modifier.readableWidth(), horizontalAlignment = Alignment.CenterHorizontally) {
                        EmptyState(empty.title, empty.body, if (empty.retry) Icons.Outlined.CloudOff else Icons.Outlined.Search)
                        if (empty.retry) {
                            // A source was missed: searching again comes first, asking anyway second.
                            Button(onClick = { model.retrySearch(search.query) }, enabled = online && !model.searching && wait == 0L) { Text("Try again") }
                            TextButton(onClick = model::openFreeText, enabled = online) { Text("Request it anyway") }
                        } else {
                            Button(onClick = model::openFreeText, enabled = online) { Text("Request it anyway") }
                        }
                    }
                }
            } else {
                items(search.results, key = { "result-${it.key}" }) { result ->
                    val action = Requests.cardAction(result, model.canJoin)
                    ResultCard(
                        result,
                        action = action,
                        secondary = RequestFormats.secondary(action, RequestFormats.audiobookAction(result, model.audiobookRequests(fromShelf = false), model.canJoin)),
                        online = online,
                        joining = result.key in model.joining,
                        asking = result.key in model.askingAudiobook,
                        mark = if (categories.offered) Categories.mark(result, categories.lists) else null,
                        onLongPress = if (categories.offered && online) ({ categories.longPress { model.openCategorySheet(result, fromShelf = false) } }) else null,
                        modifier = Modifier.readableWidth(),
                        onRequest = { model.openRequestSheet(result) },
                        onMeToo = { model.meToo(result) },
                        onOpen = { id -> nav.navigate(NovelRoute(id)) },
                        onAskAudiobook = { model.askAudiobook(result) },
                        onListen = { id -> nav.navigate(PlayerRoute(id)) },
                    )
                }
                item(key = "anyway") {
                    TextButton(onClick = model::openFreeText, enabled = online, modifier = Modifier.readableWidth()) {
                        Text("Not here? Request it anyway")
                    }
                }
            }
        }
        if (!shelfFirst) {
            item(key = "shelf") { DiscoverShelf(model, online, nav, Modifier.readableWidth()) }
        }
    }
}

/**
 * The Discover shelf: a source's charts for the picker's medium, a list
 * chip each, one horizontally scrolling row of cards to request from.
 * Offline it shows the saved first page.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun DiscoverShelf(model: RequestsViewModel, online: Boolean, nav: NavController, modifier: Modifier) {
    val categories = rememberCardCategories()
    // A medium without a shelf (Comics, or no source offers a list): nothing at all.
    if (!model.medium.hasDiscover) return
    if (model.browseLoaded && model.browseLists.isEmpty() && model.browseResults.isEmpty() && model.browseError == null) return
    Column(modifier.padding(top = 4.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            Text("Discover", style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
            model.browseSourceName?.let {
                Text("from $it", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.weight(1f, fill = false))
            }
            Spacer(Modifier.weight(1f))
            if (model.browseLoading && model.browseResults.isNotEmpty()) CircularProgressIndicator(Modifier.size(16.dp), strokeWidth = 2.dp)
        }
        if (model.genresShown) BookGenreChoice(model)
        if (model.browseLists.size > 1) {
            LazyRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                items(model.browseLists, key = { "list-${it.id}" }) { list ->
                    FilterChip(
                        selected = list.id == model.browseList,
                        onClick = { model.selectBrowseList(list.id) },
                        label = { Text(list.name.ifBlank { list.id }) },
                    )
                }
            }
        }
        model.browseHeading?.let {
            Text(it, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.semantics { heading() })
        }
        if (model.browseFromCache) {
            Text("Saved copy · ${model.browseError ?: "offline"}", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        when {
            model.browseResults.isEmpty() && (model.browseLoading || !model.browseLoaded) -> LinearProgressIndicator(Modifier.fillMaxWidth())
            model.browseResults.isEmpty() && model.browseError != null -> Row(verticalAlignment = Alignment.CenterVertically) {
                Text(model.browseError.orEmpty(), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error, modifier = Modifier.weight(1f))
                TextButton(onClick = { model.loadBrowse(model.browseList) }, enabled = online) { Text("Try again") }
            }
            model.browseResults.isEmpty() -> Text(
                "Nothing new on this list: the library has it all.",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            else -> LazyRow(horizontalArrangement = Arrangement.spacedBy(12.dp), contentPadding = PaddingValues(end = 8.dp)) {
                items(model.browseResults, key = { "browse-${it.key}" }) { result ->
                    val action = Requests.cardAction(result, model.canJoin)
                    ShelfCard(
                        result,
                        action = action,
                        secondary = RequestFormats.secondary(action, RequestFormats.audiobookAction(result, model.audiobookRequests(fromShelf = true), model.canJoin)),
                        online = online,
                        joining = result.key in model.joining,
                        asking = result.key in model.askingAudiobook,
                        mark = if (categories.offered) Categories.mark(result, categories.lists) else null,
                        onLongPress = if (categories.offered && online) ({ categories.longPress { model.openCategorySheet(result, fromShelf = true) } }) else null,
                        onRequest = { model.openRequestSheet(result, fromShelf = true) },
                        onMeToo = { model.meToo(result, fromShelf = true) },
                        onOpen = { id -> nav.navigate(NovelRoute(id)) },
                        onAskAudiobook = { model.askAudiobook(result, fromShelf = true) },
                        onListen = { id -> nav.navigate(PlayerRoute(id)) },
                    )
                }
                if (model.browseHasMore) {
                    item(key = "browse-more") {
                        Box(Modifier.width(96.dp).heightIn(min = 160.dp), contentAlignment = Alignment.Center) {
                            if (model.browseLoadingMore) CircularProgressIndicator(Modifier.size(24.dp), strokeWidth = 2.dp)
                            else TextButton(onClick = model::loadMoreBrowse, enabled = online) { Text("More") }
                        }
                    }
                }
            }
        }
    }
}

/**
 * Books only, when the server offers genres: All books · Fiction · Non-fiction,
 * then (for Fiction or Non-fiction) one scrolling row of that shelf's genres,
 * "All fiction" first. The same chips as the chart row, so it stays compact
 * (and still) on e-ink.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun BookGenreChoice(model: RequestsViewModel) {
    val genres = model.browseGenres ?: return
    val chosenShelf = BookGenres.shelf(genres, model.browseGenre)
    LazyRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        item(key = "shelf-all") {
            FilterChip(
                selected = model.browseGenre == null,
                onClick = { model.selectBrowseGenre(null) },
                label = { Text(BookGenres.ALL_BOOKS) },
            )
        }
        items(genres.shelves, key = { "shelf-${it.id}" }) { shelf ->
            FilterChip(
                selected = chosenShelf?.id == shelf.id,
                // A tap on the chosen shelf goes back to its "All …" (from one of its genres).
                onClick = { model.selectBrowseGenre(shelf.id) },
                label = { Text(shelf.name.ifBlank { shelf.id }) },
            )
        }
    }
    val shelf = chosenShelf ?: return
    LazyRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        item(key = "genre-${shelf.id}") {
            FilterChip(
                selected = model.browseGenre == shelf.id,
                onClick = { model.selectBrowseGenre(shelf.id) },
                label = { Text(BookGenres.allName(shelf)) },
            )
        }
        items(shelf.genres, key = { "genre-${it.id}" }) { genre ->
            FilterChip(
                selected = model.browseGenre == genre.id,
                onClick = { model.selectBrowseGenre(genre.id) },
                label = { Text(genre.name.ifBlank { genre.id }) },
            )
        }
    }
}

@Composable
private fun ShelfCard(
    result: SearchResult,
    action: CardAction,
    secondary: RequestFormats.Secondary?,
    online: Boolean,
    joining: Boolean,
    asking: Boolean,
    mark: Categories.Mark?,
    onLongPress: (() -> Unit)?,
    onRequest: () -> Unit,
    onMeToo: () -> Unit,
    onOpen: (Int) -> Unit,
    onAskAudiobook: () -> Unit,
    onListen: (Int) -> Unit,
) {
    Column(Modifier.width(124.dp).categoryLongPress(onLongPress), verticalArrangement = Arrangement.spacedBy(4.dp)) {
        // Put somewhere already (a category, or a request carrying one): greyed, so scrolling shows what's taken.
        Column(Modifier.semantics(mergeDescendants = true) {}.alpha(if (mark != null) TAKEN_ALPHA else 1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
            Box {
                Cover(result.coverUrl, result.title, Modifier.fillMaxWidth(), corner = 6.dp)
                mark?.let { CategoryBadge(it, Modifier.align(Alignment.BottomStart).padding(4.dp)) }
            }
            Text(result.title, style = MaterialTheme.typography.labelLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
            result.author?.takeIf { it.isNotBlank() }?.let {
                Text(it, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
            Requests.seriesLabel(result.series, result.seriesIndex)?.let {
                Text(it, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
        }
        val small = PaddingValues(horizontal = 10.dp, vertical = 4.dp)
        when (action) {
            CardAction.Request -> FilledTonalButton(
                onClick = onRequest,
                enabled = online,
                contentPadding = small,
                modifier = Modifier.semantics { contentDescription = "Request ${result.title}" },
            ) { Text("Request", maxLines = 1) }
            CardAction.MeToo -> Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                FilledTonalButton(
                    onClick = onMeToo,
                    enabled = online && !joining,
                    contentPadding = small,
                    modifier = Modifier.semantics { contentDescription = "Me too: someone already asked for ${result.title}. Join their request." },
                ) { Text(Requests.cardActionLabel(action), maxLines = 1) }
                if (joining) CircularProgressIndicator(Modifier.size(16.dp), strokeWidth = 2.dp)
            }
            is CardAction.InLibrary -> OutlinedButton(
                onClick = { action.novelId?.let(onOpen) },
                enabled = action.novelId != null,
                contentPadding = small,
            ) { Text(Requests.cardActionLabel(action), maxLines = 1) }
            is CardAction.Requested -> Text(
                Requests.cardActionLabel(action),
                style = MaterialTheme.typography.labelMedium,
                color = MaterialTheme.colorScheme.primary,
                maxLines = 2,
            )
        }
        secondary?.let { AudiobookSecondary(it, result.title, online, asking, compact = true, onAsk = onAskAudiobook, onListen = onListen) }
    }
}

/**
 * Under a card whose book is in the library or requested: "Ask for the
 * audiobook", "Listen" (it is in the library), or where the audiobook stands.
 */
@Composable
private fun AudiobookSecondary(
    secondary: RequestFormats.Secondary,
    title: String,
    online: Boolean,
    asking: Boolean,
    compact: Boolean,
    onAsk: () -> Unit,
    onListen: (Int) -> Unit,
) {
    val padding = if (compact) PaddingValues(horizontal = 4.dp, vertical = 0.dp) else ButtonDefaults.TextButtonContentPadding
    val style = if (compact) MaterialTheme.typography.labelMedium else MaterialTheme.typography.labelLarge
    when (secondary) {
        RequestFormats.Secondary.Ask -> Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            TextButton(
                onClick = onAsk,
                enabled = online && !asking,
                contentPadding = padding,
                modifier = Modifier.semantics { contentDescription = "Ask for the audiobook of $title" },
            ) { Text(RequestFormats.ASK_LABEL, style = style, maxLines = 2) }
            if (asking) CircularProgressIndicator(Modifier.size(16.dp), strokeWidth = 2.dp)
        }
        is RequestFormats.Secondary.Listen -> TextButton(
            onClick = { onListen(secondary.audiobookId) },
            contentPadding = padding,
            modifier = Modifier.semantics { contentDescription = "Listen to the audiobook of $title" },
        ) { Text(RequestFormats.LISTEN_LABEL, style = style, maxLines = 1) }
        is RequestFormats.Secondary.Note -> Text(
            secondary.text,
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 2,
        )
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun MediumSwitch(selected: Medium, options: List<Medium>, modifier: Modifier = Modifier, onSelect: (Medium) -> Unit) {
    // Four options (Comics offered) leave no room for the checkmark on a phone: the fill alone shows the choice.
    val compact = options.size > 3
    SingleChoiceSegmentedButtonRow(modifier) {
        options.forEachIndexed { index, medium ->
            SegmentedButton(
                selected = selected == medium,
                onClick = { onSelect(medium) },
                shape = SegmentedButtonDefaults.itemShape(index, options.size),
                icon = if (compact) ({}) else ({ SegmentedButtonDefaults.Icon(selected == medium) }),
            ) { Text(medium.title, maxLines = 1, overflow = TextOverflow.Ellipsis) }
        }
    }
}

@Composable
private fun ResultCard(
    result: SearchResult,
    action: CardAction,
    secondary: RequestFormats.Secondary?,
    online: Boolean,
    joining: Boolean,
    asking: Boolean,
    mark: Categories.Mark?,
    onLongPress: (() -> Unit)?,
    modifier: Modifier,
    onRequest: () -> Unit,
    onMeToo: () -> Unit,
    onOpen: (Int) -> Unit,
    onAskAudiobook: () -> Unit,
    onListen: (Int) -> Unit,
) {
    Surface(shape = RoundedCornerShape(14.dp), color = MaterialTheme.colorScheme.surfaceContainerLow, modifier = modifier.categoryLongPress(onLongPress)) {
        Row(Modifier.padding(12.dp), horizontalArrangement = Arrangement.spacedBy(14.dp)) {
            Cover(result.coverUrl, result.title, Modifier.width(84.dp).alpha(if (mark != null) TAKEN_ALPHA else 1f), corner = 6.dp)
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                mark?.let { CategoryBadge(it) }
                Column(Modifier.semantics(mergeDescendants = true) {}.alpha(if (mark != null) TAKEN_ALPHA else 1f)) {
                    Text(result.title, style = titleStyle(), maxLines = 3, overflow = TextOverflow.Ellipsis)
                    result.author?.takeIf { it.isNotBlank() }?.let {
                        Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    }
                    Requests.seriesLabel(result.series, result.seriesIndex)?.let {
                        Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    }
                    Requests.sourcesLabel(result.sources).takeIf { it.isNotEmpty() }?.let {
                        Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 2, overflow = TextOverflow.Ellipsis)
                    }
                }
                Synopsis(result.description, key = "result-${result.key}")
                Spacer(Modifier.size(2.dp))
                when (action) {
                    CardAction.Request -> Button(onClick = onRequest, enabled = online, modifier = Modifier.semantics { contentDescription = "Request ${result.title}" }) {
                        Icon(Icons.AutoMirrored.Outlined.PlaylistAdd, contentDescription = null, modifier = Modifier.size(18.dp))
                        Text("  Request")
                    }
                    // No note sheet: it joins the existing request straight away.
                    CardAction.MeToo -> Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(10.dp)) {
                        FilledTonalButton(
                            onClick = onMeToo,
                            enabled = online && !joining,
                            modifier = Modifier.semantics { contentDescription = "Me too: someone already asked for ${result.title}. Join their request." },
                        ) { Text(Requests.cardActionLabel(action)) }
                        if (joining) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                    }
                    is CardAction.InLibrary -> OutlinedButton(
                        onClick = { action.novelId?.let(onOpen) },
                        enabled = action.novelId != null,
                        modifier = Modifier.semantics { contentDescription = "In library: open ${result.title}" },
                    ) { Text(Requests.cardActionLabel(action)) }
                    is CardAction.Requested -> OutlinedButton(onClick = {}, enabled = false) { Text(Requests.cardActionLabel(action)) }
                }
                secondary?.let { AudiobookSecondary(it, result.title, online, asking, compact = false, onAsk = onAskAudiobook, onListen = onListen) }
            }
        }
    }
}

/** How faded a card is once it has been put somewhere. */
private const val TAKEN_ALPHA = 0.45f

/**
 * Long-press anywhere on a card that isn't a button: "Add to category"
 * (also offered to screen readers as an action). Null: not offered.
 */
private fun Modifier.categoryLongPress(onLongPress: (() -> Unit)?): Modifier =
    if (onLongPress == null) this
    else composed {
        // The latest callback, without restarting the gesture on every recomposition.
        val current by rememberUpdatedState(onLongPress)
        pointerInput(Unit) { detectTapGestures(onLongPress = { current() }) }
            .semantics { customActions = listOf(CustomAccessibilityAction("Add to category") { current(); true }) }
    }

/** "In Action" / "Requested · Action": where a card went. */
@Composable
private fun CategoryBadge(mark: Categories.Mark, modifier: Modifier = Modifier) {
    Surface(shape = RoundedCornerShape(6.dp), color = MaterialTheme.colorScheme.secondaryContainer, modifier = modifier) {
        Text(
            mark.badge,
            style = MaterialTheme.typography.labelSmall,
            color = MaterialTheme.colorScheme.onSecondaryContainer,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
            modifier = Modifier.padding(horizontal = 6.dp, vertical = 2.dp),
        )
    }
}

/** A synopsis clamped to a few lines, with More / Less. */
@Composable
private fun Synopsis(text: String?, key: String, lines: Int = 3) {
    val body = text?.trim().orEmpty()
    if (body.isEmpty()) return
    var expanded by rememberSaveable(key) { mutableStateOf(false) }
    var overflows by remember(key) { mutableStateOf(false) }
    Column {
        Text(
            body,
            style = MaterialTheme.typography.bodySmall.copy(fontFamily = BrandFonts.Literata),
            maxLines = if (expanded) Int.MAX_VALUE else lines,
            overflow = TextOverflow.Ellipsis,
            onTextLayout = { if (!expanded) overflows = it.hasVisualOverflow },
        )
        if (overflows || expanded) {
            TextButton(
                onClick = { expanded = !expanded },
                contentPadding = PaddingValues(horizontal = 0.dp),
                modifier = Modifier.heightIn(min = 36.dp).semantics { stateDescription = if (expanded) "Expanded" else "Collapsed" },
            ) { Text(if (expanded) "Less" else "More") }
        }
    }
}

// My requests

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun MinePart(model: RequestsViewModel, online: Boolean, nav: NavController) {
    val audiobooksOffered by LocalApp.current.audiobooksOffered.collectAsStateWithLifecycle()
    val listsOffered by LocalApp.current.listsOffered.collectAsStateWithLifecycle()
    PullToRefreshBox(model.refreshing, onRefresh = { model.loadLists(pull = true) }, modifier = Modifier.fillMaxSize()) {
        LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(vertical = 8.dp)) {
            when {
                !model.listsLoaded -> item { CenteredProgress() }
                model.mine.isEmpty() && model.listsFailure != null -> item {
                    LoadFailed("Can't reach your server", model.listsFailure.orEmpty()) { model.loadLists() }
                }
                else -> {
                    // Audiobooks uploaded from this device (the server lists them on the website's My requests).
                    if (audiobooksOffered) item(key = "audiobook-uploads") { AudiobookUploadsList(Modifier.readableWidth()) }
                    Requests.pendingLabel(model.mine, model.pendingLimit)?.let { label ->
                        item(key = "limit") {
                            Text(label, style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.readableWidth().padding(horizontal = 16.dp, vertical = 6.dp))
                        }
                    }
                    if (model.mine.isEmpty()) {
                        item {
                            EmptyState(
                                "No requests yet",
                                OwnerWording.text(OwnerWording.Line.NO_REQUESTS_YET, model.isOwner),
                                Icons.Outlined.Inbox,
                            )
                        }
                    }
                    // Not out yet: its own group at the top, soonest first; the rest under a header of its own then.
                    val split = ComingSoon.split(model.mine)
                    if (split.hasComingSoon) {
                        item(key = "coming-soon-header") { GroupHeader(ComingSoon.header(), Modifier.readableWidth().padding(start = 16.dp, end = 16.dp, top = 12.dp)) }
                        mineRows(split.comingSoon, model, online, listsOffered, nav)
                        if (split.rest.isNotEmpty()) {
                            item(key = "rest-header") { GroupHeader(ComingSoon.MINE_REST_HEADER, Modifier.readableWidth().padding(start = 16.dp, end = 16.dp, top = 20.dp)) }
                        }
                    }
                    mineRows(split.rest, model, online, listsOffered, nav)
                }
            }
        }
    }
}

/** My requests' rows for [requests], each with a divider under it. */
private fun LazyListScope.mineRows(requests: List<ReaderRequest>, model: RequestsViewModel, online: Boolean, categories: Boolean, nav: NavController) {
    items(requests, key = { "mine-${it.id}" }) { request ->
        MineRow(
            request,
            busy = request.id in model.busy,
            online = online,
            isOwner = model.isOwner,
            modifier = Modifier.readableWidth(),
            onOpen = { nav.open(it) },
            onCancel = { model.confirmCancel = request },
            onLeave = { model.confirmLeave = request },
            onCategories = if (categories && Categories.changeable(request)) ({ model.openRequestCategories(request) }) else null,
        )
        HorizontalDivider(Modifier.readableWidth().padding(horizontal = 16.dp))
    }
}

private fun NavController.open(target: RequestFormats.OpenTarget) = when (target) {
    is RequestFormats.OpenTarget.Audiobook -> navigate(PlayerRoute(target.id))
    is RequestFormats.OpenTarget.Novel -> navigate(NovelRoute(target.id))
}

/** A group's header in a list ("Coming soon"). */
@Composable
private fun GroupHeader(text: String, modifier: Modifier) {
    Text(text, style = MaterialTheme.typography.titleMedium, modifier = modifier.semantics { heading() })
}

@Composable
private fun MineRow(
    request: ReaderRequest,
    busy: Boolean,
    online: Boolean,
    isOwner: Boolean,
    modifier: Modifier,
    onOpen: (RequestFormats.OpenTarget) -> Unit,
    onCancel: () -> Unit,
    onLeave: () -> Unit,
    /** "Categories"; null when they can't be changed. */
    onCategories: (() -> Unit)?,
) {
    val status = Requests.status(request)
    val action = Requests.mineAction(request)
    Row(modifier.padding(horizontal = 16.dp, vertical = 12.dp), horizontalArrangement = Arrangement.spacedBy(14.dp)) {
        Cover(request.coverUrl, request.title, Modifier.width(56.dp), corner = 4.dp)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Column(Modifier.semantics(mergeDescendants = true) {}, verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text(request.title, style = titleStyle(), maxLines = 2, overflow = TextOverflow.Ellipsis)
                StatusChip(status)
                val caption = listOfNotNull(
                    Requests.mediumLabel(request.medium).takeIf { it.isNotEmpty() },
                    Requests.date(request.createdAt)?.let { "requested $it" },
                ).joinToString(" · ")
                Text(caption, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                Requests.unreleasedLine(request)?.let {
                    Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                if (Requests.showsWanted(request)) {
                    Text(OwnerWording.text(OwnerWording.Line.WANTED, isOwner), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.tertiary)
                }
                if (request.isFollower) {
                    Text("You joined this request", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                if (status == Status.DECLINED) {
                    request.declineReason?.takeIf { it.isNotBlank() }?.let {
                        Text("Reason: $it", style = MaterialTheme.typography.bodySmall)
                    }
                }
                // A joined request's note is the requester's, not this account's.
                request.note?.takeIf { it.isNotBlank() && !request.isFollower }?.let {
                    Text("Your note: $it", style = MaterialTheme.typography.bodySmall.copy(fontStyle = FontStyle.Italic), color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 4, overflow = TextOverflow.Ellipsis)
                }
            }
            CatalogueLinksLine(request.catalogueLinks)
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), itemVerticalAlignment = Alignment.CenterVertically) {
                RequestFormats.openTarget(request)?.let { target ->
                    val label = RequestFormats.openLabel(target)
                    Button(onClick = { onOpen(target) }, modifier = Modifier.semantics { contentDescription = "$label ${request.title}" }) { Text(label) }
                }
                onCategories?.let { open ->
                    TextButton(onClick = open, enabled = online && !busy, modifier = Modifier.semantics { contentDescription = "Categories for ${request.title}" }) { Text("Categories") }
                }
                if (action != Requests.MineAction.NONE) {
                    if (busy) {
                        CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                    } else {
                        val leave = action == Requests.MineAction.LEAVE
                        TextButton(
                            onClick = if (leave) onLeave else onCancel,
                            enabled = online,
                            modifier = Modifier.semantics {
                                contentDescription = if (leave) "Leave the request for ${request.title}" else "Cancel the request for ${request.title}"
                            },
                        ) { Text(if (leave) "Leave" else "Cancel", color = if (online) MaterialTheme.colorScheme.error else Color.Unspecified) }
                    }
                }
            }
        }
    }
}

@Composable
private fun StatusChip(status: Status) {
    val scheme = MaterialTheme.colorScheme
    val color = when (status) {
        Status.PENDING -> scheme.tertiary
        Status.APPROVED -> scheme.primary
        Status.AVAILABLE -> scheme.success
        Status.DECLINED -> scheme.error
        Status.UNKNOWN -> scheme.onSurfaceVariant
    }
    Surface(shape = CircleShape, color = color.copy(alpha = 0.14f)) {
        Text(
            status.label,
            style = MaterialTheme.typography.labelMedium,
            color = if (status == Status.PENDING) scheme.onSurface else color,
            modifier = Modifier
                .padding(horizontal = 10.dp, vertical = 3.dp)
                .semantics { contentDescription = "Status: ${status.label}" },
        )
    }
}

// To review (the owner)

/** The owner's two lists, To review and Decided, with the switch between them (as on the website). */
@Composable
private fun ReviewPart(model: RequestsViewModel, online: Boolean, decidesElsewhere: Boolean, nav: NavController) {
    Column(Modifier.fillMaxSize()) {
        if (model.canDecide) {
            ReviewListSwitch(
                model.reviewList,
                Modifier.align(Alignment.CenterHorizontally).readableWidth().padding(start = 16.dp, end = 16.dp, top = 12.dp),
                model::selectReviewList,
            )
        }
        if (model.canDecide && model.reviewList == ReviewList.DECIDED) DecidedList(model, online, nav)
        else ReviewQueue(model, online, decidesElsewhere)
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ReviewListSwitch(selected: ReviewList, modifier: Modifier, onSelect: (ReviewList) -> Unit) {
    SingleChoiceSegmentedButtonRow(modifier) {
        ReviewList.entries.forEachIndexed { index, list ->
            SegmentedButton(
                selected = selected == list,
                onClick = { onSelect(list) },
                shape = SegmentedButtonDefaults.itemShape(index, ReviewList.entries.size),
            ) { Text(list.title, maxLines = 1, overflow = TextOverflow.Ellipsis) }
        }
    }
}

/** Everyone's requests already decided, newest request first, a page at a time. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun DecidedList(model: RequestsViewModel, online: Boolean, nav: NavController) {
    PullToRefreshBox(model.refreshing || model.decidedRefreshing, onRefresh = model::refreshDecided, modifier = Modifier.fillMaxSize()) {
        LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(vertical = 8.dp)) {
            val loaded = model.decided
            val failure = model.decidedFailure
            when {
                loaded == null && failure != null -> item { LoadFailed("Can't reach your server", failure) { model.loadDecided() } }
                loaded == null -> item { CenteredProgress() }
                else -> {
                    if (loaded.requests.isEmpty()) item(key = "decided-empty") { EmptyState(DecidedRequests.EMPTY, null, Icons.Outlined.TaskAlt) }
                    items(loaded.requests, key = { "decided-${it.id}" }) { request ->
                        DecidedRow(request, Modifier.readableWidth(), onOpen = { nav.open(it) })
                        HorizontalDivider(Modifier.readableWidth().padding(horizontal = 16.dp))
                    }
                    if (loaded.hasMore) item(key = "decided-more") {
                        Box(Modifier.readableWidth().padding(8.dp), contentAlignment = Alignment.Center) {
                            if (model.decidedLoadingMore) CenteredProgress()
                            else TextButton(onClick = model::loadMoreDecided, enabled = online && !model.decidedRefreshing) { Text("Show more") }
                        }
                    }
                }
            }
        }
    }
}

/** A decided request: who asked, what became of it and when, and the series or audiobook it became. */
@Composable
private fun DecidedRow(request: ReaderRequest, modifier: Modifier, onOpen: (RequestFormats.OpenTarget) -> Unit) {
    val status = Requests.status(request)
    val muted = MaterialTheme.colorScheme.onSurfaceVariant
    Row(modifier.padding(horizontal = 16.dp, vertical = 12.dp), horizontalArrangement = Arrangement.spacedBy(14.dp)) {
        Cover(request.coverUrl, request.title, Modifier.width(56.dp), corner = 4.dp)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Column(Modifier.semantics(mergeDescendants = true) {}, verticalArrangement = Arrangement.spacedBy(4.dp)) {
                Text(Requests.askedLabel(request), style = MaterialTheme.typography.labelMedium, color = muted)
                Text(request.title, style = titleStyle(), maxLines = 2, overflow = TextOverflow.Ellipsis)
                StatusChip(status)
                Text(DecidedRequests.caption(request), style = MaterialTheme.typography.bodySmall, color = muted)
                Requests.alsoWantedCountLabel(request)?.let {
                    Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.primary)
                }
                if (status == Status.DECLINED) {
                    request.declineReason?.takeIf { it.isNotBlank() }?.let {
                        Text("Reason: $it", style = MaterialTheme.typography.bodySmall)
                    }
                }
                request.note?.takeIf { it.isNotBlank() }?.let {
                    Text("Note: $it", style = MaterialTheme.typography.bodySmall.copy(fontStyle = FontStyle.Italic), color = muted)
                }
            }
            RequestLink(request.link)
            CatalogueLinksLine(request.catalogueLinks)
            DecidedRequests.openTarget(request)?.let { target ->
                val label = RequestFormats.openLabel(target)
                Button(onClick = { onOpen(target) }, modifier = Modifier.semantics { contentDescription = "$label ${request.title}" }) { Text(label) }
            }
        }
    }
}

/** The link the reader gave with a request, and "Open link"; nothing without one. */
@Composable
private fun RequestLink(link: String?) {
    if (link.isNullOrBlank()) return
    val context = LocalContext.current
    Row(verticalAlignment = Alignment.CenterVertically) {
        SelectionContainer(Modifier.weight(1f)) {
            Text(link, style = MaterialTheme.typography.bodySmall.copy(fontFamily = BrandFonts.GeistMono), color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        TextButton(onClick = {
            try {
                context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(link)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
            } catch (_: ActivityNotFoundException) {
                Toast.makeText(context, "No app can open this link.", Toast.LENGTH_SHORT).show()
            }
        }) {
            Icon(Icons.AutoMirrored.Outlined.OpenInNew, contentDescription = null, modifier = Modifier.size(16.dp))
            Text(" Open link")
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ReviewQueue(model: RequestsViewModel, online: Boolean, decidesElsewhere: Boolean) {
    PullToRefreshBox(model.refreshing, onRefresh = { model.loadLists(pull = true) }, modifier = Modifier.fillMaxSize()) {
        LazyColumn(
            Modifier.fillMaxSize(),
            contentPadding = PaddingValues(horizontal = 16.dp, vertical = 12.dp),
            verticalArrangement = Arrangement.spacedBy(14.dp),
        ) {
            when {
                // The owner on the public address: pull to refresh once home again.
                decidesElsewhere -> item {
                    EmptyState("Review at home", "Approving requests works on your home network.", Icons.Outlined.TaskAlt, Modifier.padding(top = 12.dp))
                }
                model.review.isEmpty() && model.listsFailure != null -> item {
                    LoadFailed("Can't reach your server", model.listsFailure.orEmpty()) { model.loadLists() }
                }
                model.review.isEmpty() -> item {
                    EmptyState("Nothing to review", "New requests from your readers show up here, oldest first.", Icons.Outlined.TaskAlt)
                }
                else -> {
                    // Not out yet: below the queue (what needs a decision comes first), soonest first.
                    val split = ComingSoon.split(model.review)
                    if (split.hasComingSoon) {
                        item(key = "review-queue-header") { GroupHeader(ComingSoon.REVIEW_QUEUE_HEADER, Modifier.readableWidth()) }
                        if (split.rest.isEmpty()) item(key = "review-queue-empty") {
                            Text("Nothing waiting for a decision.", style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.readableWidth())
                        }
                    }
                    items(split.rest, key = { "review-${it.id}" }) { request ->
                        ReviewCard(request, model, online, Modifier.readableWidth())
                    }
                    if (split.hasComingSoon) {
                        item(key = "coming-soon-header") {
                            GroupHeader(ComingSoon.header(split.comingSoon.size), Modifier.readableWidth().padding(top = 8.dp))
                        }
                        items(split.comingSoon, key = { "review-${it.id}" }) { request ->
                            ReviewCard(request, model, online, Modifier.readableWidth())
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun ReviewCard(request: ReaderRequest, model: RequestsViewModel, online: Boolean, modifier: Modifier) {
    val context = LocalContext.current
    val busy = request.id in model.busy
    val shortlist = Requests.shortlist(request.candidates)
    val needsUrl = Requests.needsUrl(request)
    val selected = Requests.selectedCandidate(request.candidates, model.choices[request.id])
    val url = model.urls[request.id].orEmpty()
    // An audiobook or book request: no series approve (no shortlist, URL or Approve), just why, the website page, and Decline.
    val approvable = Requests.approvableInApp(request)
    val websiteUrl = Requests.websiteReviewUrl(request)
    val blockedReason = if (approvable) Requests.approveBlockedReason(online, busy, needsUrl, url, selected) else null

    Surface(shape = RoundedCornerShape(14.dp), color = MaterialTheme.colorScheme.surfaceContainerLow, modifier = modifier) {
        Column(Modifier.padding(14.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            Row(horizontalArrangement = Arrangement.spacedBy(14.dp)) {
                Cover(request.coverUrl, request.title, Modifier.width(72.dp), corner = 6.dp)
                Column(Modifier.weight(1f).semantics(mergeDescendants = true) {}, verticalArrangement = Arrangement.spacedBy(3.dp)) {
                    Text(
                        Requests.askedLabel(request),
                        style = MaterialTheme.typography.labelMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                    )
                    Text(request.title, style = titleStyle(), maxLines = 3, overflow = TextOverflow.Ellipsis, modifier = Modifier.semantics { heading() })
                    val byline = listOfNotNull(request.author?.takeIf { it.isNotBlank() }, Requests.mediumLabel(request.medium).takeIf { it.isNotEmpty() }).joinToString(" · ")
                    Text(byline, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    Requests.unreleasedLine(request)?.let {
                        Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                    Requests.alsoWantedLabel(request)?.let {
                        Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.primary)
                    }
                }
            }
            Synopsis(request.description, key = "review-${request.id}")
            request.note?.takeIf { it.isNotBlank() }?.let {
                Text("Note: $it", style = MaterialTheme.typography.bodyMedium.copy(fontStyle = FontStyle.Italic))
            }
            RequestLink(request.link)

            CatalogueLinksLine(request.catalogueLinks)
            Requests.reviewNote(request)?.let {
                Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            if (approvable && shortlist.isNotEmpty()) {
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text("Add from", style = MaterialTheme.typography.titleSmall, modifier = Modifier.weight(1f).semantics { heading() })
                    if (request.isManga) {
                        TextButton(onClick = { model.rerank(request) }, enabled = online && !busy) { Text("Refresh ranking") }
                    }
                }
                if (Requests.rankingPending(request)) {
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp), modifier = Modifier.semantics(mergeDescendants = true) {}) {
                        CircularProgressIndicator(Modifier.size(14.dp), strokeWidth = 2.dp)
                        Text("Ranking…", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                    }
                }
                Column(Modifier.selectableGroup()) {
                    shortlist.forEach { candidate ->
                        CandidateRow(candidate, selected = candidate.index == selected && !needsUrl) {
                            candidate.index?.let { model.choices[request.id] = it }
                        }
                    }
                }
            }
            if (approvable && needsUrl) {
                OutlinedTextField(
                    value = url,
                    onValueChange = { model.urls[request.id] = it.trim() },
                    label = { Text("Series page URL") },
                    supportingText = { Text("The series' page on a source Novarr can add from.") },
                    singleLine = true,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Done),
                    modifier = Modifier.fillMaxWidth(),
                )
            }

            Row(horizontalArrangement = Arrangement.spacedBy(10.dp), verticalAlignment = Alignment.CenterVertically) {
                if (approvable) {
                    Button(
                        onClick = { model.approve(request) },
                        enabled = blockedReason == null && !busy,
                        modifier = Modifier.semantics { contentDescription = "Approve ${request.title}" },
                    ) { Text("Approve") }
                } else if (websiteUrl != null) {
                    // Settled on the website (a book's review page, an audiobook's search): open it there.
                    Button(onClick = {
                        try {
                            context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(websiteUrl)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
                        } catch (_: ActivityNotFoundException) {
                            Toast.makeText(context, "No app can open this link.", Toast.LENGTH_SHORT).show()
                        }
                    }) {
                        Icon(Icons.AutoMirrored.Outlined.OpenInNew, contentDescription = null, modifier = Modifier.size(16.dp))
                        Text(" ${Requests.OPEN_ON_WEBSITE}")
                    }
                }
                OutlinedButton(
                    onClick = { model.openDecline(request) },
                    enabled = online && !busy,
                    modifier = Modifier.semantics { contentDescription = "Decline ${request.title}" },
                ) { Text("Decline") }
                if (busy) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
            }
            blockedReason?.let {
                Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        }
    }
}

/** One shortlist entry as a radio row; a candidate that failed to check is shown last and can't be chosen. */
@Composable
private fun CandidateRow(candidate: RequestCandidate, selected: Boolean, onSelect: () -> Unit) {
    val enabled = Requests.selectable(candidate)
    val muted = MaterialTheme.colorScheme.onSurfaceVariant
    Row(
        Modifier
            .fillMaxWidth()
            .selectable(selected = selected, enabled = enabled, role = Role.RadioButton, onClick = onSelect)
            .padding(vertical = 6.dp),
        verticalAlignment = Alignment.Top,
    ) {
        RadioButton(selected = selected, onClick = null, enabled = enabled)
        Column(Modifier.padding(start = 8.dp).weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
            Text(
                candidate.sourceName.ifBlank { candidate.source },
                style = MaterialTheme.typography.bodyLarge,
                color = if (enabled) Color.Unspecified else muted,
            )
            candidate.reason?.takeIf { it.isNotBlank() }?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
            candidate.error?.takeIf { it.isNotBlank() }?.let { Text("Couldn't check: $it", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error) }
            Requests.candidateDetails(candidate).takeIf { it.isNotEmpty() }?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = muted) }
        }
    }
}

// Sheets and dialogs

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun Sheets(model: RequestsViewModel, online: Boolean) {
    model.categorySheet?.let { result ->
        AddToCategorySheet(result, sending = model.categorySending, onDismiss = model::closeCategorySheet, onConfirm = model::confirmCategories)
    }

    model.requestCategories?.let { request ->
        val novelId = request.novelId
        if (Requests.status(request) == Status.AVAILABLE && novelId != null) {
            // In the library: the series' own categories (the server's request call only adds, so unticking would do nothing).
            SetCategoriesSheet(listOf(novelId), onDismiss = model::closeRequestCategories) { model.requestCategoriesSaved() }
        } else {
            AddToCategorySheet(
                Categories.asCard(request),
                sending = model.requestCategoriesSending,
                onDismiss = model::closeRequestCategories,
                title = "Categories",
                onConfirm = model::saveRequestCategories,
            )
        }
    }

    model.requestSheet?.let { result ->
        val choices = model.requestChoices(result)
        val formats = RequestFormats.effective(model.requestFormats, choices)
        FormSheet(
            title = "Request ${result.title}",
            // No choice (not a book, or a server without audiobook requests): as before.
            confirm = if (choices.isEmpty()) "Send request" else RequestFormats.confirmLabel(formats),
            canConfirm = online && !model.sending && (choices.isEmpty() || formats.isNotEmpty()),
            sending = model.sending,
            error = model.sheetError,
            onConfirm = model::sendRequest,
            onDismiss = { model.requestSheet = null },
        ) {
            Requests.sourcesLabel(result.sources).takeIf { it.isNotEmpty() }?.let {
                Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
            if (choices.isNotEmpty()) FormatPicker(choices, model.requestFormats, enabled = !model.sending, onToggle = model::toggleRequestFormat)
            NoteField(model.requestNote, OwnerWording.text(OwnerWording.Line.NOTE_LABEL, model.isOwner)) { model.requestNote = it }
        }
    }

    model.freeText?.let { draft ->
        val choices = model.freeTextChoices(draft)
        val formats = RequestFormats.effective(draft.formats, choices)
        FormSheet(
            title = "Request it anyway",
            confirm = if (choices.isEmpty()) "Send request" else RequestFormats.confirmLabel(formats),
            canConfirm = online && !model.sending && draft.title.isNotBlank() && (choices.isEmpty() || formats.isNotEmpty()),
            sending = model.sending,
            error = model.sheetError,
            onConfirm = model::sendFreeText,
            onDismiss = { model.freeText = null },
        ) {
            Text(
                OwnerWording.text(OwnerWording.Line.BY_HAND, model.isOwner),
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
            OutlinedTextField(
                value = draft.title,
                onValueChange = { model.freeText = draft.copy(title = it.take(255)) },
                label = { Text("Title") },
                singleLine = true,
                modifier = Modifier.fillMaxWidth(),
            )
            MediumSwitch(draft.medium, model.mediums, Modifier.fillMaxWidth()) { model.freeText = draft.copy(medium = it) }
            if (choices.isNotEmpty()) FormatPicker(choices, draft.formats, enabled = !model.sending, onToggle = model::toggleFreeTextFormat)
            OutlinedTextField(
                value = draft.link,
                onValueChange = { model.freeText = draft.copy(link = it.trim().take(2048)) },
                label = { Text("Link (optional)") },
                placeholder = { Text("https://…") },
                singleLine = true,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri),
                modifier = Modifier.fillMaxWidth(),
            )
            NoteField(draft.note, OwnerWording.text(OwnerWording.Line.NOTE_LABEL, model.isOwner)) { model.freeText = draft.copy(note = it) }
        }
    }

    model.declineSheet?.let { request ->
        FormSheet(
            title = "Decline ${request.title}",
            confirm = "Decline",
            canConfirm = online && !model.sending,
            sending = model.sending,
            error = model.sheetError,
            destructive = true,
            onConfirm = model::decline,
            onDismiss = { model.declineSheet = null },
        ) {
            val who = request.requestedBy?.name?.takeIf { it.isNotBlank() } ?: "The reader"
            Text("$who will see the reason.", style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
            NoteField(model.declineReason, "Reason (optional)") { model.declineReason = it }
        }
    }
}

/**
 * "What would you like?": Book and Audiobook as checkable chips (at least one
 * stays checked); one that can't be asked for is disabled and says why.
 */
@Composable
private fun FormatPicker(choices: List<RequestFormats.Choice>, selected: Set<Format>, enabled: Boolean, onToggle: (Format) -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Text(RequestFormats.QUESTION, style = MaterialTheme.typography.titleSmall, modifier = Modifier.semantics { heading() })
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            choices.forEach { choice ->
                val checked = choice.enabled && choice.format in selected
                FilterChip(
                    selected = checked,
                    onClick = { onToggle(choice.format) },
                    enabled = enabled && choice.enabled,
                    label = { Text(choice.format.chip) },
                    leadingIcon = if (checked) ({ Icon(Icons.Outlined.Check, contentDescription = null, modifier = Modifier.size(18.dp)) }) else null,
                    modifier = Modifier.semantics {
                        choice.reason?.let { stateDescription = it }
                    },
                )
            }
        }
        choices.filter { !it.enabled && it.reason != null }.forEach { choice ->
            Text(
                "${choice.format.chip}: ${choice.reason}",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
            )
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun FormSheet(
    title: String,
    confirm: String,
    canConfirm: Boolean,
    sending: Boolean,
    error: String?,
    destructive: Boolean = false,
    onConfirm: () -> Unit,
    onDismiss: () -> Unit,
    content: @Composable () -> Unit,
) {
    NovarrBottomSheet(onDismissRequest = onDismiss, skipPartiallyExpanded = true) {
        Column(
            Modifier
                .readableWidth(640.dp)
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 20.dp)
                .padding(bottom = 16.dp)
                .navigationBarsPadding()
                .imePadding(),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            Text(title, style = titleStyle(), modifier = Modifier.semantics { heading() })
            content()
            error?.let {
                Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium, modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite })
            }
            Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.End, verticalAlignment = Alignment.CenterVertically) {
                if (sending) CircularProgressIndicator(Modifier.size(20.dp).padding(end = 4.dp), strokeWidth = 2.dp)
                TextButton(onClick = onDismiss) { Text("Cancel") }
                Button(
                    onClick = onConfirm,
                    enabled = canConfirm,
                    colors = if (destructive) androidx.compose.material3.ButtonDefaults.buttonColors(containerColor = MaterialTheme.colorScheme.error, contentColor = MaterialTheme.colorScheme.onError) else androidx.compose.material3.ButtonDefaults.buttonColors(),
                ) { Text(confirm) }
            }
        }
    }
}

@Composable
private fun NoteField(value: String, label: String, onChange: (String) -> Unit) {
    OutlinedTextField(
        value = value,
        onValueChange = { onChange(it.take(Requests.NOTE_MAX)) },
        label = { Text(label) },
        supportingText = { Text("${value.length} / ${Requests.NOTE_MAX}") },
        minLines = 3,
        modifier = Modifier.fillMaxWidth(),
    )
}

@Composable
private fun Dialogs(model: RequestsViewModel) {
    model.confirmCancel?.let { request ->
        AlertDialog(
            onDismissRequest = { model.confirmCancel = null },
            title = { Text("Cancel this request?") },
            text = { Text(OwnerWording.text(OwnerWording.Line.CANCEL_REQUEST, model.isOwner, request.title)) },
            confirmButton = { TextButton(onClick = { model.cancel(request) }) { Text("Cancel request", color = MaterialTheme.colorScheme.error) } },
            dismissButton = { TextButton(onClick = { model.confirmCancel = null }) { Text("Keep") } },
        )
    }
    model.confirmLeave?.let { request ->
        AlertDialog(
            onDismissRequest = { model.confirmLeave = null },
            title = { Text("Leave this request?") },
            text = { Text("You won't be told when ${request.title} is ready. The request stays for the reader who made it.") },
            confirmButton = { TextButton(onClick = { model.leave(request) }) { Text("Leave", color = MaterialTheme.colorScheme.error) } },
            dismissButton = { TextButton(onClick = { model.confirmLeave = null }) { Text("Keep") } },
        )
    }
    model.duplicate?.let { prompt ->
        AlertDialog(
            onDismissRequest = { model.duplicate = null },
            title = { Text("Already in the library?") },
            text = { Text(prompt.message) },
            confirmButton = { TextButton(onClick = { model.approve(prompt.request, force = true) }) { Text("Add anyway") } },
            dismissButton = { TextButton(onClick = { model.duplicate = null }) { Text("Cancel") } },
        )
    }
    model.errorDialog?.let { message ->
        AlertDialog(
            onDismissRequest = { model.errorDialog = null },
            title = { Text("Requests") },
            text = { Text(message) },
            confirmButton = { TextButton(onClick = { model.errorDialog = null }) { Text("OK") } },
        )
    }
}

/** Series titles in Literata, as elsewhere. */
@Composable
private fun titleStyle() = MaterialTheme.typography.titleMedium.copy(fontFamily = BrandFonts.LiterataDisplay)
