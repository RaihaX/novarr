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
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Slider
import androidx.compose.material3.SliderDefaults
import androidx.compose.material3.Surface
import androidx.compose.material3.Switch
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.AbsoluteAlignment
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.setProgress
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.semantics.toggleableState
import androidx.compose.ui.semantics.traversalIndex
import androidx.compose.ui.state.ToggleableState
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.LayoutDirection
import au.com.atomicinsights.novarr.domain.ComicSpreads
import au.com.atomicinsights.novarr.domain.PageSlider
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
import androidx.compose.foundation.pager.PagerState
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.foundation.systemGestureExclusion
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
import java.io.IOException
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ChapterRef
import au.com.atomicinsights.novarr.api.MangaPage
import au.com.atomicinsights.novarr.api.MangaPages
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.ReadingMode
import au.com.atomicinsights.novarr.domain.SavedCopy
import au.com.atomicinsights.novarr.domain.SavedCopyGrace
import au.com.atomicinsights.novarr.domain.ShownPage
import au.com.atomicinsights.novarr.store.ReaderTheme
import au.com.atomicinsights.novarr.ui.ReaderRoute
import au.com.atomicinsights.novarr.ui.components.CenteredNote
import au.com.atomicinsights.novarr.ui.components.CheckForChaptersControl
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.ui.input.nestedscroll.nestedScroll
import au.com.atomicinsights.novarr.domain.FoldPosture
import au.com.atomicinsights.novarr.ui.components.LocalFold

