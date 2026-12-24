package au.com.atomicinsights.novarr.domain

import kotlin.math.roundToInt

/** Which page of a manga or comic chapter a layout shows, pure. */
object ShownPage {
    /**
     * The page a layout starts on when it is created: the one asked for (the
     * saved place, a change of mode, "Jump to latest") while nobody has acted
     * on that yet ([requested]), else the page the reader is on ([current]):
     * a rotated screen carries on there. [count] pages, so 0 to count - 1.
     */
    fun start(requested: Int?, current: Int, count: Int): Int =
        (requested ?: current).coerceIn(0, (count - 1).coerceAtLeast(0))

    /**
     * The page the vertical layout is at: the last one once its bottom edge
     * is on screen ([lastBottom], null when it isn't in view; [viewportEnd]
     * with a little slack), else the top one ([first]).
     */
    fun vertical(first: Int, lastBottom: Int?, viewportEnd: Int, count: Int): Int =
        if (lastBottom != null && lastBottom <= viewportEnd + SLACK_PX) count - 1 else first.coerceAtMost(count - 1)

    /** How far into a page [size] pixels tall its top edge is scrolled, as a share of it (0 to 1): the same place at any width. */
    fun share(offset: Int, size: Int): Float = if (size <= 0) 0f else (offset.toFloat() / size).coerceIn(0f, 1f)

    /** The scroll into a page now [size] pixels tall that shows the same [share] of it. */
    fun offset(share: Float, size: Int): Int = (share * size).roundToInt().coerceIn(0, (size - 1).coerceAtLeast(0))

    private const val SLACK_PX = 4
}
