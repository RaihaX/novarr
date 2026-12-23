package au.com.atomicinsights.novarr.ui.reader

import au.com.atomicinsights.novarr.ui.components.InstantMotionOnEink
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import androidx.compose.foundation.gestures.detectHorizontalDragGestures
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import au.com.atomicinsights.novarr.domain.PageKeyMap
import au.com.atomicinsights.novarr.store.ReaderSettings
import au.com.atomicinsights.novarr.ui.components.LoadingIndicator
import au.com.atomicinsights.novarr.ui.theme.LocalEink
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.slideInVertically
import androidx.compose.animation.slideOutVertically
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.systemBarsIgnoringVisibility
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.ViewCarousel
import androidx.compose.material3.Button
import androidx.compose.material3.DropdownMenu
import androidx.compose.material3.DropdownMenuItem
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.RadioButton
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.selected
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.createSavedStateHandle
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.domain.MangaModeOverride
import au.com.atomicinsights.novarr.domain.TapAction
import au.com.atomicinsights.novarr.domain.TapZones
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LifecycleEventEffect
import androidx.lifecycle.viewmodel.compose.viewModel
import androidx.navigation.NavController
import coil3.compose.SubcomposeAsyncImage
import java.io.File
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ChapterRef
import au.com.atomicinsights.novarr.api.MangaPage
import au.com.atomicinsights.novarr.api.MangaPages
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.ReadingMode
import au.com.atomicinsights.novarr.domain.SavedCopyGrace
import au.com.atomicinsights.novarr.domain.ShownPage
import au.com.atomicinsights.novarr.store.ReaderTheme
import au.com.atomicinsights.novarr.ui.ReaderRoute
import au.com.atomicinsights.novarr.ui.components.CenteredNote
import au.com.atomicinsights.novarr.ui.components.CheckForChaptersControl
import au.com.atomicinsights.novarr.ui.components.LocalApp

