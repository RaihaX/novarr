package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.domain.QueuedReply
import au.com.atomicinsights.novarr.domain.QueuedReply.Decision
import au.com.atomicinsights.novarr.domain.QueuedReply.ForeignRefusals

class QueuedReplyTest {
    private val day = QueuedReply.FOREIGN_REFUSAL_LIMIT_MS
    private fun decide(status: Int, type: String?, first: Long? = null, now: Long = 0, count: Int = 3) =
        QueuedReply.decide(status, type, ForeignRefusals.of(first, count), now)

    @Test
    fun onlyNovarrsOwnSuccessDelivers() {
        assertEquals(Decision.DELIVERED, decide(200, "application/json"))
        assertEquals(Decision.DELIVERED, decide(201, "Application/JSON; charset=UTF-8"))
        assertEquals(Decision.DELIVERED, decide(204, null))
        assertEquals(Decision.RETRY_LATER, decide(200, "text/html; charset=utf-8"))
        assertEquals(Decision.RETRY_LATER, decide(200, null))
        // However long it goes on: a sign-in page never costs a write.
        assertEquals(Decision.RETRY_LATER, decide(200, "text/html", first = 0, now = 10 * day))
    }

    @Test
    fun passingTroubleIsRetriedWhoeverSaysSo() {
        for (status in listOf(408, 429, 500, 503)) {
            assertEquals(Decision.RETRY_LATER, decide(status, "application/json"))
            assertEquals(Decision.RETRY_LATER, decide(status, "text/html", first = 0, now = 2 * day))
        }
    }

    @Test
    fun aRefusalCountsAtOnceOnlyFromNovarr() {
        for (status in listOf(403, 404, 422)) {
            assertEquals(Decision.DROP, decide(status, "application/json"))
            assertEquals(Decision.RETRY_LATER, decide(status, "text/html"))
            assertEquals(Decision.RETRY_LATER, decide(status, "text/html", first = 5, now = 5 + day - 1))
            assertEquals(Decision.DROP, decide(status, "text/html", first = 5, now = 5 + day))
        }
    }

    @Test
    fun aProxysRefusalNeedsBothTheCountAndTheTime() {
        // Two refusals over three days, three within an hour, three over a day.
        assertEquals(Decision.RETRY_LATER, decide(403, "text/html", first = 0, now = 3 * day, count = 2))
        assertEquals(Decision.RETRY_LATER, decide(403, "text/html", first = 0, now = day / 24, count = 3))
        assertEquals(Decision.DROP, decide(403, "text/html", first = 0, now = day, count = 3))
    }

    @Test
    fun refusalsAreCountedFromTheFirst() {
        assertEquals(ForeignRefusals(100, 1), QueuedReply.refusedAgain(null, now = 100))
        assertEquals(ForeignRefusals(100, 2), QueuedReply.refusedAgain(ForeignRefusals(100, 1), now = 900))
        // The clock was set back: the time runs from now again.
        assertEquals(ForeignRefusals(50, 3), QueuedReply.refusedAgain(ForeignRefusals(100, 2), now = 50))
        // Stored before there was a count.
        assertEquals(ForeignRefusals(100, 1), ForeignRefusals.of(100, null))
        assertNull(ForeignRefusals.of(null, null))
    }
}
