package studio.visns.novarr.domain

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

    /** "12:34 · -8:21": where the chapter is, and what is left of it (never a negative remainder). */
    fun clock(elapsedMs: Long, lengthMs: Long): String {
        val elapsed = elapsedMs.coerceAtLeast(0)
        val left = (lengthMs - elapsed).coerceAtLeast(0)
        return "${ListeningSync.clock(elapsed)} · -${ListeningSync.clock(left)}"
    }
}
