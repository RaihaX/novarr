package au.com.atomicinsights.novarr.domain

import java.time.Instant
import kotlin.math.abs
import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.api.AudiobookProgress

/**
 * A whole-book position as recorded on this device. [recordedAt] is epoch ms
 * (sent as recorded_at). [playedMs] is the real time the audio played of this
 * audiobook and not yet acknowledged by the server when it was recorded (sent
 * as played_ms; see [PlayedTime]); 0 in files written before it existed.
 */
@Serializable
data class ListeningRecord(
    val audiobookId: Int,
    val positionMs: Long,
    val speed: Float = 1f,
    val finished: Boolean = false,
    val recordedAt: Long,
    val playedMs: Long = 0,
)

/**
 * The rules for listening progress, pure: last write wins by when a position
 * was recorded, on this device and between this device and the server.
 */
object ListeningSync {
    /** Where to resume, and whose position that was. */
    data class Resolved(val positionMs: Long, val finished: Boolean, val fromLocal: Boolean)

    /**
     * The newer of this device's last position and the server's (by recorded
     * time). A server time that can't be read loses to a local position; a tie
     * goes to this device (it may not be sent yet).
     */
    fun resolve(local: ListeningRecord?, server: AudiobookProgress?): Resolved {
        val serverAt = server?.updatedAt?.let(::parseInstant)
        return when {
            local == null && server == null -> Resolved(0, false, fromLocal = false)
            server == null -> Resolved(local!!.positionMs, local.finished, fromLocal = true)
            local == null -> Resolved(server.positionMs, server.finished, fromLocal = false)
            serverAt == null || local.recordedAt >= serverAt -> Resolved(local.positionMs, local.finished, fromLocal = true)
            else -> Resolved(server.positionMs, server.finished, fromLocal = false)
        }
    }

    /** Within this much of the end, a book counts as listened to: playing again starts over. */
    const val END_SLACK_MS = 5_000L

    /** Where playback starts: the resolved position, or the beginning for a finished book. */
    fun startPosition(resolved: Resolved, totalMs: Long): Long = when {
        resolved.finished -> 0
        totalMs > 0 && resolved.positionMs >= totalMs - END_SLACK_MS -> 0
        else -> resolved.positionMs.coerceIn(0, if (totalMs > 0) totalMs else Long.MAX_VALUE)
    }

    /**
     * Whether [incoming] should replace [current] as an audiobook's position on
     * this device: only a position recorded at the same time or later, so a
     * late, older write never moves it back.
     */
    fun supersedes(incoming: ListeningRecord, current: ListeningRecord?): Boolean =
        current == null || incoming.recordedAt >= current.recordedAt

    /** A place in an audiobook as last recorded here or taken from the server: nothing new to say about it. */
    data class Place(val audiobookId: Int, val positionMs: Long, val finished: Boolean)

    /** What there is to save when nothing in particular happened (the app going to the background, the player closing). */
    enum class Unsaved {
        NOTHING,

        /** Only time played: it is kept for the next record, without a position. */
        TIME,

        /** Another place: a record (with the time played, if any). */
        PLACE,
    }

    /** The player's position can settle a few ms from the recorded one after a pause: still the same place. */
    const val SAME_PLACE_MS = 1_000L

    /**
     * What to save of [current], [saved] being the last known place (null:
     * none) and [playedMs] the time played since. An unchanged place is
     * never recorded again: dated now, it would win over a newer one from
     * another device although nobody listened here.
     */
    fun unsaved(saved: Place?, current: Place, playedMs: Long): Unsaved = when {
        saved == null || saved.audiobookId != current.audiobookId || saved.finished != current.finished -> Unsaved.PLACE
        // Finished both times: where exactly the player stopped says nothing more.
        !current.finished && abs(saved.positionMs - current.positionMs) >= SAME_PLACE_MS -> Unsaved.PLACE
        playedMs > 0 -> Unsaved.TIME
        else -> Unsaved.NOTHING
    }

    /** While playing, a position is recorded (and sent) this often. */
    const val SYNC_INTERVAL_MS = 15_000L

    fun isoOf(epochMs: Long): String = Instant.ofEpochMilli(epochMs).toString()

    fun parseInstant(iso: String): Long? = runCatching { Instant.parse(iso).toEpochMilli() }.getOrNull()
        ?: runCatching { java.time.OffsetDateTime.parse(iso).toInstant().toEpochMilli() }.getOrNull()

    /** "1:02:03" / "2:03" for a duration or position. */
    fun clock(ms: Long): String {
        val total = (ms.coerceAtLeast(0) / 1000)
        val h = total / 3600
        val m = (total % 3600) / 60
        val s = total % 60
        return if (h > 0) "%d:%02d:%02d".format(h, m, s) else "%d:%02d".format(m, s)
    }

    /** "11 h 32 min" / "45 min" for a book's length. */
    fun length(ms: Long): String {
        val minutes = (ms.coerceAtLeast(0) + 30_000) / 60_000
        val h = minutes / 60
        val m = minutes % 60
        return when {
            h == 0L -> "$m min"
            m == 0L -> "$h h"
            else -> "$h h $m min"
        }
    }
}
