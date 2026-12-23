package au.com.atomicinsights.novarr.ui.reader

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.Clear
import androidx.compose.material.icons.outlined.DownloadDone
import androidx.compose.material.icons.outlined.Search
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.rememberModalBottomSheetState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.domain.ChapterList
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.ui.components.LoadingIndicator
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.novel.chapterSubtitle
import au.com.atomicinsights.novarr.ui.theme.LocalEink

/**
 * The reader's chapter list: the book's title, a search field, then every
 * chapter in reading order, opened scrolled so the chapter being read sits
 * in the middle. Choosing a chapter closes the sheet and opens it as
 * Next/Previous chapter do ([BaseReaderViewModel.open]); choosing the open
 * one just closes it.
 *
 * The search finds what the book page's chapter search finds
 * ([ChapterList.search]: a chapter number or words of the title). The field
 * isn't focused when the sheet opens, so no keyboard covers the list on its
 * own (slow to appear on a Boox); with a query the results show from the
 * top, and clearing it goes back to the whole list around the current
 * chapter. The sheet keeps its content above the keyboard itself (its
 * content insets are the safe drawing area, the keyboard included).
 *
 * A modal sheet, like the reading settings: it is a window of its own, so
 * while it is open page keys go to it, not to the page behind it (the
 * reader's PageKeyFrame only sees keys while the reader's window has focus).
 * E-ink: [NovarrBottomSheet]'s instant, scrim-less sheet.
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ChapterListSheet(model: BaseReaderViewModel, title: String, onDismiss: () -> Unit) {
    val eink = LocalEink.current
    LaunchedEffect(Unit) { model.loadChapterList() }
    val sheetState = rememberModalBottomSheetState(skipPartiallyExpanded = true)
    val scope = rememberCoroutineScope()
    val chapters = model.chapterList
    val current = model.chapterId
    var query by rememberSaveable { mutableStateOf("") }
    // What the search found; null without a query (the whole list shows).
    var found by remember { mutableStateOf<List<ChapterListItem>?>(null) }
    LaunchedEffect(chapters) {
        snapshotFlow { query.trim() }.collectLatest { search ->
            if (search.isEmpty() || chapters == null) {
                found = null
                return@collectLatest
            }
            // A short pause while typing, then the filter off the main thread: thousands of rows
            // are folded and compared per search. collectLatest drops a search overtaken by a keystroke.
            delay(SEARCH_PAUSE_MS)
            found = withContext(Dispatchers.Default) { ChapterList.search(chapters, search) }
        }
    }

    fun choose(id: Int) {
        // A jump from the list never marks the chapter being left as read (ReadMark.finishesOnOpen:
        // only Next does), even when the chapter chosen happens to be the next one.
        if (id != current) model.open(id, finishing = false)
        // The sheet closes in its own time; the chapter is already loading behind it.
        if (eink) onDismiss() else scope.launch { sheetState.hide() }.invokeOnCompletion { onDismiss() }
    }

    ReloadWhenServerAnswers(
        model.chapterListRetry,
        showingSaved = false,
        showingError = chapters == null && model.chapterListError != null,
        reload = model::loadChapterList,
    )

    NovarrBottomSheet(onDismissRequest = onDismiss, sheetState = sheetState) {
        // This sheet's own window: its keyboard, not the reader's.
        val keyboard = LocalSoftwareKeyboardController.current
        val pick: (Int) -> Unit = { id -> keyboard?.hide(); choose(id) }
        // While searching the sheet keeps its full height, so it doesn't jump with each keystroke.
        Column(Modifier.then(if (query.isNotBlank()) Modifier.fillMaxHeight() else Modifier).padding(bottom = 16.dp)) {
            Text(
                title.ifBlank { model.unit.capitalisedPlural },
                style = MaterialTheme.typography.titleLarge,
                maxLines = 2,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.padding(horizontal = 20.dp).padding(bottom = 8.dp).semantics { heading() },
            )
            if (!chapters.isNullOrEmpty()) {
                OutlinedTextField(
                    value = query,
                    onValueChange = { query = it },
                    placeholder = { Text("Search ${model.unit.plural}") },
                    leadingIcon = { Icon(Icons.Outlined.Search, contentDescription = null) },
                    trailingIcon = {
                        if (query.isNotEmpty()) {
                            IconButton(onClick = { query = "" }) { Icon(Icons.Outlined.Clear, contentDescription = "Clear search") }
                        }
                    },
                    singleLine = true,
                    shape = CircleShape,
                    keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
                    keyboardActions = KeyboardActions(onSearch = { keyboard?.hide() }),
                    modifier = Modifier.fillMaxWidth().padding(horizontal = 16.dp).padding(bottom = 8.dp),
                )
            }
            val results = found
            when {
                chapters == null && model.chapterListError != null -> Row(
                    Modifier.fillMaxWidth().padding(start = 20.dp, end = 8.dp, top = 8.dp, bottom = 8.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        model.chapterListError.orEmpty(),
                        style = MaterialTheme.typography.bodyMedium,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        maxLines = 1,
                        overflow = TextOverflow.Ellipsis,
                        modifier = Modifier.weight(1f),
                    )
                    TextButton(onClick = model::loadChapterList, modifier = Modifier.heightIn(min = 48.dp)) { Text("Retry") }
                }
                chapters == null -> Box(Modifier.fillMaxWidth().padding(vertical = 32.dp), contentAlignment = Alignment.Center) {
                    LoadingIndicator()
                }
                chapters.isEmpty() -> Note("No ${model.unit.plural} yet.")
                results != null && results.isEmpty() -> Note("No ${model.unit.plural} match “${query.trim()}”.")
                results != null -> FoundRows(results, current, model.offlineChapterIds, model.unit, eink, pick)
                // A separate branch from the results, so coming back from a search centres the current chapter again.
                else -> ChapterRows(chapters, current, model.offlineChapterIds, model.unit, eink, pick)
            }
        }
    }
}

/** How long typing must pause before the list is searched. */
private const val SEARCH_PAUSE_MS = 150L

