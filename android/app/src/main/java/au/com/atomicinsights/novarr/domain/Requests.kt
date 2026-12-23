package au.com.atomicinsights.novarr.domain

import java.time.Instant
import java.time.LocalDate
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.util.Locale
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.FeedItem
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.RequestCandidate
import au.com.atomicinsights.novarr.api.RequestSearch
import au.com.atomicinsights.novarr.api.ResultSource
import au.com.atomicinsights.novarr.api.SearchResult

/**
 * The reader-requests rules the screen and the notifications follow, kept
 * free of Android so they are unit-tested: what a search card offers, the
 * status labels, the review shortlist, Retry-After, and the feed.
 */
object Requests {
    /**
     * The search part's state, kept by the app (per session) so leaving the
     * Requests screen and coming back shows the same search, and a running
     * one is polled again. Times are SystemClock.elapsedRealtime.
     */
    data class SearchMemory(
        val query: String = "",
        val medium: Medium = Medium.DEFAULT,
        val search: RequestSearch? = null,
        val startedAt: Long = 0L,
        val blockedUntil: Long? = null,
        val blockedMessage: String? = null,
    )

    /** How often a running search is asked again. */
    const val POLL_MS = 1_500L

    /** After this long a running search shows "some sources are slow". */
    const val SLOW_AFTER_MS = 10_000L

    /** Longest a note or decline reason may be (the server's limit). */
    const val NOTE_MAX = 500

    /** Longest search query (the server's limit). */
    const val QUERY_MAX = 100

    /** The last Discover shelf page a reader may open (RequestBrowse::MAX_PAGE). */
    const val BROWSE_MAX_PAGE = 10

    /** Longest pasted book link a book search takes (the server's limit). */
    const val LINK_MAX = 2048

    /**
     * The media a reader can request, in the picker's order (the web's):
     * Books first and the default. Wire values stay as the server has them
     * ("novel" is shown as "Web Novels"). Comics only on a server that knows
     * them ([offered]).
     */
    enum class Medium(val wire: String, val title: String, val singular: String) {
        BOOK("book", "Books", "Book"),
        NOVEL("novel", "Web Novels", "Web Novel"),
        MANGA("manga", "Manga", "Manga"),
        COMIC("comic", "Comics", "Comic");

        /** A search takes a pasted Goodreads / Amazon (…) link or an ISBN: books and comics. */
        val takesLinks: Boolean get() = this == BOOK || this == COMIC

        /** Has a Discover shelf (`/requests/browse`): the server has no lists for comics. */
        val hasDiscover: Boolean get() = this != COMIC

        companion object {
            /** The picker's options: Comics only when the server knows them (meta `comics`). */
            fun offered(comics: Boolean): List<Medium> = if (comics) entries else entries - COMIC

            /** The picker's default, and what an unreadable saved choice falls back to. */
            val DEFAULT = BOOK

            /** The medium [raw] names; null for none or one this app doesn't know. */
            fun fromOrNull(raw: String?): Medium? = raw?.trim()?.lowercase()?.let { w -> entries.firstOrNull { it.wire == w } }

            /** The medium [raw] names, else [fallback]. A known medium is never mislabelled. */
            fun from(raw: String?, fallback: Medium = DEFAULT): Medium = fromOrNull(raw) ?: fallback
        }
    }

    /**
     * A request's medium as a label ("Book", "Web Novel", "Manga"); a medium
     * this app doesn't know yet is shown by its own name, never as another.
     * An audiobook request reads "Audiobook" (it is not a search medium:
     * readers find it under Books).
     */
    fun mediumLabel(raw: String?): String =
        if (raw?.trim()?.lowercase() == RequestFormats.AUDIOBOOK_MEDIUM) "Audiobook"
        else Medium.fromOrNull(raw)?.singular ?: raw?.trim()?.takeIf { it.isNotEmpty() }?.replaceFirstChar { it.uppercase() }.orEmpty()

    // The search field

