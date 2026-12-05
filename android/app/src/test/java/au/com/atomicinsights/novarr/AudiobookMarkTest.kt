package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.StatsListeningNow
import au.com.atomicinsights.novarr.domain.AudiobookMark
import au.com.atomicinsights.novarr.domain.AudiobookMarks
import au.com.atomicinsights.novarr.domain.AudiobookMarks.Offer
import au.com.atomicinsights.novarr.domain.AudiobookMarks.State
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.store.ListeningStore
import kotlinx.serialization.json.jsonPrimitive

/** Marking an audiobook unread or finished: what is offered, the record a mark makes, the store and the lists. */
class AudiobookMarkTest {
    private fun file(): File = File(Files.createTempDirectory("marks").toFile(), ListeningStore.FILE)
    private val t0 = ListeningSync.parseInstant("2026-12-02T10:00:00Z")!!
    private fun iso(ms: Long) = ListeningSync.isoOf(ms)

    // What is offered

    @Test
    fun unreadNeedsProgressAndFinishedNeedsNotFinished() {
        assertEquals(Offer(unread = false, finished = true), AudiobookMarks.offer(null))
        assertEquals(Offer(unread = false, finished = true), AudiobookMarks.offer(AudiobookProgress(0)))
        // The reader's case: a minute in.
        assertEquals(Offer(unread = true, finished = true), AudiobookMarks.offer(AudiobookProgress(60_000)))
        assertEquals(Offer(unread = true, finished = false), AudiobookMarks.offer(AudiobookProgress(0, finished = true)))
        assertEquals(Offer(unread = true, finished = false), AudiobookMarks.offer(AudiobookProgress(5_000, finished = true)))
    }

    @Test
    fun aSelectionOffersWhatAnyOfItTakes() {
        assertEquals(Offer(true, true), AudiobookMarks.offer(listOf(null, AudiobookProgress(0, finished = true))))
        assertEquals(Offer(false, true), AudiobookMarks.offer(listOf(null, AudiobookProgress(0))))
        assertEquals(Offer(false, false), AudiobookMarks.offer(emptyList()))
        assertFalse(Offer(false, false).any)
    }

    // Where it is now, and what a mark makes of it

    @Test
    fun theCurrentStateIsTheNewerSideWithItsSpeed() {
        val server = AudiobookProgress(500_000, updatedAt = iso(t0), speed = 1.5)
        // Nothing on this device: the server's, its speed.
        assertEquals(State(500_000, false, 1.5f), AudiobookMarks.current(null, server))
        // This device is newer (an unsent position): its own.
        val local = ListeningRecord(1, 700_000, 1.25f, false, t0 + 1_000)
        assertEquals(State(700_000, false, 1.25f), AudiobookMarks.current(local, server))
        // Nothing anywhere: the start at 1x.
        assertEquals(State(0, false, 1f), AudiobookMarks.current(null, null))
        // The server without a speed: this device's, else 1.
        assertEquals(State(500_000, false, 1.25f), AudiobookMarks.current(local.copy(recordedAt = t0 - 1_000), AudiobookProgress(500_000, updatedAt = iso(t0))))
    }

    @Test
    fun unreadGoesToTheStartAndFinishedKeepsThePosition() {
        val now = State(60_000, finished = false, speed = 1.2f)
        assertEquals(State(0, false, 1.2f), AudiobookMarks.target(AudiobookMark.Unread, now))
        assertEquals(State(60_000, true, 1.2f), AudiobookMarks.target(AudiobookMark.Finished, now))
        assertFalse(AudiobookMarks.target(AudiobookMark.Unread, State(0, true)).started)
        assertFalse(AudiobookMarks.target(AudiobookMark.Finished, now).inProgress)
    }

    @Test
    fun aMarkIsRecordedNowWithNoListeningTimeOfItsOwn() {
        val record = AudiobookMarks.record(7, State(0, false, 1.5f), nowMs = t0, latest = null)
        assertEquals(ListeningRecord(7, 0, 1.5f, false, t0, playedMs = 0), record)
        // An older record on this device: still now.
        assertEquals(t0, AudiobookMarks.record(7, State(0, false), t0, ListeningRecord(7, 9, recordedAt = t0 - 5)).recordedAt)
    }

    @Test
    fun aMarkIsAlwaysNewerThanWhatThisDeviceRecordedBefore() {
        // The pause's save in the same millisecond, or a clock that went back: just after it.
        assertEquals(t0 + 1, AudiobookMarks.record(7, State(0, false), t0, ListeningRecord(7, 9, recordedAt = t0)).recordedAt)
        assertEquals(t0 + 5_001, AudiobookMarks.record(7, State(0, false), t0, ListeningRecord(7, 9, recordedAt = t0 + 5_000)).recordedAt)
    }

