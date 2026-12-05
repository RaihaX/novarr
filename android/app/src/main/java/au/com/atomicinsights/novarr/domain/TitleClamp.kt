package au.com.atomicinsights.novarr.domain

/**
 * Long titles on a series or audiobook header: clamped to a few lines with
 * an ellipsis, the whole title on a tap (and back on another).
 */
object TitleClamp {
    /** The series page's title. */
    const val SERIES_LINES = 3

    /** The player's title, under the cover. */
    const val PLAYER_LINES = 2

    fun maxLines(expanded: Boolean, clamp: Int): Int = if (expanded) Int.MAX_VALUE else clamp

    /** Tapping toggles only when there is something to show or hide (a title that fits does nothing). */
    fun tappable(expanded: Boolean, overflows: Boolean): Boolean = expanded || overflows

    /** TalkBack's name for the tap. */
    fun tapLabel(expanded: Boolean): String = if (expanded) "Show less of the title" else "Show the whole title"
}
