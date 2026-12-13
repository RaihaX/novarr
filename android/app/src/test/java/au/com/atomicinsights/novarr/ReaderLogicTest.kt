package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.ReadingPosition
import au.com.atomicinsights.novarr.domain.LatestPosition
import au.com.atomicinsights.novarr.domain.LatestPosition.ManualJump
import au.com.atomicinsights.novarr.domain.MediumUnit
import au.com.atomicinsights.novarr.domain.ProgressTracker
import au.com.atomicinsights.novarr.domain.WriteRetry
import au.com.atomicinsights.novarr.domain.ProgressTracker.Decision
import au.com.atomicinsights.novarr.domain.ReadingMode
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.hasUnsentChapterWrite

class ProgressTrackerTest {
    private var now = 100_000L
    private val tracker = ProgressTracker(4_000) { now }

    @Test
    fun firstPositionGoesAtOnceThenThrottles() {
        tracker.reset(read = false, progress = null)
        assertEquals(Decision.SendNow, tracker.moved(10))
        assertEquals(10, tracker.takePending())
        now += 1_000
        assertEquals(Decision.SendAfter(3_000), tracker.moved(20))
        now += 500
        // Already scheduled: the pending send will carry the newest position.
        assertEquals(Decision.AlreadyScheduled, tracker.moved(25))
        now += 2_500
        assertEquals(25, tracker.takePending())
        now += 4_000
        assertEquals(Decision.SendNow, tracker.moved(30))
    }

    @Test
    fun unchangedPositionIsNotResent() {
        tracker.reset(read = false, progress = 40)
        tracker.moved(40)
        assertNull(tracker.takePending())
        assertNull(tracker.takePending())
    }

    @Test
    fun hundredIsReservedForTheEnd() {
        tracker.reset(read = false, progress = null)
        tracker.moved(150)
        assertEquals(99, tracker.takePending())
        assertEquals(99, ProgressTracker.progressFor(9, 10))
        assertEquals(0, ProgressTracker.progressFor(0, 10))
        assertEquals(50, ProgressTracker.progressFor(5, 11))
        assertEquals(0, ProgressTracker.progressFor(0, 1))
    }

    @Test
    fun reachingTheEndMarksReadOnceAndDropsThePendingPosition() {
        tracker.reset(read = false, progress = 30)
        tracker.moved(80)
        assertTrue(tracker.reachedEnd())
        assertNull(tracker.takePending())
        assertFalse(tracker.reachedEnd())
        assertEquals(100, tracker.current)
    }

    @Test
    fun anAlreadyReadChapterIsNotMarkedAgain() {
        tracker.reset(read = true, progress = 100)
        assertFalse(tracker.reachedEnd())
    }

    @Test
    fun pendingSinceTracksTheOldestUnsentPosition() {
        tracker.reset(read = false, progress = null)
        tracker.moved(5)
        tracker.takePending()
        now += 1_000
        tracker.moved(6)
        val since = tracker.pendingSince
        now += 500
        tracker.moved(7)
        assertEquals(since, tracker.pendingSince)
        tracker.takePending()
        assertNull(tracker.pendingSince)
    }

    @Test
    fun heldPositionsAreTrackedButNotSentUntilReleased() {
        tracker.reset(read = false, progress = 10)
        tracker.hold()
        assertEquals(Decision.Held, tracker.moved(30))
        now += 10_000
        assertEquals(Decision.Held, tracker.moved(35))
        assertNull(tracker.takePending())
        assertEquals(35, tracker.current)
        tracker.release()
        assertEquals(35, tracker.takePending())
        assertEquals(Decision.SendAfter(4_000), tracker.moved(40))
    }

    @Test
    fun holdSurvivesAChapterReset() {
        tracker.hold()
        tracker.reset(read = false, progress = null)
        assertTrue(tracker.holding)
        assertEquals(Decision.Held, tracker.moved(5))
    }

    @Test
    fun discardingDropsTheHeldPosition() {
        tracker.reset(read = false, progress = 10)
        tracker.hold()
        tracker.moved(60)
        tracker.discardPending()
        tracker.release()
        assertNull(tracker.takePending())
        assertEquals(10, tracker.current)
        assertNull(tracker.pendingSince)
    }

