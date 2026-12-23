package au.com.atomicinsights.novarr.app

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlin.coroutines.AbstractCoroutineContextElement
import kotlin.coroutines.CoroutineContext
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.domain.SavedCopy

/**
 * One screen's loads, watched so a screen left with its saved copy, or with
 * an error because it has none, loads again when the server answers
 * ([SavedCopy.reloads], [SavedCopy.reloadsError]). The load runs inside
 * [run] or [launch] and says how it went ([ended]); the screen calls
 * `ReloadWhenServerAnswers`.
 *
 * What the screen's own load gets answered bumps [answered] too
 * ([AppModel.serverAnswered]). Those are counted and left out, or a screen
 * with one part that keeps failing and one that works would load for ever.
 *
 * Main thread only.
 */
class SavedCopyRetry(private val answered: StateFlow<Int>) {
    /** The last fetch failed (kept while the next one runs). */
    var fetchFailed by mutableStateOf(false)

    /** It failed because the server couldn't be reached. */
    var unreachable by mutableStateOf(false)
        private set

    var running by mutableIntStateOf(0)
        private set

    private var own = 0
    private var seen = 0

    /** The fetch is over: [error] says why it failed, null that it didn't. */
    fun ended(error: ApiError?) {
        fetchFailed = error != null
        unreachable = error?.isConnectivity == true
    }

    fun isDue(showingSaved: Boolean, showingError: Boolean = false): Boolean {
        val loading = running > 0
        val answers = answered.value - own
        return SavedCopy.reloads(showingSaved, fetchFailed, loading, answers, answersSeen = seen) ||
            SavedCopy.reloadsError(showingError, unreachable, loading, answers, answersSeen = seen)
    }

    fun launch(scope: CoroutineScope, block: suspend CoroutineScope.() -> Unit): Job = scope.launch { run(block) }

    suspend fun run(block: suspend CoroutineScope.() -> Unit) {
        // Loads that overlap count from the first one's start: an answer during either is worth one more try.
        if (running == 0) seen = answered.value - own
        running++
        try {
            withContext(OwnAnswers(this, currentCoroutineContext()[OwnAnswers]), block)
        } finally {
            running--
        }
    }

    private fun noteOwn() {
        // With two loads at once, one's answer is news to the other.
        if (running == 1) own++
    }

    /** Marks a load's coroutines; [outer] is the load it is part of (Library's refresh loads the lists too). */
    private class OwnAnswers(val retry: SavedCopyRetry, val outer: OwnAnswers?) : AbstractCoroutineContextElement(OwnAnswers) {
        companion object Key : CoroutineContext.Key<OwnAnswers>
    }

    companion object {
        /** A request made in this coroutine was answered; called just before [answered] is bumped for it. */
        suspend fun noteAnswer() {
            var load = currentCoroutineContext()[OwnAnswers]
            while (load != null) {
                load.retry.noteOwn()
                load = load.outer
            }
        }
    }
}
