package au.com.atomicinsights.novarr.ui.reader

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import java.util.UUID
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withTimeoutOrNull
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.PositionEnvelope
import au.com.atomicinsights.novarr.api.ReadingPosition
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.ChapterList
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.ProgressTracker
import au.com.atomicinsights.novarr.domain.ReadMark
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.WriteKind

/** The prompt to jump to where another device read more recently. */
data class LatestOffer(val position: ReadingPosition, val message: String)

/** A short message for the reader to show once (a Toast). The token makes repeats distinct. */
data class ReaderNotice(val text: String, val token: String = UUID.randomUUID().toString())

/**
 * Asks the screen to scroll to an item (paragraph or page). The token makes repeats distinct.
 * [toEnd]: show the end of the chapter (going back a page from the next chapter's start).
 */
data class ScrollRequest(
    val index: Int,
    val toEnd: Boolean = false,
    /** A character offset in the chapter to land on, when finer than the item (a highlight's passage). */
    val offset: Int? = null,
    val token: String = UUID.randomUUID().toString(),
)

sealed interface ReaderPhase {
    data object Loading : ReaderPhase
    data object Loaded : ReaderPhase
    data class Failed(val message: String) : ReaderPhase
}

/**
 * What the text and manga readers share (the iOS ReaderModel's rules):
 * position tracking with throttled, queued progress writes; the read mark on
 * reaching the end; and the latest-position prompt (on open, and again on
 * returning from the background after a while).
 *
 * The hold: from the moment a latest-position check starts until it is
 * resolved, and then while its prompt is unanswered, scroll positions are
 * tracked but not sent ([ProgressTracker.hold]), so a stale position here
 * can't replace the newer one from another device before the user chose.
 * Every way out of a check goes through [finishCheck] (or [abandonCheck]),
 * and every answer to the prompt through [releaseHoldIfIdle]. Reading on
 * behind the prompt is real reading and is never thrown away: moving
 * [LatestPosition.MINIMUM_PROGRESS_GAP] points from where the prompt found
 * the reader answers it as "Stay here" (without remembering a decline), and
 * leaving with the prompt still up sends the held position if it moved at
 * all ([LatestPosition.readOnPastOffer], [LatestPosition.sendHeldOnLeave]).
 *
 * "Jump to latest" ([jumpToLatest]) is the same check asked for by hand:
 * the same hold, with its own rule ([LatestPosition.manualDecision]) and a
 * message instead of the prompt.
 *
 * A server that sends `furthest` (the furthest place another device has
 * reached, compared with where this device said it was) gets the
 * furthest-place rules instead, for the prompt and the button alike: both
 * go to that place, never backwards, whoever wrote last
 * ([LatestPosition.shouldOfferFurthest], [LatestPosition.manualFurthestDecision]).
 * Older servers keep the latest-position rules above.
 *
 * A look-up ([lookup]: opened at a highlight) is not reading there: the
 * chapter it opened on uses the same hold for as long as it is shown, so no
 * position is sent for it (and no latest-position check runs). Its end being
 * on screen marks nothing until the reader has scrolled or turned a page
 * themselves ([movedByHand], [ProgressTracker.endWaitsForMove]); from then
 * on reaching the end marks it read, flagged `lookup` so the server leaves
 * the series' latest position alone (as the website does). Moving to another
 * chapter ends the look-up, and from there the reader tracks as usual.
 *
 * The chapter being read is kept in [saved] (the navigation entry's saved
 * state), so after the system kills the app in the background the reader
 * reopens the chapter it was on, not the one it was opened with; the route
 * itself is untouched, so going back still returns to where it came from.
 */