    /** The search field's placeholder for [medium]. */
    fun placeholder(medium: Medium): String = when (medium) {
        Medium.BOOK -> "Title, author, ISBN — or paste a Goodreads / Amazon link"
        Medium.NOVEL -> "A web novel to request"
        Medium.MANGA -> "A manga to request"
        Medium.COMIC -> "Title, author, ISBN — or paste a Goodreads / Amazon link"
    }

    /** Hosts a book link may be pasted from (the server's BookLinkReader::HOSTS, loosely). */
    private val BOOK_HOSTS = listOf(
        Regex("^(www\\.|m\\.)?goodreads\\.com$"),
        Regex("^(www\\.|smile\\.)?amazon\\.[a-z.]{2,7}$"),
        Regex("^(www\\.)?audible\\.[a-z.]{2,7}$"),
        Regex("^(www\\.)?hardcover\\.app$"),
        Regex("^books\\.google\\.[a-z.]{2,7}$"),
        Regex("^(www\\.)?openlibrary\\.org$"),
    )
    private val SCHEME = Regex("^[a-z][a-z0-9+.-]*://", RegexOption.IGNORE_CASE)
    private val BARE_HOST = Regex("^([a-z0-9-]+(\\.[a-z0-9-]+)*\\.[a-z]{2,})(/\\S*)?$", RegexOption.IGNORE_CASE)

    /**
     * Whether [text] is a link rather than a title, as the server decides
     * (BookLinkReader::looksLikeUrl): no spaces, and a scheme, or a "www." /
     * book-site host. "Dr.Stone/Reboot" stays a title.
     */
    fun looksLikeUrl(text: String): Boolean {
        val t = text.trim()
        if (t.isEmpty() || t.any { it.isWhitespace() }) return false
        if (SCHEME.containsMatchIn(t)) return true
        val host = BARE_HOST.matchEntire(t)?.groupValues?.get(1)?.lowercase() ?: return false
        return host.startsWith("www.") || BOOK_HOSTS.any { it.matches(host) }
    }

    /** Whether [text] is an ISBN-10 or ISBN-13 (hyphens and spaces allowed, an "ISBN" prefix too; no checksum). */
    fun looksLikeIsbn(text: String): Boolean {
        var raw = text.trim()
        if (raw.startsWith("isbn", ignoreCase = true)) raw = raw.substring(4).trimStart(':', ' ')
        if (raw.isEmpty() || raw.any { !(it.isDigit() || it == '-' || it == ' ' || it == 'X' || it == 'x') }) return false
        val digits = raw.filter { it != '-' && it != ' ' }
        return when (digits.length) {
            10 -> digits.take(9).all(Char::isDigit) && (digits.last().isDigit() || digits.last() in "Xx")
            13 -> digits.all(Char::isDigit) && (digits.startsWith("978") || digits.startsWith("979"))
            else -> false
        }
    }

    /** How long the field may get for [text]: a pasted link up to [LINK_MAX], anything else [QUERY_MAX]. */
    fun queryLimit(text: String): Int = if (looksLikeUrl(text)) LINK_MAX else QUERY_MAX

    /** The text a search sends: trimmed, spaces collapsed, cut to its limit. */
    fun searchText(text: String): String {
        val t = text.trim().replace(Regex("\\s+"), " ")
        return t.take(queryLimit(t))
    }

    /** The muted line under the search field for what is typed; null when there is nothing to say. */
    fun queryHint(medium: Medium, text: String): String? = when {
        looksLikeUrl(text) && medium == Medium.BOOK -> "Novarr reads the book from this page (Goodreads, Amazon, Hardcover, Google Books or Open Library)."
        looksLikeUrl(text) && medium == Medium.COMIC -> "Novarr reads the comic from this page (Goodreads, Amazon, Hardcover, Google Books or Open Library)."
        looksLikeUrl(text) -> "Links work for books and comics only. Switch to Books or Comics, or type a title."
        looksLikeIsbn(text) && medium.takesLinks -> "Searching by ISBN."
        else -> null
    }