    @Test
    fun positionsTakenWhileHoldingDontCountAsReadHereMoreRecently() {
        tracker.reset(read = false, progress = null)
        tracker.hold()
        tracker.moved(20)
        assertEquals(now, tracker.pendingSince)
        assertNull(tracker.unheldPendingSince)
        // Released: from now on it is an ordinary unsent position.
        tracker.release()
        assertEquals(tracker.pendingSince, tracker.unheldPendingSince)
    }

    @Test
    fun anUnsentPositionFromBeforeTheHoldStillCounts() {
        tracker.reset(read = false, progress = null)
        tracker.moved(5)
        tracker.takePending()
        now += 1_000
        tracker.moved(10) // scheduled, not yet sent
        val since = now
        tracker.hold()
        now += 500
        tracker.moved(15)
        assertEquals(since, tracker.unheldPendingSince)
    }

    @Test
    fun theHeldPositionCanBeTakenWhileTheHoldStays() {
        tracker.reset(read = false, progress = 10)
        tracker.hold()
        tracker.moved(12)
        assertEquals(12, tracker.takeHeld())
        assertTrue(tracker.holding)
        // Nothing new since: nothing to take, and later positions are still held.
        assertNull(tracker.takeHeld())
        assertEquals(Decision.Held, tracker.moved(14))
        assertNull(tracker.takePending())
    }

    @Test
    fun theReadMarkIsWrittenWhileHolding() {
        tracker.reset(read = false, progress = 10)
        tracker.hold()
        tracker.moved(80)
        assertTrue(tracker.reachedEnd())
        assertNull(tracker.pendingSince)
        tracker.release()
        assertNull(tracker.takePending())
    }
}

class UnsentChapterWriteTest {
    private fun write(kind: WriteKind) = PendingWrite("id", kind, 0L, 9)

    @Test
    fun onlyWritesForThatChapterCount() {
        val writes = listOf(write(WriteKind.Progress(1, 40, false)), write(WriteKind.SetRead(2, true)))
        assertTrue(hasUnsentChapterWrite(writes, 1))
        assertTrue(hasUnsentChapterWrite(writes, 2))
        assertFalse(hasUnsentChapterWrite(writes, 3))
        assertFalse(hasUnsentChapterWrite(emptyList(), 1))
    }

    @Test
    fun markingUnreadCountsBulkMarkingDoesNot() {
        assertTrue(hasUnsentChapterWrite(listOf(write(WriteKind.SetRead(3, false))), 3))
        val bulk = write(WriteKind.BulkRead(BulkReadRequest(read = true, scope = "up_to", novelId = 9, anchorId = 3)))
        assertFalse(hasUnsentChapterWrite(listOf(bulk), 3))
    }
}

class LatestPositionTest {
    private val me = "a_ME0000000"
    private fun position(
        chapter: Int = 124,
        progress: Int? = 40,
        device: String? = "k_kindle01",
        at: String? = "2026-11-18T02:10:00+00:00",
        downloaded: Boolean? = true,
    ) = ReadingPosition(chapter, "Chapter 124: The Gate", "124", progress, downloaded, device, "Kindle", at, 7200)

    private fun offer(
        p: ReadingPosition?,
        chapter: Int = 100,
        local: Int? = null,
        newer: Boolean = false,
        declined: Long? = null,
        canOpen: Boolean = true,
    ) = LatestPosition.shouldOffer(p, me, chapter, local, newer, declined, canOpen)

    @Test
    fun offersAnotherDevicesPositionElsewhere() = assertTrue(offer(position()))

    @Test
    fun rule1NeedsAnotherKnownDevice() {
        assertFalse(offer(null))
        assertFalse(offer(position(device = null)))
        assertFalse(offer(position(device = me)))
    }

    @Test
    fun rule2LocalUnsentProgressWins() = assertFalse(offer(position(), newer = true))

