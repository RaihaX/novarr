package au.com.atomicinsights.novarr

import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.NonCancellable
import kotlinx.coroutines.delay
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.advanceUntilIdle
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.withContext
import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ProbeSchedule
import au.com.atomicinsights.novarr.domain.ServerProbe

/** An unreachable server is asked again until it answers (virtual time throughout). */
@OptIn(ExperimentalCoroutinesApi::class)
class ServerProbeTest {
    private var unreachable = true
    private var foreground = true
    private val tries = mutableListOf<Long>()

    private fun TestScope.probe(ask: suspend () -> Unit = {}) = ServerProbe(this, { unreachable }, { foreground }) {
        tries += testScheduler.currentTime
        ask()
    }

    @Test
    fun theDelaysAre5Then10Then20ThenAlways30Seconds() {
        assertEquals(listOf(5_000L, 10_000L, 20_000L, 30_000L, 30_000L), (0..4).map(ProbeSchedule::delayMs))
        assertEquals(30_000L, ProbeSchedule.delayMs(Int.MAX_VALUE))
    }

    @Test
    fun itAsksOnTheScheduleUntilTheServerAnswers() = runTest {
        probe { if (tries.size == 5) unreachable = false }.lost()
        advanceUntilIdle()
        assertEquals(listOf(5_000L, 15_000L, 35_000L, 65_000L, 95_000L), tries)
    }

    @Test
    fun aNetworkComingUpAsksAtOnceAndStartsTheScheduleOver() = runTest {
        val probe = probe { if (tries.size == 3) unreachable = false }
        probe.lost()
        advanceTimeBy(7_000)
        probe.now()
        advanceUntilIdle()
        assertEquals(listOf(5_000L, 7_000L, 12_000L), tries)
    }

    @Test
    fun reachableNothingIsAsked() = runTest {
        unreachable = false
        val probe = probe()
        probe.now()
        probe.lost()
        advanceUntilIdle()
        assertEquals(emptyList<Long>(), tries)
    }

    @Test
    fun anAnswerElsewhereStopsIt() = runTest {
        val probe = probe()
        probe.lost()
        advanceTimeBy(1_000)
        unreachable = false
        probe.stop()
        advanceUntilIdle()
        assertEquals(1_000L, testScheduler.currentTime)
        assertEquals(emptyList<Long>(), tries)
    }

    @Test
    fun inTheBackgroundNothingIsAskedAndComingBackAsksAtOnce() = runTest {
        val probe = probe { unreachable = false }
        foreground = false
        probe.lost()
        advanceUntilIdle()
        assertEquals(emptyList<Long>(), tries)
        foreground = true
        probe.now()
        runCurrent()
        assertEquals(1, tries.size)
    }

    @Test
    fun neverTwoAtOnce() = runTest {
        var running = 0
        var most = 0
        val probe = probe {
            most = maxOf(most, ++running)
            // A request that takes its time to stop.
            withContext(NonCancellable) { delay(3_000) }
            running--
            if (tries.size == 2) unreachable = false
        }
        probe.now()
        advanceTimeBy(1_000)
        probe.now()
        probe.lost()
        advanceUntilIdle()
        assertEquals(1, most)
        assertEquals(listOf(0L, 3_000L), tries)
    }

    @Test
    fun theRequestThatFindsTheServerIsLetFinish() = runTest {
        val rest = CompletableDeferred<Unit>()
        var finished = false
        lateinit var probe: ServerProbe
        probe = probe {
            unreachable = false
            probe.stop()
            rest.await()
            finished = true
        }
        probe.now()
        runCurrent()
        rest.complete(Unit)
        advanceUntilIdle()
        assertEquals(true, finished)
    }
}
