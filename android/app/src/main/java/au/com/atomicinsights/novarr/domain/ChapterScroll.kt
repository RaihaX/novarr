package au.com.atomicinsights.novarr.domain

/**
 * Finding your way in a long chapter list (a web novel can have thousands):
 * where "Jump to where I am" lands, when it is offered, and the fast-scroll
 * thumb's position and the row it points at. Indexes are rows of the
 * chapter list, not of the whole page.
 */
object ChapterScroll {
    /** Rows shown above the chapter jumped to, so the reader sees where it sits. */
    const val CONTEXT_ROWS = 2

    /** A list this long or longer gets the fast-scroll thumb; a short one scrolls fine without. */
    const val FAST_SCROLL_MIN = 40

    /**
     * The row to scroll to so that the chapter at [target] shows with
     * [CONTEXT_ROWS] rows above it (fewer near the top). Null when there is
     * no such chapter in the list.
     */
    fun openIndex(target: Int?, count: Int): Int? {
        if (target == null || target !in 0 until count) return null
        return (target - CONTEXT_ROWS).coerceAtLeast(0)
    }

    /**
     * Whether "Jump to where I am" is offered: the reader has a place in the
     * list ([target]) and its row is not on screen ([firstVisible] to
     * [lastVisible], the chapter rows at least partly shown; null when no
     * chapter row is on screen at all). Not while the page's header is on
     * screen ([continueShown]): its Continue button opens that chapter, and
     * the control would sit on top of it.
     */
    fun offersJump(target: Int?, firstVisible: Int?, lastVisible: Int?, continueShown: Boolean = false): Boolean {
        if (target == null || target < 0 || continueShown) return false
        if (firstVisible == null || lastVisible == null) return true
        return target !in firstVisible..lastVisible
    }

    /** The row the thumb points at when dragged to [fraction] (0 the top, 1 the bottom) of a list of [count] rows. */
    fun indexAt(fraction: Float, count: Int): Int {
        if (count <= 0) return 0
        val f = if (fraction.isNaN()) 0f else fraction.coerceIn(0f, 1f)
        return (f * (count - 1) + 0.5f).toInt().coerceIn(0, count - 1)
    }

    /**
     * The first row to show while the thumb is at [fraction], with
     * [visibleRows] rows on screen: the row the thumb points at
     * ([indexAt]) moves from the top of the screen to its bottom as the
     * thumb goes down, so it is always in view and the list ends exactly
     * at its last row.
     */
    fun topFor(fraction: Float, count: Int, visibleRows: Int): Int {
        if (count <= 0) return 0
        val f = if (fraction.isNaN()) 0f else fraction.coerceIn(0f, 1f)
        val rows = visibleRows.coerceAtLeast(1)
        val lastTop = (count - rows).coerceAtLeast(0)
        return (indexAt(f, count) - (f * (rows - 1) + 0.5f).toInt()).coerceIn(0, lastTop)
    }

    /**
     * Where the thumb sits (0 the top, 1 the bottom) when [firstVisible] is
     * the first chapter row on screen and [visibleRows] fit: 1 once the
     * last row is shown, so the thumb reaches the end with the list.
     */
    fun thumbFraction(firstVisible: Int, count: Int, visibleRows: Int): Float {
        val range = count - visibleRows.coerceAtLeast(1)
        if (range <= 0) return 0f
        return (firstVisible.toFloat() / range).coerceIn(0f, 1f)
    }
}
