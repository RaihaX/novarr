package au.com.atomicinsights.novarr.store

import android.util.Log
import java.io.File
import java.util.UUID
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.withContext
import kotlinx.coroutines.sync.withLock
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.builtins.ListSerializer
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.AudiobookBookmarks
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.domain.QueuedReply.ForeignRefusals
import au.com.atomicinsights.novarr.domain.WriteOrder

/** A write for the server (read state, or a new highlight or audiobook bookmark), as sent. */
@Serializable
sealed class WriteKind {
    /**
     * POST chapters/{id}/progress: a scroll/page position, and/or "read" when
     * the end was reached. [lookup]: the chapter was opened at a highlight
     * (a look-up), so the server must not make this the series' latest
     * position. Defaults to false, so queues persisted before it decode.
     */
    @Serializable
    @SerialName("progress")
    data class Progress(val chapterId: Int, val progress: Int?, val read: Boolean, val lookup: Boolean = false) : WriteKind()

    /** POST chapters/{id}/read: an explicit mark read / unread. */
    @Serializable
    @SerialName("set_read")
    data class SetRead(val chapterId: Int, val read: Boolean) : WriteKind()

    /** POST chapters/bulk-read: mark all / up to here / from here. */
    @Serializable
    @SerialName("bulk_read")
    data class BulkRead(val request: BulkReadRequest) : WriteKind()

    /**
     * POST highlights: a passage of a chapter (already trimmed and within the
     * server's limits, [Highlights.MAX_LENGTH]) with an optional note.
     */
    @Serializable
    @SerialName("highlight")
    data class CreateHighlight(val chapterId: Int, val excerpt: String, val note: String? = null) : WriteKind()

    /**
     * POST audiobooks/{id}/bookmarks: a whole-book position with an optional
     * note, both as the server will store them ([AudiobookBookmarks.write]).
     * [localId] (negative) names it in the list until the server's id does,
     * [madeAt] is device time. [tried]: a send was started before, so the
     * server may have it already.
     */
    @Serializable
    @SerialName("audiobook_bookmark")
    data class CreateBookmark(
        val localId: Int,
        val audiobookId: Int,
        val positionMs: Long,
        val note: String? = null,
        val madeAt: Long,
        val tried: Boolean = false,
    ) : WriteKind()

    /**
     * Writes that move the series' latest position on the server (bulk
     * marking, marking unread, look-ups, highlights and bookmarks don't): the
     * latest-position contract.
     */
    val movesPosition: Boolean
        get() = when (this) {
            is Progress -> !lookup && (progress != null || read)
            is SetRead -> read
            is BulkRead -> false
            is CreateHighlight, is CreateBookmark -> false
        }

    /** Writes that change read state, so list screens should reload once they are queued. */
    val changesReadState: Boolean
        get() = when (this) {
            is Progress -> read
            is SetRead, is BulkRead -> true
            is CreateHighlight, is CreateBookmark -> false
        }
}

@Serializable
data class PendingWrite(
    val id: String,
    val kind: WriteKind,
    /**
     * Device wall-clock time (ms) when the write was recorded. Only
     * differences against the same clock are sent (`age`), so clock skew
     * between phone and server doesn't matter.
     */
    val recordedAt: Long,
    /** The series this write belongs to (for the latest-position check); never sent. */
    val novelId: Int? = null,
    /**
     * When something other than Novarr first refused this write (a proxy's
     * HTML 403), device time; null: never. Absent in older queue files.
     */
    val foreignRefusalAt: Long? = null,
    /** On how many flushes that has happened; null in older files (then 1 if there is a time). */
    val foreignRefusals: Int? = null,
) {
    /** Milliseconds since this write was recorded, never negative. */
    fun age(now: Long): Long = (now - recordedAt).coerceAtLeast(0)
}

/**
 * Whether [writes] hold an unsent progress or read/unread write for chapter
 * [chapterId] (bulk marking doesn't count): then the local copy of that
 * chapter's state is newer than what the server just returned.
 */
fun hasUnsentChapterWrite(writes: List<PendingWrite>, chapterId: Int): Boolean =
    writes.any {
        when (val kind = it.kind) {
            is WriteKind.Progress -> kind.chapterId == chapterId
            is WriteKind.SetRead -> kind.chapterId == chapterId
            is WriteKind.BulkRead, is WriteKind.CreateHighlight, is WriteKind.CreateBookmark -> false
        }
    }

/** The highlights waiting in [writes] for series [novelId] (shown in the reader until the server has them). */
fun unsentHighlights(writes: List<PendingWrite>, novelId: Int): List<WriteKind.CreateHighlight> =
    writes.filter { it.novelId == novelId }.mapNotNull { it.kind as? WriteKind.CreateHighlight }

/** The bookmarks waiting in [writes] for audiobook [audiobookId], oldest first. */
fun unsentBookmarks(writes: List<PendingWrite>, audiobookId: Int): List<WriteKind.CreateBookmark> =
    writes.mapNotNull { it.kind as? WriteKind.CreateBookmark }.filter { it.audiobookId == audiobookId }

