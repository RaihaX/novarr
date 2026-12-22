package au.com.atomicinsights.novarr.domain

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

    private const val SLACK_PX = 4
}
