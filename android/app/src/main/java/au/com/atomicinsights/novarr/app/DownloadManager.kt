package au.com.atomicinsights.novarr.app

import java.io.File
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.coroutineScope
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
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Semaphore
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
            try {
                coroutineScope {
                    chapterIds.map { id ->
                        async {
                            val ok = gate.withPermit {
                                fetch(session.client, session.store, novelId, id, manga)
                            }
                            record(novelId, ok)
                        }
                    }.awaitAll()
                }
                finish(novelId, cancelled = false)
            } catch (e: kotlinx.coroutines.CancellationException) {
                finish(novelId, cancelled = true)
                throw e
            } catch (e: LocalWriteException) {
                // The rest was stopped. What is really on the device is counted there: some may have been saved just then.
                val wanted = chapterIds.toSet()
                val saved = withContext(NonCancellable) { session.store.cachedChapterIds(novelId).count { it in wanted } }
                finish(novelId, cancelled = false, LowStorage.chaptersMessage(saved, e.outOfSpace))
            }
        }
    }

    /** False when the chapter couldn't be fetched; throws a LocalWriteException when this device can't store it. */
    private suspend fun fetch(client: ApiClient, store: OfflineStore, novelId: Int, chapterId: Int, manga: Boolean): Boolean = try {
        ChapterDownloads.withRetries {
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
    } catch (e: Exception) {
        e.rethrowIfCancellation()
        if (e is LocalWriteException) throw e
        false
    }

    /** Every page image first, then the index that marks the chapter complete. */
    suspend fun saveManga(pages: MangaPages, novelId: Int, store: OfflineStore): Boolean {
        if (pages.pages.isEmpty()) return false
        for (page in pages.pages) {
            val target = store.pageFile(novelId, pages.chapter.id, page.page)
            if (target.exists() && target.length() > 0) continue
            awaitWifiIfWanted()
            downloadImage(page.url, target)
        }
        store.saveMangaIndex(pages, novelId)
        return true
    }

    private suspend fun downloadImage(url: String, target: File) = withContext(Dispatchers.IO) {
        val call = app.imageHttp.newCall(Request.Builder().url(url).build())
        call.timeout().timeout(60, TimeUnit.SECONDS)
        call.execute().use { response ->
            if (!response.isSuccessful) throw ApiError.Http(response.code, null)
            ensureActive()
            val bytes = response.body.bytes()
            localWrite {
                target.parentFile?.mkdirs()
                atomicWrite(target, bytes)
            }
        }
    }

    fun cancel(novelId: Int) {
        tasks[novelId]?.cancel()
    }

    /** Stops every download, e.g. when the account or server changes. */
    fun cancelAll() {
        tasks.values.forEach { it.cancel() }
    }

    suspend fun remove(novelId: Int, store: OfflineStore) {
        cancel(novelId)
        store.removeChapters(novelId)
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
        contentChanged()
    }

    private companion object {
        const val CONCURRENCY = 4
    }
}
