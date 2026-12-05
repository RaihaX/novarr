package au.com.atomicinsights.novarr

import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.Interceptor
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import okio.Buffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.BrowsePage
import au.com.atomicinsights.novarr.api.FeedItem
import au.com.atomicinsights.novarr.api.NotificationFeed
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ReaderRequest
import au.com.atomicinsights.novarr.api.RequestsPage
import au.com.atomicinsights.novarr.api.ResultAudiobook
import au.com.atomicinsights.novarr.api.ResultRequested
import au.com.atomicinsights.novarr.api.SearchEnvelope
import au.com.atomicinsights.novarr.api.SearchResult
import au.com.atomicinsights.novarr.domain.RequestFormats
import au.com.atomicinsights.novarr.domain.RequestFormats.Choice
import au.com.atomicinsights.novarr.domain.RequestFormats.Format
import au.com.atomicinsights.novarr.domain.RequestFormats.OpenTarget
import au.com.atomicinsights.novarr.domain.RequestFormats.Secondary
import au.com.atomicinsights.novarr.domain.RequestFormats.Sent
import au.com.atomicinsights.novarr.domain.RequestFeed
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.Requests.CardAction

/** 1.21: asking for a book's audiobook (or both) from Requests. */
class RequestFormatsTest {
    // Decoding

    @Test
    fun searchResultDecodesTheAudiobookAndTheFlag() {
        val envelope = NovarrJson.decodeFromString(
            SearchEnvelope.serializer(),
            """{"audiobook_requests":true,"search":{"id":"s","status":"done","query":"q","medium":"book","results":[
                {"key":"a","title":"A","medium":"book","in_library":true,"novel_id":4,
                 "audiobook":{"in_library":true,"audiobook_id":9,"requested":null}},
                {"key":"b","title":"B","medium":"book","audiobook":{"in_library":false,"audiobook_id":null,"requested":{"status":"pending","by_me":true}}},
                {"key":"c","title":"C","medium":"book"},
                {"key":"d","title":"D","medium":"book","audiobook":"nonsense"}
            ]}}""",
        )
        val search = envelope.flagged
        assertTrue(envelope.audiobookRequests)
        assertTrue(search.audiobookRequests)
        val (a, b, c, d) = search.results
        assertEquals(ResultAudiobook(inLibrary = true, audiobookId = 9), a.audiobook)
        assertEquals(ResultRequested("pending", byMe = true), b.audiobook?.requested)
        // Absent (an older server, or another medium) or unreadable: null, never a failed search.
        assertNull(c.audiobook)
        assertNull(d.audiobook)
    }

    @Test
    fun theFlagIsFalseWhenAbsentAndCountsInEitherPlace() {
        val old = NovarrJson.decodeFromString(SearchEnvelope.serializer(), """{"search":{"id":"s","status":"done","results":[]}}""")
        assertFalse(old.flagged.audiobookRequests)
        val inside = NovarrJson.decodeFromString(SearchEnvelope.serializer(), """{"search":{"id":"s","audiobook_requests":true}}""")
        assertTrue(inside.flagged.audiobookRequests)
        val off = NovarrJson.decodeFromString(SearchEnvelope.serializer(), """{"audiobook_requests":false,"search":{"id":"s"}}""")
        assertFalse(off.flagged.audiobookRequests)

        assertTrue(NovarrJson.decodeFromString(BrowsePage.serializer(), """{"medium":"book","audiobook_requests":true,"results":[]}""").audiobookRequests)
        assertFalse(NovarrJson.decodeFromString(BrowsePage.serializer(), """{"medium":"book","results":[]}""").audiobookRequests)
        assertTrue(NovarrJson.decodeFromString(RequestsPage.serializer(), """{"requests":[],"audiobook_requests":true}""").audiobookRequests)
        assertFalse(NovarrJson.decodeFromString(RequestsPage.serializer(), """{"requests":[]}""").audiobookRequests)
        assertFalse(NovarrJson.decodeFromString(RequestsPage.serializer(), """{"requests":[],"audiobook_requests":null}""").audiobookRequests)
    }

