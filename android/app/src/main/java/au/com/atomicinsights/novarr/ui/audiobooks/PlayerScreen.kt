package au.com.atomicinsights.novarr.ui.audiobooks

import android.os.SystemClock
import android.view.HapticFeedbackConstants
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.List
import androidx.compose.material.icons.filled.Pause
import androidx.compose.material.icons.filled.PlayArrow
import androidx.compose.material.icons.filled.SkipNext
import androidx.compose.material.icons.filled.SkipPrevious
import androidx.compose.material.icons.outlined.Bedtime
import androidx.compose.material.icons.outlined.BookmarkAdd
import androidx.compose.material.icons.outlined.Bookmarks
import androidx.compose.material.icons.outlined.DeleteOutline
import androidx.compose.material.icons.outlined.DownloadDone
import androidx.compose.material.icons.outlined.DownloadForOffline
import androidx.compose.material.icons.outlined.Forward10
import androidx.compose.material.icons.outlined.Forward30
import androidx.compose.material.icons.outlined.KeyboardArrowDown
import androidx.compose.material.icons.outlined.MoreVert
import androidx.compose.material.icons.outlined.Replay
import androidx.compose.material.icons.outlined.Replay10
import androidx.compose.material.icons.outlined.Replay30
import androidx.compose.material.icons.outlined.Speed
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.FilledIconButton
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Slider
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.LocalView
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.Constraints
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.navigation.NavController
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlin.math.roundToInt
import au.com.atomicinsights.novarr.app.Notifications
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.BigButton
import au.com.atomicinsights.novarr.domain.PlayerFit
import au.com.atomicinsights.novarr.domain.PlayerSliders
import au.com.atomicinsights.novarr.domain.TitleClamp
import au.com.atomicinsights.novarr.ui.components.CatalogueLinksLine
import au.com.atomicinsights.novarr.ui.components.ClampedTitle
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.SleepTimer
import au.com.atomicinsights.novarr.playback.AudiobookDownloadState
import au.com.atomicinsights.novarr.playback.NowPlaying
import au.com.atomicinsights.novarr.store.ListeningPrefs
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.ui.AudiobookMatchRoute
import au.com.atomicinsights.novarr.ui.NovelRoute
import au.com.atomicinsights.novarr.ui.components.CenteredProgress
import au.com.atomicinsights.novarr.ui.components.Cover
import au.com.atomicinsights.novarr.ui.components.LanguageBadge
import au.com.atomicinsights.novarr.ui.components.LoadFailed
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.components.formatBytes
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.components.rememberNotificationPermissionRequest
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.runtime.saveable.rememberSaveable
import au.com.atomicinsights.novarr.domain.FoldPosture
import au.com.atomicinsights.novarr.ui.components.LocalFold

private enum class PlayerSheet { SPEED, SLEEP, CHAPTERS, BOOKMARKS }

