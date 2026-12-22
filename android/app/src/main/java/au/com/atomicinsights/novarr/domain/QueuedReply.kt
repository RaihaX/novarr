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

    /** How long a write refused by something other than Novarr is kept, so it can't hold up the rest for ever. */
    const val FOREIGN_REFUSAL_LIMIT_MS = 24 * 60 * 60 * 1000L

    /** Whether Novarr itself sent this reply, by its Content-Type. */
    fun isNovarrs(contentType: String?): Boolean =
        contentType?.substringBefore(';')?.trim().equals("application/json", ignoreCase = true)

    /** Whether Novarr accepted the write: a 2xx of its own. */
    fun isDelivered(status: Int, contentType: String?): Boolean =
        status in 200..299 && (status == 204 || isNovarrs(contentType))

    /**
     * [firstForeignAt]: when this write was first refused by something other
     * than Novarr, if ever. A 401 (signed out) is not decided here.
     */
    fun decide(status: Int, contentType: String?, firstForeignAt: Long?, now: Long): Decision = when {
        status in 200..299 -> if (isDelivered(status, contentType)) Decision.DELIVERED else Decision.RETRY_LATER
        status >= 500 || status == 408 || status == 429 -> Decision.RETRY_LATER
        isNovarrs(contentType) -> Decision.DROP
        firstForeignAt != null && now - firstForeignAt >= FOREIGN_REFUSAL_LIMIT_MS -> Decision.DROP
        else -> Decision.RETRY_LATER
    }
}
