package au.com.atomicinsights.novarr.ui.novel

import au.com.atomicinsights.novarr.ui.components.CatalogueLinksLine
import au.com.atomicinsights.novarr.ui.series.AuthorLine
import au.com.atomicinsights.novarr.ui.series.authorOpener
import au.com.atomicinsights.novarr.ui.components.LanguageBadge
import au.com.atomicinsights.novarr.ui.theme.LocalEink
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.background
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.outlined.PlaylistAdd
import androidx.compose.material.icons.automirrored.outlined.PlaylistAddCheck
import androidx.compose.material.icons.filled.Bookmark
import androidx.compose.material.icons.filled.Favorite
import androidx.compose.material.icons.outlined.FavoriteBorder
import androidx.compose.material.icons.outlined.BookmarkBorder
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.CloudDownload
import androidx.compose.material.icons.outlined.DownloadDone
import androidx.compose.material.icons.outlined.DownloadForOffline
import androidx.compose.material.icons.outlined.MoreVert
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material.icons.outlined.WarningAmber
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconToggleButton
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.NovelDetail
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.AudiobookParts
import au.com.atomicinsights.novarr.domain.ChapterDownloads
import au.com.atomicinsights.novarr.domain.ContinueButton
import au.com.atomicinsights.novarr.domain.ChapterScroll
import au.com.atomicinsights.novarr.domain.ChapterSearch
import au.com.atomicinsights.novarr.domain.EpubDownload
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.domain.MissingIssues
import au.com.atomicinsights.novarr.domain.SeriesYear
import au.com.atomicinsights.novarr.domain.TitleClamp
import au.com.atomicinsights.novarr.ui.components.ClampedTitle
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.outlined.Close
import androidx.compose.material.icons.outlined.MyLocation
import androidx.compose.material3.ExtendedFloatingActionButton
import androidx.compose.material3.FilterChip
import androidx.compose.material3.TextField
import androidx.compose.material3.TextFieldDefaults
import androidx.compose.runtime.derivedStateOf
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.input.ImeAction
import au.com.atomicinsights.novarr.domain.ReadingLists
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.SendToKindle
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.lifecycle.compose.LifecycleStartEffect
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.widget.Toast
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.material.icons.outlined.Headphones
import androidx.compose.material3.OutlinedButton
import au.com.atomicinsights.novarr.domain.ListeningSync
import androidx.compose.material.icons.outlined.Upload
import au.com.atomicinsights.novarr.ui.AudiobookUploadRoute
import au.com.atomicinsights.novarr.ui.HighlightsRoute
import au.com.atomicinsights.novarr.ui.PlayerRoute
import au.com.atomicinsights.novarr.ui.ReaderRoute
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.CheckForChaptersControl
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ProgressLine
import au.com.atomicinsights.novarr.ui.components.StateBadge
import au.com.atomicinsights.novarr.ui.components.OriginBadge
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.openInBrowser
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.highlights.HighlightRow
import au.com.atomicinsights.novarr.ui.lists.SeriesListsSheet
import au.com.atomicinsights.novarr.ui.search.chapterSearchResults
import au.com.atomicinsights.novarr.ui.search.readerRoute
import au.com.atomicinsights.novarr.ui.theme.warning

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun NovelScreen(nav: NavController, novelId: Int) {
    val app = LocalApp.current
    val model = viewModel { NovelViewModel(app, novelId) }
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val downloadRevision by app.downloads.revision.collectAsStateWithLifecycle()
    val checkRevisions by app.checks.revisions.collectAsStateWithLifecycle()
    val running by app.checks.running.collectAsStateWithLifecycle()
    val readRevision by app.readStateRevision.collectAsStateWithLifecycle()
    val list = rememberLazyListState()
    val eink = LocalEink.current
    val scope = rememberCoroutineScope()
    var menu by remember { mutableStateOf(false) }
    var searching by rememberSaveable { mutableStateOf(false) }
    var confirmBulk by remember { mutableStateOf<BulkReadRequest?>(null) }
    var confirmRemove by remember { mutableStateOf(false) }
    var showLists by rememberSaveable { mutableStateOf(false) }
    val listsOffered by app.listsOffered.collectAsStateWithLifecycle()
    val audiobooksOffered by app.audiobooksOffered.collectAsStateWithLifecycle()
    val listsState by app.lists.state.collectAsStateWithLifecycle()
    // The reader's own lists ("Want to read" has its own bookmark beside them).
    val ownLists = ReadingLists.own(listsState.lists)
    val inAnyList = ownLists.any { novelId in it }
    val wantToRead = ReadingLists.wantToRead(listsState.lists)
    val wanted = ReadingLists.isWanted(listsState.lists, novelId)
    val favouritesOffered by app.favouritesOffered.collectAsStateWithLifecycle()
    val favourites = ReadingLists.favourites(listsState.lists)
    val favourite = ReadingLists.isFavourite(listsState.lists, novelId)
    val snackbar = remember { SnackbarHostState() }
    // Opened from Home before Library ever loaded: the icon shows whether it is in a list.
    LaunchedEffect(listsOffered) { if (listsOffered && !app.lists.loaded.value) app.lists.refresh() }
    val wide = isWide()

    // Load on open, after a check changed the chapters, and when coming back from the reader.
    LaunchedEffect(checkRevisions[novelId], readRevision) { model.load() }
    ReloadWhenServerAnswers(model.retry, model.fromCache && model.failure == null, showingError = model.failure != null) { model.load() }
    LaunchedEffect(downloadRevision) { model.refreshCachedIds() }
    // Reading queued here (sent or not yet) moves Continue at once, offline too.
    val queueRevision by app.queueRevision.collectAsStateWithLifecycle()
    LaunchedEffect(queueRevision) { model.refreshUnsentWrites() }

    // "Download ePub": the build is watched while this screen is in front, then the system asks where to save it.
    val context = LocalContext.current
    val pickEpub = rememberLauncherForActivityResult(ActivityResultContracts.CreateDocument(EpubDownload.MIME)) { uri ->
        model.saveEpub(uri, context.applicationContext)
    }
    LifecycleStartEffect(Unit) {
        model.screenShown(true)
        onStopOrDispose { model.screenShown(false) }
    }
    LaunchedEffect(model.epub) {
        when (val state = model.epub) {
            is EpubDownload.UiState.Ready -> {
                val opened = try {
                    pickEpub.launch(state.filename)
                    true
                } catch (_: ActivityNotFoundException) {
                    false
                }
                model.epubPicker(opened)
            }
            EpubDownload.UiState.Saved -> {
                model.dismissEpub()
                scope.launch { snackbar.showSnackbar(EpubDownload.SAVED) }
            }
            else -> {}
        }
    }

    // A comic's parts are issues: the list, its search and the menus say so.
    val unit = MediumUnit.of(model.summary?.medium)
    // The chapter search's other scope, the series' text: on servers that offer it (meta `search`), for series that have text.
    val chapterSearchOffered by app.chapterSearchOffered.collectAsStateWithLifecycle()
    val offersText = searching && chapterSearchOffered && model.summary != null && !model.isPaged
    val inText = offersText && model.searchesText
    ReloadWhenServerAnswers(
        model.textSearch.retry,
        showingSaved = false,
        showingError = inText && model.textSearch.showsErrorFor(model.chapterSearch),
        reload = model.textSearch::retry,
    )
    // The list's rows: the chapters (or what the search finds), with a comic's missing issues in their places.
    val rows = remember(model.visibleChapters, model.detail?.extras?.missingIssues, model.chapterSearch, inText) {
        if (inText) return@remember emptyList()
        val missing = model.detail?.extras?.missingIssues.orEmpty().takeIf { model.chapterSearch.isBlank() && unit == MediumUnit.ISSUE }.orEmpty()
        MissingIssues.place(model.visibleChapters, missing)
    }
    val span = ChapterRowsSpan(headerItems(model), rows.size)
    fun rowOf(chapterId: Int): Int? = rows.indexOfFirst { it is MissingIssues.Row.Issue && it.item.id == chapterId }.takeIf { it >= 0 }
    fun scrollToRow(row: Int) = scope.launch {
        val item = span.firstItem + row
        if (eink) list.scrollToItem(item) else list.animateScrollToItem(item)
    }
    val searchFocus = remember { FocusRequester() }
    val keyboard = LocalSoftwareKeyboardController.current
    // Search opens with the keyboard, and the list moves to the results (the chapters heading under the bar).
    LaunchedEffect(searching) {
        // Back from a chapter found in the text: the results as they were left, without the keyboard over them.
        if (!searching || (inText && model.textSearch.state.isFor(model.chapterSearch))) return@LaunchedEffect
        searchFocus.requestFocus()
        keyboard?.show()
    }
    LaunchedEffect(searching, model.chapterSearch) {
        if (inText && model.textSearch.state.isFor(model.chapterSearch)) return@LaunchedEffect
        if (searching && model.summary != null) list.scrollToItem(span.firstItem - 1)
    }

    // A book's author leads to their page (the other media have none).
    val onAuthor = authorOpener(nav)

    fun open(chapterId: Int, offerLatest: Boolean = true) =
        nav.navigate(ReaderRoute(novelId, chapterId, manga = model.isPaged, offerLatest = offerLatest))

    Scaffold(
        topBar = {
            TopAppBar(
                title = {
                    if (searching) {
                        // In the bar, so it is in view wherever the list is; the results sit right under it, above the keyboard.
                        TextField(
                            value = model.chapterSearch,
                            onValueChange = { model.chapterSearch = it },
                            placeholder = { Text(if (inText) ChapterSearch.IN_THE_TEXT else "Search ${unit.plural}") },
                            trailingIcon = {
                                if (model.chapterSearch.isNotEmpty()) {
                                    IconButton(onClick = { model.chapterSearch = "" }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear search") }
                                }
                            },
                            singleLine = true,
                            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                            keyboardActions = KeyboardActions(onSearch = { if (!inText || model.textSearch.submit(model.chapterSearch)) keyboard?.hide() }),
                            colors = TextFieldDefaults.colors(
                                focusedContainerColor = androidx.compose.ui.graphics.Color.Transparent,
                                unfocusedContainerColor = androidx.compose.ui.graphics.Color.Transparent,
                            ),
                            modifier = Modifier.fillMaxWidth().focusRequester(searchFocus),
                        )
                    } else {
                        Text(model.summary?.name.orEmpty(), style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    }
                },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
                actions = {
                    if (searching) {
                        IconButton(onClick = { searching = false; model.chapterSearch = "" }) {
                            Icon(Icons.Outlined.Close, contentDescription = "Close ${unit.singular} search")
                        }
                        return@TopAppBar
                    }
                    // "Favourites": the heart, like the bookmark beside it; only on servers with the built-in list.
                    if (listsOffered && favouritesOffered && favourites != null) {
                        IconToggleButton(
                            checked = favourite,
                            onCheckedChange = { add -> scope.launch { app.lists.toggleFavourite(novelId, add)?.let { snackbar.showSnackbar(it) } } },
                            enabled = reachable && !listsState.busy(favourites.id, novelId),
                        ) {
                            Icon(
                                if (favourite) Icons.Filled.Favorite else Icons.Outlined.FavoriteBorder,
                                contentDescription = if (favourite) "Remove from favourites" else "Favourite",
                                tint = if (favourite) MaterialTheme.colorScheme.primary else LocalContentColor.current,
                            )
                        }
                    }
                    // "Want to read": one tap, shown at once, undone (with a snackbar) on failure.
                    // Only once the server sent the built-in list (an older server has none).
                    if (listsOffered && wantToRead != null) {
                        IconToggleButton(
                            checked = wanted,
                            onCheckedChange = { add -> scope.launch { app.lists.toggleWantToRead(novelId, add)?.let { snackbar.showSnackbar(it) } } },
                            enabled = reachable && !listsState.busy(wantToRead.id, novelId),
                        ) {
                            Icon(
                                if (wanted) Icons.Filled.Bookmark else Icons.Outlined.BookmarkBorder,
                                contentDescription = "Want to read",
                                tint = if (wanted) MaterialTheme.colorScheme.primary else LocalContentColor.current,
                            )
                        }
                    }
                    // Only on servers with reading lists (meta `lists`).
                    if (listsOffered) {
                        IconButton(onClick = { showLists = true }) {
                            Icon(
                                if (inAnyList) Icons.AutoMirrored.Outlined.PlaylistAddCheck else Icons.AutoMirrored.Outlined.PlaylistAdd,
                                contentDescription = if (inAnyList) "Categories (in ${ownLists.count { novelId in it }})" else "Categories",
                            )
                        }
                    }
                    IconButton(onClick = { searching = true }) {
                        Icon(Icons.Outlined.Search, contentDescription = "Search ${unit.plural}")
                    }
                    Box {
                        IconButton(onClick = { menu = true }) { Icon(Icons.Outlined.MoreVert, contentDescription = "More") }
                        DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                            model.firstUnread?.let { unread ->
                                DropdownMenuItem(text = { Text("Jump to first unread") }, onClick = {
                                    menu = false
                                    model.chapterSearch = ""
                                    rowOf(unread.id)?.let(::scrollToRow)
                                })
                            }
                            // A book is complete on arrival: nothing to check for.
                            if (!model.isBook) {
                                DropdownMenuItem(
                                    text = { Text("Check for new ${unit.plural}") },
                                    enabled = novelId !in running,
                                    onClick = { menu = false; app.startCheck(novelId) },
                                )
                            }
                            // The series' ePub by email (manga and comics have none).
                            if (model.summary != null && !model.isPaged) {
                                DropdownMenuItem(
                                    text = { Text(SendToKindle.MENU_LABEL) },
                                    enabled = reachable && model.send !is SendToKindle.UiState.Running,
                                    onClick = { menu = false; model.sendToKindle() },
                                )
                                DropdownMenuItem(
                                    text = { Text(EpubDownload.MENU_LABEL) },
                                    enabled = reachable && model.epub == null,
                                    onClick = { menu = false; model.downloadEpub() },
                                )
                            }
                            // The owner's only: the server sends it to nobody else.
                            model.detail?.extras?.sourceUrl?.takeIf { it.isNotBlank() }?.let { source ->
                                DropdownMenuItem(text = { Text("Open source page") }, onClick = { menu = false; openInBrowser(context, source) })
                            }
                            HorizontalDivider()
                            DropdownMenuItem(text = { Text("Mark all read") }, onClick = { menu = false; confirmBulk = BulkReadRequest.all(novelId, true) })
                            DropdownMenuItem(text = { Text("Mark all unread") }, onClick = { menu = false; confirmBulk = BulkReadRequest.all(novelId, false) })
                            HorizontalDivider()
                            val canDownload = model.chapters.isNotEmpty() && reachable
                            DropdownMenuItem(text = { Text("Download all ${unit.plural}") }, enabled = canDownload, onClick = { menu = false; model.download(false) })
                            // Nothing unread: nothing for "unread" to fetch (hidden, like "Remove downloads" with none).
                            if (ContinueButton.hasUnread(model.chapters)) {
                                DropdownMenuItem(text = { Text("Download unread ${unit.plural}") }, enabled = canDownload, onClick = { menu = false; model.download(true) })
                            }
                            if (model.cachedIds.isNotEmpty()) {
                                DropdownMenuItem(text = { Text("Remove downloads") }, onClick = { menu = false; confirmRemove = true })
                            }
                        }
                    }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        PullToRefreshBox(
            isRefreshing = model.refreshing,
            onRefresh = { model.load(pull = true) },
            modifier = Modifier.fillMaxSize().padding(padding),
        ) {
            LazyColumn(state = list, modifier = Modifier.fillMaxSize(), contentPadding = PaddingValues(bottom = 24.dp)) {
                val summary = model.summary
                when {
                    summary != null -> {
                        item(key = "header") {
                            Column(Modifier.readableWidth().padding(horizontal = 16.dp), verticalArrangement = Arrangement.spacedBy(14.dp)) {
                                if (model.fromCache && model.loaded) OfflinePill(modifier = Modifier.align(Alignment.CenterHorizontally))
                                NovelHeader(summary, model.detail, wide, onAuthor = onAuthor.takeIf { summary.isBook })
                                ProgressBlock(summary)
                                PrimaryButton(
                                    summary,
                                    unit,
                                    ContinueButton.of(summary.finished, model.hasStarted, model.resumeChapterId, model.chapters, unit),
                                ) { action -> open(action.chapterId, offerLatest = !action.again) }
                                // The book has an audiobook (and the server still offers them):
                                // one Listen button, or a button per audiobook when it has several.
                                val parts = summary.audiobookParts
                                val audiobook = parts.firstOrNull()
                                if (audiobooksOffered && parts.size > 1) {
                                    Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                                        Text(
                                            AudiobookParts.heading(parts.size),
                                            style = MaterialTheme.typography.titleSmall,
                                            modifier = Modifier.semantics { heading() },
                                        )
                                        parts.forEachIndexed { position, part ->
                                            val spoken = AudiobookParts.spokenLabel(part, position)
                                            OutlinedButton(
                                                onClick = { nav.navigate(PlayerRoute(part.id)) },
                                                modifier = Modifier.fillMaxWidth().heightIn(min = 48.dp),
                                            ) {
                                                Icon(Icons.Outlined.Headphones, contentDescription = null, modifier = Modifier.padding(end = 8.dp))
                                                // The button reads as "Listen to Sunreach, 6 hours" rather than "Sunreach · 6 h".
                                                Text(
                                                    AudiobookParts.buttonLabel(part, position),
                                                    style = MaterialTheme.typography.titleSmall,
                                                    // Leaves room for the language badge after a long title.
                                                    modifier = Modifier.weight(1f, fill = false).clearAndSetSemantics { contentDescription = spoken },
                                                )
                                                LanguageBadge(model.audiobookLanguage(part), Modifier.padding(start = 8.dp))
                                            }
                                        }
                                    }
                                } else if (audiobooksOffered && audiobook != null) {
                                    OutlinedButton(
                                        onClick = { nav.navigate(PlayerRoute(audiobook.id)) },
                                        modifier = Modifier.fillMaxWidth().heightIn(min = 48.dp),
                                    ) {
                                        Icon(Icons.Outlined.Headphones, contentDescription = null, modifier = Modifier.padding(end = 8.dp))
                                        Text(
                                            if (audiobook.durationMs > 0) "Listen · ${ListeningSync.length(audiobook.durationMs)}" else "Listen",
                                            style = MaterialTheme.typography.titleSmall,
                                        )
                                        // An audiobook not in the library's language: its language.
                                        LanguageBadge(model.audiobookLanguage(audiobook), Modifier.padding(start = 8.dp))
                                    }
                                }
                                // A book without one: a reader can ask for its audiobook (the owner's wanted list).
                                // Or upload one they have (the owner approves it first).
                                if (audiobooksOffered && audiobook == null && summary.isBook) Row(Modifier.fillMaxWidth()) {
                                    var asking by remember { mutableStateOf(false) }
                                    TextButton(
                                        enabled = reachable && !asking,
                                        onClick = {
                                            asking = true
                                            scope.launch {
                                                val session = app.active
                                                val message = if (session == null) "Sign in to ask for audiobooks." else try {
                                                    session.client.askAudiobook(novelId)
                                                } catch (e: Exception) {
                                                    if (e is kotlinx.coroutines.CancellationException) throw e
                                                    Requests.message(ApiError.from(e))
                                                }
                                                asking = false
                                                snackbar.showSnackbar(message)
                                            }
                                        },
                                        modifier = Modifier.weight(1f),
                                    ) {
                                        Icon(Icons.Outlined.Headphones, contentDescription = null, modifier = Modifier.padding(end = 8.dp))
                                        Text("Ask for the audiobook")
                                    }
                                    TextButton(
                                        onClick = { nav.navigate(AudiobookUploadRoute(novelId, summary.name)) },
                                        modifier = Modifier.weight(1f),
                                    ) {
                                        Icon(Icons.Outlined.Upload, contentDescription = null, modifier = Modifier.padding(end = 8.dp))
                                        Text("Upload the audiobook")
                                    }
                                }
                                if (!summary.isBook) CheckForChaptersControl(novelId, unit = unit)
                                DownloadBlock(model, unit, reachable, onDownload = { model.download(it) }, onRemove = { confirmRemove = true })
                                model.detail?.extras?.sourceUnavailable?.takeIf { it.count > 0 }?.let { unavailable ->
                                    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                        Icon(Icons.Outlined.WarningAmber, contentDescription = null, tint = MaterialTheme.colorScheme.warning)
                                        Text(
                                            unavailable.message.ifBlank { "${unit.count(unavailable.count)} can't be fetched from the source." },
                                            style = MaterialTheme.typography.bodySmall,
                                            color = MaterialTheme.colorScheme.warning,
                                        )
                                    }
                                }
                            }
                        }
                    }
                    model.failure != null -> item { LoadFailed("Couldn't open this series", model.failure.orEmpty()) { model.load() } }
                    else -> item { CenteredProgress() }
                }

                if (model.highlights.isNotEmpty() && model.chapterSearch.isEmpty()) {
                    item(key = "highlights-title") { SectionHeader("Highlights") }
                    items(model.highlights, key = { "h${it.id}" }) { highlight ->
                        HighlightRow(
                            highlight,
                            showsNovel = false,
                            modifier = Modifier.readableWidth(),
                            onClick = { nav.navigate(ReaderRoute(novelId, highlight.chapterId, lookupExcerpt = highlight.excerpt)) },
                        )
                    }
                    if (model.hasMoreHighlights) {
                        item(key = "highlights-all") {
                            TextButton(
                                onClick = { nav.navigate(HighlightsRoute(novelId, model.summary?.name.orEmpty())) },
                                modifier = Modifier.readableWidth().padding(horizontal = 8.dp),
                            ) { Text("All highlights") }
                        }
                    }
                }

                item(key = "chapters-title") {
                    Column(Modifier.readableWidth()) {
                        SectionHeader(
                            unit.capitalisedPlural,
                            trailing = if (model.chapters.isNotEmpty()) "${model.readCount} of ${model.chapters.size} read" else null,
                        )
                        if (offersText) {
                            FilterChip(
                                selected = inText,
                                onClick = { model.searchesText = !model.searchesText },
                                label = { Text(ChapterSearch.IN_THE_TEXT) },
                                modifier = Modifier.padding(horizontal = 16.dp).heightIn(min = 48.dp),
                            )
                        }
                    }
                }
                if (inText) {
                    chapterSearchResults(
                        model.textSearch,
                        typed = model.chapterSearch,
                        offline = !reachable,
                        showsSeries = false,
                        rowModifier = Modifier.readableWidth().padding(horizontal = 16.dp),
                    ) { nav.navigate(readerRoute(it)) }
                    return@LazyColumn
                }
                val visible = model.visibleChapters
                if (model.loaded && model.chapters.isEmpty()) {
                    item { EmptyNote("No ${unit.plural} yet.") }
                } else if (visible.isEmpty() && model.chapterSearch.isNotBlank()) {
                    item { EmptyNote("No ${unit.plural} match “${model.chapterSearch}”.") }
                }
                items(rows, key = { row -> if (row is MissingIssues.Row.Issue) row.item.id else "gap${(row as MissingIssues.Row.Gap).from}" }) { row ->
                    when (row) {
                        is MissingIssues.Row.Gap -> MissingIssuesRow(row.label, Modifier.readableWidth())
                        is MissingIssues.Row.Issue -> {
                            val chapter = row.item
                            ChapterRow(
                                chapter = chapter,
                                label = unit.label(chapter.label, chapter.chapter),
                                unit = unit,
                                offline = chapter.id in model.cachedIds,
                                modifier = Modifier.readableWidth(),
                                onOpen = { open(chapter.id) },
                                onToggleRead = { model.setRead(chapter, !chapter.read) },
                                onReadUpTo = { model.bulk(BulkReadRequest.upTo(chapter.id, novelId, true)) },
                                onUnreadFrom = { model.bulk(BulkReadRequest.from(chapter.id, novelId, false)) },
                            )
                        }
                    }
                }
            }

            // Long lists: a thumb to drag on the right edge, showing the row it is at.
            ChapterFastScroller(
                list = list,
                span = span,
                labelAt = { index ->
                    when (val row = rows.getOrNull(index)) {
                        is MissingIssues.Row.Issue -> unit.label(row.item.label, row.item.chapter)
                        is MissingIssues.Row.Gap -> row.label
                        null -> ""
                    }
                },
                eink = eink,
                modifier = Modifier.align(Alignment.TopEnd).padding(vertical = 8.dp),
            )

            // "Jump to where I am": the chapter Continue opens, when its row is off screen.
            val summary = model.summary
            val action = summary?.let { ContinueButton.of(it.finished, model.hasStarted, model.resumeChapterId, model.chapters, unit) }
            val target = action?.takeUnless { it.again || searching }?.let { rowOf(it.chapterId) }
            val offersJump by remember(target, span) {
                derivedStateOf {
                    val shown = span.visibleRows(list)
                    ChapterScroll.offersJump(target, shown?.first, shown?.last, continueShown = list.firstVisibleItemIndex == 0)
                }
            }
            if (offersJump && target != null) {
                ExtendedFloatingActionButton(
                    onClick = { ChapterScroll.openIndex(target, rows.size)?.let(::scrollToRow) },
                    icon = { Icon(Icons.Outlined.MyLocation, contentDescription = null) },
                    text = { Text("Jump to where I am") },
                    modifier = Modifier.align(Alignment.BottomCenter).padding(bottom = 16.dp).heightIn(min = 48.dp),
                )
            }
        }
    }

    if (showLists && listsOffered) {
        SeriesListsSheet(novelId, model.summary?.name.orEmpty()) { showLists = false }
    }
    confirmBulk?.let { request ->
        AlertDialog(
            onDismissRequest = { confirmBulk = null },
            title = { Text(if (request.read) "Mark every ${unit.singular} as read?" else "Mark every ${unit.singular} as unread?") },
            confirmButton = {
                TextButton(onClick = { model.bulk(request); confirmBulk = null }) { Text(if (request.read) "Mark read" else "Mark unread") }
            },
            dismissButton = { TextButton(onClick = { confirmBulk = null }) { Text("Cancel") } },
        )
    }
    model.send?.let { SendDialog(it, onDismiss = model::dismissSend) }
    model.epub?.let { EpubDialog(it, model.epubProgress, onDismiss = model::dismissEpub) }
    if (confirmRemove) {
        AlertDialog(
            onDismissRequest = { confirmRemove = false },
            title = { Text("Remove offline ${unit.plural}?") },
            text = { Text("${unit.capitalisedPlural} stay on your server; only this device's copies are removed.") },
            confirmButton = {
                TextButton(onClick = { model.removeDownloads(); confirmRemove = false }) {
                    Text("Remove", color = MaterialTheme.colorScheme.error)
                }
            },
            dismissButton = { TextButton(onClick = { confirmRemove = false }) { Text("Cancel") } },
        )
    }
}

/** "Send to my Kindle / email": progress, then the server's message (or where to add an address). */
@Composable
private fun SendDialog(state: SendToKindle.UiState, onDismiss: () -> Unit) {
    val context = LocalContext.current
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text(SendToKindle.MENU_LABEL) },
        text = {
            when (state) {
                is SendToKindle.UiState.Running -> Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    modifier = Modifier.semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
                ) {
                    CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp)
                    Text(state.to?.takeIf { it.isNotBlank() }?.let { "Sending to $it…" } ?: "Sending…")
                }
                is SendToKindle.UiState.Sent -> Text(state.message, modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite })
                is SendToKindle.UiState.Failed -> Text(state.message, color = MaterialTheme.colorScheme.error, modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite })
                is SendToKindle.UiState.NoAddress -> Text(state.message)
                is SendToKindle.UiState.StillSending -> Text(state.message)
            }
        },
        confirmButton = {
            if (state is SendToKindle.UiState.NoAddress && state.accountUrl != null) {
                TextButton(onClick = {
                    try {
                        context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(state.accountUrl)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
                    } catch (_: ActivityNotFoundException) {
                        Toast.makeText(context, "No app can open this link.", Toast.LENGTH_SHORT).show()
                    }
                    onDismiss()
                }) { Text("Open Account page") }
            } else {
                TextButton(onClick = onDismiss) { Text(if (state is SendToKindle.UiState.Running) "Hide" else "OK") }
            }
        },
        dismissButton = if (state is SendToKindle.UiState.NoAddress && state.accountUrl != null) {
            { TextButton(onClick = onDismiss) { Text("Not now") } }
        } else null,
    )
}

