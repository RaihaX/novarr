package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AudiobookProgress
import au.com.atomicinsights.novarr.api.AudiobookSummary
import au.com.atomicinsights.novarr.api.BookSeriesEnvelope
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.BookSeries.Tile
import au.com.atomicinsights.novarr.store.OfflineStore

/** 1.27: books and audiobooks grouped by book series, and the series page. */
class BookSeriesTest {
    private fun book(id: Int, name: String, series: String? = null, index: Double? = null) =
        NovelSummary(id = id, name = name, medium = "book", series = series, seriesIndex = index)

    /** The tiles as text: "5" for a single, "[Skyward: 2,1,3]" for a group. */
    private fun shape(tiles: List<Tile<NovelSummary>>): List<String> = tiles.map { tile ->
        when (tile) {
            is Tile.Single -> tile.item.id.toString()
            is Tile.Group -> "[${tile.name}: ${tile.items.joinToString(",") { it.id.toString() }}]"
        }
    }

    // Grouping

    @Test
    fun aSeriesIsOneTileWhereItsFirstMemberWas() {
        val list = listOf(
            book(1, "Elantris"),
            book(2, "Starsight", "Skyward", 2.0),
            book(3, "Dune"),
            book(4, "Skyward", "Skyward", 1.0),
            book(5, "Cytonic", "Skyward", 3.0),
            book(6, "Emma"),
        )
        assertEquals(listOf("1", "[Skyward: 4,2,5]", "3", "6"), shape(BookSeries.books(list)))
    }

    @Test
    fun namesAreComparedIgnoringCaseAndSpacing() {
        val list = listOf(
            book(1, "The Final Empire", "  Mistborn ", 1.0),
            book(2, "The Well of Ascension", "MISTBORN", 2.0),
            book(3, "Words of Radiance", "The  Stormlight\tArchive", 2.0),
            book(4, "The Way of Kings", "the stormlight archive", 1.0),
        )
        // The name shown is the first listed member's, tidied.
        assertEquals(listOf("[Mistborn: 1,2]", "[The Stormlight Archive: 4,3]"), shape(BookSeries.books(list)))
        assertEquals("mistborn", BookSeries.key(" Mistborn "))
        assertEquals("the stormlight archive", BookSeries.key("The  Stormlight\tArchive"))
        assertNull(BookSeries.key("   "))
        assertNull(BookSeries.key(null))
    }

    @Test
    fun aSeriesWithOneListedBookStaysASingle() {
        val list = listOf(book(1, "Skyward", "Skyward", 1.0), book(2, "Dune", "Dune", 1.0), book(3, "Emma"), book(4, "Blank", "  "))
        assertEquals(listOf("1", "2", "3", "4"), shape(BookSeries.books(list)))
        assertTrue(BookSeries.books(emptyList()).isEmpty())
    }

    @Test
    fun membersWithoutANumberGoLastThenByTitle() {
        val list = listOf(
            book(1, "Zeta novella", "Cosmere"),
            book(2, "Second", "Cosmere", 2.0),
            book(3, "alpha novella", "Cosmere"),
            book(4, "Half", "Cosmere", 1.5),
            book(5, "First", "Cosmere", 1.0),
            book(6, "Also second", "Cosmere", 2.0),
        )
        // 1, 1.5, then the two 2s by title, then the unnumbered by title (case ignored).
        assertEquals(listOf("[Cosmere: 5,4,6,2,3,1]"), shape(BookSeries.books(list)))
    }

    @Test
    fun audiobooksGroupByTheirSeriesAndTextualNumber() {
        fun audio(id: Int, title: String, series: String?, index: String?) = AudiobookSummary(id = id, title = title, series = series, seriesIndex = index)
        val list = listOf(audio(1, "Starsight", "Skyward", "2"), audio(2, "Alone", null, null), audio(3, "Skyward", "skyward", "1"), audio(4, "Odd", "Skyward", "two"))
        val tiles = BookSeries.audiobooks(list)
        assertEquals(2, tiles.size)
        val group = tiles[0] as Tile.Group
        assertEquals(listOf(3, 1, 4), group.items.map { it.id })
        assertEquals(2, (tiles[1] as Tile.Single).item.id)
    }

