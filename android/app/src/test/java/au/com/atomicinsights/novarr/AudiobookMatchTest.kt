package au.com.atomicinsights.novarr

import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.Request
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookEnvelope
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.AudiobooksPage
import au.com.atomicinsights.novarr.api.BookMatches
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.domain.AudiobookMatch
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookMatchModel

/**
 * Owner: matching an audiobook to a book. The contract (book-matches,
 * ask-ebook, match, and `status` / `ebook_asked` on audiobooks) against a
 * fake server, and the Match to a book screen's states.
 */
class AudiobookMatchTest {
    private val exactJson = """
        {"q": "The Way of Shadows", "author": "Brent Weeks", "exact": true,
         "books": [{"id": 5026, "title": "The Way of Shadows", "author": "Brent Weeks", "series": "Night Angel", "series_index": 1,
                    "cover_url": "https://h/c.jpg", "has_audiobook": false}],
         "asked_ebook": null}
    """

    private val closestJson = """
        {"q": "Way Shadow", "author": "", "exact": false,
         "books": [{"id": 7, "title": "Shadow's Edge", "author": null, "series": "Night Angel", "series_index": 2.5, "cover_url": null, "has_audiobook": true},
                   {"id": 8, "title": "Beyond the Shadows", "series": null, "series_index": null}],
         "asked_ebook": null}
    """

    private val emptyJson = """{"q": "Nothing", "author": "Nobody", "exact": false, "books": [], "asked_ebook": null}"""

    private val askedJson = """
        {"q": "The Black Prism", "author": "Brent Weeks", "exact": false, "books": [],
         "asked_ebook": {"request_id": 81, "title": "The Black Prism", "author": null}}
    """

    private fun client(server: FakeServer) = ApiClient("http://host:8080", server.client, token = "tok")

    private fun path(r: Request) = r.url.encodedPath.removePrefix("/api/v1/")

    private fun decode(json: String) = NovarrJson.decodeFromString(BookMatches.serializer(), json)

    // Decoding

    @Test
    fun bookMatchesDecode() {
        val exact = decode(exactJson)
        assertEquals("The Way of Shadows", exact.q)
        assertEquals("Brent Weeks", exact.author)
        assertTrue(exact.exact)
        val book = exact.books.single()
        assertEquals(5026, book.id)
        assertEquals("Night Angel #1", book.seriesLabel)
        assertEquals("https://h/c.jpg", book.coverUrl)
        assertFalse(book.hasAudiobook)
        assertNull(exact.askedEbook)
    }

    @Test
    fun bookMatchesTakeNullsAndADecimalNumber() {
        val closest = decode(closestJson)
        assertFalse(closest.exact)
        assertEquals("", closest.author)
        val (first, second) = closest.books
        assertNull(first.authorOrNull)
        assertNull(first.coverUrl)
        assertEquals("Night Angel #2.5", first.seriesLabel)
        assertTrue(first.hasAudiobook)
        // Missing and null fields: no series, no audiobook.
        assertNull(second.seriesLabel)
        assertFalse(second.hasAudiobook)
        // A whole number sent as a decimal reads as the whole number.
        assertEquals("S #3", decode("""{"books":[{"id":1,"series":"S","series_index":3.0}]}""").books.single().seriesLabel)
    }

    @Test
    fun askedEbookDecodes() {
        val asked = decode(askedJson).askedEbook!!
        assertEquals(81, asked.requestId)
        assertEquals("The Black Prism", asked.title)
        assertNull(asked.author)
        assertEquals("Ebook asked for: “The Black Prism”. It is matched when it arrives.", AudiobookMatch.asked(asked.title))
    }

    @Test
    fun aMalformedBookIsSkippedAndAnOddAnswerStillDecodes() {
        val odd = decode("""{"books": [{"title": "no id"}, {"id": 2, "title": "Two"}], "asked_ebook": "weird"}""")
        assertEquals(listOf(2), odd.books.map { it.id })
        assertNull(odd.askedEbook)
        assertNull(odd.q)
        assertEquals("Untitled", decode("""{"books":[{"id":3,"title":null}]}""").books.single().titleOrUntitled)
    }

