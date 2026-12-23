package au.com.atomicinsights.novarr.ui.reader

import android.widget.Toast
import au.com.atomicinsights.novarr.ui.components.NovarrBottomSheet
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.systemBarsIgnoringVisibility
import androidx.compose.foundation.layout.navigationBarsIgnoringVisibility
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.contextmenu.builder.item
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuItem
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuKeys
import androidx.compose.foundation.text.contextmenu.data.TextContextMenuSession
import androidx.compose.foundation.text.contextmenu.modifier.appendTextContextMenuComponents
import androidx.compose.foundation.text.contextmenu.modifier.filterTextContextMenuComponents
import androidx.compose.foundation.text.selection.DisableSelection
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.platform.ClipEntry
import androidx.compose.ui.platform.Clipboard
import androidx.compose.ui.platform.LocalClipboard
import androidx.compose.ui.platform.NativeClipboard
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowLeft
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.automirrored.outlined.FormatListBulleted
import androidx.compose.ui.semantics.Role
import androidx.compose.material.icons.outlined.CloudDownload
import androidx.compose.material.icons.outlined.Headphones
import androidx.compose.material.icons.outlined.TextFields
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.IconButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.nestedscroll.NestedScrollConnection
import androidx.compose.ui.input.nestedscroll.NestedScrollSource
import androidx.compose.ui.input.nestedscroll.nestedScroll
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.createSavedStateHandle
import androidx.lifecycle.viewModelScope
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlin.math.roundToInt
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ChapterContent
import au.com.atomicinsights.novarr.api.ChapterRef
import au.com.atomicinsights.novarr.api.Highlight
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.BookProgress
import au.com.atomicinsights.novarr.domain.Highlights
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.PageReaderRedirect
import au.com.atomicinsights.novarr.domain.Pagination
import au.com.atomicinsights.novarr.domain.ReadAloud
import au.com.atomicinsights.novarr.domain.ReadMark
import au.com.atomicinsights.novarr.domain.ReadingStatus
import au.com.atomicinsights.novarr.domain.SavedCopyGrace
import au.com.atomicinsights.novarr.domain.TextOffsets
import au.com.atomicinsights.novarr.domain.TextReadingMode
import au.com.atomicinsights.novarr.playback.ReadAloudModel
import au.com.atomicinsights.novarr.playback.ReadAloudReader
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.ReaderSettings
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.ui.ReaderRoute
import au.com.atomicinsights.novarr.ui.components.BrandMark
import au.com.atomicinsights.novarr.ui.components.CenteredNote
import au.com.atomicinsights.novarr.ui.components.CheckForChaptersControl
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.LoadingIndicator
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.domain.PageKeyMap
import au.com.atomicinsights.novarr.domain.ChapterArrows
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.ui.theme.LocalEink

