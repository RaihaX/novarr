package au.com.atomicinsights.novarr.playback

import android.content.ComponentName
import android.content.Context
import android.media.audiofx.LoudnessEnhancer
import android.net.Uri
import android.os.SystemClock
import androidx.core.content.ContextCompat
import androidx.annotation.OptIn
import androidx.media3.common.C
import androidx.media3.common.util.UnstableApi
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.PlaybackException
import androidx.media3.common.Player
import androidx.media3.datasource.HttpDataSource
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.session.MediaController
import androidx.media3.session.MediaSession
import androidx.media3.session.SessionToken
import com.google.common.util.concurrent.ListenableFuture
import java.io.File
import kotlin.coroutines.resume
import kotlin.coroutines.resumeWithException
import kotlin.random.Random
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookBookmark
import au.com.atomicinsights.novarr.api.AudiobookDetail
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.app.Session
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.domain.AudiobookBookmarks
import au.com.atomicinsights.novarr.domain.AudiobookMark
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.AudiobookTimeline
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.PlaceChecks
import au.com.atomicinsights.novarr.domain.PlayMeter
import au.com.atomicinsights.novarr.domain.PreparedItems
import au.com.atomicinsights.novarr.domain.SavedCopyGrace
import au.com.atomicinsights.novarr.domain.SleepTimer
import au.com.atomicinsights.novarr.domain.StalledQueues
import au.com.atomicinsights.novarr.store.ListeningPrefs
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.unsentBookmarks

/** What the player shows: the audiobook loaded (playing or paused) and where it is. */
data class NowPlaying(
    /** The session (server and account) it belongs to: another one never sees it. */
    val sessionId: String,
    val detail: AudiobookDetail,
    val timeline: AudiobookTimeline,
    /** Whole-book position. */
    val positionMs: Long,
    val playing: Boolean = false,
    val buffering: Boolean = false,
    val speed: Float = 1f,
    val sleep: SleepTimer = SleepTimer.Off,
    val bookmarks: List<AudiobookBookmark> = emptyList(),
    /** Playing from this device's download. */
    val local: Boolean = false,
    val error: String? = null,
    /**
     * Finished (it was when loaded, it played to the end, or it was marked
     * finished) and not played since: a save while it stays so (a pause, the
     * app going to the background) keeps it finished. Playing or seeking
     * clears it.
     */
    val finished: Boolean = false,
) {
    val id: Int get() = detail.id
    val chapterIndex: Int get() = timeline.chapterIndexAt(positionMs)
    val chapterTitle: String? get() = timeline.chapters.getOrNull(chapterIndex)?.label
}

/**
 * The audiobook player for the whole process. The ExoPlayer itself belongs to
 * [PlaybackService] (so playback outlives the UI); the service attaches it
 * here, and this drives it in whole-book positions ([AudiobookTimeline]),
 * keeps [nowPlaying] for the UI, runs the sleep timer and saves progress
 * ([ListeningStore]: every 15 s while playing, on pause, stop and when the
 * app goes to the background; queued offline, last write wins), with the
 * real time the audio played ([PlayMeter], sent as played_ms).
 *
 * Everything runs on the main thread (AppModel's scope; ExoPlayer's looper).
 */
@OptIn(UnstableApi::class)
class ListeningModel(private val context: Context, private val app: AppModel) : BookTransport {
    private val scope = app.scope

    private val _nowPlaying = MutableStateFlow<NowPlaying?>(null)
    val nowPlaying: StateFlow<NowPlaying?> = _nowPlaying.asStateFlow()

    /** Bumped when an audiobook download finished or was removed. */
    private val _downloadsRevision = MutableStateFlow(0)
    val downloadsRevision: StateFlow<Int> = _downloadsRevision.asStateFlow()

    private var player: ExoPlayer? = null
    private var controller: ListenableFuture<MediaController>? = null
    private var store: ListeningStore? = null
    private var storeSession: String? = null

    /** [storeSession] once its [store] is open. */
    private val openedSession = MutableStateFlow<String?>(null)

    /**
     * The audiobook whose parts are set on the player (null: nothing, another
     * one, or parts to be replaced at the next play, see [PreparedItems]).
     */
    private var preparedFor: Int? = null

    /** The session whose last audiobook is back on the player, if it had one ([restoreLast]). */
    private val restoredSession = MutableStateFlow<String?>(null)

    /** Bumped whenever a place was recorded on this device (played, sought, marked). */
    private val _placeRevision = MutableStateFlow(0)
    val placeRevision: StateFlow<Int> = _placeRevision.asStateFlow()
    private var prefs = ListeningPrefs()
    private var ticker: Job? = null
    private var lastSyncAt = 0L
    private var lastUrlRefresh = 0L
    private var enhancer: LoudnessEnhancer? = null

    /** Real time played (not position): fed by the ticker and play/pause changes, taken at each record. */
    private val meter = PlayMeter()

    /** Asking the server for a newer place before a book starts to play; holds its positions back meanwhile. */
    private val checks = PlaceChecks<AudiobookDetail>(scope, SystemClock::elapsedRealtime)

    /** The audiobook whose play is waiting for that answer. */
    private var waitingToPlay: Int? = null

    /** The loaded audiobook's place as last recorded or taken over: only another one is worth a new record. */
    private var savedPlace: ListeningSync.Place? = null

    /** When the loaded detail was fetched from the server (0: from the offline cache). */
    private var detailFetchedAt = 0L

    init {
        scope.launch { app.prefs.listening.collect { applyPrefs(it) } }
        scope.launch { app.session.collect { onSession(it) } }
        scope.launch {
            app.audiobooksOffered.collect { offered -> if (!offered && _nowPlaying.value != null && app.metaKnown) close() }
        }
    }

    // The service's player

