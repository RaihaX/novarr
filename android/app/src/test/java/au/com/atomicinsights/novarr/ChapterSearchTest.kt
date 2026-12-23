package au.com.atomicinsights.novarr

import androidx.compose.ui.text.font.FontWeight
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ChapterHit
import au.com.atomicinsights.novarr.api.ChapterHitsPage
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.api.DeviceIdentity
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.api.ServerMeta
import au.com.atomicinsights.novarr.api.TextMatch
import au.com.atomicinsights.novarr.domain.ChapterSearch
import au.com.atomicinsights.novarr.domain.ChapterSearch.State
import au.com.atomicinsights.novarr.domain.ChapterSearch.View
import au.com.atomicinsights.novarr.domain.Highlights
import au.com.atomicinsights.novarr.domain.Highlights.Span
import au.com.atomicinsights.novarr.ui.search.excerptText
import au.com.atomicinsights.novarr.ui.search.readerRoute

class ChapterSearchTest {
    /** The example of the server's contract. */
    private val answer = """
        {"query":"dragon","page":1,"has_more":false,"results":[{
          "chapter":{"novel_id":1,"id":1,"chapter":12,"book":0,"label":"Chapter 12: 🐉 Épée","downloaded":true,"read":true,
            "read_progress":40,"note":false,"state":"downloaded","reason":null,"downloaded_at":"2026-12-22T05:24:56Z","word_count":55,"page_count":null},
          "novel":{"id":1,"name":"The Lantern Road","author":"Someone","medium":"novel","cover_url":null},
          "excerpt":"… go here.Filler words go here.🐉 Lin drew his épée & the dragon sang; a second dragon woke. …",
          "matches":[{"start":58,"length":6},{"start":80,"length":6}]}]}
    """.trimIndent()

    private fun hit(id: Int, excerpt: String = "", vararg matches: TextMatch, medium: String = "novel") =
        ChapterHit(ChapterListItem(id), NovelSummary(7, medium = medium), excerpt, matches.toList())

    private fun page(vararg ids: Int, more: Boolean = false) = ChapterHitsPage(hasMore = more, results = ids.map { hit(it) })

    private fun bold(hit: ChapterHit) = ChapterSearch.boldRanges(hit).map { hit.excerpt.substring(it) }

    // The contract

    @Test
    fun decodesTheContractsExample() {
        val page = NovarrJson.decodeFromString(ChapterHitsPage.serializer(), answer)
        assertEquals("dragon", page.query)
        assertFalse(page.hasMore)
        val hit = page.results.single()
        assertEquals("Chapter 12: 🐉 Épée", hit.chapter.label)
        assertEquals(12.0, hit.chapter.chapter)
        assertTrue(hit.chapter.read)
        assertEquals("The Lantern Road", hit.novel.name)
        assertNull(hit.novel.coverUrl)
        // UTF-16 units: the emoji before the matches counts as two.
        assertEquals(listOf("dragon", "dragon"), bold(hit))
    }

    @Test
    fun metaOffersItOnlyWhenItSaysSo() {
        fun meta(extra: String) = NovarrJson.decodeFromString(ServerMeta.serializer(), """{"app":"novarr","api_version":1$extra}""")
        assertTrue(meta(""","search":true""").search)
        assertFalse(meta("").search)
    }

    @Test
    fun theRequestCarriesTheQueryTheSeriesAndThePage() = runTest {
        val server = FakeServer { 200 to answer }
        val client = ApiClient("http://host", server.client, DeviceIdentity("a_TESTDEVICE123", "Pixel 8"), token = "t")
        client.searchChapters(" épée & co ", novelId = 5, page = 2)
        client.searchChapters("dragon")
        val (inSeries, everywhere) = server.requests.map { it.url }
        assertEquals("/api/v1/search", inSeries.encodedPath)
        assertEquals("épée & co", inSeries.queryParameter("q"))
        assertEquals("5", inSeries.queryParameter("novel_id"))
        assertEquals("2", inSeries.queryParameter("page"))
        assertNull(everywhere.queryParameter("novel_id"))
        assertEquals("1", everywhere.queryParameter("page"))
        assertEquals("Bearer t", server.requests.first().header("Authorization"))
    }

    @Test
    fun aRefusalReadsAsTheServerPutIt() = runTest {
        val tooLong = "The search may not be greater than 200 characters."
        val server = FakeServer { 422 to """{"message":"$tooLong","errors":{"q":["$tooLong"]}}""" }
        try {
            ApiClient("http://host", server.client, DeviceIdentity("a_TESTDEVICE123", "Pixel 8"), token = "t").searchChapters("x".repeat(201))
            fail("refused")
        } catch (e: ApiError) {
            assertEquals(tooLong, ChapterSearch.message(e))
        }
        assertEquals("Wait.", ChapterSearch.message(ApiError.Http(429, "Wait.")))
        // Anything else: the app's usual text.
        val broken = ApiError.Http(500, "Server Error")
        assertEquals(broken.userMessage, ChapterSearch.message(broken))
        assertEquals(ApiError.TimedOut.userMessage, ChapterSearch.message(ApiError.TimedOut))
        assertEquals(ApiError.Http(422, " ").userMessage, ChapterSearch.message(ApiError.Http(422, " ")))
    }

    // Two characters

    @Test
    fun twoCharactersAfterTrimming() {
        listOf("", " ", "x", "  x ", "🐉").forEach { assertTrue("“$it”", ChapterSearch.isTooShort(it)) }
        listOf("ab", " ab ", "龍王", "🐉🐉").forEach { assertFalse("“$it”", ChapterSearch.isTooShort(it)) }
    }

    // Pages