    @Test
    fun requestObjectsDecodeTheAudiobookId() {
        val audiobook = NovarrJson.decodeFromString(ReaderRequest.serializer(), """{"id":1,"medium":"audiobook","status":"available","audiobook_id":12,"novel_id":3}""")
        assertTrue(audiobook.isAudiobook)
        assertEquals(12, audiobook.audiobookId)
        val old = NovarrJson.decodeFromString(ReaderRequest.serializer(), """{"id":2,"medium":"book","status":"available","novel_id":3}""")
        assertFalse(old.isAudiobook)
        assertNull(old.audiobookId)
    }

    @Test
    fun requestBodiesCarryTheFormatOnlyWhenGiven() = runTest {
        val server = Server("""{"request":{"id":1,"medium":"audiobook"},"joined":false}""")
        val client = ApiClient("http://host", server.client, token = "tok")
        client.createRequest("s1", "g1", "hi")
        client.createRequest("s1", "g1", "hi", format = "audiobook")
        client.createRequestFromBrowse("book", "trending", 2, "g2", null, format = "audiobook")
        client.createFreeTextRequest("Dune", "audiobook", null, null)
        // The book as before: no `format` (older servers see nothing new).
        assertEquals("""{"search_id":"s1","key":"g1","note":"hi"}""", server.bodies[0])
        assertEquals("audiobook", NovarrJson.parseToJsonElement(server.bodies[1]).jsonObject["format"]?.jsonPrimitive?.content)
        val shelf = NovarrJson.parseToJsonElement(server.bodies[2]).jsonObject
        assertEquals("audiobook", shelf["format"]?.jsonPrimitive?.content)
        assertEquals("book", shelf["medium"]?.jsonPrimitive?.content)
        assertEquals("""{"title":"Dune","medium":"audiobook"}""", server.bodies[3])
    }

    // Medium label

    @Test
    fun audiobookRequestsAreLabelledAudiobook() {
        assertEquals("Audiobook", Requests.mediumLabel("audiobook"))
        assertEquals("Audiobook", Requests.mediumLabel(" Audiobook "))
        assertEquals("Book", Requests.mediumLabel("book"))
        // Not a search medium: readers still search under Books.
        assertNull(Requests.Medium.fromOrNull("audiobook"))
    }

    // Which choices

    @Test
    fun noChoiceWithoutTheFlagOrForOtherMedia() {
        val book = result()
        assertEquals(emptyList<Choice>(), RequestFormats.choices(book, audiobookRequests = false))
        assertNull(RequestFormats.audiobookAction(book, audiobookRequests = false))
        assertEquals(emptyList<Choice>(), RequestFormats.choices(result(medium = "manga"), audiobookRequests = true))
        assertEquals(emptyList<Choice>(), RequestFormats.choices(result(medium = "novel"), audiobookRequests = true))
        assertNull(RequestFormats.secondary(CardAction.InLibrary(4), RequestFormats.audiobookAction(result(medium = "comic"), true)))
    }

    @Test
    fun bothFreeByDefaultBookOnly() {
        val choices = RequestFormats.choices(result(), audiobookRequests = true)
        assertEquals(listOf(Choice(Format.EBOOK, true), Choice(Format.AUDIOBOOK, true)), choices)
        assertEquals(setOf(Format.EBOOK), RequestFormats.defaultSelection(choices))
    }

    @Test
    fun aBookResultWithoutAnAudiobookObjectReadsAsNotAskedFor() {
        assertEquals(CardAction.Request, RequestFormats.audiobookAction(result(audiobook = null), true))
    }