    @Test
    fun audiobooksCarryStatusAndEbookAskedAndOldServersNeither() {
        val page = NovarrJson.decodeFromString(
            AudiobooksPage.serializer(),
            """{"audiobooks": [{"id": 1, "novel_id": null, "status": "unmatched", "ebook_asked": true},
                               {"id": 2, "novel_id": 40, "status": "ready", "ebook_asked": false},
                               {"id": 3}], "page": 1}""",
        )
        val (asked, ready, old) = page.audiobooks
        assertEquals("unmatched", asked.status)
        assertTrue(asked.ebookAsked)
        assertEquals("ready", ready.status)
        assertFalse(ready.ebookAsked)
        // An old server: no status, never asked.
        assertNull(old.status)
        assertFalse(old.ebookAsked)
        // The detail too.
        val detail = NovarrJson.decodeFromString(AudiobookEnvelope.serializer(), """{"audiobook": {"id": 9, "status": "unmatched", "ebook_asked": 1}}""").audiobook
        assertTrue(detail.summary.ebookAsked)
        assertEquals("unmatched", detail.summary.status)
        assertNull(NovarrJson.decodeFromString(AudiobookEnvelope.serializer(), """{"audiobook": {"id": 9}}""").audiobook.summary.status)
    }

    @Test
    fun onlyAnAudiobookWithNoBookThatIsNotKeptOnItsOwnNeedsMatching() {
        fun item(novelId: Int?, status: String?) = AudiobookSummary(1, novelId = novelId, status = status)
        assertTrue(AudiobookMatch.needsMatch(item(null, "unmatched")))
        // An old server sends no status: every audiobook without a book.
        assertTrue(AudiobookMatch.needsMatch(item(null, null)))
        // Kept on its own (ready, no book), or matched.
        assertFalse(AudiobookMatch.needsMatch(item(null, "ready")))
        assertFalse(AudiobookMatch.needsMatch(item(40, "ready")))
        assertFalse(AudiobookMatch.needsMatch(item(40, null)))
    }

    @Test
    fun theTopLineSaysWhoAndHowLong() {
        assertEquals("Brent Weeks · 9 h 12 min", AudiobookMatch.about(AudiobookSummary(1, author = "Brent Weeks", durationMs = (9 * 60 + 12) * 60_000L)))
        assertEquals("No author in its tags", AudiobookMatch.about(AudiobookSummary(1, author = " ")))
    }

    // Requests

    @Test
    fun theFirstSearchSendsNothingAndLaterOnesBothBoxes() = runTest {
        val server = FakeServer { 200 to exactJson }
        val api = client(server)
        api.bookMatches(12)
        api.bookMatches(12, " The Way of Shadows ", "")
        api.bookMatches(12, "Shadows", "Weeks")
        val (first, titleAlone, both) = server.requests
        assertEquals("GET", first.method)
        assertEquals("audiobooks/12/book-matches", path(first))
        assertNull(first.url.encodedQuery)
        // An empty author still goes: the title alone.
        assertEquals("The Way of Shadows", titleAlone.url.queryParameter("q"))
        assertEquals("", titleAlone.url.queryParameter("author"))
        assertTrue(titleAlone.url.encodedQuery!!.contains("author="))
        assertEquals("Shadows", both.url.queryParameter("q"))
        assertEquals("Weeks", both.url.queryParameter("author"))
        assertEquals("Bearer tok", first.header("Authorization"))
    }

    @Test
    fun askingForTheEbookSendsBothBoxes() = runTest {
        val server = FakeServer { 201 to """{"request": {"id": 81, "title": "The Black Prism", "author": "Brent Weeks", "status": "pending"}, "joined": false, "message": "Asked for."}""" }
        val answer = client(server).askEbook(12, " The Black Prism ", "Brent Weeks")
        val request = server.requests.single()
        assertEquals("POST", request.method)
        assertEquals("audiobooks/12/ask-ebook", path(request))
        val body = NovarrJson.parseToJsonElement(server.bodies.single()).jsonObject
        assertEquals("The Black Prism", body["title"]!!.jsonPrimitive.content)
        assertEquals("Brent Weeks", body["author"]!!.jsonPrimitive.content)
        assertEquals(81, answer.request?.id)
        assertEquals("pending", answer.request?.status)
        assertFalse(answer.joined)
        assertEquals("Asked for.", answer.message)
    }

