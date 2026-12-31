package au.com.atomicinsights.novarr.app

import java.io.File
import java.io.IOException
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.cancelAndJoin
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.joinAll
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.sync.withPermit
import kotlinx.coroutines.withContext
import okhttp3.Request
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.MangaPages
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.ChapterDownloads
import au.com.atomicinsights.novarr.domain.LocalWriteException
import au.com.atomicinsights.novarr.domain.LowStorage
import au.com.atomicinsights.novarr.domain.localWrite
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.atomicWrite

/**
 * Fetches chapters into the offline store, a few at a time, per series.
 * App-wide so a download keeps going when the user leaves the series page.
 * Text chapters are saved as JSON; manga chapters as their page images
 * (fetched from the pre-signed URLs, without headers) plus the pages index.
 * A chapter that fails for a passing reason is tried again ([ChapterDownloads]).
 *
 * Downloads run in the app's process only. What was asked for is kept on disk
 * (OfflineStore.wantedChapters), so what the process didn't live to finish is
 * continued when the app is next opened ([resume]).
 */
class DownloadManager(private val app: AppModel) {
    data class Progress(val total: Int, val done: Int = 0, val failed: Int = 0) {
        val fraction: Float get() = if (total == 0) 1f else (done + failed).toFloat() / total
    }

    private val _jobs = MutableStateFlow<Map<Int, Progress>>(emptyMap())
    val jobs: StateFlow<Map<Int, Progress>> = _jobs.asStateFlow()

    /** Bumped whenever offline content changes, so screens re-read what's cached. */
    private val _revision = MutableStateFlow(0)
    val revision: StateFlow<Int> = _revision.asStateFlow()

    private val _messages = MutableStateFlow<Map<Int, String>>(emptyMap())
    val messages: StateFlow<Map<Int, String>> = _messages.asStateFlow()

    /** "Download chapters on Wi-Fi only" is on and there is no Wi-Fi: downloads hold until there is (or it is switched off). */
    private val heldForWifi: Flow<Boolean> = combine(app.prefs.wifiOnlyChapters, app.onWifi) { wifiOnly, onWifi -> wifiOnly && !onWifi }
    val waitingForWifi: StateFlow<Boolean> = heldForWifi.stateIn(app.scope, SharingStarted.Eagerly, false)

    private suspend fun awaitWifiIfWanted() {
        heldForWifi.first { !it }
    }

    private val tasks = mutableMapOf<Int, Job>()

    /** Series whose running download was stopped by [cancelAll], not by the reader. */
    private val interrupted = mutableSetOf<Int>()

    /** What [cancelAll] stopped and may still be winding down. */
    private var stopping: List<Job> = emptyList()

    /** Held while chapters are deleted: a download started meanwhile waits, so it can't write into what is being removed. */
    private val deleting = Mutex()

    /** The store whose leftovers were swept since it was opened. */
    private var swept: OfflineStore? = null

    fun start(novelId: Int, chapterIds: List<Int>, manga: Boolean) {
        val session = app.active ?: return
        if (tasks.containsKey(novelId)) return
        _messages.update { it - novelId }
        if (chapterIds.isEmpty()) {
            _messages.update { it + (novelId to "Everything is already on this device.") }
            return
        }
        _jobs.update { it + (novelId to Progress(chapterIds.size)) }
        tasks[novelId] = app.scope.launch {
            val gate = Semaphore(CONCURRENCY)
            val results = mutableMapOf<Int, ChapterDownloads.Fetched>()
            try {
                deleting.withLock { session.store.wantChapters(novelId, chapterIds, manga) }
                coroutineScope {
                    chapterIds.map { id ->
                        async {
                            val result = gate.withPermit {
                                fetch(session.client, session.store, novelId, id, manga)
                            }
                            results[id] = result
                            record(novelId, result == ChapterDownloads.Fetched.SAVED)
                        }
                    }.awaitAll()
                }
                settle(session.store, novelId, chapterIds, ChapterDownloads.End.FINISHED, results)
                finish(novelId, cancelled = false)
            } catch (e: kotlinx.coroutines.CancellationException) {
                val end = if (novelId in interrupted) ChapterDownloads.End.INTERRUPTED else ChapterDownloads.End.CANCELLED
                settle(session.store, novelId, chapterIds, end, results)
                finish(novelId, cancelled = true)
                throw e
            } catch (e: LocalWriteException) {
                // The rest was stopped. What is really on the device is counted there: some may have been saved just then.
                settle(session.store, novelId, chapterIds, ChapterDownloads.End.NOT_STORED, results)
                val wanted = chapterIds.toSet()
                val saved = withContext(NonCancellable) { session.store.cachedChapterIds(novelId).count { it in wanted } }
                finish(novelId, cancelled = false, LowStorage.chaptersMessage(saved, e.outOfSpace))
            }
        }
    }

    /** Remembers what is still wanted of a download that ended, and removes the partial files of the rest. */
    private suspend fun settle(
        store: OfflineStore,
        novelId: Int,
        asked: List<Int>,
        end: ChapterDownloads.End,
        results: Map<Int, ChapterDownloads.Fetched>,
    ) = withContext(NonCancellable) {
        val left = ChapterDownloads.stillWanted(end, asked, results)
        // The files first: on a full device that makes the room to write down the rest.
        store.removePartialChapters(novelId, asked - left.toSet())
        if (end == ChapterDownloads.End.CANCELLED) store.forgetWantedChapters(novelId) else store.settleWantedChapters(novelId, asked, left)
    }

