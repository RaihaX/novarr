package au.com.atomicinsights.novarr

import java.time.Instant
import java.time.ZoneOffset
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.Requester
import au.com.atomicinsights.novarr.api.RequestsPage
import au.com.atomicinsights.novarr.domain.DecidedRequests
import au.com.atomicinsights.novarr.domain.RequestFormats.OpenTarget
import au.com.atomicinsights.novarr.domain.Requests

/** 1.42: the owner's Decided list (GET /requests?scope=all), as resources/js/requests.js shows it. */
class DecidedRequestsTest {
    @Test
    fun keepsWhatIsNoLongerPendingInTheServersOrder() {
        val all = listOf(request(9, "declined"), request(8, "pending"), request(7, "available"), request(6, "approved"))
        assertEquals(listOf(9, 7, 6), DecidedRequests.decidedOnly(all).map { it.id })
        // A status this app doesn't know is not pending either.
        assertEquals(listOf(5), DecidedRequests.decidedOnly(listOf(request(5, "archived"))).map { it.id })
    }

    @Test
    fun decodesTheServersPage() {
        val answer = NovarrJson.decodeFromString(
            RequestsPage.serializer(),
            """{"requests":[
                {"id":3,"title":"New","status":"pending"},
                {"id":2,"title":"Ready","medium":"book","status":"available","novel_id":42,"decided_at":"2026-11-03T10:00:00+00:00",
                 "requested_by":{"id":5,"name":"Ana"},"also_wanted_by":1,"followers":[{"id":6,"name":"Ben"}],
                 "catalogue_links":[{"label":"Open Library","url":"https://catalogue.test/b/2","exact":true}]}
               ],"page":1,"has_more":true,"can_decide":true,"pending_limit":null}""",
        )
        val loaded = DecidedRequests.merge(null, answer, page = 1)
        assertEquals(listOf(2), loaded.requests.map { it.id })
        assertEquals(1, loaded.page)
        assertTrue(loaded.hasMore)
        assertEquals(1, loaded.requests.single().catalogueLinks.size)
    }

    @Test
    fun laterPagesGoBelowWithoutRepeats() {
        val first = DecidedRequests.merge(null, page(true, request(9, "approved"), request(8, "declined")), page = 1)
        // A new request moved 8 onto page 2: it stays where it was.
        val second = DecidedRequests.merge(first, page(false, request(8, "declined"), request(7, "pending"), request(6, "available")), page = 2)
        assertEquals(listOf(9, 8, 6), second.requests.map { it.id })
        assertEquals(2, second.page)
        assertFalse(second.hasMore)
    }

    @Test
    fun aPageOfPendingRequestsAddsNothingButCanHaveMoreBehindIt() {
        val loaded = DecidedRequests.merge(null, page(true, request(9)), page = 1)
        assertTrue(loaded.requests.isEmpty())
        assertTrue(loaded.hasMore)
    }

    @Test
    fun theFirstPageStartsTheListAgain() {
        val before = DecidedRequests.Loaded(listOf(request(9, "approved"), request(3, "declined")), page = 2, hasMore = false)
        val after = DecidedRequests.merge(before, page(true, request(10, "declined"), request(9, "available")), page = 1)
        assertEquals(listOf(10, 9), after.requests.map { it.id })
        assertEquals("available", after.requests.last().status)
        assertEquals(1, after.page)
    }

    @Test
    fun saysWhenItWasDecided() {
        val r = request(1, "declined").copy(decidedAt = "2026-11-03T10:00:00+00:00")
        assertEquals("decided 3 days ago", DecidedRequests.decidedLabel(r, Instant.parse("2026-11-06T11:00:00Z")))
        assertEquals("decided 2 hours ago", DecidedRequests.decidedLabel(r, Instant.parse("2026-11-03T12:30:00Z")))
        // The server's clock a little ahead of the phone's.
        assertEquals("decided just now", DecidedRequests.decidedLabel(r, Instant.parse("2026-11-03T09:59:00Z")))
        assertNull(DecidedRequests.decidedLabel(request(1, "declined")))
        assertNull(DecidedRequests.decidedLabel(r.copy(decidedAt = "soon")))
    }

    @Test
    fun captionLeavesOutWhatIsMissing() {
        val now = Instant.parse("2026-11-06T11:00:00Z")
        val r = request(1, "approved").copy(author = "Ana Writer", medium = "book", decidedAt = "2026-11-03T10:00:00+00:00")
        assertEquals("Ana Writer · Book · decided 3 days ago", DecidedRequests.caption(r, now))
        assertEquals("Audiobook", DecidedRequests.caption(r.copy(author = " ", medium = "audiobook", decidedAt = null), now))
    }

    @Test
    fun opensWhatTheRequestBecame() {
        val book = request(1, "available").copy(medium = "book", novelId = 42)
        assertEquals(OpenTarget.Novel(42), DecidedRequests.openTarget(book))
        assertEquals(OpenTarget.Novel(42), DecidedRequests.openTarget(book.copy(status = "approved")))
        assertNull(DecidedRequests.openTarget(book.copy(status = "declined", novelId = null)))
        val audiobook = book.copy(medium = "audiobook", audiobookId = 7)
        assertEquals(OpenTarget.Audiobook(7), DecidedRequests.openTarget(audiobook))
        // No audiobook yet: its book.
        assertEquals(OpenTarget.Novel(42), DecidedRequests.openTarget(audiobook.copy(status = "approved", audiobookId = null)))
    }

    @Test
    fun whoAskedAndHowManyOthers() {
        val r = request(1, "available").copy(requestedBy = Requester(5, "Ana"), createdAt = "2026-11-03T10:00:00+00:00")
        assertEquals("Ana requested · 3 Nov 2026", Requests.askedLabel(r, ZoneOffset.UTC))
        assertEquals("A reader requested", Requests.askedLabel(request(1), ZoneOffset.UTC))
        // Only the number, even when the names are known.
        assertEquals("Also wanted by 2 readers", Requests.alsoWantedCountLabel(r.copy(followers = listOf(Requester(6, "Ben"), Requester(7, "Cy")))))
        assertEquals("Also wanted by 1 reader", Requests.alsoWantedCountLabel(r.copy(alsoWantedBy = 1)))
        assertNull(Requests.alsoWantedCountLabel(r))
    }

    private fun request(id: Int, status: String = "pending") = ReaderRequest(id = id, title = "Series $id", status = status)

    private fun page(hasMore: Boolean, vararg requests: ReaderRequest) = RequestsPage(requests = requests.toList(), hasMore = hasMore, canDecide = true)
}
