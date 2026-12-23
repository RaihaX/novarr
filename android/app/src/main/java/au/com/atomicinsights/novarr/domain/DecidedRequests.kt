package au.com.atomicinsights.novarr.domain

import java.time.Duration
import java.time.Instant
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.RequestsPage
import au.com.atomicinsights.novarr.domain.RequestFormats.OpenTarget

/**
 * The owner's "Decided" list, beside the review queue: everyone's requests
 * that are no longer pending (approved, available, declined), as on the
 * website (decidedOnly() and renderDecided() in resources/js). Its pages
 * are GET /requests?scope=all, which holds the pending ones too.
 */
object DecidedRequests {
    /** The two lists of the owner's review part, in the switch's order. */
    enum class ReviewList(val title: String) {
        QUEUE("To review"),
        DECIDED("Decided"),
    }

    const val EMPTY = "Nothing decided yet."

    /** What is loaded so far: [requests] in the server's order (newest request first), up to [page]. */
    data class Loaded(val requests: List<ReaderRequest>, val page: Int, val hasMore: Boolean)

    /** Only what is decided, in the list's own order. */
    fun decidedOnly(requests: List<ReaderRequest>): List<ReaderRequest> =
        requests.filter { Requests.status(it) != Requests.Status.PENDING }

    /**
     * [answer], the server's page [page], added to what is loaded: page 1
     * starts the list again, a later one goes below it. A request made since
     * moves the others down a page, so one already shown is not added twice.
     */
    fun merge(loaded: Loaded?, answer: RequestsPage, page: Int): Loaded {
        val before = if (page <= 1) emptyList() else loaded?.requests.orEmpty()
        return Loaded((before + decidedOnly(answer.requests)).distinctBy { it.id }, page, answer.hasMore)
    }

    /** "decided 3 days ago"; null without a readable time. */
    fun decidedLabel(request: ReaderRequest, now: Instant = Instant.now()): String? {
        val at = Requests.instant(request.decidedAt) ?: return null
        val seconds = Duration.between(at, now).seconds.coerceIn(0, Int.MAX_VALUE.toLong()).toInt()
        return "decided ${LatestPosition.relativeTime(seconds)}"
    }

    /** The line under the title: "Ana Writer · Book · decided 3 days ago", without what is missing. */
    fun caption(request: ReaderRequest, now: Instant = Instant.now()): String = listOfNotNull(
        request.author?.trim()?.takeIf { it.isNotEmpty() },
        Requests.mediumLabel(request.medium).takeIf { it.isNotEmpty() },
        decidedLabel(request, now),
    ).joinToString(" · ")

    /**
     * What the row opens: the audiobook of an audiobook request, else the
     * series, as soon as the server names one (the website's openLink();
     * My requests waits until an audiobook is available).
     */
    fun openTarget(request: ReaderRequest): OpenTarget? =
        request.audiobookId?.takeIf { request.isAudiobook }?.let { OpenTarget.Audiobook(it) }
            ?: request.novelId?.let { OpenTarget.Novel(it) }
}
