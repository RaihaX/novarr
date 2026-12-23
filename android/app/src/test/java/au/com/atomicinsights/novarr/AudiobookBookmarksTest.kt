package au.com.atomicinsights.novarr

import java.io.File
import java.io.IOException
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookBookmark
import au.com.atomicinsights.novarr.domain.AudiobookBookmarks
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.WriteQueue
import au.com.atomicinsights.novarr.store.WriteQueue.FlushOutcome
import au.com.atomicinsights.novarr.store.hasUnsentChapterWrite
import au.com.atomicinsights.novarr.store.unsentBookmarks

private const val MADE_AT = 1_800_000_000_000L

private fun unsent(localId: Int, positionMs: Long, note: String? = null, tried: Boolean = false, audiobookId: Int = 12) =
    WriteKind.CreateBookmark(localId, audiobookId, positionMs, note, MADE_AT, tried)

private fun server(id: Int, positionMs: Long, note: String? = null, createdAt: Long? = MADE_AT + 1_000) =
    AudiobookBookmark(id, positionMs, note, createdAt?.let(ListeningSync::isoOf))

class AudiobookBookmarksTest {
    private fun ids(list: List<AudiobookBookmark>) = list.map { it.id }

    @Test
    fun aNewBookmarkIsKeptAsTheServerWillStoreIt() {
        val write = AudiobookBookmarks.write(-1, 12, 9_000, 8_000, "  a note \n", MADE_AT)
        assertEquals(WriteKind.CreateBookmark(-1, 12, 8_000, "a note", MADE_AT), write)
        assertNull(AudiobookBookmarks.write(-1, 12, 1, 8_000, "   ", MADE_AT).note)
        assertEquals(500, AudiobookBookmarks.write(-1, 12, 1, 8_000, "x".repeat(600), MADE_AT).note?.length)
        // The length isn't known: the position stands.
        assertEquals(9_000, AudiobookBookmarks.write(-1, 12, 9_000, 0, null, MADE_AT).positionMs)
    }

    @Test
    fun unsentOnesShowInTheirPlaceByPosition() {
        val shown = AudiobookBookmarks.shown(listOf(server(3, 5_000), server(4, 9_000)), listOf(unsent(-7, 7_000, "here"), unsent(-2, 1_000)))
        assertEquals(listOf(-2, 3, -7, 4), ids(shown))
        assertEquals("here", shown[2].noteOrNull)
        assertEquals(ListeningSync.isoOf(MADE_AT), shown[2].createdAt)
    }

    @Test
    fun theServersIdReplacesTheLocalOneWithoutReordering() {
        // All at the same position (paused): the server's by id, then the unsent ones as made.
        val known = listOf(server(4, 5_000, "b"), server(3, 5_000, "a"))
        val first = unsent(-1, 5_000, "c")
        val second = unsent(-9, 5_000, "d")
        assertEquals(listOf("a", "b", "c", "d"), AudiobookBookmarks.shown(known, listOf(first, second)).map { it.note })
        // The first was answered for, and is still in the queue for a moment.
        val after = AudiobookBookmarks.shown(known + server(5, 5_000, "c"), listOf(first, second), answered = setOf(-1))
        assertEquals(listOf("a", "b", "c", "d"), after.map { it.note })
        assertEquals(listOf(3, 4, 5, -9), ids(after))
    }

    @Test
    fun aRefreshKeepsUnsentOnesAndHidesTheOneThatLanded() {
        val lost = unsent(-1, 5_000, "here", tried = true)
        val waiting = unsent(-2, 6_000, tried = true)
        assertEquals(listOf(9, -2), ids(AudiobookBookmarks.shown(listOf(server(9, 5_000, "here")), listOf(lost, waiting))))
    }

