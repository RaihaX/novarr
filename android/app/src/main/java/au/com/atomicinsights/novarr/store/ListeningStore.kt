package au.com.atomicinsights.novarr.store

import java.io.File
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.PlaceChecks
import au.com.atomicinsights.novarr.domain.PlayedTime
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.domain.QueuedReply.ForeignRefusals

/**
 * This device's listening state for one (server, user), in one small JSON
 * file next to the write queue: the latest position per audiobook (sent or
 * not), which of them still have to be sent, and the audiobook last played
 * (restored after the process was killed).
 *
 * Progress is absolute (a whole-book position), so only an audiobook's
 * newest position matters: a new one replaces an older unsent one, and an
 * older one never replaces a newer one (last write wins by recorded time).
 *
 * It also keeps the real time played per audiobook that the server has not
 * acknowledged yet ([PlayedTime]): each record carries its audiobook's total
 * at that moment, and an acknowledged send takes off what it carried, so
 * listening done offline arrives in full however many records were replaced.
 */
class ListeningStore(private val file: File, private val now: () -> Long = System::currentTimeMillis) {
    @Serializable
    data class Entry(
        val record: ListeningRecord,
        val pending: Boolean,
        /** When something other than Novarr first refused [record], device time; null: never (absent in older files). */
        val foreignRefusalAt: Long? = null,
        /** On how many flushes that has happened; null in older files (then 1 if there is a time). */
        val foreignRefusals: Int? = null,
    )

    @Serializable
    data class Snapshot(
        val entries: List<Entry> = emptyList(),
        val lastAudiobookId: Int? = null,
        /** Unacknowledged played ms per audiobook id (absent in files written before it existed). */
        val played: Map<Int, Long> = emptyMap(),
    )

    sealed class FlushOutcome {
        data class Drained(val sent: Int, val dropped: Int) : FlushOutcome()
        data class Stalled(val sent: Int, val remaining: Int) : FlushOutcome()
        data class Unauthenticated(val sent: Int, val remaining: Int) : FlushOutcome()
        data object Busy : FlushOutcome()

        /**
         * Whether to try again by itself, with [remaining] positions still
         * unsent; null: another flush is running, and its outcome decides.
         */
        fun needsRetry(remaining: Int): Boolean? = when (this) {
            is Stalled -> true
            // Recorded while the last one was on its way: its own flush was turned away as Busy.
            is Drained -> remaining > 0
            // Nothing goes through until the next sign-in.
            is Unauthenticated -> false
            Busy -> null
        }
    }

    private val lock = Mutex()
    private val flushing = Mutex()
    private var state: Snapshot = load()

    /**
     * Records a position to send, after adding [played] (newly measured ms
     * per audiobook) to the unacknowledged totals; the record carries its
     * audiobook's total (whatever [ListeningRecord.playedMs] it came with is
     * replaced). False when a newer one was already recorded (it is kept; the
     * played time is still added, and goes with the next write).
     */
    suspend fun record(record: ListeningRecord, played: Map<Int, Long> = emptyMap()): Boolean = lock.withLock { recordLocked(record, played) }

    /**
     * Records a mark (unread, finished, or Undo's way back): [audiobookId]
     * at [target], recorded at [nowMs] or just after this device's newest
     * record of it ([AudiobookMarks.record]), so it replaces any unsent one
     * and nothing recorded before it can win. [played] is added to the
     * ledger as for [record]; the mark carries only what was really played
     * and not acknowledged yet. Answers the record as stored.
     */
    suspend fun mark(audiobookId: Int, target: AudiobookMarks.State, nowMs: Long, played: Map<Int, Long> = emptyMap()): ListeningRecord =
        lock.withLock {
            val latest = state.entries.firstOrNull { it.record.audiobookId == audiobookId }?.record
            recordLocked(AudiobookMarks.record(audiobookId, target, nowMs, latest), played)
            // Always stored: it is newer than [latest] by construction.
            state.entries.first { it.record.audiobookId == audiobookId }.record
        }

    private fun recordLocked(record: ListeningRecord, played: Map<Int, Long>): Boolean {
        val ledger = PlayedTime.add(state.played, played)
        val stamped = record.copy(playedMs = PlayedTime.unacknowledged(ledger, record.audiobookId))
        val current = state.entries.firstOrNull { it.record.audiobookId == record.audiobookId }
        if (!ListeningSync.supersedes(stamped, current?.record)) {
            if (ledger != state.played) {
                state = state.copy(played = ledger)
                persist()
            }
            return false
        }
        state = state.copy(
            entries = state.entries.filter { it.record.audiobookId != record.audiobookId } + Entry(stamped, pending = true),
            played = ledger,
        )
        persist()
        return true
    }

    /**
     * Adds [played] to the unacknowledged totals without recording a position
     * (one that is held back, see [PlaceChecks]): it goes with the next record.
     */
    suspend fun addPlayed(played: Map<Int, Long>) = lock.withLock {
        val ledger = PlayedTime.add(state.played, played)
        if (ledger == state.played) return@withLock
        state = state.copy(played = ledger)
        persist()
    }

