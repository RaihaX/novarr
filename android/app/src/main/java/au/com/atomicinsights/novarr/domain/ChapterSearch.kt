package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ChapterHit
import au.com.atomicinsights.novarr.api.ChapterHitsPage

/**
 * Full-text search inside chapters (`GET /search`, meta `search`), for Home's
 * search ("In chapters") and a series' chapter search ("Search in the
 * text"): when a search may be sent, how pages add up, what is shown, and
 * where a result opens. The server allows 30 searches a minute, so one is
 * sent when the reader submits it, never while typing.
 */
object ChapterSearch {
    const val MIN_LENGTH = 2

    /** The last page the server answers. */
    const val MAX_PAGE = 1000

    /** The next page is fetched once a row this close to the end is on screen. */
    const val NEAR_END = 8

    const val SCOPE_TITLES = "Titles"
    const val SCOPE_CHAPTERS = "In chapters"
    const val IN_THE_TEXT = "Search in the text"
    const val TOO_SHORT = "Type at least 2 characters."
    const val OFFLINE = "Searching in chapters needs your server."
    const val PROMPT = "Press search on the keyboard to look inside chapters."
    const val SEARCHING = "Searching…"

    fun nothingFound(query: String): String = "No chapters mention “$query”."

    /** Under [MIN_LENGTH] characters (an emoji is one) once trimmed: the server would refuse it. */
    fun isTooShort(typed: String): Boolean = typed.trim().let { it.codePointCount(0, it.length) } < MIN_LENGTH

    /** The server's own words for a refused search (422) and for too many (429); the app's usual text otherwise. */
    fun message(error: ApiError): String {
        val said = (error as? ApiError.Http)?.takeIf { it.status == 422 || it.status == 429 }?.serverMessage
        return said?.takeIf { it.isNotBlank() } ?: error.userMessage
    }

    /** The search last submitted ([query], trimmed; empty before the first) and what came back so far. */
    data class State(
        val query: String = "",
        val results: List<ChapterHit> = emptyList(),
        /** Pages received. */
        val page: Int = 0,
        val hasMore: Boolean = false,
        val loading: Boolean = false,
        val error: String? = null,
    ) {
        /** Whether this is the search for what is typed now. */
        fun isFor(typed: String): Boolean = query.isNotEmpty() && query == typed.trim()

        /** The page to ask for as the list nears its end; null when there is none, one is on its way, or the last one failed. */
        val nextPage: Int? get() = (page + 1).takeIf { page > 0 && hasMore && !loading && error == null && it <= MAX_PAGE }

        /** Asking for a page: the next one, or a failed one again. */
        fun asking(): State = copy(loading = true, error = null)

        /** [answer] added to the results; a chapter an earlier page already had is left out. */
        fun received(answer: ChapterHitsPage): State = copy(
            results = (results + answer.results).distinctBy { it.chapter.id },
            page = page + 1,
            hasMore = answer.hasMore,
            loading = false,
            error = null,
        )

        fun failed(message: String): State = copy(loading = false, error = message)
    }

    /** What the results area shows. */
    sealed interface View {
        /** A line instead of results; [retry]: with "Try again". */
        data class Note(val text: String, val retry: Boolean = false) : View

        /** The results, then a page on its way ([loadingMore]) or why it did not come ([error], with "Try again"). */
        data class Results(val results: List<ChapterHit>, val loadingMore: Boolean, val error: String?) : View
    }

    /**
     * The view for [state] with [typed] in the field. Results stay only while
     * the field holds the search they answer. [offline]: results already here
     * stay readable, anything else needs the server.
     */
    fun view(state: State, typed: String, offline: Boolean): View {
        val current = state.isFor(typed)
        return when {
            current && state.results.isNotEmpty() -> View.Results(state.results, state.loading, state.error)
            offline -> View.Note(OFFLINE)
            isTooShort(typed) -> View.Note(TOO_SHORT)
            !current -> View.Note(PROMPT)
            state.loading -> View.Note(SEARCHING)
            state.error != null -> View.Note(state.error, retry = true)
            else -> View.Note(nothingFound(state.query))
        }
    }

    /**
     * The parts of the excerpt to show in bold: [ChapterHit.matches] in order,
     * without any that reach outside the text, and never half of a
     * surrogate pair (the range grows to hold the whole character).
     */
    fun boldRanges(hit: ChapterHit): List<IntRange> {
        val text = hit.excerpt
        return Highlights.merge(
            hit.matches.mapNotNull { match ->
                if (match.start < 0 || match.length <= 0 || match.start.toLong() + match.length > text.length) return@mapNotNull null
                var start = match.start
                var end = match.start + match.length
                if (splitsPair(text, start)) start--
                if (splitsPair(text, end)) end++
                start until end
            },
        )
    }

    private fun splitsPair(text: String, at: Int): Boolean =
        at in 1 until text.length && Character.isHighSurrogate(text[at - 1]) && Character.isLowSurrogate(text[at])

    /**
     * Where a result opens: [text] is the excerpt from its first match on (so
     * the reader lands on the match itself), [match] the matched words alone.
     */
    data class Passage(val text: String, val match: String)

    /** Null when no text matched (only the title did, or the chapter has no text): the chapter then opens as usual. */
    fun passage(hit: ChapterHit): Passage? {
        val first = boldRanges(hit).firstOrNull() ?: return null
        val match = hit.excerpt.substring(first).trim()
        if (match.isEmpty()) return null
        // The server ends a cut excerpt with " …", which is not in the chapter.
        return Passage(hit.excerpt.substring(first.first).removeSuffix("…").trim(), match)
    }
}