class MangaReaderViewModel(app: AppModel, route: ReaderRoute, saved: SavedStateHandle) :
    BaseReaderViewModel(app, route.novelId, route.chapterId, route.offerLatest, saved) {
    var pages by mutableStateOf<MangaPages?>(null)
        private set

    /** Downloaded page images for the open chapter, by page number. */
    var localFiles by mutableStateOf<Map<Int, File>>(emptyMap())
        private set

    /** The page shown, for the "3 / 12" indicator. */
    var currentPage by mutableStateOf(0)

    override val itemCount: Int get() = pages?.pages?.size ?: 0
    override val shownChapterId: Int? get() = pages?.chapter?.id
    override val hasContent: Boolean get() = itemCount > 0
    override val nextChapterId: Int? get() = pages?.next?.id

    /** This device's choice for the series (Follow series / Pages / Scroll); not sent to the server. */
    var override by mutableStateOf(MangaModeOverride.FOLLOW)
        private set

    /** The series' own mode, from the server. */
    val seriesMode: ReadingMode get() = ReadingMode.from(pages?.readingMode)

    /** The layout in use: the series' mode unless overridden on this device. */
    val mode: ReadingMode get() = override.resolve(seriesMode)

    private val server: String? = app.active?.server

    init {
        load()
        checkLatestPosition()
        server?.let { server ->
            viewModelScope.launch { app.prefs.mangaMode(server, novelId).collect { override = it } }
        }
    }

    /** Remembers [value] for this series on this device and re-lays the chapter out at the same page. */
    fun chooseMode(value: MangaModeOverride) {
        if (value == override) return
        val before = mode
        override = value
        if (mode != before && pages != null) {
            // Positions are ignored until the new layout has settled on the page.
            tracking = false
            scrollRequest = ScrollRequest(currentPage)
        }
        val server = server ?: return
        app.scope.launch { app.prefs.setMangaMode(server, novelId, value) }
    }

    override suspend fun loadChapter(id: Int) {
        pages = null
        currentPage = 0
        val session = app.active
        val cached = session?.store?.mangaChapter(id, novelId)
        var loaded: MangaPages? = null
        var failure: ApiError? = null
        if (session != null) {
            try {
                // Asked before the request too: a write sent while the answer is on its way has left
                // the queue by then, but the answer may still carry the place from before it.
                val unsentBefore = cached != null && app.hasUnsentWrite(id)
                // Null: no answer in time and a saved copy to show instead (not a failure).
                val answer = SavedCopyGrace.answer(cached != null, SavedCopyGrace.CHAPTER_MS) { session.client.mangaPages(id) }
                if (answer != null) {
                    var fresh: MangaPages = answer
                    app.noteSuccess()
                    // Unsent local progress for this chapter is newer than what the server knows.
                    if (cached != null && (unsentBefore || app.hasUnsentWrite(id))) {
                        fresh = fresh.copy(chapter = fresh.chapter.copy(progress = cached.chapter.progress, read = fresh.chapter.read || cached.chapter.read))
                    }
                    loaded = fresh
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                failure = ApiError.from(e)
                app.noteFailure(failure)
            }
        }
        if (id != chapterId) return
        showingCache = loaded == null && cached != null
        var chapter = loaded ?: cached ?: run {
            phase = ReaderPhase.Failed(failure?.userMessage ?: "This ${unit.singular} isn't available.")
            return
        }
        localFiles = session?.store?.let { store ->
            chapter.pages.mapNotNull { page -> store.pageFile(novelId, id, page.page).takeIf { it.exists() }?.let { page.page to it } }.toMap()
        }.orEmpty()
        val forced = takeForcedProgress(id)
        if (forced != null) {
            chapter = chapter.copy(chapter = chapter.chapter.copy(progress = forced))
            session?.store?.updateChapterState(id, novelId, forced, null)
        }
        // The layout must be known before the first page is shown.
        server?.let { override = app.prefs.mangaMode(it, novelId).first() }
        pages = chapter
        sawNeighbours(chapter.prev != null, chapter.next != null)
        val progress = forced ?: chapter.chapter.progress
        val restore = if (progress != null && (forced != null || progress < 100)) LatestPosition.itemIndex(progress, chapter.pages.size) else null
        currentPage = restore ?: 0
        loaded(chapter.chapter.read, chapter.chapter.progress, restore)
    }

    override fun onMarkedRead() {
        pages = pages?.let { it.copy(chapter = it.chapter.copy(read = true, progress = 100)) }
    }

    /** The image to load: the downloaded copy, else the pre-signed URL exactly as the API gave it. */
    fun model(page: MangaPage): Any = localFiles[page.page] ?: page.url

    /** The page a layout being created starts on: the one asked for, or, on a re-created screen, the one it was on. */
    fun startPage(): Int = ShownPage.start(waitingRequest?.index, currentPage, itemCount)

    /** The page asked for and not gone to yet, if any (it counts as gone to from here on). */
    fun takeRequestedPage(): Int? =
        takeScrollRequest()?.let { ShownPage.start(it.index, currentPage, itemCount) }?.also { currentPage = it }

    /** The last page counts as the end of the chapter (the read mark), not as a position. */
    fun pageShown(index: Int) {
        currentPage = index
        val last = index >= itemCount - 1
        endVisible(last)
        if (!last) moved(index)
    }
}

@Composable
fun MangaReaderScreen(nav: NavController, route: ReaderRoute) {
    val app = LocalApp.current
    val model = viewModel { MangaReaderViewModel(app, route, createSavedStateHandle()) }
    val eink = LocalEink.current
    // Pages read best on black, whatever the text reader's theme; on e-ink, white with black chrome.
    val colors = if (eink) ReaderColors.Eink else ReaderTheme.BLACK.colors().copy(text = Color(0xFFE6E6E6))
    val settings by app.prefs.readerSettings.collectAsStateWithLifecycle(ReaderSettings())
    var chromeHidden by rememberSaveable { mutableStateOf(false) }
    var showChapters by remember { mutableStateOf(false) }
    // The Chapters button and the tappable title, unless the series has no other chapter to go to.
    val openChapters: (() -> Unit)? = if (model.offersChapterList) ({ showChapters = true }) else null

    LifecycleEventEffect(Lifecycle.Event.ON_STOP) { model.stopped() }
    LifecycleEventEffect(Lifecycle.Event.ON_START) { model.started() }
    ReaderNoticeToast(model)
    // Always awake, except on e-ink, where the reader setting decides (the panel holds the page anyway).
    ReaderSystemBars(hidden = chromeHidden, darkSurface = colors.isDark, keepScreenOn = if (eink) settings.keepScreenOn else true)

    Box(Modifier.fillMaxSize().background(colors.background)) {
        when (val phase = model.phase) {
            ReaderPhase.Loading -> LoadingIndicator(Modifier.align(Alignment.Center), color = colors.secondary)
            is ReaderPhase.Failed -> Failure(phase.message, colors) { model.load() }
            ReaderPhase.Loaded -> model.pages?.let { pages ->
                if (pages.pages.isEmpty()) {
                    Column(Modifier.align(Alignment.Center).padding(32.dp)) {
                        CenteredNote("This ${model.unit.singular}'s pages haven't been downloaded on the server yet.", colors.secondary)
                    }
                } else if (model.mode.paged) {
                    PagedChapter(pages, model, colors, onTap = { chromeHidden = !chromeHidden }, onOpen = { model.open(it.id) })
                } else {
                    VerticalChapter(pages, model, colors, onTap = { chromeHidden = !chromeHidden }, onOpen = { model.open(it.id) })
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
                model.pages?.chapter?.let { model.unit.label(it.label, it.number) }.orEmpty(),
                modeLabel(model),
                colors,
                model.showingCache,
                actions = {
                    JumpToLatestButton(colors, model::jumpToLatest)
                    ModeMenu(model, colors)
                },
                onChapters = openChapters,
            ) { nav.popBackStack() }
        }
        Column(Modifier.align(Alignment.BottomCenter).fillMaxWidth(), horizontalAlignment = Alignment.CenterHorizontally) {
            model.latestOffer?.let { offer ->
                LatestPositionBanner(offer.message, colors, onGo = model::acceptLatest, onStay = model::declineLatest, modifier = Modifier.navigationBarsPadding())
            }
            AnimatedVisibility(
                !chromeHidden,
                enter = if (eink) EnterTransition.None else fadeIn() + slideInVertically { it },
                exit = if (eink) ExitTransition.None else fadeOut() + slideOutVertically { it },
            ) {
                ReaderBottomBar(
                    colors, model.pages?.prev, model.pages?.next, onOpen = { model.open(it.id) }, onChapters = openChapters,
                    unit = model.unit, rightToLeft = model.mode.rightToLeft,
                ) {
                    val total = model.pages?.pages?.size ?: 0
                    if (total > 0) {
                        Text(
                            "${model.currentPage + 1} / $total",
                            color = colors.text,
                            style = MaterialTheme.typography.labelLarge.copy(fontFamily = BrandFonts.GeistMono),
                            modifier = Modifier.semantics { contentDescription = "Page ${model.currentPage + 1} of $total" },
                        )
                    }
                }
            }
        }
    }

    if (showChapters) {
        ChapterListSheet(model, model.seriesName) { showChapters = false }
    }
}

private fun modeLabel(model: MangaReaderViewModel): String = when (model.mode) {
    ReadingMode.RIGHT_TO_LEFT -> "Right to left"
    ReadingMode.LEFT_TO_RIGHT -> "Left to right"
    ReadingMode.VERTICAL -> "Vertical scroll"
}

/** The reader's menu: how this series is laid out on this device. */
@Composable
private fun ModeMenu(model: MangaReaderViewModel, colors: ReaderColors) {
    var open by remember { mutableStateOf(false) }
    Box {
        IconButton(onClick = { open = true }) {
            Icon(Icons.Outlined.ViewCarousel, contentDescription = "Reading mode: ${model.override.title}", tint = colors.text)
        }
        // E-ink: the menu appears and goes at once, without growing or fading.
        InstantMotionOnEink {
            DropdownMenu(expanded = open, onDismissRequest = { open = false }) {
                Text(
                    "Reading mode",
                    style = MaterialTheme.typography.labelLarge,
                    color = MaterialTheme.colorScheme.onSurfaceVariant,
                    modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp).semantics { heading() },
                )
                MangaModeOverride.entries.forEach { option ->
                    val selected = option == model.override
                    DropdownMenuItem(
                        text = {
                            Column {
                                Text(option.title)
                                if (option == MangaModeOverride.FOLLOW) {
                                    Text(seriesLabel(model.seriesMode), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant)
                                }
                            }
                        },
                        leadingIcon = { RadioButton(selected = selected, onClick = null) },
                        onClick = {
                            open = false
                            model.chooseMode(option)
                        },
                        modifier = Modifier.heightIn(min = 48.dp).semantics {
                            this.selected = selected
                            role = Role.RadioButton
                        },
                    )
                }
            }
        }
    }
}

private fun seriesLabel(mode: ReadingMode): String = when (mode) {
    ReadingMode.RIGHT_TO_LEFT -> "Pages, right to left"
    ReadingMode.LEFT_TO_RIGHT -> "Pages, left to right"
    ReadingMode.VERTICAL -> "Vertical scroll"
}

/** Paged reading (ltr / rtl): one page per screen, pinch to zoom, and a last page with chapter links. */
@Composable
private fun PagedChapter(pages: MangaPages, model: MangaReaderViewModel, colors: ReaderColors, onTap: () -> Unit, onOpen: (ChapterRef) -> Unit) {
    val count = pages.pages.size
    val pager = rememberPagerState(initialPage = remember(pages.chapter.id) { model.startPage() }) { count + 1 }
    LaunchedEffect(pages.chapter.id, model.scrollRequest) {
        model.takeRequestedPage()?.let { pager.scrollToPage(it) }
        if (!model.tracking) {
            delay(600)
            model.tracking = true
            model.pageShown(pager.currentPage.coerceAtMost(count - 1))
        }
    }
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { pager.currentPage }.distinctUntilChanged().collect { model.pageShown(it.coerceAtMost(count - 1)) }
    }
    val scope = rememberCoroutineScope()
    val rightToLeft = model.mode.rightToLeft
    val eink = LocalEink.current
    fun turn(forward: Boolean) {
        val target = pager.currentPage + if (forward) 1 else -1
        when {
            // E-ink: straight to the page, no slide.
            target in 0..count -> scope.launch { if (eink) pager.scrollToPage(target) else pager.animateScrollToPage(target) }
            // Past the end page: the next chapter, as its button would.
            forward -> pages.next?.let(onOpen)
        }
    }
    // Forward is always the next page, whichever way the series reads.
    RegisterPageKeys(novelPaged = false) { forward -> turn(forward) }
    val swipeThreshold = with(LocalDensity.current) { 48.dp.toPx() }
    HorizontalPager(
        state = pager,
        reverseLayout = rightToLeft,
        beyondViewportPageCount = 1,
        // E-ink: the page doesn't follow the finger; a swipe turns it in one go (as the novel Pages mode does).
        userScrollEnabled = !eink,
        modifier = Modifier
            .fillMaxSize()
            .then(
                if (eink) Modifier.pointerInput(rightToLeft) {
                    var dx = 0f
                    detectHorizontalDragGestures(
                        onDragStart = { dx = 0f },
                        onDragEnd = {
                            when (TapZones.swipeAction(dx, swipeThreshold, rightToLeft)) {
                                TapAction.NEXT -> turn(true)
                                TapAction.PREVIOUS -> turn(false)
                                else -> Unit
                            }
                        },
                    ) { change, amount ->
                        change.consume()
                        dx += amount
                    }
                } else Modifier,
            )
            .semantics {
                customActions = listOf(
                    CustomAccessibilityAction("Next page") { turn(true); true },
                    CustomAccessibilityAction("Previous page") { turn(false); true },
                )
            },
        key = { it },
    ) { index ->
        if (index == count) {
            EndOfChapter(pages, model, colors, onOpen)
        } else {
            val zoom = remember(index) { ZoomState() }
            // Outer thirds turn the page (the left one goes forward in right-to-left series); the middle toggles the controls.
            val onPageTap: (Offset, Int) -> Unit = { at, width ->
                when (TapZones.actionFor(at.x, width.toFloat(), rightToLeft)) {
                    TapAction.NEXT -> turn(true)
                    TapAction.PREVIOUS -> turn(false)
                    TapAction.TOGGLE_CONTROLS -> onTap()
                }
            }
            // E-ink: no double-tap zoom, so a single tap turns at once (pinch still zooms).
            Box(Modifier.fillMaxSize().zoomable(zoom, doubleTap = !eink, onTap = onPageTap), contentAlignment = Alignment.Center) {
                PageImage(model.model(pages.pages[index]), index, count, ContentScale.Fit, Modifier.fillMaxSize(), colors)
            }
        }
    }
}