    /**
     * Continues what an earlier run of the app (or a session that ended) left
     * unfinished, and removes partial chapters nothing wants any more. Only
     * with the app on screen; harmless to call again.
     */
    suspend fun resume() {
        val session = app.active ?: return
        if (!inForeground()) return
        stopping.joinAll()
        val wanted = deleting.withLock {
            if (swept !== session.store) {
                session.store.sweepPartialChapters()
                swept = session.store
            }
            session.store.wantedChapters()
        }
        for (series in wanted) {
            if (tasks.containsKey(series.novelId)) continue
            val cached = session.store.cachedChapterIds(series.novelId)
            val ids = series.chapterIds.filter { it !in cached }
            if (app.active !== session) return
            if (ids.isEmpty()) {
                session.store.settleWantedChapters(series.novelId, series.chapterIds, left = emptyList())
            } else {
                start(series.novelId, ids, series.manga)
            }
        }
    }

    /** What came of the chapter; throws a LocalWriteException when this device can't store it. */
    private suspend fun fetch(client: ApiClient, store: OfflineStore, novelId: Int, chapterId: Int, manga: Boolean): ChapterDownloads.Fetched = try {
        val saved = ChapterDownloads.withRetries {
            awaitWifiIfWanted()
            if (manga) {
                // Pages already here are kept, so another attempt carries on where the last one stopped.
                saveManga(client.mangaPages(chapterId), novelId, store)
            } else {
                val chapter = client.chapter(chapterId)
                if (chapter.hasText) store.saveDownloadedChapter(chapter.copy(novelId = if (chapter.novelId == 0) novelId else chapter.novelId))
                chapter.hasText
            }
        }
        if (saved) ChapterDownloads.Fetched.SAVED else ChapterDownloads.Fetched.REFUSED
    } catch (e: Exception) {
        e.rethrowIfCancellation()
        if (e is LocalWriteException) throw e
        ChapterDownloads.failed(e)
    }

    /** Every page image first, then the index that marks the chapter complete. False when a page is missing. */
    suspend fun saveManga(pages: MangaPages, novelId: Int, store: OfflineStore): Boolean {
        if (pages.pages.isEmpty()) return false
        for (page in pages.pages) {
            val target = store.pageFile(novelId, pages.chapter.id, page.page)
            if (target.exists() && target.length() > 0) continue
            awaitWifiIfWanted()
            downloadImage(page.url, target)
        }
        return store.saveMangaIndex(pages, novelId)
    }

    private suspend fun downloadImage(url: String, target: File) = coroutineScope {
        val call = app.imageHttp.newCall(Request.Builder().url(url).build())
        call.timeout().timeout(60, TimeUnit.SECONDS)
        // A cancelled download lets go at once: whoever deletes its files waits for it.
        var answered = false
        val hangUp = launch(start = CoroutineStart.UNDISPATCHED) {
            try {
                awaitCancellation()
            } finally {
                if (!answered) call.cancel()
            }
        }
        try {
            withContext(Dispatchers.IO) {
                call.execute().use { response ->
                    if (!response.isSuccessful) throw ApiError.Http(response.code, null)
                    val bytes = response.body.bytes()
                    ensureActive()
                    localWrite {
                        target.parentFile?.mkdirs()
                        atomicWrite(target, bytes)
                    }
                }
            }
            answered = true
        } catch (e: IOException) {
            // Hung up on, not a network failure.
            currentCoroutineContext().ensureActive()
            throw e
        } finally {
            hangUp.cancel()
        }
    }

    /** The reader's own cancel: the download isn't continued later. */
    fun cancel(novelId: Int) {
        tasks[novelId]?.cancel()
    }

    /** Stops every download because the account or server changes; they carry on once that session is back ([resume]). */
    fun cancelAll() {
        interrupted += tasks.keys
        stopping = tasks.values.toList()
        stopping.forEach { it.cancel() }
    }

    /** Everything saved for [store]'s account goes: running downloads are stopped, and done writing, before it does. */
    suspend fun clearAll(store: OfflineStore) = deleting.withLock {
        val running = tasks.values.toList()
        running.forEach { it.cancel() }
        running.joinAll()
        store.clearAll()
    }

    suspend fun remove(novelId: Int, store: OfflineStore) {
        deleting.withLock {
            tasks[novelId]?.cancelAndJoin()
            store.forgetWantedChapters(novelId)
            store.removeChapters(novelId)
        }
        _messages.update { it - novelId }
        contentChanged()
    }

    fun contentChanged() = _revision.update { it + 1 }

    private fun record(novelId: Int, ok: Boolean) {
        _jobs.update { jobs ->
            val job = jobs[novelId] ?: return@update jobs
            val next = if (ok) job.copy(done = job.done + 1) else job.copy(failed = job.failed + 1)
            // Refresh "available offline" counts as we go, but not on every chapter.
            if (ok && next.done % 25 == 0) contentChanged()
            jobs + (novelId to next)
        }
    }

    private fun finish(novelId: Int, cancelled: Boolean, stopped: String? = null) {
        _jobs.value[novelId]?.let { job ->
            val message = stopped ?: when {
                cancelled -> "Download cancelled after ${job.done} chapters."
                job.failed > 0 -> "Saved ${job.done} chapters; ${job.failed} couldn't be fetched."
                else -> "Saved ${job.done} chapters for offline reading."
            }
            _messages.update { it + (novelId to message) }
        }
        _jobs.update { it - novelId }
        tasks.remove(novelId)
        interrupted.remove(novelId)
        contentChanged()
    }

    private companion object {
        const val CONCURRENCY = 4
    }
}
