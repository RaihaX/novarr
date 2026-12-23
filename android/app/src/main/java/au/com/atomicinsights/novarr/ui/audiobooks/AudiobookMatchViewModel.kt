package au.com.atomicinsights.novarr.ui.audiobooks

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AskedEbook
import au.com.atomicinsights.novarr.api.BookMatch
import au.com.atomicinsights.novarr.api.BookMatches
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.app.AppModel
import au.com.atomicinsights.novarr.app.SavedCopyRetry
import au.com.atomicinsights.novarr.domain.AudiobookMatch

/**
 * Owner: the Match to a book screen's state for audiobook [audiobookId]
 * (domain/AudiobookMatch has the rules and wording). Plain suspend calls
 * against [client], so tests drive it without Android; the ViewModel below
 * runs them on its scope. Writes go straight to the server, never through
 * the offline write queue (like Requests).
 */
class AudiobookMatchModel(
    private val audiobookId: Int,
    /** The session's client; null once signed out or the server changed. */
    private val client: () -> ApiClient?,
) {
    /** What is in the Title box (filled in from the server's first answer). */
    var title by mutableStateOf("")

    /** What is in the Author box; empty searches by title alone. */
    var author by mutableStateOf("")

    /** The last answer; null until the first one arrives. */
    var results by mutableStateOf<BookMatches?>(null)
        private set

    /** A search is running. */
    var loading by mutableStateOf(false)
        private set

    /** The last search failed: shown in place of the results, with Try again. */
    var failure by mutableStateOf<String?>(null)
        private set

    /** What the server (or the lack of one) said to that search; null while there is no [failure]. */
    var error: ApiError? = null
        private set

    /** An action is running (its button shows progress, the others wait). */
    var busy by mutableStateOf<Busy?>(null)
        private set

    /** A short message for this screen's snackbar (the ask's answer, a refusal, a failure). Cleared by the screen. */
    var notice by mutableStateOf<String?>(null)

    /** Matched (or kept on its own): the confirmation to show once the screen has closed. */
    var done by mutableStateOf<String?>(null)
        private set

    /** The ebook was asked for here: the audiobook's own page should refresh when this screen closes. */
    var changed by mutableStateOf(false)
        private set

    /** The first answer came: from now on both boxes are always sent. */
    private var filled = false

    sealed interface Busy {
        data object Ask : Busy
        data object Keep : Busy
        data class Pick(val novelId: Int) : Busy
    }

    /** The Search button and the keyboard's Search: a title is needed (as on the website). */
    val canSearch: Boolean get() = !loading && (!filled || title.isNotBlank())

    /** "Ask for the ebook" asks by the boxes' title, so it needs one. */
    val canAsk: Boolean get() = busy == null && title.isNotBlank()

    /**
     * Searches the library. The first time (and Try again until an answer
     * came) sends nothing: the server searches the audiobook's own title and
     * author and says what it searched, which fills the boxes.
     */
    suspend fun search() {
        val api = client() ?: return fail(ApiError.Unreachable("signed out"))
        loading = true
        failure = null
        error = null
        try {
            val answer = if (filled) api.bookMatches(audiobookId, title, author) else api.bookMatches(audiobookId)
            if (!filled) {
                // A box typed in while the first answer was on its way is kept.
                if (title.isEmpty()) title = answer.q.orEmpty()
                if (author.isEmpty()) author = answer.author.orEmpty()
                filled = true
            }
            results = answer
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            error = ApiError.from(e).also(::fail)
        } finally {
            loading = false
        }
    }

    private fun fail(error: ApiError) {
        failure = AudiobookMatch.message(error)
    }

    /**
     * Asks for the ebook by the two boxes. Asked: the server's message, and
     * the line that replaces the button. Refused (422): the server's message;
     * when it says the book is already here, the search runs again so the
     * owner can choose it.
     */
    suspend fun askEbook() {
        if (!canAsk) return
        val api = client() ?: return run { notice = ApiError.Unreachable("signed out").userMessage }
        busy = Busy.Ask
        try {
            val answer = api.askEbook(audiobookId, title, author)
            val request = answer.request
            results = (results ?: BookMatches(q = title, author = author, books = emptyList())).copy(
                askedEbook = AskedEbook(request?.id, request?.title ?: title.trim(), request?.author ?: author.trim().ifEmpty { null }),
            )
            notice = answer.message?.takeIf { it.isNotBlank() } ?: AudiobookMatch.ASKED_DONE
            changed = true
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            val refusal = AudiobookMatch.refusal(error)
            notice = refusal?.message ?: AudiobookMatch.message(error)
            if (refusal?.inLibraryNovelId != null) {
                busy = null
                search()
            }
        } finally {
            busy = null
        }
    }

    /** "It's this one": links [book]; done (the screen closes) or the server's reason. */
    suspend fun pick(book: BookMatch) = match(book.id, Busy.Pick(book.id)) { AudiobookMatch.matched(book.titleOrUntitled) }

    /** "Keep it on its own": no book (`novel_id: null`). */
    suspend fun keepOnItsOwn() = match(null, Busy.Keep) { AudiobookMatch.KEPT }

    private suspend fun match(novelId: Int?, what: Busy, confirmation: () -> String) {
        if (busy != null) return
        val api = client() ?: return run { notice = ApiError.Unreachable("signed out").userMessage }
        busy = what
        try {
            api.matchAudiobook(audiobookId, novelId)
            done = confirmation()
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            notice = AudiobookMatch.message(ApiError.from(e), newEndpoint = false)
        } finally {
            busy = null
        }
    }
}

/** The screen's ViewModel: [AudiobookMatchModel] on its scope, for the session it was opened in. */
class AudiobookMatchViewModel(private val app: AppModel, audiobookId: Int) : ViewModel() {
    private val sessionId = app.active?.id
    val match = AudiobookMatchModel(audiobookId) { app.active?.takeIf { it.id == sessionId }?.client }
    private var searchJob: Job? = null

    /** Searches again when the server answers after a search that couldn't reach it. */
    val retry = SavedCopyRetry(app.serverAnswered)

    init {
        search()
    }

    fun search() {
        searchJob?.cancel()
        searchJob = retry.launch(viewModelScope) {
            match.search()
            noteSearch()
        }
    }

    /** Asking can search again too. */
    fun askEbook() = retry.launch(viewModelScope) {
        match.askEbook()
        noteSearch()
    }

    private fun noteSearch() {
        val error = match.error
        retry.ended(error)
        // A search that takes too long says nothing about the server being away.
        if (error is ApiError.Unreachable) app.noteFailure(error)
    }

    fun pick(book: BookMatch) = viewModelScope.launch { match.pick(book) }
    fun keepOnItsOwn() = viewModelScope.launch { match.keepOnItsOwn() }
}
