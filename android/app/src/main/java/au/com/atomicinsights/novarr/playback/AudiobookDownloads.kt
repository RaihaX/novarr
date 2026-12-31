package au.com.atomicinsights.novarr.playback

import android.app.Notification
import android.content.Context
import android.content.pm.ServiceInfo
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingWorkPolicy
import androidx.work.ForegroundInfo
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkInfo
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.await
import androidx.work.workDataOf
import java.io.File
import java.io.FileOutputStream
import java.io.IOException
import java.util.UUID
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeoutOrNull
import okhttp3.Request
import au.com.atomicinsights.novarr.NovarrApplication
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookPart
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.Notifications
import au.com.atomicinsights.novarr.app.Session
import au.com.atomicinsights.novarr.domain.LocalWriteException
import au.com.atomicinsights.novarr.domain.LowStorage
import au.com.atomicinsights.novarr.domain.localWrite
import au.com.atomicinsights.novarr.store.OfflineStore

/** An audiobook's download, as the UI shows it. */
sealed interface AudiobookDownloadState {
    data object None : AudiobookDownloadState

    /** Queued: waiting for a network ([wifiOnly]: for Wi-Fi) or for its turn. */
    data class Waiting(val wifiOnly: Boolean) : AudiobookDownloadState
    data class Running(val done: Long, val total: Long) : AudiobookDownloadState {
        val fraction: Float get() = if (total <= 0) 0f else (done.toFloat() / total).coerceIn(0f, 1f)
    }
    data class Done(val bytes: Long) : AudiobookDownloadState
    data class Failed(val message: String) : AudiobookDownloadState
}

/**
 * "Download for offline" for audiobooks: one WorkManager job per audiobook
 * (and account), with a foreground notification, resumable (partial files
 * are kept and continued with a Range request), optionally only on Wi-Fi.
 * Once it is cancelled or has failed for good, its partial files go.
 * Files go to the session's offline store; the player uses them when every
 * part is there.
 */
class AudiobookDownloads(private val context: Context, private val app: AppModel) {
    private val work get() = WorkManager.getInstance(context)

    /** Held to start a download, or to stop one and delete its files, so a new one never loses files to an old one's clean-up. */
    private val files = Mutex()

    private fun name(session: Session.Active, id: Int) = "${sessionTag(session)}-$id"
    private fun sessionTag(session: Session.Active) = "audiobook-download-${Integer.toHexString(session.id.hashCode())}"

