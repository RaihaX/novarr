package au.com.atomicinsights.novarr.domain

/**
 * How the audiobook player fits a portrait screen without running its
 * controls off the bottom: the cover gives way first, then the gaps between
 * the rows, then the cover goes altogether. What still doesn't fit scrolls.
 * All sizes in pixels, but for [arrangement].
 */
object PlayerFit {
    /** How the player is laid out in its window. */
    enum class Arrangement {
        /** One column: the cover, what is playing, the controls. */
        STACKED,

        /** The cover and what is playing on the left, the controls on the right. */
        BESIDE,

        /** The cover and what is playing above the fold, the controls below it. */
        ABOVE_BELOW,
    }

    /**
     * Above and below the fold of a phone standing half-open ([aboveFold],
     * [belowFold]: the room there in dp, null without such a fold); beside
     * each other in a window about as wide as it is tall (an unfolded
     * phone), where one column would leave no room for the cover or push the
     * controls off the bottom. Phones, and tablets either way up, keep the
     * one column.
     */
    fun arrangement(widthDp: Float, heightDp: Float, aboveFold: Float?, belowFold: Float?): Arrangement = when {
        aboveFold != null && belowFold != null && aboveFold >= MIN_ABOVE_DP && belowFold >= MIN_BELOW_DP -> Arrangement.ABOVE_BELOW
        widthDp >= BESIDE_MIN_WIDTH_DP && heightDp >= BESIDE_MIN_HEIGHT_DP && widthDp >= heightDp && widthDp <= heightDp * NEAR_SQUARE -> Arrangement.BESIDE
        else -> Arrangement.STACKED
    }

    private const val MIN_ABOVE_DP = 220f
    private const val MIN_BELOW_DP = 260f

    /** Two columns that each hold the transport row. */
    private const val BESIDE_MIN_WIDTH_DP = 680f
    private const val BESIDE_MIN_HEIGHT_DP = 480f
    private const val NEAR_SQUARE = 1.4f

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