    /**
     * "Scion #1", "Scion #1.5", or just "Scion"; null without a series.
     * [index] as sent: "1", "1.0" and 1.0 all read as 1.
     */
    fun seriesLabel(series: String?, index: String?): String? {
        val name = series?.trim()?.takeIf { it.isNotEmpty() } ?: return null
        val number = index?.trim()?.takeIf { it.isNotEmpty() }?.let { raw ->
            raw.toDoubleOrNull()?.takeIf { it.isFinite() }?.let { if (it == Math.floor(it)) it.toLong().toString() else it.toString() } ?: raw
        }
        return if (number == null) name else "$name #$number"
    }

    /** A wanted book request's line: no ePub yet, the owner is looking for it (the owner's own: [OwnerWording.Line.WANTED]). */
    val WANTED_LINE = OwnerWording.Line.WANTED.reader

    /** Whether a request shows [WANTED_LINE]: a wanted book still open (pending or approved, not yet available). */
    fun showsWanted(request: ReaderRequest): Boolean =
        request.wanted && status(request).let { it == Status.PENDING || it == Status.APPROVED }

    /** The screen's three parts; a notification names the one to open. */
    enum class Section { SEARCH, MINE, REVIEW;

        companion object {
            fun from(raw: String?): Section = entries.firstOrNull { it.name == raw } ?: SEARCH
        }
    }

    // Search cards

    /** The one action a search result's card offers. */
    sealed interface CardAction {
        /** Nobody has asked for it: "Request". */
        data object Request : CardAction

        /** Already in the library: "In library" opens it (when the server said which series). */
        data class InLibrary(val novelId: Int?) : CardAction

        /** Someone else's open request: "Me too" joins it (told when it's ready). */
        data object MeToo : CardAction

        /** An open request exists: "Requested by you" or "Requested", disabled. */
        data class Requested(val byMe: Boolean) : CardAction
    }

    /** The statuses of someone else's request that "Me too" can join. */
    private val JOINABLE = setOf("pending", "approved")

    /**
     * In the library wins over requested (an approved request becomes a
     * series). Someone else's pending or approved request offers "Me too",
     * unless [canJoin] is false: the server turned a "Me too" down as
     * `already_requested` (an older server that can't join requests).
     */
    fun cardAction(result: SearchResult, canJoin: Boolean = true): CardAction {
        val requested = result.requested
        return when {
            result.inLibrary || result.novelId != null -> CardAction.InLibrary(result.novelId)
            requested == null -> CardAction.Request
            !requested.byMe && canJoin && requested.status.lowercase() in JOINABLE -> CardAction.MeToo
            else -> CardAction.Requested(requested.byMe)
        }
    }

    /** The card's button text. */
    fun cardActionLabel(action: CardAction): String = when (action) {
        CardAction.Request -> "Request"
        CardAction.MeToo -> "Me too"
        is CardAction.InLibrary -> "In library"
        is CardAction.Requested -> if (action.byMe) "Requested by you" else "Requested"
    }

    /** The snackbar after "Me too" joined a request. */
    const val JOINED_NOTICE = "You'll be told when it's ready."

    /** "On MangaDex, MangaSee +2": the first [shown] distinct source names; empty with none. */
    fun sourcesLabel(sources: List<ResultSource>, shown: Int = 2): String {
        val names = sources.map { it.sourceName.ifBlank { it.source } }.filter { it.isNotBlank() }.distinct()
        if (names.isEmpty()) return ""
        val more = names.size - shown
        return "On " + names.take(shown).joinToString(", ") + if (more > 0) " +$more" else ""
    }

    /** "Couldn't reach: X, Y." for the sources a search skipped; null when none were. */
    fun skippedLabel(names: List<String>): String? {
        val distinct = names.filter { it.isNotBlank() }.distinct()
        return if (distinct.isEmpty()) null else "Couldn't reach: ${distinct.joinToString(", ")}."
    }