/** "Download ePub": checking, building, then saving, or why not. Nothing while the picker is open. */
@Composable
private fun EpubDialog(state: EpubDownload.UiState, progress: Float?, onDismiss: () -> Unit) {
    val line = when (state) {
        EpubDownload.UiState.Checking -> EpubDownload.CHECKING
        EpubDownload.UiState.Building -> EpubDownload.BUILDING
        EpubDownload.UiState.Saving -> EpubDownload.SAVING
        is EpubDownload.UiState.Failed -> state.message
        else -> return
    }
    val failed = state is EpubDownload.UiState.Failed
    AlertDialog(
        // A tap beside the dialog must not give up a file being saved.
        onDismissRequest = { if (state != EpubDownload.UiState.Saving) onDismiss() },
        title = { Text(EpubDownload.MENU_LABEL) },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
                Row(
                    verticalAlignment = Alignment.CenterVertically,
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    modifier = Modifier.semantics(mergeDescendants = true) { liveRegion = LiveRegionMode.Polite },
                ) {
                    if (!failed) CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp)
                    Text(line, color = if (failed) MaterialTheme.colorScheme.error else LocalContentColor.current)
                }
                if (state == EpubDownload.UiState.Building) Text(EpubDownload.BUILDING_NOTE, style = MaterialTheme.typography.bodySmall)
                if (state == EpubDownload.UiState.Saving && progress != null) LinearProgressIndicator(progress = { progress }, modifier = Modifier.fillMaxWidth())
            }
        },
        confirmButton = {
            TextButton(onClick = onDismiss) {
                Text(if (failed) "OK" else if (state == EpubDownload.UiState.Building) "Close" else "Cancel")
            }
        },
    )
}

