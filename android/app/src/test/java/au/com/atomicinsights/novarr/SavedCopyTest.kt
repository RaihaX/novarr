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

    private fun reloads(showingSaved: Boolean = true, fetchFailed: Boolean = true, loading: Boolean = false, answers: Int = 4, seen: Int = 3) =
        SavedCopy.reloads(showingSaved, fetchFailed, loading, answers, answersSeen = seen)

    @Test
    fun anAnswerSinceTheFailedFetchLoadsTheScreenAgain() {
        assertTrue(reloads())
        assertFalse(reloads(answers = 3))
    }

    @Test
    fun nothingIsLoadedAgainWithoutAFailedFetchOrDuringALoad() {
        assertFalse(reloads(showingSaved = false))
        assertFalse(reloads(fetchFailed = false))
        assertFalse(reloads(loading = true))
    }

    private fun reloadsError(showingError: Boolean = true, unreachable: Boolean = true, loading: Boolean = false, answers: Int = 4, seen: Int = 3) =
        SavedCopy.reloadsError(showingError, unreachable, loading, answers, answersSeen = seen)

    @Test
    fun anErrorPageLoadsAgainOncePerAnswerWhenTheServerCouldNotBeReached() {
        assertTrue(reloadsError())
        assertFalse(reloadsError(answers = 3))
    }

    @Test
    fun whatTheServerAnsweredIsNotAskedAgain() {
        // 404, 403, validation: an answer, so nothing new to expect.
        assertFalse(reloadsError(unreachable = false))
    }

    @Test
    fun anErrorPageIsNotLoadedAgainWhenGoneOrDuringALoad() {
        assertFalse(reloadsError(showingError = false))
        assertFalse(reloadsError(loading = true))
    }
}
