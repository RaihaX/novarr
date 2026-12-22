package au.com.atomicinsights.novarr

import java.io.File
import kotlinx.coroutines.test.runTest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AudiobookDetail
import au.com.atomicinsights.novarr.api.AudiobookEnvelope
import au.com.atomicinsights.novarr.api.BookSeriesDetail
import au.com.atomicinsights.novarr.api.BookSeriesEnvelope
import au.com.atomicinsights.novarr.api.CatalogueLink
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelDetail
import au.com.atomicinsights.novarr.api.NovelEnvelope
import au.com.atomicinsights.novarr.api.RequestEnvelope
import au.com.atomicinsights.novarr.api.RequestsPage
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.CatalogueLinks
import au.com.atomicinsights.novarr.store.OfflineStore

/** 1.41: the "Details" links (`catalogue_links`) of requests, titles, audiobooks and book series. */
class CatalogueLinksTest {
    private val comicVine = CatalogueLink("Comic Vine", "https://comicvine.gamespot.com/volume/4050-53430/", exact = true)
    private val search = CatalogueLink("Search MangaUpdates", "https://www.mangaupdates.com/site/search/result?search=Berserk")

    /** Good, bad (not an object, no url, null label, a list), good without `exact`. */
    private val mixed = """[
        {"catalogue":"comicvine","label":"Comic Vine","url":"https://comicvine.gamespot.com/volume/4050-53430/","exact":true,"kind":"catalogue"},
        "nonsense", null, {"label":"No address"}, {"label":null,"url":"https://x.test/"}, [1],
        {"catalogue":"mangaupdates","label":"Search MangaUpdates","url":"https://www.mangaupdates.com/site/search/result?search=Berserk","kind":"catalogue"}
    ]"""

    /** `catalogue_links` as sent, and what each must read as; the first is an older server. */
    private val cases: List<Pair<String?, List<CatalogueLink>>> = listOf(
        null to emptyList(),
        "null" to emptyList(),
        "\"text\"" to emptyList(),
        "{\"label\":\"x\"}" to emptyList(),
        "5" to emptyList(),
        "[]" to emptyList(),
        mixed to listOf(comicVine, search),
    )

    private fun field(links: String?) = if (links == null) "" else ""","catalogue_links":$links"""

    // Decoding

    @Test
    fun aRequestReadsItsLinksAndNeverFailsOnThem() {
        cases.forEach { (sent, expected) ->
            val json = """{"id":5,"title":"Berserk","medium":"manga"${field(sent)}}"""
            val request = NovarrJson.decodeFromString(RequestEnvelope.serializer(), """{"request":$json}""").request
            assertEquals("Berserk", request.title)
            assertEquals("$sent", expected, request.catalogueLinks)
            // The list drops rows that fail: this one must be there.
            val page = NovarrJson.decodeFromString(RequestsPage.serializer(), """{"requests":[$json]}""")
            assertEquals("$sent", expected, page.requests.single().catalogueLinks)
        }
    }

    @Test
    fun aNovelDetailReadsItsLinksAndKeepsItsOtherExtras() {
        cases.forEach { (sent, expected) ->
            val json = """{"novel":{"id":7,"name":"N","description":"About"${field(sent)}}}"""
            val detail = NovarrJson.decodeFromString(NovelEnvelope.serializer(), json).novel
            assertEquals(7, detail.summary.id)
            assertEquals("About", detail.description)
            assertEquals("$sent", expected, detail.extras.catalogueLinks)
            assertEquals(detail, NovarrJson.decodeFromString(NovelDetail.serializer(), NovarrJson.encodeToString(NovelDetail.serializer(), detail)))
        }
    }

    @Test
    fun anAudiobookDetailReadsItsLinksAndKeepsItsParts() {
        cases.forEach { (sent, expected) ->
            val json = """{"audiobook":{"id":12,"title":"The Book","parts":[{"index":0,"url":"https://h/p"}]${field(sent)}}}"""
            val detail = NovarrJson.decodeFromString(AudiobookEnvelope.serializer(), json).audiobook
            assertEquals(1, detail.parts.size)
            assertEquals("$sent", expected, detail.extras.catalogueLinks)
            assertEquals(detail, NovarrJson.decodeFromString(AudiobookDetail.serializer(), NovarrJson.encodeToString(AudiobookDetail.serializer(), detail)))
        }
    }