    @Test
    fun theBodySentIsTheContractsMark() {
        val record = AudiobookMarks.record(7, AudiobookMarks.target(AudiobookMark.Unread, State(60_000, false, 1f)), t0, null)
        val body = ApiClient.audiobookProgressBody(record.positionMs, record.speed, record.finished, ListeningSync.isoOf(record.recordedAt), record.playedMs)
        assertEquals("0", body["position_ms"]!!.jsonPrimitive.content)
        assertEquals("false", body["finished"]!!.jsonPrimitive.content)
        assertEquals("0", body["played_ms"]!!.jsonPrimitive.content)
        assertEquals("2026-12-02T10:00:00Z", body["recorded_at"]!!.jsonPrimitive.content)
    }

    @Test
    fun messages() {
        assertEquals("Marked as unread.", AudiobookMarks.message(AudiobookMark.Unread))
        assertEquals("Marked as finished.", AudiobookMarks.message(AudiobookMark.Finished))
        assertEquals("Marked 3 audiobooks as finished.", AudiobookMarks.message(AudiobookMark.Finished, 3))
    }

    // Through the store

    @Test
    fun aMarkReplacesAnUnsentPositionAndAnOlderOneNeverOverwritesIt() = runTest {
        val store = ListeningStore(file())
        store.record(ListeningRecord(1, 60_000, 1f, false, t0))
        val mark = store.mark(1, State(0, false), nowMs = t0 + 10)
        assertEquals(0L, store.latest(1)?.positionMs)
        assertEquals(1, store.pendingCount())
        // A late save of the old position (the player's, recorded before the mark): kept out.
        assertFalse(store.record(ListeningRecord(1, 60_000, 1f, false, t0 + 5)))
        assertEquals(0L, store.latest(1)?.positionMs)
        val sent = mutableListOf<ListeningRecord>()
        store.flush { sent += it }
        assertEquals(1, sent.size)
        assertEquals(0L, sent.single().positionMs)
        assertTrue(sent.single().recordedAt >= mark.recordedAt)
    }

    @Test
    fun aMarkInTheSameMillisecondAsTheLastSaveStillWins() = runTest {
        val store = ListeningStore(file())
        store.record(ListeningRecord(1, 60_000, 1f, false, t0))
        val mark = store.mark(1, State(60_000, true), nowMs = t0)
        assertEquals(t0 + 1, mark.recordedAt)
        assertTrue(store.latest(1)!!.finished)
    }

    @Test
    fun aMarkCarriesOnlyListeningReallyDoneAndNotSentYet() = runTest {
        val store = ListeningStore(file())
        // Nothing listened: played_ms 0.
        assertEquals(0L, store.mark(2, State(0, false), t0).playedMs)
        // 40 s really played and not acknowledged: it goes with the mark (real time, credited once), nothing added.
        store.record(ListeningRecord(1, 60_000, 1f, false, t0), played = mapOf(1 to 40_000L))
        val mark = store.mark(1, State(0, false), t0 + 100)
        assertEquals(40_000L, mark.playedMs)
        store.flush { }
        assertEquals(0L, store.unacknowledgedPlayed(1))
        // Undo afterwards adds nothing either.
        assertEquals(0L, store.mark(1, State(60_000, false), t0 + 200).playedMs)
    }

    @Test
    fun aMarkWaitsOfflineAndGoesLater() = runTest {
        val store = ListeningStore(file())
        store.mark(1, State(10_000, true), t0)
        assertEquals(ListeningStore.FlushOutcome.Stalled(0, 1), store.flush { throw ApiError.Unreachable("offline") })
        assertTrue(store.latest(1)!!.finished)
        val sent = mutableListOf<ListeningRecord>()
        store.flush { sent += it }
        assertTrue(sent.single().finished)
        assertEquals(10_000L, sent.single().positionMs)
    }

    @Test
    fun aMarkMadeWhileTheOldPositionIsOnTheWireStaysPending() = runTest {
        val store = ListeningStore(file())
        store.record(ListeningRecord(1, 60_000, 1f, false, t0))
        val gate = CompletableDeferred<Unit>()
        val sent = mutableListOf<ListeningRecord>()
        val flushing = launch { store.flush { sent += it; gate.await() } }
        runCurrent()
        store.mark(1, State(0, false), t0 + 10)
        gate.complete(Unit)
        flushing.join()
        // The old one went; the mark is still to go, and goes next.
        assertEquals(1, store.pendingCount())
        store.flush { sent += it }
        assertEquals(listOf(60_000L, 0L), sent.map { it.positionMs })
    }