/** List items above the first chapter row (for "jump to first unread"). */
private fun headerItems(model: NovelViewModel): Int {
    var count = 2 // header (or its placeholder) + chapters title
    if (model.highlights.isNotEmpty() && model.chapterSearch.isEmpty()) {
        count += 1 + model.highlights.size + if (model.hasMoreHighlights) 1 else 0
    }
    return count
}

@Composable
private fun SectionHeader(title: String, trailing: String? = null) {
    Row(Modifier.fillMaxWidth().padding(start = 16.dp, end = 16.dp, top = 24.dp, bottom = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        Text(title, style = MaterialTheme.typography.titleMedium, modifier = Modifier.weight(1f).semantics { heading() })
        trailing?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
    }
}

@Composable
private fun EmptyNote(text: String) {
    Text(text, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.readableWidth().padding(16.dp))
}

@Composable
private fun NovelHeader(summary: NovelSummary, detail: NovelDetail?, wide: Boolean, onAuthor: ((String) -> Unit)?) {
    var expanded by rememberSaveable { mutableStateOf(false) }
    Column(verticalArrangement = Arrangement.spacedBy(14.dp), modifier = Modifier.padding(top = 8.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(16.dp)) {
            Cover(summary.coverLargeUrl ?: summary.coverUrl, summary.name, Modifier.width(if (wide) 180.dp else 120.dp), corner = 8.dp)
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                // A long title stops at three lines so Continue stays on the first screen; a tap shows all of it.
                ClampedTitle(
                    summary.name,
                    lines = TitleClamp.SERIES_LINES,
                    style = if (wide) MaterialTheme.typography.headlineMedium else MaterialTheme.typography.headlineSmall,
                )
                summary.authorOrNull?.let { AuthorLine(it, onAuthor) }
                // Wraps rather than clips when the badges and the origin caption don't fit (narrow screens, large text).
                FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    StateBadge(summary.state, summary.stateLabel)
                    OriginBadge(summary, Modifier.align(Alignment.CenterVertically))
                    // Books carry no origin (no source or translation info).
                    summary.origin?.takeUnless { summary.isBook }?.let {
                        Text(
                            it,
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                            maxLines = 1,
                            modifier = Modifier.align(Alignment.CenterVertically),
                        )
                    }
                }
                if (summary.isPaged || summary.isBook) {
                    // "Comic · 2019", without the year when the name already ends with it.
                    val year = if (summary.isComic) SeriesYear.shown(summary.name, detail?.extras?.startYear) else null
                    Text(listOfNotNull(au.com.atomicinsights.novarr.api.Medium.label(summary.medium), year).joinToString(" · "), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                // Last, so nothing above it moves when the detail arrives after the summary.
                detail?.extras?.catalogueLinks?.let { CatalogueLinksLine(it) }
            }
        }
        if (summary.tags.isNotEmpty()) {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                summary.tags.forEach { tag ->
                    Text(
                        tag.name,
                        style = MaterialTheme.typography.labelMedium,
                        modifier = Modifier
                            .background(MaterialTheme.colorScheme.surfaceContainerHigh, CircleShape)
                            .padding(horizontal = 10.dp, vertical = 4.dp),
                    )
                }
            }
        }
        detail?.description?.let { synopsis ->
            Column {
                Text(
                    synopsis,
                    style = MaterialTheme.typography.bodyMedium.copy(fontFamily = au.com.atomicinsights.novarr.ui.theme.BrandFonts.Literata),
                    maxLines = if (expanded) Int.MAX_VALUE else 4,
                    overflow = TextOverflow.Ellipsis,
                )
                TextButton(onClick = { expanded = !expanded }, contentPadding = PaddingValues(0.dp)) { Text(if (expanded) "Less" else "More") }
            }
        }
    }
}

