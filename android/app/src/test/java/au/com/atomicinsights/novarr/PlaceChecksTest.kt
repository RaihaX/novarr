package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.advanceTimeBy
import kotlinx.coroutines.test.currentTime
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.PlaceChecks
import au.com.atomicinsights.novarr.domain.SavedCopyGrace
import au.com.atomicinsights.novarr.store.ListeningStore

/** Asking the server for a newer place before a paused or restored audiobook plays. */
@OptIn(ExperimentalCoroutinesApi::class)
class PlaceChecksTest {
    private val book = 7

    /** The wall clock at the test's start; this device's last record is older, the other device's newer. */
    private val t0 = ListeningSync.parseInstant("2026-12-10T10:00:00Z")!!
    private val here = ListeningRecord(book, 100_000, recordedAt = t0 - 60_000)
    private val further = AudiobookProgress(positionMs = 900_000, updatedAt = ListeningSync.isoOf(t0 - 10_000))
    private val older = AudiobookProgress(positionMs = 40_000, updatedAt = ListeningSync.isoOf(t0 - 90_000))

    /** The listening model's part in it, on a player whose position is a number; its rules are the real ones. */
    private inner class Model(private val scope: TestScope, private val answer: suspend () -> AudiobookProgress?) {
        val store = ListeningStore(File(Files.createTempDirectory("place").toFile(), ListeningStore.FILE))
        private val background: CoroutineScope = scope.backgroundScope
        val checks = PlaceChecks<AudiobookProgress>(background) { scope.currentTime }
        var position = here.positionMs
        var playing = false
        var questions = 0

        fun check() = checks.check(book) {
            questions++
            answer()?.let { server ->
                val resolved = ListeningSync.resolve(store.latest(book), server)
                if (!resolved.fromLocal && checks.mayMove(book, playing)) position = resolved.positionMs
                PlaceChecks.Answer(server, serverNewer = !resolved.fromLocal)
            }
        }

        suspend fun play() {
            if (checks.needed(book, playing)) check().answer(SavedCopyGrace.AUDIOBOOK_MS)
            checks.hold(book)
            playing = true
        }

        /** [ms] of listening, then a record (the 15-second save, or a pause's). */
        suspend fun listen(ms: Long) {
            scope.advanceTimeBy(ms)
            scope.runCurrent()
            position += ms
            record(ms)
        }

        /** The listener goes to [target]. */
        suspend fun seek(target: Long) {
            checks.stay(book)
            position = target
            record(0)
        }

        private suspend fun record(played: Long) {
            val record = ListeningRecord(book, position, recordedAt = t0 + scope.currentTime)
            if (checks.holding(book)) {
                checks.keep(book) { background.launch { store.record(record.copy(positionMs = position)) } }
                store.addPlayed(mapOf(book to played))
            } else {
                store.record(record, mapOf(book to played))
            }
        }
    }

    private suspend fun TestScope.restored(answer: suspend () -> AudiobookProgress?) = Model(this, answer).also {
        it.store.record(here)
        it.store.flush { }
    }

    // The rule

    @Test
    fun onlyABookThatIsNotPlayingAndNotJustCheckedIsChecked() {
        assertTrue(PlaceChecks.needed(playing = false, answeredAt = null, now = 5))
        assertFalse(PlaceChecks.needed(playing = false, answeredAt = 5, now = 5 + PlaceChecks.RECENT_MS))
        assertTrue(PlaceChecks.needed(playing = false, answeredAt = 5, now = 6 + PlaceChecks.RECENT_MS))
        assertFalse(PlaceChecks.needed(playing = true, answeredAt = null, now = 5))
    }

    // Playing

    @Test
    fun aRestoredBookTakesTheNewerPlaceBeforeItsFirstRecord() = runTest {
        val model = restored { delay(200); further }
        model.play()
        assertEquals(200L, currentTime)
        assertEquals(900_000L, model.position)
        model.listen(15_000)
        assertEquals(listOf(915_000L), model.store.pending().map { it.positionMs })
    }

    @Test
    fun aSlowServerHoldsTheRecordsAndStillMovesTheBook() = runTest {
        val model = restored { delay(20_000); further }
        model.play()
        // Never a longer wait than this.
        assertEquals(SavedCopyGrace.AUDIOBOOK_MS, currentTime)
        assertEquals(100_000L, model.position)
        model.listen(15_000)
        assertEquals(0, model.store.pendingCount())
        assertEquals(here.positionMs, model.store.latest(book)?.positionMs)
        // The time listened is already safe.
        assertEquals(15_000L, model.store.unacknowledgedPlayed(book))
        advanceTimeBy(2_001)
        runCurrent()
        assertEquals(900_000L, model.position)
        assertEquals(0, model.store.pendingCount())
        // Recording again, from there, with all of the time listened.
        model.listen(10_000)
        val record = model.store.pending().single()
        assertEquals(910_000L, record.positionMs)
        assertEquals(25_000L, record.playedMs)
    }