    @Test
    fun disabledChoicesSayWhy() {
        val audiobookInLibrary = RequestFormats.choices(result(audiobook = ResultAudiobook(inLibrary = true, audiobookId = 9)), true)
        assertEquals(Choice(Format.AUDIOBOOK, false, "In the library"), audiobookInLibrary[1])
        val mine = RequestFormats.choices(result(audiobook = ResultAudiobook(requested = ResultRequested("pending", byMe = true))), true)
        assertEquals(Choice(Format.AUDIOBOOK, false, "You asked for this"), mine[1])
        // Someone else's: joinable while pending or approved ("Me too"), else just "Requested".
        val theirs = RequestFormats.choices(result(audiobook = ResultAudiobook(requested = ResultRequested("approved", byMe = false))), true)
        assertEquals(Choice(Format.AUDIOBOOK, true), theirs[1])
        val noJoin = RequestFormats.choices(result(audiobook = ResultAudiobook(requested = ResultRequested("pending", byMe = false))), true, canJoin = false)
        assertEquals(Choice(Format.AUDIOBOOK, false, "Requested"), noJoin[1])

        val bookInLibrary = RequestFormats.choices(result(inLibrary = true, novelId = 4), true)
        assertEquals(Choice(Format.EBOOK, false, "In the library"), bookInLibrary[0])
        assertEquals(setOf(Format.AUDIOBOOK), RequestFormats.defaultSelection(bookInLibrary))
        val bookMine = RequestFormats.choices(result(requested = ResultRequested("pending", byMe = true)), true)
        assertEquals(Choice(Format.EBOOK, false, "You asked for this"), bookMine[0])

        val neither = RequestFormats.choices(result(inLibrary = true, novelId = 4, audiobook = ResultAudiobook(inLibrary = true)), true)
        assertEquals(emptySet<Format>(), RequestFormats.defaultSelection(neither))
        assertEquals(emptyList<Format>(), RequestFormats.effective(setOf(Format.EBOOK, Format.AUDIOBOOK), neither))
    }

    @Test
    fun atLeastOneStaysChecked() {
        val both = RequestFormats.choices(result(), true)
        var selected = setOf(Format.EBOOK)
        selected = RequestFormats.toggle(selected, Format.EBOOK, both)
        assertEquals(setOf(Format.EBOOK), selected)
        selected = RequestFormats.toggle(selected, Format.AUDIOBOOK, both)
        assertEquals(setOf(Format.EBOOK, Format.AUDIOBOOK), selected)
        selected = RequestFormats.toggle(selected, Format.EBOOK, both)
        assertEquals(setOf(Format.AUDIOBOOK), selected)
        assertEquals(setOf(Format.AUDIOBOOK), RequestFormats.toggle(selected, Format.AUDIOBOOK, both))

        // A disabled chip never changes; a checked one that became disabled doesn't count.
        val audiobookTaken = RequestFormats.choices(result(audiobook = ResultAudiobook(inLibrary = true)), true)
        assertEquals(setOf(Format.EBOOK), RequestFormats.toggle(setOf(Format.EBOOK), Format.AUDIOBOOK, audiobookTaken))
        assertEquals(listOf(Format.EBOOK), RequestFormats.effective(setOf(Format.AUDIOBOOK, Format.EBOOK), audiobookTaken))
        assertEquals(setOf(Format.EBOOK), RequestFormats.toggle(setOf(Format.AUDIOBOOK, Format.EBOOK), Format.EBOOK, audiobookTaken))
    }

    @Test
    fun sendingOrderIsBookFirst() {
        assertEquals(listOf(Format.EBOOK, Format.AUDIOBOOK), RequestFormats.effective(setOf(Format.AUDIOBOOK, Format.EBOOK), RequestFormats.FREE_TEXT_CHOICES))
    }

    @Test
    fun confirmLabel() {
        assertEquals("Request book", RequestFormats.confirmLabel(listOf(Format.EBOOK)))
        assertEquals("Request audiobook", RequestFormats.confirmLabel(listOf(Format.AUDIOBOOK)))
        assertEquals("Request both", RequestFormats.confirmLabel(listOf(Format.EBOOK, Format.AUDIOBOOK)))
    }

    // Outcome

