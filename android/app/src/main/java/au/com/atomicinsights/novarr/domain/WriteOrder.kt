package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind

/**
 * Which queued write may go next, pure, when some are held back (refused by
 * something other than Novarr, see [QueuedReply]): the others carry on past
 * them, but two writes for the same chapter are never delivered out of order.
 *
 * What each kind overwrites:
 * - a position and an explicit read/unread mark: their chapter;
 * - bulk marking by ids: those chapters;
 * - bulk marking a whole series, or up to / from a chapter: counted as the
 *   whole series, since the order of its chapters isn't known here;
 * - a new highlight or audiobook bookmark: nothing (it only adds), so it
 *   never waits and holds nothing back.
 */
object WriteOrder {
    /**
     * The first of [items] (oldest first) that is neither in [held] nor for
     * the same target as an earlier one that stays: one waiting behind a held
     * write also holds back what comes after it. Null when nothing may go.
     */
    fun next(items: List<PendingWrite>, held: Set<String>): PendingWrite? {
        val staying = mutableListOf<PendingWrite>()
        for (item in items) {
            if (item.id !in held && staying.none { sameTarget(it, item) }) return item
            staying += item
        }
        return null
    }

    /** Whether [a] and [b] can write the same chapter's state, so their order matters. */
    fun sameTarget(a: PendingWrite, b: PendingWrite): Boolean {
        if (onlyAdds(a.kind) || onlyAdds(b.kind)) return false
        val chaptersA = chapters(a.kind)
        val chaptersB = chapters(b.kind)
        if (chaptersA != null && chaptersB != null) return chaptersA.any { it in chaptersB }
        // One covers (part of) a series. Not knowing the other's series counts as the same one: waiting is safe.
        val seriesA = series(a)
        val seriesB = series(b)
        return seriesA == null || seriesB == null || seriesA == seriesB
    }

    private fun onlyAdds(kind: WriteKind): Boolean = kind is WriteKind.CreateHighlight || kind is WriteKind.CreateBookmark

    /** The chapters a write names; null when it covers a series. */
    private fun chapters(kind: WriteKind): Set<Int>? = when (kind) {
        is WriteKind.Progress -> setOf(kind.chapterId)
        is WriteKind.SetRead -> setOf(kind.chapterId)
        is WriteKind.BulkRead -> if (kind.request.scope == BulkReadRequest.IDS) kind.request.ids?.toSet() else null
        is WriteKind.CreateHighlight, is WriteKind.CreateBookmark -> emptySet()
    }

    private fun series(write: PendingWrite): Int? = (write.kind as? WriteKind.BulkRead)?.request?.novelId ?: write.novelId
}