    /** A search's empty state: what it says, and whether "Try again" is its main action. */
    data class EmptySearch(val title: String, val body: String, val retry: Boolean)

    /**
     * No results. When a source could not be reached ([skipped] names), the
     * search can't say the title doesn't exist: it says which sources it
     * missed and offers to try again. Only when every source answered is it
     * "Nothing found". [isOwner]: the owner reads what they can do instead of "ask the owner".
     */
    fun emptySearch(query: String, skipped: List<String>, isOwner: Boolean = false): EmptySearch {
        val names = skipped.map { it.trim() }.filter { it.isNotEmpty() }.distinct()
        if (names.isEmpty()) {
            return EmptySearch("Nothing found for “$query”", OwnerWording.text(OwnerWording.Line.NOTHING_FOUND, isOwner), retry = false)
        }
        val list = if (names.size == 1) names[0] else names.dropLast(1).joinToString(", ") + " and " + names.last()
        return EmptySearch("Couldn't reach $list.", "It may be there: try again in a moment, or request it anyway.", retry = true)
    }

    /**
     * Marks [key] as requested by this account after a successful request
     * (or "Me too"), so its card updates at once; a joined request keeps its
     * status.
     */
    fun markRequested(results: List<SearchResult>, key: String): List<SearchResult> = markTaken(results, key, byMe = true)

    /** Marks [key] as requested ([byMe]: by this account), e.g. after 409 `already_requested`. */
    fun markTaken(results: List<SearchResult>, key: String, byMe: Boolean): List<SearchResult> =
        results.map {
            if (it.key == key) it.copy(requested = au.com.atomicinsights.novarr.api.ResultRequested(it.requested?.status ?: "pending", byMe)) else it
        }

    // Request status

    enum class Status(val label: String) {
        PENDING("Pending"),
        APPROVED("Approved — downloading"),
        AVAILABLE("Available"),
        DECLINED("Declined"),
        UNKNOWN("Unknown");

        companion object {
            fun from(raw: String?): Status = when (raw?.lowercase()) {
                "pending" -> PENDING
                "approved" -> APPROVED
                "available" -> AVAILABLE
                "declined" -> DECLINED
                else -> UNKNOWN
            }
        }
    }

    fun status(request: ReaderRequest): Status = Status.from(request.status)

    /** "Declined: Not licensed in English." or just "Declined". */
    fun statusLine(request: ReaderRequest): String {
        val status = status(request)
        val reason = request.declineReason?.trim().orEmpty()
        return if (status == Status.DECLINED && reason.isNotEmpty()) "${status.label}: $reason" else status.label
    }

    /**
     * "2 of 5 pending": this account's own pending requests against the
     * limit (joined ones don't count, nor do those not out yet: Coming soon
     * requests are outside the limit). Null without a limit (the admin) and
     * while none is pending.
     */
    fun pendingLabel(mine: List<ReaderRequest>, limit: Int?): String? {
        if (limit == null || limit <= 0) return null
        val pending = mine.count { !it.isFollower && status(it) == Status.PENDING && !isUnreleased(it) }
        return if (pending == 0) null else "$pending of $limit pending"
    }

    /** The action on a row of My requests. */
    enum class MineAction { NONE, CANCEL, LEAVE }

    /**
     * Cancel your own pending request (when the server allows). Leave one you
     * joined with "Me too" whenever the server allows (`can_cancel`: pending
     * or approved, not yet available); a server that doesn't say: while
     * pending only. Nothing otherwise.
     */
    fun mineAction(request: ReaderRequest): MineAction {
        val pending = status(request) == Status.PENDING
        return when {
            request.isFollower -> if (request.canCancel ?: pending) MineAction.LEAVE else MineAction.NONE
            pending && request.canCancel == true -> MineAction.CANCEL
            else -> MineAction.NONE
        }
    }

