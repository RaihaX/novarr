package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.domain.ChapterList

/** The reader's chapter list: when the Chapters button shows, where the sheet opens, read marks made here. */
class ChapterListTest {
    @Test
    fun offeredWhenAChapterHasNeighbours() {
        assertTrue(ChapterList.offered(hasNeighbours = true, listSize = null))
        // The neighbours win over a list that hasn't caught up yet.
        assertTrue(ChapterList.offered(hasNeighbours = true, listSize = 1))
    }

    @Test
    fun singleChapterBookOffersNoList() {
        // An ePub read as one chapter: no neighbours, no list loaded yet.
        assertFalse(ChapterList.offered(hasNeighbours = false, listSize = null))
        assertFalse(ChapterList.offered(hasNeighbours = false, listSize = 0))
        assertFalse(ChapterList.offered(hasNeighbours = false, listSize = 1))
    }

    @Test
    fun aLoadedListOfSeveralOffersItWithoutNeighbours() {
        assertTrue(ChapterList.offered(hasNeighbours = false, listSize = 2))
    }

    @Test
    fun currentRowIsCentred() {
        // 11 rows fit: row 500 is the sixth one shown.
        assertEquals(495, ChapterList.firstVisibleForCentre(current = 500, count = 3000, visibleRows = 11))
        // An even number of rows: the row just above the middle.
        assertEquals(496, ChapterList.firstVisibleForCentre(current = 500, count = 3000, visibleRows = 10))
    }

    @Test
    fun nearTheStartTheListStartsAtTheTop() {
        assertEquals(0, ChapterList.firstVisibleForCentre(current = 0, count = 3000, visibleRows = 11))
        assertEquals(0, ChapterList.firstVisibleForCentre(current = 3, count = 3000, visibleRows = 11))
    }

    @Test
    fun nearTheEndTheLastScreenIsShown() {
        assertEquals(2989, ChapterList.firstVisibleForCentre(current = 2999, count = 3000, visibleRows = 11))
        assertEquals(2989, ChapterList.firstVisibleForCentre(current = 2996, count = 3000, visibleRows = 11))
    }

    @Test
    fun shortListFitsAndStaysAtTheTop() {
        assertEquals(0, ChapterList.firstVisibleForCentre(current = 4, count = 5, visibleRows = 11))
    }

    @Test
    fun unmeasuredSheetPutsTheCurrentRowAtTheTop() {
        assertEquals(42, ChapterList.firstVisibleForCentre(current = 42, count = 100, visibleRows = 0))
    }

    @Test
    fun currentOutsideTheListStartsAtTheTop() {
        assertEquals(0, ChapterList.firstVisibleForCentre(current = -1, count = 100, visibleRows = 11))
        assertEquals(0, ChapterList.firstVisibleForCentre(current = 100, count = 100, visibleRows = 11))
        assertEquals(0, ChapterList.firstVisibleForCentre(current = 0, count = 0, visibleRows = 11))
    }

    @Test
    fun chaptersFinishedHereShowRead() {
        val list = listOf(
            ChapterListItem(id = 1, read = true, readProgress = 100),
            ChapterListItem(id = 2, readProgress = 40),
            ChapterListItem(id = 3),
        )
        val shown = ChapterList.withReadHere(list, setOf(2))
        assertTrue(shown[1].read)
        assertEquals(100, shown[1].readProgress)
        assertFalse(shown[2].read)
        assertEquals(list[0], shown[0])
    }

    @Test
    fun nothingFinishedHereKeepsTheList() {
        val list = listOf(ChapterListItem(id = 1))
        assertSame(list, ChapterList.withReadHere(list, emptySet()))
    }

    private val book = listOf(
        ChapterListItem(id = 1, chapter = 1.0, label = "The Beginning"),
        ChapterListItem(id = 2, chapter = 12.0, label = "Café Société"),
        ChapterListItem(id = 3, chapter = 12.5, label = ""),
        ChapterListItem(id = 4, chapter = 412.0, label = "Starsight"),
        ChapterListItem(id = 5, chapter = 4120.0, label = ""),
        ChapterListItem(id = 6, chapter = null, label = "Afterword"),
    )

    @Test
    fun aNumberFindsTheChapterWhateverItsTitle() {
        // Chapter 412 is called "Starsight"; the untitled 4120 ("Chapter 4120") contains the digits.
        assertEquals(listOf(4, 5), ChapterList.search(book, "412").map { it.id })
        assertEquals(listOf(3), ChapterList.search(book, "12.5").map { it.id })
    }

    @Test
    fun aWordFindsTitlesIgnoringCaseAndAccents() {
        assertEquals(listOf(2), ChapterList.search(book, "cafe societe").map { it.id })
        assertEquals(listOf(4), ChapterList.search(book, "  STARSIGHT ").map { it.id })
        // An untitled chapter is found by its fallback title.
        assertEquals(listOf(5), ChapterList.search(book, "chapter 4120").map { it.id })
    }

    @Test
    fun aBlankQueryIsTheWholeList() {
        assertSame(book, ChapterList.search(book, ""))
        assertSame(book, ChapterList.search(book, "   "))
    }

    @Test
    fun nothingMatchesIsEmpty() {
        assertTrue(ChapterList.search(book, "dragon").isEmpty())
        assertTrue(ChapterList.search(emptyList(), "1").isEmpty())
    }
}