    private val listener = object : Player.Listener {
        override fun onIsPlayingChanged(isPlaying: Boolean) {
            // First, so a pause's record (saveNow) carries the time played up to it.
            measure(isPlaying, changed = true)
            refreshFromPlayer()
            // Playing again (from anywhere: the app, the notification, the car): no longer finished.
            if (isPlaying) _nowPlaying.update { it?.copy(finished = false) }
            if (!isPlaying) saveStopped()
            if (isPlaying) startTicker()
        }

        override fun onPlaybackStateChanged(playbackState: Int) {
            refreshFromPlayer()
            if (playbackState == Player.STATE_ENDED) {
                val now = _nowPlaying.value ?: return
                // Taking the last book's items off for this one also "ends" the player: that finishes nothing.
                if (!PreparedItems.mayRecordStop(now.id, preparedFor)) return
                _nowPlaying.value = now.copy(positionMs = now.timeline.totalMs, playing = false, sleep = SleepTimer.Off, finished = true)
                record(finished = true)
            }
        }

        override fun onMediaItemTransition(mediaItem: MediaItem?, reason: Int) = refreshFromPlayer()

        override fun onAudioSessionIdChanged(audioSessionId: Int) = applyBoost()

        override fun onPlayerError(error: PlaybackException) {
            val cause = error.cause
            val expired = cause is HttpDataSource.InvalidResponseCodeException && cause.responseCode in setOf(401, 403, 410)
            // The pre-signed part URLs last 24 h: fetch fresh ones and carry on from here (once a minute at most).
            if (expired && SystemClock.elapsedRealtime() - lastUrlRefresh > 60_000) {
                lastUrlRefresh = SystemClock.elapsedRealtime()
                scope.launch { reloadParts(play = true) }
                return
            }
            _nowPlaying.update { it?.copy(playing = false, buffering = false, error = playbackMessage(error)) }
            saveStopped()
            // The download went while it was playing: the next play prepares again, with what there is then.
            if (error.errorCode == PlaybackException.ERROR_CODE_IO_FILE_NOT_FOUND) preparedFor = null
        }
    }

    /** Called by [PlaybackService] when it created its player. */
    fun attach(exo: ExoPlayer) {
        player = exo
        preparedFor = null
        exo.addListener(listener)
        applyPrefs(prefs)
    }

    /** The service is going away: the position is saved and the player forgotten. */
    fun detach(exo: ExoPlayer) {
        if (player !== exo) return
        refreshFromPlayer()
        saveNow()
        exo.removeListener(listener)
        releaseEnhancer()
        player = null
        preparedFor = null
        controller?.let { MediaController.releaseFuture(it) }
        controller = null
        _nowPlaying.update { it?.copy(playing = false, buffering = false) }
    }

    /** Skip intervals for the notification and headset buttons ([BookPlayer]). */
    override val skipBackMs: Long get() = prefs.skipBackSeconds * 1000L
    override val skipForwardMs: Long get() = prefs.skipForwardSeconds * 1000L

    // Opening

    /**
     * Loads an audiobook into the player at its resume position (the newer of
     * this device's and the server's), playing if [play]. Reopening the one
     * already loaded only plays it, after a check for a newer place from
     * another device (none for one that is playing: that is never moved).
     */
    fun open(audiobookId: Int, play: Boolean) {
        val current = _nowPlaying.value
        if (current != null && current.id == audiobookId) {
            if (play) play()
            // Fresh bookmarks and progress from another device, without moving a playing book.
            if (!underway(current)) checkPlace(audiobookId)
            return
        }
        openRetry.launch(scope) {
            val session = app.active ?: return@launch
            // Leaving another book: its position is saved first.
            if (current != null) saveNow()
            val loaded = loadChecked(session, audiobookId, streamingLimitMs = null)
            if (app.active?.id != session.id) return@launch
            if (!loaded) {
                _nowPlaying.value = null
                lastError.value = "Couldn't load this audiobook. Check your connection and try again."
                openRetry.ended(detailError)
                detailError?.let(app::noteFailure)
                return@launch
            }
            openRetry.ended(null)
            // The server was just asked: no second wait.
            if (play) start(audiobookId)
        }
    }

    /**
     * Loads [audiobookId] (paused) with the server's answer or, failing that,
     * its saved detail. A downloaded one doesn't wait long for a server that
     * can't be reached; one to stream waits [streamingLimitMs] at most (null:
     * as long as it takes). An answer that comes later still counts
     * ([PlaceChecks]). False when there is neither, or the session has changed.
     */
    private suspend fun loadChecked(session: Session.Active, audiobookId: Int, streamingLimitMs: Long?): Boolean {
        val cached = session.store.load(OfflineStore.Key.audiobook(audiobookId))
        val downloaded = isDownloaded(session, cached)
        val check = checkPlace(audiobookId)
        val fresh = check.answer(if (downloaded) SavedCopyGrace.AUDIOBOOK_MS else streamingLimitMs)
        val detail = fresh ?: cached ?: return false
        if (app.active?.id != session.id) return false
        lastError.value = null
        load(session, detail)
        detailFetchedAt = if (fresh != null) System.currentTimeMillis() else 0
        // Answered while the saved copy was being loaded, when there was nothing to move yet.
        if (fresh == null) check.answerSoFar()?.let { adopt(session, it, moveToServer = true) }
        return true
    }

    /** Asks the server for [audiobookId]'s detail and place, taking the place over if it is newer ([refreshDetail]). */
    private fun checkPlace(audiobookId: Int): PlaceChecks<AudiobookDetail>.Check =
        checks.check(audiobookId) { refreshDetail(audiobookId, moveToServer = true) }

    /** Every part of [detail]'s audiobook is on this device. */
    private suspend fun isDownloaded(session: Session.Active, detail: AudiobookDetail?): Boolean {
        if (detail == null) return false
        val files = session.store.audiobookFiles(detail.id)
        return files.isNotEmpty() && files.size == detail.parts.size
    }

    /**
     * Fetches the loaded audiobook [audiobookId] again without moving it
     * (owner: after matching it to a book, so its book and "Not matched" row
     * are current). Nothing when another one is loaded.
     */
    fun reloadDetail(audiobookId: Int) {
        if (_nowPlaying.value?.id != audiobookId) return
        scope.launch { refreshDetail(audiobookId, moveToServer = false) }
    }

    /** A failure to open an audiobook, for the screen that asked (cleared by the next open). */
    val lastError = MutableStateFlow<String?>(null)

    /** [open]s, so the player opens the audiobook again when the server answers. */
    val openRetry = SavedCopyRetry(app.serverAnswered)

    /** Why the last [refreshDetail] got no answer (null: it did). */
    private var detailError: ApiError? = null

    /** Puts [detail]'s audiobook in the player's place, paused at its resume position. */
    private suspend fun load(session: Session.Active, detail: AudiobookDetail) {
        val timeline = AudiobookTimeline.of(detail)
        val local = storeFor(session)?.latest(detail.id)
        val resolved = ListeningSync.resolve(local, detail.summary.progress)
        val start = ListeningSync.startPosition(resolved, timeline.totalMs)
        val files = session.store.audiobookFiles(detail.id)
        preparedFor = null
        _nowPlaying.value = NowPlaying(
            sessionId = session.id,
            detail = detail,
            timeline = timeline,
            positionMs = start,
            speed = prefs.speed,
            bookmarks = shown(detail, unsentBookmarks(session.queue.items(), detail.id)),
            local = files.size == detail.parts.size && files.isNotEmpty(),
            finished = resolved.finished,
        )
        savedPlace = ListeningSync.Place(detail.id, start, resolved.finished)
        storeFor(session)?.setLastAudiobookId(detail.id)
        player?.let { if (it.mediaItemCount > 0 && preparedFor == null) it.clearMediaItems() }
    }