/**
 * A persistent FIFO of read-state writes (and new highlights and audiobook bookmarks). Every write goes through here: it
 * is persisted first, then sent; it leaves the queue only when the server
 * accepted it (or rejected it permanently), so nothing is lost offline and
 * nothing is lost on a 401 either.
 */
class WriteQueue(private val file: File, private val now: () -> Long = System::currentTimeMillis) {
    sealed class FlushOutcome {
        /** Queue emptied. `dropped` counts writes the server rejected permanently. */
        data class Drained(val sent: Int, val dropped: Int) : FlushOutcome()

        /** Stopped at a retryable failure; the remaining writes stay queued. */
        data class Stalled(val sent: Int, val remaining: Int) : FlushOutcome()

        /**
         * Everything that could go went, but something between here and the
         * server refused some writes ([QueuedReply]): they stay queued, with
         * the later ones for the same chapters. The server itself may be
         * perfectly reachable, so this says nothing about that.
         */
        data class Held(val sent: Int, val dropped: Int, val remaining: Int) : FlushOutcome()

        /** The sign-in is gone (401). Nothing is dropped: the writes wait for the next sign-in. */
        data class Unauthenticated(val sent: Int, val remaining: Int) : FlushOutcome()

        /** Another flush was already running. */
        data object Busy : FlushOutcome()
    }

    private val lock = Mutex()
    private val flushing = Mutex()
    private var items: MutableList<PendingWrite> = load()

    suspend fun items(): List<PendingWrite> = lock.withLock { items.toList() }

    suspend fun count(): Int = lock.withLock { items.size }

    /** Waits for a flush that is running, if any. */
    suspend fun awaitIdle() = flushing.withLock { }

    suspend fun enqueue(kind: WriteKind, novelId: Int? = null) = lock.withLock {
        // A newer scroll position supersedes an older unsent one for the same
        // chapter; read flags and explicit read/unread writes are never merged,
        // so their order is kept exactly.
        if (kind is WriteKind.Progress && !kind.read) {
            items.removeAll { it.kind is WriteKind.Progress && !it.kind.read && it.kind.chapterId == kind.chapterId }
        }
        items.add(PendingWrite(UUID.randomUUID().toString(), kind, now(), novelId))
        persist()
    }

    /**
     * Sends queued writes oldest-first, stopping at the first retryable
     * failure (or a 401) so ordering is preserved. A write refused by
     * something other than Novarr stays, and the rest carry on past it
     * except those for the same target ([WriteOrder]).
     */
    suspend fun flush(send: suspend (WriteKind, Long) -> Unit): FlushOutcome {
        // Refused in this flush: tried once each, however many passes it takes.
        val held = mutableSetOf<String>()
        var total = flushOnce(held, send)
        // A write queued while this flush was finishing (after it found the
        // queue empty, before it let go) had its own flush turned away as
        // Busy: without another pass it would wait for the next trigger,
        // which may never come (the reader's last write, a read mark).
        while (WriteOrder.next(items(), held) != null) {
            val (sent, dropped) = when (val done = total) {
                is FlushOutcome.Drained -> done.sent to done.dropped
                is FlushOutcome.Held -> done.sent to done.dropped
                else -> return done
            }
            total = when (val again = flushOnce(held, send)) {
                is FlushOutcome.Drained -> FlushOutcome.Drained(sent + again.sent, dropped + again.dropped)
                is FlushOutcome.Held -> again.copy(sent = sent + again.sent, dropped = dropped + again.dropped)
                is FlushOutcome.Stalled -> return again.copy(sent = again.sent + sent)
                is FlushOutcome.Unauthenticated -> return again.copy(sent = again.sent + sent)
                FlushOutcome.Busy -> return total
            }
        }
        return total
    }

    /** One pass over the queue; the ids of the writes refused by something other than Novarr go into [held]. */
    private suspend fun flushOnce(held: MutableSet<String>, send: suspend (WriteKind, Long) -> Unit): FlushOutcome {
        if (!flushing.tryLock()) return FlushOutcome.Busy
        try {
            var sent = 0
            var dropped = 0
            while (true) {
                currentCoroutineContext().ensureActive()
                val next = lock.withLock { WriteOrder.next(items, held) } ?: break
                try {
                    // One write is sent and removed as a unit: a cancellation
                    // landing between the two would send it again later.
                    withContext(NonCancellable) {
                        noteTried(next)
                        send(next.kind, next.age(now()))
                        remove(next.id)
                    }
                    sent++
                } catch (e: Exception) {
                    e.rethrowIfCancellation()
                    val error = ApiError.from(e)
                    if (error.isUnauthenticated) return FlushOutcome.Unauthenticated(sent, count())
                    if (error.isRetryable) return FlushOutcome.Stalled(sent, count())
                    if (isFinal(error, next)) {
                        dropped++
                        remove(next.id)
                    } else {
                        held += next.id
                    }
                }
            }
            val remaining = count()
            return if (held.isNotEmpty() && remaining > 0) FlushOutcome.Held(sent, dropped, remaining) else FlushOutcome.Drained(sent, dropped)
        } finally {
            flushing.unlock()
        }
    }