/** The full-screen player for audiobook [audiobookId]; it opens it (paused, at its resume position) if another is loaded. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun PlayerScreen(nav: NavController, audiobookId: Int) {
    val app = LocalApp.current
    val listening = app.listening
    val nowPlaying by listening.nowPlaying.collectAsStateWithLifecycle()
    val openError by listening.lastError.collectAsStateWithLifecycle()
    val prefs by app.prefs.listening.collectAsStateWithLifecycle(ListeningPrefs())
    val scope = rememberCoroutineScope()
    val snackbar = remember { SnackbarHostState() }
    val marker = rememberAudiobookMarker(snackbar)
    // An open sheet stays open when the device is folded, unfolded or turned.
    var sheet by rememberSaveable { mutableStateOf<PlayerSheet?>(null) }
    var menu by remember { mutableStateOf(false) }
    var confirmDelete by remember { mutableStateOf(false) }
    val context = androidx.compose.ui.platform.LocalContext.current
    val askNotifications = rememberNotificationPermissionRequest { listening.play() }
    val askForDownload = rememberNotificationPermissionRequest()

    // Already loaded and paused, it stays, but its place is checked with the server; playing, nothing happens to it.
    LaunchedEffect(audiobookId) { listening.open(audiobookId, play = false) }
    // Back from Match to a book: this audiobook again (its book, the asked-for line) and the confirmation.
    val matchOutcome by app.audiobookMatchOutcome.collectAsStateWithLifecycle()
    var matchNotice by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(matchOutcome) {
        val outcome = matchOutcome?.takeIf { it.audiobookId == audiobookId } ?: return@LaunchedEffect
        app.audiobookMatchOutcome.value = null
        listening.reloadDetail(audiobookId)
        matchNotice = outcome.message.ifEmpty { null }
    }
    LaunchedEffect(matchNotice) {
        val notice = matchNotice ?: return@LaunchedEffect
        snackbar.showSnackbar(notice)
        matchNotice = null
    }
    val now = nowPlaying?.takeIf { it.id == audiobookId }
    ReloadWhenServerAnswers(listening.openRetry, showingSaved = false, showingError = now == null && openError != null) {
        listening.open(audiobookId, play = false)
    }
    val download by remember(audiobookId) { app.audiobookDownloads.state(audiobookId) }.collectAsStateWithLifecycle(AudiobookDownloadState.None)
    // Big button mode: the whole screen plays / pauses and nothing on it seeks (a reader who cannot look at the phone).
    val bigButton = prefs.bigButton && now != null
    // Its sheets cannot be reached from the mode; one left open when it starts is closed.
    // The leave hints start afresh each time.
    var lastBackAt by remember { mutableStateOf<Long?>(null) }
    var leaveHint by remember { mutableStateOf<BigButton.Hint?>(null) }
    var hintShownAt by remember { mutableLongStateOf(0L) }
    LaunchedEffect(bigButton) {
        if (bigButton) sheet = null
        lastBackAt = null
        leaveHint = null
    }
    // A hint stands in for the leave label for a moment, then goes.
    LaunchedEffect(hintShownAt) {
        if (leaveHint == null) return@LaunchedEffect
        delay(BigButton.HINT_MS)
        leaveHint = null
    }
    fun showLeaveHint(hint: BigButton.Hint) {
        leaveHint = hint
        hintShownAt = SystemClock.elapsedRealtime()
    }
    // Back (a swipe in from the edge too) leaves only when pressed twice within the hint's time; it stays on the player.
    BackHandler(enabled = bigButton) {
        val at = SystemClock.elapsedRealtime()
        if (BigButton.backLeaves(lastBackAt, at)) {
            listening.setBigButton(false)
        } else {
            lastBackAt = at
            showLeaveHint(BigButton.Hint.BACK_AGAIN)
        }
    }

    /** Play, asking once (Android 13+) for notifications first: the download and playback notifications need them. */
    fun play() {
        if (now?.playing == true) return listening.pause()
        scope.launch {
            if (Notifications.needsPermission(context) && !app.prefs.listeningNotifyAsked()) {
                app.prefs.setListeningNotifyAsked()
                askNotifications()
            } else {
                listening.play()
            }
        }
    }

    Scaffold(
        topBar = {
            // The mode has no bar: no close arrow or menu to brush against.
            if (!bigButton) TopAppBar(
                title = { Text("Now playing", style = MaterialTheme.typography.titleMedium) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.Outlined.KeyboardArrowDown, contentDescription = "Close player") }
                },
                actions = {
                    if (now != null) {
                        DownloadAction(download, onDownload = {
                            scope.launch {
                                // The download's progress notification needs the permission; it starts regardless.
                                if (Notifications.needsPermission(context) && !app.prefs.listeningNotifyAsked()) {
                                    app.prefs.setListeningNotifyAsked()
                                    askForDownload()
                                }
                                app.audiobookDownloads.start(audiobookId, now.detail.summary.title)
                            }
                        }, onCancel = { app.audiobookDownloads.cancel(audiobookId) }, onDelete = { confirmDelete = true })
                        androidx.compose.foundation.layout.Box {
                            IconButton(onClick = { menu = true }) { Icon(Icons.Outlined.MoreVert, contentDescription = "More") }
                            DropdownMenu(expanded = menu, onDismissRequest = { menu = false }) {
                                DropdownMenuItem(
                                    text = { Text("Skip silence") },
                                    trailingIcon = { Switch(checked = prefs.skipSilence, onCheckedChange = null) },
                                    onClick = { listening.setSkipSilence(!prefs.skipSilence) },
                                )
                                DropdownMenuItem(
                                    text = { Text("Volume boost") },
                                    trailingIcon = { Switch(checked = prefs.boost, onCheckedChange = null) },
                                    onClick = { listening.setBoost(!prefs.boost) },
                                )
                                DropdownMenuItem(
                                    text = {
                                        Column(Modifier.padding(vertical = 6.dp)) {
                                            Text(BigButton.MENU_LABEL)
                                            Text(BigButton.MENU_SUPPORT, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                        }
                                    },
                                    trailingIcon = { Switch(checked = prefs.bigButton, onCheckedChange = null) },
                                    onClick = { menu = false; listening.setBigButton(!prefs.bigButton) },
                                )
                                // The listening progress by hand (pauses this book first; unread goes back to the start).
                                HorizontalDivider()
                                AudiobookMarkItems(AudiobookMarks.offer(now.positionMs, now.finished)) { mark ->
                                    menu = false
                                    marker.mark(audiobookId, now.detail.summary.progress, mark)
                                }
                                now.detail.summary.novelId?.let { novelId ->
                                    HorizontalDivider()
                                    DropdownMenuItem(text = { Text("Open the book") }, onClick = { menu = false; nav.navigate(NovelRoute(novelId)) })
                                }
                            }
                        }
                    }
                },
            )
        },
        snackbarHost = { SnackbarHost(snackbar) },
    ) { padding ->
        when {
            now != null && bigButton -> BigButtonBody(
                now = now,
                modifier = Modifier.fillMaxSize(),
                insets = padding,
                onPlay = ::play,
                leaveLabel = BigButton.leaveLabel(leaveHint),
                onTapLeave = { showLeaveHint(BigButton.Hint.KEEP_HOLDING) },
                onLeave = { listening.setBigButton(false) },
            )
            now != null -> PlayerBody(
                now = now,
                prefs = prefs,
                download = download,
                modifier = Modifier.fillMaxSize(),
                insets = padding,
                onPlay = ::play,
                onSheet = { sheet = it },
                // Owner only: an audiobook with no book offers Match to a book.
                onMatch = now.detail.summary.takeIf { app.isAdmin && AudiobookMatch.needsMatch(it) }?.let { summary ->
                    { nav.navigate(AudiobookMatchRoute(summary.id, summary.title, summary.authorOrNull.orEmpty(), summary.durationMs)) }
                },
            )
            openError != null -> LoadFailed("Couldn't open this audiobook", openError.orEmpty(), Modifier.padding(padding).padding(top = 60.dp)) {
                listening.open(audiobookId, play = false)
            }
            else -> CenteredProgress(Modifier.padding(padding))
        }
    }

    if (now != null && !bigButton) {
        when (sheet) {
            PlayerSheet.SPEED -> SpeedSheet(now.speed, onSpeed = listening::setSpeed) { sheet = null }
            PlayerSheet.SLEEP -> SleepSheet(now, onDismiss = { sheet = null })
            PlayerSheet.CHAPTERS -> ChaptersSheet(now, onDismiss = { sheet = null })
            PlayerSheet.BOOKMARKS -> BookmarksSheet(now, snackbar, onDismiss = { sheet = null })
            null -> Unit
        }
    }
    if (confirmDelete) {
        AlertDialog(
            onDismissRequest = { confirmDelete = false },
            title = { Text("Remove the download?") },
            text = { Text("The audiobook stays on your server; only this device's copy is removed.") },
            confirmButton = {
                TextButton(onClick = { confirmDelete = false; scope.launch { app.audiobookDownloads.remove(audiobookId) } }) { Text("Remove") }
            },
            dismissButton = { TextButton(onClick = { confirmDelete = false }) { Text("Cancel") } },
        )
    }
}

