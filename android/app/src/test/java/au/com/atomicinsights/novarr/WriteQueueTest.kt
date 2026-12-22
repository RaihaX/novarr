package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.launch
import kotlinx.coroutines.test.runCurrent
import kotlinx.coroutines.test.runTest
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.BulkReadRequest
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.WriteQueue
import au.com.atomicinsights.novarr.store.WriteQueue.FlushOutcome
import au.com.atomicinsights.novarr.store.readOrSetAside

class WriteQueueTest {
    private var clock = 1_000_000L
    private fun file(): File = File(Files.createTempDirectory("queue").toFile(), "pending-writes.json")
    private fun queue(f: File = file()) = WriteQueue(f) { clock }

    @Test
    fun sendsOldestFirstWithAges() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(1, true), novelId = 9)
        clock += 500
        q.enqueue(WriteKind.SetRead(2, false), novelId = 9)
        clock += 250
        val sent = mutableListOf<Pair<WriteKind, Long>>()
        val outcome = q.flush { kind, age -> sent += kind to age }
        assertEquals(FlushOutcome.Drained(2, 0), outcome)
        assertEquals(listOf(WriteKind.SetRead(1, true) to 750L, WriteKind.SetRead(2, false) to 250L), sent)
        assertEquals(0, q.count())
    }

    @Test
    fun newerPositionReplacesAnUnsentOneForTheSameChapter() = runTest {
        val q = queue()
        q.enqueue(WriteKind.Progress(5, 10, false))
        q.enqueue(WriteKind.Progress(6, 10, false))
        q.enqueue(WriteKind.Progress(5, 30, false))
        assertEquals(
            listOf(WriteKind.Progress(6, 10, false), WriteKind.Progress(5, 30, false)),
            q.items().map { it.kind },
        )
    }

    @Test
    fun readMarksAndExplicitMarksAreNeverMerged() = runTest {
        val q = queue()
        q.enqueue(WriteKind.Progress(5, 100, true))
        q.enqueue(WriteKind.SetRead(5, false))
        q.enqueue(WriteKind.SetRead(5, true))
        q.enqueue(WriteKind.Progress(5, 20, false))
        q.enqueue(WriteKind.BulkRead(BulkReadRequest.all(1, true)))
        assertEquals(5, q.count())
    }

    @Test
    fun stallsOnARetryableFailureAndKeepsOrder() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(1, true))
        q.enqueue(WriteKind.SetRead(2, true))
        q.enqueue(WriteKind.SetRead(3, true))
        var calls = 0
        val outcome = q.flush { _, _ -> if (++calls == 2) throw ApiError.Unreachable("offline") }
        assertEquals(FlushOutcome.Stalled(sent = 1, remaining = 2), outcome)
        assertEquals(listOf(2, 3), q.items().map { (it.kind as WriteKind.SetRead).chapterId })
    }

    @Test
    fun unauthenticatedKeepsEveryRemainingWrite() = runTest {
        val f = file()
        val q = queue(f)
        q.enqueue(WriteKind.Progress(1, 40, false), novelId = 2)
        q.enqueue(WriteKind.SetRead(2, true), novelId = 2)
        val outcome = q.flush { _, _ -> throw ApiError.Http(401, "Unauthenticated.") }
        assertEquals(FlushOutcome.Unauthenticated(sent = 0, remaining = 2), outcome)
        // Still on disk for the next sign-in.
        assertEquals(2, queue(f).count())
    }

    @Test
    fun dropsWritesTheServerRejectsForGood() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(404, true))
        q.enqueue(WriteKind.SetRead(2, true))
        val sent = mutableListOf<WriteKind>()
        val outcome = q.flush { kind, _ ->
            if ((kind as WriteKind.SetRead).chapterId == 404) throw ApiError.Http(404, null, contentType = "application/json")
            sent += kind
        }
        assertEquals(FlushOutcome.Drained(sent = 1, dropped = 1), outcome)
        assertEquals(listOf<WriteKind>(WriteKind.SetRead(2, true)), sent)
    }

    @Test
    fun survivesARelaunch() = runTest {
        val f = file()
        queue(f).apply {
            enqueue(WriteKind.Progress(7, 55, false), novelId = 3)
            enqueue(WriteKind.BulkRead(BulkReadRequest.from(8, 3, false)), novelId = 3)
        }
        clock += 60_000
        val reopened = queue(f)
        val items = reopened.items()
        assertEquals(2, items.size)
        assertEquals(WriteKind.Progress(7, 55, false), items[0].kind)
        assertEquals(3, items[0].novelId)
        assertEquals(60_000L, items[0].age(clock))
        assertTrue(items[1].kind is WriteKind.BulkRead)
    }

    @Test
    fun sentWritesAreGoneFromDisk() = runTest {
        val f = file()
        val q = queue(f)
        q.enqueue(WriteKind.SetRead(7, true), novelId = 2)
        q.flush { _, _ -> }
        assertEquals(0, queue(f).count())
    }

    @OptIn(kotlinx.coroutines.ExperimentalCoroutinesApi::class)
    @Test
    fun cancellingMidSendNeverLeavesASentWriteQueued() = runTest {
        // The screen that started a flush can go away while a write is on the wire.
        val q = queue()
        q.enqueue(WriteKind.SetRead(1, true))
        q.enqueue(WriteKind.SetRead(2, true))
        val onTheWire = CompletableDeferred<Unit>()
        val sent = mutableListOf<WriteKind>()
        val job = launch { q.flush { kind, _ -> sent += kind; onTheWire.await() } }
        runCurrent()
        job.cancel()
        onTheWire.complete(Unit)
        job.join()
        // The write in flight finished and left the queue; the next one was never started.
        assertEquals(listOf<WriteKind>(WriteKind.SetRead(1, true)), sent)
        assertEquals(listOf<WriteKind>(WriteKind.SetRead(2, true)), q.items().map { it.kind })
    }

    @Test
    fun aSecondFlushWhileOneRunsIsBusy() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(1, true))
        var inner: FlushOutcome? = null
        q.flush { _, _ -> inner = q.flush { _, _ -> } }
        assertEquals(FlushOutcome.Busy, inner)
    }

    @Test
    fun onlyPositionMovingWritesCountForTheLatestPositionRule() {
        assertTrue(WriteKind.Progress(1, 10, false).movesPosition)
        assertTrue(WriteKind.Progress(1, null, true).movesPosition)
        assertTrue(WriteKind.SetRead(1, true).movesPosition)
        assertEquals(false, WriteKind.SetRead(1, false).movesPosition)
        assertEquals(false, WriteKind.BulkRead(BulkReadRequest.all(1, true)).movesPosition)
    }

    // Replies that aren't Novarr's

    /** A queue sent through the real client, every request answered with [status] and [type]. */
    private suspend fun WriteQueue.flushTo(status: Int, type: String, body: String): FlushOutcome {
        val http = OkHttpClient.Builder().addInterceptor { chain ->
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(status).message("test")
                .body(body.toResponseBody(type.toMediaType())).build()
        }.build()
        val client = ApiClient("http://host", http, token = "t")
        return flush { kind, age -> client.send(kind, age) }
    }

    @Test
    fun aSignInPageAnsweringOkKeepsTheWrite() = runTest {
        val f = file()
        val q = queue(f)
        q.enqueue(WriteKind.Progress(5, 40, false))
        assertEquals(FlushOutcome.Stalled(0, 1), q.flushTo(200, "text/html; charset=utf-8", "<html>Sign in to the Wi-Fi</html>"))
        assertEquals(1, queue(f).count())
        assertEquals(FlushOutcome.Drained(1, 0), q.flushTo(200, "application/json", """{"success":true}"""))
    }

    @Test
    fun novarrsOwnRefusalDropsTheWrite() = runTest {
        val q = queue()
        q.enqueue(WriteKind.Progress(5, 40, false))
        assertEquals(FlushOutcome.Drained(0, 1), q.flushTo(422, "application/json", """{"message":"Invalid"}"""))
    }

    @Test
    fun aProxysRefusalKeepsTheWriteForADay() = runTest {
        val f = file()
        queue(f).apply {
            enqueue(WriteKind.Progress(5, 40, false))
            assertEquals(FlushOutcome.Held(0, 0, 1), flushTo(403, "text/html", "<html>Blocked</html>"))
        }
        // The time of the first refusal survives a relaunch, and later refusals don't move it.
        clock += QueuedReply.FOREIGN_REFUSAL_LIMIT_MS - 1
        val reopened = queue(f)
        assertEquals(FlushOutcome.Held(0, 0, 1), reopened.flushTo(403, "text/html", "<html>Blocked</html>"))
        assertEquals(1_000_000L, reopened.items().single().foreignRefusalAt)
        clock += 1
        assertEquals(FlushOutcome.Drained(0, 1), reopened.flushTo(403, "text/html", "<html>Blocked</html>"))
    }

    private val blocked = ApiError.Http(403, null, contentType = "text/html")

    /** Flushes with every write for a chapter in [refused] turned away by a proxy; what was delivered. */
    private suspend fun WriteQueue.flushPast(vararg refused: Int): Pair<FlushOutcome, List<WriteKind>> {
        val sent = mutableListOf<WriteKind>()
        val outcome = flush { kind, _ ->
            val chapter = (kind as? WriteKind.Progress)?.chapterId ?: (kind as? WriteKind.SetRead)?.chapterId
            if (refused.any { it == chapter }) throw blocked
            sent += kind
        }
        return outcome to sent
    }

    @Test
    fun aRefusedWriteDoesNotHoldUpOtherChapters() = runTest {
        val q = queue()
        q.enqueue(WriteKind.Progress(5, 40, false), novelId = 1)
        q.enqueue(WriteKind.Progress(6, 100, true), novelId = 1)
        q.enqueue(WriteKind.SetRead(7, true), novelId = 1)
        val (outcome, sent) = q.flushPast(5)
        assertEquals(listOf(WriteKind.Progress(6, 100, true), WriteKind.SetRead(7, true)), sent)
        // Not Stalled: that means the server can't be reached.
        assertEquals(FlushOutcome.Held(sent = 2, dropped = 0, remaining = 1), outcome)
        assertEquals(1, q.items().single().foreignRefusals)
    }

    @Test
    fun laterWritesForTheSameChapterWaitBehindIt() = runTest {
        val q = queue()
        q.enqueue(WriteKind.Progress(5, 100, true), novelId = 1)
        q.enqueue(WriteKind.SetRead(5, false), novelId = 1)
        q.enqueue(WriteKind.SetRead(6, true), novelId = 1)
        var calls = 0
        val outcome = q.flush { kind, _ ->
            calls++
            // Only the first write is refused; the second must not even be tried.
            if (kind is WriteKind.Progress) throw blocked
        }
        assertEquals(2, calls)
        assertEquals(FlushOutcome.Held(1, 0, 2), outcome)
        assertEquals(listOf(WriteKind.Progress(5, 100, true), WriteKind.SetRead(5, false)), q.items().map { it.kind })
        // Let through, they go in order.
        assertEquals(q.items().map { it.kind }, q.flushPast().second)
    }

    @Test
    fun aBulkMarkOverAHeldChapterWaitsToo() = runTest {
        val q = queue()
        val bulk = WriteKind.BulkRead(BulkReadRequest.all(1, true))
        val other = WriteKind.BulkRead(BulkReadRequest.all(2, true))
        q.enqueue(WriteKind.Progress(5, 40, false), novelId = 1)
        q.enqueue(bulk, novelId = 1)
        q.enqueue(other, novelId = 2)
        q.enqueue(WriteKind.SetRead(6, false), novelId = 1)
        val (outcome, sent) = q.flushPast(5)
        assertEquals(listOf<WriteKind>(other), sent)
        assertEquals(FlushOutcome.Held(1, 0, 3), outcome)
    }

    @Test
    fun anUnreachableServerStillStopsAFlushThatHeldSomething() = runTest {
        val q = queue()
        for (chapter in 5..7) q.enqueue(WriteKind.SetRead(chapter, true), novelId = 1)
        var calls = 0
        val outcome = q.flush { _, _ -> if (++calls == 1) throw blocked else throw ApiError.Unreachable("offline") }
        assertEquals(2, calls)
        assertEquals(FlushOutcome.Stalled(0, 3), outcome)
        assertEquals(FlushOutcome.Stalled(0, 3), q.flush { _, _ -> throw ApiError.Http(503, null, contentType = "application/json") })
    }

    @Test
    fun aWriteQueuedWhileAFlushRunsGoesOutPastAHeldOneCountedOnce() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(5, true), novelId = 1)
        val outcome = q.flush { kind, _ ->
            if ((kind as WriteKind.SetRead).chapterId == 5) {
                q.enqueue(WriteKind.SetRead(6, true), novelId = 1)
                throw blocked
            }
        }
        assertEquals(FlushOutcome.Held(1, 0, 1), outcome)
        assertEquals(1, q.items().single().foreignRefusals)
    }

    @Test
    fun givingUpTakesThreeRefusalsAndADay() = runTest {
        val f = file()
        val day = QueuedReply.FOREIGN_REFUSAL_LIMIT_MS
        queue(f).enqueue(WriteKind.SetRead(5, true), novelId = 1)
        suspend fun refused() = queue(f).flushPast(5).first
        // Twice over three days: kept.
        assertEquals(FlushOutcome.Held(0, 0, 1), refused())
        clock += 3 * day
        assertEquals(FlushOutcome.Held(0, 0, 1), refused())
        assertEquals(2, queue(f).items().single().foreignRefusals)
        // The clock is set back before the first: counted from now, so the third refusal isn't enough yet.
        clock = 500_000L
        assertEquals(FlushOutcome.Held(0, 0, 1), refused())
        assertEquals(500_000L, queue(f).items().single().foreignRefusalAt)
        clock += day - 1
        assertEquals(FlushOutcome.Held(0, 0, 1), refused())
        clock += 1
        assertEquals(FlushOutcome.Drained(0, 1), refused())
    }

    @Test
    fun threeRefusalsWithinAnHourKeepTheWrite() = runTest {
        val q = queue()
        q.enqueue(WriteKind.SetRead(5, true), novelId = 1)
        repeat(3) {
            assertEquals(FlushOutcome.Held(0, 0, 1), q.flushPast(5).first)
            clock += 20 * 60_000
        }
    }

    @Test
    fun aRefusalStoredWithoutACountIsOne() = runTest {
        val f = file()
        f.writeText("""[{"id":"a","kind":{"type":"set_read","chapterId":5,"read":true},"recordedAt":900000,"foreignRefusalAt":950000}]""")
        clock += 2 * QueuedReply.FOREIGN_REFUSAL_LIMIT_MS
        val q = queue(f)
        assertNull(q.items().single().foreignRefusals)
        assertEquals(FlushOutcome.Held(0, 0, 1), q.flushPast(5).first)
        assertEquals(950_000L to 2, q.items().single().let { it.foreignRefusalAt to it.foreignRefusals })
        assertEquals(FlushOutcome.Drained(0, 1), q.flushPast(5).first)
    }

    @Test
    fun queueFilesFromOlderVersionsStillLoad() = runTest {
        val f = file()
        f.writeText("""[{"id":"a","kind":{"type":"progress","chapterId":7,"progress":55,"read":false},"recordedAt":900000,"novelId":3}]""")
        val item = queue(f).items().single()
        assertEquals(WriteKind.Progress(7, 55, false), item.kind)
        assertNull(item.foreignRefusalAt)
    }

    @Test
    fun anUnreadableFileIsSetAsideNotOverwritten() = runTest {
        val f = file()
        f.writeText("[{\"id\":")
        val q = queue(f)
        assertEquals(0, q.count())
        q.enqueue(WriteKind.SetRead(1, true))
        val aside = f.parentFile!!.listFiles()!!.single { it.name.startsWith("pending-writes.json.corrupt-") }
        assertEquals("[{\"id\":", aside.readText())
        assertEquals(1, queue(f).count())
    }

    @Test
    fun onlyTheNewestThreeUnreadableFilesAreKept() {
        val f = file()
        for (at in 1L..5L) {
            f.writeText("bad $at")
            assertNull(readOrSetAside<String>(f, now = at) { error("unreadable") })
        }
        val kept = f.parentFile!!.listFiles()!!.map { it.name }.sorted()
        assertEquals((3..5).map { "pending-writes.json.corrupt-$it" }, kept)
    }

    @Test
    fun theListeningFileIsSetAsideToo() = runTest {
        val f = File(file().parentFile, ListeningStore.FILE)
        f.writeText("{broken")
        assertEquals(0, ListeningStore(f).pendingCount())
        assertEquals("{broken", f.parentFile!!.listFiles()!!.single().readText())
    }
}