    @Test
    fun combinedOutcome() {
        val book = Sent(Format.EBOOK)
        val audio = Sent(Format.AUDIOBOOK)
        assertEquals("Requested the book and the audiobook. You'll hear when the owner decides.", RequestFormats.outcomeMessage(listOf(book, audio)))
        assertEquals("Requested the audiobook. You'll hear when the owner decides.", RequestFormats.outcomeMessage(listOf(audio)))
        assertEquals("Joined the request for the audiobook. ${Requests.JOINED_NOTICE}", RequestFormats.outcomeMessage(listOf(audio.copy(joined = true))))
        assertEquals(
            "Requested the book and joined the request for the audiobook. You'll hear when the owner decides.",
            RequestFormats.outcomeMessage(listOf(book, audio.copy(joined = true))),
        )
        assertEquals(
            "Joined the requests for the book and the audiobook. ${Requests.JOINED_NOTICE}",
            RequestFormats.outcomeMessage(listOf(book.copy(joined = true), audio.copy(joined = true))),
        )
        assertEquals(
            "Requested the book. You'll hear when the owner decides. The audiobook wasn't requested: Audiobook requests are off.",
            RequestFormats.outcomeMessage(listOf(book, audio.copy(failure = "Audiobook requests are off."))),
        )
        assertEquals(
            "Requested the audiobook. You'll hear when the owner decides. The book wasn't requested: You have 5 pending requests.",
            RequestFormats.outcomeMessage(listOf(book.copy(failure = "You have 5 pending requests."), audio)),
        )
        // Nothing worked: a lone refusal is its message; two say which is which.
        assertEquals("It's in the library.", RequestFormats.outcomeMessage(listOf(audio.copy(failure = "It's in the library."))))
        assertEquals(
            "The book wasn't requested: A. The audiobook wasn't requested: B.",
            RequestFormats.outcomeMessage(listOf(book.copy(failure = "A."), audio.copy(failure = "B."))),
        )
    }

    // Cards

    @Test
    fun markingTheAudiobook() {
        val list = listOf(result(key = "a"), result(key = "b", audiobook = ResultAudiobook(requested = ResultRequested("approved", byMe = false))))
        val asked = RequestFormats.markAudiobookRequested(list, "a", byMe = true)
        assertEquals(ResultRequested("pending", true), asked[0].audiobook?.requested)
        assertNull(asked[1].audiobook?.requested?.takeIf { it.byMe })
        // Joining keeps the request's status.
        assertEquals(ResultRequested("approved", true), RequestFormats.markAudiobookRequested(list, "b", true)[1].audiobook?.requested)
        val inLibrary = RequestFormats.markAudiobookInLibrary(list, "a", 9)
        assertEquals(ResultAudiobook(inLibrary = true, audiobookId = 9), inLibrary[0].audiobook)
        assertEquals(list[1], inLibrary[1])
    }

    @Test
    fun secondaryActionOnTakenBooks() {
        fun secondary(r: SearchResult, flag: Boolean = true) =
            RequestFormats.secondary(Requests.cardAction(r), RequestFormats.audiobookAction(r, flag))
        // A book still requestable: its sheet offers the choice, no extra action.
        assertNull(secondary(result()))
        // Flag off: the card as before.
        assertNull(secondary(result(inLibrary = true, novelId = 4), flag = false))
        assertEquals(Secondary.Ask, secondary(result(inLibrary = true, novelId = 4)))
        assertEquals(Secondary.Ask, secondary(result(requested = ResultRequested("pending", byMe = true))))
        assertEquals(Secondary.Ask, secondary(result(requested = ResultRequested("pending", byMe = false))))
        assertEquals(Secondary.Ask, secondary(result(inLibrary = true, audiobook = ResultAudiobook(requested = ResultRequested("pending", byMe = false)))))
        assertEquals(Secondary.Listen(9), secondary(result(inLibrary = true, novelId = 4, audiobook = ResultAudiobook(inLibrary = true, audiobookId = 9))))
        assertEquals(Secondary.Note("Audiobook in the library"), secondary(result(inLibrary = true, audiobook = ResultAudiobook(inLibrary = true))))
        assertEquals(
            Secondary.Note("Audiobook requested by you"),
            secondary(result(inLibrary = true, audiobook = ResultAudiobook(requested = ResultRequested("pending", byMe = true)))),
        )
        assertEquals(
            Secondary.Note("Audiobook requested"),
            secondary(result(inLibrary = true, audiobook = ResultAudiobook(requested = ResultRequested("declined", byMe = false)))),
        )
    }

    // My requests