@Composable
private fun DownloadAction(state: AudiobookDownloadState, onDownload: () -> Unit, onCancel: () -> Unit, onDelete: () -> Unit) {
    when (state) {
        is AudiobookDownloadState.Done -> IconButton(onClick = onDelete) {
            Icon(Icons.Outlined.DownloadDone, contentDescription = "Downloaded (${formatBytes(state.bytes)}). Remove download")
        }
        is AudiobookDownloadState.Running -> IconButton(onClick = onCancel, modifier = Modifier.semantics { contentDescription = "Downloading, ${(state.fraction * 100).toInt()}%. Cancel" }) {
            if (state.total > 0) CircularProgressIndicator(progress = { state.fraction }, modifier = Modifier.size(22.dp), strokeWidth = 2.dp)
            else CircularProgressIndicator(Modifier.size(22.dp), strokeWidth = 2.dp)
        }
        is AudiobookDownloadState.Waiting -> TextButton(onClick = onCancel) { Text(if (state.wifiOnly) "Waiting for Wi-Fi" else "Waiting…") }
        else -> IconButton(onClick = onDownload) { Icon(Icons.Outlined.DownloadForOffline, contentDescription = "Download for offline") }
    }
}

@Composable
private fun PlayerBody(
    now: NowPlaying,
    prefs: ListeningPrefs,
    download: AudiobookDownloadState,
    modifier: Modifier,
    insets: PaddingValues,
    onPlay: () -> Unit,
    onSheet: (PlayerSheet) -> Unit,
    /** Owner, an audiobook with no book: the "Not matched to a book" row's button. */
    onMatch: (() -> Unit)? = null,
) {
    val listening = LocalApp.current.listening
    val summary = now.detail.summary
    val timeline = now.timeline
    // While a thumb is dragged the slider shows where it will go; the player moves on release.
    var dragging by remember { mutableStateOf<Pair<Boolean, Float>?>(null) }
    val position = dragging?.let { (book, value) -> if (book) value.toLong() else (timeline.chapterAt(now.positionMs)?.startMs ?: 0) + value.toLong() } ?: now.positionMs
    val (chapterElapsed, chapterLength) = timeline.chapterProgress(position)

    // What is playing, and what plays it: under each other, or apart on a foldable (PlayerPanes).
    val about: @Composable () -> Unit = {
        // Two lines with an ellipsis; a tap shows the whole title.
        ClampedTitle(summary.title, lines = TitleClamp.PLAYER_LINES, style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center)
        LanguageBadge(summary.foreignLanguage)
        summary.seriesLabel?.let {
            Text(it, style = MaterialTheme.typography.titleSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center, maxLines = 1, overflow = TextOverflow.Ellipsis)
        }
        listOfNotNull(summary.authorOrNull, summary.narratorOrNull?.let { "read by $it" }).joinToString(" · ").takeIf { it.isNotEmpty() }?.let {
            Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center, maxLines = 2)
        }
        CatalogueLinksLine(now.detail.extras.catalogueLinks, centered = true)
        onMatch?.let { MatchRow(summary.ebookAsked, it) }
        timeline.chapterAt(position)?.let { chapter ->
            Text(
                chapter.label,
                style = MaterialTheme.typography.titleSmall,
                color = MaterialTheme.colorScheme.primary,
                maxLines = 1,
                overflow = TextOverflow.Ellipsis,
                modifier = Modifier.clickable { onSheet(PlayerSheet.CHAPTERS) },
            )
        }
        now.error?.let { Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall, textAlign = TextAlign.Center) }
    }
    val controls: @Composable () -> Unit = {
        Column(Modifier.readableWidth(560.dp)) {
            // The chapter scrubber, captioned as TalkBack names it (a part when the book's sections are its parts).
            SliderCaption(PlayerSliders.sectionCaption(timeline.chaptersAreParts))
            Slider(
                value = chapterElapsed.toFloat(),
                onValueChange = { dragging = false to it },
                onValueChangeFinished = {
                    dragging?.let { (_, value) -> listening.seekTo((timeline.chapterAt(now.positionMs)?.startMs ?: 0) + value.toLong()) }
                    dragging = null
                },
                valueRange = 0f..chapterLength.coerceAtLeast(1).toFloat(),
                modifier = Modifier.semantics { contentDescription = PlayerSliders.sectionName(timeline.chaptersAreParts); stateDescription = "${ListeningSync.clock(chapterElapsed)} of ${ListeningSync.clock(chapterLength)}" },
            )
            Row {
                Text(ListeningSync.clock(chapterElapsed), style = MaterialTheme.typography.labelMedium, modifier = Modifier.weight(1f))
                Text("-" + ListeningSync.clock(chapterLength - chapterElapsed), style = MaterialTheme.typography.labelMedium)
            }
        }

        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            IconButton(onClick = listening::previousChapter) { Icon(Icons.Filled.SkipPrevious, contentDescription = "Previous chapter") }
            SkipButton(skipIcon(prefs.skipBackSeconds, back = true), "Back ${prefs.skipBackSeconds} seconds", prefs.skipBackSeconds, forward = false, onClick = listening::skipBack)
            FilledIconButton(onClick = onPlay, modifier = Modifier.size(72.dp)) {
                if (now.buffering) {
                    CircularProgressIndicator(Modifier.size(28.dp), color = MaterialTheme.colorScheme.onPrimary, strokeWidth = 3.dp)
                } else {
                    Icon(
                        if (now.playing) Icons.Filled.Pause else Icons.Filled.PlayArrow,
                        contentDescription = if (now.playing) "Pause" else "Play",
                        modifier = Modifier.size(40.dp),
                    )
                }
            }
            SkipButton(skipIcon(prefs.skipForwardSeconds, back = false), "Forward ${prefs.skipForwardSeconds} seconds", prefs.skipForwardSeconds, forward = true, onClick = listening::skipForward)
            IconButton(onClick = listening::nextChapter, enabled = timeline.nextChapterTarget(now.positionMs) != null) {
                Icon(Icons.Filled.SkipNext, contentDescription = "Next chapter")
            }
        }

        // The whole book.
        Column(Modifier.readableWidth(560.dp)) {
            SliderCaption(PlayerSliders.BOOK_CAPTION)
            Slider(
                value = position.toFloat(),
                onValueChange = { dragging = true to it },
                onValueChangeFinished = {
                    dragging?.let { (_, value) -> listening.seekTo(value.toLong()) }
                    dragging = null
                },
                valueRange = 0f..timeline.totalMs.coerceAtLeast(1).toFloat(),
                modifier = Modifier.semantics { contentDescription = PlayerSliders.BOOK_NAME; stateDescription = "${ListeningSync.clock(position)} of ${ListeningSync.clock(timeline.totalMs)}" },
            )
            Row {
                Text(ListeningSync.clock(position), style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.weight(1f))
                val left = ((timeline.totalMs - position) / now.speed.coerceAtLeast(0.5f)).toLong()
                Text(
                    "${ListeningSync.length(left)} left" + if (now.speed != 1f) " at ${speedLabel(now.speed)}" else "",
                    style = MaterialTheme.typography.labelSmall,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                )
            }
        }

        // On the narrowest phones the four fit on one line only without the space between them.
        val narrow = with(LocalDensity.current) { LocalWindowInfo.current.containerSize.width.toDp() } < 340.dp
        FlowRow(horizontalArrangement = Arrangement.spacedBy(if (narrow) 0.dp else 4.dp, Alignment.CenterHorizontally), modifier = Modifier.fillMaxWidth()) {
            ToolButton(Icons.Outlined.Speed, speedLabel(now.speed), "Playback speed ${speedLabel(now.speed)}") { onSheet(PlayerSheet.SPEED) }
            SleepToolButton(now) { onSheet(PlayerSheet.SLEEP) }
            ToolButton(Icons.AutoMirrored.Outlined.List, "Chapters", "Chapters") { onSheet(PlayerSheet.CHAPTERS) }
            // One button for both: its sheet opens on "Add bookmark here", then the list.
            ToolButton(Icons.Outlined.Bookmarks, "Bookmarks", "Bookmarks (${now.bookmarks.size}), or add one here") { onSheet(PlayerSheet.BOOKMARKS) }
        }
        when (download) {
            is AudiobookDownloadState.Running -> Column(Modifier.readableWidth(560.dp)) {
                Text("Downloading for offline…", style = MaterialTheme.typography.bodySmall)
                LinearProgressIndicator(progress = { download.fraction }, modifier = Modifier.fillMaxWidth())
            }
            is AudiobookDownloadState.Failed -> Text(download.message, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error)
            else -> if (now.local) Text("Playing from this device", style = MaterialTheme.typography.labelSmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
        }
    }
    PlayerPanes(modifier, insets, cover = { Cover(summary.coverUrl, summary.title, corner = 12.dp) }, about, controls)
}

