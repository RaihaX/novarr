package au.com.atomicinsights.novarr.domain

/**
 * When a screen showing its saved copy says "Offline · showing saved copy".
 * A saved copy shown first, while online, is not offline: the pill shows
 * only once a fetch was tried and failed, or when the app already knows
 * the server can't be reached (its connectivity state).
 */
object SavedCopy {
    fun showsOfflinePill(showingSaved: Boolean, fetchFailed: Boolean, reachable: Boolean): Boolean =
        showingSaved && (fetchFailed || !reachable)
}
