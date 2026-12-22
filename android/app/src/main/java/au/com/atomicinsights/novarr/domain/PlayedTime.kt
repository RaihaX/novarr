package au.com.atomicinsights.novarr.domain

/**
 * Real listening time (sent as played_ms), pure: how long the audio actually
 * played on this device, per audiobook, that the server has not acknowledged
 * yet.
 *
 * The ledger is "audiobook id -> unacknowledged ms". It only grows while
 * playing ([add]) and only shrinks when the server acknowledges a write
 * ([acknowledge]), by what that write carried. So a record taken later always
 * carries everything an earlier unsent one did ([unacknowledged] at that
 * moment): replacing an unsent record loses nothing; and an acknowledgement
 * also takes its figure off a newer unsent record of that audiobook
 * ([remainder]), so a successful send is never counted twice.
 */
object PlayedTime {
    /** The contract's upper bound for one write's played_ms (24 h). */
    const val MAX_SEND_MS = 86_400_000L

    /**
     * The longest gap between two measurements credited as played. The meter
     * is read every 500 ms while playing (and on every play/pause change), so a
     * longer gap only happens when the main thread did not run; the player
     * holds a wake lock and does not offload audio, so beyond this the gap is
     * not trusted as listening (a pause in it may not have been seen yet) and
     * only this much is counted.
     */
    const val MAX_GAP_MS = 60_000L

    /** [credits] (ms per audiobook) added to [ledger]; non-positive credits are ignored. */
    fun add(ledger: Map<Int, Long>, credits: Map<Int, Long>): Map<Int, Long> {
        if (credits.values.none { it > 0 }) return ledger
        val next = ledger.toMutableMap()
        for ((id, ms) in credits) {
            if (ms > 0) next[id] = (next[id] ?: 0L).coerceAtLeast(0) + ms
        }
        return next
    }

    /** Everything played of [audiobookId] and not acknowledged yet (never negative). */
    fun unacknowledged(ledger: Map<Int, Long>, audiobookId: Int): Long = (ledger[audiobookId] ?: 0L).coerceAtLeast(0)

    /** What a write carrying [playedMs] sends as played_ms: within 0..[MAX_SEND_MS]. */
    fun toSend(playedMs: Long): Long = playedMs.coerceIn(0, MAX_SEND_MS)

    /**
     * The server acknowledged a write of [audiobookId] that carried [playedMs]:
     * what was sent ([toSend]) comes off, never below 0. Anything played after
     * that record was taken (while it was on the wire) stays, and so does
     * whatever was above the cap (it goes with the next write).
     */
    fun acknowledge(ledger: Map<Int, Long>, audiobookId: Int, playedMs: Long): Map<Int, Long> {
        if (toSend(playedMs) == 0L) return ledger
        val left = remainder(unacknowledged(ledger, audiobookId), playedMs)
        return if (left > 0) ledger + (audiobookId to left) else ledger - audiobookId
    }

    /**
     * What a figure of [carriedMs] still holds after a write that carried
     * [acknowledgedMs] was acknowledged (what that write sent comes off, never
     * below 0). Used for the ledger and for a newer unsent record of the same
     * audiobook, which was taken while the acknowledged one was on the wire and
     * so included its time: without this it would send that time again.
     */
    fun remainder(carriedMs: Long, acknowledgedMs: Long): Long =
        (carriedMs.coerceAtLeast(0) - toSend(acknowledgedMs)).coerceAtLeast(0)
}

/**
 * Measures how long the player really played, per audiobook, from a monotonic
 * clock (SystemClock.elapsedRealtime in the app; any ms clock in tests). It is
 * clock time, not book position: speed, seeks and rewinds don't change it.
 *
 * Fed by the player's ticker ([tick], every 500 ms while playing) and by its
 * play/pause changes ([tick] when it starts, [stopped] when it stops). A gap
 * counts only if the player was playing at both ends, and at most
 * [PlayedTime.MAX_GAP_MS] of it. The credits collect here until [take]n (at
 * each record, which puts them in the persisted ledger).
 */
class PlayMeter(private val maxGapMs: Long = PlayedTime.MAX_GAP_MS) {
    private var audiobookId: Int? = null
    private var since: Long? = null
    private val credits = mutableMapOf<Int, Long>()

    /**
     * The player is [playing] [id] at [nowMs] (a tick, or it just started).
     * The time since the last measurement is credited (to the audiobook it was
     * playing then) only if it was playing then and is playing now.
     */
    fun tick(id: Int, nowMs: Long, playing: Boolean) {
        val start = since
        val playingId = audiobookId
        if (start != null && playing && playingId != null) credit(playingId, nowMs - start)
        since = if (playing) nowMs else null
        audiobookId = if (playing) id else null
    }

    /**
     * The player stopped playing at [nowMs] (paused, buffering, ended, an
     * error): it was playing right up to this change, so the time since the
     * last measurement counts.
     */
    fun stopped(nowMs: Long) {
        val start = since
        val playingId = audiobookId
        if (start != null && playingId != null) credit(playingId, nowMs - start)
        since = null
        audiobookId = null
    }

    /** Time collected since the last [take], in ms. */
    val collectedMs: Long get() = credits.values.sum()

    /** The credits collected since the last take (ms per audiobook), cleared. */
    fun take(): Map<Int, Long> {
        val taken = credits.toMap()
        credits.clear()
        return taken
    }

    /** Forgets everything (another server or account). */
    fun reset() {
        since = null
        audiobookId = null
        credits.clear()
    }

    private fun credit(id: Int, gapMs: Long) {
        val ms = gapMs.coerceIn(0, maxGapMs)
        if (ms > 0) credits[id] = (credits[id] ?: 0L) + ms
    }
}