/**
 * The player in its window ([insets]: what the bars take of it), by
 * [PlayerFit.arrangement]: one column; on an unfolded phone, the [cover] and
 * [about] on the left and the [controls] on the right, meeting at a fold
 * down the middle; on one standing half-open, the same above and below the
 * fold, with nothing across it.
 */
@Composable
private fun PlayerPanes(modifier: Modifier, insets: PaddingValues, cover: @Composable () -> Unit, about: @Composable () -> Unit, controls: @Composable () -> Unit) {
    val fold = LocalFold.current
    val window = LocalWindowInfo.current.containerSize
    val density = LocalDensity.current
    val top = insets.calculateTopPadding()
    val bottom = insets.calculateBottomPadding()
    val rows = FoldPosture.rows(fold, window.height)
    val arrangement = with(density) {
        PlayerFit.arrangement(
            window.width.toDp().value, window.height.toDp().value,
            aboveFold = rows?.let { (it.before.toDp() - top).value }, belowFold = rows?.let { (it.after.toDp() - bottom).value },
        )
    }
    when {
        arrangement == PlayerFit.Arrangement.ABOVE_BELOW && rows != null -> Column(modifier) {
            Row(
                Modifier.fillMaxWidth().height(with(density) { rows.before.toDp() }).padding(top = top).padding(horizontal = 24.dp, vertical = PLAYER_EDGE),
                horizontalArrangement = Arrangement.spacedBy(24.dp, Alignment.CenterHorizontally),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                // As tall as the room above the fold.
                BoxWithConstraints { Box(Modifier.width(minOf(maxHeight * 2 / 3, maxWidth * 0.4f, 280.dp))) { cover() } }
                Column(
                    Modifier.weight(1f, fill = false).verticalScroll(rememberScrollState()),
                    horizontalAlignment = Alignment.CenterHorizontally,
                    verticalArrangement = Arrangement.spacedBy(8.dp),
                ) { about() }
            }
            Spacer(Modifier.height(with(density) { rows.gap.toDp() }))
            PlayerColumn(Modifier.weight(1f).fillMaxWidth().padding(bottom = bottom), cover = null, rows = controls)
        }
        arrangement == PlayerFit.Arrangement.BESIDE -> {
            val columns = FoldPosture.columns(fold, window.width)
            Row(modifier.padding(top = top, bottom = bottom), horizontalArrangement = Arrangement.Absolute.SpaceBetween) {
                PlayerColumn(Modifier.width(with(density) { columns.before.toDp() }).fillMaxHeight(), cover, about)
                PlayerColumn(Modifier.width(with(density) { columns.after.toDp() }).fillMaxHeight(), cover = null, rows = controls)
            }
        }
        else -> PlayerColumn(modifier.padding(insets), cover) {
            about()
            controls()
            Spacer(Modifier.height(16.dp))
        }
    }
}