    // Tile progress

    @Test
    fun readProgressIsTheBooksAverageAndHiddenWhenNothingOrEverythingIsRead() {
        val unread = book(1, "A")
        val half = NovelSummary(id = 2, name = "B", chaptersRead = 5, readPercent = 50)
        val done = NovelSummary(id = 3, name = "C", finished = true, readPercent = 100, chaptersRead = 9)
        assertNull(BookSeries.readProgress(listOf(unread, book(4, "D"))))
        assertNull(BookSeries.readProgress(listOf(done, done.copy(id = 5))))
        assertEquals(0.5f, BookSeries.readProgress(listOf(unread, half, done))!!, 0.001f)
    }

    @Test
    fun listenProgressIsTimeHeardOverTotalLength() {
        val heard = AudiobookSummary(id = 1, durationMs = 3_000, progress = AudiobookProgress(positionMs = 1_000))
        val finished = AudiobookSummary(id = 2, durationMs = 1_000, progress = AudiobookProgress(finished = true))
        val fresh = AudiobookSummary(id = 3, durationMs = 4_000)
        assertEquals(0.25f, BookSeries.listenProgress(listOf(heard, finished, fresh))!!, 0.001f)
        assertNull(BookSeries.listenProgress(listOf(fresh)))
        assertNull(BookSeries.listenProgress(listOf(finished)))
    }

    // Position

    @Test
    fun positionsDropAWholeNumbersPointZero() {
        assertEquals("1", BookSeries.position(1.0))
        assertEquals("2.1", BookSeries.position(2.1))
        assertEquals("0.5", BookSeries.position(0.5))
        assertEquals("10", BookSeries.position(10.0))
        assertEquals("2.25", BookSeries.position(2.25))
        assertEquals("0", BookSeries.position(0.0))
        assertNull(BookSeries.position(null))
        assertNull(BookSeries.position(Double.NaN))
        assertNull(BookSeries.position(Double.POSITIVE_INFINITY))
        assertEquals("1 book", BookSeries.count(1, "book"))
        assertEquals("4 audiobooks", BookSeries.count(4, "audiobook"))
    }

    // GET /series

    private val full = """
        {"series": {
          "name": "Skyward", "author": "Brandon Sanderson", "description": "A girl and her starship.", "books_count": 4, "completed": true,
          "in_library": 3, "source": "hardcover", "url": "https://hardcover.app/series/skyward-brandon-sanderson",
          "entries": [
            {"position": 1.0, "title": "Skyward", "author": "Brandon Sanderson", "year": 2018, "cover_url": "https://c/1.jpg",
             "in_library": true,
             "novel": {"id": 11, "name": "Skyward", "medium": "book", "series": "Skyward", "series_index": 1.0, "read_percent": 40},
             "audiobooks": [{"id": 21, "title": "Skyward", "duration_ms": 50000, "series": "Skyward", "series_index": "1"}],
             "request_query": null},
            {"position": 2.0, "title": "Starsight", "author": "Brandon Sanderson", "year": 2019, "cover_url": "https://c/2.jpg",
             "in_library": false, "novel": null, "audiobooks": [], "request_query": "Starsight Brandon Sanderson"},
            {"position": 2.1, "title": "Sunreach", "author": "Brandon Sanderson and Janci Patterson", "year": 2021, "cover_url": null,
             "in_library": true, "novel": null,
             "audiobooks": [{"id": 23, "title": "Sunreach", "cover_url": "https://a/23.jpg"}], "request_query": null}
          ] } }
    """.trimIndent()