    /** After process death (or a relaunch): the last audiobook comes back paused where it was, from the cache. */
    private suspend fun restoreLast(session: Session.Active) {
        if (!app.audiobooksOffered.value || _nowPlaying.value != null) return
        val id = storeFor(session)?.lastAudiobookId() ?: return
        val cached = session.store.load(OfflineStore.Key.audiobook(id)) ?: return
        detailFetchedAt = 0
        load(session, cached)
    }

    // Transport

    fun togglePlay() = if (_nowPlaying.value?.playing == true) pause() else play()

    override val needsPrepare: Boolean
        get() = PreparedItems.needsPrepare(_nowPlaying.value?.id, preparedFor, player?.mediaItemCount ?: 0)

    override val needsCheck: Boolean
        get() = _nowPlaying.value?.let { checks.needed(it.id, underway(it)) } == true

    /** [now] is playing, or about to (buffering after a play): it is neither checked nor moved. */
    private fun underway(now: NowPlaying): Boolean = now.playing || player?.let {
        preparedFor == now.id && it.playWhenReady && (it.playbackState == Player.STATE_BUFFERING || it.playbackState == Player.STATE_READY)
    } == true

    /**
     * Plays the loaded audiobook. Unless the server was asked just now, it is
     * asked first whether another device has a newer place, for as long as
     * [SavedCopyGrace] allows; after that it plays from here, and the answer
     * may still move it ([PlaceChecks]).
     */
    override fun play() {
        val now = _nowPlaying.value ?: return
        if (!needsCheck) return start(now.id)
        if (waitingToPlay == now.id) return
        waitingToPlay = now.id
        _nowPlaying.value = now.copy(buffering = true, error = null)
        val check = checkPlace(now.id)
        scope.launch {
            check.answer(SavedCopyGrace.AUDIOBOOK_MS)
            // Paused, closed or another one opened meanwhile.
            if (waitingToPlay != now.id) return@launch
            waitingToPlay = null
            start(now.id)
        }
    }

    override fun cancelPlay() {
        if (waitingToPlay == null) return
        waitingToPlay = null
        _nowPlaying.update { it?.copy(buffering = false) }
    }

    /** Plays the loaded audiobook [id] from where it is. Drives the ExoPlayer itself, never [BookPlayer], whose play comes to [play]. */
    private fun start(id: Int) {
        if (_nowPlaying.value?.id != id) return
        checks.hold(id)
        scope.launch {
            val exo = ensurePlayer()
            if (exo == null) {
                _nowPlaying.update { it?.copy(buffering = false) }
                return@launch
            }
            if (PreparedItems.needsPrepare(id, preparedFor, exo.mediaItemCount)) {
                // Played to the end: from the start again, as when the prepared player has ended (below).
                if (!prepare(exo, play = true, restartEnded = true)) {
                    _nowPlaying.update { it?.copy(buffering = false) }
                    return@launch
                }
            } else {
                if (exo.playbackState == Player.STATE_ENDED) moveTo(0)
                if (exo.playbackState == Player.STATE_IDLE) exo.prepare()
                exo.play()
            }
            // Listening again: no longer finished (the next save says so).
            _nowPlaying.update { it?.copy(error = null, finished = false) }
            startTicker()
        }
    }

    fun pause() {
        cancelPlay()
        player?.pause()
        _nowPlaying.update { it?.copy(playing = false) }
    }

    /** The listener seeks to a whole-book position (scrubber, skip, chapter, bookmark): it wins over an answer still to come. */
    fun seekTo(positionMs: Long) {
        seeking()
        moveTo(positionMs)
    }

    override fun seeking() {
        _nowPlaying.value?.let { checks.stay(it.id) }
    }

    private fun moveTo(positionMs: Long) {
        val now = _nowPlaying.value ?: return
        val target = positionMs.coerceIn(0, now.timeline.totalMs)
        val exo = player
        if (exo != null && preparedFor == now.id) {
            val part = now.timeline.toPart(target)
            exo.seekTo(part.partIndex, part.offsetMs)
        }
        _nowPlaying.value = now.copy(positionMs = target, sleep = SleepTimer.retarget(now.sleep, now.timeline, target), finished = false)
        record()
    }

    override fun seekToPart(partIndex: Int, offsetMs: Long) {
        val now = _nowPlaying.value ?: return
        seekTo(now.timeline.toBook(partIndex, offsetMs))
    }

    override fun skipBack() = skipBy(-skipBackMs)
    override fun skipForward() = skipBy(skipForwardMs)

    private fun skipBy(deltaMs: Long) {
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return
        seekTo(now.timeline.skip(now.positionMs, deltaMs))
    }

    fun previousChapter() {
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return
        seekTo(now.timeline.previousChapterTarget(now.positionMs))
    }

    fun nextChapter() {
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return
        now.timeline.nextChapterTarget(now.positionMs)?.let(::seekTo)
    }

    fun setSpeed(speed: Float) {
        val valid = ListeningPrefs.validSpeed(speed)
        player?.setPlaybackSpeed(valid)
        _nowPlaying.update { it?.copy(speed = valid) }
        scope.launch { app.prefs.updateListening { it.copy(speed = valid) } }
    }

    fun setSkipSilence(on: Boolean) = scope.launch { app.prefs.updateListening { it.copy(skipSilence = on) } }
    fun setBoost(on: Boolean) = scope.launch { app.prefs.updateListening { it.copy(boost = on) } }
    fun setBigButton(on: Boolean) = scope.launch { app.prefs.updateListening { it.copy(bigButton = on) } }

    // Sleep timer

    fun sleepIn(minutes: Int) = _nowPlaying.update { it?.copy(sleep = SleepTimer.minutes(minutes, SystemClock.elapsedRealtime())) }

    fun sleepAtChapterEnd() {
        refreshFromPlayer()
        _nowPlaying.update { it?.copy(sleep = SleepTimer.endOfChapter(it.timeline, it.positionMs)) }
    }

