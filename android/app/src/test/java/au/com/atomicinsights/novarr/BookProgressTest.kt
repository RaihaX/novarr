package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.ChapterListItem
import au.com.atomicinsights.novarr.domain.BookProgress

class BookProgressTest {
    private fun chapter(id: Int, words: Int? = null, pages: Int? = null) =
        ChapterListItem(id = id, wordCount = words, pageCount = pages)

    private val fourEqual = (1..4).map { chapter(it, words = 1_000) }

    @Test
    fun noListOrUnknownChapterGivesNothing() {
        assertNull(BookProgress.percent(emptyList(), 1, 0.5))
        assertNull(BookProgress.percent(fourEqual, 99, 0.5))
        assertNull(BookProgress.span(emptyList(), 1))
    }

    @Test
    fun chaptersBeforePlusTheFractionOfThisOne() {
        assertEquals(0, BookProgress.percent(fourEqual, 1, 0.0))
        assertEquals(12, BookProgress.percent(fourEqual, 1, 0.5)) // 12.5 rounds down
        assertEquals(25, BookProgress.percent(fourEqual, 2, 0.0))
        assertEquals(62, BookProgress.percent(fourEqual, 3, 0.5))
        assertEquals(75, BookProgress.percent(fourEqual, 4, 0.0))
    }

    @Test
    fun wordCountsWeighTheChapters() {
        val chapters = listOf(chapter(1, 1_000), chapter(2, 3_000), chapter(3, 6_000))
        assertEquals(10, BookProgress.percent(chapters, 2, 0.0))
        assertEquals(25, BookProgress.percent(chapters, 2, 0.5))
        assertEquals(40, BookProgress.percent(chapters, 3, 0.0))
        assertEquals(70, BookProgress.percent(chapters, 3, 0.5))
    }

    @Test
    fun missingCountsTakeTheAverageOfTheKnownOnes() {
        // Known: 1000 and 3000, average 2000; chapters 3 and 4 count 2000 each (total 8000).
        val chapters = listOf(chapter(1, 1_000), chapter(2, 3_000), chapter(3), chapter(4, 0))
        assertEquals(50, BookProgress.percent(chapters, 3, 0.0))
        assertEquals(75, BookProgress.percent(chapters, 4, 0.0))
        val span = BookProgress.span(chapters, 3)!!
        assertEquals(4_000.0, span.before, 1e-9)
        assertEquals(2_000.0, span.size, 1e-9)
        assertEquals(8_000.0, span.total, 1e-9)
    }

    @Test
    fun noCountsAtAllCountsChaptersTheSame() {
        val chapters = (1..5).map { chapter(it) }
        assertEquals(40, BookProgress.percent(chapters, 3, 0.0))
        assertEquals(50, BookProgress.percent(chapters, 3, 0.5))
    }

    @Test
    fun hundredOnlyAtTheEndOfTheLastChapter() {
        assertEquals(100, BookProgress.percent(fourEqual, 4, 1.0))
        assertEquals(99, BookProgress.percent(fourEqual, 4, 0.999))
        // The end of an earlier chapter is where the next one starts, never 100.
        assertEquals(50, BookProgress.percent(fourEqual, 2, 1.0))
        // A tiny last chapter: its start is still below 100.
        val tinyLast = listOf(chapter(1, 1_000_000), chapter(2, 1))
        assertEquals(99, BookProgress.percent(tinyLast, 2, 0.0))
        assertEquals(100, BookProgress.percent(tinyLast, 2, 1.0))
    }

    @Test
    fun singleChapterBookIsTheChapterFraction() {
        val one = listOf(chapter(7))
        assertEquals(0, BookProgress.percent(one, 7, 0.0))
        assertEquals(37, BookProgress.percent(one, 7, 0.37))
        assertEquals(100, BookProgress.percent(one, 7, 1.0))
    }

    @Test
    fun fractionIsClampedAndNeverNaN() {
        assertEquals(0, BookProgress.percent(fourEqual, 1, -1.0))
        assertEquals(0, BookProgress.percent(fourEqual, 1, Double.NaN))
        assertEquals(100, BookProgress.percent(fourEqual, 4, 5.0))
        (0..100).forEach { step ->
            fourEqual.forEach { c ->
                val value = BookProgress.percent(fourEqual, c.id, step / 100.0)!!
                assertTrue("$step ${c.id} -> $value", value in 0..100)
            }
        }
    }

    @Test
    fun wholePercentsDoNotFloorDownThroughRoundingError() {
        val hundred = (1..100).map { chapter(it, words = 1) }
        (1..100).forEach { id -> assertEquals(id - 1, BookProgress.percent(hundred, id, 0.0)) }
        // 0.37 of a single chapter is 37, not 36.
        assertEquals(37, BookProgress.percent(listOf(chapter(1, 3)), 1, 0.37))
    }

    @Test
    fun pagesCanSizeTheChapters() {
        val chapters = listOf(chapter(1, pages = 10), chapter(2, pages = 30))
        val span = BookProgress.span(chapters, 2) { it.pageCount }!!
        assertEquals(25, BookProgress.percent(span, 0.0))
    }

    @Test
    fun pageFractionIsThePagesBeforeTheOneShown() {
        assertEquals(0.0, BookProgress.pageFraction(0, 4, lastChapter = false), 1e-9)
        assertEquals(0.5, BookProgress.pageFraction(2, 4, lastChapter = false), 1e-9)
        assertEquals(0.75, BookProgress.pageFraction(3, 4, lastChapter = false), 1e-9)
        // The last page of the last chapter is the whole chapter.
        assertEquals(1.0, BookProgress.pageFraction(3, 4, lastChapter = true), 1e-9)
        assertEquals(0.5, BookProgress.pageFraction(2, 4, lastChapter = true), 1e-9)
        // The end page past the text counts as the last page.
        assertEquals(0.75, BookProgress.pageFraction(4, 4, lastChapter = false), 1e-9)
        assertEquals(1.0, BookProgress.pageFraction(4, 4, lastChapter = true), 1e-9)
        assertEquals(0.0, BookProgress.pageFraction(0, 0, lastChapter = true), 1e-9)
    }

    @Test
    fun lastPageOfTheLastChapterReachesHundred() {
        val last = BookProgress.span(fourEqual, 4)!!
        assertEquals(87, BookProgress.percent(last, BookProgress.pageFraction(2, 4, last.last)))
        assertEquals(100, BookProgress.percent(last, BookProgress.pageFraction(3, 4, last.last)))
        // The last page of an earlier chapter stays below where the next one starts.
        val second = BookProgress.span(fourEqual, 2)!!
        assertEquals(43, BookProgress.percent(second, BookProgress.pageFraction(3, 4, second.last)))
    }
}