    @Test
    fun onlyTheSamePositionNoteAndTimeIsTheSameBookmark() {
        val write = unsent(-1, 5_000, "here", tried = true)
        assertTrue(AudiobookBookmarks.isSame(server(9, 5_000, "here"), write))
        // Sent days after it was made.
        assertTrue(AudiobookBookmarks.isSame(server(9, 5_000, "here", MADE_AT + 5 * 86_400_000L), write))
        // The device's clock a little ahead; no time from the server.
        assertTrue(AudiobookBookmarks.isSame(server(9, 5_000, "here", MADE_AT - AudiobookBookmarks.CLOCK_TOLERANCE_MS), write))
        assertTrue(AudiobookBookmarks.isSame(server(9, 5_000, "here", null), write))
        assertFalse(AudiobookBookmarks.isSame(server(9, 5_000, "here", MADE_AT - AudiobookBookmarks.CLOCK_TOLERANCE_MS - 1), write))
        assertFalse(AudiobookBookmarks.isSame(server(9, 5_001, "here"), write))
        assertFalse(AudiobookBookmarks.isSame(server(9, 5_000, null), write))
        assertTrue(AudiobookBookmarks.isSame(server(9, 5_000, ""), unsent(-1, 5_000)))
    }

    @Test
    fun aServerBookmarkStandsForOneTriedWriteAtMost() {
        val twins = listOf(unsent(-1, 5_000, tried = true), unsent(-2, 5_000, tried = true))
        assertEquals(setOf(-1), AudiobookBookmarks.landed(listOf(server(9, 5_000)), twins).keys)
        // Never sent: it can't be there.
        assertTrue(AudiobookBookmarks.landed(listOf(server(9, 5_000)), listOf(unsent(-1, 5_000))).isEmpty())
    }

    @Test
    fun aListFetchedMeanwhileIsCorrected() {
        val fresh = listOf(server(3, 1_000), server(4, 2_000))
        assertEquals(listOf(4, 5), ids(AudiobookBookmarks.refreshed(fresh, listOf(server(4, 2_000), server(5, 500)), setOf(3))))
    }
}

/** Bookmarks in the write queue. */
class BookmarkWriteTest {
    private var clock = 1_000_000L
    private fun file(): File = File(Files.createTempDirectory("queue").toFile(), "pending-writes.json")
    private fun queue(f: File = file()) = WriteQueue(f) { clock }
    private val offline: suspend (WriteKind, Long) -> Unit = { _, _ -> throw IOException("no route") }

    private suspend fun ApiClient.deliver(write: WriteKind.CreateBookmark) = AudiobookBookmarks.deliver(
        write,
        { audiobookBookmarks(write.audiobookId) },
        { createAudiobookBookmark(write.audiobookId, write.positionMs, write.note) },
    )

    private fun detail(bookmarks: String) = """{"audiobook":{"id":12,"title":"The Book","bookmarks":[$bookmarks]}}"""

    @Test
    fun madeOfflineItSurvivesARestartAndIsSent() = runTest {
        val f = file()
        queue(f).apply {
            enqueue(unsent(-1, 5_000, "here"))
            assertEquals(FlushOutcome.Stalled(0, 1), flush(offline))
        }
        val reopened = queue(f)
        // Tried: the server may have it.
        assertEquals(listOf(unsent(-1, 5_000, "here", tried = true)), unsentBookmarks(reopened.items(), 12))
        assertTrue(unsentBookmarks(reopened.items(), 13).isEmpty())

        val server = FakeServer { if (it.method == "GET") 200 to detail("") else 201 to """{"bookmark":{"id":9,"position_ms":5000,"note":"here"}}""" }
        val client = ApiClient("http://host", server.client)
        var answer: AudiobookBookmark? = null
        assertEquals(FlushOutcome.Drained(1, 0), reopened.flush { kind, _ -> answer = client.deliver(kind as WriteKind.CreateBookmark) })
        assertEquals(9, answer?.id)
        assertEquals(listOf("GET", "POST"), server.requests.map { it.method })
        assertEquals("""{"position_ms":5000,"note":"here"}""", server.bodies.last())
        assertEquals(0, queue(f).count())
    }

    @Test
    fun theFirstSendAsksNothingFirst() = runTest {
        val q = queue()
        q.enqueue(unsent(-1, 5_000))
        val server = FakeServer { 201 to """{"bookmark":{"id":9,"position_ms":5000}}""" }
        val client = ApiClient("http://host", server.client)
        q.flush { kind, _ -> client.deliver(kind as WriteKind.CreateBookmark) }
        assertEquals(listOf("POST"), server.requests.map { it.method })
    }

