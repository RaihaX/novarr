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
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.BrowseList
import au.com.atomicinsights.novarr.api.BrowsePage
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.domain.AudiobookUploads
import au.com.atomicinsights.novarr.domain.AudiobookUploads.Picked
import au.com.atomicinsights.novarr.domain.AudiobookUploads.Problem
import au.com.atomicinsights.novarr.domain.BookGenres
import au.com.atomicinsights.novarr.playback.AudiobookDownloads
import au.com.atomicinsights.novarr.store.OfflineStore

/** 1.32: the Books shelf by Fiction / Non-fiction and genre; .mp4 audiobook uploads. */
class BookGenresTest {
    private val genresJson = """
        {"shelves":[
            {"id":"fiction","name":"Fiction","all_name":"All fiction","genres":[{"id":"fiction:fantasy","name":"Fantasy"},{"id":"fiction:romance","name":"Romance"},{"bad":1}]},
            {"id":"nonfiction","name":"Non-fiction","genres":[{"id":"nonfiction:history","name":"History"}],"extra":true}
         ],
         "lists":[{"id":"popular","name":"Most read"},{"id":"trending","name":"Reading now"},{"id":"top","name":"Top rated"},{"id":"new","name":"Recent"}]}
    """

    private fun page(json: String) = NovarrJson.decodeFromString(BrowsePage.serializer(), json)

    private val genrePage by lazy {
        page("""{"medium":"book","lists":[{"id":"popular","name":"Most read"}],"list":"popular","genre":"fiction:fantasy","genres":$genresJson,"results":[]}""")
    }

    // Parsing

    @Test
    fun genresParse() {
        val page = genrePage
        assertEquals("fiction:fantasy", page.genre)
        val genres = page.genres!!
        assertTrue(BookGenres.offered(genres))
        assertEquals(listOf("fiction", "nonfiction"), genres.shelves.map { it.id })
        // One bad genre is skipped, the rest kept.
        assertEquals(listOf("fiction:fantasy", "fiction:romance"), genres.shelves[0].genres.map { it.id })
        assertEquals("All fiction", genres.shelves[0].allName)
        assertNull(genres.shelves[1].allName)
        assertEquals(listOf("popular", "trending", "top", "new"), genres.lists.map { it.id })
    }

    @Test
    fun noGenresOnOtherMediaAndOlderServers() {
        val manga = page("""{"medium":"manga","lists":[{"id":"popular"}],"list":"popular","results":[]}""")
        assertNull(manga.genres)
        assertNull(manga.genre)
        assertFalse(BookGenres.offered(manga.genres))
        val allBooks = page("""{"medium":"book","list":"popular","genre":null,"genres":$genresJson,"results":[]}""")
        assertNull(allBooks.genre)
        assertTrue(BookGenres.offered(allBooks.genres))
    }

    @Test
    fun malformedGenresMeanNoControlsAndNoCrash() {
        for (bad in listOf("\"fiction\"", "[1,2]", "42", "null", "{\"shelves\":\"x\"}", "{\"shelves\":[]}", "{\"shelves\":[{\"name\":\"no id\"}]}")) {
            val decoded = page("""{"medium":"book","list":"popular","genre":{"x":1},"genres":$bad,"results":[{"key":"k1","title":"A"}]}""")
            assertFalse(bad, BookGenres.offered(decoded.genres))
            assertNull(decoded.genre)
            assertEquals(1, decoded.results.size)
        }
    }

    @Test
    fun aSavedPageKeepsItsGenres() {
        val again = page(NovarrJson.encodeToString(BrowsePage.serializer(), genrePage))
        assertEquals(genrePage, again)
    }

    // Names, charts and heading

    @Test
    fun namesOfAGenre() {
        val genres = genrePage.genres
        assertEquals("All books", BookGenres.name(genres, null))
        assertEquals("All fiction", BookGenres.name(genres, "fiction"))
        // No all_name: one is made from the shelf's name.
        assertEquals("All non-fiction", BookGenres.name(genres, "nonfiction"))
        assertEquals("Fantasy", BookGenres.name(genres, "fiction:fantasy"))
        assertEquals("fiction:unknown", BookGenres.name(genres, "fiction:unknown"))
        assertEquals("fiction", BookGenres.shelfOf("fiction:fantasy"))
        assertEquals("nonfiction", BookGenres.shelfOf("nonfiction"))
        assertNull(BookGenres.shelfOf(null))
        assertEquals("fiction", BookGenres.shelf(genres, "fiction:romance")?.id)
        assertNull(BookGenres.shelf(genres, null))
    }

    @Test
    fun chartsAShelfOffersAndTheFallback() {
        val genres = genrePage.genres
        val allBooks = listOf(BrowseList("popular", "Popular this week"), BrowseList("trending", "Trending today"), BrowseList("classics", "Classics"))
        // A genre offers the four charts; all books its own (once known).
        assertEquals(listOf("popular", "trending", "top", "new"), BookGenres.charts("fiction", genres, allBooks).map { it.id })
        assertEquals(allBooks, BookGenres.charts(null, genres, allBooks))
        assertTrue(BookGenres.charts(null, genres, emptyList()).isEmpty())
        // The current chart stays when offered, else the first.
        assertEquals("trending", BookGenres.chart("trending", BookGenres.charts("fiction:fantasy", genres, allBooks)))
        assertEquals("popular", BookGenres.chart("classics", BookGenres.charts("fiction:fantasy", genres, allBooks)))
        assertEquals("popular", BookGenres.chart("top", allBooks))
        assertEquals("popular", BookGenres.chart(null, allBooks))
        // Unknown set: null, the server's first.
        assertNull(BookGenres.chart("top", emptyList()))
    }