class MangaReaderViewModel(app: AppModel, route: ReaderRoute, saved: SavedStateHandle) :
    BaseReaderViewModel(app, route.novelId, route.chapterId, route.offerLatest, saved) {
    var pages by mutableStateOf<MangaPages?>(null)
        private set

    /** Downloaded page images for the open chapter, by page number. */
    var localFiles by mutableStateOf<Map<Int, File>>(emptyMap())
        private set

    /** The page shown (the later one of two side by side), for the "3 / 12" indicator and the slider. */
    var currentPage by mutableStateOf(0)
        private set

    /** The page a change of layout goes back to (ComicSpreads.place): [currentPage], or the page before it on the same screen. */
    private var place = 0

    /** The pages on screen together. */
    private var shown = ComicSpreads.Spread(0, 0)

    /** The page last counted as the position; still on screen, the reader hasn't moved. */
    private var counted = 0

    /** This device's "Two pages side by side in landscape". */
    var twoPages by mutableStateOf(true)
        private set

    /** Pages that turned out wide when their image loaded, where the server gave no size. */
    private val foundWide = mutableSetOf<Int>()

    /** Width over height of the page images seen in this chapter, where the server gave no size. */
    private val seenRatios = mutableMapOf<Int, Float>()

    /** The vertical layout's top page and how far into it (ShownPage.share), kept through a change of layout. */
    private var strip: Pair<Int, Float>? = null

    /** The chapter whose layout has been created before in this reader. */
    private var laidOutChapter: Int? = null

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
        viewModelScope.launch { app.prefs.comicSpreads.collect { twoPages = it } }
    }

    /** Remembers [value] for this series on this device and re-lays the chapter out at the same page. */
    fun chooseMode(value: MangaModeOverride) {
        if (value == override) return
        val before = mode
        override = value
        if (mode != before && pages != null) {
            // Positions are ignored until the new layout has settled on the page.
            tracking = false
            scrollRequest = ScrollRequest(place)
        }
        val server = server ?: return
        app.scope.launch { app.prefs.setMangaMode(server, novelId, value) }
    }

    /** The menu's switch; the layout follows at the same page. */
    fun chooseTwoPages(on: Boolean) {
        twoPages = on
        app.scope.launch { app.prefs.setComicSpreads(on) }
    }

    /** The slider was let go at [page]. */
    fun jumpTo(page: Int) {
        movedByHand()
        currentPage = page
        scrollRequest = ScrollRequest(page)
    }

    /** The slider was stepped to [page] without a finger on it (TalkBack): to the pages before or after those on screen. */
    fun stepTo(page: Int) = jumpTo(PageSlider.step(page, currentPage, shown, itemCount))

    /** The chapter's pages as they are shown: two at a time ([sideBySide]) or one. */
    fun spreads(sideBySide: Boolean): ComicSpreads {
        val pages = pages?.pages.orEmpty()
        if (!sideBySide) return ComicSpreads.single(pages.size)
        return ComicSpreads.paired(pages.size, foundWide + pages.indices.filter { ComicSpreads.isWide(pages[it].width, pages[it].height) })
    }

    /** The size of page [index]'s image, now that it has loaded; true when it is news that the page is wide. */
    fun imageLoaded(index: Int, width: Int, height: Int): Boolean =
        pages?.pages?.getOrNull(index)?.aspect == null && ComicSpreads.isWide(width, height) && foundWide.add(index)

    fun sizeSeen(index: Int, width: Int, height: Int) {
        if (width > 0 && height > 0) seenRatios[index] = width.toFloat() / height
    }

    /** Page [index]'s width over its height; null while nobody knows it. */
    fun widthToHeight(index: Int): Float? = pages?.pages?.getOrNull(index)?.aspect?.let { 1f / it } ?: seenRatios[index]

    override suspend fun loadChapter(id: Int) {
        pages = null
        seenRatios.clear()
        currentPage = 0
        place = 0
        strip = null
        laidOutChapter = null
        foundWide.clear()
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
                    SavedCopyRetry.noteAnswer()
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
        retry.ended(failure)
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
        twoPages = app.prefs.comicSpreads.first()
        pages = chapter
        sawNeighbours(chapter.prev != null, chapter.next != null)
        val progress = forced ?: chapter.chapter.progress
        val restore = if (progress != null && (forced != null || progress < 100)) LatestPosition.itemIndex(progress, chapter.pages.size) else null
        currentPage = restore ?: 0
        place = currentPage
        shown = ComicSpreads.Spread(currentPage, currentPage)
        counted = currentPage
        loaded(chapter.chapter.read, chapter.chapter.progress, restore)
    }

    override fun onMarkedRead() {
        pages = pages?.let { it.copy(chapter = it.chapter.copy(read = true, progress = 100)) }
    }

    /** The image to load: the downloaded copy, else the pre-signed URL exactly as the API gave it. */
    fun model(page: MangaPage): Any = localFiles[page.page] ?: page.url

    /** The page a layout being created starts on: the one asked for, or, on a re-created screen, the one it was on. */
    fun startPage(): Int = ShownPage.start(waitingRequest?.index, place, itemCount)

    /** Where the vertical layout being created starts: [startPage], or, on a re-created screen, the same part of the page it was at. */
    fun startStrip(): Pair<Int, Float> = strip?.takeIf { waitingRequest == null && it.first < itemCount } ?: (startPage() to 0f)

    fun stripAt(page: Int, share: Float) {
        if (!keepsPlace) strip = page to share
    }

    /** Whether chapter [id] has been on screen in this reader already (a re-created screen, not a new opening). */
    fun laidOutBefore(id: Int): Boolean = (laidOutChapter == id).also { laidOutChapter = id }

    /** The page asked for and not gone to yet, if any (it counts as gone to from here on). */
    fun takeRequestedPage(): Int? =
        takeScrollRequest()?.let { ShownPage.start(it.index, currentPage, itemCount) }?.also {
            currentPage = it
            place = it
        }

    fun pageShown(index: Int) = pagesShown(ComicSpreads.Spread(index, index))

    /**
     * [shown] is on screen: the later page of two is the position. The last
     * page counts as the end of the chapter (the read mark), not as a position.
     */
    fun pagesShown(shown: ComicSpreads.Spread) {
        val index = shown.last
        currentPage = index
        this.shown = shown
        place = ComicSpreads.place(place, shown)
        if (tracking) {
            // Opened, or rotated, on one of these two pages: not a move by the reader.
            if (!shown.alone && counted in shown) stillAt(index)
            counted = index
        }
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
    var showChapters by rememberSaveable { mutableStateOf(false) }
    val fold = LocalFold.current
    val windowWidth = LocalWindowInfo.current.containerSize.width
    val window = with(LocalDensity.current) { LocalWindowInfo.current.containerSize.let { it.width.toDp() to it.height.toDp() } }
    val sideBySide = ComicSpreads.sideBySide(model.twoPages, window.first.value, window.second.value, FoldPosture.dividesWidth(fold, windowWidth))
    // Where the two pages meet: on the fold, and clear of it where it parts the screen.
    val columns = FoldPosture.columns(fold, windowWidth)
    // Beside the page number where there is room (and little height to spare), else in a row of its own.
    val sliderInBar = window.first >= 600.dp
    // The page under the finger while the slider is dragged; the pages follow when it is let go.
    // Forgotten when the slider goes or moves under the finger.
    var sliding by remember(model.pages?.chapter?.id, chromeHidden, sliderInBar) { mutableStateOf<Int?>(null) }
    // The Chapters button and the tappable title, unless the series has no other chapter to go to.
    val openChapters: (() -> Unit)? = if (model.offersChapterList) ({ showChapters = true }) else null

    ReportWindow(model)
    LifecycleEventEffect(Lifecycle.Event.ON_STOP) { model.stopped() }
    LifecycleEventEffect(Lifecycle.Event.ON_START) { model.started() }
    ReaderNoticeToast(model)
    ReloadWhenServerAnswers(model.retry, showingSaved = false, showingError = model.phase is ReaderPhase.Failed) { model.load() }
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
                    // Laid out anew, at the same page, when the window starts or stops showing two.
                    key(sideBySide) {
                        PagedChapter(pages, model, colors, sideBySide, columns, onTap = { chromeHidden = !chromeHidden }, onOpen = { model.open(it.id) })
                    }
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
                val total = model.pages?.pages?.size ?: 0
                val slider: (@Composable (Modifier) -> Unit)? = if (PageSlider.offered(total)) {
                    { modifier ->
                        ChapterPageSlider(
                            sliding ?: model.currentPage, total, model.mode.rightToLeft, colors, modifier,
                            onSlide = { sliding = it },
                            onLetGo = {
                                sliding?.let(model::jumpTo)
                                sliding = null
                            },
                            onStep = model::stepTo,
                        )
                    }
                } else null
                Column(horizontalAlignment = Alignment.CenterHorizontally) {
                    sliding?.let { SlidingLabel(PageSlider.label(it, total), colors) }
                    if (slider != null && !sliderInBar) {
                        Surface(color = colors.background, modifier = Modifier.fillMaxWidth()) {
                            Column {
                                if (colors.eink) HorizontalDivider(thickness = 1.dp, color = colors.text)
                                // At the first and last page the handle stands where Android's Back swipe starts:
                                // dragging it must not leave the reader.
                                slider(Modifier.systemGestureExclusion().fillMaxWidth().padding(horizontal = 20.dp))
                            }
                        }
                    }
                    ReaderBottomBar(
                        colors, model.pages?.prev, model.pages?.next, onOpen = { model.open(it.id) }, onChapters = openChapters,
                        unit = model.unit, rightToLeft = model.mode.rightToLeft,
                    ) {
                        if (total > 0) {
                            Row(
                                // The bar measures this before its right-hand arrow: leave room for that.
                                if (slider != null && sliderInBar) Modifier.leaveRoom(56.dp).padding(horizontal = 12.dp) else Modifier,
                                verticalAlignment = Alignment.CenterVertically,
                                horizontalArrangement = Arrangement.spacedBy(16.dp),
                            ) {
                                if (slider != null && sliderInBar) slider(Modifier.weight(1f))
                                Text(
                                    "${model.currentPage + 1} / $total",
                                    color = colors.text,
                                    style = MaterialTheme.typography.labelLarge.copy(fontFamily = BrandFonts.GeistMono),
                                    modifier = Modifier.semantics { contentDescription = PageSlider.label(model.currentPage, total) },
                                )
                            }
                        }
                    }
                }
            }
        }
    }

    if (showChapters) {
        ChapterListSheet(model, model.seriesName) { showChapters = false }
    }
}

