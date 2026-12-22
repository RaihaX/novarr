package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.PlayMeter
import au.com.atomicinsights.novarr.domain.PlayedTime
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.ListeningStore.FlushOutcome

/** Real listening time (played_ms): measured only while playing, kept until the server acknowledges it. */
class PlayedTimeTest {
    private fun file(): File = File(Files.createTempDirectory("played").toFile(), ListeningStore.FILE)
    private fun rec(id: Int, position: Long, at: Long) = ListeningRecord(id, position, 1.8f, false, at)

    // The meter

    @Test
    fun countsOnlyWhilePlaying() {
        val meter = PlayMeter()
        meter.tick(1, 0, playing = true) // starts
        meter.tick(1, 500, playing = true)
        meter.tick(1, 1_000, playing = true)
        meter.stopped(1_200) // paused: playing right up to it
        meter.tick(1, 5_000, playing = false) // paused ticks count nothing
        meter.tick(1, 9_000, playing = false)
        meter.tick(1, 10_000, playing = true) // resumes
        meter.tick(1, 10_500, playing = true)
        assertEquals(mapOf(1 to 1_700L), meter.take())
        // Taken: nothing twice.
        assertEquals(emptyMap<Int, Long>(), meter.take())
    }

    @Test
    fun aGapCountsOnlyWhenPlayingAtBothEndsAndIsBounded() {
        val meter = PlayMeter(maxGapMs = 60_000)
        meter.tick(1, 0, playing = true)
        // Seen not playing at a tick (no pause event): the gap is not trusted.
        meter.tick(1, 10_000, playing = false)
        assertEquals(emptyMap<Int, Long>(), meter.take())
        meter.tick(1, 20_000, playing = true)
        // The main thread didn't run for 10 minutes: only the bound counts.
        meter.tick(1, 620_000, playing = true)
        assertEquals(mapOf(1 to 60_000L), meter.take())
        // A clock going backwards never takes time off.
        meter.tick(1, 610_000, playing = true)
        assertEquals(emptyMap<Int, Long>(), meter.take())
    }

    @Test
    fun clockTimeNotPositionAndPerAudiobook() {
        val meter = PlayMeter()
        meter.tick(1, 0, playing = true)
        meter.tick(1, 500, playing = true)
        // Another audiobook on the player: the time so far is the first one's.
        meter.tick(2, 1_000, playing = true)
        meter.tick(2, 1_500, playing = true)
        meter.stopped(1_600)
        assertEquals(mapOf(1 to 1_000L, 2 to 600L), meter.take())
        meter.tick(1, 2_000, playing = true)
        meter.reset()
        meter.tick(1, 3_000, playing = true)
        assertEquals(emptyMap<Int, Long>(), meter.take())
    }

    // The ledger

    @Test
    fun ledgerArithmetic() {
        var ledger = PlayedTime.add(emptyMap(), mapOf(1 to 1_000L, 2 to 0L, 3 to -5L))
        assertEquals(mapOf(1 to 1_000L), ledger)
        ledger = PlayedTime.add(ledger, mapOf(1 to 500L))
        assertEquals(1_500L, PlayedTime.unacknowledged(ledger, 1))
        assertEquals(0L, PlayedTime.unacknowledged(ledger, 9))
        // Played while the 1,000 was on the wire: the 500 stays.
        ledger = PlayedTime.acknowledge(ledger, 1, 1_000)
        assertEquals(500L, PlayedTime.unacknowledged(ledger, 1))
        // Never negative; an emptied entry goes.
        ledger = PlayedTime.acknowledge(ledger, 1, 9_000)
        assertEquals(emptyMap<Int, Long>(), ledger)
        assertEquals(0L, PlayedTime.unacknowledged(mapOf(1 to -3L), 1))
    }

    @Test
    fun capAt24HoursWhenSendingAndKeepTheRest() {
        assertEquals(86_400_000L, PlayedTime.toSend(100_000_000))
        assertEquals(0L, PlayedTime.toSend(-1))
        val ledger = PlayedTime.acknowledge(mapOf(1 to 100_000_000L), 1, 100_000_000)
        assertEquals(13_600_000L, PlayedTime.unacknowledged(ledger, 1))
        assertEquals("86400000", ApiClient.audiobookProgressBody(1, 1f, false, "t", 100_000_000)["played_ms"]!!.jsonPrimitive.content)
        assertEquals("0", ApiClient.audiobookProgressBody(1, 1f, false, "t")["played_ms"]!!.jsonPrimitive.content)
    }

    // The store

