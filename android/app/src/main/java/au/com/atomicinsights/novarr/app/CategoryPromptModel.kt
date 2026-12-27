package au.com.atomicinsights.novarr.app

import kotlinx.coroutines.async
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.HomeFeed
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.CategoryPrompt
import au.com.atomicinsights.novarr.store.OfflineStore

/**
 * Whether Home suggests making a first category, for the current session:
 * read from the Home feed, changed by Settings › Home, shared by both so a
 * change shows on Home at once. Like the lists, a change goes straight to
 * the server (never queued) and is undone when it fails.
 */
class CategoryPromptModel(private val app: AppModel) {
    private val _state = MutableStateFlow(CategoryPrompt.State())
    val state: StateFlow<CategoryPrompt.State> = _state.asStateFlow()

    /** A new session (sign-in, sign-out, another server): the choice is the account's. */
    fun reset() = _state.update(CategoryPrompt::reset)

    /** A Home feed arrived; [asked]: the state's `change` when it was asked for. */
    suspend fun noteFeed(feed: HomeFeed, asked: Int) {
        val now = _state.value
        if (CategoryPrompt.trusts(now, asked)) {
            _state.value = now.copy(shown = feed.categoryPrompt)
        } else if (!now.saving && now.shown != null && now.shown != feed.categoryPrompt) {
            // Older than the change, and just saved over it: put the choice back in the saved copy.
            app.active?.store?.let { amendSaved(it, now.shown) }
        }
    }

    /** For Settings opened before Home: the saved feed's choice, without asking the server. */
    suspend fun loadSaved() {
        if (_state.value.shown != null) return
        val asked = _state.value.change
        app.cached(OfflineStore.Key.home)?.let { noteFeed(it, asked) }
    }

    /**
     * Shows or hides the card, at once; on failure it is undone and the
     * message returned (for a snackbar). Runs in the app's scope: going back
     * to Home right after the tap must not cut it short.
     */
    suspend fun set(show: Boolean): String? = app.scope.async { save(show) }.await()

    private suspend fun save(show: Boolean): String? {
        val session = app.active ?: return null
        val before = _state.value.shown
        _state.value = CategoryPrompt.begin(_state.value, show) ?: return null
        return try {
            val saved = session.client.setCategoryPrompt(show).categoryPrompt
            app.noteSuccess()
            if (app.active?.id == session.id) _state.update { CategoryPrompt.end(it, saved) }
            amendSaved(session.store, saved)
            null
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            app.noteFailure(error)
            if (app.active?.id == session.id) _state.update { CategoryPrompt.end(it, before) }
            failure(error)
        }
    }

    private suspend fun amendSaved(store: OfflineStore, shown: Boolean) =
        store.amend(OfflineStore.Key.home) { it.copy(categoryPrompt = shown) }

    private fun failure(error: ApiError): String = when {
        error.isConnectivity -> "You're offline, so this can't be changed right now."
        error is ApiError.Http && error.status == 422 -> error.serverMessage ?: FAILED
        else -> "$FAILED ${error.userMessage}"
    }

    private companion object {
        const val FAILED = "Couldn't save that for Home."
    }
}
