package au.com.atomicinsights.novarr.domain

/**
 * Which way the previous / next chapter controls point. They follow the
 * pages: in a right-to-left series the next page is on the left, so the
 * next chapter is too (its arrow points left) and the previous one sits on
 * the right.
 */
object ChapterArrows {
    enum class Target { PREVIOUS, NEXT }

    /** What the control at the left end opens. */
    fun left(rightToLeft: Boolean): Target = if (rightToLeft) Target.NEXT else Target.PREVIOUS

    /** What the control at the right end opens. */
    fun right(rightToLeft: Boolean): Target = if (rightToLeft) Target.PREVIOUS else Target.NEXT
}