    @Test
    fun aReplacedPendingRecordKeepsTheSum() = runTest {
        val store = ListeningStore(file())
        store.record(rec(1, 100, at = 1_000), played = mapOf(1 to 600_000L))
        store.record(rec(1, 200, at = 2_000), played = mapOf(1 to 600_000L))
        store.record(rec(1, 300, at = 3_000), played = mapOf(1 to 600_000L))
        // Offline for half an hour: one write, carrying all of it.
        assertEquals(listOf(1_800_000L), store.pending().map { it.playedMs })
        val sent = mutableListOf<Long>()
        store.flush { sent += it.playedMs }
        assertEquals(listOf(1_800_000L), sent)
        assertEquals(0L, store.unacknowledgedPlayed(1))
        // A record that isn't playback (a seek while paused) carries nothing now: never sent twice.
        store.record(rec(1, 50, at = 4_000))
        assertEquals(listOf(0L), store.pending().map { it.playedMs })
    }

    @Test
    fun aFailedSendKeepsEverything() = runTest {
        val store = ListeningStore(file())
        store.record(rec(1, 100, at = 1_000), played = mapOf(1 to 5_000L))
        assertEquals(FlushOutcome.Stalled(0, 1), store.flush { throw ApiError.Unreachable("offline") })
        assertEquals(5_000L, store.unacknowledgedPlayed(1))
        store.record(rec(1, 200, at = 2_000), played = mapOf(1 to 1_000L))
        assertEquals(listOf(6_000L), store.pending().map { it.playedMs })
        // A refused write (not acknowledged) is dropped, its time is not.
        store.flush { throw ApiError.Http(422, "no", contentType = "application/json") }
        assertEquals(6_000L, store.unacknowledgedPlayed(1))
    }

    @Test
    fun acknowledgementSubtractsOnlyWhatWasSent() = runTest {
        val store = ListeningStore(file())
        store.record(rec(1, 100, at = 1_000), played = mapOf(1 to 4_000L))
        val gate = CompletableDeferred<Unit>()
        val flushing = launch { store.flush { gate.await() } }
        runCurrent()
        // Listened on while the 4,000 was on the wire.
        store.record(rec(1, 200, at = 2_000), played = mapOf(1 to 1_500L))
        gate.complete(Unit)
        flushing.join()
        assertEquals(1_500L, store.unacknowledgedPlayed(1))
        // The newer record was taken with 5,500 (the 4,000 in flight included): the acknowledged 4,000 comes off it too.
        assertEquals(listOf(1_500L), store.pending().map { it.playedMs })
        val sent = mutableListOf<Long>()
        store.flush { sent += it.playedMs }
        assertEquals(listOf(1_500L), sent)
        assertEquals(0L, store.unacknowledgedPlayed(1))
        assertEquals(1_500L, PlayedTime.remainder(5_500, 4_000))
        assertEquals(0L, PlayedTime.remainder(1_000, 4_000))
    }

    @Test
    fun anOlderRecordStillAddsItsTime() = runTest {
        val store = ListeningStore(file())
        store.record(rec(1, 100, at = 2_000), played = mapOf(1 to 1_000L))
        store.record(rec(1, 50, at = 1_000), played = mapOf(1 to 2_000L, 2 to 700L))
        assertEquals(3_000L, store.unacknowledgedPlayed(1))
        assertEquals(700L, store.unacknowledgedPlayed(2))
    }

    @Test
    fun restartRestoresTheUnacknowledgedTime() = runTest {
        val f = file()
        val store = ListeningStore(f)
        store.record(rec(1, 100, at = 1_000), played = mapOf(1 to 7_200_000L))
        store.record(rec(2, 100, at = 2_000), played = mapOf(2 to 60_000L))
        store.flush { if (it.audiobookId == 2) throw ApiError.TimedOut }
        val reopened = ListeningStore(f)
        assertEquals(0L, reopened.unacknowledgedPlayed(1))
        assertEquals(60_000L, reopened.unacknowledgedPlayed(2))
        assertEquals(listOf(60_000L), reopened.pending().map { it.playedMs })
    }

    @Test
    fun aFileFromBeforePlayedTimeStillLoads() = runTest {
        val f = file()
        f.writeText(
            """{"entries":[{"record":{"audiobookId":3,"positionMs":42,"speed":1.5,"finished":false,"recordedAt":1000},"pending":true}],"lastAudiobookId":3}""",
        )
        val store = ListeningStore(f)
        assertEquals(3, store.lastAudiobookId())
        assertEquals(42L, store.latest(3)?.positionMs)
        assertEquals(listOf(0L), store.pending().map { it.playedMs })
        assertEquals(0L, store.unacknowledgedPlayed(3))
        assertTrue(store.record(rec(3, 50, at = 2_000), played = mapOf(3 to 10L)))
    }
}
