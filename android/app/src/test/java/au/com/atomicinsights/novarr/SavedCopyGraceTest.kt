package au.com.atomicinsights.novarr

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.delay
import kotlinx.coroutines.test.currentTime
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.domain.SavedCopyGrace

@OptIn(ExperimentalCoroutinesApi::class)
class SavedCopyGraceTest {
    @Test
    fun anAnswerInTimeWins() = runTest {
        assertEquals("fresh", SavedCopyGrace.answer(hasSaved = true, graceMs = 1_500) { delay(1_400); "fresh" })
    }

    @Test
    fun aSlowServerIsGivenUpAndItsRequestCancelled() = runTest {
        val cancelled = CompletableDeferred<Unit>()
        val answer = SavedCopyGrace.answer<String>(hasSaved = true, graceMs = 1_500) {
            try { awaitCancellation() } finally { cancelled.complete(Unit) }
        }
        assertNull(answer)
        assertEquals(1_500L, currentTime)
        assertTrue(cancelled.isCompleted)
    }

    @Test
    fun withoutASavedCopyItWaits() = runTest {
        assertEquals("fresh", SavedCopyGrace.answer(hasSaved = false, graceMs = 1_500) { delay(20_000); "fresh" })
    }

    @Test
    fun aFailureInTimeIsStillAFailure() = runTest {
        try {
            SavedCopyGrace.answer<String>(hasSaved = true, graceMs = 1_500) { delay(100); throw ApiError.Unreachable("refused") }
            fail("expected the error")
        } catch (e: ApiError) {
            assertTrue(e.isConnectivity)
        }
    }
}
