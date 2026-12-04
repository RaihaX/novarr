package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.StatsListeningNow

/** What the reader can say about an audiobook's listening progress by hand. */
enum class AudiobookMark {
    /** Forget where I was: back to the start, not finished, no longer in progress. */
    Unread,

    /** Listened to: finished, at the position it was at. */
    Finished,
}

/**
 * Marking an audiobook unread or finished, pure. A mark is an ordinary
 * listening position ([ListeningRecord]) recorded now, so it goes through
 * the same store and sync as playback (offline too) and wins by recorded
 * time like any other write: it replaces an unsent record of that
 * audiobook, and nothing recorded before it can overwrite it, here or on
 * the server. It adds no listening time of its own.
 *
 * Until the lists are fetched again, each screen shows the mark at once
 * through an [Overlay] on what the server last said.
 */
object AudiobookMarks {
    /** Where an audiobook is: what a mark changes, and what Undo puts back. */
    data class State(val positionMs: Long, val finished: Boolean, val speed: Float = 1f) {
        /** Listened to at all (shown in progress, or as finished). */
        val started: Boolean get() = positionMs > 0 || finished

        /** In progress: in Continue listening and Listening now. */
        val inProgress: Boolean get() = positionMs > 0 && !finished
    }

    /** Which of the two actions an audiobook offers. */
    data class Offer(val unread: Boolean, val finished: Boolean) {
        val any: Boolean get() = unread || finished
    }

    /** "Mark as unread" with any progress (or finished); "Mark as finished" unless it is finished. */
    fun offer(positionMs: Long, finished: Boolean): Offer = Offer(unread = positionMs > 0 || finished, finished = !finished)

    fun offer(progress: AudiobookProgress?): Offer = offer(progress?.positionMs ?: 0, progress?.finished == true)

    /** For a selection: an action is offered when at least one of them takes it. */
    fun offer(progress: List<AudiobookProgress?>): Offer {
        val each = progress.map(::offer)
        return Offer(unread = each.any { it.unread }, finished = each.any { it.finished })
    }

    /**
     * Where an audiobook is now: this device's latest position or the
     * server's, whichever is newer ([ListeningSync.resolve]); the speed of
     * that side, else the other's, else 1.
     */
    fun current(local: ListeningRecord?, server: AudiobookProgress?): State {
        val resolved = ListeningSync.resolve(local, server)
        val serverSpeed = server?.speed?.toFloat()?.takeIf { it > 0 }
        val localSpeed = local?.speed?.takeIf { it > 0 }
        val speed = (if (resolved.fromLocal) localSpeed ?: serverSpeed else serverSpeed ?: localSpeed) ?: 1f
        return State(resolved.positionMs.coerceAtLeast(0), resolved.finished, speed)
    }

    /** What [mark] makes of [current]: unread is the start, not finished; finished keeps the position. */
    fun target(mark: AudiobookMark, current: State): State = when (mark) {
        AudiobookMark.Unread -> State(0, finished = false, speed = current.speed)
        AudiobookMark.Finished -> State(current.positionMs.coerceAtLeast(0), finished = true, speed = current.speed)
    }

    /**
     * The record that puts [audiobookId] at [state] (a mark, or Undo's way
     * back): recorded at [nowMs], or just after [latest] (this device's
     * newest record of it) if that is not earlier, so it always supersedes
     * whatever was recorded before it, even within the same millisecond.
     * No listening time of its own (played_ms 0; the store adds the real
     * time played and not sent yet, as for every write).
     */
    fun record(audiobookId: Int, state: State, nowMs: Long, latest: ListeningRecord?): ListeningRecord {
        val at = if (latest != null && latest.recordedAt >= nowMs) latest.recordedAt + 1 else nowMs
        return ListeningRecord(
            audiobookId = audiobookId,
            positionMs = state.positionMs.coerceAtLeast(0),
            speed = state.speed.takeIf { it > 0 } ?: 1f,
            finished = state.finished,
            recordedAt = at,
            playedMs = 0,
        )
    }

    /** The snackbar's line. */
    fun message(mark: AudiobookMark, count: Int = 1): String {
        val what = if (mark == AudiobookMark.Unread) "unread" else "finished"
        return if (count == 1) "Marked as $what." else "Marked $count audiobooks as $what."
    }

    // Showing a mark at once

    /** A mark (or Undo) made on this device, shown over the server's progress until the server has something newer. */
    data class Overlay(val positionMs: Long, val finished: Boolean, val speed: Float, val recordedAt: Long) {
        val inProgress: Boolean get() = positionMs > 0 && !finished

        val progress: AudiobookProgress
            get() = AudiobookProgress(positionMs, finished, ListeningSync.isoOf(recordedAt), speed.toDouble())

        companion object {
            fun of(record: ListeningRecord) = Overlay(record.positionMs, record.finished, record.speed, record.recordedAt)
        }
    }

    /** Whether [overlay] is at least as new as what the server said (updated [serverUpdatedAt]); an unreadable time loses. */
    fun applies(overlay: Overlay?, serverUpdatedAt: String?): Boolean {
        if (overlay == null) return false
        val serverAt = serverUpdatedAt?.let(ListeningSync::parseInstant) ?: return true
        return overlay.recordedAt >= serverAt
    }

    /** [item] with a newer mark's progress (a list row: no progress line once unread, FINISHED once finished). */
    fun shown(item: AudiobookSummary, overlays: Map<Int, Overlay>): AudiobookSummary {
        val overlay = overlays[item.id]
        return if (applies(overlay, item.progress?.updatedAt)) item.copy(progress = overlay!!.progress) else item
    }

    fun shown(items: List<AudiobookSummary>, overlays: Map<Int, Overlay>): List<AudiobookSummary> =
        if (overlays.isEmpty()) items else items.map { shown(it, overlays) }

    /** Continue listening: the marks applied, and only what is still in progress (a mark takes it out; Undo brings it back). */
    fun continuing(items: List<AudiobookSummary>, overlays: Map<Int, Overlay>): List<AudiobookSummary> {
        if (overlays.isEmpty()) return items
        return items.mapNotNull { item ->
            val overlay = overlays[item.id]
            when {
                !applies(overlay, item.progress?.updatedAt) -> item
                overlay!!.inProgress -> item.copy(progress = overlay.progress)
                else -> null
            }
        }
    }

    /** Stats' Listening now: the same, with the position and percent of a newer mark. */
    fun listeningNow(items: List<StatsListeningNow>, overlays: Map<Int, Overlay>): List<StatsListeningNow> {
        if (overlays.isEmpty()) return items
        return items.mapNotNull { item ->
            val overlay = overlays[item.audiobookId]
            when {
                !applies(overlay, item.updatedAt) -> item
                overlay!!.inProgress -> item.copy(
                    positionMs = overlay.positionMs,
                    percent = if (item.durationMs > 0) (overlay.positionMs * 100 / item.durationMs).toInt().coerceIn(0, 99) else item.percent,
                    updatedAt = ListeningSync.isoOf(overlay.recordedAt),
                )
                else -> null
            }
        }
    }

    /** A Listening now row's progress, for its menu. */
    fun progressOf(item: StatsListeningNow): AudiobookProgress =
        AudiobookProgress(item.positionMs, finished = false, updatedAt = item.updatedAt, speed = item.speed.toDouble())
}