    @Test
    fun pagesAddUpWithoutRepeats() {
        var state = State("dragon").asking()
        assertNull("the first page is on its way", state.nextPage)
        state = state.received(page(1, 2, more = true))
        assertEquals(2, state.nextPage)
        state = state.asking()
        assertNull("one at a time", state.nextPage)
        // A chapter that moved to the next page meanwhile is not listed twice.
        state = state.received(page(2, 3))
        assertEquals(listOf(1, 2, 3), state.results.map { it.chapter.id })
        assertNull("that was the last page", state.nextPage)
    }

    @Test
    fun aFailedPageKeepsTheResultsAndWaitsForTryAgain() {
        val failed = State("dragon").received(page(1, more = true)).asking().failed("Too many requests.")
        assertNull("not asked for again by scrolling", failed.nextPage)
        assertEquals(View.Results(failed.results, false, "Too many requests."), ChapterSearch.view(failed, "dragon", offline = false))
        val again = failed.asking().received(page(2))
        assertEquals(2, again.page)
        assertEquals(listOf(1, 2), again.results.map { it.chapter.id })
        assertNull(again.error)
    }

    @Test
    fun neverPastTheServersLastPage() {
        assertEquals(1000, State("a b", page = 999, hasMore = true).nextPage)
        assertNull(State("a b", page = 1000, hasMore = true).nextPage)
    }

    // What is shown

    @Test
    fun theLineShownInsteadOfResults() {
        fun note(state: State, typed: String, offline: Boolean = false) = ChapterSearch.view(state, typed, offline) as View.Note
        val none = State("dragon").received(page())
        assertEquals("Type at least 2 characters.", note(State(), "x").text)
        assertEquals(ChapterSearch.PROMPT, note(State(), "dragon").text)
        assertEquals(ChapterSearch.SEARCHING, note(State("dragon").asking(), " dragon ").text)
        assertEquals(View.Note("No chapters mention “dragon”."), note(none, "dragon"))
        assertEquals(View.Note("Broken", retry = true), note(State("dragon").asking().failed("Broken"), "dragon"))
        assertEquals("Searching in chapters needs your server.", note(State(), "dragon", offline = true).text)
        assertEquals("Searching in chapters needs your server.", note(State(), "x", offline = true).text)
        // Typing on: the old answer is not the answer to this.
        assertEquals(ChapterSearch.PROMPT, note(none, "dragons").text)
        assertEquals(ChapterSearch.PROMPT, note(State("dragon").received(page(1)), "dragons").text)
    }

    @Test
    fun resultsAlreadyHereStayOffline() {
        val found = State("dragon").received(page(1))
        assertEquals(View.Results(found.results, false, null), ChapterSearch.view(found, "dragon", offline = true))
    }

    // Bold

    @Test
    fun rangesOutsideTheTextAreIgnored() {
        val text = "a dragon"
        assertEquals(
            listOf("dragon"),
            bold(hit(1, text, TextMatch(-1, 3), TextMatch(2, 6), TextMatch(2, 7), TextMatch(8, 1), TextMatch(3, 0), TextMatch(3, -2), TextMatch(1, Int.MAX_VALUE))),
        )
        assertEquals(emptyList<String>(), bold(hit(1, "", TextMatch(0, 1))))
    }

    @Test
    fun neverHalfASurrogatePair() {
        val text = "a🐉b" // 🐉 is 1..2
        assertEquals(listOf("🐉"), bold(hit(1, text, TextMatch(1, 2))))
        assertEquals(listOf("🐉"), bold(hit(1, text, TextMatch(1, 1))))
        assertEquals(listOf("🐉b"), bold(hit(1, text, TextMatch(2, 2))))
    }

    @Test
    fun theExcerptIsTheTextWithItsMatchesBold() {
        val text = excerptText(hit(1, "the dragon & the dragon", TextMatch(4, 6), TextMatch(17, 6), TextMatch(20, 9)))
        assertEquals("the dragon & the dragon", text.text)
        assertEquals(listOf(4 to 10, 17 to 23), text.spanStyles.map { it.start to it.end })
        assertTrue(text.spanStyles.all { it.item.fontWeight == FontWeight.Bold })
    }

    // Opening a result

    @Test
    fun opensAtTheFirstMatch() {
        val hit = NovarrJson.decodeFromString(ChapterHitsPage.serializer(), answer).results.single()
        val route = readerRoute(hit)
        assertEquals("dragon sang; a second dragon woke.", route.lookupExcerpt)
        assertEquals("dragon", route.lookupMatch)
        assertFalse(route.manga)
        assertFalse(route.offerLatest)
    }

    @Test
    fun withoutAMatchInTheTextTheChapterOpensAsUsual() {
        val title = readerRoute(hit(3, "The first lines of the chapter …"))
        assertEquals("", title.lookupExcerpt)
        assertTrue(title.offerLatest)
        assertTrue(readerRoute(hit(3, medium = "manga")).manga)
    }

    @Test
    fun thePassageIsFoundAcrossParagraphsTheExcerptRunsTogether() {
        val chapter = Highlights.Index(listOf("A dragon slept.", "They saw the dragon.", "It woke, and  they ran."))
        // The first "dragon" is not the one of the result.
        assertEquals(Span(1, 13, 20), chapter.locatePassage("dragon.It woke, and they", "dragon")!!.first())
        assertEquals(Span(2, 0, 18), chapter.locatePassage("dragon.It woke, and they", "dragon")!![1])
        // Text that differs further on: the matched words, wherever they come first.
        assertEquals(listOf(Span(0, 2, 8)), chapter.locatePassage("dragon. Something else", "dragon"))
        assertNull(chapter.locatePassage("wyvern", "wyvern"))
        // A highlight is still matched as before.
        assertNull(chapter.locate("dragon.It woke"))
    }
}