    fun start(id: Int, title: String) {
        val session = app.active ?: return
        app.scope.launch {
            val wifiOnly = app.prefs.listeningNow().wifiOnlyDownloads
            val request = OneTimeWorkRequestBuilder<AudiobookDownloadWorker>()
                .setConstraints(Constraints.Builder().setRequiredNetworkType(if (wifiOnly) NetworkType.UNMETERED else NetworkType.CONNECTED).build())
                .setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS)
                .setInputData(workDataOf(KEY_ID to id, KEY_SESSION to session.id, KEY_TITLE to title, KEY_WIFI to wifiOnly))
                .addTag(TAG)
                .addTag(sessionTag(session))
                .build()
            files.withLock {
                quietly { work.enqueueUniqueWork(name(session, id), ExistingWorkPolicy.KEEP, request).await() }
            }
        }
    }

    /** Stops the download and deletes what it had so far. */
    fun cancel(id: Int) {
        val session = app.active ?: return
        app.scope.launch {
            files.withLock {
                quietly {
                    work.cancelUniqueWork(name(session, id)).await()
                    session.store.removeUnfinishedAudiobook(id)
                }
            }
        }
    }

    /**
     * [worker]'s download of [id] was cancelled (from its notification, which
     * doesn't come by [cancel]) or failed for good: its partial files go,
     * unless it was started again meanwhile.
     */
    internal suspend fun discard(session: Session.Active, id: Int, worker: UUID) = files.withLock {
        quietly {
            val others = work.getWorkInfosForUniqueWorkFlow(name(session, id)).first().filter { it.id != worker }
            if (others.all { it.state.isFinished }) session.store.removeUnfinishedAudiobook(id)
        }
    }

    /**
     * Deletes the files of downloads that no longer exist (cancelled or
     * failed in an earlier version, or while the app was being closed). One
     * running, waiting or to be tried again keeps its files.
     */
    suspend fun sweep() {
        val session = app.active ?: return
        files.withLock {
            quietly {
                // The owner's folder can be shared by two sessions (sign-in switched on since): leave it while another one's download is about.
                val foreign = work.getWorkInfosByTagFlow(TAG).first().any { !it.state.isFinished && sessionTag(session) !in it.tags }
                if (foreign) return@quietly
                for (id in session.store.unfinishedAudiobookIds()) {
                    val infos = work.getWorkInfosForUniqueWorkFlow(name(session, id)).first()
                    if (infos.all { it.state.isFinished }) session.store.removeUnfinishedAudiobook(id)
                }
            }
        }
    }

    /** WorkManager's own failures are not worth a crash. */
    private suspend fun quietly(block: suspend () -> Unit) {
        runCatching { block() }.onFailure { it.rethrowIfCancellation() }
    }

    /** Cancels a running download and deletes the files (partial ones too). */
    suspend fun remove(id: Int) {
        val session = app.active ?: return
        files.withLock {
            quietly { work.cancelUniqueWork(name(session, id)).await() }
            session.store.removeAudiobookDownload(id)
        }
        app.listening.downloadsChanged(id)
    }

    /**
     * Cancels every download of this account, waiting or running, before its
     * folder is cleared. By tag, and by name for those started by an app
     * version without the tag (once running, they have a folder).
     */
    suspend fun cancelAll() {
        val session = app.active ?: return
        runCatching {
            work.cancelAllWorkByTag(sessionTag(session)).await()
            session.store.audiobookFolderIds().forEach { work.cancelUniqueWork(name(session, it)).await() }
        }.onFailure { it.rethrowIfCancellation() }
    }

    /** The state of [id]'s download for the current session. */
    fun state(id: Int): Flow<AudiobookDownloadState> {
        val session = app.active ?: return kotlinx.coroutines.flow.flowOf(AudiobookDownloadState.None)
        return combine(work.getWorkInfosForUniqueWorkFlow(name(session, id)), app.listening.downloadsRevision) { infos, _ -> infos }
            .map { infos ->
                val info = infos.firstOrNull()
                val done = session.store.audiobookDownload(id)
                when {
                    info?.state == WorkInfo.State.RUNNING -> {
                        val progress = info.progress
                        AudiobookDownloadState.Running(progress.getLong(KEY_DONE, 0), progress.getLong(KEY_TOTAL, 0))
                    }
                    info?.state == WorkInfo.State.ENQUEUED || info?.state == WorkInfo.State.BLOCKED ->
                        AudiobookDownloadState.Waiting(isWifiOnly(info))
                    done != null -> AudiobookDownloadState.Done(OfflineStore.sizeOf(session.store.audiobookFilesDir(id)))
                    info?.state == WorkInfo.State.FAILED ->
                        AudiobookDownloadState.Failed(info.outputData.getString(KEY_MESSAGE) ?: "The download failed.")
                    else -> AudiobookDownloadState.None
                }
            }
    }

    private fun isWifiOnly(info: WorkInfo): Boolean = info.constraints.requiredNetworkType == NetworkType.UNMETERED

    companion object {
        const val TAG = "audiobook-download"
        const val KEY_ID = "id"
        const val KEY_SESSION = "session"
        const val KEY_TITLE = "title"
        const val KEY_WIFI = "wifiOnly"
        const val KEY_DONE = "done"
        const val KEY_TOTAL = "total"
        const val KEY_MESSAGE = "message"

        /** A file name for a part, by its type (players sniff the content anyway). */
        fun fileName(part: AudiobookPart): String = "part-%03d.%s".format(part.index, extension(part.mime))

        fun extension(mime: String?): String = when (mime?.lowercase()?.substringBefore(';')?.trim()) {
            "audio/mpeg", "audio/mp3" -> "mp3"
            "audio/mp4", "audio/m4a", "audio/x-m4a" -> "m4a"
            "audio/x-m4b", "audio/m4b" -> "m4b"
            "video/mp4" -> "mp4"
            "audio/aac", "audio/aacp" -> "aac"
            "audio/ogg", "application/ogg" -> "ogg"
            "audio/opus" -> "opus"
            "audio/flac", "audio/x-flac" -> "flac"
            else -> "audio"
        }
    }
}