    @Test
    fun anAvailableAudiobookOpensTheAudiobook() {
        val available = ReaderRequest(id = 1, medium = "audiobook", status = "available", audiobookId = 12, novelId = 3)
        assertEquals(OpenTarget.Audiobook(12), RequestFormats.openTarget(available))
        assertEquals("Listen", RequestFormats.openLabel(OpenTarget.Audiobook(12)))
        // No audiobook named: the book.
        assertEquals(OpenTarget.Novel(3), RequestFormats.openTarget(available.copy(audiobookId = null)))
        assertNull(RequestFormats.openTarget(available.copy(audiobookId = null, novelId = null)))
        // Not yet available: nothing to open (the matched book isn't the audiobook).
        assertNull(RequestFormats.openTarget(available.copy(status = "approved")))
        assertNull(RequestFormats.openTarget(available.copy(status = "pending")))
        // Other requests as before.
        val book = ReaderRequest(id = 2, medium = "book", status = "approved", novelId = 5)
        assertEquals(OpenTarget.Novel(5), RequestFormats.openTarget(book))
        assertEquals("Open", RequestFormats.openLabel(OpenTarget.Novel(5)))
        assertNull(RequestFormats.openTarget(book.copy(status = "pending")))
    }

    // Notifications

    @Test
    fun feedItemsDecodeTheAudiobookId() {
        val feed = NovarrJson.decodeFromString(
            NotificationFeed.serializer(),
            """{"cursor":"c","items":[
                {"id":1,"kind":"request_available","request_id":5,"novel_id":3,"audiobook_id":12},
                {"id":2,"kind":"request_available","request_id":6,"novel_id":4,"audiobook_id":null},
                {"id":3,"kind":"request_approved","request_id":7}
            ]}""",
        )
        assertEquals(listOf(12, null, null), feed.items.map { it.audiobookId })
        assertEquals(listOf(3, 4, null), feed.items.map { it.novelId })
    }

    @Test
    fun aNotificationAboutAnAudiobookOpensIt() {
        val ready = FeedItem(id = 1, kind = RequestFeed.KIND_AVAILABLE, novelId = 3, audiobookId = 12)
        assertEquals(RequestFeed.Target(Requests.Section.MINE, audiobookId = 12), RequestFeed.target(ready))
        // No audiobook named (an older server, or a book request): as before, the series.
        assertEquals(RequestFeed.Target(Requests.Section.MINE, 3), RequestFeed.target(ready.copy(audiobookId = null)))
        assertEquals(RequestFeed.Target(Requests.Section.MINE), RequestFeed.target(ready.copy(audiobookId = null, novelId = null)))
        // A new request still goes to the review part.
        assertEquals(RequestFeed.Target(Requests.Section.REVIEW), RequestFeed.target(ready.copy(kind = RequestFeed.KIND_NEW)))
        assertEquals(RequestFeed.Target(Requests.Section.MINE), RequestFeed.target(FeedItem(id = 2, kind = RequestFeed.KIND_DECLINED)))
    }

    // Review

    @Test
    fun audiobookRequestsAreNotApprovedFromTheApp() {
        assertFalse(Requests.approvableInApp(ReaderRequest(id = 1, medium = "audiobook")))
        assertFalse(Requests.approvableInApp(ReaderRequest(id = 1, medium = " Audiobook ")))
        assertTrue(Requests.approvableInApp(ReaderRequest(id = 3, medium = "manga")))
        assertEquals("Added when its audiobook arrives: find it from Manage audiobooks on the web.", Requests.AUDIOBOOK_REVIEW_NOTE)
    }

