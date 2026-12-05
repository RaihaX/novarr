package au.com.atomicinsights.novarr.domain

/**
 * Retrying the write queue while the server can't be reached but the network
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