    @Test
    fun rule3SameChapterNeedsFivePoints() {
        assertFalse(offer(position(chapter = 100, progress = 40), chapter = 100, local = 37))
        assertTrue(offer(position(chapter = 100, progress = 40), chapter = 100, local = 35))
        assertTrue(offer(position(chapter = 100, progress = 40), chapter = 100, local = null))
        // Same chapter without a percentage means "here".
        assertFalse(offer(position(chapter = 100, progress = null), chapter = 100))
    }

    @Test
    fun rule4DeclinedPositionIsNotOfferedAgain() {
        val at = LatestPosition.parseInstant("2026-11-18T02:10:00+00:00")!!
        assertFalse(offer(position(), declined = at))
        assertTrue(offer(position(at = "2026-11-18T03:00:00Z"), declined = at))
        assertFalse(offer(position(at = null), declined = at))
    }

    @Test
    fun rule5MustBeOpenable() = assertFalse(offer(position(), canOpen = false))

    @Test
    fun localIsNewerComparesAgesOnThisDevicesClock() {
        val now = 10_000_000L
        assertTrue(LatestPosition.localIsNewer(listOf(now - 60_000), ageSeconds = 7200, now = now))
        assertFalse(LatestPosition.localIsNewer(listOf(now - 8_000_000), ageSeconds = 7200, now = now))
        assertFalse(LatestPosition.localIsNewer(listOf(now), ageSeconds = null, now = now))
        assertFalse(LatestPosition.localIsNewer(emptyList(), ageSeconds = 7200, now = now))
    }

    @Test
    fun messageFollowsTheContract() {
        assertEquals("Chapter 124: The Gate · 40% was read on Kindle 2 hours ago. Go there?", LatestPosition.message(position()))
        val bare = ReadingPosition(5, null, "6", progress = 100, deviceName = null, ageSeconds = 30)
        assertEquals("Chapter 6 was read on another device just now. Go there?", LatestPosition.message(bare))
    }

    @Test
    fun relativeTimes() {
        assertEquals("1 minute ago", LatestPosition.relativeTime(60))
        assertEquals("5 minutes ago", LatestPosition.relativeTime(300))
        assertEquals("yesterday", LatestPosition.relativeTime(90_000))
        assertEquals("3 days ago", LatestPosition.relativeTime(3 * 86_400))
        assertEquals("2 weeks ago", LatestPosition.relativeTime(14 * 86_400))
        assertEquals("1 year ago", LatestPosition.relativeTime(400 * 86_400))
    }

    @Test
    fun progressToItem() {
        assertNull(LatestPosition.itemIndex(0, 50))
        assertNull(LatestPosition.itemIndex(50, 1))
        assertEquals(49, LatestPosition.itemIndex(100, 50))
        assertEquals(5, LatestPosition.itemIndex(50, 11))
    }
}

/**
 * Reading on behind the "read on another device" prompt: the reader's rules
 * (BaseReaderViewModel.moved / leave) played through the tracker and the
 * pure decisions. Leaving with the prompt open used to drop the held
 * position whatever had been read; now only an untouched prompt does.
 */
class ReadingBehindThePromptTest {
    private var now = 100_000L
    private val tracker = ProgressTracker(4_000) { now }

    /** The chapter restored at item [restoreIndex] of [count], a check holding, then the prompt up. */
    private fun promptShownAfterRestore(restoreIndex: Int, count: Int, saved: Int?): Int {
        tracker.reset(read = false, progress = saved)
        tracker.hold()
        return ProgressTracker.progressFor(restoreIndex, count)
    }

    @Test
    fun readingOnFivePointsIsAnImplicitStayThatSendsThePosition() {
        val shownAt = promptShownAfterRestore(restoreIndex = 20, count = 101, saved = 20)
        tracker.moved(22)
        assertFalse(LatestPosition.readOnPastOffer(shownAt, 22))
        tracker.moved(25)
        assertTrue(LatestPosition.readOnPastOffer(shownAt, 25))
        // The prompt goes and the hold ends (no decline is stored): the position is sent.
        tracker.release()
        assertEquals(25, tracker.takePending())
        // Going back counts as well as going on.
        assertTrue(LatestPosition.readOnPastOffer(40, 35))
        assertFalse(LatestPosition.readOnPastOffer(null, 35))
    }