    /**
     * The review card's "Also wanted by Ana, Ben" (the admin view's
     * followers), "Also wanted by Ana and 2 more readers" when the count is
     * higher than the names given, "Also wanted by 3 readers" with only the
     * count; null when nobody joined.
     */
    fun alsoWantedLabel(request: ReaderRequest): String? {
        val names = request.followers.mapNotNull { it.name?.trim()?.takeIf(String::isNotEmpty) }.distinct()
        val count = followerCount(request)
        if (names.isEmpty()) return alsoWantedCountLabel(request)
        val more = count - names.size
        return if (more > 0) "Also wanted by ${names.joinToString(", ")} and ${readers(more, "more ")}"
        else "Also wanted by ${names.joinToString(", ")}"
    }

    /** "Also wanted by 3 readers": only how many joined, no names (the Decided list); null when nobody did. */
    fun alsoWantedCountLabel(request: ReaderRequest): String? =
        followerCount(request).takeIf { it > 0 }?.let { "Also wanted by ${readers(it)}" }

    private fun followerCount(request: ReaderRequest) = maxOf(request.alsoWantedBy, request.followers.size)

    /** Who asked and when, on the owner's lists: "Ana requested · 3 Nov 2026". */
    fun askedLabel(request: ReaderRequest, zone: ZoneId = ZoneId.systemDefault()): String {
        val who = request.requestedBy?.name?.takeIf { it.isNotBlank() } ?: "A reader"
        return listOfNotNull("$who requested", date(request.createdAt, zone)).joinToString(" · ")
    }

    private fun readers(n: Int, prefix: String = "") = if (n == 1) "1 ${prefix}reader" else "$n ${prefix}readers"

    /** "Open" goes to the series once it is available (or approved, as soon as it exists). */
    fun openableNovel(request: ReaderRequest): Int? =
        request.novelId?.takeIf { status(request) == Status.AVAILABLE || status(request) == Status.APPROVED }

    // Review (the admin view)

    /** Everyone's pending requests, oldest first (the list comes newest first). */
    fun reviewQueue(requests: List<ReaderRequest>): List<ReaderRequest> =
        requests.filter { status(it) == Status.PENDING }
            .distinctBy { it.id }
            .sortedWith(compareBy<ReaderRequest> { instant(it.createdAt) ?: Instant.MAX }.thenBy { it.id })

    /**
     * The shortlist as shown: the server's order (best first) with the
     * candidates that failed to check moved last. Bare source names (the
     * reader view) are not a shortlist.
     */
    fun shortlist(candidates: List<RequestCandidate>): List<RequestCandidate> {
        val detailed = candidates.filter { it.isDetailed }
        return detailed.filter { selectable(it) } + detailed.filterNot { selectable(it) }
    }

    /** A candidate that failed to check can't be chosen. */
    fun selectable(candidate: RequestCandidate): Boolean = candidate.isDetailed && candidate.error.isNullOrBlank()

    /**
     * The candidate index approve sends: [chosen] while it is still a
     * selectable candidate, else the best one; null when none can be chosen.
     */
    fun selectedCandidate(candidates: List<RequestCandidate>, chosen: Int?): Int? {
        val usable = shortlist(candidates).filter(::selectable)
        return usable.firstOrNull { it.index == chosen }?.index ?: usable.firstOrNull()?.index
    }

    /**
     * Whether the owner can approve [request] from the app. An audiobook
     * request can't: the server fills it on its own once its audiobook is
     * downloaded or dropped into the audiobooks inbox (approving it without
     * an audiobook is refused, 422 `audiobook_inbox`). Decline still works.
     */
    fun approvableInApp(request: ReaderRequest): Boolean = reviewWay(request) == ReviewWay.IN_APP

    /** The review card's line for a request the app can't approve ([approvableInApp]). */
    const val AUDIOBOOK_REVIEW_NOTE = "Added when its audiobook arrives: find it from Manage audiobooks on the web."
    const val UPLOAD_REVIEW_NOTE = "Uploaded files are checked on the website."
    const val WANTED_BOOK_REVIEW_NOTE = "Requested books are added from an ePub on the website."
    const val OPEN_ON_WEBSITE = "Open on the website"