    @Test
    fun aRefusedAskCarriesItsMessageCodeAndBook() = runTest {
        val server = FakeServer { 422 to """{"message": "“The Way of Shadows” is in the library: choose it above.", "code": "in_library", "novel_id": 5026}""" }
        try {
            client(server).askEbook(12, "The Way of Shadows", "Brent Weeks")
            fail("422 throws")
        } catch (e: ApiError.Http) {
            val refusal = AudiobookMatch.refusal(e)!!
            assertEquals("“The Way of Shadows” is in the library: choose it above.", refusal.message)
            assertEquals(5026, refusal.inLibraryNovelId)
        }
        // Without novel_id, or another code: the message alone.
        assertNull(AudiobookMatch.refusal(ApiError.Http(422, "Give it a title.", code = "invalid"))!!.inLibraryNovelId)
        assertNull(AudiobookMatch.refusal(ApiError.Http(422, "Here.", code = "in_library"))!!.inLibraryNovelId)
        assertNull(AudiobookMatch.refusal(ApiError.Http(500, "Boom")))
    }

    @Test
    fun keepingItOnItsOwnSendsANullBook() = runTest {
        val server = FakeServer { 200 to "{}" }
        client(server).matchAudiobook(12, null)
        val body = NovarrJson.parseToJsonElement(server.bodies.single()).jsonObject
        assertEquals(JsonNull, body["novel_id"])
        client(server).matchAudiobook(12, 5026)
        assertEquals(JsonPrimitive(5026), NovarrJson.parseToJsonElement(server.bodies[1]).jsonObject["novel_id"])
    }

    @Test
    fun anOldServerSaysItNeedsUpdating() {
        assertEquals(AudiobookMatch.NEEDS_NEWER_SERVER, AudiobookMatch.message(ApiError.Http(404, null)))
        // match is as old as audiobooks: its 404 is the usual one.
        assertEquals(ApiError.Http(404, null).userMessage, AudiobookMatch.message(ApiError.Http(404, null), newEndpoint = false))
        assertEquals("That book is gone.", AudiobookMatch.message(ApiError.Http(422, "That book is gone.")))
    }

    @Test
    fun aRemovedAudiobookSaysSoWhicheverEndpoint() {
        val missing = ApiError.Http(404, "That audiobook does not exist.", code = "audiobook_missing")
        assertEquals(AudiobookMatch.AUDIOBOOK_MISSING, AudiobookMatch.message(missing))
        assertEquals(AudiobookMatch.AUDIOBOOK_MISSING, AudiobookMatch.message(missing, newEndpoint = true))
        assertEquals(AudiobookMatch.AUDIOBOOK_MISSING, AudiobookMatch.message(missing, newEndpoint = false))
        // A 404 without the code: an old server (new endpoints) or the usual 404 (match).
        val noCode = ApiError.Http(404, "Not Found")
        assertEquals(AudiobookMatch.NEEDS_NEWER_SERVER, AudiobookMatch.message(noCode, newEndpoint = true))
        assertEquals(noCode.userMessage, AudiobookMatch.message(noCode, newEndpoint = false))
        // Another code on a 404 is not the removed audiobook.
        assertEquals(AudiobookMatch.NEEDS_NEWER_SERVER, AudiobookMatch.message(ApiError.Http(404, null, code = "other")))
        // A 422 is unchanged.
        assertEquals("That book is gone.", AudiobookMatch.message(ApiError.Http(422, "That book is gone."), newEndpoint = false))
        assertEquals("That book is gone.", AudiobookMatch.message(ApiError.Http(422, "That book is gone.", code = "audiobook_missing")))
    }

    // The screen's states

    /** A fake server for the screen: book-matches by its query, ask-ebook and match by [ask] / [match]. */
    private class Screen(
        var matches: (Request) -> Pair<Int, String>,
        var ask: Pair<Int, String> = 201 to """{"request": {"id": 81, "title": "The Black Prism", "author": "Brent Weeks", "status": "pending"}, "joined": false, "message": "Asked for. It is matched when it arrives."}""",
        var match: Pair<Int, String> = 200 to "{}",
    ) {
        val server = FakeServer { request ->
            when {
                request.url.encodedPath.endsWith("/book-matches") -> matches(request)
                request.url.encodedPath.endsWith("/ask-ebook") -> ask
                request.url.encodedPath.endsWith("/match") -> match
                else -> 404 to "{}"
            }
        }
        val model = AudiobookMatchModel(12) { ApiClient("http://host", server.client, token = "tok") }
    }

