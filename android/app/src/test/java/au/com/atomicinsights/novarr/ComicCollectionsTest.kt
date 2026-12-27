package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.api.NovelSummary
import au.com.atomicinsights.novarr.domain.BookSeries
import au.com.atomicinsights.novarr.domain.BookSeries.Tile
import au.com.atomicinsights.novarr.domain.LibraryFilter
import au.com.atomicinsights.novarr.domain.LibraryFilter.Filter
import au.com.atomicinsights.novarr.domain.LibraryFilter.Shelf
import au.com.atomicinsights.novarr.domain.Origin

/** Comics of one collection as one tile on the Comics shelf, and the collection's page. */
class ComicCollectionsTest {
    private fun comic(id: Int, name: String, collection: String? = null, index: Double? = null) =
        NovelSummary(id = id, name = name, medium = "comic", series = collection, seriesIndex = index)

    private fun book(id: Int, name: String, series: String? = null, index: Double? = null) =
        NovelSummary(id = id, name = name, medium = "book", series = series, seriesIndex = index)

    /** The tiles as text: "5" for a single, "[Buffy: 2,1,3]" for a group. */
    private fun shape(tiles: List<Tile<NovelSummary>>): List<String> = tiles.map { tile ->
        when (tile) {
            is Tile.Single -> tile.item.id.toString()
            is Tile.Group -> "[${tile.name}: ${tile.items.joinToString(",") { it.id.toString() }}]"
        }
    }

    /** The grid of [shelf] for a whole library, as the Library screen builds it. */
    private fun tiles(
        library: List<NovelSummary>,
        shelf: Shelf = Shelf.COMICS,
        search: String = "",
        filter: Filter = Filter.ALL,
        origin: Origin.Filter = Origin.Filter.ALL,
        selecting: Boolean = false,
    ) = shape(BookSeries.libraryTiles(LibraryFilter.shelf(library, shelf), shelf, search, filter, origin, selecting))

    private val buffy = listOf(
        comic(1, "Saga"),
        comic(2, "Buffy Season 10", "Buffy"),
        comic(3, "Buffy Season 8", "Buffy", 2.0),
        comic(4, "Monstress"),
        comic(5, "buffy season 9", " BUFFY "),
        comic(6, "Buffy Omnibus", "buffy", 1.0),
    )

    @Test
    fun aCollectionIsOneTileWhereItsFirstComicWas() {
        // Numbered first, then the unnumbered by name in natural order (9 before 10).
        assertEquals(listOf("1", "[Buffy: 6,3,5,2]", "4"), tiles(buffy))
    }

    @Test
    fun oneListedComicOfACollectionStaysASingle() {
        assertEquals(listOf("1", "2", "3"), tiles(listOf(comic(1, "Buffy Season 8", "Buffy", 1.0), comic(2, "Saga"), comic(3, "Blank", "  "))))
    }

    @Test
    fun comicsStayApartWhileSearchingFilteringOrSelecting() {
        val each = buffy.map { it.id.toString() }
        assertEquals(each, tiles(buffy, search = "buffy"))
        assertEquals(each, tiles(buffy, filter = Filter.NOT_STARTED))
        assertEquals(each, tiles(buffy, origin = Origin.Filter.UNKNOWN))
        assertEquals(each, tiles(buffy, selecting = true))
        // Only spaces is no search.
        assertEquals(listOf("1", "[Buffy: 6,3,5,2]", "4"), tiles(buffy, search = "  "))
    }

    @Test
    fun aBookSeriesAndACollectionOfTheSameNameStayApart() {
        val library = listOf(comic(1, "Dune: House Atreides", "Dune", 1.0), book(2, "Dune", "Dune", 1.0), comic(3, "Dune: House Harkonnen", "Dune", 2.0), book(4, "Dune Messiah", "Dune", 2.0))
        assertEquals(listOf("[Dune: 1,3]"), tiles(library))
        assertEquals(listOf("[Dune: 2,4]"), tiles(library, Shelf.BOOKS))
        // One of each is no group on either shelf, nor if they were ever listed together.
        assertEquals(listOf("1"), tiles(library.take(2)))
        assertEquals(listOf("2"), tiles(library.take(2), Shelf.BOOKS))
        assertEquals(listOf("1", "2"), shape(BookSeries.comics(library.take(2))))
        // The book series' page made on this device leaves the comics out.
        assertEquals(listOf(2, 4), BookSeries.localPage("Dune", library, emptyList()).rows.map { it.novelId })
    }

