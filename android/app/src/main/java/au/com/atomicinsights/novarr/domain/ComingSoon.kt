package au.com.atomicinsights.novarr.domain

import java.util.Locale
import au.com.atomicinsights.novarr.api.ReaderRequest

/**
 * "Coming soon": a pending request for a title that is not out yet
 * ([Requests.isUnreleased]) is not looked for until its release day, so My
 * requests and the owner's Review show those in a group of their own, and
 * the line after requesting one says so. Any kind of request can be one
 * (book, audiobook, comic, web novel, manga).
 */
object ComingSoon {
    /** The group's header. */
    const val HEADER = "Coming soon"

    /** My requests: the header over the rest of the list, shown only with a Coming soon group above it. */
    const val MINE_REST_HEADER = "Other requests"

    /** Review: the header over the pending queue, shown only with a Coming soon group below it. */
    const val REVIEW_QUEUE_HEADER = "To review"

    /** What happens next with a new request that is out (the owner's own: [OwnerWording.Line.DECIDES]). */
    val OWNER_DECIDES = OwnerWording.Line.DECIDES.reader

    /** The line after a new request that is out (or a server that doesn't say). */
    val REQUESTED_NOTICE = "Requested. $OWNER_DECIDES"

    /** A list split in two: [comingSoon] soonest release first, [rest] in the list's own order. */
    data class Split(val comingSoon: List<ReaderRequest>, val rest: List<ReaderRequest>) {
        val hasComingSoon: Boolean get() = comingSoon.isNotEmpty()
    }

    /**
     * Takes the Coming soon requests out of [requests]: soonest release
     * first, a missing or unreadable date last, the list's own order between
     * equals (a stable sort). Everything else stays in [Split.rest] as it was.
     */
    fun split(requests: List<ReaderRequest>): Split {
        val (soon, rest) = requests.partition(Requests::isUnreleased)
        return Split(soon.sortedWith(compareBy(nullsLast()) { Requests.releaseDay(it) }), rest)
    }

    /** "Coming soon", or "Coming soon (2)" with a [count] (the owner's Review). */
    fun header(count: Int? = null): String = if (count == null) HEADER else "$HEADER ($count)"

    /**
     * The sentence for requests that are not out yet: "It isn't out yet (out
     * 12 Mar 2027), so it's under Coming soon and will be looked for from
     * that day." [day] null: "… isn't out yet, so it's under Coming soon and
     * will be looked for once it's out." [noun] names it ("The audiobook
     * isn't …") where "It" would be unclear; [plural] reads "They aren't …".
     */
    fun notOutYet(day: String?, noun: String? = null, plural: Boolean = false): String {
        val subject = when {
            plural -> "They aren't"
            noun != null -> "The $noun isn't"
            else -> "It isn't"
        }
        val where = if (plural) "they're" else "it's"
        val dated = day?.let { " (out $it)" }.orEmpty()
        val from = when {
            day != null -> "from that day"
            plural -> "once they're out"
            else -> "once it's out"
        }
        return "$subject out yet$dated, so $where under Coming soon and will be looked for $from."
    }

    /**
     * The line after one new request: [REQUESTED_NOTICE], or, when
     * [created] came back not out yet, "Requested. It isn't out yet (out
     * …), so it's under Coming soon …". [created] null (an older server
     * that sent none back): [REQUESTED_NOTICE]. [isOwner]: "You decide …" instead.
     */
    fun requestedNotice(created: ReaderRequest?, locale: Locale = Locale.getDefault(), isOwner: Boolean = false): String {
        if (created == null || !Requests.isUnreleased(created)) return "Requested. " + OwnerWording.text(OwnerWording.Line.DECIDES, isOwner)
        return "Requested. " + notOutYet(Requests.releaseDayLabel(created, locale))
    }
}