    @Test
    fun aRemovedAudiobookShowsWhereTheErrorShows() = runTest {
        val gone = 404 to """{"message": "That audiobook does not exist.", "code": "audiobook_missing"}"""
        val s = Screen({ gone }, ask = gone, match = gone)
        s.model.search()
        assertEquals(AudiobookMatch.AUDIOBOOK_MISSING, s.model.failure)
        assertEquals(AudiobookMatch.MISSING_TITLE, AudiobookMatch.failedTitle(s.model.failure))
        assertEquals(AudiobookMatch.FAILED_TITLE, AudiobookMatch.failedTitle(AudiobookMatch.NEEDS_NEWER_SERVER))
        s.model.keepOnItsOwn()
        assertEquals(AudiobookMatch.AUDIOBOOK_MISSING, s.model.notice)
        assertNull(s.model.done)
    }

    @Test
    fun anOldServerShowsTheNewerServerLine() = runTest {
        val s = Screen({ 404 to """{"message": "Not Found"}""" })
        s.model.search()
        assertEquals(AudiobookMatch.NEEDS_NEWER_SERVER, s.model.failure)
    }

    @Test
    fun firstOpenFillsTheBoxesAndShowsExactMatches() = runTest {
        val s = Screen({ 200 to exactJson })
        s.model.search()
        assertEquals("The Way of Shadows", s.model.title)
        assertEquals("Brent Weeks", s.model.author)
        assertTrue(s.model.results!!.exact)
        assertFalse(AudiobookMatch.closest(s.model.results!!))
        assertFalse(AudiobookMatch.askIsPrimary(s.model.results!!))
        assertNull(s.model.failure)
        assertFalse(s.model.loading)
        // Searching again sends the boxes, an emptied author included.
        s.model.author = ""
        s.model.search()
        val again = s.server.requests[1]
        assertEquals("The Way of Shadows", again.url.queryParameter("q"))
        assertEquals("", again.url.queryParameter("author"))
    }

    @Test
    fun closestMatchesAreMarkedAndAskComesFirst() = runTest {
        val s = Screen({ 200 to closestJson })
        s.model.search()
        val results = s.model.results!!
        assertTrue(AudiobookMatch.closest(results))
        assertTrue(AudiobookMatch.askIsPrimary(results))
        assertEquals(2, results.books.size)
    }

    @Test
    fun noBookAtAllIsTheEmptyState() = runTest {
        val s = Screen({ 200 to emptyJson })
        s.model.search()
        val results = s.model.results!!
        assertTrue(results.books.isEmpty())
        // No "Closest matches" heading over nothing; asking is the way on.
        assertFalse(AudiobookMatch.closest(results))
        assertTrue(AudiobookMatch.askIsPrimary(results))
        assertTrue(s.model.canAsk)
        assertEquals(AudiobookMatch.NO_MATCH_HINT, AudiobookMatch.noMatchHint(results))
    }

    @Test
    fun anEbookAlreadyAskedForReplacesTheButton() = runTest {
        val s = Screen({ 200 to askedJson })
        s.model.search()
        assertEquals("The Black Prism", s.model.results!!.askedEbook?.title)
        // Already asked for: the empty state no longer suggests asking.
        assertEquals(AudiobookMatch.NO_MATCH_HINT_ASKED, AudiobookMatch.noMatchHint(s.model.results!!))
    }

    @Test
    fun askingShowsTheMessageAndTheAskedLine() = runTest {
        val s = Screen({ 200 to emptyJson })
        s.model.search()
        s.model.title = "The Black Prism"
        s.model.author = "Brent Weeks"
        s.model.askEbook()
        assertEquals("Asked for. It is matched when it arrives.", s.model.notice)
        assertEquals("The Black Prism", s.model.results!!.askedEbook?.title)
        assertEquals(81, s.model.results!!.askedEbook?.requestId)
        assertTrue(s.model.changed)
        assertNull(s.model.busy)
        val body = NovarrJson.parseToJsonElement(s.server.bodies.last()).jsonObject
        assertEquals("The Black Prism", body["title"]!!.jsonPrimitive.content)
        assertEquals("Brent Weeks", body["author"]!!.jsonPrimitive.content)
    }

