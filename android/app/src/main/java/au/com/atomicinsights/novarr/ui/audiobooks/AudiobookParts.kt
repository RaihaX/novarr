package au.com.atomicinsights.novarr.ui.audiobooks

import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.ui.semantics.stateDescription
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.ui.components.LabelBadge
import au.com.atomicinsights.novarr.ui.components.LanguageBadge
import au.com.atomicinsights.novarr.ui.lists.SelectedMark
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyRow
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.SnackbarDuration
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.SnackbarResult
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalHapticFeedback
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.async
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.domain.AudiobookMark
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.ProgressLine

/**
 * A cover with the title, the length or time left, and progress along its
 * bottom. With [onLongClick] it takes part in Listen's multi-select.
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
fun AudiobookTile(
    item: AudiobookSummary,
    modifier: Modifier = Modifier,
    selected: Boolean = false,
    onLongClick: (() -> Unit)? = null,
    longClickLabel: String = "Select",
    /** Owner: it has no book yet ([AudiobookMatch.needsMatch]): a "Not matched" label under the title. */
    notMatched: Boolean = false,
    onClick: () -> Unit,
) {
    Column(
        modifier
            .then(
                if (onLongClick != null) {
                    Modifier.combinedClickable(onClickLabel = "Listen", role = Role.Button, onClick = onClick, onLongClick = onLongClick, onLongClickLabel = longClickLabel)
                } else {
                    Modifier.clickable(onClickLabel = "Listen", role = Role.Button, onClick = onClick)
                },
            )
            .semantics(mergeDescendants = true) { if (onLongClick != null) stateDescription = if (selected) "Selected" else "" },
        verticalArrangement = Arrangement.spacedBy(6.dp),
    ) {
        Box {
            Cover(item.coverUrl, item.title) {
                if (item.started && item.progress?.finished != true) {
                    Box(Modifier.align(Alignment.BottomCenter).padding(6.dp)) {
                        ProgressLine(item.fraction, color = Color.White, track = Color.Black.copy(alpha = 0.35f))
                    }
                }
            }
            SelectedMark(selected)
        }
        Text(item.title, style = MaterialTheme.typography.labelLarge, maxLines = 2, overflow = TextOverflow.Ellipsis)
        // Not in the library's language: its language, by name.
        LanguageBadge(item.foreignLanguage)
        if (notMatched) LabelBadge(AudiobookMatch.NOT_MATCHED)
        item.seriesLabel?.let {
            Text(it, style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 1, overflow = TextOverflow.Ellipsis)
        }
        Text(
            caption(item),
            style = MaterialTheme.typography.labelSmall,
            color = if (item.progress?.finished == true) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurfaceVariant,
            maxLines = 1,
            overflow = TextOverflow.Ellipsis,
        )
    }
}

/** "FINISHED", "3 h 12 min left" or the book's length. */
fun caption(item: AudiobookSummary): String {
    val progress = item.progress
    return when {
        progress?.finished == true -> "FINISHED"
        item.started && item.durationMs > 0 -> "${ListeningSync.length(item.durationMs - progress!!.positionMs)} left"
        item.durationMs > 0 -> ListeningSync.length(item.durationMs)
        else -> "AUDIOBOOK"
    }
}

/**
 * Home's and the Audiobooks screen's "Continue listening" row. With
 * [onMark], holding a cover offers "Mark as unread" / "Mark as finished".
 */
@Composable
fun ContinueListeningRow(
    items: List<AudiobookSummary>,
    wide: Boolean,
    onMark: ((AudiobookSummary, AudiobookMark) -> Unit)? = null,
    onOpen: (AudiobookSummary) -> Unit,
) {
    val haptics = LocalHapticFeedback.current
    LazyRow(horizontalArrangement = Arrangement.spacedBy(14.dp)) {
        items(items, key = { it.id }) { item ->
            var menu by remember { mutableStateOf(false) }
            val offer = AudiobookMarks.offer(item.progress)
            Box {
                AudiobookTile(
                    item,
                    Modifier.width(if (wide) 130.dp else 108.dp),
                    onLongClick = if (onMark != null && offer.any) ({ haptics.performHapticFeedback(HapticFeedbackType.LongPress); menu = true }) else null,
                    longClickLabel = MARK_OPTIONS,
                ) { onOpen(item) }
                if (onMark != null) {
                    DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                        AudiobookMarkItems(offer) { menu = false; onMark(item, it) }
                    }
                }
            }
        }
    }
}

/** The long-press label for an audiobook's mark menu. */
const val MARK_OPTIONS = "Listening options"

/** "Mark as unread" / "Mark as finished", as [offer] allows, for a menu. */
@Composable
fun AudiobookMarkItems(offer: AudiobookMarks.Offer, onMark: (AudiobookMark) -> Unit) {
    if (offer.unread) DropdownMenuItem(text = { Text("Mark as unread") }, onClick = { onMark(AudiobookMark.Unread) })
    if (offer.finished) DropdownMenuItem(text = { Text("Mark as finished") }, onClick = { onMark(AudiobookMark.Finished) })
}

/**
 * Marks audiobooks unread or finished ([ListeningModel.mark], on the app's
 * scope so leaving the screen still records it) and confirms on [snackbar]
 * with Undo, which puts each back where it was.
 */
class AudiobookMarker internal constructor(
    private val app: AppModel,
    private val scope: CoroutineScope,
    private val snackbar: SnackbarHostState,
) {
    fun mark(id: Int, progress: AudiobookProgress?, mark: AudiobookMark) = mark(listOf(id to progress), mark)

    fun mark(targets: List<Pair<Int, AudiobookProgress?>>, mark: AudiobookMark) {
        if (targets.isEmpty()) return
        scope.launch {
            val made = app.scope.async { targets.mapNotNull { (id, progress) -> app.listening.mark(id, mark, progress) } }.await()
            if (made.isEmpty()) {
                snackbar.showSnackbar("Not connected.")
                return@launch
            }
            val result = snackbar.showSnackbar(AudiobookMarks.message(mark, made.size), actionLabel = "Undo", duration = SnackbarDuration.Short)
            if (result == SnackbarResult.ActionPerformed) app.scope.launch { made.forEach { app.listening.undo(it) } }
        }
    }
}

@Composable
fun rememberAudiobookMarker(snackbar: SnackbarHostState): AudiobookMarker {
    val app = LocalApp.current
    val scope = rememberCoroutineScope()
    return remember(app, scope, snackbar) { AudiobookMarker(app, scope, snackbar) }
}