/** The row's width: all there is, less [end]. */
private fun Modifier.leaveRoom(end: Dp): Modifier = layout { measurable, constraints ->
    val width = (constraints.maxWidth - end.roundToPx()).coerceAtLeast(0)
    val placeable = measurable.measure(constraints.copy(minWidth = width, maxWidth = width))
    layout(placeable.width, placeable.height) { placeable.place(0, 0) }
}

/**
 * The slider through the chapter's pages, running the way they are read.
 * [onSlide] while it is dragged; [onLetGo] when it is let go; [onStep] for
 * TalkBack, whose volume keys ask for the page before or after [page].
 */
@Composable
private fun ChapterPageSlider(page: Int, count: Int, rightToLeft: Boolean, colors: ReaderColors, modifier: Modifier, onSlide: (Int) -> Unit, onLetGo: () -> Unit, onStep: (Int) -> Unit) {
    val rest = if (colors.eink) Color(0xFFBBBBBB) else colors.text.copy(alpha = 0.3f)
    CompositionLocalProvider(LocalLayoutDirection provides if (rightToLeft) LayoutDirection.Rtl else LayoutDirection.Ltr) {
        Slider(
            value = page.toFloat(),
            onValueChange = { onSlide(PageSlider.page(it, count)) },
            onValueChangeFinished = onLetGo,
            valueRange = 0f..(count - 1).toFloat(),
            steps = (count - 2).coerceAtLeast(0),
            // One stop per page, without a dot for each: hundreds of them would be a smear.
            colors = SliderDefaults.colors(
                thumbColor = colors.text,
                activeTrackColor = colors.text,
                inactiveTrackColor = rest,
                activeTickColor = Color.Transparent,
                inactiveTickColor = Color.Transparent,
            ),
            modifier = modifier.semantics {
                contentDescription = "Page"
                stateDescription = PageSlider.label(page, count)
                // In place of the slider's own, which can't leave two pages shown together by one page back.
                setProgress { value ->
                    val target = PageSlider.page(value, count)
                    if (target != page) onStep(target)
                    target != page
                }
            },
        )
    }
}