    @Test
    fun theBooksShelfGroupsAsBefore() {
        val books = listOf(book(1, "Book 10", "Skyward"), book(2, "Elantris"), book(3, "Book 9", "skyward"), book(4, "Skyward", "Skyward", 1.0))
        // Books without a number keep their plain title order.
        assertEquals(listOf("[Skyward: 4,1,3]", "2"), tiles(books, Shelf.BOOKS))
        assertEquals(shape(BookSeries.books(books)), tiles(books, Shelf.BOOKS))
        assertEquals(listOf("1", "2", "3", "4"), tiles(books, Shelf.BOOKS, search = "o"))
        assertEquals(listOf("1", "2", "3", "4"), tiles(books, Shelf.BOOKS, selecting = true))
    }

    @Test
    fun mangaAndNovelsAreNeverGrouped() {
        val manga = listOf(1, 2).map { NovelSummary(id = it, name = "M$it", medium = "manga", series = "Same") }
        val novels = listOf(3, 4).map { NovelSummary(id = it, name = "N$it", medium = "novel", series = "Same") }
        assertEquals(listOf("1", "2"), tiles(manga + novels, Shelf.MANGA))
        assertEquals(listOf("3", "4"), tiles(manga + novels, Shelf.NOVELS))
    }

    @Test
    fun theCollectionPageListsItsComicsInOrder() {
        val library = buffy + book(7, "Buffy: the novel", "Buffy", 0.0)
        assertEquals(listOf(6, 3, 5, 2), BookSeries.collectionMembers(library, "Buffy").map { it.id })
        // The same comics in the same order as the tile, whatever order the library is in.
        assertEquals(listOf(6, 3, 5, 2), BookSeries.collectionMembers(library.reversed(), "  buffy").map { it.id })
        assertEquals(emptyList<NovelSummary>(), BookSeries.collectionMembers(library, "Angel"))
        assertEquals(emptyList<NovelSummary>(), BookSeries.collectionMembers(library, "  "))
        // Down to one comic after a reload: still listed.
        assertEquals(listOf(3), BookSeries.collectionMembers(library.filter { it.id == 3 }, "Buffy").map { it.id })
    }

    @Test
    fun aTitleOnTheCollectionPageLeavesOutTheCollectionsName() {
        fun title(name: String, collection: String = "Buffy the Vampire Slayer") = BookSeries.collectionTitle(name, collection)
        assertEquals("Season 8", title("Buffy the Vampire Slayer Season 8"))
        assertEquals("Season 11", title("Buffy the Vampire Slayer: Season 11"))
        assertEquals("season 9", title("BUFFY THE VAMPIRE SLAYER season 9"))
        assertEquals("Season 10", title("  Buffy the Vampire Slayer – Season 10 ", " Buffy the Vampire Slayer "))
        assertEquals("#1", title("Sherlock Holmes (1955) #1", "Sherlock Holmes (1955)"))
    }

    @Test
    fun aTitleThatWouldSayTooLittleStaysWhole() {
        val collection = "Buffy the Vampire Slayer"
        listOf(
            "Buffy the Vampire Slayer (2019)",
            "Buffy: The Last Vampire Slayer (2023)",
            "Buffy the Vampire Slayers",
            "Buffy the Vampire Slayer",
            "Buffy the Vampire Slayer: ",
            "Buffy the Vampire Slayer - !",
        ).forEach { assertEquals(it, BookSeries.collectionTitle(it, collection)) }
        assertEquals("Saga 1", BookSeries.collectionTitle("Saga 1", "  "))
    }
}
