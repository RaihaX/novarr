package au.com.atomicinsights.novarr.domain

import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch

/**
 * Retrying what waits to be sent (reading writes and listening positions) while the server can't be reached but the network
 * stays up (so no network change, new write or return to the app sets a
 * flush off): the first try after [FIRST_DELAY_MS], then twice as long each
 * time, never more than [MAX_DELAY_MS] apart.
 */
object WriteRetry {
    const val FIRST_DELAY_MS = 5_000L
    const val MAX_DELAY_MS = 60_000L

    /** How long to wait before retry number [attempt] (0 for the first). */
    fun delayMs(attempt: Int): Long {
        // The cap is reached long before 16 doublings; the limit keeps the shift from overflowing.
        val doublings = attempt.coerceIn(0, 16)
        return (FIRST_DELAY_MS shl doublings).coerceAtMost(MAX_DELAY_MS)
    }
}

/**
 * Tries the queues whose last flush left something behind again, all on the
 * one [WriteRetry] schedule, until each went through. It stops when [mayRun]
 * says no (the app is in the background); the queues stay marked, and the
 * next [stalled] (coming back flushes) starts it again.
 *
 * Everything runs in [scope], whose dispatcher must be a single thread.
 */
class StalledQueues(private val scope: CoroutineScope, private val mayRun: suspend () -> Boolean) {
    enum class Queue { READING, LISTENING }

    private val flushes = mutableMapOf<Queue, suspend () -> Unit>()
    private var job: Job? = null

    /** [queue]'s flush left something behind: [flush] is tried again (it reports back here, or to [settled]). */
    fun stalled(queue: Queue, flush: suspend () -> Unit) {
        flushes[queue] = flush
        // From inside a retry this finds the job running and leaves it to carry on.
        if (job?.isActive == true) return
        job = scope.launch {
            var attempt = 0
            while (flushes.isNotEmpty()) {
                delay(WriteRetry.delayMs(attempt++))
                if (!mayRun()) break
                for (entry in flushes.toMap()) {
                    // Settled meanwhile (a new write's own flush went through).
                    if (entry.key in flushes) entry.value()
                }
            }
        }
    }

    /** [queue] has nothing left to retry (sent, or nobody is signed in). */
    fun settled(queue: Queue) {
        flushes.remove(queue)
    }
}