    fun extendSleep(minutes: Int = 5) {
        player?.volume = 1f
        _nowPlaying.update { it?.copy(sleep = SleepTimer.extend(it.sleep, minutes, SystemClock.elapsedRealtime())) }
    }

    fun cancelSleep() {
        player?.volume = 1f
        _nowPlaying.update { it?.copy(sleep = SleepTimer.Off) }
    }

    // Bookmarks: added through the write queue (works offline); deleting one the server has needs it to answer

    /** A bookmark the server accepted while this session ran, and the local id it had until then. */
    private class SentBookmark(val localId: Int, val audiobookId: Int, val bookmark: AudiobookBookmark)

    /** In the order they were sent; with [deletedBookmarks] it corrects a list fetched meanwhile. */
    private val sentBookmarks = mutableListOf<SentBookmark>()

    /** The server's ids of bookmarks deleted here in this session. */
    private val deletedBookmarks = mutableSetOf<Int>()

    /** Held while an audiobook's saved detail is replaced, so neither a refresh nor a sent bookmark undoes the other. */
    private val savedDetail = Mutex()

    /** Adds a bookmark here: it shows at once and is sent when the server can be reached. The error message on failure. */
    suspend fun addBookmark(note: String?): String? {
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return null
        if (app.active?.id != now.sessionId) return "Not connected."
        // The server would refuse it, perhaps long after it was made.
        if (now.bookmarks.size >= AudiobookBookmarks.MAX_PER_AUDIOBOOK) {
            return "You have ${AudiobookBookmarks.MAX_PER_AUDIOBOOK} bookmarks in this audiobook already: delete some first."
        }
        val write = AudiobookBookmarks.write(
            localId = Random.nextInt(Int.MIN_VALUE, 0),
            audiobookId = now.id,
            positionMs = now.positionMs,
            durationMs = now.detail.summary.durationMs,
            note = note,
            madeAt = System.currentTimeMillis(),
        )
        // Closing the sheet must not stop it halfway.
        withContext(NonCancellable) {
            app.record(write, novelId = null)
            showBookmarks()
        }
        return null
    }

    /** Deletes a bookmark: one not sent yet never is, one the server has needs it to answer. */
    suspend fun deleteBookmark(bookmarkId: Int): String? {
        val now = _nowPlaying.value ?: return null
        val session = app.active ?: return "Not connected."
        // Sent since the list was drawn: the server's one.
        val id = sentBookmarks.firstOrNull { it.localId == bookmarkId }?.bookmark?.id ?: bookmarkId
        if (AudiobookBookmarks.isLocal(id)) {
            app.discardBookmark(id)
            showBookmarks()
            return null
        }
        return try {
            session.client.deleteAudiobookBookmark(now.id, id)
            deletedBookmarks += id
            // The same one still waiting (its answer was lost) would only bring it back.
            AudiobookBookmarks.landed(now.detail.bookmarks, unsentBookmarks(session.queue.items(), now.id))
                .filterValues { it.id == id }.keys.forEach { app.discardBookmark(it) }
            changeSaved(session, now.id) { list -> list.filterNot { it.id == id } }
            showBookmarks()
            null
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            ApiError.from(e).userMessage
        }
    }

    /**
     * Sends a queued bookmark ([AppModel.flushWrites]) and puts the server's
     * in its place. Throws when it wasn't delivered: the queue decides whether
     * it stays.
     */
    suspend fun sendBookmark(session: Session.Active, write: WriteKind.CreateBookmark) {
        val client = session.client
        val answer = AudiobookBookmarks.deliver(
            write,
            onServer = { client.audiobookBookmarks(write.audiobookId) },
            create = { client.createAudiobookBookmark(write.audiobookId, write.positionMs, write.note) },
        )
        if (unsentBookmarks(session.queue.items(), write.audiobookId).none { it.localId == write.localId }) {
            // Deleted here while it was on its way.
            if (answer != null) {
                runCatching { client.deleteAudiobookBookmark(write.audiobookId, answer.id) }
                    .onSuccess { if (app.active?.id == session.id) deletedBookmarks += answer.id }
                    .onFailure { it.rethrowIfCancellation() }
            }
            return
        }
        // An answer that couldn't be read: shown as it was until the next refresh.
        val bookmark = answer ?: AudiobookBookmarks.local(write)
        if (app.active?.id == session.id) sentBookmarks += SentBookmark(write.localId, write.audiobookId, bookmark)
        changeSaved(session, write.audiobookId) { list -> list.filterNot { it.id == bookmark.id } + bookmark }
        showBookmarks()
    }

    /** The loaded audiobook's list again, from the server's bookmarks and the queue ([AudiobookBookmarks.shown]). */
    suspend fun showBookmarks() {
        val session = app.active ?: return
        val id = _nowPlaying.value?.id ?: return
        val unsent = unsentBookmarks(session.queue.items(), id)
        _nowPlaying.update { now ->
            if (now == null || now.id != id || now.sessionId != session.id) now else now.copy(bookmarks = shown(now.detail, unsent))
        }
    }

    private fun shown(detail: AudiobookDetail, unsent: List<WriteKind.CreateBookmark>): List<AudiobookBookmark> =
        AudiobookBookmarks.shown(detail.bookmarks, unsent, sentBookmarks.mapTo(mutableSetOf()) { it.localId })

    /** Changes the server's bookmarks of audiobook [id] as this device knows them: in the player and in the saved copy. */
    private suspend fun changeSaved(session: Session.Active, id: Int, change: (List<AudiobookBookmark>) -> List<AudiobookBookmark>) {
        _nowPlaying.update { now ->
            if (now == null || now.id != id || now.sessionId != session.id) now else now.copy(detail = now.detail.withBookmarks(change))
        }
        savedDetail.withLock {
            val key = OfflineStore.Key.audiobook(id)
            session.store.load(key)?.let { session.store.save(it.withBookmarks(change), key) }
        }
    }

    private fun AudiobookDetail.withBookmarks(change: (List<AudiobookBookmark>) -> List<AudiobookBookmark>): AudiobookDetail =
        copy(extras = extras.copy(bookmarks = change(extras.bookmarks)))

    // Stopping

    /** The mini-player's close: saved, stopped and forgotten (nothing comes back at the next launch). */
    fun close() {
        refreshFromPlayer()
        saveNow()
        cancelPlay()
        player?.let {
            it.stop()
            it.clearMediaItems()
        }
        preparedFor = null
        ticker?.cancel()
        _nowPlaying.value = null
        scope.launch { store?.setLastAudiobookId(null) }
        controller?.let { MediaController.releaseFuture(it) }
        controller = null
    }