class TextReaderViewModel(app: AppModel, route: ReaderRoute, saved: SavedStateHandle) :
    BaseReaderViewModel(app, route.novelId, route.chapterId, route.offerLatest, saved, lookup = route.lookupExcerpt.isNotBlank()) {
    var content by mutableStateOf<ChapterContent?>(null)
        private set

    /** The server said this chapter is page images (manga or a comic): the screen reopens it in the page reader. */
    var pagedChapterId by mutableStateOf<Int?>(null)
        private set

    /** The highlight or search result a look-up opened at: the reader starts at this passage. */
    private val lookupExcerpt = route.lookupExcerpt

    /** A search result's matched words; empty for a highlight. */
    private val lookupMatch = route.lookupMatch

    /** The series' highlights: the server's list, else its offline copy. */
    private var seriesHighlights: List<Highlight> = emptyList()

    /** Highlights saved here and still in the write queue. */
    private var unsentHighlights: List<WriteKind.CreateHighlight> = emptyList()

    /** The open chapter prepared for matching excerpts (built once per chapter). */
    private var matchIndex: Pair<Int, Highlights.Index>? = null

    /** Characters to tint in the open chapter, by paragraph (Highlights.Index.ranges). */
    var highlightRanges by mutableStateOf<Map<Int, List<IntRange>>>(emptyMap())
        private set

    /** Character offsets of the open chapter's paragraphs. */
    var offsets = TextOffsets(emptyList())
        private set

    /**
     * Where the reader is: the character offset of the first visible line,
     * kept by both modes so a re-pagination, rotation or switch between
     * Scroll and Pages lands on the same text (never the same page number).
     */
    var anchorOffset = 0

    /** "12 / 48" while paged; null while scrolling. */
    var pageLabel by mutableStateOf<Pair<Int, Int>?>(null)

    /** Page turns since the last full e-ink refresh (domain.FullRefresh); kept across chapters. */
    var refreshTurns = 0

    /** Open the chapter with this id at its end (paging back from the next chapter). */
    private var openAtEndId: Int? = null

    override val itemCount: Int get() = content?.paragraphs?.size ?: 0
    override val shownChapterId: Int? get() = content?.id
    override val hasContent: Boolean get() = content?.hasText == true
    override val nextChapterId: Int? get() = content?.next?.id

    // Read aloud (before init, whose load already asks about it)

    /** The chapter read-aloud is going on into; any other one opened ends it. */
    private var readingInto: Int? = null

    /** Chapters read aloud in this go ("previous" on the lock screen goes back through them). */
    private val readAloudHere = mutableSetOf<Int>()

    private val aloud = object : ReadAloudReader {
        override fun spoken(paragraph: Int) {
            // The screen will come back to it; while it is showing, it follows by itself.
            if (inBackground) anchorOffset = offsets.paragraphStart(paragraph)
            spokenTo(paragraph)
        }

        override fun finished() = spokenToEnd()
        override val nextReady: Boolean get() = content?.next?.let { it.downloaded != false } == true
        override val previousRead: Boolean get() = content?.prev?.id in readAloudHere
        override fun openNext() = readInto(content?.next)
        override fun openPrevious() = readInto(content?.prev)
    }

    private fun readInto(chapter: ChapterRef?) {
        if (chapter == null) return app.readAloud.leave(aloud)
        content?.let { readAloudHere += it.id }
        readingInto = chapter.id
        open(chapter.id)
    }

    /** "Read aloud": from the first paragraph on screen. */
    fun readAloud() {
        val chapter = content?.takeIf { it.hasText } ?: return
        readAloudHere.clear()
        app.readAloud.start(aloud, chapter.forSpeech(), offsets.paragraphAt(anchorOffset))
    }

    private fun ChapterContent.forSpeech() = ReadAloudModel.Chapter(id, title, novelName, if (hasText) paragraphs else emptyList())

    /** Paragraphs [first] to [last] are on screen: the position is the one being read aloud if it is among them, else the first. */
    fun shown(first: Int, last: Int) {
        val spoken = app.readAloud.place.value?.takeIf { it.chapterId == shownChapterId }?.paragraph
        moved(ReadAloud.placeOnScreen(first, last, spoken))
    }

    override fun onGoTo() = app.readAloud.leave(aloud)

    override fun onCleared() {
        app.readAloud.leave(aloud)
        app.readAloud.messageShown()
        super.onCleared()
    }

    init {
        load()
        checkLatestPosition()
        loadHighlights()
    }

    override suspend fun loadChapter(id: Int) {
        val readOn = readingInto == id
        readingInto = null
        if (!readOn) app.readAloud.leave(aloud)
        content = null
        highlightRanges = emptyMap()
        val session = app.active
        val cached = session?.store?.chapter(id, novelId)
        var loaded: ChapterContent? = null
        var failure: ApiError? = null
        if (session != null) {
            try {
                // Asked before the request too: a write sent while the answer is on its way has left
                // the queue by then, but the answer may still carry the place from before it.
                val unsentBefore = cached != null && app.hasUnsentWrite(id)
                // Null: no answer in time and a saved copy to show instead (not a failure).
                val answer = SavedCopyGrace.answer(cached != null, SavedCopyGrace.CHAPTER_MS) { session.client.chapter(id) }
                if (answer != null) {
                    var fresh: ChapterContent = answer
                    SavedCopyRetry.noteAnswer()
                    app.noteSuccess()
                    if (fresh.novelId == 0) fresh = fresh.copy(novelId = novelId)
                    // Unsent local progress for this chapter is newer than what the server knows.
                    if (cached != null && (unsentBefore || app.hasUnsentWrite(id))) {
                        fresh = fresh.copy(readProgress = cached.readProgress, read = fresh.read || cached.read)
                    }
                    session.store.saveChapter(fresh)
                    loaded = fresh
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                failure = ApiError.from(e)
                app.noteFailure(failure)
            }
        }
        if (id != chapterId) return // the user moved on meanwhile
        retry.ended(failure)
        if (loaded == null && PageReaderRedirect.applies(failure)) {
            pagedChapterId = id
            app.readAloud.leave(aloud)
            return
        }

        showingCache = loaded == null && cached != null
        var chapter = loaded ?: cached ?: run {
            phase = ReaderPhase.Failed(failure?.userMessage ?: "This chapter isn't available.")
            app.readAloud.leave(aloud)
            return
        }
        val forced = takeForcedProgress(id)
        if (forced != null) {
            // Go to latest: the other device's position wins over anything saved here.
            chapter = chapter.copy(readProgress = forced)
            session?.store?.updateChapterState(id, novelId, forced, null)
        }
        offsets = TextOffsets(chapter.paragraphs.map { it.length })
        content = chapter
        sawNeighbours(chapter.prev != null, chapter.next != null)
        updateHighlightRanges()
        val toEnd = forced == null && openAtEndId == id && chapter.paragraphs.isNotEmpty()
        openAtEndId = null
        // A look-up starts at its passage (when it can be found) instead of the saved position.
        val passage = when {
            !lookingUp || forced != null -> null
            lookupMatch.isEmpty() -> matcher(chapter).locate(lookupExcerpt)
            else -> matcher(chapter).locatePassage(lookupExcerpt, lookupMatch)
        }?.first()
        val passageOffset = passage?.let { offsets.paragraphStart(it.paragraph) + it.start }
        val restore = when {
            passage != null -> passage.paragraph
            forced != null -> LatestPosition.itemIndex(forced, chapter.paragraphs.size)
            toEnd -> chapter.paragraphs.size - 1
            // Read-aloud goes on from the chapter's start.
            readOn -> null
            chapter.readProgress != null && chapter.readProgress < 100 -> LatestPosition.itemIndex(chapter.readProgress, chapter.paragraphs.size)
            else -> null
        }
        anchorOffset = passageOffset ?: restore?.let(offsets::paragraphStart) ?: 0
        if (chapter.downloaded) app.downloads.contentChanged()
        prefetch(chapter.next)
        // The status line's whole-book percentage (no wait: it appears once the list is in).
        primeChapterList()
        loaded(chapter.read, chapter.readProgress, restore, toEnd, restoreOffset = passageOffset)
        if (readOn && id == chapterId) app.readAloud.chapterReady(aloud, chapter.forSpeech())
    }

    // Highlights

    private fun matcher(chapter: ChapterContent): Highlights.Index =
        matchIndex?.takeIf { it.first == chapter.id }?.second
            ?: Highlights.Index(chapter.paragraphs).also { matchIndex = chapter.id to it }

    /** Re-matches the open chapter's highlights (after the chapter or the list changed). */
    private fun updateHighlightRanges() {
        val chapter = content?.takeIf { it.hasText } ?: return
        val excerpts = seriesHighlights.filter { it.chapterId == chapter.id }.map { it.excerpt } +
            unsentHighlights.filter { it.chapterId == chapter.id }.map { it.excerpt }
        highlightRanges = if (excerpts.isEmpty()) emptyMap() else matcher(chapter).ranges(excerpts)
    }

    /**
     * The series' highlights, once per reader: the offline copy first, then
     * the server's list (saved as the new offline copy). There is no chapter
     * filter on the server, so the whole series is fetched and each chapter
     * picks its own. Failing (offline, an older server) keeps the copy.
     */
    private fun loadHighlights() = viewModelScope.launch {
        val session = app.active ?: return@launch
        val key = OfflineStore.Key.highlights(novelId)
        session.store.load(key)?.let { seriesHighlights = it }
        unsentHighlights = app.unsentHighlights(novelId)
        updateHighlightRanges()
        val fresh = try {
            buildList<Highlight> {
                var page = 1
                do {
                    val answer = session.client.highlights(novelId, page, HIGHLIGHTS_PER_PAGE)
                    addAll(answer.highlights)
                    page++
                } while (answer.hasMore && page <= HIGHLIGHTS_MAX_PAGES)
            }
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            return@launch
        }
        session.store.save(fresh, key)
        seriesHighlights = fresh
        // What was still queued a moment ago may have been sent and be in the list now.
        unsentHighlights = app.unsentHighlights(novelId)
        updateHighlightRanges()
    }

    /**
     * Saves a highlight of the open chapter through the write queue (works
     * offline, survives restarts) and tints it straight away. The excerpt and
     * note are clipped to the server's limits. False when there is nothing to save.
     */
    fun saveHighlight(excerpt: String, note: String): Boolean {
        val chapter = content?.takeIf { it.hasText } ?: return false
        val text = Highlights.clip(excerpt)
        if (text.isEmpty()) return false
        val write = WriteKind.CreateHighlight(chapter.id, text, Highlights.clip(note).ifEmpty { null })
        unsentHighlights = unsentHighlights + write
        updateHighlightRanges()
        val session = app.active ?: return true
        app.scope.launch {
            // Also into the offline copy, so it is still drawn offline after the queue has sent it.
            val key = OfflineStore.Key.highlights(novelId)
            val provisional = Highlight(
                id = 0, novelId = novelId, novelName = chapter.novelName, chapterId = chapter.id,
                chapterLabel = chapter.title, excerpt = write.excerpt, note = write.note,
            )
            session.store.save(session.store.load(key).orEmpty() + provisional, key)
            app.record(write, novelId)
        }
        return true
    }

    /** Opens chapter [id] at its last page (paging back past the first page). */
    fun openAtEnd(id: Int) {
        openAtEndId = id
        open(id)
    }

    /** The page showing [anchorOffset]. */
    fun pageForAnchor(pages: List<Pagination.Page>): Int = Pagination.pageFor(pages, anchorOffset)

    /** Applies a pending restore / "Go to latest" / look-up to the anchor; true when there was one. */
    fun takeRequest(pages: List<Pagination.Page>): Boolean {
        val request = takeScrollRequest() ?: return false
        anchorOffset = when {
            request.offset != null -> request.offset
            request.toEnd -> pages.lastOrNull()?.startOffset ?: 0
            else -> offsets.paragraphStart(request.index)
        }
        return true
    }

    /** A page is on screen: its first line is the position; the last page is the end of the chapter. */
    fun pageShown(index: Int, pages: List<Pagination.Page>) {
        val last = index >= pages.size - 1
        endVisible(last)
        if (!last) shown(offsets.paragraphAt(pages[index].startOffset), (pages[index].slices.lastOrNull()?.block ?: 0) - 1)
    }

    override fun onMarkedRead() {
        content = content?.copy(read = true, readProgress = 100)
    }

    /** Fetches the next chapter in the background so it's ready (and offline). */
    private fun prefetch(ref: ChapterRef?) {
        if (ref == null || ref.downloaded == false) return
        val session = app.active ?: return
        app.scope.launch {
            if (session.store.hasChapter(ref.id, novelId)) return@launch
            runCatching { session.client.chapter(ref.id) }.getOrNull()?.let {
                session.store.saveChapter(if (it.novelId == 0) it.copy(novelId = novelId) else it)
            }
        }
    }

    /** Re-reads only the `next` link after a check found new chapters, leaving the text alone. */
    fun refreshNext() = viewModelScope.launch {
        val current = content ?: return@launch
        if (current.next != null && current.next.downloaded != false) return@launch
        val fresh = runCatching { app.active?.client?.chapter(current.id) }.getOrNull() ?: return@launch
        val latest = content ?: return@launch
        if (latest.id == fresh.id && fresh.next != latest.next) {
            content = latest.copy(next = fresh.next)
            sawNeighbours(fresh.prev != null, fresh.next != null)
            prefetch(fresh.next)
        }
    }
}

private const val HEADER_ITEMS = 1

/** The end of a scrolled chapter is in view: its footer, or the bottom of 95% of its paragraphs (ReadMark). */
private fun endInView(list: androidx.compose.foundation.lazy.LazyListState, footerIndex: Int, paragraphCount: Int, hasText: Boolean): Boolean {
    val info = list.layoutInfo
    if (info.visibleItemsInfo.any { it.index == footerIndex }) return true
    if (!hasText) return false
    val lastFull = info.visibleItemsInfo
        .filter { it.index in HEADER_ITEMS until HEADER_ITEMS + paragraphCount && it.offset + it.size <= info.viewportEndOffset + 2 }
        .maxOfOrNull { it.index - HEADER_ITEMS } ?: -1
    return ReadMark.textEndReached(lastFull, paragraphCount)
}

/** The highlights list is read in pages of this size (the server's maximum), up to this many pages. */
private const val HIGHLIGHTS_PER_PAGE = 200
private const val HIGHLIGHTS_MAX_PAGES = 10

@OptIn(ExperimentalMaterial3Api::class, androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
fun TextReaderScreen(nav: NavController, route: ReaderRoute) {
    val app = LocalApp.current
    val model = viewModel { TextReaderViewModel(app, route, createSavedStateHandle()) }
    val settings by app.prefs.readerSettings.collectAsStateWithLifecycle(ReaderSettings())
    val eink = LocalEink.current
    val colors = if (eink) ReaderColors.Eink else settings.theme.colors()
    var chromeHidden by rememberSaveable { mutableStateOf(false) }
    var showSettings by remember { mutableStateOf(false) }
    var showChapters by remember { mutableStateOf(false) }
    // The Chapters button and the tappable title, unless the book has no other chapter to go to.
    val openChapters: (() -> Unit)? = if (model.offersChapterList) ({ showChapters = true }) else null
    /** The passage the highlight sheet is open for. */
    var highlightDraft by rememberSaveable { mutableStateOf<String?>(null) }
    val context = LocalContext.current
    val checkRevisions by app.checks.revisions.collectAsStateWithLifecycle()

    LifecycleEventEffect(Lifecycle.Event.ON_STOP) { model.stopped() }
    LifecycleEventEffect(Lifecycle.Event.ON_START) { model.started() }
    LaunchedEffect(checkRevisions[model.novelId]) { if (checkRevisions[model.novelId] != null) model.refreshNext() }
    ReaderNoticeToast(model)
    ReloadWhenServerAnswers(model.retry, showingSaved = false, showingError = model.phase is ReaderPhase.Failed) { model.load() }
    // A page chapter (manga or a comic) opened here: the page reader takes this screen's place.
    LaunchedEffect(model.pagedChapterId) {
        val id = model.pagedChapterId ?: return@LaunchedEffect
        nav.navigate(ReaderRoute(model.novelId, id, manga = true, offerLatest = route.offerLatest)) {
            popUpTo<ReaderRoute> { inclusive = true }
        }
    }
    val readAloud by app.readAloud.state.collectAsStateWithLifecycle()
    var showReadAloud by remember { mutableStateOf(false) }
    val readAloudMessage by app.readAloud.message.collectAsStateWithLifecycle()
    LaunchedEffect(readAloudMessage) {
        Toast.makeText(context, readAloudMessage ?: return@LaunchedEffect, Toast.LENGTH_LONG).show()
        app.readAloud.messageShown()
    }
    // The controls' height without the system navigation: the text ends above them.
    var readAloudBar by remember { mutableIntStateOf(0) }
    val readAloudRoom = with(LocalDensity.current) { (if (readAloud != null) readAloudBar else 0).toDp() }
    ReaderSystemBars(hidden = chromeHidden, darkSurface = colors.isDark, keepScreenOn = settings.keepScreenOn)

    Box(Modifier.fillMaxSize().background(colors.background)) {
        when (val phase = model.phase) {
            ReaderPhase.Loading -> LoadingIndicator(Modifier.align(Alignment.Center), color = colors.secondary)
            is ReaderPhase.Failed -> Failure(phase.message, colors) { model.load() }
            ReaderPhase.Loaded -> model.content?.let { content ->
                Box(Modifier.fillMaxSize().padding(bottom = readAloudRoom)) {
                    // Keyed: read-aloud can change the chapter with the screen off, when Loading is never drawn in between.
                    key(content.id) {
                        ChapterText(
                            content, model, settings, colors,
                            spoken = readAloud?.takeIf { it.chapterId == content.id }?.paragraph,
                            onTap = { chromeHidden = !chromeHidden },
                            onBackToSeries = { nav.popBackStack() },
                            // Only a write when the bars are showing: no extra redraw per turn.
                            onTurn = { if (!chromeHidden) chromeHidden = true },
                            onHighlight = { highlightDraft = it },
                        )
                    }
                }
            }
        }

        AnimatedVisibility(
            !chromeHidden,
            enter = if (eink) EnterTransition.None else fadeIn() + slideInVertically(),
            exit = if (eink) ExitTransition.None else fadeOut() + slideOutVertically(),
            modifier = Modifier.align(Alignment.TopCenter),
        ) {
            ReaderTopBar(
                model.content?.title.orEmpty(),
                model.content?.novelName.orEmpty(),
                colors,
                showingCache = model.showingCache,
                actions = {
                    if (readAloud == null && model.content?.hasText == true) {
                        IconButton(onClick = model::readAloud) {
                            Icon(Icons.Outlined.Headphones, contentDescription = "Read aloud", tint = colors.text)
                        }
                    }
                    JumpToLatestButton(colors, model::jumpToLatest)
                },
                onChapters = openChapters,
            ) { nav.popBackStack() }
        }
        Column(Modifier.align(Alignment.BottomCenter).fillMaxWidth(), horizontalAlignment = Alignment.CenterHorizontally) {
            model.latestOffer?.let { offer ->
                LatestPositionBanner(offer.message, colors, onGo = model::acceptLatest, onStay = model::declineLatest, modifier = Modifier.navigationBarsPadding())
            }
            readAloud?.let { state ->
                // Clear of the system navigation when the bar below isn't there to be.
                val clear = if (chromeHidden) Modifier.windowInsetsPadding(WindowInsets.navigationBarsIgnoringVisibility) else Modifier
                ReadAloudBar(state, app.readAloud, colors, onSettings = { showReadAloud = true }, modifier = clear.onSizeChanged { readAloudBar = it.height })
            }
            AnimatedVisibility(
                !chromeHidden,
                enter = if (eink) EnterTransition.None else fadeIn() + slideInVertically { it },
                exit = if (eink) ExitTransition.None else fadeOut() + slideOutVertically { it },
            ) {
                ReaderBottomBar(
                    colors,
                    prev = model.content?.prev,
                    next = model.content?.next,
                    onOpen = { model.open(it.id) },
                    // Previous · Chapters · page count · Reading settings · Next.
                    onChapters = openChapters,
                    trailing = {
                        IconButton(onClick = { showSettings = true }) {
                            Icon(Icons.Outlined.TextFields, contentDescription = "Reading settings", tint = colors.text)
                        }
                    },
                    middle = {
                        model.pageLabel?.let { (page, total) ->
                            Text(
                                "$page / $total",
                                color = colors.secondary,
                                style = MaterialTheme.typography.labelLarge.copy(fontFamily = BrandFonts.GeistMono),
                                modifier = Modifier.semantics { contentDescription = "Page $page of $total" },
                            )
                        }
                    },
                )
            }
        }
    }

    highlightDraft?.let { draft ->
        HighlightSheet(draft, onDismiss = { highlightDraft = null }) { excerpt, note ->
            highlightDraft = null
            if (model.saveHighlight(excerpt, note)) {
                val message = if (app.isReachable.value) "Highlight saved." else "Highlight saved. It syncs when you're back online."
                Toast.makeText(context, message, Toast.LENGTH_SHORT).show()
            }
        }
    }

    readAloud?.takeIf { showReadAloud }?.let { state -> ReadAloudSheet(state, app.readAloud) { showReadAloud = false } }
    // It ended with its sheet open: not to open by itself the next time.
    LaunchedEffect(readAloud == null) { if (readAloud == null) showReadAloud = false }

    if (showChapters) {
        ChapterListSheet(model, model.content?.novelName?.ifBlank { null } ?: model.seriesName) { showChapters = false }
    }

    if (showSettings) {
        NovarrBottomSheet(onDismissRequest = { showSettings = false }) {
            Column(Modifier.verticalScroll(rememberScrollState()).padding(horizontal = 20.dp).padding(bottom = 24.dp)) {
                Text("Reading", style = MaterialTheme.typography.titleLarge, modifier = Modifier.padding(bottom = 16.dp))
                ReaderSettingsForm()
            }
        }
    }
}

@Composable
private fun ChapterText(
    content: ChapterContent,
    model: TextReaderViewModel,
    settings: ReaderSettings,
    colors: ReaderColors,
    /** The paragraph being read aloud. */
    spoken: Int?,
    onTap: () -> Unit,
    onBackToSeries: () -> Unit,
    onTurn: () -> Unit,
    onHighlight: (String) -> Unit,
) {
    val size = settings.fontSize.sp
    // Part of the style, so the paged layout re-measures when it changes.
    val eink = LocalEink.current
    val bolder = Eink.bolderText(settings.bolder, eink)
    val statusLine = Eink.statusLine(settings.statusLine, eink)
    val sharp = Eink.sharperText(settings.sharper, eink)
    val body = TextStyle(
        fontFamily = settings.font.family(),
        fontWeight = if (bolder) FontWeight.SemiBold else null,
        fontSize = size,
        lineHeight = (settings.spacing.lineHeight).em,
        color = colors.text,
        textAlign = if (settings.justify) TextAlign.Justify else TextAlign.Start,
    )
    val title = body.copy(fontSize = size * 1.45f, lineHeight = 1.25.em, fontWeight = FontWeight.SemiBold, textAlign = TextAlign.Start)
    if (settings.mode == TextReadingMode.PAGES && content.hasText) {
        PagedChapterText(content, model, settings, colors, body, title, statusLine, sharp, spoken, onTap, onBackToSeries, onTurn, onHighlight)
    } else {
        ScrollChapterText(content, model, settings, colors, body, title, statusLine, sharp, spoken, onTap, onBackToSeries, onHighlight)
    }
}

/**
 * Continuous scrolling. The text is selectable (long-press), and the
 * selection toolbar offers "Highlight" after the usual Copy; each paragraph
 * stays its own Text, so TalkBack still reads paragraph by paragraph, and a
 * tap (no selection) still shows or hides the bars.
 */
@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
private fun ScrollChapterText(
    content: ChapterContent,
    model: TextReaderViewModel,
    settings: ReaderSettings,
    colors: ReaderColors,
    body: TextStyle,
    titleStyle: TextStyle,
    statusLine: Boolean,
    sharp: Boolean,
    spoken: Int?,
    onTap: () -> Unit,
    onBackToSeries: () -> Unit,
    onHighlight: (String) -> Unit,
) {
    val list = rememberLazyListState()
    // Follow the system font scale on top of the chosen size.
    val fontScale = LocalDensity.current.fontScale
    val paragraphCount = content.paragraphs.size
    val footerIndex = HEADER_ITEMS + (if (content.hasText) paragraphCount else 1)
    // Each paragraph's last layout, to turn the scroll position into a character offset.
    val layouts = remember(content.id) { HashMap<Int, TextLayoutResult>() }
    var anchorLive by remember(content.id) { mutableStateOf(false) }

    // Restore (or "Go to latest" within the chapter), then start tracking.
    LaunchedEffect(content.id, model.scrollRequest) {
        val request = model.takeScrollRequest()
        if (request != null) {
            val paragraph = request.index.coerceIn(0, (paragraphCount - 1).coerceAtLeast(0))
            list.scrollToItem(HEADER_ITEMS + paragraph)
            model.anchorOffset = request.offset ?: model.offsets.paragraphStart(request.index)
            // A passage inside a long paragraph: bring its line to the top.
            val inParagraph = (request.offset ?: 0) - model.offsets.paragraphStart(paragraph)
            if (request.offset != null && inParagraph > 0) {
                withFrameNanos { }
                layouts[paragraph]?.let { l ->
                    val char = inParagraph.coerceIn(0, l.layoutInput.text.length)
                    list.scrollToItem(HEADER_ITEMS + paragraph, l.getLineTop(l.getLineForOffset(char)).roundToInt())
                }
            }
        } else if (!anchorLive && model.anchorOffset > 0 && content.hasText) {
            // Back from Pages, or a re-created screen: the same line as before.
            val anchor = model.anchorOffset
            val paragraph = model.offsets.paragraphAt(anchor)
            list.scrollToItem(HEADER_ITEMS + paragraph)
            withFrameNanos { }
            layouts[paragraph]?.let { l ->
                val char = (anchor - model.offsets.paragraphStart(paragraph)).coerceIn(0, l.layoutInput.text.length)
                list.scrollToItem(HEADER_ITEMS + paragraph, l.getLineTop(l.getLineForOffset(char)).roundToInt())
            }
        }
        anchorLive = true
        if (!model.tracking) {
            delay(600)
            model.tracking = true
        }
        // Short chapters show the end straight away.
        if (endInView(list, footerIndex, paragraphCount, content.hasText)) model.endVisible(true)
    }
    LaunchedEffect(content.id) {
        snapshotFlow { list.firstVisibleItemIndex }
            .distinctUntilChanged()
            .collect { index ->
                val lastParagraph = (paragraphCount - 1).coerceAtLeast(0)
                val lastVisible = list.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: index
                model.shown((index - HEADER_ITEMS).coerceIn(0, lastParagraph), (lastVisible - HEADER_ITEMS).coerceIn(0, lastParagraph))
            }
    }
    // Read-aloud: each paragraph is brought into view as it starts, and in one taller than the screen each line.
    val readAloud = LocalApp.current.readAloud
    val eink = LocalEink.current
    LaunchedEffect(content.id, anchorLive) {
        // Not over the restore above: a second scroll would cut it short.
        if (!anchorLive) return@LaunchedEffect
        val here = readAloud.place.map { place -> place?.takeIf { it.chapterId == content.id } }
        launch {
            here.map { it?.paragraph }.distinctUntilChanged().collectLatest { paragraph ->
                if (paragraph != null) list.showSpoken(HEADER_ITEMS + paragraph, eink)
            }
        }
        here.collectLatest { place ->
            if (place == null || place.offset == 0) return@collectLatest
            layouts[place.paragraph]?.let { list.showSpokenLine(HEADER_ITEMS + place.paragraph, it, place.offset, eink) }
        }
    }
    LaunchedEffect(content.id) {
        snapshotFlow { if (anchorLive) list.firstVisibleItemIndex to list.firstVisibleItemScrollOffset else null }
            .collect { position ->
                val (index, offset) = position ?: return@collect
                val paragraph = index - HEADER_ITEMS
                model.anchorOffset = when {
                    !content.hasText || paragraph < 0 -> 0
                    paragraph >= paragraphCount -> model.offsets.paragraphStart(paragraphCount - 1)
                    else -> model.offsets.paragraphStart(paragraph) +
                        (layouts[paragraph]?.let { l ->
                            // The first line fully on screen (not one half-hidden under the top edge).
                            var line = l.getLineForVerticalPosition(offset.toFloat())
                            if (l.getLineTop(line) < offset - 1 && line < l.lineCount - 1) line++
                            l.getLineStart(line)
                        } ?: 0)
                }
            }
    }
    // The end: the footer on screen, or the bottom of 95% of the paragraphs (ReadMark).
    LaunchedEffect(content.id) {
        snapshotFlow { endInView(list, footerIndex, paragraphCount, content.hasText) }
            .distinctUntilChanged()
            .collect { visible -> model.endVisible(visible) }
    }

    // The reader's own scrolling (a finger, a wheel, TalkBack), which the app's own scrolls never dispatch here.
    // The end may have been on screen since a look-up opened: it counts if it still is once the scroll settles.
    val byHand = remember(content.id) {
        object : NestedScrollConnection {
            override fun onPreScroll(available: Offset, source: NestedScrollSource): Offset {
                if (source == NestedScrollSource.UserInput) model.movedByHand()
                return Offset.Zero
            }
        }
    }
    fun settled() {
        if (endInView(list, footerIndex, paragraphCount, content.hasText)) model.endVisible(true)
    }
    LaunchedEffect(content.id) {
        snapshotFlow { list.isScrollInProgress }.distinctUntilChanged().collect { scrolling -> if (!scrolling) settled() }
    }

    // Page keys: a screen at a time, less a line or so; past either end, the next or previous chapter (as Pages does).
    val keyScope = rememberCoroutineScope()
    val density = LocalDensity.current
    val overlapPx = with(density) { maxOf(48.dp.toPx(), (settings.fontSize * settings.spacing.lineHeight * 1.5f).sp.toPx()) }.roundToInt()
    RegisterPageKeys(novelPaged = false) { forward ->
        model.movedByHand()
        when {
            forward && !list.canScrollForward -> content.next?.let { model.open(it.id) } ?: settled()
            !forward && !list.canScrollBackward -> content.prev?.let { model.openAtEnd(it.id) }
            else -> keyScope.launch {
                val step = PageKeyMap.scrollStep(list.layoutInfo.viewportSize.height, overlapPx).toFloat()
                list.scrollBy(if (forward) step else -step)
                settled()
            }
        }
    }

    val margin = settings.margins.paddingDp.dp
    // Room for the reader's bars; stable while the system bars hide and show.
    val bars = WindowInsets.systemBarsIgnoringVisibility.asPaddingValues()
    val highlightRanges = model.highlightRanges
    val tint = colors.highlight
    val spokenMark = colors.spokenMark()
    // The selection's text is only handed out by the toolbar's own Copy (this
    // Compose version has no public selection state), so "Highlight" runs
    // that Copy against a clipboard that hands the text over instead of keeping it.
    val systemClipboard = LocalClipboard.current
    val clipboardScope = rememberCoroutineScope()
    val clipboard = remember(systemClipboard) { HighlightingClipboard(systemClipboard, clipboardScope) }
    val highlightSelection by rememberUpdatedState(onHighlight)
    // The status line takes its own strip below the list (with the navigation bar's room), so the list ends above it.
    val listBottom = if (statusLine) 96.dp else bars.calculateBottomPadding() + 96.dp
    // Whole percent through the chapter; only recomposes the strip when the number changes.
    val percent by remember(content.id, paragraphCount) {
        derivedStateOf { if (content.hasText) scrollPercent(list, HEADER_ITEMS + paragraphCount) else null }
    }
    // The whole book: the chapters before this one plus the same chapter fraction (BookProgress).
    val span by rememberBookSpan(model, content.id)
    val bookPercent by remember(content.id, paragraphCount) {
        derivedStateOf { span?.let { BookProgress.percent(it, (percent ?: 0) / 100.0) } }
    }
    Column(Modifier.fillMaxSize()) {
        CompositionLocalProvider(LocalClipboard provides clipboard) {
            SelectionContainer(
                Modifier
                    .weight(1f)
                    .filterTextContextMenuComponents { component ->
                        // Keeps everything; only notes the current menu's Copy.
                        if (component is TextContextMenuItem && component.key == TextContextMenuKeys.CopyKey) clipboard.copyItem = component
                        true
                    }
                    .appendTextContextMenuComponents {
                        item(HighlightMenuItem, "Highlight") {
                            clipboard.highlight(this) { text -> text.trim().takeIf { it.isNotEmpty() }?.let(highlightSelection) }
                            close()
                        }
                    },
            ) {
                LazyColumn(
                    state = list,
                    modifier = Modifier
                        .fillMaxSize()
                        .nestedScroll(byHand)
                        .clickable(interactionSource = remember { MutableInteractionSource() }, indication = null, onClickLabel = "Show or hide controls", onClick = onTap),
                    contentPadding = PaddingValues(top = bars.calculateTopPadding() + 64.dp, bottom = listBottom),
                    horizontalAlignment = Alignment.CenterHorizontally,
                ) {
                    item(key = "header") {
                        DisableSelection {
                            ChapterHeader(content, colors, titleStyle, Modifier.widthIn(max = settings.width.maxWidthDp.dp).fillMaxWidth().padding(horizontal = margin), sharp = sharp)
                        }
                    }
                    if (content.hasText) {
                        itemsIndexed(content.paragraphs, key = { index, _ -> index }) { index, paragraph ->
                            val ranges = highlightRanges[index]
                            val text = remember(paragraph, ranges, tint) { highlighted(paragraph, ranges, tint) }
                            // One node per paragraph, so TalkBack reads (and resumes) paragraph by paragraph.
                            Text(
                                text,
                                style = body,
                                onTextLayout = { layouts[index] = it },
                                modifier = Modifier
                                    .widthIn(max = settings.width.maxWidthDp.dp)
                                    .fillMaxWidth()
                                    .padding(horizontal = margin)
                                    .padding(bottom = (settings.fontSize * 0.9f * fontScale).dp)
                                    .then(if (index == spoken) Modifier.background(spokenMark, RoundedCornerShape(3.dp)) else Modifier)
                                    // Inside the padding: the layer holds just the paragraph's lines.
                                    .sharpText(sharp),
                            )
                        }
                    } else {
                        item(key = "missing") { DisableSelection { NotDownloaded(colors) } }
                    }
                    item(key = "footer") {
                        DisableSelection {
                            Footer(content, model, colors, onBackToSeries, Modifier.widthIn(max = settings.width.maxWidthDp.dp).padding(horizontal = margin))
                        }
                    }
                }
            }
        }
        if (statusLine) {
            ScrollStatusStrip(colors, bars.calculateBottomPadding(), settings.width.maxWidthDp.dp, margin, percent = { percent }, bookPercent = { bookPercent })
        }
    }
}

/**
 * Whole percent through a scrolled chapter of [total] items (the heading
 * and the paragraphs; the footer comes after them): where the top of the
 * list area and the bottom of the screen fall, in items (ReadingStatus).
 */
private fun scrollPercent(list: androidx.compose.foundation.lazy.LazyListState, total: Int): Int {
    val info = list.layoutInfo
    val visible = info.visibleItemsInfo
    if (visible.isEmpty()) return 0
    fun positionAt(y: Int): Double {
        val item = visible.firstOrNull { y < it.offset + it.size } ?: return visible.last().index + 1.0
        return ReadingStatus.itemPosition(item.index, y - item.offset, item.size)
    }
    // Top: just below the top padding (0 is where the heading starts); bottom: the screen's edge.
    return ReadingStatus.scrollPercent(positionAt(0), positionAt(info.viewportEndOffset), total)
}

/**
 * The system clipboard, except while [highlight] runs the selection's Copy
 * ([copyItem], noted as the menu is built): the text it puts here goes to
 * that callback instead (once), so the clipboard is left alone.
 */
private class HighlightingClipboard(private val system: Clipboard, private val scope: CoroutineScope) : Clipboard {
    var copyItem: TextContextMenuItem? = null
    private var capture: ((String) -> Unit)? = null

    fun highlight(session: TextContextMenuSession, onText: (String) -> Unit) {
        val copy = copyItem ?: return
        capture = onText
        copy.onClick(session)
        // Copy writes asynchronously; should it write nothing, a later real Copy must still reach the clipboard.
        scope.launch {
            delay(1_000)
            if (capture === onText) capture = null
        }
    }

    override suspend fun getClipEntry(): ClipEntry? = system.getClipEntry()

    override suspend fun setClipEntry(clipEntry: ClipEntry?) {
        val onText = capture ?: return system.setClipEntry(clipEntry)
        capture = null
        val clip = clipEntry?.clipData
        val text = if (clip != null && clip.itemCount > 0) clip.getItemAt(0).text?.toString() else null
        if (text != null) onText(text)
    }

    override val nativeClipboard: NativeClipboard get() = system.nativeClipboard
}

/** Identifies the reader's "Highlight" entry in the text selection toolbar. */
private object HighlightMenuItem

/** [paragraph] with [ranges] (highlighted characters) tinted. */
internal fun highlighted(paragraph: String, ranges: List<IntRange>?, tint: Color): AnnotatedString {
    if (ranges.isNullOrEmpty()) return AnnotatedString(paragraph)
    return buildAnnotatedString {
        append(paragraph)
        ranges.forEach { range ->
            val end = (range.last + 1).coerceAtMost(paragraph.length)
            if (range.first in 0 until end) addStyle(SpanStyle(background = tint), range.first, end)
        }
    }
}

/**
 * Series name, chapter title and a short rule; the paged layout measures the same pieces (HeaderMetrics).
 * [sharp]: "Sharper text" on the title (the chapter's text), not on the quieter series name.
 */
@Composable
internal fun ChapterHeader(content: ChapterContent, colors: ReaderColors, titleStyle: TextStyle, modifier: Modifier, sharp: Boolean = false) {
    Column(
        modifier.padding(top = HeaderMetrics.TOP.dp, bottom = HeaderMetrics.BOTTOM.dp).semantics(mergeDescendants = true) { heading() },
        verticalArrangement = Arrangement.spacedBy(HeaderMetrics.GAP.dp),
    ) {
        if (content.novelName.isNotEmpty()) {
            Text(content.novelName.uppercase(), style = MaterialTheme.typography.labelMedium, color = colors.secondary, maxLines = 2)
        }
        Text(content.title, style = titleStyle, color = colors.text, modifier = Modifier.sharpText(sharp))
        Box(Modifier.padding(top = 4.dp).width(36.dp).height(3.dp).background(MaterialTheme.colorScheme.primary))
    }
}

@Composable
private fun NotDownloaded(colors: ReaderColors) {
    Column(
        Modifier.fillMaxWidth().padding(horizontal = 32.dp, vertical = 60.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Icon(Icons.Outlined.CloudDownload, contentDescription = null, tint = colors.secondary, modifier = Modifier.size(40.dp))
        Text("Not downloaded yet", style = MaterialTheme.typography.titleMedium, color = colors.text)
        Text(
            "Your Novarr server hasn't fetched this chapter yet. It will be readable here once the server downloads it.",
            style = MaterialTheme.typography.bodyMedium,
            color = colors.secondary,
            textAlign = TextAlign.Center,
        )
    }
}

@Composable
internal fun Footer(content: ChapterContent, model: BaseReaderViewModel, colors: ReaderColors, onBackToSeries: () -> Unit, modifier: Modifier) {
    Column(modifier.fillMaxWidth().padding(top = 16.dp), horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(16.dp)) {
        if (content.hasText) BrandMark(Modifier.width(22.dp).padding(top = 24.dp), color = if (colors.eink) colors.secondary else colors.secondary.copy(alpha = 0.5f))
        ChapterButtons(content.prev, content.next, colors) { model.open(it.id) }
        val next = content.next
        when {
            next != null -> CenteredNote(next.title + if (next.downloaded == false) " · not downloaded yet" else "", colors.secondary)
            content.downloaded -> {
                if (model.isBook) {
                    CenteredNote("The end.", colors.secondary)
                } else {
                    CenteredNote("You're all caught up.", colors.secondary)
                    CheckForChaptersControl(model.novelId, compact = true, tint = colors.secondary)
                }
                TextButton(onClick = onBackToSeries) { Text("Back to series") }
            }
        }
    }
}

@Composable
fun ChapterButtons(
    prev: ChapterRef?,
    next: ChapterRef?,
    colors: ReaderColors,
    unit: MediumUnit = MediumUnit.CHAPTER,
    /** A right-to-left series: Next on the left, pointing left, like its pages. */
    rightToLeft: Boolean = false,
    onOpen: (ChapterRef) -> Unit,
) {
    val previousButton: @Composable RowScope.() -> Unit = {
        prev?.let {
            Button(
                onClick = { onOpen(it) },
                colors = ButtonDefaults.buttonColors(containerColor = colors.quietFill, contentColor = colors.text),
                border = colors.rule,
                shape = RoundedCornerShape(12.dp),
                modifier = Modifier.weight(1f).heightIn(min = 48.dp),
            ) {
                if (!rightToLeft) Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = null)
                Text("Previous")
                if (rightToLeft) Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null)
            }
        }
    }
    val nextButton: @Composable RowScope.() -> Unit = {
        next?.let {
            Button(onClick = { onOpen(it) }, shape = RoundedCornerShape(12.dp), modifier = Modifier.weight(1f).heightIn(min = 48.dp)) {
                if (rightToLeft) Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = null)
                Text("Next ${unit.singular}")
                if (!rightToLeft) Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null)
            }
        }
    }
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        for (side in listOf(ChapterArrows.left(rightToLeft), ChapterArrows.right(rightToLeft))) {
            if (side == ChapterArrows.Target.PREVIOUS) previousButton() else nextButton()
        }
    }
}

