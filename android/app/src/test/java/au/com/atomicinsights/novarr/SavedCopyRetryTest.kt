package au.com.atomicinsights.novarr

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.async
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.app.SavedCopyRetry

/** A screen left with its saved copy loads again once per answer from the server, never because of its own. */
@OptIn(ExperimentalCoroutinesApi::class)
class SavedCopyRetryTest {
    private val answered = MutableStateFlow(0)
    private val retry = SavedCopyRetry(answered)

    /** What AppModel.load does when a request is answered. */
    private suspend fun answer() {
        SavedCopyRetry.noteAnswer()
        answered.value++
    }

    @Test
    fun oneReloadPerAnswerUntilOneSucceeds() = runTest {
        retry.run { retry.fetchFailed = true }
        assertFalse(retry.isDue(true))
        answered.value++
        assertTrue(retry.isDue(true))
        // It fails again: the next answer tries again.
        retry.run { retry.fetchFailed = true }
        assertFalse(retry.isDue(true))
        answered.value++
        assertTrue(retry.isDue(true))
        retry.run { answer(); retry.fetchFailed = false }
        answered.value++
        assertFalse(retry.isDue(true))
    }

    @Test
    fun itsOwnAnswersNeverSetItOff() = runTest {
        // One part keeps failing while others are answered, in child coroutines and in a nested load too.
        val lists = SavedCopyRetry(answered)
        retry.run {
            retry.fetchFailed = true
            async { answer() }.await()
            lists.run { answer() }
        }
        assertFalse(retry.isDue(true))
    }

    @Test
    fun anAnswerDuringTheLoadCountsOnceItEnded() = runTest {
        val rest = CompletableDeferred<Unit>()
        retry.launch(this) { retry.fetchFailed = true; rest.await() }
        runCurrent()
        answered.value++
        assertFalse(retry.isDue(true))
        rest.complete(Unit)
        advanceUntilIdle()
        assertTrue(retry.isDue(true))
    }

    @Test
    fun anOverlappingLoadsAnswerIsNewsToTheOneThatFailsAfterIt() = runTest {
        val rest = CompletableDeferred<Unit>()
        retry.launch(this) { rest.await(); retry.fetchFailed = true }
        runCurrent()
        retry.run { answer(); retry.fetchFailed = false }
        rest.complete(Unit)
        advanceUntilIdle()
        assertTrue(retry.isDue(true))
        // That one runs alone: no further reload.
        retry.run { answer(); retry.fetchFailed = true }
        assertFalse(retry.isDue(true))
    }

    @Test
    fun aCancelledLoadIsNoLongerRunning() = runTest {
        retry.fetchFailed = true
        val job = retry.launch(this) { CompletableDeferred<Unit>().await() }
        runCurrent()
        answered.value++
        job.cancel()
        advanceUntilIdle()
        assertTrue(retry.isDue(true))
    }

    @Test
    fun anErrorPageLoadsAgainOnlyWhenTheServerCouldNotBeReached() = runTest {
        retry.run { retry.ended(ApiError.Unreachable("refused")) }
        assertFalse(retry.isDue(showingSaved = false, showingError = true))
        answered.value++
        assertTrue(retry.isDue(showingSaved = false, showingError = true))
        // Not on screen any more: nothing to load again.
        assertFalse(retry.isDue(showingSaved = false, showingError = false))
        // One try per answer.
        retry.run { retry.ended(ApiError.TimedOut) }
        assertFalse(retry.isDue(showingSaved = false, showingError = true))
        answered.value++
        assertTrue(retry.isDue(showingSaved = false, showingError = true))
        // The server answered this time, with a refusal: that stands.
        for (status in listOf(403, 404, 422, 500)) {
            retry.run { answer(); retry.ended(ApiError.Http(status, null)) }
            answered.value++
            assertFalse(retry.isDue(showingSaved = false, showingError = true))
        }
    }

    @Test
    fun anErrorPagesOwnAnswersNeverSetItOff() = runTest {
        // The series answers, its chapters don't: no loop.
        retry.run { answer(); retry.ended(ApiError.Unreachable("reset")) }
        assertFalse(retry.isDue(showingSaved = false, showingError = true))
    }

    @Test
    fun aSavedCopyLoadsAgainAfterAnyFailureAsBefore() = runTest {
        retry.run { retry.ended(ApiError.Http(502, null)) }
        answered.value++
        assertTrue(retry.isDue(showingSaved = true))
        retry.run { retry.ended(null) }
        answered.value++
        assertFalse(retry.isDue(showingSaved = true))
    }
}