    @Test
    fun bookRequestsAreSettledOnTheWebsite() {
        // The API refuses approve for a book without a novel_id (422 review_upload): its review page does it.
        val upload = ReaderRequest(id = 13, medium = "book", reviewUrl = "http://10.0.2.2:8150/books/review/13")
        val wanted = upload.copy(id = 4, wanted = true, reviewUrl = "http://10.0.2.2:8150/books/review/4")
        assertFalse(Requests.approvableInApp(upload))
        assertFalse(Requests.approvableInApp(wanted))
        assertEquals(Requests.ReviewWay.UPLOAD_ON_WEBSITE, Requests.reviewWay(upload))
        assertEquals(Requests.ReviewWay.WANTED_BOOK_ON_WEBSITE, Requests.reviewWay(wanted))
        assertEquals("Uploaded files are checked on the website.", Requests.reviewNote(upload))
        assertEquals(Requests.WANTED_BOOK_REVIEW_NOTE, Requests.reviewNote(wanted))
        assertEquals("http://10.0.2.2:8150/books/review/13", Requests.websiteReviewUrl(upload))
        // Novels, manga and comics are approved here: no note, no website button.
        val novel = ReaderRequest(id = 1, medium = "novel", reviewUrl = "http://x/books/review/1")
        assertEquals(Requests.ReviewWay.IN_APP, Requests.reviewWay(novel))
        assertNull(Requests.reviewNote(novel))
        assertNull(Requests.websiteReviewUrl(novel))
        assertTrue(Requests.approvableInApp(ReaderRequest(id = 2, medium = "comic")))
        // An audiobook request opens its search on Manage audiobooks.
        val audiobook = ReaderRequest(id = 5, medium = "audiobook", wanted = true, reviewUrl = "http://h/audiobooks/manage?request=5")
        assertEquals(Requests.ReviewWay.AUDIOBOOK, Requests.reviewWay(audiobook))
        assertEquals("http://h/audiobooks/manage?request=5", Requests.websiteReviewUrl(audiobook))
        // No page (an older server) or not a web address: no button.
        assertNull(Requests.websiteReviewUrl(upload.copy(reviewUrl = null)))
        assertNull(Requests.websiteReviewUrl(upload.copy(reviewUrl = "/books/review/13")))
        assertNull(Requests.websiteReviewUrl(upload.copy(reviewUrl = "javascript:alert(1)")))
    }

    @Test
    fun theReviewPageAddressIsRead() {
        val page = NovarrJson.decodeFromString(
            RequestsPage.serializer(),
            """{"requests":[{"id":13,"medium":"book","review_url":"http://h/books/review/13"},{"id":1,"medium":"novel","review_url":null},{"id":2}]}""",
        )
        assertEquals(listOf("http://h/books/review/13", null, null), page.requests.map { it.reviewUrl })
        assertTrue(page.requests[0].isBook)
    }

    @Test
    fun aDisabledApproveSaysWhy() {
        fun why(online: Boolean = true, busy: Boolean = false, needsUrl: Boolean = false, url: String = "", selected: Int? = 0) =
            Requests.approveBlockedReason(online, busy, needsUrl, url, selected)
        assertNull(why())
        assertNull(why(needsUrl = true, url = "https://example.org/s/1"))
        assertEquals("You're offline.", why(online = false))
        assertEquals("You're offline.", why(online = false, needsUrl = true))
        assertEquals("Paste the series page to approve.", why(needsUrl = true))
        assertEquals("Paste the series page to approve.", why(needsUrl = true, url = "  "))
        assertEquals("Choose one of the results to approve.", why(selected = null))
        // Busy: the spinner shows, no line.
        assertNull(why(busy = true, online = false))
    }

    private fun result(
        key: String = "k",
        medium: String = "book",
        inLibrary: Boolean = false,
        novelId: Int? = null,
        requested: ResultRequested? = null,
        audiobook: ResultAudiobook? = ResultAudiobook(),
    ) = SearchResult(key = key, title = "T", medium = medium, inLibrary = inLibrary, novelId = novelId, requested = requested, audiobook = audiobook)

    private class Server(private val answer: String) : Interceptor {
        val bodies = mutableListOf<String>()

        override fun intercept(chain: Interceptor.Chain): Response {
            val request = chain.request()
            bodies += request.body?.let { body -> Buffer().also { body.writeTo(it) }.readUtf8() }.orEmpty()
            return Response.Builder()
                .request(request)
                .protocol(Protocol.HTTP_1_1)
                .code(201)
                .message("test")
                .body(answer.toResponseBody("application/json".toMediaType()))
                .build()
        }

        val client: OkHttpClient get() = OkHttpClient.Builder().addInterceptor(this).build()
    }
}
