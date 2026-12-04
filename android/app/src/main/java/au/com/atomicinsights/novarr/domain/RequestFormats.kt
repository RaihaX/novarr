package au.com.atomicinsights.novarr.domain

import java.util.Locale
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.ResultAudiobook
import au.com.atomicinsights.novarr.api.ResultRequested
import au.com.atomicinsights.novarr.api.SearchResult
import au.com.atomicinsights.novarr.domain.Requests.CardAction
import au.com.atomicinsights.novarr.domain.Requests.Medium
import au.com.atomicinsights.novarr.domain.Requests.Status

/**
 * Asking for a book's audiobook (or both) from Requests. Each format is its
 * own request on the server (an audiobook request has medium `audiobook`), so
 * the app sends one POST per chosen format, the book first. Offered only when
 * the server says `audiobook_requests: true`, and only for book results:
 * otherwise nothing here shows and Requests behaves as before.
 */
object RequestFormats {
    /** What a request asks for. [wire] is the POST's `format`; [noun] reads "the book" / "the audiobook". */
    enum class Format(val wire: String, val noun: String, val chip: String) {
        EBOOK("ebook", "book", "Book"),
        AUDIOBOOK("audiobook", "audiobook", "Audiobook"),
    }

    /** The free-text form's medium for the audiobook part (the book part keeps the picker's). */
    const val AUDIOBOOK_MEDIUM = "audiobook"

    /** The choice's heading in the request sheet. */
    const val QUESTION = "What would you like?"

    /** One chip of "What would you like?": [reason] says why it can't be chosen (null when it can). */
    data class Choice(val format: Format, val enabled: Boolean, val reason: String? = null)

    /** Whether [result] offers its audiobook at all: the server takes audiobook requests and it is a book. */
    fun offered(result: SearchResult, audiobookRequests: Boolean): Boolean =
        audiobookRequests && Medium.fromOrNull(result.medium) == Medium.BOOK

    /**
     * The audiobook's state as a card action, read like the book's
     * ([Requests.cardAction]): in the library wins, someone else's open
     * request can be joined (unless [canJoin] is false), else requested.
     * [CardAction.InLibrary] carries the **audiobook** id here. Null when the
     * audiobook isn't offered ([offered]). A book result without an
     * `audiobook` object reads as an audiobook nobody has asked for.
     */
    fun audiobookAction(result: SearchResult, audiobookRequests: Boolean, canJoin: Boolean = true): CardAction? {
        if (!offered(result, audiobookRequests)) return null
        val audiobook = result.audiobook ?: ResultAudiobook()
        val requested = audiobook.requested
        return when {
            audiobook.inLibrary || audiobook.audiobookId != null -> CardAction.InLibrary(audiobook.audiobookId)
            requested == null -> CardAction.Request
            !requested.byMe && canJoin && requested.status.lowercase() in JOINABLE -> CardAction.MeToo
            else -> CardAction.Requested(requested.byMe)
        }
    }

    private val JOINABLE = setOf("pending", "approved")

    /** Why a format can't be asked for, from its card action; null when it can (a new request or "Me too"). */
    fun reason(action: CardAction): String? = when (action) {
        CardAction.Request, CardAction.MeToo -> null
        is CardAction.InLibrary -> "In the library"
        is CardAction.Requested -> if (action.byMe) "You asked for this" else "Requested"
    }

    /**
     * The request sheet's chips for [result], Book then Audiobook; empty
     * (no choice shown, the sheet as before) when the audiobook isn't offered.
     */
    fun choices(result: SearchResult, audiobookRequests: Boolean, canJoin: Boolean = true): List<Choice> {
        val audiobook = audiobookAction(result, audiobookRequests, canJoin) ?: return emptyList()
        val book = Requests.cardAction(result, canJoin)
        return listOf(choice(Format.EBOOK, book), choice(Format.AUDIOBOOK, audiobook))
    }

    private fun choice(format: Format, action: CardAction): Choice = reason(action).let { Choice(format, it == null, it) }