    @Test
    fun movedALittleThenLeftSendsTheHeldPosition() {
        val shownAt = promptShownAfterRestore(restoreIndex = 20, count = 101, saved = 20)
        tracker.moved(22)
        assertTrue(LatestPosition.sendHeldOnLeave(shownAt, tracker.pending))
        assertEquals(22, tracker.takeHeld())
    }

    @Test
    fun nothingMovedThenLeftDiscards() {
        val shownAt = promptShownAfterRestore(restoreIndex = 20, count = 101, saved = 20)
        assertFalse(LatestPosition.sendHeldOnLeave(shownAt, tracker.pending))
        // Moved away and back to the same place: nothing to tell the server either.
        tracker.moved(24)
        tracker.moved(20)
        assertFalse(LatestPosition.sendHeldOnLeave(shownAt, tracker.pending))
        tracker.discardPending()
        tracker.release()
        assertNull(tracker.takePending())
    }

    @Test
    fun theRestoredPageIsNotAMove() {
        // A 12-page chapter saved at 37%: the restore lands on page 4, which reports 36.
        val restore = LatestPosition.itemIndex(37, 12)!!
        val shownAt = promptShownAfterRestore(restore, 12, saved = 37)
        val reported = ProgressTracker.progressFor(restore, 12)
        tracker.moved(reported)
        assertFalse(LatestPosition.readOnPastOffer(shownAt, reported))
        assertFalse(LatestPosition.sendHeldOnLeave(shownAt, tracker.pending))
    }
}

class ManualJumpTest {
    private val me = "a_ME0000000"
    private fun position(
        chapter: Int = 124,
        progress: Int? = 40,
        device: String? = "k_kindle01",
        at: String? = "2026-11-18T02:10:00+00:00",
        downloaded: Boolean? = true,
    ) = ReadingPosition(chapter, "Chapter 124: The Gate", "124", progress, downloaded, device, "Kindle", at, 7200)

    /** The outcome only (the cases where the latest position is the target). */
    private fun decide(
        p: ReadingPosition?,
        chapter: Int = 100,
        local: Int? = null,
        newer: Boolean = false,
        canOpen: Boolean = true,
    ) = LatestPosition.manualDecision(p, null, me, chapter, local, newer, canOpen, otherCanOpen = false).outcome

    /** This device holds the latest position (chapter 100 at 30%); [other] is another device's from before. */
    private fun ownLatest(other: ReadingPosition?, local: Int? = 30, otherCanOpen: Boolean = true, newer: Boolean = false) =
        LatestPosition.manualDecision(
            position(chapter = 100, progress = 30, device = me), other, me, 100, local, newer,
            canOpen = true, otherCanOpen = otherCanOpen,
        )

    private fun otherPosition(chapter: Int = 124, progress: Int? = 40, ahead: Boolean = true, downloaded: Boolean? = true) =
        position(chapter = chapter, progress = progress, downloaded = downloaded).copy(ahead = ahead)

    @Test
    fun noPositionSavedYet() {
        assertEquals(LatestPosition.ManualAnswer(ManualJump.NONE, null), LatestPosition.manualDecision(null, otherPosition(), me, 100, null, false, true, true))
    }

    @Test
    fun anotherDevicesLatestIsTheTarget() {
        val p = position()
        assertEquals(LatestPosition.ManualAnswer(ManualJump.GO, p), LatestPosition.manualDecision(p, null, me, 100, null, false, true, false))
    }

    @Test
    fun ownLatestWithOtherAheadInAnotherChapterGoesThere() {
        val other = otherPosition(chapter = 124, ahead = true)
        assertEquals(LatestPosition.ManualAnswer(ManualJump.GO, other), ownLatest(other))
        // The same when unsent reading here is what makes this device newer.
        assertEquals(LatestPosition.ManualAnswer(ManualJump.GO, other), ownLatest(other, newer = true))
    }

    @Test
    fun ownLatestWithOtherNotAheadIsOwn() =
        assertEquals(ManualJump.OWN, ownLatest(otherPosition(chapter = 90, ahead = false)).outcome)

