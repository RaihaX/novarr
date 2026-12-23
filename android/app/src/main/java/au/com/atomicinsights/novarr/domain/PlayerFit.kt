package au.com.atomicinsights.novarr.domain

/**
 * How the audiobook player fits a portrait screen without running its
 * controls off the bottom: the cover gives way first, then the gaps between
 * the rows, then the cover goes altogether. What still doesn't fit scrolls.
 * All sizes in pixels.
 */
object PlayerFit {
    /** The cover's width (0: none) and the gap between the rows. */
    data class Fit(val coverWidth: Int, val gap: Int)

    /** A cover's height for its width (2:3, as `Cover` draws it). */
    fun coverHeight(width: Int): Int = width * 3 / 2

    /**
     * [room]: the height on screen. [rows]: the heights of everything under
     * the cover added up, [count] of them. [cover]: its width where there is
     * room enough, never drawn narrower than [minCover]. [gap] shrinks to
     * [tightGap] at most. [underCover]: a row of its own between the cover
     * and the rest, there only with the cover.
     */
    fun fit(room: Int, rows: Int, count: Int, cover: Int, minCover: Int, underCover: Int, gap: Int, tightGap: Int): Fit {
        for (between in listOf(gap, tightGap)) {
            val width = ((room - rows - underCover - (count + 1) * between) * 2 / 3).coerceAtMost(cover)
            if (width >= minCover.coerceAtMost(cover)) return Fit(width, between)
        }
        val withoutCover = rows + (count - 1).coerceAtLeast(0) * gap
        return Fit(0, if (withoutCover <= room) gap else tightGap)
    }
}