    @Test
    fun undoPutsItBackAsANewerWrite() = runTest {
        val store = ListeningStore(file())
        store.record(ListeningRecord(1, 60_000, 1.5f, false, t0))
        val previous = AudiobookMarks.current(store.latest(1), null)
        store.mark(1, AudiobookMarks.target(AudiobookMark.Unread, previous), t0 + 10)
        val undo = store.mark(1, previous, t0 + 10)
        assertEquals(60_000L, undo.positionMs)
        assertEquals(1.5f, undo.speed)
        assertEquals(t0 + 11, undo.recordedAt)
    }

    // Shown at once

    private fun summary(id: Int, position: Long, finished: Boolean = false, at: Long = t0) =
        AudiobookSummary(id, title = "Book $id", durationMs = 43_260_000, progress = AudiobookProgress(position, finished, iso(at)))

    @Test
    fun unreadTakesItOutOfContinueListeningAndUndoBringsItBack() {
        val list = listOf(summary(1, 60_000), summary(2, 3_600_000))
        val unread = mapOf(1 to AudiobookMarks.Overlay(0, false, 1f, t0 + 1_000))
        assertEquals(listOf(2), AudiobookMarks.continuing(list, unread).map { it.id })
        val finished = mapOf(1 to AudiobookMarks.Overlay(60_000, true, 1f, t0 + 1_000))
        assertEquals(listOf(2), AudiobookMarks.continuing(list, finished).map { it.id })
        // Undo: back in progress, at its position.
        val undone = mapOf(1 to AudiobookMarks.Overlay(60_000, false, 1f, t0 + 2_000))
        assertEquals(listOf(1, 2), AudiobookMarks.continuing(list, undone).map { it.id })
        assertEquals(list, AudiobookMarks.continuing(list, emptyMap()))
    }

    @Test
    fun aListRowShowsNoProgressOnceUnreadAndFinishedOnceFinished() {
        val item = summary(1, 60_000)
        val unread = AudiobookMarks.shown(item, mapOf(1 to AudiobookMarks.Overlay(0, false, 1f, t0 + 1)))
        assertFalse(unread.started)
        assertEquals(0f, unread.fraction)
        val finished = AudiobookMarks.shown(item, mapOf(1 to AudiobookMarks.Overlay(60_000, true, 1f, t0 + 1)))
        assertTrue(finished.progress!!.finished)
        // Another audiobook is untouched.
        assertEquals(summary(2, 5), AudiobookMarks.shown(summary(2, 5), mapOf(1 to AudiobookMarks.Overlay(0, false, 1f, t0 + 1))))
    }

    @Test
    fun theServersNewerProgressWinsOverAMark() {
        // Listened to again on another device after the mark: the server's list shows that.
        val later = summary(1, 120_000, at = t0 + 60_000)
        val overlay = mapOf(1 to AudiobookMarks.Overlay(0, false, 1f, t0 + 1_000))
        assertEquals(later, AudiobookMarks.shown(later, overlay))
        assertEquals(listOf(later), AudiobookMarks.continuing(listOf(later), overlay))
        // No time from the server, or none readable: the mark shows.
        assertTrue(AudiobookMarks.applies(overlay[1], null))
        assertTrue(AudiobookMarks.applies(overlay[1], "yesterday"))
        assertFalse(AudiobookMarks.applies(null, null))
    }

    @Test
    fun listeningNowDropsAMarkedBookAndFollowsAnUndo() {
        val book = StatsListeningNow(1, "A Court of Thorns and Roses", positionMs = 60_000, durationMs = 43_260_000, percent = 0, updatedAt = iso(t0))
        val other = StatsListeningNow(2, "Other", positionMs = 10, durationMs = 100, percent = 10, updatedAt = iso(t0))
        assertEquals(listOf(other), AudiobookMarks.listeningNow(listOf(book, other), mapOf(1 to AudiobookMarks.Overlay(0, false, 1f, t0 + 1))))
        assertEquals(listOf(other), AudiobookMarks.listeningNow(listOf(book, other), mapOf(1 to AudiobookMarks.Overlay(60_000, true, 1f, t0 + 1))))
        val undone = AudiobookMarks.listeningNow(listOf(book), mapOf(1 to AudiobookMarks.Overlay(21_630_000, false, 1f, t0 + 2))).single()
        assertEquals(21_630_000L, undone.positionMs)
        assertEquals(50, undone.percent)
        // Its menu: in progress, so both are offered.
        assertEquals(Offer(true, true), AudiobookMarks.offer(AudiobookMarks.progressOf(book)))
    }
}