/** Downloads one audiobook's parts into the offline store; [AudiobookDownloads] schedules it. */
class AudiobookDownloadWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    private val app: AppModel get() = (applicationContext as NovarrApplication).model
    private val id get() = inputData.getInt(AudiobookDownloads.KEY_ID, 0)
    private val title get() = inputData.getString(AudiobookDownloads.KEY_TITLE) ?: "Audiobook"

    override suspend fun doWork(): Result {
        if (id <= 0) return Result.failure()
        // Started in the background: the app model may still be reading its saved session.
        val session = withTimeoutOrNull(20_000) {
            withContext(Dispatchers.Main) { app.session.first { it !is Session.Starting } }
        } as? Session.Active ?: return if (runAttemptCount < MAX_ATTEMPTS) Result.retry() else fail("Not signed in.")
        // Another account or server since: this download isn't theirs.
        if (session.id != inputData.getString(AudiobookDownloads.KEY_SESSION)) return fail("Signed in as someone else.")
        return try {
            download(session)
        } catch (e: CancellationException) {
            withContext(NonCancellable) { if (wasCancelled()) app.audiobookDownloads.discard(session, id, getId()) }
            throw e
        }
    }

    /**
     * Whether this stopped worker was cancelled, rather than stopped by the
     * system to run again later (no network, no Wi-Fi). WorkManager may stop
     * it a moment before it says which.
     */
    private suspend fun wasCancelled(): Boolean {
        val info = withTimeoutOrNull(5_000) {
            WorkManager.getInstance(applicationContext).getWorkInfoByIdFlow(getId()).first { it?.state != WorkInfo.State.RUNNING }
        }
        return info?.state == WorkInfo.State.CANCELLED
    }

    private suspend fun download(session: Session.Active): Result {
        runCatching { setForeground(foregroundInfo(0, 0)) }
        val detail = try {
            session.client.audiobook(id)
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            return if (error.isRetryable && runAttemptCount < MAX_ATTEMPTS) Result.retry() else giveUp(session, error.userMessage)
        }
        session.store.save(detail, OfflineStore.Key.audiobook(id))
        val parts = detail.parts
        if (parts.isEmpty()) return giveUp(session, "This audiobook has no audio files.")
        val dir = session.store.audiobookFilesDir(id).apply { mkdirs() }
        val total = parts.sumOf { it.sizeBytes }
        val missing = withContext(Dispatchers.IO) { parts.sumOf { missingBytes(it, File(dir, AudiobookDownloads.fileName(it))) } }
        if (missing > 0 && LowStorage.lacksRoom(dir.usableSpace, missing)) return giveUp(session, LowStorage.audiobookMessage(full = true))
        var done = 0L
        val files = mutableMapOf<Int, String>()
        for (part in parts) {
            val name = AudiobookDownloads.fileName(part)
            val target = File(dir, name)
            try {
                if (!isComplete(part, target)) {
                    download(part, target, session) { written -> report(done + written, total) }
                }
            } catch (e: Exception) {
                if (e is CancellationException) throw e
                // This device couldn't store it: nothing to do with the server, and a retry would only fail again.
                if (e is LocalWriteException) return giveUp(session, LowStorage.audiobookMessage(e.outOfSpace))
                val error = ApiError.from(e)
                // Partial files stay: the next attempt continues where this one stopped.
                return if ((error.isRetryable || e is IOException) && runAttemptCount < MAX_ATTEMPTS) Result.retry() else giveUp(session, error.userMessage)
            }
            files[part.index] = name
            done += target.length()
            report(done, total)
        }
        // Cancelled meanwhile (removed, or the cache cleared): not marked as downloaded.
        currentCoroutineContext().ensureActive()
        try {
            session.store.saveAudiobookDownload(OfflineStore.AudiobookDownload(id, detail.summary.title, files, done))
        } catch (e: LocalWriteException) {
            return giveUp(session, LowStorage.audiobookMessage(e.outOfSpace))
        }
        withContext(Dispatchers.Main) { app.listening.downloadsChanged(id) }
        return Result.success()
    }

    private fun isComplete(part: AudiobookPart, target: File) = target.isFile && (part.sizeBytes <= 0 || target.length() == part.sizeBytes)

    /** What is still to be downloaded of [part], less its partial file (0 when its size isn't known). */
    private fun missingBytes(part: AudiobookPart, target: File): Long =
        if (isComplete(part, target)) 0 else (part.sizeBytes - partialFile(target).length()).coerceAtLeast(0)

    private fun partialFile(target: File) = File(target.parentFile, target.name + ".partial")

    private var lastReport = 0L

    private suspend fun report(done: Long, total: Long) {
        val now = System.currentTimeMillis()
        if (now - lastReport < 750 && done < total) return
        lastReport = now
        setProgress(workDataOf(AudiobookDownloads.KEY_DONE to done, AudiobookDownloads.KEY_TOTAL to total))
        runCatching { setForeground(foregroundInfo(done, total)) }
    }

    /** One part into [target] via a `.partial` file, continuing a partial one with a Range request. */
    private suspend fun download(part: AudiobookPart, target: File, session: Session.Active, onBytes: suspend (Long) -> Unit) = withContext(Dispatchers.IO) {
        val partial = partialFile(target)
        val have = if (partial.isFile) partial.length() else 0L
        val builder = Request.Builder().url(part.url)
        AudioDataSource.headersFor(part.url, session.server, session.client.token, session.client.device?.headers.orEmpty())
            .forEach { (k, v) -> builder.header(k, v) }
        if (have > 0) builder.header("Range", "bytes=$have-")
        val call = app.audioHttp.newCall(builder.build())
        call.execute().use { response ->
            val append = response.code == 206 && have > 0
            when {
                response.code == 416 && have > 0 && (part.sizeBytes <= 0 || have >= part.sizeBytes) -> Unit
                response.code == 416 -> {
                    partial.delete()
                    throw IOException("Range not satisfiable")
                }
                !response.isSuccessful -> throw ApiError.Http(response.code, null)
                else -> {
                    var written = if (append) have else 0L
                    localWrite { FileOutputStream(partial, append) }.use { out ->
                        val source = response.body.byteStream()
                        val buffer = ByteArray(64 * 1024)
                        while (true) {
                            ensureActive()
                            val read = source.read(buffer)
                            if (read < 0) break
                            localWrite { out.write(buffer, 0, read) }
                            written += read
                            onBytes(written)
                        }
                    }
                }
            }
        }
        if (part.sizeBytes > 0 && partial.length() != part.sizeBytes) throw IOException("Incomplete download")
        target.delete()
        if (!partial.renameTo(target)) throw LocalWriteException(IOException("Couldn't save the download"))
    }

    /** Failed for good: the partial files would only take up space no screen shows. */
    private suspend fun giveUp(session: Session.Active, message: String): Result {
        app.audiobookDownloads.discard(session, id, getId())
        return fail(message)
    }

    private fun fail(message: String): Result = Result.failure(workDataOf(AudiobookDownloads.KEY_MESSAGE to message))

    override suspend fun getForegroundInfo(): ForegroundInfo = foregroundInfo(0, 0)

    private fun foregroundInfo(done: Long, total: Long): ForegroundInfo {
        val notification = notification(done, total)
        val notificationId = Notifications.AUDIOBOOK_DOWNLOAD_BASE_ID + id
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            ForegroundInfo(notificationId, notification, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC)
        } else {
            ForegroundInfo(notificationId, notification)
        }
    }

    private fun notification(done: Long, total: Long): Notification {
        val percent = if (total > 0) ((done * 100) / total).toInt().coerceIn(0, 100) else 0
        return NotificationCompat.Builder(applicationContext, Notifications.NotifyChannel.DOWNLOADS.id)
            .setSmallIcon(R.drawable.ic_notification)
            .setContentTitle("Downloading $title")
            .setContentText(if (total > 0) "$percent%" else "Starting…")
            .setProgress(100, percent, total <= 0)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setSilent(true)
            .addAction(0, "Cancel", WorkManager.getInstance(applicationContext).createCancelPendingIntent(getId()))
            .build()
    }

    private companion object {
        const val MAX_ATTEMPTS = 8
    }
}