    @Test
    fun aBookSeriesReadsItsLinksAndHandsThemToItsPage() {
        cases.forEach { (sent, expected) ->
            val json = """{"series":{"name":"Skyward","entries":[{"title":"Starsight"}]${field(sent)}}}"""
            val detail = NovarrJson.decodeFromString(BookSeriesEnvelope.serializer(), json).series
            assertEquals(1, detail.entries.size)
            assertEquals("$sent", expected, detail.catalogueLinks)
            assertEquals("$sent", expected, BookSeries.page(detail, "Skyward").catalogueLinks)
            assertEquals(detail, NovarrJson.decodeFromString(BookSeriesDetail.serializer(), NovarrJson.encodeToString(BookSeriesDetail.serializer(), detail)))
        }
        assertEquals(emptyList<CatalogueLink>(), BookSeries.localPage("Skyward", emptyList(), emptyList()).catalogueLinks)
    }

    @Test
    fun exactIsTrueOnlyWhenSentAsTrue() {
        fun exact(sent: String) = NovarrJson.decodeFromString(
            RequestEnvelope.serializer(),
            """{"request":{"id":1,"catalogue_links":[{"label":"L","url":"https://x.test/","exact":$sent}]}}""",
        ).request.catalogueLinks.single().exact
        assertTrue(exact("true"))
        listOf("false", "null", "1", "\"true\"", "\"yes\"", "{}", "[]").forEach { assertFalse(it, exact(it)) }
    }

    /** Copies saved by 1.40 have no such key: they still load, without links. */
    @Test
    fun copiesSavedByTheVersionBeforeStillLoad() = runTest {
        val root = File.createTempFile("novarr", "").apply { delete(); mkdirs() }
        try {
            fun put(path: String, json: String) = File(root, path).apply { parentFile?.mkdirs() }.writeText(json)
            put(OfflineStore.Key.novel(7).path, """{"id":7,"name":"N","description":"About"}""")
            put(OfflineStore.Key.audiobook(12).path, """{"id":12,"title":"The Book","parts":[{"index":0,"url":"u"}]}""")
            put(OfflineStore.Key.bookSeries("Skyward").path, """{"name":"Skyward","entries":[{"title":"Starsight"}]}""")
            val store = OfflineStore(root)
            val novel = store.load(OfflineStore.Key.novel(7))!!
            assertEquals("About", novel.description)
            assertTrue(novel.extras.catalogueLinks.isEmpty())
            val audiobook = store.load(OfflineStore.Key.audiobook(12))!!
            assertEquals(1, audiobook.parts.size)
            assertTrue(audiobook.extras.catalogueLinks.isEmpty())
            val series = store.load(OfflineStore.Key.bookSeries("Skyward"))!!
            assertEquals(1, series.entries.size)
            assertTrue(series.catalogueLinks.isEmpty())
        } finally {
            root.deleteRecursively()
        }
    }

    // What is shown

    @Test
    fun linksKeepTheServersOrderAndLabels() {
        assertEquals(listOf(search, comicVine), CatalogueLinks.shown(listOf(search, comicVine)))
        assertEquals("Search MangaUpdates", CatalogueLinks.shown(listOf(search)).single().label)
        assertFalse(CatalogueLinks.shown(listOf(search)).single().exact)
        assertEquals(emptyList<CatalogueLink>(), CatalogueLinks.shown(emptyList()))
    }

    @Test
    fun aBlankLabelIsDropped() {
        assertEquals(listOf(comicVine), CatalogueLinks.shown(listOf(comicVine.copy(label = ""), comicVine.copy(label = " \t"), comicVine)))
    }

    @Test
    fun onlyAbsoluteWebAddressesAreShown() {
        fun shows(url: String) = CatalogueLinks.shown(listOf(CatalogueLink("L", url))).isNotEmpty()
        listOf(
            "https://x.test/a", "http://x.test", "HTTPS://X.test/a", "HtTp://x.test/", "https://x.test:8443/a?q=a b&r=[1]|2#top", "https://x.test/ベルセルク",
        ).forEach { assertTrue(it, shows(it)) }
        listOf(
            "", " ", "/book/x", "book/x", "//x.test/a", "x.test/a", "javascript:alert(1)", "file:///etc/hosts", "intent://x.test/#Intent;end",
            "novarr://open", "ftp://x.test/", "https:", "https://", "https:///a", "http:x.test", "https://?q=1", "https://#a", "https://:80/",
        ).forEach { assertFalse(it, shows(it)) }
    }

    @Test
    fun atMostFourAreShownCountedAfterTheBadOnes() {
        val good = (1..6).map { CatalogueLink("L$it", "https://x.test/$it") }
        val shown = CatalogueLinks.shown(listOf(CatalogueLink("Bad", "javascript:x")) + good)
        assertEquals(4, CatalogueLinks.MAX_CATALOGUE_LINKS)
        assertEquals(listOf("L1", "L2", "L3", "L4"), shown.map { it.label })
    }

    @Test
    fun talkBackHearsWhereALinkOpens() {
        assertEquals("Comic Vine, opens in your browser", CatalogueLinks.spoken(comicVine))
    }
}