abstract class BaseReaderViewModel(
    protected val app: AppModel,
    val novelId: Int,
    startChapterId: Int,
    private val offersLatest: Boolean,
    private val saved: SavedStateHandle,
    lookup: Boolean = false,
) : ViewModel() {
    var chapterId by mutableIntStateOf(saved.get<Int>(KEY_CHAPTER) ?: startChapterId)
        private set

    /** Still on the chapter a look-up opened (see the class comment). */
    protected var lookingUp = lookup && saved.get<Boolean>(KEY_LOOKUP_ENDED) != true && chapterId == startChapterId
        private set
    var phase by mutableStateOf<ReaderPhase>(ReaderPhase.Loading)
        protected set
    var showingCache by mutableStateOf(false)
        protected set
    var latestOffer by mutableStateOf<LatestOffer?>(null)
        private set

    /** A message to show once ("Jump to latest"'s answer); the screen calls [noticeShown]. */
    var notice by mutableStateOf<ReaderNotice?>(null)
        private set

    fun noticeShown(shown: ReaderNotice) {
        if (notice?.token == shown.token) notice = null
    }

    /** Where to put the reader once content is laid out (restore, or "Go to latest" in this chapter). */
    var scrollRequest by mutableStateOf<ScrollRequest?>(null)
        protected set

    /** The token of the last [scrollRequest] the screen acted on, so a re-created screen doesn't jump again. */
    private var handledRequest: String? = null

    /** The scroll request not yet acted on, if any. */
    protected val waitingRequest: ScrollRequest? get() = scrollRequest?.takeIf { it.token != handledRequest }

    /** [waitingRequest], marked handled. */
    fun takeScrollRequest(): ScrollRequest? = waitingRequest?.also {
        handledRequest = it.token
        tracker.placeCounts()
    }

    /** The window the chapter was last laid out in, in pixels. */
    private var window: Pair<Int, Int>? = null

    /**
     * The window is [width] by [height]; the screen says so before anything
     * in it reports a place. Another size than before (folded, unfolded,
     * turned, split) is the same place in a new layout, whatever that puts
     * on screen: it is no position, and it doesn't finish the chapter.
     */
    fun windowIs(width: Int, height: Int) {
        val before = window
        window = width to height
        if (before == null || before == window || phase != ReaderPhase.Loaded) return
        tracker.laidOutAnew()
        if (lookingUp) saved[KEY_LOOKUP_MOVED] = false
    }

    /** Since the layout changed the reader hasn't moved: the place kept from before stands. */
    val keepsPlace: Boolean get() = tracker.placeWaitsForMove

    /**
     * Position events are ignored until the screen has restored the saved
     * position, so the initial jump never reports a bogus value.
     */
    var tracking = false

    protected val tracker = ProgressTracker(now = System::currentTimeMillis)
    private var sendJob: Job? = null

    /**
     * The series is a book (per the saved library listing): complete on
     * arrival, so its last chapter offers no "check for new chapters".
     */
    var isBook by mutableStateOf(false)
        private set

    /** The series' name per the saved library listing (the page reader's chapters carry none); empty when unknown. */
    var seriesName by mutableStateOf("")
        private set

    /** What the series' parts are called (a comic's issues), per the saved library listing; chapters when unknown. */
    var unit by mutableStateOf(au.com.atomicinsights.novarr.domain.MediumUnit.CHAPTER)
        private set

    init {
        // A look-up holds positions from the start; only [endLookup] lets go.
        if (lookingUp) {
            tracker.hold()
            if (saved.get<Boolean>(KEY_LOOKUP_MOVED) != true) tracker.waitForMove()
        }
        viewModelScope.launch {
            val summary = app.cached(OfflineStore.Key.novels)?.firstOrNull { it.id == novelId }
            isBook = summary?.isBook == true
            seriesName = summary?.name.orEmpty()
            unit = au.com.atomicinsights.novarr.domain.MediumUnit.of(summary?.medium)
        }
    }

    // Latest-position check: once on open (if [offersLatest]), and again on
    // returning from the background, for the chapter shown at the time.
    private var positionChecked = false

    /** The chapter the running check was started for; null when none is running. */
    private var checkChapterId: Int? = null

    /** The server's answer (position, other, furthest), waiting for the chapter to be on screen (evaluated once). */
    private var fetchedAnswer: PositionEnvelope? = null
    private var checkJob: Job? = null

    /** Bumped whenever a check ends, so a late answer from an older one is ignored. */
    private var checkGeneration = 0

    /** When the screen went to the background (ON_STOP); null while in the foreground. */
    private var stoppedAt: Long? = null

    /** "Go to latest" into another chapter: restore there, ignoring local progress. */
    protected var forcedProgress: Pair<Int, Int>? = null

    /** Paragraphs or pages in the open chapter. */
    protected abstract val itemCount: Int

    /** The chapter currently shown (null while loading). */
    protected abstract val shownChapterId: Int?

    /** Whether the open chapter has readable content (not "not downloaded yet"). */
    protected abstract val hasContent: Boolean

    /** The open chapter's next chapter, if it has one (moving on to it finishes this one). */
    protected abstract val nextChapterId: Int?

    /** Loads [chapterId]; implementations call [loaded] when it is on screen. */
    protected abstract suspend fun loadChapter(id: Int)

    /** Lets the screen's content reflect a read mark made here. */
    protected open fun onMarkedRead() {}

    /** Opens the chapter again when the server answers after it couldn't be reached. */
    val retry = SavedCopyRetry(app.serverAnswered)

    fun load() = retry.launch(viewModelScope) {
        phase = ReaderPhase.Loading
        tracking = false
        atEnd = false
        scrollRequest = null
        loadChapter(chapterId)
    }

    /**
     * Implementations call this once content is in place, with what the
     * server (or cache) knows. [restoreOffset]: a character offset to land
     * on within [restoreIndex] (text chapters).
     */
    protected suspend fun loaded(read: Boolean, progress: Int?, restoreIndex: Int?, toEnd: Boolean = false, restoreOffset: Int? = null) {
        tracker.reset(read, progress)
        // Where the restore puts the reader, as the position its first report will give
        // (a restored page is reported once tracking starts): not a move.
        shownProgress = ProgressTracker.progressFor(restoreIndex ?: 0, itemCount)
        scrollRequest = restoreIndex?.let { ScrollRequest(it, toEnd, restoreOffset) }
        phase = ReaderPhase.Loaded
        // Once per opening, and not for a look-up (it isn't reading there).
        if (!coverHandedOver && !lookingUp) {
            coverHandedOver = true
            app.bookOpened(novelId)
        }
        evaluateLatestOffer()
    }

    /** The book's cover has been offered as the sleep image for this opening (AppModel.bookOpened). */
    private var coverHandedOver = false

    /** The forced "Go to latest" position for [id], if one is pending (consumed). */
    protected fun takeForcedProgress(id: Int): Int? =
        forcedProgress?.takeIf { it.first == id }?.second.also { forcedProgress = null }

    /**
     * Opens chapter [id]. Moving on to the open chapter's next chapter (Next
     * chapter in the bars or on the end page, a page key or tap past the end)
     * finishes the one being left first: it is marked read (ReadMark), even
     * if its last page or lines never reached the tracker. [finishing] false:
     * a jump that says nothing about this chapter ("Go to latest").
     */
    fun open(id: Int, finishing: Boolean = true) {
        val loaded = phase == ReaderPhase.Loaded && hasContent && shownChapterId == chapterId
        if (finishing && ReadMark.finishesOnOpen(id, nextChapterId, loaded)) markFinished(finished = true)
        // Moving on answers the prompt as far as this reader is concerned
        // ("Stay here", implicitly), and a running check is for a chapter no
        // longer shown: the held position goes out as normal.
        latestOffer = null
        abandonCheck()
        endLookup()
        // A layout that changed under the chapter being left is no matter for the next one.
        tracker.movedByHand()
        leave()
        chapterId = id
        saved[KEY_CHAPTER] = id
        load()
    }

    /** Leaving a look-up's chapter: its unsent position is dropped and tracking returns to normal. */
    private fun endLookup() {
        if (!lookingUp) return
        lookingUp = false
        saved[KEY_LOOKUP_ENDED] = true
        tracker.movedByHand()
        tracker.discardPending()
        releaseHoldIfIdle()
    }

    // Progress

    /** The app is in the background or the screen is off: nothing is laid out, and nothing on screen reports a place. */
    protected val inBackground: Boolean get() = stoppedAt != null

    /** Read-aloud is at item [index]. It knows its place without the screen, which may not have restored its own (or be off). */
    protected fun spokenTo(index: Int) = whileTracking {
        tracker.placeCounts()
        moved(index)
    }

    /** Read-aloud reached the end of the chapter. */
    protected fun spokenToEnd() = whileTracking { if (hasContent) markFinished(finished = true) }

    private inline fun whileTracking(report: () -> Unit) {
        val before = tracking
        tracking = true
        report()
        tracking = before
    }

    /**
     * Whether the end of the chapter is on screen. While it is, positions are
     * not reported: a fling past the end keeps moving the top line, and those
     * moves must not follow the read mark with a lower percentage.
     */
    private var atEnd = false

    /** The top visible item changed (paragraph or page index). */
    fun moved(index: Int) {
        if (!tracking || itemCount == 0 || !hasContent || atEnd || keepsPlace) return
        val progress = ProgressTracker.progressFor(index, itemCount)
        shownProgress = progress
        when (val decision = tracker.moved(progress)) {
            ProgressTracker.Decision.SendNow -> {
                sendJob?.cancel()
                sendPending()
            }
            is ProgressTracker.Decision.SendAfter -> {
                sendJob?.cancel()
                sendJob = viewModelScope.launch {
                    delay(decision.delayMs)
                    sendPending()
                }
            }
            ProgressTracker.Decision.AlreadyScheduled, ProgressTracker.Decision.Held -> Unit
        }
        // Reading on past the prompt answers it: "Stay here", without remembering a decline.
        if (latestOffer != null && LatestPosition.readOnPastOffer(offerShownAt, progress)) {
            latestOffer = null
            releaseHoldIfIdle()
        }
    }

    /**
     * The position on screen as last reported (0–99), or where the restore
     * puts a freshly loaded chapter; null before the first chapter loads.
     */
    private var shownProgress: Int? = null

    /** [shownProgress] when the prompt appeared: how far the reader has read on behind it. */
    private var offerShownAt: Int? = null

    /**
     * The same place is now counted as [index], without the reader having
     * moved (two comic pages side by side count as the second one). Called
     * before [moved], so an open prompt doesn't take it for reading on.
     */
    protected fun stillAt(index: Int) {
        val progress = ProgressTracker.progressFor(index, itemCount)
        if (offerShownAt == shownProgress) offerShownAt = progress
        shownProgress = progress
    }

    /** The end of the chapter came into view or left it. */
    fun endVisible(visible: Boolean) {
        atEnd = visible && tracking && hasContent
        if (visible) reachedEnd()
    }

    /**
     * The reader scrolled or turned a page themselves: from here on the end
     * of a look-up's chapter counts (see the class comment), and what is on
     * screen after a new layout ([windowIs]). The screens call
     * this for gestures, taps and keys only, never for a scroll of the app's own.
     */
    fun movedByHand() {
        if (tracker.movedByHand() && lookingUp) saved[KEY_LOOKUP_MOVED] = true
    }

    /**
     * The end of the chapter is on screen: mark it read, once (in a look-up,
     * only after [movedByHand]). The read mark is written even while writes
     * are held, and finishing the chapter answers an open prompt (it is
     * dismissed, not declined).
     */
    fun reachedEnd() {
        if (!tracking || !hasContent) return
        markFinished()
    }

    /**
     * Marks the open chapter read (once): position 100 with the read flag,
     * queued like any write. [finished]: as [ProgressTracker.reachedEnd].
     */
    private fun markFinished(finished: Boolean = false) {
        sendJob?.cancel()
        if (!tracker.reachedEnd(finished)) return
        onMarkedRead()
        readHere += chapterId
        chapterList = chapterList?.let { ChapterList.withReadHere(it, setOf(chapterId)) }
        write(WriteKind.Progress(chapterId, 100, true, lookup = lookingUp))
        if (latestOffer != null) {
            latestOffer = null
            releaseHoldIfIdle()
        }
    }

    /**
     * Sends any unsent position; call when leaving the chapter or the app.
     * A check still running ends here (no prompt came of it), so the held
     * position goes out as normal. With a prompt still unanswered, the held
     * position is sent only if the reader moved since the prompt appeared
     * (reading done here); an untouched prompt must not overwrite the other
     * device, so then it is dropped. The prompt and its hold stay for when
     * the reader comes back to the app.
     */
    fun leave() {
        sendJob?.cancel()
        abandonCheck()
        when {
            latestOffer == null -> sendPending()
            LatestPosition.sendHeldOnLeave(offerShownAt, tracker.pending) ->
                tracker.takeHeld()?.let { write(WriteKind.Progress(chapterId, it, false)) }
            else -> tracker.discardPending()
        }
    }

    /** A check was ended by the app going to the background: it runs again on the return. */
    private var checkCutShort = false

    /** The screen went to the background (ON_STOP). */
    fun stopped() {
        stoppedAt = System.currentTimeMillis()
        if (checkChapterId != null && !checkManual) checkCutShort = true
        leave()
    }

    /** The screen is back in the foreground (ON_START): after a while away (or a check cut short), ask again. */
    fun started() {
        val since = stoppedAt
        stoppedAt = null
        val cutShort = checkCutShort
        checkCutShort = false
        // A look-up asks for no position (it isn't reading there).
        if (lookingUp) return
        if (cutShort || LatestPosition.recheckOnReturn(since, System.currentTimeMillis())) startCheck()
    }

    private fun sendPending() {
        val progress = tracker.takePending() ?: return
        write(WriteKind.Progress(chapterId, progress, false))
    }

    /**
     * Updates the offline copy and queues the write, in the order the reader
     * produced them (a position followed by the read mark must reach the
     * queue in that order). The app's scope: a write must survive the reader closing.
     */
    private fun write(kind: WriteKind.Progress) {
        app.scope.launch {
            WRITES.withLock {
                app.active?.store?.updateChapterState(kind.chapterId, novelId, kind.progress, if (kind.read) true else null)
                app.record(kind, novelId)
            }
        }
    }

    // Chapter list (the Chapters sheet)

    /**
     * The series' chapters in reading order, for the Chapters sheet and the
     * text reader's whole-book percentage: null until the sheet is first
     * opened or [primeChapterList] finds it. The same list and offline copy as the
     * book page (OfflineStore.Key.chapters, ApiClient.chapters), so either
     * screen refreshes it for the other.
     */
    var chapterList by mutableStateOf<List<ChapterListItem>?>(null)
        private set

    /** Why the list couldn't be loaded, shown only while there is no list at all. */
    var chapterListError by mutableStateOf<String?>(null)
        private set

    /** Chapters with an offline copy on this device (the book page's "Available offline"). */
    var offlineChapterIds by mutableStateOf<Set<Int>>(emptySet())
        private set

    /** Chapters finished in this reader: shown read even if the server's list is older than the queued mark. */
    private val readHere = mutableSetOf<Int>()

    /** The same for the Chapters sheet's list. */
    val chapterListRetry = SavedCopyRetry(app.serverAnswered)

    /** The server's list has been fetched in this reader (a failed fetch is tried again on the next opening). */
    private var chapterListFetched = false
    private var chapterListJob: Job? = null

    /**
     * The sheet was opened (or Retry pressed): the offline copy at once, then
     * the server's list quietly in its place, once per reader. Each opening
     * re-reads which chapters are offline (a cheap directory listing, off the
     * main thread), since the reader may have saved some meanwhile.
     */
    fun loadChapterList() {
        if (chapterListJob?.isActive == true) return
        chapterListJob = chapterListRetry.launch(viewModelScope) {
            offlineChapterIds = app.active?.store?.cachedChapterIds(novelId).orEmpty()
            if (chapterListFetched) return@launch
            chapterListError = null
            val key = OfflineStore.Key.chapters(novelId)
            if (chapterList == null) app.cached(key)?.let { chapterList = ChapterList.withReadHere(it, readHere) }
            val result = app.load(key) { it.chapters(novelId) }
            result.value?.let { chapterList = ChapterList.withReadHere(it, readHere) }
            chapterListFetched = result.error == null
            chapterListRetry.ended(result.error)
            if (chapterList == null) chapterListError = result.error?.userMessage ?: "Couldn't load the chapters."
        }
    }

    /** The quiet refresh for the whole-book percentage has been tried in this reader (once, success or not). */
    private var chapterListRefreshTried = false
    private var chapterListPrimeJob: Job? = null

    /**
     * A chapter opened: the status line's whole-book percentage needs the
     * chapter list's sizes (domain.BookProgress). The offline copy when no
     * list is in memory yet (read off the main thread, no request), then the
     * server's list quietly, at most once per reader and not if the Chapters
     * sheet has fetched it already. Nothing waits on it: a book never listed
     * on this device gets its percentage a moment later, or, offline, none.
     */
    protected fun primeChapterList() {
        if (chapterListPrimeJob?.isActive == true) return
        chapterListPrimeJob = viewModelScope.launch {
            val key = OfflineStore.Key.chapters(novelId)
            if (chapterList == null) app.cached(key)?.let { chapterList = ChapterList.withReadHere(it, readHere) }
            if (chapterListFetched || chapterListRefreshTried) return@launch
            chapterListRefreshTried = true
            val result = app.load(key) { it.chapters(novelId) }
            if (result.error == null) {
                result.value?.let { chapterList = ChapterList.withReadHere(it, readHere) }
                chapterListFetched = true
            }
        }
    }

    /**
     * A chapter opened here had a previous or a next chapter. Kept once true
     * (a book doesn't lose chapters), so the button stays while the next
     * chapter loads or fails to: the list is how to get away from it.
     */
    private var hasNeighbours by mutableStateOf(false)

    /** Implementations call this with each chapter they show. */
    protected fun sawNeighbours(hasPrevious: Boolean, hasNext: Boolean) {
        if (hasPrevious || hasNext) hasNeighbours = true
    }

    /** Whether the reader offers the Chapters button: there is another chapter to go to (ChapterList.offered). */
    val offersChapterList: Boolean get() = ChapterList.offered(hasNeighbours, chapterList?.size)

    override fun onCleared() {
        // The scope is already cancelled: settle a running check here (no
        // prompt came of it, so the held position is sent as normal).
        abandonCheck()
        leave()
    }

    private companion object {
        /** FIFO across every reader, so writes are queued in the order they were made. */
        val WRITES = Mutex()

        /**
         * Saved-state keys. Not "chapterId": the navigation entry's saved
         * state already holds the route's arguments under their own names.
         */
        const val KEY_CHAPTER = "reader.currentChapterId"
        const val KEY_LOOKUP_ENDED = "reader.lookupEnded"
        const val KEY_LOOKUP_MOVED = "reader.lookupMoved"

        /**
         * How long a check waits for the server. Automatic: short, the reader
         * is open and the prompt only helps if it comes at once. By hand: the
         * reader is waiting for this answer, and Wi-Fi may still be waking.
         */
        const val AUTOMATIC_CHECK_MS = 3_500L
        const val MANUAL_CHECK_MS = 8_000L
    }

    // Latest position

    /**
     * Asks the server where this series was last read, once, for the chapter
     * the reader was opened on. Runs alongside the load.
     */
    fun checkLatestPosition() {
        if (!offersLatest || positionChecked || lookingUp) return
        positionChecked = true
        startCheck()
    }

    /**
     * "Jump to latest" (the top bar's button): asks the server now and goes
     * straight there, or says why not ([LatestPosition.manualDecision]). From
     * any route into the reader, a look-up included. A tap while a check is
     * running is ignored (that check's answer comes soon enough).
     */
    fun jumpToLatest() {
        if (checkChapterId != null) return
        startCheck(manual = true)
    }

    /** The running check was asked for by hand ([jumpToLatest]). */
    private var checkManual = false

    /** An automatic check that failed is waiting for the server to answer again ([retryCheckWhenReachable]). */
    private var checkRetry: Job? = null

    /**
     * Starts a check for the chapter being shown, holding writes until it is
     * resolved. Automatic: any failure or slow answer (3.5 s) means no
     * prompt, and the check is tried once more when the server is next heard
     * from (unless this was that retry). [manual]: a longer wait (8 s), and
     * every outcome ends in a message.
     */
    private fun startCheck(manual: Boolean = false, retry: Boolean = false) {
        if (checkChapterId != null) return // one is already running
        if (lookingUp && !manual) return // a look-up asks for no position by itself
        val client = app.active?.client ?: run {
            if (manual) notify(LatestPosition.ManualJump.UNREACHABLE, null)
            return
        }
        if (!retry) checkRetry?.cancel()
        val generation = ++checkGeneration
        checkChapterId = chapterId
        checkManual = manual
        fetchedAnswer = null
        // Where the reader is now, so the server can say whether the furthest place is ahead of it.
        // Before the chapter is on screen there is no place here yet: the progress is left out.
        val checkedChapter = chapterId
        val here = tracker.current.takeIf { phase == ReaderPhase.Loaded && shownChapterId == checkedChapter }
        tracker.hold()
        checkJob = viewModelScope.launch {
            val answer = withTimeoutOrNull(if (manual) MANUAL_CHECK_MS else AUTOMATIC_CHECK_MS) {
                runCatching {
                    client.latestPositions(
                        novelId,
                        chapterId = checkedChapter,
                        progress = here,
                        timeoutSeconds = if (manual) MANUAL_CHECK_MS / 1000 else 3L,
                    )
                }
            }
            if (generation != checkGeneration) return@launch
            if (answer == null || answer.isFailure) {
                finishCheck()
                if (manual) notify(LatestPosition.ManualJump.UNREACHABLE, null) else if (!retry) retryCheckWhenReachable()
                return@launch
            }
            val envelope = answer.getOrNull()
            if (envelope?.position == null && envelope?.furthest == null) {
                // Nobody has read the series anywhere yet.
                finishCheck()
                if (manual) notify(LatestPosition.ManualJump.NONE, null)
                return@launch
            }
            fetchedAnswer = envelope
            evaluateLatestOffer()
        }
    }

    /**
     * The automatic check failed or timed out (often Wi-Fi still waking):
     * once the server is next heard from, by any request, it runs again,
     * under the same rules as ever. Once per failed check.
     */
    private fun retryCheckWhenReachable() {
        val seen = app.serverAnswered.value
        checkRetry?.cancel()
        checkRetry = viewModelScope.launch {
            app.serverAnswered.first { it != seen }
            startCheck(retry = true)
        }
    }

    private fun notify(outcome: LatestPosition.ManualJump, position: ReadingPosition?) {
        notice = ReaderNotice(LatestPosition.manualMessage(outcome, position, unit))
    }

    /**
     * Decides once both the chapter and the server's answer are in (called
     * by the check and by [loaded]), then ends the check.
     */
    private suspend fun evaluateLatestOffer() {
        val envelope = fetchedAnswer ?: return
        val target = checkChapterId ?: return
        // The user moved to another chapter: no prompt for this one.
        if (chapterId != target) return finishCheck()
        // Not on screen yet: [loaded] calls again.
        if (phase != ReaderPhase.Loaded || shownChapterId != target) return
        fetchedAnswer = null
        if (envelope.hasFurthest) return evaluateFurthest(envelope, target)
        val position = envelope.position ?: return finishCheck()
        // Only the button looks at it; the prompt keeps to the latest position.
        val other = envelope.other
        val generation = checkGeneration

        val localTimes = app.unsentWriteTimes(novelId) + listOfNotNull(tracker.unheldPendingSince)
        val localNewer = LatestPosition.localIsNewer(localTimes, position.ageSeconds, System.currentTimeMillis())
        val canOpen = canOpen(position, target)
        if (checkManual) {
            val otherCanOpen = other != null && canOpen(other, target)
            if (generation != checkGeneration) return
            val answer = LatestPosition.manualDecision(
                position, other, app.device.id, target,
                localProgress = tracker.current,
                localNewer = localNewer,
                canOpen = canOpen,
                otherCanOpen = otherCanOpen,
            )
            return settleManual(answer)
        }
        val declinedAt = app.declinedLatestPosition(novelId)
        // The check was abandoned while we waited (it has been settled already).
        if (generation != checkGeneration) return
        // The user may have turned the page while we waited.
        if (chapterId == target && LatestPosition.shouldOffer(
                position, app.device.id, target,
                localProgress = tracker.current,
                localNewer = localNewer,
                declinedAt = declinedAt,
                canOpen = canOpen,
            )
        ) {
            showOffer(position)
        }
        finishCheck()
    }

    /**
     * [evaluateLatestOffer] on a server that sends `furthest`: the button and
     * the prompt both aim at the furthest place another device has reached,
     * never backwards and whoever wrote last, so no "newer here" check.
     */
    private suspend fun evaluateFurthest(envelope: PositionEnvelope, target: Int) {
        val furthest = envelope.furthest
        val generation = checkGeneration
        val canOpen = furthest != null && canOpen(furthest, target)
        if (checkManual) {
            if (generation != checkGeneration) return
            val answer = LatestPosition.manualFurthestDecision(
                envelope.position, furthest, target,
                localProgress = tracker.current,
                canOpen = canOpen,
            )
            return settleManual(answer)
        }
        val declinedAt = app.declinedLatestPosition(novelId)
        // The check was abandoned while we waited (it has been settled already).
        if (generation != checkGeneration) return
        // The user may have turned the page while we waited.
        if (furthest != null && chapterId == target && LatestPosition.shouldOfferFurthest(
                furthest, app.device.id, target,
                localProgress = tracker.current,
                declinedAt = declinedAt,
                canOpen = canOpen,
            )
        ) {
            showOffer(furthest)
        }
        finishCheck()
    }

    /** The prompt, about [position] ("Go to latest" goes there, "Stay here" declines it). */
    private fun showOffer(position: ReadingPosition) {
        latestOffer = LatestOffer(position, LatestPosition.message(position, unit))
        offerShownAt = shownProgress
    }

    /** Ends a manual check with its [answer]: goes there on GO, and says what happened. */
    private fun settleManual(answer: LatestPosition.ManualAnswer) {
        val goal = answer.target
        if (answer.outcome == LatestPosition.ManualJump.GO && goal != null) {
            // Dropped before the check ends, so ending it doesn't send the place being left.
            tracker.discardPending()
            finishCheck()
            goTo(goal)
            // Answered: the prompt doesn't ask about this position later.
            LatestPosition.parseInstant(goal.at)?.let { at ->
                app.scope.launch { app.declineLatestPosition(at, novelId) }
            }
        } else {
            finishCheck()
        }
        notify(answer.outcome, goal)
    }

    /** Whether [position]'s chapter can be opened: the one on screen, downloaded on the server, or stored here. */
    private suspend fun canOpen(position: ReadingPosition, shown: Int): Boolean =
        position.chapterId == shown || position.downloaded == true ||
            app.active?.store?.hasChapter(position.chapterId, novelId) == true

    /** The running check is resolved: the hold ends unless its prompt is now waiting for an answer. */
    private fun finishCheck() {
        checkGeneration++
        checkChapterId = null
        checkManual = false
        fetchedAnswer = null
        checkJob = null
        releaseHoldIfIdle()
    }

    /** Stops a running check without a prompt (moving to another chapter, the reader going away). */
    private fun abandonCheck() {
        if (checkChapterId == null) return
        checkJob?.cancel()
        finishCheck()
    }

    /** Sends the held position once nothing holds it any more: no check running, no prompt open, no look-up. */
    private fun releaseHoldIfIdle() {
        if (!tracker.holding || checkChapterId != null || latestOffer != null || lookingUp) return
        tracker.release()
        sendJob?.cancel()
        sendPending()
    }

    /** "Go to latest": the other device's chapter at its position; the held position here is dropped. */
    fun acceptLatest() {
        val offer = latestOffer ?: return
        goTo(offer.position)
    }

    /**
     * Moves to [target] (the prompt's "Go to latest", and "Jump to latest"):
     * its chapter at its position, dropping the held position here. Going
     * there is reading there, so a look-up ends.
     */
    private fun goTo(target: ReadingPosition) {
        onGoTo()
        latestOffer = null
        tracker.discardPending()
        endLookup()
        releaseHoldIfIdle()
        if (target.chapterId == chapterId) {
            val progress = target.progress ?: return
            scrollRequest = ScrollRequest(LatestPosition.itemIndex(progress, itemCount) ?: 0)
        } else {
            forcedProgress = target.chapterId to (target.progress ?: 0)
            open(target.chapterId, finishing = false)
        }
    }

    /** The reader is about to be moved to another device's place. */
    protected open fun onGoTo() {}

    /** "Stay here": don't offer this position again; the held position is sent. */
    fun declineLatest() {
        val offer = latestOffer ?: return
        latestOffer = null
        releaseHoldIfIdle()
        LatestPosition.parseInstant(offer.position.at)?.let { at ->
            app.scope.launch { app.declineLatestPosition(at, novelId) }
        }
    }
}