    /** The free-text form's chips: nothing is known about a typed title, so both can be chosen. */
    val FREE_TEXT_CHOICES: List<Choice> = listOf(Choice(Format.EBOOK, true), Choice(Format.AUDIOBOOK, true))

    /** The chips' starting state: Book only (the audiobook when the book can't be asked for); empty when neither can. */
    fun defaultSelection(choices: List<Choice>): Set<Format> {
        val enabled = choices.filter { it.enabled }.map { it.format }
        return when {
            Format.EBOOK in enabled -> setOf(Format.EBOOK)
            Format.AUDIOBOOK in enabled -> setOf(Format.AUDIOBOOK)
            else -> emptySet()
        }
    }

    /** Tapping [format]'s chip: a disabled chip doesn't change, and the last checked one stays checked. */
    fun toggle(selected: Set<Format>, format: Format, choices: List<Choice>): Set<Format> {
        val choice = choices.firstOrNull { it.format == format } ?: return selected
        if (!choice.enabled) return selected
        val chosen = effective(selected, choices).toSet()
        return when {
            format !in chosen -> chosen + format
            chosen.size > 1 -> chosen - format
            else -> chosen
        }
    }

    /** What the confirm sends, in sending order (book first): the checked formats that can still be chosen. */
    fun effective(selected: Set<Format>, choices: List<Choice>): List<Format> =
        Format.entries.filter { f -> f in selected && choices.any { it.format == f && it.enabled } }

    /** The confirm button: "Request book", "Request audiobook" or "Request both". */
    fun confirmLabel(formats: Collection<Format>): String = when {
        Format.EBOOK in formats && Format.AUDIOBOOK in formats -> "Request both"
        Format.AUDIOBOOK in formats -> "Request audiobook"
        else -> "Request book"
    }

    // Outcome

    /**
     * How one format's POST went: [failure] is the refusal's message (null
     * when it worked); [joined]: it joined someone's request; [request]: the
     * request the server sent back (null on failure or when it sent none).
     */
    data class Sent(val format: Format, val joined: Boolean = false, val failure: String? = null, val request: ReaderRequest? = null) {
        val ok: Boolean get() = failure == null
    }

    /**
     * The one line shown after the POSTs: what worked ("Requested the book
     * and the audiobook. You'll hear when the owner decides.", "Joined the
     * request for the audiobook. You'll be told when it's ready."), then the
     * refusal for each part that did not ("The audiobook wasn't requested:
     * <message>"). A lone refusal is just its message.
     *
     * A new request that came back not out yet says so instead of "You'll
     * hear…" ([ComingSoon.notOutYet]): "It isn't out yet…" when it is the
     * only thing done, "They aren't…" when every part is new, not out yet
     * and due the same day, else one sentence per part naming it ("The
     * audiobook isn't out yet…"), after "You'll hear…" for any part that is
     * out. A joined request keeps its own line. [isOwner]: "You decide
     * under To review." instead of "You'll hear…".
     */
    fun outcomeMessage(results: List<Sent>, locale: Locale = Locale.getDefault(), isOwner: Boolean = false): String {
        val decides = OwnerWording.text(OwnerWording.Line.DECIDES, isOwner)
        val done = results.filter { it.ok }
        val failed = results.filterNot { it.ok }
        if (done.isEmpty() && failed.size == 1) return failed.single().failure.orEmpty()
        val sentences = mutableListOf<String>()
        if (done.isNotEmpty()) {
            val createdSent = done.filterNot { it.joined }
            val created = createdSent.map { "the ${it.format.noun}" }
            val joined = done.filter { it.joined }.map { "the ${it.format.noun}" }
            val parts = listOfNotNull(
                created.takeIf { it.isNotEmpty() }?.let { "requested " + it.joinToString(" and ") },
                joined.takeIf { it.isNotEmpty() }?.let { (if (it.size > 1) "joined the requests for " else "joined the request for ") + it.joinToString(" and ") },
            )
            sentences += parts.joinToString(" and ").replaceFirstChar { it.uppercase() } + "."
            val soon = createdSent.filter { s -> s.request?.let(Requests::isUnreleased) == true }
            val days = soon.map { s -> s.request?.let { Requests.releaseDayLabel(it, locale) } }
            when {
                created.isEmpty() -> sentences += Requests.JOINED_NOTICE
                soon.isEmpty() -> sentences += decides
                // The one thing done, and it isn't out: "It isn't out yet…".
                done.size == 1 -> sentences += ComingSoon.notOutYet(days.single())
                // Every part new, none out, the same day: "They aren't out yet…".
                soon.size == done.size && days.distinct().size == 1 -> sentences += ComingSoon.notOutYet(days.first(), plural = true)
                else -> {
                    if (soon.size < createdSent.size) sentences += decides
                    soon.forEachIndexed { i, s -> sentences += ComingSoon.notOutYet(days[i], noun = s.format.noun) }
                }
            }
        }
        failed.forEach { sentences += "The ${it.format.noun} wasn't requested: ${it.failure}" }
        return sentences.joinToString(" ")
    }