    /**
     * Saves what is new (the app going to the background, a stop, another
     * audiobook opened): the position if it is another one than last known,
     * else only the time played, if any ([ListeningSync.unsaved]).
     */
    fun saveNow() {
        if (_nowPlaying.value == null) return
        refreshFromPlayer()
        recordNew()
    }

    private fun recordNew() {
        val now = _nowPlaying.value ?: return
        val target = store ?: return
        if (now.sessionId != storeSession) return
        measure()
        when (ListeningSync.unsaved(savedPlace, ListeningSync.Place(now.id, now.positionMs, now.finished), meter.collectedMs)) {
            ListeningSync.Unsaved.NOTHING -> Unit
            ListeningSync.Unsaved.TIME -> {
                val played = meter.take()
                scope.launch { target.addPlayed(played) }
            }
            ListeningSync.Unsaved.PLACE -> record()
        }
    }

    /**
     * The player stopped by itself or was paused (from anywhere): its position
     * is saved, but only if it is known to be this book's. A position the
     * player did not confirm is an old one, and saving it now would make it
     * win over the real place, here and on the server.
     */
    private fun saveStopped() {
        refreshFromPlayer()
        if (PreparedItems.mayRecordStop(_nowPlaying.value?.id, preparedFor)) recordNew()
    }

    // Downloads

    /** The download of [audiobookId] finished or was removed (null: any of them may have changed). */
    fun downloadsChanged(audiobookId: Int? = null) {
        _downloadsRevision.update { it + 1 }
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return
        // Switch to (or away from) local files at the next play; never in the middle of playback.
        if (!PreparedItems.invalidatedBy(audiobookId, now.id, now.playing)) return
        preparedFor = null
        scope.launch {
            // "Playing from this device" follows at once, not only at the next play.
            val local = app.active?.takeIf { it.id == now.sessionId }?.let { isDownloaded(it, now.detail) } ?: return@launch
            _nowPlaying.update { if (it?.id == now.id && preparedFor != now.id) it.copy(local = local) else it }
        }
    }

    /** Before the downloads are deleted: a book playing from its files is paused (and its place saved). */
    fun pauseIfLocal() {
        if (_nowPlaying.value?.local == true) pause()
    }

    // Progress

    private fun record(finished: Boolean = false) {
        val now = _nowPlaying.value ?: return
        val target = store ?: return
        if (now.sessionId != storeSession) return
        val position = if (finished) now.timeline.totalMs else now.positionMs
        val record = ListeningRecord(now.id, position, now.speed, finished || now.finished, System.currentTimeMillis())
        lastSyncAt = SystemClock.elapsedRealtime()
        // Up to this moment; the store adds it to the unacknowledged totals and stamps the record with its book's.
        measure()
        val played = meter.take()
        // Not yet: the server may still answer with a newer place. The time played is kept for the next record.
        if (checks.holding(now.id)) {
            checks.keep(now.id) { recordHeld(target, record) }
            scope.launch { target.addPlayed(played) }
            return
        }
        savedPlace = ListeningSync.Place(now.id, now.positionMs, record.finished)
        scope.launch {
            target.record(record, played)
            _placeRevision.update { it + 1 }
            flush()
        }
    }

    /** The place here stands: a position held back is recorded, as it is by now if the book is still loaded. */
    private fun recordHeld(target: ListeningStore, held: ListeningRecord) {
        // Signed out or on another server since.
        if (store !== target) return
        if (_nowPlaying.value?.id == held.audiobookId) {
            refreshFromPlayer()
            return record()
        }
        scope.launch {
            target.record(held)
            _placeRevision.update { it + 1 }
            flush()
        }
    }

    /**
     * Feeds the play meter: the player is [playing] (or not) now. The player's
     * own change to not playing ([changed]) credits the time up to it (it was
     * playing until then); a tick or a record counts a gap only when playing
     * at both ends. Credited to the audiobook on the player.
     */
    private fun measure(playing: Boolean = player?.isPlaying == true, changed: Boolean = false) {
        val nowMs = SystemClock.elapsedRealtime()
        if (!playing && changed) return meter.stopped(nowMs)
        val id = preparedFor ?: _nowPlaying.value?.id
        if (id == null) return meter.stopped(nowMs)
        meter.tick(id, nowMs, playing)
    }

    /** Positions not sent yet, for Settings' "waiting to sync". */
    private val _unsent = MutableStateFlow(0)
    val unsent: StateFlow<Int> = _unsent.asStateFlow()

    /**
     * Sends unsent positions (also called when the network comes back and
     * when the app returns). Those left behind are tried again on the reading
     * queue's schedule ([StalledQueues]).
     */
    suspend fun flush() {
        val session = app.active ?: return app.stalledQueues.settled(StalledQueues.Queue.LISTENING)
        val target = storeFor(session) ?: return
        val outcome = target.flush { record ->
            session.client.saveAudiobookProgress(
                record.audiobookId,
                record.positionMs,
                record.speed,
                record.finished,
                ListeningSync.isoOf(record.recordedAt),
                record.playedMs,
            )
        }
        val remaining = target.pendingCount()
        // Signed out or on another server since.
        if (store !== target) return
        _unsent.value = remaining
        when (outcome.needsRetry(remaining)) {
            true -> app.stalledQueues.stalled(StalledQueues.Queue.LISTENING, ::flush)
            false -> app.stalledQueues.settled(StalledQueues.Queue.LISTENING)
            null -> Unit
        }
    }

    /** [flush], after this session's file is open and any flush under way is done (the background worker, "Sync now"). */
    suspend fun flushAll() {
        val session = app.active ?: return
        withTimeoutOrNull(STORE_WAIT_MS) { openedSession.first { it == session.id } } ?: return
        storeFor(session)?.awaitIdle()
        flush()
    }

    // Marking unread / finished by hand

    private val _marks = MutableStateFlow<Map<Int, AudiobookMarks.Overlay>>(emptyMap())

    /**
     * Marks made on this device (and Undos), by audiobook id: every list
     * showing an audiobook applies them over the server's progress
     * ([AudiobookMarks.shown], [AudiobookMarks.continuing],
     * [AudiobookMarks.listeningNow]) so a mark shows at once, offline too.
     */
    val marks: StateFlow<Map<Int, AudiobookMarks.Overlay>> = _marks.asStateFlow()

    /** A mark made: what Undo puts back. */
    data class Marked(val audiobookId: Int, val mark: AudiobookMark, val previous: AudiobookMarks.State)