/** Vertical (webtoon) reading: pages stacked full width; pinch zooms the strip. */
@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
private fun VerticalChapter(pages: MangaPages, model: MangaReaderViewModel, colors: ReaderColors, onTap: () -> Unit, onOpen: (ChapterRef) -> Unit) {
    val count = pages.pages.size
    val list = rememberLazyListState(initialFirstVisibleItemIndex = remember(pages.chapter.id) { model.startPage() })
    val zoom = remember(pages.chapter.id) { ZoomState(maxScale = 3f) }
    val eink = LocalEink.current
    // Page keys: a screen at a time, less a strip so the reader keeps their place; past the end, the next chapter.
    val keyScope = rememberCoroutineScope()
    val overlapPx = with(LocalDensity.current) { 48.dp.toPx() }.toInt()
    RegisterPageKeys(novelPaged = false) { forward ->
        when {
            forward && !list.canScrollForward -> pages.next?.let(onOpen)
            !forward && !list.canScrollBackward -> Unit
            else -> keyScope.launch {
                val step = PageKeyMap.scrollStep(list.layoutInfo.viewportSize.height, overlapPx).toFloat()
                list.scrollBy(if (forward) step else -step)
            }
        }
    }
    // The page to report; null until the strip is laid out (a re-created one would report the end as a lower page).
    fun shownPage(): Int? {
        val info = list.layoutInfo
        if (info.visibleItemsInfo.isEmpty()) return null
        val last = info.visibleItemsInfo.firstOrNull { it.index == count - 1 }
        return ShownPage.vertical(list.firstVisibleItemIndex, last?.let { it.offset + it.size }, info.viewportEndOffset, count)
    }
    LaunchedEffect(pages.chapter.id, model.scrollRequest) {
        model.takeRequestedPage()?.let { list.scrollToItem(it) }
        if (!model.tracking) {
            delay(600)
            model.tracking = true
            // Reported again, now that it counts: an end already on screen would otherwise never mark the chapter read.
            shownPage()?.let(model::pageShown)
        }
    }
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { shownPage() }.filterNotNull().distinctUntilChanged().collect { model.pageShown(it) }
    }
    LazyColumn(
        state = list,
        modifier = Modifier.fillMaxSize().zoomable(zoom, panY = false, doubleTap = !eink, onTap = { _, _ -> onTap() }),
        horizontalAlignment = Alignment.CenterHorizontally,
        // Page 1 starts below the reader's top bar; stable while system bars hide and show.
        contentPadding = WindowInsets.systemBarsIgnoringVisibility.asPaddingValues().let {
            PaddingValues(top = it.calculateTopPadding() + 64.dp, bottom = it.calculateBottomPadding() + 72.dp)
        },
    ) {
        itemsIndexed(pages.pages, key = { _, page -> page.page }) { index, page ->
            val ratio = page.aspect?.let { 1f / it }
            PageImage(
                model.model(page), index, count, ContentScale.FillWidth,
                Modifier.widthIn(max = 900.dp).fillMaxWidth().then(if (ratio != null) Modifier.aspectRatio(ratio) else Modifier.heightIn(min = 300.dp)),
                colors,
            )
        }
        item(key = "end") { EndOfChapter(pages, model, colors, onOpen) }
    }
}