    /** Whether [write], refused with [error], will never be accepted; if it is kept, notes this refusal. */
    private suspend fun isFinal(error: ApiError, write: PendingWrite): Boolean {
        val at = now()
        val refusals = QueuedReply.refusedAgain(ForeignRefusals.of(write.foreignRefusalAt, write.foreignRefusals), at)
        if (refusalIsFinal(error, refusals, at)) return true
        lock.withLock {
            items.replaceAll { if (it.id == write.id) it.copy(foreignRefusalAt = refusals.firstAt, foreignRefusals = refusals.count) else it }
            persist()
        }
        return false
    }

    /**
     * Before a bookmark's first send, on disk: if its answer is lost (or the
     * app dies first), the next send knows the server may have it. [write]
     * itself goes out as it was.
     */
    private suspend fun noteTried(write: PendingWrite) {
        val kind = write.kind as? WriteKind.CreateBookmark ?: return
        if (kind.tried) return
        lock.withLock {
            items.replaceAll { if (it.id == write.id) it.copy(kind = kind.copy(tried = true)) else it }
            persist()
        }
    }

    /** Takes an unsent bookmark off the queue (deleted before it was sent); false when it isn't there. */
    suspend fun discardBookmark(localId: Int): Boolean = lock.withLock {
        val removed = items.removeAll { (it.kind as? WriteKind.CreateBookmark)?.localId == localId }
        if (removed) persist()
        removed
    }

    private suspend fun remove(id: String) = lock.withLock {
        items.removeAll { it.id == id }
        persist()
    }

    private fun load(): MutableList<PendingWrite> =
        readOrSetAside(file) { NovarrJson.decodeFromString(SERIALIZER, it).toMutableList() } ?: mutableListOf()

    private fun persist() {
        runCatching {
            file.parentFile?.mkdirs()
            atomicWrite(file, NovarrJson.encodeToString(SERIALIZER, items).toByteArray())
        }
    }

    companion object {
        private val SERIALIZER = ListSerializer(PendingWrite.serializer())
    }
}

/**
 * Whether a queued write that failed with [error] should be given up
 * ([QueuedReply]; [refusals]: by something other than Novarr, with this one
 * if it is one). Both queues decide here.
 */
internal fun refusalIsFinal(error: ApiError, refusals: ForeignRefusals, now: Long): Boolean {
    if (error !is ApiError.Http) return !error.isRetryable
    if (QueuedReply.decide(error.status, error.contentType, refusals, now) != QueuedReply.Decision.DROP) return false
    if (!QueuedReply.isNovarrs(error.contentType)) {
        Log.w("NovarrStore", "Dropped a queued write: refused for a day or more by something other than Novarr (HTTP ${error.status}, ${error.contentType})")
    }
    return true
}

/** Between a file's name and the time it was set aside as unreadable. */
internal const val CORRUPT_SUFFIX = ".corrupt-"
private const val CORRUPT_KEPT = 3

/**
 * [file] decoded, or null when there is none. One that can't be read is moved
 * aside (the newest [CORRUPT_KEPT] are kept) rather than left to be
 * overwritten by the next save: it holds what was never sent.
 */
internal fun <T : Any> readOrSetAside(file: File, now: Long = System.currentTimeMillis(), decode: (String) -> T): T? {
    if (!file.exists()) return null
    return runCatching { decode(file.readText()) }.getOrElse { e ->
        val aside = File(file.parentFile, "${file.name}$CORRUPT_SUFFIX$now")
        val moved = file.renameTo(aside) || runCatching { file.copyTo(aside, overwrite = true) }.isSuccess
        Log.w("NovarrStore", "${file.name} can't be read; ${if (moved) "set aside as ${aside.name}" else "and couldn't be set aside"}", e)
        file.parentFile?.listFiles().orEmpty()
            .filter { it.name.startsWith(file.name + CORRUPT_SUFFIX) }
            .sortedByDescending { it.name.substringAfterLast('-').toLongOrNull() ?: 0 }
            .drop(CORRUPT_KEPT)
            .forEach { it.delete() }
        null
    }
}

/** Write to a temp file then rename, so a crash never leaves half a file. */
internal fun atomicWrite(target: File, bytes: ByteArray) {
    val tmp = File(target.parentFile, ".${target.name}.tmp")
    try {
        tmp.writeBytes(bytes)
    } catch (e: java.io.IOException) {
        // A full disk: the part that did fit would only keep it full.
        tmp.delete()
        throw e
    }
    if (!tmp.renameTo(target)) {
        target.delete()
        if (!tmp.renameTo(target)) {
            tmp.delete()
            throw java.io.IOException("Could not replace ${target.name}")
        }
    }
}