    @Test
    fun aRefusalInTheLibrarySearchesAgainSoTheBookShows() = runTest {
        val s = Screen({ 200 to emptyJson }, ask = 422 to """{"message": "It is in the library: choose it.", "code": "in_library", "novel_id": 5026}""")
        s.model.search()
        s.matches = { 200 to exactJson }
        s.model.askEbook()
        assertEquals("It is in the library: choose it.", s.model.notice)
        assertEquals(listOf(5026), s.model.results!!.books.map { it.id })
        assertFalse(s.model.changed)
        // book-matches, ask-ebook, book-matches again with the boxes.
        assertEquals(3, s.server.requests.size)
        assertEquals("Nothing", s.server.requests[2].url.queryParameter("q"))
    }

    @Test
    fun aRefusalWithoutABookOnlySaysWhy() = runTest {
        val s = Screen({ 200 to emptyJson }, ask = 422 to """{"message": "Already asked for.", "code": "duplicate"}""")
        s.model.search()
        s.model.askEbook()
        assertEquals("Already asked for.", s.model.notice)
        assertEquals(2, s.server.requests.size)
        assertNull(s.model.results!!.askedEbook)
    }

    @Test
    fun pickingABookClosesWithTheConfirmation() = runTest {
        val s = Screen({ 200 to exactJson })
        s.model.search()
        s.model.pick(s.model.results!!.books.single())
        assertEquals("Matched to “The Way of Shadows”", s.model.done)
        assertEquals(JsonPrimitive(5026), NovarrJson.parseToJsonElement(s.server.bodies.last()).jsonObject["novel_id"])
        assertNull(s.model.busy)
    }

    @Test
    fun aRefusedMatchShowsTheServersMessageAndStays() = runTest {
        val s = Screen({ 200 to exactJson }, match = 422 to """{"message": "That book is gone."}""")
        s.model.search()
        s.model.pick(s.model.results!!.books.single())
        assertNull(s.model.done)
        assertEquals("That book is gone.", s.model.notice)
    }

    @Test
    fun keepingItOnItsOwnCloses() = runTest {
        val s = Screen({ 200 to exactJson })
        s.model.search()
        s.model.keepOnItsOwn()
        assertEquals(AudiobookMatch.KEPT, s.model.done)
        assertEquals(JsonNull, NovarrJson.parseToJsonElement(s.server.bodies.last()).jsonObject["novel_id"])
    }

    @Test
    fun anErrorOffersTryAgainWhichStillSendsNothingTheFirstTime() = runTest {
        val s = Screen({ 500 to """{"message": "Boom"}""" })
        s.model.search()
        assertEquals("Boom (HTTP 500)", s.model.failure)
        assertNull(s.model.results)
        assertEquals("", s.model.title)
        s.matches = { 200 to exactJson }
        s.model.search()
        assertNull(s.model.failure)
        assertNull(s.server.requests[1].url.encodedQuery)
        assertEquals("The Way of Shadows", s.model.title)
    }

    @Test
    fun anOldServerAndNoConnectionSaySo() = runTest {
        val old = Screen({ 404 to "<html>Not found</html>" })
        old.model.search()
        assertEquals(AudiobookMatch.NEEDS_NEWER_SERVER, old.model.failure)
        val signedOut = AudiobookMatchModel(12) { null }
        signedOut.search()
        assertEquals(ApiError.Unreachable("x").userMessage, signedOut.failure)
    }

    @Test
    fun aTitleIsNeededToSearchOrAsk() = runTest {
        val s = Screen({ 200 to exactJson })
        // Before the first answer: the empty boxes may search (the server fills them).
        assertTrue(s.model.canSearch)
        s.model.search()
        s.model.title = "  "
        assertFalse(s.model.canSearch)
        assertFalse(s.model.canAsk)
        s.model.askEbook()
        assertEquals(1, s.server.requests.size)
    }
}