@Composable
fun ReaderTopBar(
    title: String,
    subtitle: String,
    colors: ReaderColors,
    showingCache: Boolean = false,
    actions: @Composable () -> Unit = {},
    /** Tapping the titles opens the chapter list; null when there is none to open. */
    onChapters: (() -> Unit)? = null,
    onBack: () -> Unit,
) {
    // E-ink: a 1 dp black rule instead of a shadow.
    Surface(color = colors.background, contentColor = colors.text, shadowElevation = if (colors.eink) 0.dp else 3.dp, modifier = Modifier.fillMaxWidth()) {
        Column {
            Row(
                Modifier.windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))
                    .heightIn(min = 56.dp)
                    .padding(end = 16.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                IconButton(onClick = onBack) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back", tint = colors.text) }
                Column(
                    Modifier
                        .weight(1f)
                        .heightIn(min = 48.dp)
                        .then(if (onChapters != null) Modifier.clickable(onClickLabel = "Chapters", role = Role.Button, onClick = onChapters) else Modifier),
                    verticalArrangement = Arrangement.Center,
                ) {
                    Text(title, color = colors.text, style = MaterialTheme.typography.titleMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                    val sub = listOfNotNull(subtitle.takeIf { it.isNotBlank() }, "offline copy".takeIf { showingCache }).joinToString(" · ")
                    if (sub.isNotEmpty()) Text(sub, color = colors.secondary, style = MaterialTheme.typography.labelMedium, maxLines = 1, overflow = TextOverflow.Ellipsis)
                }
                actions()
            }
            if (colors.eink) HorizontalDivider(thickness = 1.dp, color = colors.text)
        }
    }
}

