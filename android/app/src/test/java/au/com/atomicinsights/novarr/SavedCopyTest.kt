package au.com.atomicinsights.novarr

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.SavedCopy

/** "Offline · showing saved copy" on a category page: only when offline, never for a saved copy shown while online. */
class SavedCopyTest {
    @Test
    fun aSavedCopyShownWhileOnlineIsNotOffline() {
        // A category opened online: the saved copy, no fetch tried, the server reachable.
        assertFalse(SavedCopy.showsOfflinePill(showingSaved = true, fetchFailed = false, reachable = true))
    }

    @Test
    fun aFailedFetchShowsThePill() {
        assertTrue(SavedCopy.showsOfflinePill(showingSaved = true, fetchFailed = true, reachable = true))
        assertTrue(SavedCopy.showsOfflinePill(showingSaved = true, fetchFailed = true, reachable = false))
    }

    @Test
    fun knownOfflineShowsThePill() {
        assertTrue(SavedCopy.showsOfflinePill(showingSaved = true, fetchFailed = false, reachable = false))
    }

    @Test
    fun theServersCopyNeverShowsIt() {
        assertFalse(SavedCopy.showsOfflinePill(showingSaved = false, fetchFailed = false, reachable = false))
        assertFalse(SavedCopy.showsOfflinePill(showingSaved = false, fetchFailed = true, reachable = true))
    }
}
