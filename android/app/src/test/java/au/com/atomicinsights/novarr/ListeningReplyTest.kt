package au.com.atomicinsights.novarr

import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.domain.ListeningRecord
import au.com.atomicinsights.novarr.domain.ListeningSync
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.store.ListeningStore
import au.com.atomicinsights.novarr.store.ListeningStore.FlushOutcome

/** A listening position leaves the store only on Novarr's own answer, sent here through the real client. */
class ListeningReplyTest {
    private class Answer(val status: Int, val type: String, val body: String)

    private val portal = Answer(200, "text/html; charset=utf-8", "<html>Sign in to the Wi-Fi</html>")
    private val blocked = Answer(403, "text/html", "<html>Blocked</html>")
    private val accepted = Answer(200, "application/json", """{"progress":{"position_ms":100,"speed":1.0,"finished":false},"stale":false}""")

    private var clock = 1_000_000L
    private val file = File(Files.createTempDirectory("listening").toFile(), ListeningStore.FILE)
    private fun store() = ListeningStore(file) { clock }

    private suspend fun ListeningStore.listened(id: Int = 1) =
        record(ListeningRecord(id, 100, recordedAt = 1_000L + id), played = mapOf(id to 5_000L))

    private suspend fun ListeningStore.flushTo(answer: (path: String) -> Answer): FlushOutcome {
        val http = OkHttpClient.Builder().addInterceptor { chain ->
            val a = answer(chain.request().url.encodedPath)
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(a.status).message("test")
                .body(a.body.toResponseBody(a.type.toMediaType())).build()
        }.build()
        val client = ApiClient("http://host", http, token = "t")
        return flush { client.saveAudiobookProgress(it.audiobookId, it.positionMs, it.speed, it.finished, ListeningSync.isoOf(it.recordedAt), it.playedMs) }
    }

    @Test
    fun aSignInPageKeepsThePositionAndThePlayedTime() = runTest {
        store().apply {
            listened()
            assertEquals(FlushOutcome.Stalled(0, 1), flushTo { portal })
        }
        val reopened = store()
        assertEquals(1, reopened.pendingCount())
        assertEquals(5_000L, reopened.unacknowledgedPlayed(1))
        assertEquals(FlushOutcome.Drained(1, 0), reopened.flushTo { accepted })
    }

    @Test
    fun novarrsAnswerClearsBoth() = runTest {
        // Also an answer that ours was older (stale), and one whose body can't be read: Novarr has it.
        for (body in listOf(accepted.body, """{"progress":null,"stale":true}""", "[]")) {
            val store = store()
            store.listened()
            assertEquals(FlushOutcome.Drained(1, 0), store.flushTo { Answer(200, "application/json", body) })
            assertEquals(0, store.pendingCount())
            assertEquals(0L, store.unacknowledgedPlayed(1))
        }
    }

    @Test
    fun novarrsRefusalDropsThePosition() = runTest {
        val store = store()
        store.listened()
        assertEquals(FlushOutcome.Drained(0, 1), store.flushTo { Answer(422, "application/json", """{"message":"Invalid"}""") })
        assertEquals(0, store.pendingCount())
        // As before: refused is not acknowledged, so the time goes with the next position.
        assertEquals(5_000L, store.unacknowledgedPlayed(1))
    }

    @Test
    fun aProxysRefusalKeepsThemForADay() = runTest {
        store().apply {
            listened()
            assertEquals(FlushOutcome.Stalled(0, 1), flushTo { blocked })
            assertEquals(5_000L, unacknowledgedPlayed(1))
        }
        clock += QueuedReply.FOREIGN_REFUSAL_LIMIT_MS - 1
        val reopened = store()
        assertEquals(FlushOutcome.Stalled(0, 1), reopened.flushTo { blocked })
        clock += 1
        assertEquals(FlushOutcome.Drained(0, 1), reopened.flushTo { blocked })
        assertEquals(5_000L, reopened.unacknowledgedPlayed(1))
    }

    @Test
    fun givingUpTakesThreeRefusalsAndADay() = runTest {
        val day = QueuedReply.FOREIGN_REFUSAL_LIMIT_MS
        store().listened()
        suspend fun refused() = store().flushTo { blocked }
        assertEquals(FlushOutcome.Stalled(0, 1), refused())
        clock += 3 * day
        // Only twice, however long it has been.
        assertEquals(FlushOutcome.Stalled(0, 1), refused())
        // The clock is set back: counted from now, so three times isn't enough yet.
        clock = 500_000L
        assertEquals(FlushOutcome.Stalled(0, 1), refused())
        clock += day - 1
        assertEquals(FlushOutcome.Stalled(0, 1), refused())
        clock += 1
        assertEquals(FlushOutcome.Drained(0, 1), refused())
    }

    @Test
    fun threeRefusalsWithinAnHourKeepThePosition() = runTest {
        val store = store()
        store.listened()
        repeat(3) {
            assertEquals(FlushOutcome.Stalled(0, 1), store.flushTo { blocked })
            clock += 20 * 60_000
        }
    }

    @Test
    fun aRefusalStoredWithoutACountIsOne() = runTest {
        file.writeText("""{"entries":[{"record":{"audiobookId":1,"positionMs":100,"recordedAt":1000},"pending":true,"foreignRefusalAt":950000}]}""")
        clock += 2 * QueuedReply.FOREIGN_REFUSAL_LIMIT_MS
        assertEquals(FlushOutcome.Stalled(0, 1), store().flushTo { blocked })
        assertEquals(FlushOutcome.Drained(0, 1), store().flushTo { blocked })
    }

    @Test
    fun aBlockedAudiobookDoesNotHoldUpTheOthers() = runTest {
        val store = store()
        store.listened(1)
        store.listened(2)
        assertEquals(FlushOutcome.Stalled(1, 1), store.flushTo { if ("/audiobooks/1/" in it) blocked else accepted })
        assertEquals(listOf(1), store.pending().map { it.audiobookId })
    }

    @Test
    fun filesFromOlderVersionsStillLoad() = runTest {
        file.writeText("""{"entries":[{"record":{"audiobookId":1,"positionMs":100,"recordedAt":1000},"pending":true}],"lastAudiobookId":1}""")
        assertEquals(100L, store().pending().single().positionMs)
    }
}