    /** How the owner settles a pending request: here, or on a website page. */
    enum class ReviewWay { IN_APP, UPLOAD_ON_WEBSITE, WANTED_BOOK_ON_WEBSITE, AUDIOBOOK }

    /**
     * A book request can't be approved through the API either: an uploaded
     * ePub is matched and added on its review page, and a book asked for by
     * title is added by uploading its ePub there (approve without a novel_id
     * is refused, 422 `review_upload`). An audiobook see [approvableInApp].
     */
    fun reviewWay(request: ReaderRequest): ReviewWay = when {
        request.isAudiobook -> ReviewWay.AUDIOBOOK
        request.isBook && request.wanted -> ReviewWay.WANTED_BOOK_ON_WEBSITE
        request.isBook -> ReviewWay.UPLOAD_ON_WEBSITE
        else -> ReviewWay.IN_APP
    }

    /** The line that replaces Approve on a card [reviewWay] sends elsewhere; null for [ReviewWay.IN_APP]. */
    fun reviewNote(request: ReaderRequest): String? = when (reviewWay(request)) {
        ReviewWay.IN_APP -> null
        ReviewWay.UPLOAD_ON_WEBSITE -> UPLOAD_REVIEW_NOTE
        ReviewWay.WANTED_BOOK_ON_WEBSITE -> WANTED_BOOK_REVIEW_NOTE
        ReviewWay.AUDIOBOOK -> AUDIOBOOK_REVIEW_NOTE
    }

    /** The website page for "Open on the website": only for a card settled there, and only an http(s) address. */
    fun websiteReviewUrl(request: ReaderRequest): String? {
        if (approvableInApp(request)) return null
        val url = request.reviewUrl?.trim().orEmpty()
        return url.takeIf { it.startsWith("https://", ignoreCase = true) || it.startsWith("http://", ignoreCase = true) }
    }

    const val APPROVE_OFFLINE = "You're offline."
    const val APPROVE_NEEDS_URL = "Paste the series page to approve."
    const val APPROVE_NEEDS_CHOICE = "Choose one of the results to approve."

    /**
     * The one line under a card's buttons that says why Approve is disabled;
     * null while it can be pressed, or while the card is busy (its spinner
     * says enough). Mirrors the button's `enabled` rule.
     */
    fun approveBlockedReason(online: Boolean, busy: Boolean, needsUrl: Boolean, url: String, selected: Int?): String? = when {
        busy -> null
        !online -> APPROVE_OFFLINE
        needsUrl && url.isBlank() -> APPROVE_NEEDS_URL
        !needsUrl && selected == null -> APPROVE_NEEDS_CHOICE
        else -> null
    }

    /** No candidate to choose (a free-text request, or every source failed): approve takes a series page URL instead. */
    fun needsUrl(request: ReaderRequest): Boolean = shortlist(request.candidates).none(::selectable)

    /** A manga shortlist still being ranked in the background ("ranking…"). */
    fun rankingPending(request: ReaderRequest): Boolean =
        request.isManga && request.candidatesRankedAt == null && request.candidates.any { it.isDetailed }

    /** The muted line under a candidate: "120 chapters · up to 121 · 2 gaps · EN, ES · updated 3 Nov 2026". */
    fun candidateDetails(candidate: RequestCandidate, zone: ZoneId = ZoneId.systemDefault()): String = buildList {
        (candidate.chaptersAvailable ?: candidate.chapters)?.let { add(if (it == 1) "1 chapter" else "$it chapters") }
        candidate.highestChapter?.let(::trimNumber)?.takeIf { it.isNotBlank() }?.let { add("up to $it") }
        candidate.gaps?.takeIf { it > 0 }?.let { add(if (it == 1) "1 gap" else "$it gaps") }
        if (candidate.languages.isNotEmpty()) add(candidate.languages.joinToString(", ") { it.uppercase() })
        date(candidate.updatedAt, zone)?.let { add("updated $it") }
    }.joinToString(" · ")

