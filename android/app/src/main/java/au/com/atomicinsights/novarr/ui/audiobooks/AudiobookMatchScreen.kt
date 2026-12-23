package au.com.atomicinsights.novarr.ui.audiobooks

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.BookMatch
import au.com.atomicinsights.novarr.api.BookMatches
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.domain.AudiobookMatchOutcome
import au.com.atomicinsights.novarr.ui.AudiobookMatchRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.EmptyState
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.OfflinePill
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.LabelBadge
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.components.readableWidth

/**
 * Owner: "Match to a book" for one audiobook, a full screen like Requests'
 * search (the app's search-and-pick screen): the Title and Author boxes,
 * the library's books with "It's this one", "Ask for the ebook" and "Keep it
 * on its own". Matched, it closes and the screen below confirms it
 * ([au.com.atomicinsights.novarr.app.AppModel.audiobookMatchOutcome]).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun AudiobookMatchScreen(nav: NavController, route: AudiobookMatchRoute) {
    val app = LocalApp.current
    val model = viewModel { AudiobookMatchViewModel(app, route.id) }
    ReloadWhenServerAnswers(model.retry, showingSaved = false, showingError = model.match.failure != null) { model.search() }
    val match = model.match
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val snackbar = remember { SnackbarHostState() }
    val focus = LocalFocusManager.current
    val wide = isWide()
    val audiobook = AudiobookSummary(route.id, title = route.title, author = route.author.ifBlank { null }, durationMs = route.durationMs)

    LaunchedEffect(match.notice) {
        match.notice?.let { snackbar.showSnackbar(it) }
        match.notice = null
    }
    // The ebook asked for: the audiobook's page shows it once this screen closes.
    LaunchedEffect(match.changed) {
        if (match.changed && app.audiobookMatchOutcome.value?.audiobookId != route.id) {
            app.audiobookMatchOutcome.value = AudiobookMatchOutcome(route.id, "", matched = false)
        }
    }
    // Matched or kept on its own: back to where it was opened, which confirms it.
    LaunchedEffect(match.done) {
        val done = match.done ?: return@LaunchedEffect
        app.audiobookMatchOutcome.value = AudiobookMatchOutcome(route.id, done, matched = true)
        nav.popBackStack()
    }

    fun search() {
        focus.clearFocus()
        model.search()
    }

    Scaffold(
        topBar = {
            TopAppBar(
                title = { Text(AudiobookMatch.ACTION) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        LazyColumn(
            Modifier.fillMaxSize().padding(padding),
            contentPadding = PaddingValues(horizontal = if (wide) 28.dp else 16.dp, vertical = 12.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp),
        ) {
            if (!reachable) {
                item(key = "offline") {
                    Box(Modifier.fillMaxWidth(), contentAlignment = Alignment.Center) { OfflinePill(text = "Offline · matching needs a connection") }
                }
            }
            // Which audiobook this is.
            item(key = "audiobook") {
                Column(Modifier.readableWidth(), verticalArrangement = Arrangement.spacedBy(2.dp)) {
                    Text(audiobook.title, style = MaterialTheme.typography.titleMedium, modifier = Modifier.semantics { heading() })
                    Text(AudiobookMatch.about(audiobook), style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
            item(key = "form") {
                Column(Modifier.readableWidth(), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    OutlinedTextField(
                        value = match.title,
                        onValueChange = { match.title = it.take(255) },
                        label = { Text(AudiobookMatch.TITLE_LABEL) },
                        singleLine = true,
                        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                        keyboardActions = KeyboardActions(onSearch = { if (match.canSearch) search() }),
                        modifier = Modifier.fillMaxWidth(),
                    )
                    OutlinedTextField(
                        value = match.author,
                        onValueChange = { match.author = it.take(255) },
                        label = { Text(AudiobookMatch.AUTHOR_LABEL) },
                        singleLine = true,
                        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                        keyboardActions = KeyboardActions(onSearch = { if (match.canSearch) search() }),
                        modifier = Modifier.fillMaxWidth(),
                    )
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                        Button(onClick = ::search, enabled = match.canSearch && reachable) {
                            Icon(Icons.Outlined.Search, contentDescription = null, modifier = Modifier.size(18.dp))
                            Text(AudiobookMatch.SEARCH, modifier = Modifier.padding(start = 8.dp))
                        }
                        if (match.loading && match.results != null) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                    }
                }
            }
            val results = match.results
            when {
                match.failure != null -> item(key = "failed") {
                    LoadFailed(AudiobookMatch.failedTitle(match.failure), match.failure.orEmpty()) { model.search() }
                }
                results == null -> item(key = "loading") { CenteredProgress() }
                results.books.isEmpty() -> item(key = "empty") {
                    EmptyState(AudiobookMatch.NO_MATCH, AudiobookMatch.noMatchHint(results), Icons.Outlined.Search)
                }
                else -> {
                    if (AudiobookMatch.closest(results)) {
                        item(key = "closest") {
                            Text(
                                AudiobookMatch.CLOSEST,
                                style = MaterialTheme.typography.titleSmall,
                                modifier = Modifier.readableWidth().semantics { heading() },
                            )
                        }
                    }
                    items(results.books, key = { "book:${it.id}" }) { book ->
                        BookMatchRow(
                            book,
                            primary = results.exact,
                            enabled = match.busy == null && reachable,
                            working = match.busy == AudiobookMatchModel.Busy.Pick(book.id),
                        ) { model.pick(book) }
                    }
                }
            }
            if (results != null) {
                item(key = "ask") {
                    Column(Modifier.readableWidth().padding(top = 8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                        HorizontalDivider()
                        AskEbook(results, match, reachable, onAsk = { focus.clearFocus(); model.askEbook() })
                    }
                }
                item(key = "keep") {
                    Row(Modifier.readableWidth(), verticalAlignment = Alignment.CenterVertically) {
                        TextButton(onClick = { model.keepOnItsOwn() }, enabled = match.busy == null && reachable) { Text(AudiobookMatch.KEEP) }
                        if (match.busy == AudiobookMatchModel.Busy.Keep) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                    }
                }
            }
        }
    }
}

/** A book of the library: cover, title, author, series, "Has an audiobook", and "It's this one". */
@Composable
private fun BookMatchRow(book: BookMatch, primary: Boolean, enabled: Boolean, working: Boolean, onPick: () -> Unit) {
    Row(Modifier.readableWidth(), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        Cover(book.coverUrl, book.titleOrUntitled, Modifier.width(56.dp), corner = 4.dp)
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(2.dp)) {
            Column(Modifier.semantics(mergeDescendants = true) {}, verticalArrangement = Arrangement.spacedBy(2.dp)) {
                Text(book.titleOrUntitled, style = MaterialTheme.typography.titleSmall, maxLines = 3, overflow = TextOverflow.Ellipsis)
                book.authorOrNull?.let {
                    Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                book.seriesLabel?.let {
                    Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
                if (book.hasAudiobook) Box(Modifier.padding(top = 2.dp)) { LabelBadge(AudiobookMatch.HAS_AUDIOBOOK) }
            }
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                val label = Modifier.semantics { contentDescription = AudiobookMatch.pickDescription(book.titleOrUntitled) }
                // Only the closest books: the secondary style, so nothing looks certain.
                if (primary) {
                    Button(onClick = onPick, enabled = enabled, modifier = label) { Text(AudiobookMatch.PICK) }
                } else {
                    OutlinedButton(onClick = onPick, enabled = enabled, modifier = label) { Text(AudiobookMatch.PICK) }
                }
                if (working) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
            }
        }
    }
}

/** "Ask for the ebook" with its line, or the line saying it has been asked for. */
@Composable
private fun AskEbook(results: BookMatches, match: AudiobookMatchModel, online: Boolean, onAsk: () -> Unit) {
    val asked = results.askedEbook
    if (asked != null) {
        Text(AudiobookMatch.asked(asked.title), style = MaterialTheme.typography.bodyMedium)
        return
    }
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        val enabled = match.canAsk && online
        if (AudiobookMatch.askIsPrimary(results)) {
            Button(onClick = onAsk, enabled = enabled) { Text(AudiobookMatch.ASK) }
        } else {
            OutlinedButton(onClick = onAsk, enabled = enabled) { Text(AudiobookMatch.ASK) }
        }
        if (match.busy == AudiobookMatchModel.Busy.Ask) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
    }
    Text(AudiobookMatch.ASK_HINT, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
}
