package au.com.atomicinsights.novarr.domain

import kotlinx.coroutines.withTimeoutOrNull

/**
 * Opening something this device has a saved copy of: the server gets a short
 * time to answer with a fresh one, then the saved copy is shown. With a
 * network but no way to the server, a request takes 10 to 30 seconds to fail,
 * and nobody should wait that long for what is already on the device.
 */
object SavedCopyGrace {
    /** A text or manga chapter. */
    const val CHAPTER_MS = 1_500L

    /** A downloaded audiobook. */
    const val AUDIOBOOK_MS = 3_000L

    /**
     * [request]'s answer, or null when there is a saved copy ([hasSaved]) and
     * the answer took longer than [graceMs]: the request is then cancelled.
     * That is not a failure, so nothing is thrown and the caller records
     * none. A request that fails in time throws as usual, and without a saved
     * copy it takes as long as it takes.
     */
    suspend fun <T : Any> answer(hasSaved: Boolean, graceMs: Long, request: suspend () -> T): T? =
        if (hasSaved) withTimeoutOrNull(graceMs) { request() } else request()
}
