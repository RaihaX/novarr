package au.com.atomicinsights.novarr.domain

import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.intOrNull
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.BookMatches

/**
 * Owner only: an audiobook Novarr could not link to a book ("unmatched"),
 * matched from the app the way the website's "Match to a book" panel does it
 * (resources/views/audiobooks/manage.blade.php): a Title box and an Author
 * box search the library, "It's this one" links a book, "Ask for the ebook"
 * makes a book request the audiobook is matched to when it arrives, and
 * "Keep it on its own" leaves it standalone. The wording lives here.
 */
object AudiobookMatch {
    // Where it starts (the player and Listen)
    const val ACTION = "Match to a book"
    const val NOT_MATCHED = "Not matched"
    const val NOT_MATCHED_ROW = "Not matched to a book"
    const val ASKED_ROW = "Ebook asked for. It is matched when the ebook arrives."

    // The Match to a book screen
    const val TITLE_LABEL = "Title"
    const val AUTHOR_LABEL = "Author"
    const val SEARCH = "Search"
    const val CLOSEST = "Closest matches"
    const val NO_MATCH = "No book in the library matches."
    const val NO_MATCH_HINT = "Try another title or author, or ask for the ebook below."
    const val NO_MATCH_HINT_ASKED = "Try another title or author."
    const val HAS_AUDIOBOOK = "Has an audiobook"
    const val PICK = "It's this one"
    const val ASK = "Ask for the ebook"
    const val ASK_HINT = "Asks for this book using the title and author above. The audiobook is matched to it when it arrives."
    const val KEEP = "Keep it on its own"
    const val KEPT = "Kept on its own."
    const val NO_AUTHOR = "No author in its tags"
    const val FAILED_TITLE = "Couldn't search the library"
    const val ASKED_DONE = "Ebook asked for."

    /** A 404 from `book-matches` or `ask-ebook`: the server predates matching from the app. */
    const val NEEDS_NEWER_SERVER = "This server can't match audiobooks from the app yet — update Novarr."

    /** A 404 with `code: audiobook_missing` from any audiobook endpoint: the audiobook was removed. */
    const val AUDIOBOOK_MISSING = "This audiobook is no longer in the library."
    const val MISSING_TITLE = "Audiobook removed"

    /** The failure card's heading: a removed audiobook is not a search that failed. */
    fun failedTitle(failure: String?): String = if (failure == AUDIOBOOK_MISSING) MISSING_TITLE else FAILED_TITLE

    /** The line that replaces "Ask for the ebook" while the ebook is awaited. */
    fun asked(title: String?): String =
        title?.trim()?.takeIf { it.isNotEmpty() }?.let { "Ebook asked for: “$it”. It is matched when it arrives." }
            ?: "Ebook asked for. It is matched when it arrives."

    /** The short confirmation once it is matched. */
    fun matched(bookTitle: String): String = "Matched to “$bookTitle”"

    /** "It's this one" for [bookTitle], as TalkBack reads it. */
    fun pickDescription(bookTitle: String): String = "$PICK: $bookTitle"

    /**
     * Whether the owner is offered "Match to a book" for [audiobook]: no book,
     * and not kept on its own. A server that predates `status` sends none:
     * every audiobook without a book counts. Kept on its own is `ready` with
     * no book (AudiobookMatcher on the server), so only `unmatched` counts.
     */
    fun needsMatch(audiobook: AudiobookSummary): Boolean =
        audiobook.novelId == null && (audiobook.status == null || audiobook.status.equals("unmatched", ignoreCase = true))

    /** "Brent Weeks · 9 h 12 min" under the audiobook's title at the top of the screen. */
    fun about(audiobook: AudiobookSummary): String =
        listOfNotNull(audiobook.authorOrNull ?: NO_AUTHOR, audiobook.durationMs.takeIf { it > 0 }?.let(ListeningSync::length))
            .joinToString(" · ")

    /** The line under "No book in the library matches.": asking is only suggested while the ebook is not asked for yet. */
    fun noMatchHint(results: BookMatches): String = if (results.askedEbook != null) NO_MATCH_HINT_ASKED else NO_MATCH_HINT

    /** "Closest matches" above the books: there are some, and they do not match every word. */
    fun closest(results: BookMatches): Boolean = !results.exact && results.books.isNotEmpty()

    /** "Ask for the ebook" is the primary button when no book matches every word (none, or only the closest). */
    fun askIsPrimary(results: BookMatches): Boolean = results.books.isEmpty() || !results.exact

    /** A refused ask (422): the server's [message], and the book it says is already in the library. */
    data class Refusal(val message: String, val inLibraryNovelId: Int?)

    /** Reads a refused `ask-ebook`; null for anything that is not a refusal with a message (shown as an error instead). */
    fun refusal(error: ApiError): Refusal? {
        if (error !is ApiError.Http || error.status != 422) return null
        val message = error.serverMessage?.takeIf { it.isNotBlank() } ?: return null
        val novelId = if (error.code == "in_library") {
            (error.body?.get("novel_id") as? JsonPrimitive)?.takeIf { it !is JsonNull }?.let { it.intOrNull ?: it.content.toIntOrNull() }
        } else {
            null
        }
        return Refusal(message, novelId)
    }

    /**
     * What a failed call shows: the server's own sentence for a 422, else the
     * usual message. A 404 with `code: audiobook_missing`, from any endpoint
     * ([newEndpoint] or not), means the audiobook was removed from the library.
     * Any other 404 from the two new endpoints ([newEndpoint]) is the
     * newer-server line (an old server's route-not-found has no code); from
     * `match` (as old as audiobooks) it is not.
     */
    fun message(error: ApiError, newEndpoint: Boolean = true): String = when {
        error is ApiError.Http && error.status == 404 && error.code == "audiobook_missing" -> AUDIOBOOK_MISSING
        newEndpoint && error is ApiError.Http && error.status == 404 -> NEEDS_NEWER_SERVER
        error is ApiError.Http && error.status == 422 && !error.serverMessage.isNullOrBlank() -> error.serverMessage
        else -> error.userMessage
    }
}

/**
 * What the Match to a book screen did to audiobook [audiobookId]: [message]
 * to confirm ("" when there is nothing to say), [matched] when it closed
 * matched or kept on its own (the ebook only asked for: false).
 */
data class AudiobookMatchOutcome(val audiobookId: Int, val message: String, val matched: Boolean)
