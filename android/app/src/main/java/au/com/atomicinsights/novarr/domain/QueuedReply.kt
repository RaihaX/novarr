package au.com.atomicinsights.novarr.domain

/**
 * What a reply means for a queued write. Something between this device and
 * the server can answer in its place: a hotel's sign-in page with "200 OK",
 * a proxy or Cloudflare with an HTML 403. Novarr's own API answers JSON (or
 * 204 with nothing), so only such a reply may take a write off the queue.
 */
object QueuedReply {
    enum class Decision {
        /** Novarr has it. */
        DELIVERED,

        /** Keep it and try again later. */
        RETRY_LATER,

        /** It will never be accepted: take it off the queue. */
        DROP,
    }

    /** How long, at least, a write refused by something other than Novarr is kept before it is given up. */
    const val FOREIGN_REFUSAL_LIMIT_MS = 24 * 60 * 60 * 1000L

    /** And on how many separate flushes it must have been refused: a phone rarely used proves nothing by time alone. */
    const val FOREIGN_REFUSAL_MIN_COUNT = 3

    /** Refusals of one write by something other than Novarr: when the first was (device time), and how many. */
    data class ForeignRefusals(val firstAt: Long, val count: Int) {
        companion object {
            /** As stored next to a write; files from before the count existed hold only the time (counted as one). */
            fun of(firstAt: Long?, count: Int?): ForeignRefusals? = firstAt?.let { ForeignRefusals(it, count ?: 1) }
        }
    }

    /**
     * [before] and one more refusal, at [now]. A first refusal in the future
     * means the device's clock was set back: the time runs from now again.
     */
    fun refusedAgain(before: ForeignRefusals?, now: Long): ForeignRefusals = when {
        before == null -> ForeignRefusals(now, 1)
        now < before.firstAt -> ForeignRefusals(now, before.count + 1)
        else -> before.copy(count = before.count + 1)
    }

    /** Whether Novarr itself sent this reply, by its Content-Type. */
    fun isNovarrs(contentType: String?): Boolean =
        contentType?.substringBefore(';')?.trim().equals("application/json", ignoreCase = true)

    /** Whether Novarr accepted the write: a 2xx of its own. */
    fun isDelivered(status: Int, contentType: String?): Boolean =
        status in 200..299 && (status == 204 || isNovarrs(contentType))

    /**
     * [refusals]: this write's refusals by something other than Novarr, this
     * reply included if it is one ([refusedAgain]). A 401 (signed out) is not
     * decided here.
     */
    fun decide(status: Int, contentType: String?, refusals: ForeignRefusals?, now: Long): Decision = when {
        status in 200..299 -> if (isDelivered(status, contentType)) Decision.DELIVERED else Decision.RETRY_LATER
        status >= 500 || status == 408 || status == 429 -> Decision.RETRY_LATER
        isNovarrs(contentType) -> Decision.DROP
        refusals != null && refusals.count >= FOREIGN_REFUSAL_MIN_COUNT && now - refusals.firstAt >= FOREIGN_REFUSAL_LIMIT_MS -> Decision.DROP
        else -> Decision.RETRY_LATER
    }
}
