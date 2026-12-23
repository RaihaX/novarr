package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.ChapterRef
import au.com.atomicinsights.novarr.api.ContinueItem
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.ContinueNow
import au.com.atomicinsights.novarr.domain.ContinueNow.Series
import au.com.atomicinsights.novarr.domain.ContinueNow.Target
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind

/** What the "Continue" widget and the launcher shortcuts offer, and how it is worded. */
class ContinueNowTest {
    private val t0 = 1_800_000_000_000L
    private val hour = 3_600_000L

    private fun iso(at: Long) = ListeningSync.isoOf(t0 + at)

    private fun novel(id: Int, readAt: Long? = null, positionAt: Long? = null) =
        NovelSummary(id, "Series $id", coverUrl = "https://example.test/$id.jpg", readPercent = 40, lastReadAt = readAt?.let(::iso), positionAt = positionAt?.let(::iso))

    /** Series [id]'s chapters are id*100+1 … +n; the first [read] are read. */
    private fun chapters(id: Int, n: Int = 10, read: Int = 4) = (1..n).map { i ->
        ChapterListItem(id * 100 + i, chapter = i.toDouble(), label = "Chapter $i", downloaded = true, read = i <= read, readProgress = if (i <= read) 100 else null)
    }

    private fun item(id: Int, chapter: Int, readAt: Long? = null, positionAt: Long? = null) =
        ContinueItem(novel(id, readAt, positionAt).copy(resumeChapterId = id * 100 + chapter), ChapterRef(id * 100 + chapter, "Chapter $chapter"))

    private fun write(novel: Int, kind: WriteKind, at: Long) = PendingWrite("$novel-$at", kind, t0 + at, novelId = novel)

    private fun read(novel: Int, chapter: Int, progress: Int, at: Long, done: Boolean = false, lookup: Boolean = false) =
        write(novel, WriteKind.Progress(novel * 100 + chapter, progress, done, lookup), at)

    private fun book(id: Int, position: Long, at: Long, finished: Boolean = false, duration: Long = 10 * hour) =
        AudiobookSummary(id, title = "Audiobook $id", durationMs = duration, progress = AudiobookProgress(position, finished, iso(at)))

    private fun place(id: Int, position: Long, at: Long, finished: Boolean = false, pending: Boolean = false) =
        ListeningStore.Entry(ListeningRecord(id, position, finished = finished, recordedAt = t0 + at), pending)

    private val known = mapOf(1 to Series(novel(1), chapters(1)), 2 to Series(novel(2), chapters(2)), 3 to Series(novel(3), chapters(3)))

    @Test
    fun nothingInProgress() {
        assertEquals(ContinueNow.Choice(), ContinueNow.choose(emptyList(), emptyList(), emptyMap()))
    }

    @Test
    fun withNothingReadSinceItIsHomesFirstItem() {
        val choice = ContinueNow.choose(listOf(item(1, 5), item(2, 5)), emptyList(), emptyMap())
        val card = choice.reading!!
        assertEquals(Target.Reading(1, 105), card.target)
        assertEquals("Series 1", card.title)
        assertEquals("Chapter 5", card.detail)
        assertEquals("Continue reading", card.action)
        assertEquals(40, card.percent)
        assertEquals(card, choice.latest)
        assertNull(choice.listening)
    }

    @Test
    fun readingSinceTheFeedMovesTheChapterAndTheOrder() {
        val feed = listOf(item(1, 5), item(2, 5))
        val finished = listOf(read(2, 5, 100, 10, done = true))
        assertEquals(Target.Reading(2, 206), ContinueNow.choose(feed, finished, known).reading!!.target)
        val partWay = finished + read(1, 7, 30, 20)
        assertEquals(Target.Reading(1, 107), ContinueNow.choose(feed, partWay, known).reading!!.target)
        assertEquals(listOf(1, 2), ContinueNow.touched(partWay))
    }

