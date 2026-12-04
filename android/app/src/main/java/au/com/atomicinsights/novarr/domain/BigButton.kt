package au.com.atomicinsights.novarr.domain

/**
 * The words of the player's Big button mode, pure: the whole screen is one
 * play / pause button, read at arm's length (a reader in the dentist's
 * chair), so each line says what the screen is doing and what a tap does.
 */
object BigButton {
    /** What the player is doing; loading wins, as a tap then does not change what is heard at once. */
    fun state(playing: Boolean, buffering: Boolean): String = when {
        buffering -> "Loading…"
        playing -> "Playing"
        else -> "Paused"
    }

    /** What a tap anywhere does. */
    fun hint(playing: Boolean): String = if (playing) "Tap anywhere to pause" else "Tap anywhere to play"

    /** The tap target's action for TalkBack. */
    fun action(playing: Boolean): String = if (playing) "Pause" else "Play"

    /** The player menu's switch and its supporting line. */
    const val MENU_LABEL = "Big button"
    const val MENU_SUPPORT = "The whole screen plays and pauses"

    /** The leave control's label, and the hints that stand in for it for [HINT_MS]. */
    const val LEAVE_LABEL = "Hold to leave big button"
    const val KEEP_HOLDING = "Keep holding to leave"
    const val BACK_AGAIN = "Press Back again to leave"

    /** How long a hint shows, and how soon a second Back must follow the first to leave. */
    const val HINT_MS = 2_000L

    /** A hint in place of the leave control's label: a short tap on it, or a first Back. */
    enum class Hint(val label: String) { KEEP_HOLDING(BigButton.KEEP_HOLDING), BACK_AGAIN(BigButton.BACK_AGAIN) }

    fun leaveLabel(hint: Hint?): String = hint?.label ?: LEAVE_LABEL

    /**
     * Whether this Back leaves the mode: only a second Back less than
     * [HINT_MS] after the first ([previousBackAt], same clock as [now]; null
     * when there was none). A swipe in from the edge is Back too, so one
     * alone never leaves; after the window the next Back is a first again.
     */
    fun backLeaves(previousBackAt: Long?, now: Long): Boolean {
        if (previousBackAt == null) return false
        val since = now - previousBackAt
        return since in 0 until HINT_MS
    }

    /** "12:34 · -8:21": where the chapter is, and what is left of it (never a negative remainder). */
    fun clock(elapsedMs: Long, lengthMs: Long): String {
        val elapsed = elapsedMs.coerceAtLeast(0)
        val left = (lengthMs - elapsed).coerceAtLeast(0)
        return "${ListeningSync.clock(elapsed)} · -${ListeningSync.clock(left)}"
    }
}
