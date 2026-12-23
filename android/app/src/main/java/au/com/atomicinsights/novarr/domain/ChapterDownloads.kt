package au.com.atomicinsights.novarr.domain

import java.io.IOException
import kotlinx.coroutines.delay
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.rethrowIfCancellation

/** Chapter and manga downloads: when one is tried again, and what the series page says meanwhile. */
object ChapterDownloads {
    /** The waits between the attempts for one chapter: three attempts in all. */
    val RETRY_DELAYS_MS = listOf(1_000L, 3_000L)

    /**
     * Only what may pass by itself: the network, or the server failing (5xx).
     * Never a refusal (4xx), nor a failure to store it on this device.
     */
    fun shouldRetry(error: Throwable): Boolean {
        if (error is LocalWriteException || (error !is ApiError && error !is IOException)) return false
        val reason = ApiError.from(error)
        return reason.isConnectivity || (reason is ApiError.Http && reason.status >= 500)
    }

    /** Runs [attempt], again after each of [RETRY_DELAYS_MS] while it fails in a way worth retrying; then throws its error. */
    suspend fun <T> withRetries(attempt: suspend () -> T): T {
        for (wait in RETRY_DELAYS_MS) {
            try {
                return attempt()
            } catch (e: Exception) {
                e.rethrowIfCancellation()
                if (!shouldRetry(e)) throw e
            }
            delay(wait)
        }
        return attempt()
    }

    /** "Saving for offline… 3 of 10", or "Waiting for Wi-Fi · 3 of 10". */
    fun progressText(handled: Int, total: Int, waitingForWifi: Boolean): String =
        if (waitingForWifi) "Waiting for Wi-Fi · $handled of $total" else "Saving for offline… $handled of $total"
}