    @Test
    fun ownLatestWithOtherFurtherInThisChapterGoes() {
        val other = otherPosition(chapter = 100, progress = 40, ahead = true)
        assertEquals(LatestPosition.ManualAnswer(ManualJump.GO, other), ownLatest(other, local = 30))
    }

    @Test
    fun ownLatestWithOtherCloseOrBehindInThisChapterIsOwn() {
        assertEquals(ManualJump.OWN, ownLatest(otherPosition(chapter = 100, progress = 31), local = 30).outcome)
        assertEquals(ManualJump.OWN, ownLatest(otherPosition(chapter = 100, progress = 20, ahead = false), local = 30).outcome)
        assertEquals(ManualJump.OWN, ownLatest(otherPosition(chapter = 100, progress = null), local = 30).outcome)
    }

    @Test
    fun ownLatestWithOtherAheadThatCannotBeOpened() {
        val other = otherPosition(chapter = 124, ahead = true, downloaded = false)
        assertEquals(LatestPosition.ManualAnswer(ManualJump.UNAVAILABLE, other), ownLatest(other, otherCanOpen = false))
    }

    @Test
    fun ownLatestWithoutOther() = assertEquals(ManualJump.OWN, ownLatest(null).outcome)

    @Test
    fun anotherDevicesLatestWithNewerReadingHereStaysOwn() {
        val answer = LatestPosition.manualDecision(position(), otherPosition(), me, 100, 30, localNewer = true, canOpen = true, otherCanOpen = true)
        assertEquals(ManualJump.OWN, answer.outcome)
    }

    @Test
    fun ownDeviceOrNewerReadingHereIsOwn() {
        assertEquals(ManualJump.OWN, decide(position(device = me)))
        assertEquals(ManualJump.OWN, decide(position(), newer = true))
    }

    @Test
    fun samePlaceWithinOnePoint() {
        assertEquals(ManualJump.SAME, decide(position(chapter = 100, progress = 40), chapter = 100, local = 41))
        assertEquals(ManualJump.SAME, decide(position(chapter = 100, progress = 40), chapter = 100, local = 40))
        assertEquals(ManualJump.SAME, decide(position(chapter = 100, progress = 0), chapter = 100, local = null))
        // Same chapter without a percentage means "here".
        assertEquals(ManualJump.SAME, decide(position(chapter = 100, progress = null), chapter = 100, local = 70))
    }

    @Test
    fun sameChapterThreePointsApartGoesThoughThePromptWouldNot() {
        assertEquals(ManualJump.GO, decide(position(chapter = 100, progress = 40), chapter = 100, local = 37))
        assertFalse(LatestPosition.shouldOffer(position(chapter = 100, progress = 40), me, 100, 37, false, null, true))
    }

    @Test
    fun anEarlierStayHereDoesNotApply() {
        val declined = LatestPosition.parseInstant("2026-11-18T02:10:00+00:00")!!
        assertFalse(LatestPosition.shouldOffer(position(), me, 100, null, false, declined, true))
        assertEquals(ManualJump.GO, decide(position()))
    }

    @Test
    fun aChapterThatCannotBeOpened() = assertEquals(ManualJump.UNAVAILABLE, decide(position(downloaded = false), canOpen = false))

    @Test
    fun anotherChapterGoes() = assertEquals(ManualJump.GO, decide(position(chapter = 124), chapter = 100, local = 90))

