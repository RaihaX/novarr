package au.com.atomicinsights.novarr.app

import android.content.Context
import android.graphics.Bitmap
import android.os.Build
import android.util.Log
import androidx.glance.appwidget.updateAll
import coil3.SingletonImageLoader
import coil3.request.CachePolicy
import coil3.request.ImageRequest
import coil3.request.allowHardware
import coil3.request.transformations
import coil3.size.Scale
import coil3.toBitmap
import coil3.transform.RoundedCornersTransformation
import java.io.File
import java.util.UUID
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.cancelChildren
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.ContinueNow
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.playback.Artwork
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.atomicWrite
import au.com.atomicinsights.novarr.widget.ContinueWidget

/**
 * Keeps the "Continue" widget and the launcher shortcuts in step with what
 * there is to continue ([ContinueNow]), and opens what they ask for
 * ([au.com.atomicinsights.novarr.ContinueActivity]). What the widget shows is worked out from
 * the files this device already has, never the network, and kept in one small file so a
 * widget drawn by a new process has it at once. That file goes when nobody is signed in.
 */
class ContinueSurfaces(private val context: Context, private val app: AppModel) {
    private val scope = app.scope
    private val refreshing = Mutex()
    private val recording = Mutex()
    private val file = File(context.filesDir, "continue-widget.json")

    /** Bumped when the saved feed or Continue listening was replaced. */
    private val saved = MutableStateFlow(0)

    /** Bumped when the widget has something else to show. */
    private val _revision = MutableStateFlow(0)
    val revision: StateFlow<Int> = _revision.asStateFlow()

    /** The screen a shortcut or the widget asked for; MainNavigation opens it and clears it. */
    sealed interface Screen {
        data class Reader(val novelId: Int, val chapterId: Int, val manga: Boolean) : Screen
        data class Player(val audiobookId: Int) : Screen
    }

    private val _openScreen = MutableStateFlow<Screen?>(null)
    val openScreen: StateFlow<Screen?> = _openScreen.asStateFlow()
    private var opening: Job? = null

    init {
        scope.launch {
            app.session.collect { session ->
                // Another account, or signed out: what was asked for under the last one is dropped.
                if (session !is Session.Active) _openScreen.value = null
                if (session !is Session.Starting) launch { refresh() }
            }
        }
        scope.launch {
            // Reading and playback record every few seconds: once they pause for a moment is enough.
            combine(app.queueRevision, app.listening.placeRevision, saved) { a, b, c -> Triple(a, b, c) }.drop(1).collectLatest {
                delay(SETTLE_MS)
                launch { refresh() }
            }
        }
    }

    // What there is to continue

    /** AppModel.load saved an answer. */
    fun noteSaved(key: OfflineStore.Key<*>) {
        if (key.path == OfflineStore.Key.home.path || key.path == OfflineStore.Key.continueListening.path) saved.update { it + 1 }
    }

    /** Remembers a reading write until the next Home feed has it: once sent, it is in no other file here. */
    suspend fun noteReading(store: OfflineStore, kind: WriteKind, novelId: Int?) {
        if (novelId == null || kind is WriteKind.CreateHighlight) return
        val write = PendingWrite(UUID.randomUUID().toString(), kind, System.currentTimeMillis(), novelId)
        recording.withLock {
            val kept = recentReading(store).filterNot { it.kind.isPositionOf(kind) }
            store.save((kept + write).takeLast(MAX_RECENT), OfflineStore.Key.recentReading)
        }
    }

    /** A newer position replaces an older one of the same chapter, as in the write queue. */
    private fun WriteKind.isPositionOf(newer: WriteKind): Boolean =
        this is WriteKind.Progress && !read && newer is WriteKind.Progress && !newer.read && newer.chapterId == chapterId

    private suspend fun recentReading(store: OfflineStore): List<PendingWrite> {
        val feedAt = store.savedAt(OfflineStore.Key.home)
        return store.load(OfflineStore.Key.recentReading).orEmpty().filter { ContinueNow.isSince(it.recordedAt, feedAt) }
    }

