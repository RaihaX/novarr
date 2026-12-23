package au.com.atomicinsights.novarr.ui.search

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.ChapterSearch

/** Runs searches inside chapters for a screen's view model: the whole library, or series [novelId] only. */
class ChapterSearchModel(private val app: AppModel, private val scope: CoroutineScope, private val novelId: Int? = null) {
    var state by mutableStateOf(ChapterSearch.State())
        private set
    private var job: Job? = null

    /** Asks for the page that failed again when the server answers. */
    val retry = SavedCopyRetry(app.serverAnswered)

    /** With [typed] in the field, why its search (or the next page of it) failed is on screen. */
    fun showsErrorFor(typed: String): Boolean = state.error != null && state.isFor(typed)

    /** The search key was pressed. Too short: nothing is sent (the hint shows), and false. */
    fun submit(typed: String): Boolean {
        if (ChapterSearch.isTooShort(typed)) return false
        job?.cancel()
        state = ChapterSearch.State(query = typed.trim()).asking()
        job = retry.launch(scope) { ask() }
        return true
    }

    /** The list nears its end: the next page, if there is one to ask for. */
    fun loadMore() {
        if (state.nextPage != null) again()
    }

    /** "Try again": the page that failed, once more. */
    fun retry() {
        if (state.error != null) again()
    }

    private fun again() {
        state = state.asking()
        job = retry.launch(scope) { ask() }
    }

    /**
     * Offline no search is sent: the server is looked for (its public meta),
     * and the search goes out only once that has answered.
     */
    private suspend fun ask() {
        if (!app.isReachable.value) app.refreshMeta()
        val client = app.active?.client
        if (client == null || !app.isReachable.value) {
            state = state.failed(ChapterSearch.OFFLINE)
            retry.ended(ApiError.Unreachable("offline"))
            return
        }
        try {
            val answer = client.searchChapters(state.query, novelId, state.page + 1)
            SavedCopyRetry.noteAnswer()
            app.noteSuccess()
            state = state.received(answer)
            retry.ended(null)
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            // A search that takes too long says nothing about the server being away.
            if (error !is ApiError.TimedOut) app.noteFailure(error)
            state = state.failed(ChapterSearch.message(error))
            retry.ended(error)
        }
    }
}
