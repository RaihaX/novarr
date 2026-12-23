package au.com.atomicinsights.novarr.ui.novel

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlin.math.floor
import android.content.Context
import android.net.Uri
import android.os.SystemClock
import android.provider.DocumentsContract
import java.io.File
import java.io.IOException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.Job
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.api.AudiobookRef
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.LocalFileException
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.SendToKindle
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.Highlight
import au.com.atomicinsights.novarr.api.NovelDetail
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.ChapterList
import au.com.atomicinsights.novarr.domain.EpubDownload
import au.com.atomicinsights.novarr.domain.ResumeRule
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.ui.search.ChapterSearchModel

/** A series page: detail, chapter list, read marks and offline downloads (the iOS NovelModel). */
class NovelViewModel(private val app: AppModel, val novelId: Int) : ViewModel() {
    var detail by mutableStateOf<NovelDetail?>(null)
        private set
    var chapters by mutableStateOf<List<ChapterListItem>>(emptyList())
        private set
    var cachedIds by mutableStateOf<Set<Int>>(emptySet())
        private set
    var failure by mutableStateOf<String?>(null)
        private set
    var loaded by mutableStateOf(false)
        private set
    var fromCache by mutableStateOf(false)
        private set

    /** Loads again when the server answers after a failed fetch. */
    val retry = SavedCopyRetry(app.serverAnswered)

    var refreshing by mutableStateOf(false)
        private set

    /** This series' writes not sent yet, oldest first (the local resume rule). */
    var unsentWrites by mutableStateOf<List<PendingWrite>>(emptyList())
        private set

    /** The newest few highlights here (empty when none, or the server has no highlights API). */
    var highlights by mutableStateOf<List<Highlight>>(emptyList())
        private set
    var hasMoreHighlights by mutableStateOf(false)
        private set
    var chapterSearch by mutableStateOf("")

    /** "Search in the text" is on: the chapter search asks the server for this series' text instead of filtering the list. */
    var searchesText by mutableStateOf(false)
    val textSearch = ChapterSearchModel(app, viewModelScope, novelId)

    /** Audiobook id to its language when not the library's, from the saved Listen list (see [audiobookLanguage]). */
    private var savedAudiobookLanguages by mutableStateOf<Map<Int, String>>(emptyMap())

    init {
        // Seed from the library listing so the header shows at once.
        viewModelScope.launch {
            if (detail == null) app.cached(OfflineStore.Key.novels)?.firstOrNull { it.id == novelId }?.let { detail = NovelDetail(it) }
        }
        viewModelScope.launch {
            savedAudiobookLanguages = app.cached(OfflineStore.Key.audiobooks)?.audiobooks.orEmpty()
                .mapNotNull { book -> book.foreignLanguage?.let { book.id to it } }
                .toMap()
        }
    }

    /**
     * The language badge's name for one of the book's audiobooks: the
     * book's own answer when it carries one, else the Listen list's (the
     * audiobook summaries carry `foreign_language`; a book's audiobooks may not).
     */
    fun audiobookLanguage(ref: AudiobookRef): String? = ref.foreignLanguage ?: savedAudiobookLanguages[ref.id]

    val summary: NovelSummary? get() = detail?.summary
    /** Page images (manga or a comic): the page reader, page downloads, no highlights or ePub. */
    val isPaged: Boolean get() = summary?.isPaged == true
    val isBook: Boolean get() = summary?.isBook == true

    /** The chapters the search finds (all of them without one): the same rule as the reader's chapter list. */
    val visibleChapters: List<ChapterListItem>
        get() = ChapterList.search(chapters, chapterSearch)

    val firstUnread: ChapterListItem?
        get() = chapters.firstOrNull { !it.read && it.downloaded && !it.note } ?: chapters.firstOrNull { !it.read }

    /**
     * Where "Continue" opens: the server's choice plus this device's unsent
     * reading, by the rule every device shares ([ResumeRule]). With nothing
     * unsent, the server's `resume_chapter_id` as is.
     */
    val resumeChapterId: Int?
        get() {
            val server = summary?.resumeChapterId
            return if (unsentWrites.isEmpty()) server else ResumeRule.resolve(chapters, server, unsentWrites)
        }

    /** "Continue reading" rather than "Start reading": something is read or part-read, here or on the server. */
    val hasStarted: Boolean
        get() = ResumeRule.hasStarted(chapters, summary?.chaptersRead ?: 0, unsentWrites)