    @Test
    fun messages() {
        val p = position()
        assertEquals("Moved to Chapter 124: The Gate · 40%, from Kindle, 2 hours ago.", LatestPosition.manualMessage(ManualJump.GO, p))
        assertEquals("Moved to Chapter 124: The Gate, from Kindle, 2 hours ago.", LatestPosition.manualMessage(ManualJump.GO, position(progress = null)))
        assertEquals("You're already at the furthest place you've read.", LatestPosition.manualMessage(ManualJump.OWN, p))
        assertEquals("Already there. Last read on Kindle, 2 hours ago.", LatestPosition.manualMessage(ManualJump.SAME, p))
        assertEquals("No saved place for this book yet.", LatestPosition.manualMessage(ManualJump.NONE, null))
        assertEquals(
            "The latest place is in Chapter 124: The Gate, which isn't downloaded yet.",
            LatestPosition.manualMessage(ManualJump.UNAVAILABLE, p),
        )
        assertEquals("Couldn't reach the server to check.", LatestPosition.manualMessage(ManualJump.UNREACHABLE, null))
        // Without a label, name or age: the same fallbacks as the prompt; a comic says "Issue".
        val bare = ReadingPosition(5, null, "6", progress = 12)
        assertEquals("Moved to Issue 6 · 12%, from another device, recently.", LatestPosition.manualMessage(ManualJump.GO, bare, MediumUnit.ISSUE))
    }
}

class WriteRetryTest {
    @Test
    fun fiveSecondsDoublingToAMinute() {
        assertEquals(listOf(5_000L, 10_000L, 20_000L, 40_000L, 60_000L, 60_000L), (0..5).map(WriteRetry::delayMs))
        assertEquals(60_000L, WriteRetry.delayMs(1_000))
        assertEquals(5_000L, WriteRetry.delayMs(-1))
    }
}

class RecheckOnReturnTest {
    @Test
    fun asksAgainOnlyAfterAMinuteAway() {
        assertFalse(LatestPosition.recheckOnReturn(null, 1_000_000))
        assertFalse(LatestPosition.recheckOnReturn(1_000_000, 1_059_999))
        assertTrue(LatestPosition.recheckOnReturn(1_000_000, 1_060_000))
        assertTrue(LatestPosition.recheckOnReturn(1_000_000, 5_000_000))
    }
}

class ReadingModeTest {
    @Test
    fun followsTheSeriesReadingMode() {
        assertEquals(ReadingMode.RIGHT_TO_LEFT, ReadingMode.from("rtl"))
        assertEquals(ReadingMode.LEFT_TO_RIGHT, ReadingMode.from("ltr"))
        assertEquals(ReadingMode.VERTICAL, ReadingMode.from(" Vertical "))
        assertTrue(ReadingMode.from("rtl").paged && ReadingMode.from("rtl").rightToLeft)
        assertFalse(ReadingMode.from("vertical").paged)
    }

    @Test
    fun unknownModesFallBackToLeftToRightLikeTheServer() {
        assertEquals(ReadingMode.LEFT_TO_RIGHT, ReadingMode.from(null))
        assertEquals(ReadingMode.LEFT_TO_RIGHT, ReadingMode.from("webtoon"))
    }
}

/** The furthest-place rules (servers that send `furthest`): never backwards, whoever wrote last. */
class FurthestPositionTest {
    private val me = "a_ME0000000"
    private fun furthest(
        chapter: Int = 124,
        progress: Int? = 40,
        ahead: Boolean = true,
        device: String? = "b_boox0001",
        at: String? = "2026-11-18T02:10:00+00:00",
    ) = ReadingPosition(chapter, "Chapter 124: The Gate", "124", progress, true, device, "Boox", at, 7200, ahead = ahead)

    /** The series' latest: often this device's own (the Boox wrote last in the bug, or this phone did). */
    private val latest = ReadingPosition(90, null, "90", 10, true, "b_boox0001", "Boox", "2026-11-18T03:00:00+00:00", 60)

    private fun decide(f: ReadingPosition?, chapter: Int = 100, local: Int? = 30, canOpen: Boolean = true, position: ReadingPosition? = latest) =
        LatestPosition.manualFurthestDecision(position, f, chapter, local, canOpen)

    private fun offer(f: ReadingPosition?, chapter: Int = 100, local: Int? = 30, declined: Long? = null, canOpen: Boolean = true) =
        LatestPosition.shouldOfferFurthest(f, me, chapter, local, declined, canOpen)

    // The button

    @Test
    fun furthestAheadInAnotherChapterGoes() {
        val f = furthest(chapter = 124)
        assertEquals(LatestPosition.ManualAnswer(ManualJump.GO, f), decide(f))
    }

