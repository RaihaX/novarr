package au.com.atomicinsights.novarr.domain

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * How often a server that can't be reached is asked again: after 5, 10 and
 * 20 seconds, then every 30.
 */
object ProbeSchedule {
    const val FIRST_DELAY_MS = 5_000L
    const val MAX_DELAY_MS = 30_000L

    /** How long to wait before scheduled try number [attempt] (0 for the first). */
    fun delayMs(attempt: Int): Long =
        // The cap is reached long before 16 doublings; the limit keeps the shift from overflowing.
        (FIRST_DELAY_MS shl attempt.coerceIn(0, 16)).coerceAtMost(MAX_DELAY_MS)
}

/**
 * Finds out that the server is back when nothing else asks it anything:
 * [ask]s on the [ProbeSchedule] while [needed] (it is marked unreachable)
 * and the app is on screen. In the background it stops; coming back calls
 * [now]. Only one [ask] runs at a time.
 *
 * Everything runs in [scope], whose dispatcher must be a single thread.
 */
class ServerProbe(
    private val scope: CoroutineScope,
    private val needed: () -> Boolean,
    private val inForeground: suspend () -> Boolean,
    private val ask: suspend () -> Unit,
) {
    private val asking = Mutex()
    private var job: Job? = null

    /** The server just became unreachable: asked again on the schedule (one already running carries on). */
    fun lost() {
        if (job?.isActive != true) start(atOnce = false)
    }

    /** A network came up, or the app is on screen again: asked at once, and the schedule starts over. */
    fun now() {
        if (!needed()) return
        // A request still waiting on the network that went away is given up.
        job?.cancel()
        start(atOnce = true)
    }

    /** The server answered, or the app left the screen. A request under way finishes; nothing follows it. */
    fun stop() {
        if (!asking.isLocked) job?.cancel()
    }

    private fun start(atOnce: Boolean) {
        job = scope.launch {
            var attempt = 0
            var wait = !atOnce
            while (true) {
                if (wait) delay(ProbeSchedule.delayMs(attempt++))
                wait = true
                if (!needed() || !inForeground()) break
                // Checked again inside: a cancelled request may have been let finish first, and answered.
                asking.withLock { if (needed()) ask() }
                if (!needed()) break
            }
        }
    }
}