/**
 * The player's rows, centred under the [cover], scrolling when they are
 * taller than the room. Where that is taller than wide the cover makes room
 * for the rows first ([PlayerFit]); in landscape it keeps its size. Without
 * a cover (it is beside or above them) the rows stand in the middle.
 */
@Composable
private fun PlayerColumn(modifier: Modifier, cover: (@Composable () -> Unit)?, rows: @Composable () -> Unit) {
    BoxWithConstraints(modifier) {
        val portrait = maxHeight > maxWidth
        val room = maxHeight - PLAYER_EDGE * 2
        Layout(
            contents = listOf(cover ?: {}, { Spacer(Modifier.height(4.dp)) }, rows),
            modifier = Modifier.verticalScroll(rememberScrollState()).padding(horizontal = 20.dp, vertical = PLAYER_EDGE),
        ) { (covers, spacers, others), constraints ->
            val width = constraints.maxWidth
            val placed = others.map { it.measure(Constraints(maxWidth = width)) }
            val under = spacers.map { it.measure(Constraints()) }
            val gap = 10.dp.roundToPx()
            // As before the fit: 72% of the width, 280 dp at most.
            val full = minOf((width * 0.72f).roundToInt(), 280.dp.roundToPx())
            val fit = if (cover == null) {
                PlayerFit.fit(room.roundToPx(), placed.sumOf { it.height }, placed.size, 0, minCover = 1, underCover = 0, gap, tightGap = 4.dp.roundToPx())
            } else if (portrait) {
                PlayerFit.fit(
                    room.roundToPx(), placed.sumOf { it.height }, placed.size, full,
                    minCover = 64.dp.roundToPx(), underCover = under.sumOf { it.height }, gap, tightGap = 4.dp.roundToPx(),
                )
            } else {
                PlayerFit.Fit(full, gap)
            }
            val picture = if (fit.coverWidth > 0) covers.map { it.measure(Constraints.fixedWidth(fit.coverWidth)) } + under else emptyList()
            val all = picture + placed
            val tall = all.sumOf { it.height } + (all.size - 1).coerceAtLeast(0) * fit.gap
            val height = if (cover == null) maxOf(tall, room.roundToPx()) else tall
            layout(width, height) {
                var y = (height - tall) / 2
                all.forEach {
                    it.placeRelative((width - it.width) / 2, y)
                    y += it.height + fit.gap
                }
            }
        }
    }
}

/** Above and below the player's rows. */
private val PLAYER_EDGE = 8.dp

/** A slider's caption above it: what it moves through. TalkBack hears the slider's own name instead. */
/**
 * Owner: "Not matched to a book" and Match to a book under the title; once
 * the ebook has been asked for, a line saying so and a quieter button.
 */
@Composable
private fun MatchRow(ebookAsked: Boolean, onMatch: () -> Unit) {
    Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(4.dp)) {
        Text(
            if (ebookAsked) AudiobookMatch.ASKED_ROW else AudiobookMatch.NOT_MATCHED_ROW,
            style = MaterialTheme.typography.bodyMedium,
            color = MaterialTheme.colorScheme.onSurfaceVariant,
            textAlign = TextAlign.Center,
        )
        if (ebookAsked) {
            TextButton(onClick = onMatch) { Text(AudiobookMatch.ACTION) }
        } else {
            OutlinedButton(onClick = onMatch) { Text(AudiobookMatch.ACTION) }
        }
    }
}