    @Test
    fun aFailingServerLetsRecordingCarryOnHere() = runTest {
        val model = restored { delay(10_000); null }
        model.play()
        model.listen(5_000)
        assertEquals(0, model.store.pendingCount())
        advanceTimeBy(2_001)
        runCurrent()
        // What was held back is recorded at once.
        val record = model.store.pending().single()
        assertEquals(105_000L, record.positionMs)
        assertEquals(5_000L, record.playedMs)
        model.listen(15_000)
        assertEquals(120_000L, model.store.pending().single().positionMs)
        // A failure is no answer: the next play asks again.
        assertTrue(model.checks.needed(book, playing = false))
    }

    @Test
    fun offlineItPlaysAndRecordsAtOnce() = runTest {
        val model = restored { null }
        model.play()
        assertEquals(0L, currentTime)
        model.listen(15_000)
        assertEquals(115_000L, model.store.pending().single().positionMs)
    }

    @Test
    fun aSlowAnswerThatIsOlderKeepsThePlaceHere() = runTest {
        val model = restored { delay(10_000); older }
        model.play()
        model.listen(5_000)
        advanceTimeBy(2_001)
        runCurrent()
        assertEquals(105_000L, model.position)
        assertEquals(105_000L, model.store.pending().single().positionMs)
    }

    @Test
    fun aSeekDuringTheHoldWins() = runTest {
        val model = restored { delay(20_000); further }
        model.play()
        model.listen(5_000)
        assertEquals(0, model.store.pendingCount())
        model.seek(300_000)
        // Recorded at once, with the time listened before it.
        assertFalse(model.checks.holding(book))
        val record = model.store.pending().single()
        assertEquals(300_000L, record.positionMs)
        assertEquals(5_000L, record.playedMs)
        // Paused and played again while the question is still open: the choice stands.
        model.playing = false
        model.play()
        assertFalse(model.checks.holding(book))
        model.playing = false
        advanceTimeBy(12_001)
        runCurrent()
        assertEquals(300_000L, model.position)
        assertEquals(300_000L, model.store.pending().single().positionMs)
    }

    @Test
    fun aChosenPlaceStandsEvenAgainstALaterServerTime() = runTest {
        // The other device's clock is ahead: by time alone its place would look newer than the seek.
        val ahead = AudiobookProgress(positionMs = 900_000, updatedAt = ListeningSync.isoOf(t0 + 3_600_000))
        val model = restored { delay(20_000); ahead }
        model.play()
        model.seek(300_000)
        model.playing = false
        advanceTimeBy(17_001)
        runCurrent()
        assertEquals(300_000L, model.position)
        // Only for this question: the next one may move it again.
        assertTrue(model.checks.mayMove(book, playing = false))
    }

    @Test
    fun aPlayingBookIsNotMoved() = runTest {
        var answers = 0
        // The first answer knows of nothing newer; the next one does.
        val model = restored { if (++answers == 1) older else further.also { delay(5_000) } }
        model.play()
        model.listen(1_000)
        assertFalse(model.checks.needed(book, model.playing))
        // Asked for something else (its bookmarks, say) while it plays.
        model.check()
        model.listen(15_000)
        assertEquals(116_000L, model.position)
        assertEquals(116_000L, model.store.pending().single().positionMs)
    }

    // The questions

    @Test
    fun theWaitCountsFromWhenTheServerWasAsked() = runTest {
        val model = restored { awaitCancellation() }
        // The player screen opened, then play 2 seconds later: one question, one more second.
        model.check()
        advanceTimeBy(2_000)
        model.play()
        assertEquals(SavedCopyGrace.AUDIOBOOK_MS, currentTime)
        assertEquals(1, model.questions)
        assertTrue(model.checks.holding(book))
    }

    @Test
    fun aRecentAnswerIsNotAskedForAgain() = runTest {
        val model = restored { older }
        model.play()
        model.playing = false
        advanceTimeBy(30_000)
        model.play()
        assertEquals(1, model.questions)
        model.playing = false
        advanceTimeBy(31_000)
        model.play()
        assertEquals(2, model.questions)
    }

    @Test
    fun aPausedBookIsNotHeldBack() = runTest {
        val model = restored { awaitCancellation() }
        model.check()
        runCurrent()
        // A seek or a mark made by hand while it is paused is recorded as ever.
        assertFalse(model.checks.holding(book))
    }

    @Test
    fun anotherServerOrAccountForgetsTheQuestions() = runTest {
        val gate = CompletableDeferred<AudiobookProgress?>()
        val model = restored { gate.await() }
        model.play()
        var recorded = false
        model.checks.keep(book) { recorded = true }
        model.checks.reset()
        gate.complete(null)
        runCurrent()
        assertFalse(model.checks.holding(book))
        assertFalse(recorded)
        assertTrue(model.checks.needed(book, playing = false))
    }

    @Test
    fun anAskThatBreaksStillLetsGo() = runTest {
        val checks = PlaceChecks<String>(CoroutineScope(backgroundScope.coroutineContext + kotlinx.coroutines.SupervisorJob())) { currentTime }
        var recorded = false
        val check = checks.check(book) { delay(5_000); error("disk full") }
        assertNull(check.answer(3_000))
        checks.hold(book)
        checks.keep(book) { recorded = true }
        advanceTimeBy(2_001)
        runCurrent()
        assertTrue(recorded)
        assertNull(check.answerSoFar())
    }
}