    /**
     * Marks [audiobookId] unread or finished ([server]: the progress the
     * screen has from the server, if any). It is recorded and sent like any
     * position (queued offline). If it is the audiobook on the player, that
     * pauses first and, marked unread, goes back to the start. Null without a
     * session.
     */
    suspend fun mark(audiobookId: Int, mark: AudiobookMark, server: AudiobookProgress?): Marked? {
        val session = app.active ?: return null
        val target = storeFor(session) ?: return null
        val loaded = stopForMark(audiobookId)
        val stored = AudiobookMarks.current(target.latest(audiobookId), server)
        // The player knows best where it is (its last save may still be on its way to the store).
        val previous = loaded?.let { stored.copy(positionMs = it.positionMs, finished = it.finished, speed = it.speed) } ?: stored
        put(target, audiobookId, AudiobookMarks.target(mark, previous))
        return Marked(audiobookId, mark, previous)
    }

    /** Undo: [marked]'s audiobook goes back where it was, recorded now (so it also wins over the mark). */
    suspend fun undo(marked: Marked) {
        val session = app.active ?: return
        val target = storeFor(session) ?: return
        stopForMark(marked.audiobookId)
        put(target, marked.audiobookId, marked.previous)
    }

    /**
     * The audiobook on the player, if it is [audiobookId]: paused and its
     * position read (the pause saves it, played time included, before the
     * mark replaces it). Null when another one (or none) is loaded.
     */
    private fun stopForMark(audiobookId: Int): NowPlaying? {
        if (_nowPlaying.value?.id != audiobookId) return null
        cancelPlay()
        refreshFromPlayer()
        if (player?.isPlaying == true || player?.playWhenReady == true) player?.pause()
        refreshFromPlayer()
        _nowPlaying.update { it?.copy(playing = false, buffering = false, sleep = SleepTimer.Off) }
        return _nowPlaying.value
    }

    /** Puts [audiobookId] at [state]: on the player if loaded, in the store (newest), on the lists, then sent. */
    private suspend fun put(target: ListeningStore, audiobookId: Int, state: AudiobookMarks.State) {
        checks.stay(audiobookId)
        _nowPlaying.value?.takeIf { it.id == audiobookId }?.let { now ->
            val position = if (state.finished) now.positionMs else state.positionMs.coerceIn(0, now.timeline.totalMs.coerceAtLeast(0))
            val exo = player
            if (exo != null && preparedFor == now.id && position != now.positionMs) {
                val part = now.timeline.toPart(position)
                exo.seekTo(part.partIndex, part.offsetMs)
            }
            // Later saves (the background, the pause's own) record this position, and finished while it stays so.
            _nowPlaying.value = now.copy(positionMs = position, finished = state.finished)
            savedPlace = ListeningSync.Place(now.id, position, state.finished)
        }
        // Only time really played goes with it (what the meter has collected); the mark adds none.
        val record = withContext(NonCancellable) { target.mark(audiobookId, state, System.currentTimeMillis(), meter.take()) }
        lastSyncAt = SystemClock.elapsedRealtime()
        _marks.update { it + (audiobookId to AudiobookMarks.Overlay.of(record)) }
        _placeRevision.update { it + 1 }
        scope.launch { flush() }
    }

    // Internals

    private suspend fun onSession(session: Session) {
        val id = (session as? Session.Active)?.id
        if (session is Session.Starting) return
        if (id == storeSession) return
        // Another server or account (or signed out): nothing of the last one may keep playing or show.
        if (_nowPlaying.value != null && _nowPlaying.value?.sessionId != id) {
            saveNow()
            player?.let {
                it.stop()
                it.clearMediaItems()
            }
            preparedFor = null
            _nowPlaying.value = null
        }
        // Time played under the last session was recorded to its store just above; none of it carries over.
        meter.reset()
        // Nor does a question to the last server (none at the first session: one just asked is this one's).
        if (storeSession != null) {
            waitingToPlay = null
            checks.reset()
        }
        _marks.value = emptyMap()
        sentBookmarks.clear()
        deletedBookmarks.clear()
        storeSession = id
        // Never the last account's positions while this one's file is being read.
        store = null
        restoredSession.value = null
        _unsent.value = 0
        store = (session as? Session.Active)?.let { ListeningStore.open(it.store.listeningFile) }
        openedSession.value = id
        if (session is Session.Active) {
            restoreLast(session)
            restoredSession.value = id
            flush()
        }
    }

    private fun storeFor(session: Session.Active): ListeningStore? = store?.takeIf { storeSession == session.id }

    /** Starts (binds) the service; its player is attached by the time the controller connects. */
    private suspend fun ensurePlayer(): ExoPlayer? {
        player?.let { return it }
        val future = controller ?: MediaController.Builder(context, SessionToken(context, ComponentName(context, PlaybackService::class.java)))
            .buildAsync()
            .also { controller = it }
        return try {
            future.await(context)
            player
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            controller = null
            _nowPlaying.update { it?.copy(error = "The player couldn't start.") }
            null
        }
    }

    /**
     * Puts the loaded audiobook's parts on the player at the current position
     * ([restartEnded]: at the start when that is the book's end). False when it can't play.
     */
    private suspend fun prepare(exo: ExoPlayer, play: Boolean, restartEnded: Boolean = false): Boolean {
        val session = app.active ?: return false
        val files = session.store.audiobookFiles(_nowPlaying.value?.id ?: return false)
        // Read after the files: an answer from the server may have moved it meanwhile.
        var now = _nowPlaying.value ?: return false
        val local = files.size == now.detail.parts.size && files.isNotEmpty()
        // Streaming from a cached detail: its signed URLs may have expired, so try for fresh ones first.
        if (!local && System.currentTimeMillis() - detailFetchedAt > URL_MAX_AGE_MS) {
            refreshDetail(now.id, moveToServer = false)
            now = _nowPlaying.value ?: return false
        }
        if (now.detail.parts.isEmpty()) {
            _nowPlaying.value = now.copy(error = "This audiobook has no audio files.")
            return false
        }
        val items = mediaItems(now.detail, files)
        val here = ListeningSync.Resolved(now.positionMs, finished = false, fromLocal = true)
        val position = if (restartEnded) ListeningSync.startPosition(here, now.timeline.totalMs) else now.positionMs
        val part = now.timeline.toPart(position)
        exo.setMediaItems(items, part.partIndex, part.offsetMs)
        exo.setPlaybackSpeed(prefs.speed)
        exo.prepare()
        exo.playWhenReady = play
        preparedFor = now.id
        _nowPlaying.value = now.copy(positionMs = position, local = local, speed = prefs.speed, error = null)
        return true
    }