@Composable
private fun SliderCaption(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.labelMedium,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.padding(horizontal = 4.dp).clearAndSetSemantics { },
    )
}

/** How far a finger may drift during a press in big button mode and still count as one. */
private val PRESS_DRIFT = 56.dp

/**
 * Before a `clickable`: a press whose finger travels further than [PRESS_DRIFT]
 * is a swipe, and its movement is consumed so the click is cancelled. A press
 * made without looking drifts a little and still counts; a hand sliding
 * across the screen does not play or pause. (A click alone would count any
 * drag that ends inside the target, and here the target is the whole screen.)
 */
private fun Modifier.pressesOnly(): Modifier = pointerInput(Unit) {
    val limit = PRESS_DRIFT.toPx()
    awaitEachGesture {
        val down = awaitFirstDown(requireUnconsumed = false, pass = PointerEventPass.Initial)
        var swipe = false
        while (true) {
            val change = awaitPointerEvent(PointerEventPass.Initial).changes.firstOrNull { it.id == down.id } ?: break
            if (!change.pressed) break
            if (swipe || (change.position - down.position).getDistance() > limit) {
                swipe = true
                change.consume()
            }
        }
    }
}

/**
 * Big button mode's body: one tap target over the whole screen that plays /
 * pauses (presses only: a swipe does nothing, [pressesOnly]), with the state in
 * big words, and nothing that seeks or skips. Leaving takes a long press on
 * the control at the bottom (or Back twice), so a stray tap cannot leave it;
 * a short tap on the control only says to keep holding ([leaveLabel]).
 */
@OptIn(ExperimentalFoundationApi::class)
@Composable
private fun BigButtonBody(now: NowPlaying, modifier: Modifier, insets: PaddingValues, onPlay: () -> Unit, leaveLabel: String, onTapLeave: () -> Unit, onLeave: () -> Unit) {
    val haptics = LocalHapticFeedback.current
    val view = LocalView.current
    // The screen stays on while the mode shows (as the readers do), so the button is there without unlocking.
    DisposableEffect(view) {
        view.keepScreenOn = true
        onDispose { view.keepScreenOn = false }
    }
    val timeline = now.timeline
    val (chapterElapsed, chapterLength) = timeline.chapterProgress(now.positionMs)
    val action = BigButton.action(now.playing)
    val state = BigButton.state(now.playing, now.buffering)

    Box(modifier) {
        // The tap target; the leave control is drawn over its bottom and takes its own touches.
        Column(
            Modifier
                .fillMaxSize()
                .semantics(mergeDescendants = true) {
                    contentDescription = action
                    stateDescription = state
                }
                .pressesOnly()
                .clickable(role = Role.Button) {
                    // Felt without looking: every toggle buzzes.
                    haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                    onPlay()
                }
                .padding(horizontal = 24.dp),
        ) {
            BigButtonRows(insets, state = {
                if (now.buffering) {
                    CircularProgressIndicator(Modifier.size(120.dp), strokeWidth = 8.dp)
                } else {
                    Icon(
                        if (now.playing) Icons.Filled.Pause else Icons.Filled.PlayArrow,
                        contentDescription = null,
                        tint = MaterialTheme.colorScheme.primary,
                        modifier = Modifier.size(120.dp),
                    )
                }
                Text(state, style = MaterialTheme.typography.headlineMedium, textAlign = TextAlign.Center)
                Text(BigButton.hint(now.playing), style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, textAlign = TextAlign.Center)
            }, book = {
                Text(now.detail.summary.title, style = MaterialTheme.typography.titleLarge, textAlign = TextAlign.Center, maxLines = 2, overflow = TextOverflow.Ellipsis)
                timeline.chapterAt(now.positionMs)?.let { chapter ->
                    Text(chapter.label, style = MaterialTheme.typography.titleMedium, textAlign = TextAlign.Center, maxLines = 2, overflow = TextOverflow.Ellipsis)
                }
                Text(BigButton.clock(chapterElapsed, chapterLength), style = MaterialTheme.typography.titleMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                now.error?.let { Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium, textAlign = TextAlign.Center) }
            })
        }

        // Looks like an OutlinedButton, but only a long press leaves: a tap only shows the hint (and does not reach the tap target).
        val shape = CircleShape
        Box(
            Modifier
                .align(Alignment.BottomCenter)
                .padding(bottom = insets.calculateBottomPadding() + 24.dp)
                .clip(shape)
                .border(1.dp, MaterialTheme.colorScheme.outline, shape)
                .combinedClickable(
                    role = Role.Button,
                    onLongClickLabel = "Leave big button mode",
                    onLongClick = {
                        haptics.performHapticFeedback(HapticFeedbackType.LongPress)
                        onLeave()
                    },
                    onClick = {
                        // A light tick, unlike the toggle's buzz: something answered, nothing changed.
                        view.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP)
                        onTapLeave()
                    },
                )
                .semantics { liveRegion = LiveRegionMode.Polite }
                .padding(horizontal = 24.dp, vertical = 14.dp),
        ) {
            Text(leaveLabel, style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary)
        }
    }
}