@Composable
private fun PageImage(data: Any, index: Int, count: Int, scale: ContentScale, modifier: Modifier, colors: ReaderColors) {
    // "Try again" on a page that didn't load: a new request for this page only.
    var attempt by remember(data) { mutableIntStateOf(0) }
    key(attempt) {
        SubcomposeAsyncImage(
            model = data,
            contentDescription = "Page ${index + 1} of $count",
            contentScale = scale,
            modifier = modifier,
            loading = { Box(Modifier.fillMaxWidth().heightIn(min = 300.dp), contentAlignment = Alignment.Center) { LoadingIndicator(color = if (colors.eink) colors.secondary else Color.Unspecified) } },
            error = {
                Box(Modifier.fillMaxWidth().heightIn(min = 300.dp), contentAlignment = Alignment.Center) {
                    Column(horizontalAlignment = Alignment.CenterHorizontally, verticalArrangement = Arrangement.spacedBy(8.dp)) {
                        Text("Couldn't load page ${index + 1}", color = if (colors.eink) colors.text else Color(0xFFBDBDBD), textAlign = TextAlign.Center)
                        Button(onClick = { attempt++ }) { Text("Try again") }
                    }
                }
            },
        )
    }
}

@Composable
private fun EndOfChapter(pages: MangaPages, model: MangaReaderViewModel, colors: ReaderColors, onOpen: (ChapterRef) -> Unit) {
    Box(Modifier.fillMaxSize().padding(24.dp), contentAlignment = Alignment.Center) {
        Column(
            Modifier.widthIn(max = 520.dp).fillMaxWidth().padding(vertical = 32.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
            verticalArrangement = Arrangement.spacedBy(16.dp),
        ) {
            Text("End of ${model.unit.label(pages.chapter.label, pages.chapter.number)}", color = colors.text, style = MaterialTheme.typography.titleMedium, textAlign = TextAlign.Center)
            ChapterButtons(pages.prev, pages.next, colors, model.unit, model.mode.rightToLeft, onOpen)
            val next = pages.next
            if (next != null) {
                CenteredNote(model.unit.label(next.label, next.chapter) + if (next.downloaded == false) " · not downloaded yet" else "", colors.secondary)
            } else {
                CenteredNote("You're all caught up.", colors.secondary)
                CheckForChaptersControl(model.novelId, compact = true, tint = colors.secondary, unit = model.unit)
            }
        }
    }
}