    /**
     * Works out what there is to continue and shows it. [redraw]: draw the
     * widget again even if it says the same (its cover may be on the device by now).
     */
    suspend fun refresh(redraw: Boolean = false) = refreshing.withLock {
        try {
            val choice = when (val session = app.session.value) {
                Session.Starting -> return@withLock
                is Session.Active -> choose(session)?.takeIf { app.active?.id == session.id } ?: return@withLock
                else -> ContinueNow.Choice()
            }
            val changed = withContext(Dispatchers.IO) { store(choice.latest) }
            withContext(Dispatchers.IO) { ContinueShortcuts.publish(context, choice) }
            if (changed || redraw) {
                _revision.update { it + 1 }
                ContinueWidget().updateAll(context)
            }
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            Log.w(TAG, "Couldn't refresh the widget and shortcuts", e)
        }
    }

    /** Null when that can't be told now (the session is ending). */
    private suspend fun choose(session: Session.Active): ContinueNow.Choice? = withContext(Dispatchers.Default) {
        val store = session.store
        // This account's own listening places first, or the saved list would win over them.
        if (!app.listening.awaitRestored(session.id)) return@withContext null
        val writes = (recentReading(store) + session.queue.items()).sortedBy { it.recordedAt }
        val feed = store.load(OfflineStore.Key.home)?.continueReading.orEmpty()
        val series = ContinueNow.touched(writes).take(MAX_SERIES).associateWith { id ->
            val summary = feed.firstOrNull { it.novel.id == id }?.novel ?: knownSeries(store, id)
            ContinueNow.Series(summary, store.load(OfflineStore.Key.chapters(id)))
        }
        if (!app.audiobooksOffered.value) return@withContext ContinueNow.choose(feed, writes, series)
        val listening = store.load(OfflineStore.Key.continueListening).orEmpty()
        val places = app.listening.localPlaces()
        val audiobooks = places.map { it.record }.filter { place -> !place.finished && listening.none { it.id == place.audiobookId } }
            .sortedByDescending { it.recordedAt }.take(MAX_SERIES)
            .mapNotNull { store.load(OfflineStore.Key.audiobook(it.audiobookId))?.summary }
            .associateBy { it.id }
        ContinueNow.choose(feed, writes, series, listening, store.savedAt(OfflineStore.Key.continueListening), places, audiobooks)
    }

    /** A series as this device last saw it; null when it has never seen it. */
    private suspend fun knownSeries(store: OfflineStore, id: Int): NovelSummary? =
        store.load(OfflineStore.Key.home)?.continueReading?.firstOrNull { it.novel.id == id }?.novel
            ?: store.load(OfflineStore.Key.novel(id))?.summary
            ?: store.load(OfflineStore.Key.novels)?.firstOrNull { it.id == id }

    // What the widget draws

    /** Everything one drawing of the widget needs. */
    data class Face(val card: ContinueNow.Card?, val cover: Bitmap?, val eink: Boolean)

    suspend fun face(): Face {
        val card = withContext(Dispatchers.IO) { stored() }
        return Face(card, card?.coverUrl?.let { cover(it) }, Eink.resolve(app.prefs.einkMode.first(), Build.MANUFACTURER, Build.BRAND))
    }

    /** True when [card] is another one than before. */
    private fun store(card: ContinueNow.Card?): Boolean {
        if (card == stored()) return false
        if (card == null) return file.delete()
        atomicWrite(file, NovarrJson.encodeToString(ContinueNow.Card.serializer(), card).toByteArray())
        return true
    }

    private fun stored(): ContinueNow.Card? =
        if (!file.isFile) null else runCatching { NovarrJson.decodeFromString(ContinueNow.Card.serializer(), file.readText()) }.getOrNull()

    /** The cover if it is on this device (seen in the app, or the player's copy); null otherwise, never fetched. */
    private suspend fun cover(url: String): Bitmap? = try {
        val copy = withContext(Dispatchers.IO) { Artwork.saved(context, url) }
        load(url) ?: copy?.let { load(it) }
    } catch (e: Exception) {
        e.rethrowIfCancellation()
        null
    }