    @Test
    fun furthestBehindIsOwnEvenWhenItWroteLast() {
        // The latest position is another device's in an older chapter: no jump backwards.
        assertEquals(ManualJump.OWN, decide(furthest(chapter = 90, ahead = false)).outcome)
        assertEquals(ManualJump.OWN, decide(null).outcome)
    }

    @Test
    fun sameChapterWithinOnePointIsOwnFurtherGoes() {
        assertEquals(ManualJump.OWN, decide(furthest(chapter = 100, progress = 31), local = 30).outcome)
        assertEquals(ManualJump.OWN, decide(furthest(chapter = 100, progress = 30), local = 30).outcome)
        assertEquals(ManualJump.GO, decide(furthest(chapter = 100, progress = 32), local = 30).outcome)
        // From the top of the chapter.
        assertEquals(ManualJump.GO, decide(furthest(chapter = 100, progress = 2), local = null).outcome)
        // No percentage means "here".
        assertEquals(ManualJump.OWN, decide(furthest(chapter = 100, progress = null), local = 30).outcome)
    }

    @Test
    fun furthestThatCannotBeOpened() {
        val f = furthest(chapter = 124)
        assertEquals(LatestPosition.ManualAnswer(ManualJump.UNAVAILABLE, f), decide(f, canOpen = false))
    }

    @Test
    fun noPositionAndNoFurthestIsNone() {
        assertEquals(LatestPosition.ManualAnswer(ManualJump.NONE, null), decide(null, position = null))
        // Only this device has read the series: there is a position but nothing further.
        assertEquals(ManualJump.OWN, decide(null, position = latest.copy(deviceId = me)).outcome)
    }

    @Test
    fun ownMessageNamesTheFurthestPlace() {
        assertEquals("You're already at the furthest place you've read.", LatestPosition.manualMessage(ManualJump.OWN, latest))
    }

    // The prompt

    @Test
    fun promptOffersFurthestAhead() {
        assertTrue(offer(furthest(chapter = 124)))
        assertTrue(offer(furthest(chapter = 100, progress = 35), local = 30))
        assertTrue(offer(furthest(chapter = 100, progress = 5), local = null))
    }

    @Test
    fun promptNotOfferedBehindOrMissing() {
        assertFalse(offer(null))
        assertFalse(offer(furthest(chapter = 90, ahead = false)))
    }

    @Test
    fun promptNeedsAnotherKnownDevice() {
        assertFalse(offer(furthest(device = me)))
        assertFalse(offer(furthest(device = null)))
    }

    @Test
    fun promptSameChapterNeedsFivePoints() {
        assertFalse(offer(furthest(chapter = 100, progress = 34), local = 30))
        assertFalse(offer(furthest(chapter = 100, progress = null), local = 30))
        // Behind here though the server said ahead (this device read on since asking).
        assertFalse(offer(furthest(chapter = 100, progress = 40), local = 60))
    }

    @Test
    fun promptRespectsAnEarlierStayHere() {
        val at = LatestPosition.parseInstant("2026-11-18T02:10:00+00:00")!!
        assertFalse(offer(furthest(), declined = at))
        assertTrue(offer(furthest(at = "2026-11-18T04:00:00Z"), declined = at))
        assertFalse(offer(furthest(at = null), declined = at))
    }

    @Test
    fun promptMustBeOpenable() = assertFalse(offer(furthest(), canOpen = false))

    @Test
    fun olderServerKeepsTheLatestPositionRule() {
        // Without `furthest` the reader uses shouldOffer on the latest position, as before.
        val envelope = au.com.atomicinsights.novarr.api.NovarrJson.decodeFromString(
            au.com.atomicinsights.novarr.api.PositionEnvelope.serializer(),
            """{"position":{"chapter_id":90,"progress":10,"device_id":"b_boox0001","at":"2026-11-18T03:00:00+00:00","age_seconds":60}}""",
        )
        assertFalse(envelope.hasFurthest)
        assertNull(envelope.furthest)
        // The old rule still offers the (backwards) latest place: that path is unchanged.
        assertTrue(LatestPosition.shouldOffer(envelope.position, me, 100, 30, false, null, true))
    }
}
