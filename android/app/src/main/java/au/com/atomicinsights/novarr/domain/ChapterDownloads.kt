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

    /** What came of one chapter. */
    enum class Fetched {
        SAVED,

        /** The server has no usable copy, or refused: asking again won't help. */
        REFUSED,

        /** Not fetched for a reason that passes: still wanted, for when the app is next opened. */
        UNREACHED,
    }

    /** [UNREACHED][Fetched.UNREACHED] for what may pass by itself, and for a session that ended meanwhile (401). */
    fun failed(error: Throwable): Fetched =
        if (shouldRetry(error) || (error is ApiError && error.isUnauthenticated)) Fetched.UNREACHED else Fetched.REFUSED

    /** How a series' download ended. */
    enum class End {
        /** Every chapter was tried. */
        FINISHED,

        /** The reader cancelled it, or removed the series' downloads. */
        CANCELLED,

        /** The session it ran in ended (signed out, another server): it carries on when that account is back. */
        INTERRUPTED,

        /** This device couldn't store it. */
        NOT_STORED,
    }

    /** The chapters of [asked] still wanted after [end]; the partial files of all others can go. */
    fun stillWanted(end: End, asked: List<Int>, results: Map<Int, Fetched>): List<Int> = when (end) {
        End.FINISHED -> asked.filter { results[it] == Fetched.UNREACHED }
        End.INTERRUPTED -> asked.filter { results[it] == null || results[it] == Fetched.UNREACHED }
        End.CANCELLED, End.NOT_STORED -> emptyList()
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
