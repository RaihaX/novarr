package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.StalledQueues
import au.com.atomicinsights.novarr.domain.StalledQueues.Queue
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.ListeningStore.FlushOutcome

/** Unsent reading writes and listening positions are tried again on one schedule. */
@OptIn(ExperimentalCoroutinesApi::class)
class StalledQueuesTest {
    @Test
    fun aStalledQueueIsTriedAt5Then10Then20SecondsUntilItGoesThrough() = runTest {
        val queues = StalledQueues(this) { true }
        val tries = mutableListOf<Long>()
        suspend fun flush() {
            tries += testScheduler.currentTime
            if (tries.size == 3) queues.settled(Queue.LISTENING) else queues.stalled(Queue.LISTENING, ::flush)
        }
        queues.stalled(Queue.LISTENING, ::flush)
        advanceUntilIdle()
        assertEquals(listOf(5_000L, 15_000L, 35_000L), tries)
    }

    @Test
    fun bothQueuesShareTheScheduleAndEachStopsWhenItWentThrough() = runTest {
        val queues = StalledQueues(this) { true }
        val tries = mutableListOf<Queue>()
        queues.stalled(Queue.READING) { tries += Queue.READING; queues.settled(Queue.READING) }
        queues.stalled(Queue.LISTENING) { tries += Queue.LISTENING; if (tries.size > 3) queues.settled(Queue.LISTENING) }
        advanceUntilIdle()
        assertEquals(listOf(Queue.READING, Queue.LISTENING, Queue.LISTENING, Queue.LISTENING), tries)
    }

    @Test
    fun oneSettledBeforeItsTurnIsNotTried() = runTest {
        val queues = StalledQueues(this) { true }
        var tries = 0
        queues.stalled(Queue.READING) { tries++ }
        advanceTimeBy(1_000)
        queues.settled(Queue.READING)
        advanceUntilIdle()
        assertEquals(0, tries)
    }

    @Test
    fun inTheBackgroundItStopsAndTheNextStallStartsItAgain() = runTest {
        var foreground = false
        val queues = StalledQueues(this) { foreground }
        var tries = 0
        suspend fun flush() { tries++; queues.settled(Queue.LISTENING) }
        queues.stalled(Queue.LISTENING, ::flush)
        advanceUntilIdle()
        assertEquals(0, tries)
        foreground = true
        queues.stalled(Queue.LISTENING, ::flush)
        advanceUntilIdle()
        assertEquals(1, tries)
    }

    // What a listening flush leaves behind

    private fun store() = ListeningStore(File(Files.createTempDirectory("listening").toFile(), ListeningStore.FILE))
    private fun rec(position: Long, at: Long) = ListeningRecord(1, position, 1f, false, at)

    @Test
    fun aPositionTheServerCouldNotTakeIsTriedAgain() = runTest {
        val store = store()
        store.record(rec(1_000, 1))
        val outcome = store.flush { throw ApiError.TimedOut }
        assertEquals(true, outcome.needsRetry(store.pendingCount()))
        assertEquals(false, store.flush { }.needsRetry(store.pendingCount()))
        assertEquals(false, FlushOutcome.Unauthenticated(0, 1).needsRetry(1))
    }

    @Test
    fun aPositionRecordedWhileOneWasOnItsWayIsTriedAgain() = runTest {
        val store = store()
        store.record(rec(1_000, 1))
        val answered = CompletableDeferred<Unit>()
        var outcome: FlushOutcome? = null
        launch { outcome = store.flush { answered.await() } }
        runCurrent()
        store.record(rec(2_000, 2))
        assertNull(store.flush { }.needsRetry(store.pendingCount()))
        var idle = false
        launch { store.awaitIdle(); idle = true }
        runCurrent()
        assertTrue(!idle)
        answered.complete(Unit)
        advanceUntilIdle()
        assertTrue(idle)
        assertEquals(true, outcome!!.needsRetry(store.pendingCount()))
    }
}