@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
fun ReaderBottomBar(
    colors: ReaderColors,
    prev: ChapterRef?,
    next: ChapterRef?,
    onOpen: (ChapterRef) -> Unit,
    /** The Chapters button beside Previous; null hides it (a single-chapter book). */
    onChapters: (() -> Unit)? = null,
    /** Beside Next, balancing the Chapters button (the text reader's settings). */
    trailing: @Composable () -> Unit = {},
    unit: MediumUnit = MediumUnit.CHAPTER,
    /** A right-to-left series: the arrows follow its pages (next on the left). */
    rightToLeft: Boolean = false,
    middle: @Composable () -> Unit,
) {
    Surface(color = colors.background, contentColor = colors.text, shadowElevation = if (colors.eink) 0.dp else 3.dp, modifier = Modifier.fillMaxWidth()) {
        Column {
            if (colors.eink) HorizontalDivider(thickness = 1.dp, color = colors.text)
            Row(
                // E-ink: the final inset straight away, not one that follows the system bars sliding in.
                Modifier
                    .then(if (colors.eink) Modifier.windowInsetsPadding(WindowInsets.navigationBarsIgnoringVisibility) else Modifier.navigationBarsPadding())
                    .heightIn(min = 56.dp)
                    .padding(horizontal = 8.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                // E-ink: a disabled arrow in opaque light grey rather than a faded black.
                val disabled = if (colors.eink) Color(0xFFBBBBBB) else colors.text.copy(alpha = 0.3f)
                val iconColors = IconButtonDefaults.iconButtonColors(contentColor = colors.text, disabledContentColor = disabled)
                // Left end: the previous chapter, or the next one in a right-to-left series.
                val leftTarget = if (ChapterArrows.left(rightToLeft) == ChapterArrows.Target.NEXT) next else prev
                IconButton(onClick = { leftTarget?.let(onOpen) }, enabled = leftTarget != null, colors = iconColors) {
                    Icon(Icons.AutoMirrored.Filled.KeyboardArrowLeft, contentDescription = arrowName(ChapterArrows.left(rightToLeft), unit))
                }
                onChapters?.let {
                    IconButton(onClick = it, colors = iconColors) {
                        Icon(Icons.AutoMirrored.Outlined.FormatListBulleted, contentDescription = unit.capitalisedPlural)
                    }
                }
                Spacer(Modifier.weight(1f))
                middle()
                Spacer(Modifier.weight(1f))
                trailing()
                val rightTarget = if (ChapterArrows.right(rightToLeft) == ChapterArrows.Target.NEXT) next else prev
                IconButton(onClick = { rightTarget?.let(onOpen) }, enabled = rightTarget != null, colors = iconColors) {
                    Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = arrowName(ChapterArrows.right(rightToLeft), unit))
                }
            }
        }
    }
}

private fun arrowName(target: ChapterArrows.Target, unit: MediumUnit): String =
    if (target == ChapterArrows.Target.NEXT) "Next ${unit.singular}" else "Previous ${unit.singular}"

@Composable
fun Failure(message: String, colors: ReaderColors, onRetry: () -> Unit) {
    Column(
        Modifier.fillMaxSize().padding(32.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.Center,
    ) {
        Text("Couldn't open this chapter", style = MaterialTheme.typography.titleLarge, color = colors.text, textAlign = TextAlign.Center)
        Spacer(Modifier.height(8.dp))
        Text(message, style = MaterialTheme.typography.bodyMedium, color = colors.secondary, textAlign = TextAlign.Center)
        Spacer(Modifier.height(16.dp))
        Button(onClick = onRetry) { Text("Try again") }
    }
}