    // Cards

    /** After an audiobook request worked (or a 409 `already_requested`): [key]'s audiobook shows as requested ([byMe]: by this account). */
    fun markAudiobookRequested(results: List<SearchResult>, key: String, byMe: Boolean): List<SearchResult> =
        results.map {
            if (it.key != key) it
            else {
                val audiobook = it.audiobook ?: ResultAudiobook()
                it.copy(audiobook = audiobook.copy(requested = ResultRequested(audiobook.requested?.status ?: "pending", byMe)))
            }
        }

    /** After a 409 `in_library` for the audiobook: [key]'s audiobook shows as in the library. */
    fun markAudiobookInLibrary(results: List<SearchResult>, key: String, audiobookId: Int?): List<SearchResult> =
        results.map {
            if (it.key != key) it
            else it.copy(audiobook = (it.audiobook ?: ResultAudiobook()).let { a -> a.copy(inLibrary = true, audiobookId = audiobookId ?: a.audiobookId) })
        }

    /** The extra line or action on a card whose book is already in the library or requested. */
    sealed interface Secondary {
        /** "Ask for the audiobook": a new audiobook request, or joining someone's. */
        data object Ask : Secondary

        /** "Listen": the audiobook is in the library. */
        data class Listen(val audiobookId: Int) : Secondary

        /** Nothing to do, just where the audiobook stands. */
        data class Note(val text: String) : Secondary
    }

    const val ASK_LABEL = "Ask for the audiobook"
    const val LISTEN_LABEL = "Listen"

    /**
     * What a card shows under its own action for the audiobook: nothing on a
     * card that can still be requested (its sheet offers the choice) or when
     * the audiobook isn't offered ([audiobook] null).
     */
    fun secondary(book: CardAction, audiobook: CardAction?): Secondary? {
        if (audiobook == null || book == CardAction.Request) return null
        return when (audiobook) {
            CardAction.Request, CardAction.MeToo -> Secondary.Ask
            is CardAction.InLibrary -> audiobook.novelId?.let { Secondary.Listen(it) } ?: Secondary.Note("Audiobook in the library")
            is CardAction.Requested -> Secondary.Note(if (audiobook.byMe) "Audiobook requested by you" else "Audiobook requested")
        }
    }

    // My requests

    /** Where a row of My requests opens. */
    sealed interface OpenTarget {
        data class Novel(val id: Int) : OpenTarget
        data class Audiobook(val id: Int) : OpenTarget
    }

    /**
     * An audiobook request, once available, opens the audiobook (the book
     * when the server named no audiobook); before that, nothing. Any other
     * request opens its series as before ([Requests.openableNovel]).
     */
    fun openTarget(request: ReaderRequest): OpenTarget? {
        if (!request.isAudiobook) return Requests.openableNovel(request)?.let { OpenTarget.Novel(it) }
        if (Requests.status(request) != Status.AVAILABLE) return null
        return request.audiobookId?.let { OpenTarget.Audiobook(it) } ?: request.novelId?.let { OpenTarget.Novel(it) }
    }

    /** The row's button: "Listen" for an audiobook, else "Open". */
    fun openLabel(target: OpenTarget): String = if (target is OpenTarget.Audiobook) LISTEN_LABEL else "Open"
}