/** The page the slider would land on, above the bar so the finger doesn't cover it. */
@Composable
private fun SlidingLabel(text: String, colors: ReaderColors) {
    Surface(
        color = colors.background,
        contentColor = colors.text,
        shape = MaterialTheme.shapes.large,
        border = BorderStroke(1.dp, if (colors.eink) colors.text else colors.secondary),
        // TalkBack hears it from the slider.
        modifier = Modifier.padding(bottom = 12.dp).clearAndSetSemantics {},
    ) {
        Text(text, style = MaterialTheme.typography.titleMedium, modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp))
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
                if (model.mode.paged) {
                    HorizontalDivider()
                    DropdownMenuItem(
                        text = { Text("Two pages side by side in landscape") },
                        trailingIcon = { Switch(checked = model.twoPages, onCheckedChange = null) },
                        onClick = { model.chooseTwoPages(!model.twoPages) },
                        modifier = Modifier.heightIn(min = 48.dp).semantics {
                            toggleableState = ToggleableState(model.twoPages)
                            role = Role.Switch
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

/**
 * Paged reading (ltr / rtl): one page per screen, or two ([sideBySide],
 * ComicSpreads), pinch to zoom, and a last page with chapter links. The
 * pager's pages are the spreads, then that last page.
 */
@Composable
private fun PagedChapter(pages: MangaPages, model: MangaReaderViewModel, colors: ReaderColors, sideBySide: Boolean, columns: FoldPosture.Split, onTap: () -> Unit, onOpen: (ChapterRef) -> Unit) {
    val count = pages.pages.size
    var layout by remember(pages.chapter.id) { mutableStateOf(model.spreads(sideBySide)) }
    val start = remember(pages.chapter.id) { layout.indexOf(model.startPage()) }
    // A chapter already being read (a rotated screen) starts where the model has it. The saved pager is
    // only for a reader the system closed: brought back later, it could be from before the last rotation.
    val pager = if (remember(pages.chapter.id) { model.laidOutBefore(pages.chapter.id) }) {
        remember(pages.chapter.id) { PagerState(currentPage = start) { layout.spreads.size + 1 } }
    } else {
        rememberPagerState(initialPage = start) { layout.spreads.size + 1 }
    }
    // The end page counts as the chapter's last page.
    fun shown(): ComicSpreads.Spread = layout.spreads.getOrNull(pager.currentPage) ?: ComicSpreads.Spread(count - 1, count - 1)
    // A page the server gave no size for has loaded, and is wide: the pages still to come are paired anew.
    fun imageLoaded(index: Int, width: Int, height: Int) {
        if (!model.imageLoaded(index, width, height)) return
        val furthest = maxOf(pager.currentPage, pager.layoutInfo.visiblePagesInfo.maxOfOrNull { it.index } ?: 0)
        layout = layout.foundWide(index, shownThrough = layout.spreads.getOrNull(furthest)?.last ?: (count - 1))
    }
    LaunchedEffect(pages.chapter.id, model.scrollRequest) {
        model.takeRequestedPage()?.let {
            pager.scrollToPage(layout.indexOf(it))
            // Also when that page was on screen already, so nothing below notices a change.
            model.pagesShown(shown())
        }
        if (!model.tracking) {
            delay(600)
            model.tracking = true
            model.pagesShown(shown())
        }
    }
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { shown() }.distinctUntilChanged().collect { model.pagesShown(it) }
    }
    val scope = rememberCoroutineScope()
    val rightToLeft = model.mode.rightToLeft
    val eink = LocalEink.current
    val density = LocalDensity.current
    fun turn(forward: Boolean) {
        model.movedByHand()
        val target = pager.currentPage + if (forward) 1 else -1
        when {
            // E-ink: straight to the page, no slide.
            target in 0..layout.spreads.size -> scope.launch { if (eink) pager.scrollToPage(target) else pager.animateScrollToPage(target) }
            // Past the end page: the next chapter, as its button would.
            forward -> pages.next?.let(onOpen)
        }
    }
    // Forward is always the next page, whichever way the series reads.
    RegisterPageKeys(novelPaged = false) { forward -> turn(forward) }
    // A swipe that stays on the same pages, the last ones on screen only since the layout changed: they count now.
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { pager.isScrollInProgress }.distinctUntilChanged().collect { scrolling -> if (!scrolling && model.tracking) model.pagesShown(shown()) }
    }
    val byHand = rememberByHand(model)
    val swipeThreshold = with(LocalDensity.current) { 48.dp.toPx() }
    HorizontalPager(
        state = pager,
        reverseLayout = rightToLeft,
        beyondViewportPageCount = 1,
        // E-ink: the page doesn't follow the finger; a swipe turns it in one go (as the novel Pages mode does).
        userScrollEnabled = !eink,
        modifier = Modifier
            .fillMaxSize()
            .nestedScroll(byHand)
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
        key = { layout.spreads.getOrNull(it)?.first ?: count },
    ) { index ->
        val spread = layout.spreads.getOrNull(index)
        if (spread == null) {
            EndOfChapter(pages, model, colors, onOpen)
        } else {
            val zoom = remember(spread) { ZoomState() }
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
                if (spread.alone) {
                    val page = spread.first
                    PageImage(model.model(pages.pages[page]), page, count, ContentScale.Fit, Modifier.fillMaxSize(), colors, onLoaded = { w, h -> imageLoaded(page, w, h) })
                } else {
                    // Half the window each from the start, whatever has loaded, and meeting in the middle (on a foldable, at the fold).
                    // Absolute: the series decides the order, not the device's language.
                    Row(Modifier.fillMaxSize().semantics { isTraversalGroup = true }, horizontalArrangement = Arrangement.Absolute.SpaceBetween) {
                        spread.leftToRight(rightToLeft).forEachIndexed { side, page ->
                            key(page) {
                                PageImage(
                                    model.model(pages.pages[page]), page, count, ContentScale.Fit,
                                    // TalkBack reads the pages in reading order.
                                    Modifier.width(with(density) { (if (side == 0) columns.before else columns.after).toDp() }).fillMaxHeight().semantics {
                                        isTraversalGroup = true
                                        traversalIndex = (page - spread.first).toFloat()
                                    },
                                    colors,
                                    alignment = if (side == 0) AbsoluteAlignment.CenterRight else AbsoluteAlignment.CenterLeft,
                                    onLoaded = { w, h -> imageLoaded(page, w, h) },
                                )
                            }
                        }
                    }
                }
            }
        }
    }
}

/** Vertical (webtoon) reading: pages stacked full width; pinch zooms the strip. */
@OptIn(androidx.compose.foundation.layout.ExperimentalLayoutApi::class)
@Composable
private fun VerticalChapter(pages: MangaPages, model: MangaReaderViewModel, colors: ReaderColors, onTap: () -> Unit, onOpen: (ChapterRef) -> Unit) {
    val count = pages.pages.size
    val startStrip = remember(pages.chapter.id) { model.startStrip() }
    // Already being read: where the model has it. The saved scroll is in pixels, which mean another place at another width.
    val list = if (remember(pages.chapter.id) { model.laidOutBefore(pages.chapter.id) }) {
        remember(pages.chapter.id) { LazyListState(startStrip.first) }
    } else {
        rememberLazyListState(initialFirstVisibleItemIndex = startStrip.first)
    }
    val zoom = remember(pages.chapter.id) { ZoomState(maxScale = 3f) }
    val eink = LocalEink.current
    // Page keys: a screen at a time, less a strip so the reader keeps their place; past the end, the next chapter.
    val keyScope = rememberCoroutineScope()
    val overlapPx = with(LocalDensity.current) { 48.dp.toPx() }.toInt()
    RegisterPageKeys(novelPaged = false) { forward ->
        model.movedByHand()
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
    var placed by remember(pages.chapter.id) { mutableStateOf(startStrip.second == 0f) }
    LaunchedEffect(pages.chapter.id, model.scrollRequest) {
        if (!placed) {
            // The same part of the page as before, now that its height is known.
            val size = snapshotFlow { list.layoutInfo.visibleItemsInfo.firstOrNull { it.index == startStrip.first }?.size }.filterNotNull().first()
            list.scrollToItem(startStrip.first, ShownPage.offset(startStrip.second, size))
            placed = true
        }
        model.takeRequestedPage()?.let {
            list.scrollToItem(it)
            // Also when the list was there already, so nothing below notices a change.
            shownPage()?.let(model::pageShown)
        }
        if (!model.tracking) {
            delay(600)
            model.tracking = true
            // Reported again, now that it counts: an end already on screen would otherwise never mark the chapter read.
            shownPage()?.let(model::pageShown)
        }
    }
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { if (placed) shownPage() else null }.filterNotNull().distinctUntilChanged().collect { model.pageShown(it) }
    }
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow {
            if (!placed) return@snapshotFlow null
            val first = list.layoutInfo.visibleItemsInfo.firstOrNull { it.index == list.firstVisibleItemIndex } ?: return@snapshotFlow null
            first.index to ShownPage.share(list.firstVisibleItemScrollOffset, first.size)
        }.filterNotNull().distinctUntilChanged().collect { (page, share) -> model.stripAt(page, share) }
    }
    // The end on screen only since the layout changed counts once the reader's own scroll settles there.
    LaunchedEffect(pages.chapter.id) {
        snapshotFlow { list.isScrollInProgress }.distinctUntilChanged().collect { scrolling -> if (!scrolling && placed && model.tracking) shownPage()?.let(model::pageShown) }
    }
    val byHand = rememberByHand(model)
    LazyColumn(
        state = list,
        modifier = Modifier.fillMaxSize().nestedScroll(byHand).zoomable(zoom, panY = false, doubleTap = !eink, onTap = { _, _ -> onTap() }),
        horizontalAlignment = Alignment.CenterHorizontally,
        // Page 1 starts below the reader's top bar; stable while system bars hide and show.
        contentPadding = WindowInsets.systemBarsIgnoringVisibility.asPaddingValues().let {
            PaddingValues(top = it.calculateTopPadding() + 64.dp, bottom = it.calculateBottomPadding() + 72.dp)
        },
    ) {
        itemsIndexed(pages.pages, key = { _, page -> page.page }) { index, page ->
            // Its height is known before its image is there: from the server, or from the image when it was here before
            // (else a screen laid out anew would keep its place against pages of another height).
            val ratio = model.widthToHeight(index)
            PageImage(
                model.model(page), index, count, ContentScale.FillWidth,
                Modifier.widthIn(max = 900.dp).fillMaxWidth().then(if (ratio != null) Modifier.aspectRatio(ratio) else Modifier.heightIn(min = 300.dp)),
                colors,
                onLoaded = { width, height -> model.sizeSeen(index, width, height) },
            )
        }
        item(key = "end") { EndOfChapter(pages, model, colors, onOpen) }
    }
}