    @Test
    fun decodesTheWholeSeries() {
        val detail = NovarrJson.decodeFromString(BookSeriesEnvelope.serializer(), full).series
        assertEquals("Skyward", detail.name)
        assertEquals(4, detail.booksCount)
        assertEquals(true, detail.completed)
        assertEquals(3, detail.inLibrary)
        assertEquals("hardcover", detail.source)
        assertEquals(3, detail.entries.size)
        assertEquals(11, detail.entries[0].novel?.id)
        assertEquals("Skyward", detail.entries[0].novel?.series)
        assertEquals(1.0, detail.entries[0].novel?.seriesIndex)
        assertEquals(listOf(21), detail.entries[0].audiobooks.map { it.id })
        assertEquals("Starsight Brandon Sanderson", detail.entries[1].requestQuery)
        assertFalse(detail.entries[1].inLibrary)

        val page = BookSeries.page(detail, "skyward")
        assertEquals("Skyward", page.name)
        assertEquals("Brandon Sanderson", page.author)
        assertEquals("A girl and her starship.", page.description)
        assertEquals(listOf("1", "2", "2.1"), page.rows.map { BookSeries.position(it.position) })
        val (first, missing, audioOnly) = page.rows
        assertEquals(11, first.novelId)
        assertEquals(listOf(BookSeries.Listen(21, "Skyward")), first.audiobooks)
        assertNull(first.requestQuery)
        assertFalse(missing.inLibrary)
        assertEquals("Starsight Brandon Sanderson", missing.requestQuery)
        assertEquals(2019, missing.year)
        // An audiobook-only entry: no book to open, the audiobook instead; its cover from the audiobook.
        assertNull(audioOnly.novelId)
        assertTrue(audioOnly.inLibrary)
        assertEquals(listOf(23), audioOnly.audiobooks.map { it.audiobookId })
        assertEquals("https://a/23.jpg", audioOnly.coverUrl)
        // The co-written book names its authors; the others don't repeat the series'.
        assertFalse(BookSeries.showsAuthor(first, page.author))
        assertTrue(BookSeries.showsAuthor(audioOnly, page.author))
    }

    @Test
    fun everythingMayBeNullOrMissing() {
        val detail = NovarrJson.decodeFromString(
            BookSeriesEnvelope.serializer(),
            """{"series": {"name": null, "author": null, "description": null, "books_count": null, "completed": null,
               "in_library": null, "source": null, "url": null,
               "entries": [{"position": null, "title": null, "author": null, "year": null, "cover_url": null,
                            "in_library": null, "novel": null, "audiobooks": null, "request_query": null}, {}]}}""",
        ).series
        assertNull(detail.name)
        assertNull(detail.booksCount)
        assertNull(detail.completed)
        assertNull(detail.inLibrary)
        assertEquals(2, detail.entries.size)
        assertTrue(detail.entries.all { it.position == null && it.novel == null && it.audiobooks.isEmpty() && !it.inLibrary })

        val page = BookSeries.page(detail, " Skyward ")
        assertEquals("Skyward", page.name)
        assertNull(page.booksCount)
        assertEquals(0, page.inLibrary)
        // A missing entry without the server's query still has something to search for.
        assertEquals("Untitled", page.rows[0].requestQuery)

        val empty = NovarrJson.decodeFromString(BookSeriesEnvelope.serializer(), """{"series": {}}""").series
        assertTrue(empty.entries.isEmpty())
    }

