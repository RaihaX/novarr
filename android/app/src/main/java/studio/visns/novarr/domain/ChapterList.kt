package studio.visns.novarr.domain

import studio.visns.novarr.api.ChapterListItem

/**
 * The reader's chapter list (the Chapters button and the sheet it opens),
 * kept apart from the screens so it can be tested.
 */
object ChapterList {
    /**
     * Whether the reader offers the Chapters button. A chapter's neighbours
     * say so before any list is loaded ([hasNeighbours]: a chapter opened in
     * this reader had a previous or a next one). Without them the book is a
     * single chapter (an ePub read as one file, a one-shot) unless a loaded
     * list ([listSize], null when none is loaded yet) says otherwise, so the
     * button never opens a sheet with nothing else in it.
     */
    fun offered(hasNeighbours: Boolean, listSize: Int?): Boolean =
        hasNeighbours || (listSize ?: 0) > 1

    /**
     * The first row to show so the row at [current] sits in the middle of a
     * sheet that shows [visibleRows] rows, without scrolling past the ends of
     * a list of [count] rows. Near the start, the list starts at the top;
     * near the end, it shows the last full screen. Before the sheet has been
     * measured ([visibleRows] 0), the current row is put at the top.
     */
    fun firstVisibleForCentre(current: Int, count: Int, visibleRows: Int): Int {
        if (count <= 0 || current !in 0 until count) return 0
        if (visibleRows <= 0) return current
        val centred = current - (visibleRows - 1) / 2
        val lastStart = (count - visibleRows).coerceAtLeast(0)
        return centred.coerceIn(0, lastStart)
    }

    /**
     * [chapters] with the chapters finished in this reader ([readHere]) shown
     * as read: the server's list can be older than a read mark still in the
     * write queue, and the sheet must not call a chapter just finished unread.
     */
    fun withReadHere(chapters: List<ChapterListItem>, readHere: Set<Int>): List<ChapterListItem> {
        if (readHere.isEmpty()) return chapters
        return chapters.map { if (it.id in readHere && !it.read) it.copy(read = true, readProgress = 100) else it }
    }
}