    @Test
    fun aSeriesJustStartedIsOfferedBeforeTheFeedHasIt() {
        val writes = listOf(read(3, 1, 20, 10))
        val card = ContinueNow.choose(listOf(item(1, 5)), writes, mapOf(3 to Series(novel(3), chapters(3, read = 0)))).reading!!
        assertEquals(Target.Reading(3, 301), card.target)
        assertEquals("Chapter 1", card.detail)
        // Too little known of it: the feed's.
        assertEquals(Target.Reading(1, 105), ContinueNow.choose(listOf(item(1, 5)), writes, mapOf(3 to Series(null, null))).reading!!.target)
    }

    @Test
    fun aSeriesCaughtUpOnIsLeftOut() {
        val feed = listOf(item(1, 10), item(2, 5))
        val writes = listOf(read(1, 10, 100, 10, done = true))
        val series = mapOf(1 to Series(novel(1), chapters(1, read = 9)))
        assertEquals(Target.Reading(2, 205), ContinueNow.choose(feed, writes, series).reading!!.target)
        assertNull(ContinueNow.choose(feed.take(1), writes, series).reading)
    }

    @Test
    fun marksCountAsTheServerCountsThemAndLookUpsDoNot() {
        val markedAll = write(1, WriteKind.BulkRead(BulkReadRequest.all(1, true)), 5)
        val markedUnread = write(2, WriteKind.SetRead(201, false), 6)
        assertEquals(listOf(1), ContinueNow.touched(listOf(markedAll, markedUnread, read(3, 2, 50, 9, lookup = true))))
    }

    @Test
    fun withoutTheChapterListTheServersChapterStands() {
        val writes = listOf(read(1, 7, 30, 10))
        assertEquals(Target.Reading(1, 105), ContinueNow.choose(listOf(item(1, 5)), writes, emptyMap()).reading!!.target)
    }

    @Test
    fun theWidgetShowsWhicheverWasUsedLast() {
        val feed = listOf(item(1, 5, readAt = 2 * hour))
        val earlier = ContinueNow.choose(feed, emptyList(), emptyMap(), listOf(book(7, hour, at = hour)))
        assertEquals(earlier.reading, earlier.latest)
        assertEquals(Target.Listening(7), earlier.listening!!.target)
        val later = ContinueNow.choose(feed, emptyList(), emptyMap(), listOf(book(7, hour, at = 3 * hour)))
        assertEquals(later.listening, later.latest)
        // Read since: back to the book, although the feed still has the old time.
        val again = ContinueNow.choose(feed, listOf(read(1, 5, 50, 4 * hour)), known, listOf(book(7, hour, at = 3 * hour)))
        assertEquals(again.reading, again.latest)
    }

    @Test
    fun aChapterHalfReadOnAnotherDeviceBeatsAnOlderAudiobook() {
        fun choose(item: ContinueItem, listenedAt: Long) =
            ContinueNow.choose(listOf(item), emptyList(), emptyMap(), listOf(book(7, hour, at = listenedAt)))
        // Never finished a chapter, or not lately: its place dates it.
        for (readAt in listOf(null, hour)) {
            val card = choose(item(1, 5, readAt, positionAt = 3 * hour), listenedAt = 2 * hour).latest!!
            assertEquals(Target.Reading(1, 105), card.target)
        }
        // The audiobook still wins when it was listened to since.
        assertEquals(Target.Listening(7), choose(item(1, 5, hour, positionAt = 3 * hour), listenedAt = 4 * hour).latest!!.target)
        // A chapter marked read after the place last moved counts too.
        assertEquals(Target.Reading(1, 105), choose(item(1, 5, readAt = 3 * hour, positionAt = hour), listenedAt = 2 * hour).latest!!.target)
    }

    @Test
    fun anOlderServerSendsNoPlaceAndIsDatedAsBefore() {
        val old = NovarrJson.decodeFromString(NovelSummary.serializer(), """{"id":1,"name":"Series 1","last_read_at":"${iso(hour)}"}""")
        assertNull(old.positionAt)
        val item = ContinueItem(old.copy(resumeChapterId = 105), ChapterRef(105, "Chapter 5"))
        fun latest(listenedAt: Long) = ContinueNow.choose(listOf(item), emptyList(), emptyMap(), listOf(book(7, hour, at = listenedAt))).latest!!.target
        assertEquals(Target.Listening(7), latest(2 * hour))
        assertEquals(Target.Reading(1, 105), latest(hour / 2))
        val new = NovarrJson.decodeFromString(NovelSummary.serializer(), """{"id":1,"name":"Series 1","position_at":"${iso(hour)}"}""")
        assertEquals(iso(hour), new.positionAt)
    }