    private suspend fun load(data: Any): Bitmap? = SingletonImageLoader.get(context).execute(
        ImageRequest.Builder(context)
            .data(data)
            .networkCachePolicy(CachePolicy.DISABLED)
            // Small enough to be sent to the launcher, which can't take a hardware bitmap.
            .size(COVER_WIDTH, COVER_HEIGHT)
            .scale(Scale.FILL)
            .allowHardware(false)
            .transformations(RoundedCornersTransformation(COVER_CORNER))
            .build(),
    ).image?.toBitmap()

    // Opening

    /**
     * A shortcut or the widget was tapped, and the app is being opened:
     * [target] is shown over Home, playing if [play]. Signed out, or when this
     * device doesn't know it or the server no longer has it, the app just opens.
     */
    fun open(target: ContinueNow.Target, play: Boolean) {
        opening?.cancel()
        opening = scope.launch {
            val session = app.session.first { it !is Session.Starting } as? Session.Active ?: return@launch
            val screen = when (target) {
                is ContinueNow.Target.Reading -> reader(session, target)
                is ContinueNow.Target.Listening -> player(session, target.audiobookId, play)
            }
            if (screen != null && app.active?.id == session.id) _openScreen.value = screen
        }
    }

    fun screenOpened() {
        _openScreen.value = null
    }

    private suspend fun reader(session: Session.Active, target: ContinueNow.Target.Reading): Screen? {
        val series = knownSeries(session.store, target.novelId) ?: return null
        // A chapter kept on this device opens whatever the server says.
        if (!session.store.hasChapter(target.chapterId, target.novelId) &&
            gone({ session.client.novel(target.novelId) }, { session.client.chapter(target.chapterId) })
        ) return null
        return Screen.Reader(target.novelId, target.chapterId, series.isPaged)
    }

    private suspend fun player(session: Session.Active, id: Int, play: Boolean): Screen? {
        if (!app.audiobooksOffered.value || !app.listening.awaitRestored(session.id)) return null
        val listening = app.listening
        if (listening.nowPlaying.value?.playing != true || listening.nowPlaying.value?.id != id) {
            if (session.store.audiobookFiles(id).isEmpty() && gone({ session.client.audiobook(id) })) return null
            if (app.active?.id != session.id) return null
            listening.lastError.value = null
            listening.open(id, play)
            // The player's screen opens it too, paused: only once it is loaded does that leave it playing.
            withTimeoutOrNull(LOAD_WAIT_MS) {
                combine(listening.nowPlaying, listening.lastError) { now, error -> now?.id == id || error != null }.first { it }
            }
        }
        return Screen.Player(id)
    }

    /**
     * Whether the server says one of [requests] is for something it no longer
     * has. No answer in time is not that: the screen itself says what is wrong.
     * If it is, Home and Continue listening are fetched, so it isn't offered again.
     */
    private suspend fun gone(vararg requests: suspend () -> Any): Boolean {
        var gone = false
        withTimeoutOrNull(GONE_WAIT_MS) {
            coroutineScope {
                val asking = this
                requests.forEach { request ->
                    launch {
                        try {
                            request()
                        } catch (e: Exception) {
                            e.rethrowIfCancellation()
                            if ((ApiError.from(e) as? ApiError.Http)?.status != 404) return@launch
                            gone = true
                            asking.coroutineContext.cancelChildren()
                        }
                    }
                }
            }
        }
        if (gone) scope.launch {
            app.load(OfflineStore.Key.home) { it.home() }
            if (app.audiobooksOffered.value) app.load(OfflineStore.Key.continueListening) { it.continueListening() }
        }
        return gone
    }

    private companion object {
        const val TAG = "NovarrContinue"
        const val SETTLE_MS = 2_000L
        const val GONE_WAIT_MS = 3_000L

        /** Longer than an audiobook's request can take. */
        const val LOAD_WAIT_MS = 90_000L

        /** Reading writes kept until the next feed. */
        const val MAX_RECENT = 200

        /** How many series (and audiobooks) used since the last answer are looked at. */
        const val MAX_SERIES = 5
        const val COVER_WIDTH = 200
        const val COVER_HEIGHT = 300
        const val COVER_CORNER = 12f
    }
}