    @Test
    fun headingSaysWhatIsShown() {
        val genres = genrePage.genres
        val lists = genres!!.lists
        assertEquals("Fantasy · Most read", BookGenres.heading(genres, "fiction:fantasy", lists, "popular"))
        assertEquals("All fiction · Top rated", BookGenres.heading(genres, "fiction", lists, "top"))
        assertEquals("All books · Popular this week", BookGenres.heading(genres, null, listOf(BrowseList("popular", "Popular this week")), "popular"))
        assertEquals("Fantasy", BookGenres.heading(genres, "fiction:fantasy", emptyList(), null))
    }

    // Offline copy

    @Test
    fun cacheKeyIncludesTheGenre() {
        val all = OfflineStore.Key.requestBrowse("book", "popular").path
        val allExplicit = OfflineStore.Key.requestBrowse("book", "popular", null).path
        val fantasy = OfflineStore.Key.requestBrowse("book", "popular", "fiction:fantasy").path
        val fiction = OfflineStore.Key.requestBrowse("book", "popular", "fiction").path
        // All books keeps its old path (a saved copy from 1.31 still shows).
        assertEquals("requests/browse/book/popular.json", all)
        assertEquals(all, allExplicit)
        assertEquals("requests/browse/book/genre-fiction_fantasy/popular.json", fantasy)
        assertEquals("requests/browse/book/genre-fiction/_first.json", OfflineStore.Key.requestBrowse("book", null, "fiction").path)
        assertNotEquals(all, fantasy)
        assertNotEquals(fiction, fantasy)
        // Nothing in a genre can climb out of the folder.
        assertEquals("requests/browse/book/genre-etcpasswd/popular.json", OfflineStore.Key.requestBrowse("book", "popular", "../etc/passwd").path)
    }

    // Wire

    @Test
    fun browseSendsTheGenreOnlyWhenGiven() = runTest {
        val server = Server("""{"medium":"book","results":[]}""")
        val client = ApiClient("http://host", server.client, token = "tok")
        client.requestBrowse("book", "popular", 2, genre = "fiction:fantasy")
        client.requestBrowse("book", null)
        assertEquals("fiction:fantasy", server.urls[0].substringAfter("?").split("&").first { it.startsWith("genre=") }.substringAfter("=").replace("%3A", ":"))
        assertFalse(server.urls[1].contains("genre="))
    }

    @Test
    fun aShelfRequestCarriesItsGenre() = runTest {
        val server = Server("""{"request":{"id":1,"medium":"book"},"joined":false}""")
        val client = ApiClient("http://host", server.client, token = "tok")
        client.createRequestFromBrowse("book", "popular", 2, "k1", null, genre = "fiction:fantasy")
        client.createRequestFromBrowse("book", "popular", 1, "k2", null)
        val withGenre = NovarrJson.parseToJsonElement(server.bodies[0]).jsonObject
        assertEquals("fiction:fantasy", withGenre["genre"]?.jsonPrimitive?.content)
        assertEquals("popular", withGenre["list"]?.jsonPrimitive?.content)
        assertEquals("2", withGenre["page"]?.jsonPrimitive?.content)
        assertEquals("k1", withGenre["key"]?.jsonPrimitive?.content)
        // All books as before: no `genre`.
        assertFalse(NovarrJson.parseToJsonElement(server.bodies[1]).jsonObject.containsKey("genre"))
    }

    // .mp4 audiobook uploads

    @Test
    fun mp4IsAnAudiobookFile() {
        assertTrue("mp4" in AudiobookUploads.EXTENSIONS)
        assertNull(AudiobookUploads.problem(Picked("Book.mp4", "video/mp4", 100)))
        assertNull(AudiobookUploads.problem(Picked("Book.MP4", "audio/mp4", 100)))
        assertNull(AudiobookUploads.problem(Picked("Book.mp4", "application/octet-stream", 100)))
        // No name: the type tells.
        assertTrue(AudiobookUploads.isAudio(null, "video/mp4"))
        assertTrue(AudiobookUploads.isAudio(null, "audio/mp4"))
        assertTrue(AudiobookUploads.isAudio("", "Video/MP4; codecs=mp4a"))
        assertEquals("Book.mp4", AudiobookUploads.uploadName("Book.mp4", 0, "video/mp4"))
        assertEquals("part-001.mp4", AudiobookUploads.uploadName(null, 0, "video/mp4"))
        assertEquals("mp4", AudiobookDownloads.extension("video/mp4"))
        assertTrue(AudiobookUploads.message(Problem.NOT_AUDIO).contains(".mp4"))
    }

    @Test
    fun otherTypesAreStillRefused() {
        assertEquals(Problem.NOT_AUDIO, AudiobookUploads.problem(Picked("clip.mov", "video/quicktime", 100)))
        assertEquals(Problem.NOT_AUDIO, AudiobookUploads.problem(Picked("clip.mkv", "video/mp4", 100)))
        assertEquals(Problem.NOT_AUDIO, AudiobookUploads.problem(Picked("book.wav", "audio/wav", 100)))
        assertFalse(AudiobookUploads.isAudio(null, "video/webm"))
        assertFalse(AudiobookUploads.isAudio(null, "video/*"))
        assertFalse(AudiobookUploads.isAudio(null, "application/octet-stream"))
        assertFalse(AudiobookUploads.isAudio(null, null))
        assertFalse(AudiobookUploads.isAudioType("video/quicktime"))
        assertTrue(AudiobookUploads.isAudioType("video/mp4"))
    }

    private class Server(private val answer: String) : Interceptor {
        val bodies = mutableListOf<String>()
        val urls = mutableListOf<String>()

        override fun intercept(chain: Interceptor.Chain): Response {
            val request = chain.request()
            urls += request.url.toString()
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