    /** Played ms of [audiobookId] not acknowledged by the server yet. */
    suspend fun unacknowledgedPlayed(audiobookId: Int): Long = lock.withLock { PlayedTime.unacknowledged(state.played, audiobookId) }

    /** This device's latest position for [audiobookId] (sent or not). */
    suspend fun latest(audiobookId: Int): ListeningRecord? = lock.withLock {
        state.entries.firstOrNull { it.record.audiobookId == audiobookId }?.record
    }

    /** Every audiobook's latest position on this device, and whether it is still to be sent. */
    suspend fun entries(): List<Entry> = lock.withLock { state.entries }

    /** Positions still to be sent, oldest first. */
    suspend fun pending(): List<ListeningRecord> = lock.withLock {
        state.entries.filter { it.pending }.map { it.record }.sortedBy { it.recordedAt }
    }

    suspend fun pendingCount(): Int = lock.withLock { state.entries.count { it.pending } }

    /** Waits for a flush that is running, if any. */
    suspend fun awaitIdle() = flushing.withLock { }

    suspend fun lastAudiobookId(): Int? = lock.withLock { state.lastAudiobookId }

    suspend fun setLastAudiobookId(id: Int?) = lock.withLock {
        if (state.lastAudiobookId == id) return@withLock
        state = state.copy(lastAudiobookId = id)
        persist()
    }

    /**
     * Sends every pending position, oldest first. A position recorded while
     * one was being sent stays pending (only the one sent is marked done).
     * Stops at a retryable failure or a 401, keeping the rest; a position the
     * server refuses outright (a deleted audiobook) is dropped. A refusal
     * that isn't Novarr's (a proxy's HTML 403) keeps the position (for how
     * long: [QueuedReply]) and goes on with the next: they are
     * independent, so one that is blocked must not hold up the others.
     *
     * Only a send that returned (Novarr's own 2xx, stale or not) acknowledges
     * the played time it carried; a failed or refused one leaves it counted.
     */
    suspend fun flush(send: suspend (ListeningRecord) -> Unit): FlushOutcome {
        if (!flushing.tryLock()) return FlushOutcome.Busy
        try {
            var sent = 0
            var dropped = 0
            var blocked = 0
            for (record in pending()) {
                try {
                    withContext(NonCancellable) {
                        send(record)
                        markSent(record, acknowledged = true)
                    }
                    sent++
                } catch (e: Exception) {
                    e.rethrowIfCancellation()
                    val error = ApiError.from(e)
                    if (error.isUnauthenticated) return FlushOutcome.Unauthenticated(sent, pendingCount())
                    if (error.isRetryable) return FlushOutcome.Stalled(sent, pendingCount())
                    if (isFinal(error, record)) {
                        dropped++
                        markSent(record)
                    } else {
                        blocked++
                    }
                }
            }
            return if (blocked > 0) FlushOutcome.Stalled(sent, pendingCount()) else FlushOutcome.Drained(sent, dropped)
        } finally {
            flushing.unlock()
        }
    }

    /** Whether [record], refused with [error], will never be accepted; if it is kept, notes this refusal. */
    private suspend fun isFinal(error: ApiError, record: ListeningRecord): Boolean = lock.withLock {
        val entry = state.entries.firstOrNull { it.record == record }
        val at = now()
        val refusals = QueuedReply.refusedAgain(ForeignRefusals.of(entry?.foreignRefusalAt, entry?.foreignRefusals), at)
        if (refusalIsFinal(error, refusals, at)) return@withLock true
        state = state.copy(
            entries = state.entries.map {
                if (it.record == record) it.copy(foreignRefusalAt = refusals.firstAt, foreignRefusals = refusals.count) else it
            },
        )
        persist()
        false
    }

    /**
     * [record] went (or was dropped). When [acknowledged], the played time it
     * carried comes off the ledger and off a newer unsent record of the same
     * audiobook (recorded while it was on the wire, so it included that time).
     */
    private suspend fun markSent(record: ListeningRecord, acknowledged: Boolean = false) = lock.withLock {
        state = state.copy(
            entries = state.entries.map {
                when {
                    it.record == record -> it.copy(pending = false)
                    acknowledged && it.pending && it.record.audiobookId == record.audiobookId ->
                        it.copy(record = it.record.copy(playedMs = PlayedTime.remainder(it.record.playedMs, record.playedMs)))
                    else -> it
                }
            },
            played = if (acknowledged) PlayedTime.acknowledge(state.played, record.audiobookId, record.playedMs) else state.played,
        )
        persist()
    }

    private fun load(): Snapshot =
        readOrSetAside(file) { NovarrJson.decodeFromString(Snapshot.serializer(), it) } ?: Snapshot()

    private fun persist() {
        runCatching {
            file.parentFile?.mkdirs()
            atomicWrite(file, NovarrJson.encodeToString(Snapshot.serializer(), state).toByteArray())
        }
    }

    companion object {
        const val FILE = "listening.json"

        /** Off the main thread: the first read of the file. */
        suspend fun open(file: File): ListeningStore = withContext(Dispatchers.IO) { ListeningStore(file) }
    }
}