    /**
     * Fresh part URLs (and progress from other devices) from the server;
     * quiet offline (null). Answers also whether the server's place is newer
     * than this device's last recorded one.
     */
    private suspend fun refreshDetail(id: Int, moveToServer: Boolean): PlaceChecks.Answer<AudiobookDetail>? {
        val session = app.active ?: return null
        val sentBefore = sentBookmarks.size
        val answer = runCatching { session.client.audiobook(id) }
            .onFailure { it.rethrowIfCancellation() }
            .also { result -> detailError = result.exceptionOrNull()?.let(ApiError::from) }
            .getOrNull() ?: return null
        val fresh = savedDetail.withLock {
            // Bookmarks sent or deleted while it was on its way.
            val sentSince = sentBookmarks.drop(sentBefore).filter { it.audiobookId == id }.map { it.bookmark }
            answer.withBookmarks { AudiobookBookmarks.refreshed(it, sentSince, deletedBookmarks) }
                .also { session.store.save(it, OfflineStore.Key.audiobook(id)) }
        }
        return PlaceChecks.Answer(fresh, serverNewer = adopt(session, fresh, moveToServer))
    }

    /**
     * Shows [fresh] if its audiobook is the one loaded, and with
     * [moveToServer] goes to the server's place if that is newer. A playing
     * book is only moved while its positions are held back for this very
     * answer ([PlaceChecks]). True when the server's place is the newer one.
     */
    private suspend fun adopt(session: Session.Active, fresh: AudiobookDetail, moveToServer: Boolean): Boolean {
        val id = fresh.id
        val local = storeFor(session)?.latest(id)
        val resolved = ListeningSync.resolve(local, fresh.summary.progress)
        val unsent = unsentBookmarks(session.queue.items(), id)
        val now = _nowPlaying.value?.takeIf { it.id == id && it.sessionId == session.id } ?: return !resolved.fromLocal
        detailFetchedAt = System.currentTimeMillis()
        var position = now.positionMs
        var finished = now.finished
        if (moveToServer && !resolved.fromLocal && checks.mayMove(id, underway(now))) {
            position = ListeningSync.startPosition(resolved, AudiobookTimeline.of(fresh).totalMs)
            // Already playing, it is being listened to again.
            finished = resolved.finished && !underway(now)
            savedPlace = ListeningSync.Place(id, position, finished)
        }
        _nowPlaying.value = now.copy(
            detail = fresh,
            timeline = AudiobookTimeline.of(fresh),
            bookmarks = shown(fresh, unsent),
            positionMs = position,
            finished = finished,
        )
        if (position != now.positionMs) {
            val exo = player
            if (exo != null && preparedFor == id) {
                val part = AudiobookTimeline.of(fresh).toPart(position)
                exo.seekTo(part.partIndex, part.offsetMs)
            }
        }
        return !resolved.fromLocal
    }

    private suspend fun reloadParts(play: Boolean) {
        val exo = player ?: return
        refreshFromPlayer()
        val now = _nowPlaying.value ?: return
        refreshDetail(now.id, moveToServer = false)
        prepare(exo, play)
    }

    /** Reads the player's position into [nowPlaying] (as a whole-book position). */
    private fun refreshFromPlayer() {
        val exo = player ?: return
        val now = _nowPlaying.value ?: return
        preparedFor = PreparedItems.adopt(now.id, preparedFor, PreparedItems.bookOf(exo.currentMediaItem?.mediaId), exo.isPlaying)
        if (preparedFor != now.id || exo.mediaItemCount == 0) return
        val position = now.timeline.toBook(exo.currentMediaItemIndex, exo.currentPosition)
        val buffering = exo.playbackState == Player.STATE_BUFFERING && exo.playWhenReady
        val next = now.copy(positionMs = position, playing = exo.isPlaying, buffering = buffering)
        if (next != now) _nowPlaying.value = next
    }

    /** While something is playing: the position for the UI, the sleep timer and the 15-second sync. */
    private fun startTicker() {
        if (ticker?.isActive == true) return
        ticker = scope.launch {
            while (isActive) {
                measure()
                refreshFromPlayer()
                val now = _nowPlaying.value ?: break
                tickSleep(now)
                if (now.playing && SystemClock.elapsedRealtime() - lastSyncAt >= ListeningSync.SYNC_INTERVAL_MS) record()
                if (!now.playing && !now.buffering && now.sleep !is SleepTimer.Duration) break
                delay(if (now.playing) 500 else 1000)
            }
        }
    }

    private fun tickSleep(now: NowPlaying) {
        when (val decision = SleepTimer.decide(now.sleep, SystemClock.elapsedRealtime(), now.positionMs)) {
            SleepTimer.Decision.Keep -> Unit
            is SleepTimer.Decision.Fade -> if (now.playing) player?.volume = decision.volume
            SleepTimer.Decision.Stop -> {
                player?.pause()
                player?.volume = 1f
                _nowPlaying.value = now.copy(sleep = SleepTimer.Off, playing = false)
                saveNow()
            }
        }
    }

    private fun applyPrefs(next: ListeningPrefs) {
        prefs = next
        player?.let { exo ->
            exo.skipSilenceEnabled = next.skipSilence
            if (exo.playbackParameters.speed != next.speed) exo.setPlaybackSpeed(next.speed)
        }
        _nowPlaying.update { it?.copy(speed = next.speed) }
        applyBoost()
    }

    private fun applyBoost() {
        val exo = player ?: return releaseEnhancer()
        if (!prefs.boost) return releaseEnhancer()
        val sessionId = exo.audioSessionId
        if (sessionId == C.AUDIO_SESSION_ID_UNSET) return
        runCatching {
            releaseEnhancer()
            enhancer = LoudnessEnhancer(sessionId).apply {
                setTargetGain(BOOST_MILLIBELS)
                enabled = true
            }
        }
    }

    private fun releaseEnhancer() {
        runCatching { enhancer?.release() }
        enhancer = null
    }

    // Playback resumption (a headset's play button or the system's media controls after the process died)

    /**
     * The last audiobook as media items at its position, or null; used by
     * [PlaybackService]. [forPlayback] false: the system only asks what would
     * play and does not put the items on the player.
     */
    suspend fun resumption(forPlayback: Boolean = true): MediaSession.MediaItemsWithStartPosition? {
        val session = app.active ?: return null
        if (_nowPlaying.value == null) restoreLast(session)
        return currentItems(session, forPlayback)
    }