/** Big button mode's words, in the middle of the screen; on a phone standing half-open, [state] above the fold and [book] below it. */
@Composable
private fun BigButtonRows(insets: PaddingValues, state: @Composable () -> Unit, book: @Composable () -> Unit) {
    val rows = FoldPosture.rows(LocalFold.current, LocalWindowInfo.current.containerSize.height)
    val density = LocalDensity.current
    val top = insets.calculateTopPadding() + 16.dp
    // The leave control stands there.
    val bottom = insets.calculateBottomPadding() + 104.dp
    @Composable
    fun Group(modifier: Modifier, content: @Composable () -> Unit) = Column(
        modifier.fillMaxWidth(),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(12.dp, Alignment.CenterVertically),
    ) { content() }
    if (rows == null) {
        Group(Modifier.fillMaxHeight().padding(top = top, bottom = bottom)) {
            state()
            Spacer(Modifier.height(12.dp))
            book()
        }
    } else {
        Column(Modifier.fillMaxHeight()) {
            Group(Modifier.height(with(density) { rows.before.toDp() }).padding(top = top, bottom = 8.dp), state)
            Spacer(Modifier.height(with(density) { rows.gap.toDp() }))
            Group(Modifier.weight(1f).padding(top = 8.dp, bottom = bottom), book)
        }
    }
}

/** Numbered icons exist for 10 and 30 s; other intervals show the plain arrow with the number under it. */
private fun skipIcon(seconds: Int, back: Boolean): ImageVector = when {
    back && seconds == 10 -> Icons.Outlined.Replay10
    back && seconds == 30 -> Icons.Outlined.Replay30
    !back && seconds == 10 -> Icons.Outlined.Forward10
    !back && seconds == 30 -> Icons.Outlined.Forward30
    else -> Icons.Outlined.Replay
}

@Composable
private fun SkipButton(icon: ImageVector, description: String, seconds: Int, forward: Boolean, onClick: () -> Unit) {
    IconButton(onClick = onClick, modifier = Modifier.size(56.dp)) {
        Column(horizontalAlignment = Alignment.CenterHorizontally) {
            val numbered = seconds == 10 || seconds == 30
            // Forward without a numbered icon: the replay arrow, mirrored.
            val mirror = forward && !numbered
            Icon(icon, contentDescription = description, modifier = Modifier.size(30.dp).graphicsLayer { if (mirror) scaleX = -1f })
            if (!numbered) Text("$seconds", style = MaterialTheme.typography.labelSmall)
        }
    }
}

@Composable
private fun ToolButton(icon: ImageVector, label: String, description: String, onClick: () -> Unit) {
    TextButton(onClick = onClick, modifier = Modifier.semantics { contentDescription = description }, contentPadding = PaddingValues(horizontal = 10.dp)) {
        Column(horizontalAlignment = Alignment.CenterHorizontally) {
            Icon(icon, contentDescription = null)
            Text(label, style = MaterialTheme.typography.labelSmall, maxLines = 1)
        }
    }
}

@Composable
private fun SleepToolButton(now: NowPlaying, onClick: () -> Unit) {
    // The countdown ticks on its own clock (the player's position may not change while paused).
    var clock by remember { mutableLongStateOf(SystemClock.elapsedRealtime()) }
    LaunchedEffect(now.sleep) {
        while (now.sleep is SleepTimer.Duration) {
            clock = SystemClock.elapsedRealtime()
            delay(1000)
        }
    }
    val label = SleepTimer.label(now.sleep, clock)
    ToolButton(Icons.Outlined.Bedtime, label ?: "Sleep", if (label != null) "Sleep timer: $label" else "Sleep timer", onClick)
}