    val readCount: Int get() = if (chapters.isEmpty()) summary?.chaptersRead ?: 0 else chapters.count { it.read }

    fun load(pull: Boolean = false) = retry.launch(viewModelScope) {
        if (pull) refreshing = true
        if (!loaded) {
            app.cached(OfflineStore.Key.novel(novelId))?.let { detail = it }
            app.cached(OfflineStore.Key.chapters(novelId))?.let { chapters = it }
        }
        refreshCachedIds()
        refreshUnsentWrites()
        val d = async { app.load(OfflineStore.Key.novel(novelId)) { it.novel(novelId) } }
        val c = async { app.load(OfflineStore.Key.chapters(novelId)) { it.chapters(novelId) } }
        val (dr, cr) = d.await() to c.await()
        dr.value?.let { detail = it }
        cr.value?.let { chapters = it }
        fromCache = dr.error != null || cr.error != null
        retry.ended(dr.error ?: cr.error)
        failure = if (detail == null && chapters.isEmpty()) (dr.error ?: cr.error)?.userMessage ?: "Couldn't load this series." else null
        refreshUnsentWrites()
        loaded = true
        refreshing = false
        if (dr.error == null) loadHighlights()
    }

    /** Best effort: a server without highlights simply shows no section. */
    private suspend fun loadHighlights() {
        if (isPaged) return
        val client = app.active?.client ?: return
        runCatching { client.highlights(novelId, 1, HIGHLIGHT_PREVIEW) }.getOrNull()?.let {
            highlights = it.highlights
            hasMoreHighlights = it.hasMore
        }
    }

    suspend fun refreshUnsentWrites() {
        unsentWrites = app.unsentWrites(novelId)
    }

    suspend fun refreshCachedIds() {
        cachedIds = app.active?.store?.cachedChapterIds(novelId).orEmpty()
    }

    // Read state

    fun setRead(chapter: ChapterListItem, read: Boolean) = viewModelScope.launch {
        apply(read) { it.id == chapter.id }
        persistLocalState()
        app.record(WriteKind.SetRead(chapter.id, read), novelId)
        app.active?.store?.updateChapterState(chapter.id, novelId, if (read) 100 else 0, read)
        refreshDetailIfOnline()
    }

    fun bulk(request: BulkReadRequest) = viewModelScope.launch {
        when (request.scope) {
            BulkReadRequest.ALL -> apply(request.read) { true }
            BulkReadRequest.UP_TO, BulkReadRequest.FROM -> {
                val index = chapters.indexOfFirst { it.id == request.anchorId }
                if (index >= 0) {
                    val range = if (request.scope == BulkReadRequest.UP_TO) 0..index else index..chapters.lastIndex
                    val ids = chapters.slice(range).map { it.id }.toSet()
                    apply(request.read) { it.id in ids }
                }
            }
            else -> {
                val ids = request.ids.orEmpty().toSet()
                apply(request.read) { it.id in ids }
            }
        }
        persistLocalState()
        app.record(WriteKind.BulkRead(request), novelId)
        refreshDetailIfOnline()
    }

    private fun apply(read: Boolean, predicate: (ChapterListItem) -> Boolean) {
        chapters = chapters.map { if (predicate(it)) it.copy(read = read, readProgress = if (read) 100 else null) else it }
        // Keep the header counts honest until the server's numbers arrive.
        detail?.let { d ->
            val count = chapters.count { it.read }
            val s = d.summary
            val finished = s.chaptersTotal > 0 && count >= s.chaptersTotal
            detail = d.copy(
                summary = s.copy(
                    chaptersRead = count,
                    readPercent = if (s.chaptersTotal > 0) floor(count * 100.0 / s.chaptersTotal).toInt() else s.readPercent,
                    finished = finished,
                    chaptersNew = if (finished || !read) 0 else s.chaptersNew,
                ),
            )
        }
    }

    private suspend fun persistLocalState() {
        val store = app.active?.store ?: return
        store.save(chapters, OfflineStore.Key.chapters(novelId))
        detail?.let { store.save(it, OfflineStore.Key.novel(novelId)) }
    }

    private suspend fun refreshDetailIfOnline() {
        if (!app.isReachable.value || app.pendingWrites.value > 0) return
        val result = app.load(OfflineStore.Key.novel(novelId)) { it.novel(novelId) }
        if (!result.fromCache) result.value?.let { detail = it }
    }