@Composable
private fun ProgressBlock(summary: NovelSummary) {
    Column(verticalArrangement = Arrangement.spacedBy(10.dp), modifier = Modifier.semantics(mergeDescendants = true) {}) {
        Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Row {
                Text("Read", style = MaterialTheme.typography.labelLarge, modifier = Modifier.weight(1f))
                Text(
                    "${summary.chaptersRead} / ${summary.chaptersTotal} · ${summary.readPercent}%",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            ProgressLine(summary.readFraction)
        }
        Column(verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Row {
                Text("On server", style = MaterialTheme.typography.labelLarge, modifier = Modifier.weight(1f))
                Text(
                    "${summary.chaptersDownloaded} / ${summary.chaptersTotal} · ${summary.downloadPercent}%",
                    style = MaterialTheme.typography.bodySmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
            ProgressLine(summary.downloadPercent / 100f, color = MaterialTheme.colorScheme.secondary)
        }
    }
}

@Composable
private fun PrimaryButton(summary: NovelSummary, unit: MediumUnit, action: ContinueButton.Action?, onOpen: (ContinueButton.Action) -> Unit) {
    if (action != null) {
        Button(onClick = { onOpen(action) }, modifier = Modifier.fillMaxWidth().heightIn(min = 52.dp)) {
            // "Continue · <chapter>": a long chapter title ends in an ellipsis rather than a second line.
            Text(action.label, style = MaterialTheme.typography.titleSmall, maxLines = 1, overflow = TextOverflow.Ellipsis)
        }
    } else {
        Text(
            if (summary.finished) "You've read everything here." else "No ${unit.plural} downloaded on the server yet.",
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.fillMaxWidth(),
        )
    }
}

@Composable
private fun DownloadBlock(model: NovelViewModel, unit: MediumUnit, reachable: Boolean, onDownload: (unreadOnly: Boolean) -> Unit, onRemove: () -> Unit) {
    val app = LocalApp.current
    val jobs by app.downloads.jobs.collectAsStateWithLifecycle()
    val messages by app.downloads.messages.collectAsStateWithLifecycle()
    val waitingForWifi by app.downloads.waitingForWifi.collectAsStateWithLifecycle()
    val job = jobs[model.novelId]
    var menu by remember { mutableStateOf(false) }
    if (job != null) {
        Column(verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(ChapterDownloads.progressText(job.done + job.failed, job.total, waitingForWifi), style = MaterialTheme.typography.bodySmall, modifier = Modifier.weight(1f))
                TextButton(onClick = { app.downloads.cancel(model.novelId) }) { Text("Cancel") }
            }
            LinearProgressIndicator(progress = { job.fraction }, modifier = Modifier.fillMaxWidth())
        }
        return
    }
    val offline = model.cachedIds.size
    Column {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Icon(
                if (offline == 0) Icons.Outlined.CloudDownload else Icons.Outlined.DownloadDone,
                contentDescription = null,
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.size(18.dp),
            )
            Text(
                if (offline == 0) "  Not available offline" else "  ${unit.count(offline)} on this device",
                style = MaterialTheme.typography.bodySmall,
                color = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.weight(1f),
            )
            Box {
                TextButton(onClick = { menu = true }, enabled = model.chapters.isNotEmpty() && reachable) {
                    Icon(Icons.Outlined.DownloadForOffline, contentDescription = null, modifier = Modifier.size(18.dp))
                    Text(" Download")
                }
                DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                    DropdownMenuItem(text = { Text("Download all ${unit.plural}") }, onClick = { menu = false; onDownload(false) })
                    if (ContinueButton.hasUnread(model.chapters)) {
                        DropdownMenuItem(text = { Text("Download unread ${unit.plural}") }, onClick = { menu = false; onDownload(true) })
                    }
                    if (offline > 0) DropdownMenuItem(text = { Text("Remove downloads") }, onClick = { menu = false; onRemove() })
                }
            }
        }
        messages[model.novelId]?.let { Text(it, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun ChapterRow(
    chapter: ChapterListItem,
    /** The row's title: the chapter's label, or "Chapter 12" / "Issue 7" without one. */
    label: String,
    unit: MediumUnit,
    offline: Boolean,
    modifier: Modifier,
    onOpen: () -> Unit,
    onToggleRead: () -> Unit,
    onReadUpTo: () -> Unit,
    onUnreadFrom: () -> Unit,
) {
    var menu by remember { mutableStateOf(false) }
    val toggleLabel = if (chapter.read) "Mark as unread" else "Mark as read"
    Row(
        modifier
            .combinedClickable(role = Role.Button, onLongClick = { menu = true }, onLongClickLabel = "${unit.capitalised} options", onClick = onOpen)
            .heightIn(min = 56.dp)
            .padding(start = 16.dp, end = 4.dp, top = 6.dp, bottom = 6.dp)
            .semantics(mergeDescendants = true) {
                stateDescription = if (chapter.read) "Read" else "Unread"
                customActions = listOf(
                    CustomAccessibilityAction(toggleLabel) { onToggleRead(); true },
                    CustomAccessibilityAction("Mark read up to here") { onReadUpTo(); true },
                    CustomAccessibilityAction("Mark unread from here") { onUnreadFrom(); true },
                )
            },
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(
            Modifier
                .size(8.dp)
                .background(if (chapter.read || !chapter.downloaded) androidx.compose.ui.graphics.Color.Transparent else MaterialTheme.colorScheme.primary, CircleShape),
        )
        Spacer(Modifier.width(10.dp))
        Column(Modifier.weight(1f)) {
            Text(
                label,
                style = MaterialTheme.typography.bodyLarge,
                color = if (chapter.read) MaterialTheme.colorScheme.onSurfaceVariant else MaterialTheme.colorScheme.onSurface,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
            )
            chapterSubtitle(chapter)?.let {
                Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
        }
        chapter.readProgress?.takeIf { it in 1..99 && !chapter.read }?.let {
            Text("$it%", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
        if (offline) {
            Icon(
                Icons.Outlined.DownloadDone,
                contentDescription = "Available offline",
                tint = MaterialTheme.colorScheme.onSurfaceVariant,
                modifier = Modifier.padding(start = 6.dp).size(18.dp),
            )
        }
        Box {
            IconButton(onClick = { menu = true }) { Icon(Icons.Outlined.MoreVert, contentDescription = "Options for $label") }
            DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                DropdownMenuItem(text = { Text(toggleLabel) }, onClick = { menu = false; onToggleRead() })
                DropdownMenuItem(text = { Text("Mark read up to here") }, onClick = { menu = false; onReadUpTo() })
                DropdownMenuItem(text = { Text("Mark unread from here") }, onClick = { menu = false; onUnreadFrom() })
            }
        }
    }
}

/** A run of a comic's issues that are not in the library: a quiet line in the list, not a button. */
@Composable
private fun MissingIssuesRow(label: String, modifier: Modifier) {
    Row(
        modifier.heightIn(min = 40.dp).padding(start = 34.dp, end = 16.dp, top = 4.dp, bottom = 4.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(label, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, fontStyle = FontStyle.Italic)
    }
}

/** A chapter row's second line (note, not downloaded, length); shared with the reader's chapter list. */
internal fun chapterSubtitle(chapter: ChapterListItem): String? {
    val parts = buildList {
        if (chapter.note) add("Note")
        if (!chapter.downloaded) add(chapter.reason?.takeIf { it.isNotBlank() } ?: "Not downloaded yet")
        chapter.wordCount?.takeIf { it > 0 }?.let { add("%,d words".format(it)) }
        chapter.pageCount?.takeIf { it > 0 }?.let { add("$it pages") }
    }
    return parts.takeIf { it.isNotEmpty() }?.joinToString(" · ")
}