    /** Whether the signed-in account is the admin but this address can't decide (the public address). */
    fun decidesElsewhere(isAdmin: Boolean, canDecide: Boolean): Boolean = isAdmin && !canDecide

    // Errors

    /** The server's `message` verbatim when it sent one, else the app's usual wording. */
    fun message(error: Throwable): String {
        val api = ApiError.from(error)
        return (api as? ApiError.Http)?.serverMessage ?: api.userMessage
    }

    /** The `code` of a refused action (`duplicate`, `search_busy`, ...). */
    fun code(error: Throwable): String? = (error as? ApiError.Http)?.code

    // Dates

    fun instant(raw: String?): Instant? = raw?.let { runCatching { OffsetDateTime.parse(it).toInstant() }.getOrNull() }

    /** "3 Nov 2026" in [zone] ([Dates.day]); null for none or an unreadable value. */
    fun date(raw: String?, zone: ZoneId = ZoneId.systemDefault()): String? = Dates.day(raw, zone)

    /**
     * A pending request for a title that is not out yet: "Not out yet · out
     * 12 Mar 2027" (the release date in [locale]), or just "Not out yet"
     * without a readable date. Null otherwise (released, not pending, or an
     * older server that doesn't say).
     */
    fun unreleasedLine(request: ReaderRequest, locale: Locale = Locale.getDefault()): String? {
        if (!isUnreleased(request)) return null
        val day = releaseDayLabel(request, locale) ?: return UNRELEASED
        return "$UNRELEASED · out $day"
    }

    const val UNRELEASED = "Not out yet"

    /** A pending request for a title that is not out yet (what [unreleasedLine] and Coming soon go by). */
    fun isUnreleased(request: ReaderRequest): Boolean = request.unreleased && status(request) == Status.PENDING

    /** The release day ("YYYY-MM-DD", anything after it ignored); null for none or an unreadable value. */
    fun releaseDay(request: ReaderRequest): LocalDate? =
        request.releaseDate?.trim()?.takeIf { it.length >= 10 }
            ?.let { runCatching { LocalDate.parse(it.substring(0, 10)) }.getOrNull() }

    /** The release day as "12 Mar 2027" in [locale]; null without a readable one. */
    fun releaseDayLabel(request: ReaderRequest, locale: Locale = Locale.getDefault()): String? =
        releaseDay(request)?.let { Dates.day(it, locale) }

    private fun trimNumber(raw: String): String = raw.trim().removeSuffix(".0")
}

/**
 * Retry-After from a 429: seconds or an HTTP date. The search button stays
 * disabled until then.
 */
object RetryAfter {
    /** Used when a 429 carries no (or an unreadable) Retry-After. */
    const val DEFAULT_SECONDS = 5L

    /** Never wait longer than this, whatever the header says. */
    const val MAX_SECONDS = 3_600L

    /** Seconds to wait, at least 1, at most [MAX_SECONDS]. [nowMs] is the wall clock (for an HTTP date). */
    fun seconds(header: String?, nowMs: Long): Long {
        val raw = header?.trim().orEmpty()
        val parsed = raw.toLongOrNull()
            ?: runCatching {
                val at = ZonedDateTime.parse(raw, DateTimeFormatter.RFC_1123_DATE_TIME).toInstant().toEpochMilli()
                // Round up: a date one and a half seconds away waits two.
                (at - nowMs + 999) / 1000
            }.getOrNull()
            ?: DEFAULT_SECONDS
        return parsed.coerceIn(1, MAX_SECONDS)
    }

    /** Whole seconds left until [untilMs] at [nowMs] (rounded up); 0 once it has passed. */
    fun remaining(untilMs: Long?, nowMs: Long): Long =
        if (untilMs == null || nowMs >= untilMs) 0 else (untilMs - nowMs + 999) / 1000
}

/**
 * The notification feed (GET /notifications?since=). The cursor is opaque:
 * it is stored, with the newest item id handled, only after the items were
 * shown (posted, or counted for the in-app badge), so an item is never
 * handled twice and a failed run simply gets the same items again.
 */