    // Offline downloads

    fun download(unreadOnly: Boolean) = viewModelScope.launch {
        refreshCachedIds()
        refreshUnsentWrites()
        // The chapter Continue opens is wanted even when it is marked read
        // but not finished (the web reader marks read on open).
        val resume = chapters.firstOrNull { it.id == resumeChapterId }
            ?.takeIf { ResumeRule.isUnfinished(it.read, it.readProgress) }?.id
        val ids = chapters.filter { it.downloaded && it.id !in cachedIds && (!unreadOnly || !it.read || it.id == resume) }.map { it.id }
        app.downloads.start(novelId, ids, manga = isPaged)
    }

    fun removeDownloads() = viewModelScope.launch {
        val store = app.active?.store ?: return@launch
        app.downloads.remove(novelId, store)
        refreshCachedIds()
    }

    // Send to my Kindle / email

    /** The send dialog's state; null when it is closed. */
    var send by mutableStateOf<SendToKindle.UiState?>(null)
        private set
    private var sendJob: Job? = null

    /** POST then poll GET until sent / failed (or [SendToKindle.GIVE_UP_MS]); never queued offline. */
    fun sendToKindle() {
        val session = app.active ?: return
        if (send is SendToKindle.UiState.Running) return
        sendJob?.cancel()
        send = SendToKindle.UiState.Running(null)
        sendJob = viewModelScope.launch {
            val client = session.client
            val started = try {
                client.startSend(novelId).also { app.noteSuccess() }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                app.noteFailure(ApiError.from(e))
                send = SendToKindle.refusal(e, client.baseUrl)
                return@launch
            }
            send = SendToKindle.UiState.Running(started.to)
            val began = SystemClock.elapsedRealtime()
            var state = started
            while (isActive) {
                val elapsed = SystemClock.elapsedRealtime() - began
                // The 202 answer itself may already be the end (a send that was running).
                if (SendToKindle.phase(state) != SendToKindle.Phase.RUNNING || elapsed >= SendToKindle.GIVE_UP_MS) {
                    send = SendToKindle.next(state, elapsed)
                    break
                }
                delay(SendToKindle.POLL_MS)
                state = try {
                    client.sendState(novelId)
                } catch (e: Exception) {
                    e.rethrowIfCancellation()
                    val error = ApiError.from(e)
                    // Offline for a moment: the send goes on on the server; keep asking.
                    if (error.isConnectivity) continue
                    send = SendToKindle.UiState.Failed(Requests.message(error))
                    break
                }
            }
        }
    }

    fun dismissSend() {
        sendJob?.cancel()
        send = null
    }

    // Download ePub

    /** The ePub download's state; null when nothing is going on. */
    var epub by mutableStateOf<EpubDownload.UiState?>(null)
        private set

    /** How much of the file has arrived (0–1); null while its size is unknown. */
    var epubProgress by mutableStateOf<Float?>(null)
        private set
    private var epubJob: Job? = null
    private var epubLink: String? = null
    private var epubName: String? = null

    /** A build was started, or found running, for this download ([EpubDownload.next]). */
    private var epubAsked = false

    fun downloadEpub() {
        if (epub != null) return
        epubAsked = false
        epubLink = null
        epub = EpubDownload.UiState.Checking
        watchEpub()
    }

    /** The server is only asked about a build while the series screen is in front. */
    fun screenShown(shown: Boolean) {
        if (epub != EpubDownload.UiState.Checking && epub != EpubDownload.UiState.Building) return
        if (shown) watchEpub() else epubJob?.cancel()
    }

    /** Asks for the ePub's state, starts a build when one is needed, and asks again until the file is there. */
    private fun watchEpub() {
        epubJob?.cancel()
        val client = app.active?.client ?: return dismissEpub()
        epubJob = viewModelScope.launch {
            val began = SystemClock.elapsedRealtime()
            try {
                while (true) {
                    when (val step = epubStep(client)) {
                        EpubDownload.Step.Download -> {
                            epub = EpubDownload.UiState.Ready(EpubDownload.filename(epubName, summary?.name))
                            return@launch
                        }
                        is EpubDownload.Step.Fail -> {
                            epub = EpubDownload.UiState.Failed(step.message)
                            return@launch
                        }
                        else -> {
                            epubAsked = true
                            epub = EpubDownload.UiState.Building
                        }
                    }
                    delay(EpubDownload.pollDelayMs(SystemClock.elapsedRealtime() - began))
                }
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                app.noteFailure(ApiError.from(e))
                epub = EpubDownload.UiState.Failed(EpubDownload.message(e))
            }
        }
    }