    @Test
    fun listeningUsesTheNewerPlaceAndTheAudiobookPlayedLast() {
        val saved = listOf(book(7, hour, at = 2 * hour), book(8, hour, at = hour))
        val card = ContinueNow.choose(emptyList(), emptyList(), emptyMap(), saved, t0, listOf(place(8, 5 * hour, at = 3 * hour))).listening!!
        assertEquals(Target.Listening(8), card.target)
        assertEquals("50% · 5 h left", card.detail)
        assertEquals("Continue listening", card.action)
        assertEquals(50, card.percent)
    }

    @Test
    fun finishedOrUnreadAudiobooksAreLeftOut() {
        val saved = listOf(book(7, hour, at = hour), book(8, hour, at = 0))
        val done = listOf(place(7, 10 * hour, at = 2 * hour, finished = true))
        assertEquals(Target.Listening(8), ContinueNow.choose(emptyList(), emptyList(), emptyMap(), saved, t0, done).listening!!.target)
        val unread = done + place(8, 0, at = 2 * hour)
        assertNull(ContinueNow.choose(emptyList(), emptyList(), emptyMap(), saved, t0, unread).listening)
    }

    @Test
    fun anAudiobookTheServersNewerListLacksIsGoneUnlessPlayedSince() {
        val books = mapOf(9 to book(9, 0, at = 0))
        fun choose(savedAt: Long?, place: ListeningStore.Entry) =
            ContinueNow.choose(emptyList(), emptyList(), emptyMap(), emptyList(), savedAt?.let { t0 + it }, listOf(place), books).listening?.target
        assertNull(choose(2 * hour, place(9, hour, at = hour)))
        assertEquals(Target.Listening(9), choose(2 * hour, place(9, hour, at = hour, pending = true)))
        assertEquals(Target.Listening(9), choose(2 * hour, place(9, hour, at = 3 * hour)))
        assertEquals(Target.Listening(9), choose(null, place(9, hour, at = hour)))
    }

    @Test
    fun whatWasRecordedJustBeforeASaveStillCounts() {
        assertTrue(ContinueNow.isSince(t0, null))
        assertTrue(ContinueNow.isSince(t0, t0 + ContinueNow.SAVE_SLACK_MS))
        assertFalse(ContinueNow.isSince(t0, t0 + ContinueNow.SAVE_SLACK_MS + 1))
    }

    @Test
    fun listeningDetailWording() {
        assertEquals("43% · 5 h 42 min left", ContinueNow.listeningDetail(43 * hour / 10, 10 * hour))
        assertEquals("0% · 45 min left", ContinueNow.listeningDetail(0, 45 * 60_000))
        // Not finished, so never 100%.
        assertEquals("99% · 0 min left", ContinueNow.listeningDetail(10 * hour, 10 * hour))
        assertEquals("Audiobook", ContinueNow.listeningDetail(hour, 0))
    }

    @Test
    fun onlyRealIdsAreATarget() {
        assertEquals(Target.Reading(1, 105), ContinueNow.target(1, 105, 0))
        assertEquals(Target.Listening(7), ContinueNow.target(0, 0, 7))
        assertNull(ContinueNow.target(0, 0, 0))
        assertNull(ContinueNow.target(1, 0, 0))
        assertNull(ContinueNow.target(-1, 105, -7))
    }

    @Test
    fun aCardSurvivesBeingSaved() {
        val serializer = ContinueNow.Card.serializer()
        for (target in listOf(Target.Reading(1, 105), Target.Listening(7))) {
            val card = ContinueNow.Card(target, "Title", "Detail", null, 12)
            assertEquals(card, NovarrJson.decodeFromString(serializer, NovarrJson.encodeToString(serializer, card)))
        }
    }
}
