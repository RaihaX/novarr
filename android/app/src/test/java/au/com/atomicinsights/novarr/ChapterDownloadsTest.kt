package au.com.atomicinsights.novarr

import java.io.IOException
import java.net.SocketTimeoutException
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.domain.ChapterDownloads
import au.com.atomicinsights.novarr.domain.ChapterDownloads.End
import au.com.atomicinsights.novarr.domain.ChapterDownloads.Fetched
import au.com.atomicinsights.novarr.domain.LocalWriteException

/** Which failed chapter downloads are tried again, how often, and the line shown meanwhile. */
@OptIn(ExperimentalCoroutinesApi::class)
class ChapterDownloadsTest {
    @Test
    fun onlyTheNetworkAndServerFailuresAreRetried() {
        assertTrue(ChapterDownloads.shouldRetry(IOException("connection reset")))
        assertTrue(ChapterDownloads.shouldRetry(SocketTimeoutException()))
        assertTrue(ChapterDownloads.shouldRetry(ApiError.Unreachable("no route")))
        assertTrue(ChapterDownloads.shouldRetry(ApiError.TimedOut))
        assertTrue(ChapterDownloads.shouldRetry(ApiError.Http(500, null)))
        assertTrue(ChapterDownloads.shouldRetry(ApiError.Http(503, null)))
        for (status in listOf(401, 403, 404, 408, 422, 429)) assertFalse(ChapterDownloads.shouldRetry(ApiError.Http(status, null)))
        assertFalse(ChapterDownloads.shouldRetry(ApiError.Decoding("bad")))
        assertFalse(ChapterDownloads.shouldRetry(LocalWriteException(IOException("ENOSPC"))))
        assertFalse(ChapterDownloads.shouldRetry(IllegalArgumentException("bad url")))
    }

    @Test
    fun whatFailedForAPassingReasonStaysWanted() {
        assertEquals(Fetched.UNREACHED, ChapterDownloads.failed(ApiError.Unreachable("no route")))
        assertEquals(Fetched.UNREACHED, ChapterDownloads.failed(IOException("reset")))
        assertEquals(Fetched.UNREACHED, ChapterDownloads.failed(ApiError.Http(502, null)))
        // Signed out meanwhile: it carries on after the next sign-in.
        assertEquals(Fetched.UNREACHED, ChapterDownloads.failed(ApiError.Http(401, null)))
        assertEquals(Fetched.REFUSED, ChapterDownloads.failed(ApiError.Http(404, null)))
        assertEquals(Fetched.REFUSED, ChapterDownloads.failed(ApiError.Decoding("bad")))
    }

    @Test
    fun whatIsStillWantedDependsOnHowTheDownloadEnded() {
        val asked = listOf(1, 2, 3, 4)
        val results = mapOf(1 to Fetched.SAVED, 2 to Fetched.REFUSED, 3 to Fetched.UNREACHED)
        assertEquals(listOf(3), ChapterDownloads.stillWanted(End.FINISHED, asked, results))
        // 4 was never tried.
        assertEquals(listOf(3, 4), ChapterDownloads.stillWanted(End.INTERRUPTED, asked, results))
        assertEquals(emptyList<Int>(), ChapterDownloads.stillWanted(End.CANCELLED, asked, results))
        assertEquals(emptyList<Int>(), ChapterDownloads.stillWanted(End.NOT_STORED, asked, results))
    }

    /** The times of the attempts, each failing with the next of [errors] (then going through), and the error thrown if any. */
    private suspend fun TestScope.attempts(vararg errors: Exception): Pair<List<Long>, Exception?> {
        val times = mutableListOf<Long>()
        val thrown = try {
            ChapterDownloads.withRetries {
                times += testScheduler.currentTime
                errors.getOrNull(times.size - 1)?.let { throw it }
            }
            null
        } catch (e: Exception) {
            e
        }
        return times to thrown
    }

    @Test
    fun itIsTriedAgainAfterOneAndThenThreeSeconds() = runTest {
        assertEquals(listOf(0L, 1_000L, 4_000L) to null, attempts(ApiError.TimedOut, ApiError.Http(502, null)))
    }

    @Test
    fun theThirdFailureIsFinal() = runTest {
        val last = ApiError.Http(500, "third")
        assertEquals(listOf(0L, 1_000L, 4_000L) to last, attempts(ApiError.TimedOut, ApiError.TimedOut, last))
    }

    @Test
    fun aRefusalOrACancellationIsNotTriedAgain() = runTest {
        val refused = ApiError.Http(404, null)
        assertEquals(listOf(0L) to refused, attempts(refused))
        val cancelled = CancellationException("stop")
        assertEquals(1, attempts(cancelled).first.size)
    }

    @Test
    fun theLineSaysWhenItWaitsForWifi() {
        assertEquals("Saving for offline… 3 of 10", ChapterDownloads.progressText(3, 10, waitingForWifi = false))
        assertEquals("Waiting for Wi-Fi · 3 of 10", ChapterDownloads.progressText(3, 10, waitingForWifi = true))
    }
}
