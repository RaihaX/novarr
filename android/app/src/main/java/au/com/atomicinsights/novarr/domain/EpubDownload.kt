package au.com.atomicinsights.novarr.domain

import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.EpubState

/**
 * "Download ePub" (GET / POST /novels/{id}/epub, then the file): what to do
 * with each answer of the server. Free of Android so it is unit-tested.
 */
object EpubDownload {
    const val MENU_LABEL = "Download ePub"
    const val MIME = "application/epub+zip"

    const val CHECKING = "Checking the ePub…"
    const val BUILDING = "Building the ePub…"
    const val BUILDING_NOTE = "A long series can take a few minutes. If you close this, the server carries on: choose Download ePub again later."
    const val SAVING = "Saving the ePub…"
    const val SAVED = "ePub saved."

    const val BUILD_FAILED = "The ePub couldn't be built. Try again later."
    const val BOOK_MISSING = "This book's file is missing from the library."
    const val NOT_AN_EPUB = "The server didn't send an ePub. Try again later."
    const val SAVE_FAILED = "Couldn't save the ePub there. Check the free space, or choose another place."
    const val NO_PICKER = "This device has no app for choosing where to save a file."

    /** What the screen shows. */
    sealed interface UiState {
        data object Checking : UiState
        data object Building : UiState

        /** The file is there: the screen opens the "save as" picker with this name. */
        data class Ready(val filename: String) : UiState

        /** The picker is open. */
        data object Choosing : UiState
        data object Saving : UiState
        data object Saved : UiState
        data class Failed(val message: String) : UiState
    }

    /** What to do after an answer. */
    sealed interface Step {
        data object Download : Step
        data object Build : Step
        data object Wait : Step
        data class Fail(val message: String) : Step
    }

    /**
     * [asked]: a build was started (or found running) for this download, so
     * its failure is the answer and its file is taken as it is, even when
     * another chapter has arrived meanwhile. Before that, a missing, stale
     * or failed ePub is built.
     *
     * A book ([isBook]) is never built: its ePub is the file that was
     * uploaded, which the server hands out as it is (a build does nothing).
     */
    fun next(state: EpubState, isBook: Boolean, asked: Boolean): Step {
        val file = !state.downloadUrl.isNullOrBlank()
        if (isBook) return if (file) Step.Download else Step.Fail(BOOK_MISSING)
        val status = state.status?.trim()?.lowercase()
        return when {
            status == "building" -> Step.Wait
            status == "ready" && file && (asked || !state.stale) -> Step.Download
            asked -> Step.Fail(state.message?.takeIf { it.isNotBlank() } ?: BUILD_FAILED)
            else -> Step.Build
        }
    }

    /** A build is asked about every 3 seconds in its first minute, then every 10. */
    fun pollDelayMs(elapsedMs: Long): Long = if (elapsedMs < 60_000L) 3_000L else 10_000L

    /** A failed poll that says nothing about the build: offline for a moment, or asking too often. */
    fun keepWaiting(error: ApiError): Boolean = error.isConnectivity || (error is ApiError.Http && error.status == 429)

    /** The server's sentence (422, 429…), else the app's usual text. A 404's own text is for the website. */
    fun message(error: Throwable): String {
        val api = ApiError.from(error)
        return if (api is ApiError.Http && api.status == 404) api.userMessage else Requests.message(api)
    }

    /**
     * Where the file is fetched: [downloadUrl]'s path on the server the app
     * is connected to, so the sign-in never goes to another address. Null
     * when it isn't a usable address.
     */
    fun fileUrl(baseUrl: String, downloadUrl: String?): HttpUrl? {
        val base = baseUrl.toHttpUrlOrNull() ?: return null
        val file = downloadUrl?.trim()?.takeIf { it.isNotEmpty() }?.let(base::resolve) ?: return null
        return base.newBuilder().encodedPath(file.encodedPath).encodedQuery(file.encodedQuery).fragment(null).build()
    }

    /** The name offered in the picker: the server's, else the series'. */
    fun filename(serverName: String?, series: String?): String {
        val name = (serverName?.takeIf { it.isNotBlank() } ?: series.orEmpty()).replace(Regex("[/\\\\:*?\"<>|\\p{Cntrl}]"), "").trim().ifEmpty { "book" }
        return if (name.endsWith(".epub", ignoreCase = true)) name else "$name.epub"
    }

    /** An ePub is a zip: "PK". A Wi-Fi sign-in page answering 200 is not. */
    fun looksLikeEpub(start: ByteArray): Boolean = start.size >= 2 && start[0] == 'P'.code.toByte() && start[1] == 'K'.code.toByte()
}
