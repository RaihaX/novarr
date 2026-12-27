package au.com.atomicinsights.novarr.domain

/**
 * Whether Home suggests making a first category, pure: the account's choice,
 * which comes with every Home feed and is changed in Settings. A feed asked
 * for before a change ended may still carry the old choice, so it never
 * undoes the new one.
 */
object CategoryPrompt {
    /**
     * [shown] is null until a feed told. [change] moves on whenever a change
     * begins or ends: a feed is believed only if it still is what it was when
     * the feed was asked for.
     */
    data class State(val shown: Boolean? = null, val saving: Boolean = false, val change: Int = 0)

    /** The reader's choice, shown at once; null while one is still on its way. */
    fun begin(state: State, show: Boolean): State? =
        if (state.saving) null else State(show, saving = true, change = state.change + 1)

    /** The change ended: [shown] is the server's answer, or what was there before when it failed. */
    fun end(state: State, shown: Boolean?): State = State(shown, saving = false, change = state.change + 1)

    /** Another account: its choice isn't known yet, and what was asked for under the last one no longer counts. */
    fun reset(state: State): State = State(change = state.change + 1)

    /** Whether a feed asked for at [asked] ([State.change] then) can be believed. */
    fun trusts(state: State, asked: Int): Boolean = !state.saving && state.change == asked
}