    @Test
    fun unknownAndOddFieldsAreIgnored() {
        val detail = NovarrJson.decodeFromString(
            BookSeriesEnvelope.serializer(),
            """{"series": {"name": "Mistborn", "books_count": "7", "completed": "yes?", "future": {"x": [1]},
               "entries": [
                 {"position": "1.5", "title": "Novella", "year": "2016", "in_library": 1, "shiny": true,
                  "novel": {"id": 5, "name": "Novella", "new_field": 1}, "audiobooks": [{"no_id": true}, {"id": 9}]},
                 "not an entry",
                 {"position": {"n": 2}, "title": "The Well of Ascension", "novel": {"name": "no id"}}
               ]}, "meta": {"anything": 1}}""",
        ).series
        assertEquals("Mistborn", detail.name)
        assertEquals(7, detail.booksCount)
        assertNull(detail.completed)
        assertEquals(2, detail.entries.size)
        assertEquals(1.5, detail.entries[0].position)
        assertEquals(2016, detail.entries[0].year)
        assertTrue(detail.entries[0].inLibrary)
        assertEquals(5, detail.entries[0].novel?.id)
        assertEquals(listOf(9), detail.entries[0].audiobooks.map { it.id })
        // A malformed novel or position reads as none, keeping the entry.
        assertNull(detail.entries[1].position)
        assertNull(detail.entries[1].novel)
    }

    @Test
    fun anAnswerWithoutTheSeriesIsAnError() {
        val error = runCatching { NovarrJson.decodeFromString(BookSeriesEnvelope.serializer(), """{"message": "Not found."}""") }.exceptionOrNull()
        assertTrue(error != null)
        assertTrue(ApiError.from(error!!) is ApiError.Decoding)
    }

    @Test
    fun novelSummariesCarryTheirBookSeries() {
        val novel = NovarrJson.decodeFromString(NovelSummary.serializer(), """{"id": 1, "series": "Skyward", "series_index": "2.5"}""")
        assertEquals("Skyward", novel.series)
        assertEquals(2.5, novel.seriesIndex)
        val odd = NovarrJson.decodeFromString(NovelSummary.serializer(), """{"id": 2, "series": {"name": "x"}, "series_index": [1]}""")
        assertNull(odd.series)
        assertNull(odd.seriesIndex)
        val old = NovarrJson.decodeFromString(NovelSummary.serializer(), """{"id": 3}""")
        assertNull(old.series)
    }

    // The page from local members

    @Test
    fun theLocalPageUsesTheSeriesBooksAndTheirAudiobooks() {
        val novels = listOf(
            book(2, "Starsight", "Skyward", 2.0).copy(author = "Brandon Sanderson"),
            book(1, "Skyward", "skyward", 1.0).copy(author = "Brandon Sanderson", audiobooks = listOf(au.com.atomicinsights.novarr.api.AudiobookRef(21))),
            book(3, "Dune", "Dune", 1.0),
        )
        val audiobooks = listOf(
            AudiobookSummary(id = 22, novelId = 2, title = "Starsight", series = "Skyward", seriesIndex = "2"),
            AudiobookSummary(id = 23, title = "Sunreach", author = "Brandon Sanderson", series = "SKYWARD", seriesIndex = "2.1"),
            AudiobookSummary(id = 24, title = "Other", series = "Dune"),
        )
        val page = BookSeries.localPage("Skyward", novels, audiobooks)
        assertEquals("Skyward", page.name)
        assertEquals("Brandon Sanderson", page.author)
        assertEquals(3, page.inLibrary)
        assertEquals(listOf("Skyward", "Starsight", "Sunreach"), page.rows.map { it.title })
        assertEquals(listOf(21), page.rows[0].audiobooks.map { it.audiobookId })
        assertEquals(listOf(22), page.rows[1].audiobooks.map { it.audiobookId })
        assertNull(page.rows[2].novelId)
        assertEquals(listOf(23), page.rows[2].audiobooks.map { it.audiobookId })
        assertTrue(page.rows.all { it.requestQuery == null })
    }

    @Test
    fun theSavedCopyIsKeptPerSeriesNameAsGrouped() {
        assertEquals(OfflineStore.Key.bookSeries("Skyward").path, OfflineStore.Key.bookSeries("  SKYWARD ").path)
        assertFalse(OfflineStore.Key.bookSeries("Skyward").path == OfflineStore.Key.bookSeries("Mistborn").path)
    }
}