    @Test
    fun aLostAnswerNeverMakesASecondBookmark() = runTest {
        val q = queue()
        q.enqueue(unsent(-1, 5_000, "here"))
        q.flush(offline)
        val created = ListeningSync.isoOf(MADE_AT + 500)
        val server = FakeServer { 200 to detail("""{"id":9,"position_ms":5000,"note":"here","created_at":"$created"}""") }
        val client = ApiClient("http://host", server.client)
        var answer: AudiobookBookmark? = null
        q.flush { kind, _ -> answer = client.deliver(kind as WriteKind.CreateBookmark) }
        assertEquals(9, answer?.id)
        assertEquals(listOf("GET"), server.requests.map { it.method })
        assertEquals(0, q.count())
    }

    @Test
    fun deletedBeforeItWasSentItNeverIs() = runTest {
        val f = file()
        val q = queue(f)
        q.enqueue(unsent(-1, 5_000))
        q.enqueue(unsent(-2, 6_000))
        q.flush(offline)
        assertTrue(q.discardBookmark(-1))
        assertFalse(q.discardBookmark(-1))
        val sent = mutableListOf<WriteKind>()
        queue(f).flush { kind, _ -> sent += kind }
        assertEquals(listOf(unsent(-2, 6_000)), sent.map { (it as WriteKind.CreateBookmark).copy(tried = false) })
    }

    @Test
    fun anAudiobookThatIsGoneDropsItsBookmarksAndTheRestGoesOn() = runTest {
        val q = queue()
        q.enqueue(unsent(-1, 5_000))
        q.flush(offline) // The next try looks first: that 404 must drop it too.
        q.enqueue(unsent(-2, 6_000))
        q.enqueue(WriteKind.SetRead(5, true), novelId = 1)
        val server = FakeServer { if (it.url.encodedPath.contains("audiobooks")) 404 to """{"message":"gone"}""" else 200 to "{}" }
        val client = ApiClient("http://host", server.client)
        val outcome = q.flush { kind, age -> if (kind is WriteKind.CreateBookmark) client.deliver(kind) else client.send(kind, age) }
        assertEquals(FlushOutcome.Drained(sent = 1, dropped = 2), outcome)
        assertEquals(0, q.count())
    }

    @Test
    fun aSignInPageIsNoAnswer() = runTest {
        val portal = OkHttpClient.Builder().addInterceptor { chain ->
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(200).message("OK")
                .body("<html>Welcome</html>".toResponseBody("text/html".toMediaType())).build()
        }.build()
        val client = ApiClient("http://host", portal)
        for (tried in listOf(false, true)) {
            val q = queue()
            q.enqueue(unsent(-1, 5_000, tried = tried))
            assertEquals(FlushOutcome.Stalled(0, 1), q.flush { kind, _ -> client.deliver(kind as WriteKind.CreateBookmark) })
        }
        try {
            client.audiobookBookmarks(12)
            fail("A sign-in page is not a list of bookmarks")
        } catch (e: ApiError) {
            assertTrue(e.isRetryable)
        }
    }

    @Test
    fun anAcceptedBookmarkWithAnUnreadableAnswerIsDelivered() = runTest {
        val q = queue()
        q.enqueue(unsent(-1, 5_000))
        val client = ApiClient("http://host", FakeServer { 201 to "[]" }.client)
        assertEquals(FlushOutcome.Drained(1, 0), q.flush { kind, _ -> assertNull(client.deliver(kind as WriteKind.CreateBookmark)) })
    }

    @Test
    fun signedOutItWaitsForTheNextSignIn() = runTest {
        val q = queue()
        q.enqueue(unsent(-1, 5_000))
        assertEquals(FlushOutcome.Unauthenticated(0, 1), q.flush { _, _ -> throw ApiError.Http(401, null) })
        assertEquals(1, q.count())
    }

    @Test
    fun aBookmarkTouchesNoReadState() {
        val write = unsent(-1, 5_000)
        assertFalse(write.movesPosition)
        assertFalse(write.changesReadState)
        assertFalse(hasUnsentChapterWrite(listOf(PendingWrite("id", write, 0L)), 12))
    }
}