fun speedLabel(speed: Float): String {
    val text = "%.2f".format(java.util.Locale.ROOT, speed).trimEnd('0').trimEnd('.')
    return "$text×"
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun SpeedSheet(speed: Float, onSpeed: (Float) -> Unit, onDismiss: () -> Unit) {
    var value by remember { mutableFloatStateOf(speed) }
    NovarrBottomSheet(onDismissRequest = onDismiss) {
        Column(Modifier.padding(horizontal = 20.dp).padding(bottom = 28.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
            Text("Playback speed", style = MaterialTheme.typography.titleMedium)
            Text(speedLabel(value), style = MaterialTheme.typography.headlineMedium, fontWeight = FontWeight.SemiBold, modifier = Modifier.align(Alignment.CenterHorizontally))
            Row(verticalAlignment = Alignment.CenterVertically) {
                TextButton(onClick = { value = ListeningPrefs.validSpeed(value - ListeningPrefs.SPEED_STEP); onSpeed(value) }) { Text("−") }
                Slider(
                    value = value,
                    onValueChange = { value = ListeningPrefs.validSpeed(it) },
                    onValueChangeFinished = { onSpeed(value) },
                    valueRange = ListeningPrefs.MIN_SPEED..ListeningPrefs.MAX_SPEED,
                    // 0.05 steps: 50 intervals between 0.5 and 3.0.
                    steps = 49,
                    modifier = Modifier.weight(1f).semantics { contentDescription = "Playback speed" },
                )
                TextButton(onClick = { value = ListeningPrefs.validSpeed(value + ListeningPrefs.SPEED_STEP); onSpeed(value) }) { Text("+") }
            }
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                ListeningPrefs.SPEED_PRESETS.forEach { preset ->
                    FilterChip(selected = value == preset, onClick = { value = preset; onSpeed(preset) }, label = { Text(speedLabel(preset)) })
                }
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun SleepSheet(now: NowPlaying, onDismiss: () -> Unit) {
    val listening = LocalApp.current.listening
    NovarrBottomSheet(onDismissRequest = onDismiss) {
        Column(Modifier.padding(bottom = 28.dp)) {
            Text("Sleep timer", style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp))
            if (now.sleep != SleepTimer.Off) {
                SheetRow("Turn off") { listening.cancelSleep(); onDismiss() }
                if (now.sleep is SleepTimer.Duration) SheetRow("5 more minutes") { listening.extendSleep(5); onDismiss() }
                HorizontalDivider()
            }
            SheetRow("End of chapter", selected = now.sleep is SleepTimer.EndOfChapter) { listening.sleepAtChapterEnd(); onDismiss() }
            SleepTimer.PRESET_MINUTES.forEach { minutes ->
                SheetRow("$minutes minutes", selected = (now.sleep as? SleepTimer.Duration)?.minutes == minutes) { listening.sleepIn(minutes); onDismiss() }
            }
        }
    }
}

@Composable
private fun SheetRow(text: String, selected: Boolean = false, onClick: () -> Unit) {
    Text(
        text,
        style = MaterialTheme.typography.bodyLarge,
        color = if (selected) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurface,
        fontWeight = if (selected) FontWeight.SemiBold else null,
        modifier = Modifier.fillMaxWidth().clickable(onClick = onClick).padding(horizontal = 20.dp, vertical = 14.dp),
    )
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun ChaptersSheet(now: NowPlaying, onDismiss: () -> Unit) {
    val listening = LocalApp.current.listening
    val current = now.chapterIndex
    val list = rememberLazyListState(initialFirstVisibleItemIndex = (current - 2).coerceAtLeast(0))
    NovarrBottomSheet(onDismissRequest = onDismiss) {
        Text("Chapters", style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(horizontal = 20.dp, vertical = 8.dp))
        LazyColumn(state = list, contentPadding = PaddingValues(bottom = 28.dp)) {
            items(now.timeline.chapters, key = { it.index }) { chapter ->
                val playing = chapter.index == current
                Row(
                    Modifier.fillMaxWidth().clickable { listening.seekTo(chapter.startMs); onDismiss() }.padding(horizontal = 20.dp, vertical = 12.dp)
                        .semantics(mergeDescendants = true) { if (playing) stateDescription = "Playing" },
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Text(
                        chapter.label,
                        style = MaterialTheme.typography.bodyLarge,
                        color = if (playing) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurface,
                        fontWeight = if (playing) FontWeight.SemiBold else null,
                        maxLines = 2,
                        overflow = TextOverflow.Ellipsis,
                        modifier = Modifier.weight(1f),
                    )
                    Text(ListeningSync.clock(chapter.endMs - chapter.startMs), style = MaterialTheme.typography.labelMedium, color = MaterialTheme.colorScheme.onSurfaceVariant)
                }
            }
        }
    }
}

@OptIn(ExperimentalMaterial3Api::class)
@Composable
private fun BookmarksSheet(now: NowPlaying, snackbar: SnackbarHostState, onDismiss: () -> Unit) {
    val listening = LocalApp.current.listening
    val scope = rememberCoroutineScope()
    var note by rememberSaveable { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    NovarrBottomSheet(onDismissRequest = onDismiss) {
        Column(Modifier.padding(horizontal = 20.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text("Bookmarks", style = MaterialTheme.typography.titleMedium)
            // First: add one where the player is (the tools row has no separate add button).
            Button(
                onClick = {
                    busy = true
                    scope.launch {
                        error = listening.addBookmark(note)
                        if (error == null) note = ""
                        busy = false
                    }
                },
                enabled = !busy,
                modifier = Modifier.fillMaxWidth().heightIn(min = 56.dp),
            ) {
                Icon(Icons.Outlined.BookmarkAdd, contentDescription = null)
                Spacer(Modifier.width(8.dp))
                Text("Add bookmark here · ${ListeningSync.clock(now.positionMs)}", maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
            OutlinedTextField(
                value = note,
                onValueChange = { note = it.take(500) },
                label = { Text("Note (optional)") },
                modifier = Modifier.fillMaxWidth(),
            )
            error?.let { Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall) }
        }
        LazyColumn(contentPadding = PaddingValues(bottom = 28.dp, top = 8.dp)) {
            if (now.bookmarks.isEmpty()) {
                item {
                    Text(
                        "No bookmarks yet.",
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        modifier = Modifier.padding(horizontal = 20.dp, vertical = 12.dp),
                    )
                }
            }
            items(now.bookmarks.sortedBy { it.positionMs }, key = { it.id }) { bookmark ->
                Row(
                    Modifier.fillMaxWidth().clickable { listening.seekTo(bookmark.positionMs); onDismiss() }.padding(start = 20.dp, end = 4.dp, top = 6.dp, bottom = 6.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    Column(Modifier.weight(1f).semantics(mergeDescendants = true) {}) {
                        val chapter = now.timeline.chapterAt(bookmark.positionMs)?.label
                        Text(ListeningSync.clock(bookmark.positionMs) + (chapter?.let { " · $it" } ?: ""), style = MaterialTheme.typography.bodyLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                        bookmark.noteOrNull?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 3) }
                    }
                    IconButton(onClick = { scope.launch { listening.deleteBookmark(bookmark.id)?.let { snackbar.showSnackbar(it) } } }) {
                        Icon(Icons.Outlined.DeleteOutline, contentDescription = "Delete bookmark")
                    }
                }
            }
        }
    }
}