    /**
     * For a controller asking to play [audiobookId] (Android Auto, a voice
     * request): loads it at its resume position — the newer of this device's
     * and the server's, as [open] — and hands back its parts for the session
     * to put on the player. A download starts from its saved detail without
     * waiting long for the network (a car's comes and goes). Null when it
     * can't play (unknown, no session, nothing cached offline).
     */
    suspend fun itemsFor(audiobookId: Int): MediaSession.MediaItemsWithStartPosition? {
        val session = app.active ?: return null
        val current = _nowPlaying.value
        if (current != null && current.id == audiobookId) {
            refreshFromPlayer()
            return currentItems(session)
        }
        // Leaving another book: its position is saved first.
        if (current != null) saveNow()
        if (!loadChecked(session, audiobookId, streamingLimitMs = 10_000L)) return null
        // It plays as soon as the session has the items, by itself if the last book was playing.
        checks.hold(audiobookId)
        return currentItems(session)
    }

    /** The loaded audiobook's parts at its position, marked as on the player when [forPlayback] (the session sets them). */
    private suspend fun currentItems(session: Session.Active, forPlayback: Boolean = true): MediaSession.MediaItemsWithStartPosition? {
        val now = _nowPlaying.value ?: return null
        val files = session.store.audiobookFiles(now.id)
        if (files.size != now.detail.parts.size && System.currentTimeMillis() - detailFetchedAt > URL_MAX_AGE_MS) {
            refreshDetail(now.id, moveToServer = false)
        }
        val current = _nowPlaying.value ?: return null
        if (current.detail.parts.isEmpty()) return null
        val local = files.isNotEmpty() && files.size == current.detail.parts.size
        val part = current.timeline.toPart(current.positionMs)
        if (forPlayback) {
            preparedFor = current.id
            _nowPlaying.value = current.copy(local = local, error = null)
            startTicker()
        }
        return MediaSession.MediaItemsWithStartPosition(mediaItems(current.detail, files), part.partIndex, part.offsetMs)
    }

    /** This device's last recorded position for [audiobookId] (the car's progress marks). */
    suspend fun localRecord(audiobookId: Int): ListeningRecord? = app.active?.let { storeFor(it) }?.latest(audiobookId)

    /** Every place recorded on this device, for the widget and the shortcuts (empty until [awaitRestored]). */
    suspend fun localPlaces(): List<ListeningStore.Entry> = app.active?.let { storeFor(it) }?.entries().orEmpty()

    /**
     * Waits until [sessionId]'s places are read and its last audiobook is
     * back on the player: opening one before that would start it from the
     * server's place and be undone by the restore. False when that session is over.
     */
    suspend fun awaitRestored(sessionId: String): Boolean =
        withTimeoutOrNull(STORE_WAIT_MS) { restoredSession.first { it == sessionId } } != null

    /** The audiobook last played on this device (kept across launches). */
    suspend fun lastAudiobookId(): Int? = app.active?.let { storeFor(it) }?.lastAudiobookId()

    /** For the car's speed button: the next preset up from the current speed, wrapping round. */
    fun cycleSpeed() {
        val current = _nowPlaying.value?.speed ?: prefs.speed
        val next = ListeningPrefs.SPEED_PRESETS.firstOrNull { it > current + 0.01f } ?: ListeningPrefs.SPEED_PRESETS.first()
        setSpeed(next)
    }

    /** For the car's sleep button: off → 15 → 30 → 60 min → end of chapter → off. */
    fun cycleSleep() {
        when (val sleep = _nowPlaying.value?.sleep ?: return) {
            SleepTimer.Off -> sleepIn(15)
            is SleepTimer.Duration -> when {
                sleep.minutes < 30 -> sleepIn(30)
                sleep.minutes < 60 -> sleepIn(60)
                else -> sleepAtChapterEnd()
            }
            is SleepTimer.EndOfChapter -> cancelSleep()
        }
        startTicker()
    }

    companion object {
        /** Signed part URLs last 24 h; a cached detail older than this gets fresh ones before streaming. */
        const val URL_MAX_AGE_MS = 20 * 60 * 60 * 1000L

        /** How long [flushAll] waits for the session's file to be opened. */
        const val STORE_WAIT_MS = 10_000L

        /** Volume boost: +8 dB. */
        const val BOOST_MILLIBELS = 800

        fun mediaItems(detail: AudiobookDetail, files: Map<Int, File>): List<MediaItem> {
            val summary = detail.summary
            val metadata = MediaMetadata.Builder()
                .setTitle(summary.title)
                .setArtist(summary.authorOrNull)
                .setAlbumTitle(summary.title)
                .setAlbumArtist(summary.authorOrNull)
                // Through ArtworkProvider: the car, the lock screen and the notification load a local copy.
                .setArtworkUri(Artwork.uri(summary.coverUrl) ?: summary.coverUrl?.takeIf { it.isNotBlank() }?.let(Uri::parse))
                .setIsPlayable(true)
                .setIsBrowsable(false)
                .setMediaType(MediaMetadata.MEDIA_TYPE_AUDIO_BOOK_CHAPTER)
                .build()
            return detail.parts.map { part ->
                val uri = files[part.index]?.let(Uri::fromFile) ?: Uri.parse(part.url)
                MediaItem.Builder()
                    .setMediaId(PreparedItems.mediaId(detail.id, part.index))
                    .setUri(uri)
                    .setMediaMetadata(metadata)
                    .build()
            }
        }

        fun playbackMessage(error: PlaybackException): String = when (error.errorCode) {
            PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_FAILED,
            PlaybackException.ERROR_CODE_IO_NETWORK_CONNECTION_TIMEOUT,
            -> "Can't reach your server. Download the audiobook to listen offline."
            PlaybackException.ERROR_CODE_IO_BAD_HTTP_STATUS -> "The server wouldn't send this audio."
            PlaybackException.ERROR_CODE_IO_FILE_NOT_FOUND -> "The audio file is missing."
            else -> "This audio couldn't be played (${error.errorCodeName})."
        }
    }
}

/** Waits for a controller to connect (on the main thread). */
private suspend fun ListenableFuture<MediaController>.await(context: Context): MediaController =
    suspendCancellableCoroutine { cont ->
        addListener({
            try {
                cont.resume(get())
            } catch (e: Exception) {
                cont.resumeWithException(e.cause ?: e)
            }
        }, ContextCompat.getMainExecutor(context))
    }