object RequestFeed {
    const val KIND_NEW = "request_new"
    const val KIND_APPROVED = "request_approved"
    const val KIND_DECLINED = "request_declined"
    const val KIND_AVAILABLE = "request_available"

    /** At most this many pages per poll (100 items each). */
    const val MAX_PAGES = 5

    /** Notification ids for feed items: this base plus the item id, wrapped. */
    const val NOTIFICATION_BASE = 10_000
    private const val NOTIFICATION_SPAN = 1_000_000

    /** Items newer than [lastId] (null: none handled yet), oldest first, each once. */
    fun fresh(items: List<FeedItem>, lastId: Long?): List<FeedItem> =
        items.filter { lastId == null || it.id > lastId }.distinctBy { it.id }.sortedBy { it.id }

    /** The newest item id handled after [items]; never moves back. */
    fun lastId(previous: Long?, items: List<FeedItem>): Long? =
        listOfNotNull(previous, items.maxOfOrNull { it.id }).maxOrNull()

    /**
     * Where tapping an item goes: the review part for a new request; the
     * audiobook when the item names one (an audiobook request whose
     * audiobook is here), else the series once available; else My requests.
     */
    data class Target(val section: Requests.Section, val novelId: Int? = null, val audiobookId: Int? = null)

    fun target(item: FeedItem): Target = when {
        item.kind == KIND_NEW -> Target(Requests.Section.REVIEW)
        item.audiobookId != null -> Target(Requests.Section.MINE, audiobookId = item.audiobookId)
        item.kind == KIND_AVAILABLE -> Target(Requests.Section.MINE, item.novelId)
        else -> Target(Requests.Section.MINE)
    }

    /** Where a group of items goes: the review part if any is a new request, else My requests. */
    fun target(items: List<FeedItem>): Target =
        if (items.any { it.kind == KIND_NEW }) Target(Requests.Section.REVIEW) else Target(Requests.Section.MINE)

    /** A kind this app knows how to show; anything newer is skipped (and still counted as handled). */
    fun known(item: FeedItem): Boolean = item.kind in setOf(KIND_NEW, KIND_APPROVED, KIND_DECLINED, KIND_AVAILABLE)

    fun notificationId(itemId: Long): Int = NOTIFICATION_BASE + Math.floorMod(itemId, NOTIFICATION_SPAN.toLong()).toInt()

    /** The group summary's title: "3 request updates". */
    fun summaryTitle(count: Int): String = if (count == 1) "1 request update" else "$count request updates"
}

/**
 * When the one periodic background worker runs and which checks it runs.
 * The worker runs at the shortest period of the enabled checks (hourly with
 * request notifications on, else every 12 hours); a check with a longer
 * period keeps its own spacing by its last successful run.
 */
object BackgroundSchedule {
    const val HOUR_MS = 60 * 60 * 1000L

    data class Spec(val key: String, val enabled: Boolean, val periodMs: Long, val lastRunMs: Long?)

    /** The worker's interval: the shortest enabled period; null when nothing is enabled (no work). */
    fun intervalMs(specs: List<Spec>): Long? = specs.filter { it.enabled }.minOfOrNull { it.periodMs }

    /**
     * Whether a check is due at [now]. Periodic work wanders inside its
     * window, so half the worker's interval is allowed as slack: hourly, a
     * 12-hour check runs on the first run at least 11.5 hours after its last.
     * Never run, or the clock went back: due.
     */
    fun due(spec: Spec, now: Long, intervalMs: Long): Boolean {
        if (!spec.enabled) return false
        val last = spec.lastRunMs ?: return true
        if (now < last) return true
        return now - last >= spec.periodMs - intervalMs / 2
    }

    /** The keys of the checks to run now, in order. */
    fun dueChecks(specs: List<Spec>, now: Long): List<String> {
        val interval = intervalMs(specs) ?: return emptyList()
        return specs.filter { due(it, now, interval) }.map { it.key }
    }
}
