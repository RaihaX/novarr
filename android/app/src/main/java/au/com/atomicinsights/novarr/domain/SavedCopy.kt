package au.com.atomicinsights.novarr.domain

/**
 * When a screen showing its saved copy says "Offline · showing saved copy",
 * and when it tries the server again.
 * A saved copy shown first, while online, is not offline: the pill shows
 * only once a fetch was tried and failed, or when the app already knows
 * the server can't be reached (its connectivity state).
 */
object SavedCopy {
    fun showsOfflinePill(showingSaved: Boolean, fetchFailed: Boolean, reachable: Boolean): Boolean =
        showingSaved && (fetchFailed || !reachable)

    /**
     * Whether the screen loads again now: it shows a saved copy because its
     * fetch failed, isn't loading already, and the server has answered
     * something since that load began ([answers] against [answersSeen], both
     * without the screen's own answers: those must not set it off again).
     */
    fun reloads(showingSaved: Boolean, fetchFailed: Boolean, loading: Boolean, answers: Int, answersSeen: Int): Boolean =
        showingSaved && fetchFailed && !loading && answers != answersSeen
}