@Composable
private fun Note(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.bodyMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.padding(horizontal = 20.dp, vertical = 16.dp),
    )
}

/** What a search found, from the top (back to the top for each new search). */
@Composable
private fun FoundRows(chapters: List<ChapterListItem>, current: Int, offline: Set<Int>, unit: MediumUnit, eink: Boolean, onChoose: (Int) -> Unit) {
    val list = rememberLazyListState()
    LaunchedEffect(chapters) { list.scrollToItem(0) }
    LazyColumn(state = list) {
        items(chapters, key = { it.id }) { chapter ->
            ChapterListRow(chapter, chapter.id == current, chapter.id in offline, unit, eink) { onChoose(chapter.id) }
        }
    }
}

/** The rows, opened with the current chapter in the middle (once: a quiet refresh doesn't move the list). */
@Composable
private fun ChapterRows(chapters: List<ChapterListItem>, current: Int, offline: Set<Int>, unit: MediumUnit, eink: Boolean, onChoose: (Int) -> Unit) {
    val currentIndex = remember(chapters, current) { chapters.indexOfFirst { it.id == current } }
    val list = rememberLazyListState(initialFirstVisibleItemIndex = currentIndex.coerceAtLeast(0))
    var centred by remember { mutableStateOf(false) }
    LaunchedEffect(currentIndex) {
        if (centred || currentIndex < 0) return@LaunchedEffect
        // Measured with the current row at the top: how many whole rows fit.
        val info = snapshotFlow { list.layoutInfo }.first { it.visibleItemsInfo.isNotEmpty() }
        val whole = info.visibleItemsInfo.count { it.offset + it.size <= info.viewportEndOffset }
        list.scrollToItem(ChapterList.firstVisibleForCentre(currentIndex, chapters.size, whole))
        centred = true
    }
    LazyColumn(state = list) {
        items(chapters, key = { it.id }) { chapter ->
            ChapterListRow(chapter, chapter.id == current, chapter.id in offline, unit, eink) { onChoose(chapter.id) }
        }
    }
}

/**
 * One chapter, as the book page shows it (the unread dot, the title, its
 * second line, part-read percentage, "Available offline"), without the
 * book page's read/unread menu. The chapter being read is marked: a tint,
 * or a black outline on e-ink, and "Reading now".
 */
@Composable
private fun ChapterListRow(chapter: ChapterListItem, current: Boolean, offline: Boolean, unit: MediumUnit, eink: Boolean, onClick: () -> Unit) {
    val scheme = MaterialTheme.colorScheme
    val subtitle = listOfNotNull("Reading now".takeIf { current }, chapterSubtitle(chapter)).joinToString(" · ").ifEmpty { null }
    Row(
        Modifier
            .fillMaxWidth()
            .then(
                when {
                    !current -> Modifier
                    eink -> Modifier.padding(horizontal = 8.dp).border(1.dp, scheme.onSurface)
                    else -> Modifier.background(scheme.primary.copy(alpha = 0.12f))
                },
            )
            .clickable(role = Role.Button, onClick = onClick)
            .heightIn(min = 48.dp)
            .padding(start = if (current && eink) 12.dp else 20.dp, end = if (current && eink) 8.dp else 16.dp, top = 6.dp, bottom = 6.dp)
            .semantics(mergeDescendants = true) {
                selected = current
                stateDescription = if (chapter.read) "Read" else "Unread"
            },
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(Modifier.size(8.dp).background(if (chapter.read || !chapter.downloaded) Color.Transparent else scheme.primary, CircleShape))
        Spacer(Modifier.width(10.dp))
        Column(Modifier.weight(1f)) {
            Text(
                unit.label(chapter.label, chapter.chapter),
                style = MaterialTheme.typography.bodyLarge,
                fontWeight = if (current) FontWeight.SemiBold else null,
                color = if (chapter.read && !current) scheme.onSurfaceVariant else scheme.onSurface,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
            )
            subtitle?.let {
                Text(it, style = MaterialTheme.typography.bodySmall, color = scheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
        }
        chapter.readProgress?.takeIf { it in 1..99 && !chapter.read }?.let {
            Text("$it%", style = MaterialTheme.typography.labelSmall, color = scheme.onSurfaceVariant, modifier = Modifier.padding(start = 6.dp))
        }
        if (offline) {
            Icon(
                Icons.Outlined.DownloadDone,
                contentDescription = "Available offline",
                tint = scheme.onSurfaceVariant,
                modifier = Modifier.padding(start = 6.dp).size(18.dp),
            )
        }
    }
}