@Composable
private fun PageImage(
    data: Any,
    index: Int,
    count: Int,
    scale: ContentScale,
    modifier: Modifier,
    colors: ReaderColors,
    alignment: Alignment = Alignment.Center,
    /** The image's width and height (as decoded: only their proportion is the page's). */
    onLoaded: (width: Int, height: Int) -> Unit = { _, _ -> },
) {
    // "Try again" on a page that didn't load: a new request for this page only.
    var attempt by remember(data) { mutableIntStateOf(0) }
    val app = LocalApp.current
    key(attempt) {
        val seen = remember(data) { app.serverAnswered.value }
        SubcomposeAsyncImage(
            model = data,
            contentDescription = "Page ${index + 1} of $count",
            contentScale = scale,
            alignment = alignment,
            modifier = modifier,
            onSuccess = { onLoaded(it.result.image.width, it.result.image.height) },
            loading = { Box(Modifier.fillMaxWidth().heightIn(min = 300.dp), contentAlignment = Alignment.Center) { LoadingIndicator(color = if (colors.eink) colors.secondary else Color.Unspecified) } },
            error = { failed ->
                // An answer (gone, not allowed) is an HttpException; anything else from the network got none.
                val unreachable = data is String && failed.result.throwable is IOException
                val answered by app.serverAnswered.collectAsStateWithLifecycle()
                // Asked once per page: the answer to it is worth one more try, and no further question.
                LaunchedEffect(Unit) { if (unreachable && attempt == 0) app.imageUnreachable() }
                LaunchedEffect(answered) {
                    if (SavedCopy.reloadsError(showingError = true, unreachable, loading = false, answers = answered, answersSeen = seen)) attempt++
                }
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