    private suspend fun epubStep(client: ApiClient): EpubDownload.Step {
        var state = try {
            client.epub(novelId).also { app.noteSuccess() }
        } catch (e: ApiError) {
            if (!epubAsked || !EpubDownload.keepWaiting(e)) throw e
            return EpubDownload.Step.Wait
        }
        var step = EpubDownload.next(state, isBook, epubAsked)
        if (step == EpubDownload.Step.Build) {
            // The page may be a saved copy: a book's uploaded file must never be built over, so ask what it is now.
            if (client.novel(novelId).summary.isBook) {
                step = EpubDownload.next(state, isBook = true, asked = false)
            } else {
                state = client.buildEpub(novelId)
                epubAsked = true
                step = EpubDownload.next(state, isBook = false, asked = true)
            }
        }
        epubLink = state.downloadUrl
        epubName = state.filename
        return step
    }

    /** The "save as" picker is opening; [opened] false: the device has none. */
    fun epubPicker(opened: Boolean) {
        epub = if (opened) EpubDownload.UiState.Choosing else EpubDownload.UiState.Failed(EpubDownload.NO_PICKER)
    }

    /**
     * Fetches the file and writes it to the document the reader made ([uri];
     * null: they changed their mind). It is downloaded whole first, so a lost
     * connection leaves no half ePub there.
     */
    fun saveEpub(uri: Uri?, context: Context) {
        val client = app.active?.client
        if (uri == null || client == null) return dismissEpub()
        val resolver = context.contentResolver
        epubProgress = null
        epub = EpubDownload.UiState.Saving
        epubJob?.cancel()
        epubJob = viewModelScope.launch {
            val temp = File(context.cacheDir, "epub-$novelId-${System.nanoTime()}.tmp")
            var writing = false
            var saved = false
            try {
                // Android may have closed the app behind the picker: then the address is asked for again.
                val link = epubLink ?: client.epub(novelId).downloadUrl
                val url = EpubDownload.fileUrl(client.baseUrl, link) ?: throw EpubProblem(EpubDownload.NOT_AN_EPUB)
                client.downloadEpub(url, temp) { done, total -> epubProgress = if (total > 0) (done.toFloat() / total).coerceIn(0f, 1f) else null }
                app.noteSuccess()
                withContext(Dispatchers.IO) {
                    val start = temp.inputStream().use { input -> ByteArray(2).also { input.read(it) } }
                    if (!EpubDownload.looksLikeEpub(start)) throw EpubProblem(EpubDownload.NOT_AN_EPUB)
                    writing = true
                    try {
                        val out = resolver.openOutputStream(uri, "wt") ?: throw IOException("no stream")
                        out.use { o -> temp.inputStream().use { it.copyTo(o) } }
                    } catch (e: IOException) {
                        throw LocalFileException(e)
                    } catch (e: SecurityException) {
                        throw LocalFileException(IOException(e))
                    }
                }
                saved = true
                epub = EpubDownload.UiState.Saved
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                val message = when (e) {
                    is EpubProblem -> e.text
                    is LocalFileException -> EpubDownload.SAVE_FAILED
                    else -> EpubDownload.message(e).also { app.noteFailure(ApiError.from(e)) }
                }
                epub = EpubDownload.UiState.Failed(message)
            } finally {
                withContext(NonCancellable + Dispatchers.IO) {
                    temp.delete()
                    // The empty document the picker made (or a half-written one) goes; a file chosen to be replaced and not touched yet stays.
                    if (!saved) runCatching {
                        val size = if (writing) 0L else resolver.openAssetFileDescriptor(uri, "r")?.use { it.length }
                        if (size == 0L) DocumentsContract.deleteDocument(resolver, uri)
                    }
                }
            }
        }
    }

    private class EpubProblem(val text: String) : Exception(text)

    /** Closes it: a build carries on at the server; a file being saved is given up. */
    fun dismissEpub() {
        epubJob?.cancel()
        epub = null
    }

    companion object {
        const val HIGHLIGHT_PREVIEW = 3
    }
}
