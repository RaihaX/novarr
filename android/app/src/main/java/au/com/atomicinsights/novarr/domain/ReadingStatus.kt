package au.com.atomicinsights.novarr.domain

/** The reader's status line: when its clock ticks, and how far through a scrolled chapter the reader is. Pure, for tests. */
object ReadingStatus {
    private const val MINUTE_MS = 60_000L

    /**
     * Milliseconds from [nowMillis] (epoch time) to the start of the next
     * minute, in 1..60000: the clock sleeps this long and then shows the new minute.
     * Time zones are whole minutes from UTC, so this holds for local time too.
     */
    fun millisUntilNextMinute(nowMillis: Long): Long = MINUTE_MS - Math.floorMod(nowMillis, MINUTE_MS)

    /**
     * A place in a list measured in items: [index] plus the fraction [pxInto]
     * of its [sizePx] (so 3.5 is halfway down item 3). A size of 0 counts as the item's start.
     */
    fun itemPosition(index: Int, pxInto: Int, sizePx: Int): Double =
        index + if (sizePx > 0) (pxInto.toDouble() / sizePx).coerceIn(0.0, 1.0) else 0.0

    /**
     * How far through a scrolled chapter of [total] items the reader is, in
     * whole percent: the top of the screen ([top], an itemPosition) over the
     * distance the top can travel before the end ([bottom], the bottom of the
     * screen) is in view. 0 at the top, 100 once the end of the last item is
     * in view (and for an empty chapter, which is all in view); always 0..100.
     */
    fun scrollPercent(top: Double, bottom: Double, total: Int): Int {
        if (total <= 0) return 100
        if (top.isNaN() || bottom.isNaN()) return 0
        if (bottom >= total) return 100
        val travel = total - (bottom - top)
        if (travel <= 0.0) return 100
        val fraction = (top / travel).coerceIn(0.0, 1.0)
        // Floor, so 100 only shows at the very end.
        return (fraction * 100).toInt().coerceIn(0, 99)
    }
}
