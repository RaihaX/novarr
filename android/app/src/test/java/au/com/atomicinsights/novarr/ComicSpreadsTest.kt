package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ComicSpreads
import au.com.atomicinsights.novarr.domain.ComicSpreads.Spread
import au.com.atomicinsights.novarr.domain.PageSlider

/** Which manga and comic pages are shown side by side, and where the page slider lands. */
class ComicSpreadsTest {
    /** The spreads as printed page numbers (from 1): "1 2-3 4". */
    private fun shape(spreads: ComicSpreads) =
        spreads.spreads.joinToString(" ") { if (it.alone) "${it.first + 1}" else "${it.first + 1}-${it.last + 1}" }

    /** [wide] as printed page numbers. */
    private fun paired(count: Int, vararg wide: Int) = ComicSpreads.paired(count, wide.map { it - 1 }.toSet())

    @Test
    fun theCoverIsAloneThenPairs() {
        assertEquals("1 2-3 4-5", shape(paired(5)))
        assertEquals("1 2-3 4-5 6-7", shape(paired(7)))
    }

    @Test
    fun aLastPageWithoutAPartnerIsAlone() {
        assertEquals("1 2-3 4-5 6", shape(paired(6)))
        assertEquals("1 2", shape(paired(2)))
        assertEquals("1 2-3", shape(paired(3)))
    }

    @Test
    fun veryShortChapters() {
        assertEquals("", shape(paired(0)))
        assertEquals("1", shape(paired(1)))
        assertEquals(0, paired(0).indexOf(3))
        assertEquals("", shape(ComicSpreads.single(-1)))
    }

    @Test
    fun aWidePageIsAloneAndPairingStartsAgainAfterIt() {
        // Where a pair would have started.
        assertEquals("1 2-3 4 5-6 7-8", shape(paired(8, 4)))
        // Where a pair would have ended: the page before it is alone too.
        assertEquals("1 2-3 4 5 6-7 8", shape(paired(8, 5)))
        // Straight after the cover.
        assertEquals("1 2 3-4 5-6", shape(paired(6, 2)))
        // The last page.
        assertEquals("1 2-3 4", shape(paired(4, 4)))
        assertEquals("1 2-3 4 5", shape(paired(5, 5)))
    }

    @Test
    fun aWideCoverChangesNothing() {
        assertEquals("1 2-3 4-5", shape(paired(5, 1)))
    }

    @Test
    fun severalWidePages() {
        assertEquals("1 2 3 4 5-6 7", shape(paired(7, 3, 4)))
        assertEquals("1 2 3 4 5 6-7", shape(paired(7, 3, 5)))
        assertEquals("1 2 3 4", shape(paired(4, 1, 2, 3, 4)))
    }

    @Test
    fun everyPageIsShownExactlyOnceInOrder() {
        // Every arrangement of wide pages in chapters of up to 9 pages.
        for (count in 0..9) for (mask in 0 until (1 shl count)) {
            val wide = (0 until count).filter { mask shr it and 1 == 1 }.toSet()
            val spreads = ComicSpreads.paired(count, wide)
            assertEquals((0 until count).toList(), spreads.spreads.flatMap { it.leftToRight(rightToLeft = false) })
            spreads.spreads.filterNot { it.alone }.forEach { assertTrue(it.first > 0 && it.first !in wide && it.last !in wide) }
            for (page in 0 until count) assertTrue(page in spreads.spreads[spreads.indexOf(page)])
        }
    }

    @Test
    fun oneAtATimeEachPageIsItsOwn() {
        val single = ComicSpreads.single(4)
        assertEquals("1 2 3 4", shape(single))
        assertEquals(listOf(0, 1, 2, 3), (0..3).map(single::indexOf))
        assertEquals("1 2 3 4", shape(single.foundWide(3, shownThrough = 0)))
    }

    @Test
    fun rightToLeftPutsTheFirstPageOfAPairOnTheRight() {
        val pair = paired(5).spreads[1]
        assertEquals(listOf(1, 2), pair.leftToRight(rightToLeft = false))
        assertEquals(listOf(2, 1), pair.leftToRight(rightToLeft = true))
        assertEquals(listOf(0), paired(5).spreads[0].leftToRight(rightToLeft = true))
    }

    @Test
    fun theSliderLandsOnTheSpreadWithThePage() {
        // 1 | 2-3 | 4 | 5 (wide) | 6-7 | 8
        val spreads = paired(8, 5)
        assertEquals(listOf(0, 1, 1, 2, 3, 4, 4, 5), (0..7).map(spreads::indexOf))
        assertEquals(5, spreads.indexOf(40))
        assertEquals(0, spreads.indexOf(-1))
    }

    @Test
    fun aPageFoundWideRepairsOnlyWhatIsStillToCome() {
        val spreads = paired(9)
        assertEquals("1 2-3 4-5 6-7 8-9", shape(spreads))
        // Pages 2-3 on screen, 5 found wide while it loads ahead: 2-3 keeps its place.
        val later = spreads.foundWide(4, shownThrough = 2)
        assertEquals("1 2-3 4 5 6-7 8-9", shape(later))
        assertEquals(spreads.indexOf(2), later.indexOf(2))
        // On screen already, or behind: nothing moves.
        assertSame(spreads, spreads.foundWide(2, shownThrough = 2))
        assertSame(spreads, spreads.foundWide(1, shownThrough = 4))
        // And it isn't let in by a later find either.
        assertEquals("1 2-3 4-5 6 7 8-9", shape(spreads.foundWide(2, shownThrough = 4).foundWide(6, shownThrough = 4)))
    }

    @Test
    fun wideMeansWiderThanTall() {
        assertTrue(ComicSpreads.isWide(1800, 1200))
        assertFalse(ComicSpreads.isWide(1200, 1800))
        assertFalse(ComicSpreads.isWide(1200, 1200))
        assertFalse(ComicSpreads.isWide(null, 1200))
        assertFalse(ComicSpreads.isWide(1800, null))
        assertFalse(ComicSpreads.isWide(1800, 0))
    }

    @Test
    fun onlyWideLandscapeWindowsShowTwo() {
        assertTrue(ComicSpreads.sideBySide(on = true, widthDp = 800f, heightDp = 360f))
        assertTrue(ComicSpreads.sideBySide(on = true, widthDp = 600f, heightDp = 599f))
        assertFalse(ComicSpreads.sideBySide(on = true, widthDp = 599f, heightDp = 300f))
        assertFalse(ComicSpreads.sideBySide(on = true, widthDp = 800f, heightDp = 1280f))
        assertFalse(ComicSpreads.sideBySide(on = true, widthDp = 700f, heightDp = 700f))
        assertFalse(ComicSpreads.sideBySide(on = false, widthDp = 1280f, heightDp = 800f))
    }

    @Test
    fun anUnfoldedPhoneShowsTwoUprightToo() {
        assertTrue(ComicSpreads.sideBySide(on = true, widthDp = 673f, heightDp = 841f, bookFold = true))
        assertTrue(ComicSpreads.sideBySide(on = true, widthDp = 852f, heightDp = 883f, bookFold = true))
        assertTrue(ComicSpreads.sideBySide(on = true, widthDp = 841f, heightDp = 701f, bookFold = true))
        // Too narrow (half a split screen), switched off, or folding the other way: as anywhere else.
        assertFalse(ComicSpreads.sideBySide(on = true, widthDp = 420f, heightDp = 841f, bookFold = true))
        assertFalse(ComicSpreads.sideBySide(on = false, widthDp = 673f, heightDp = 841f, bookFold = true))
        assertFalse(ComicSpreads.sideBySide(on = true, widthDp = 673f, heightDp = 841f, bookFold = false))
    }

    @Test
    fun rotatingKeepsThePage() {
        // Page 5 upright, then 4-5 side by side, then upright again: still 5.
        assertEquals(4, ComicSpreads.place(4, Spread(3, 4)))
        // Turned on to 6-7: upright it goes on from 6, and 7 isn't skipped.
        assertEquals(5, ComicSpreads.place(4, Spread(5, 6)))
        assertEquals(1, ComicSpreads.place(4, Spread(1, 2)))
    }

    @Test
    fun theSliderCountsSinglePages() {
        assertFalse(PageSlider.offered(0))
        assertFalse(PageSlider.offered(1))
        assertTrue(PageSlider.offered(2))
        assertEquals(79, PageSlider.page(79.4f, 212))
        assertEquals(211, PageSlider.page(300f, 212))
        assertEquals(0, PageSlider.page(-1f, 212))
        assertEquals("Page 80 of 212", PageSlider.label(79, 212))
    }

    @Test
    fun aStepOfTheSliderAlwaysTurnsToTheNextOrPreviousPages() {
        for (layout in listOf(paired(12), paired(12, 6), paired(11, 1, 5), ComicSpreads.single(12))) {
            val count = layout.spreads.last().last + 1
            layout.spreads.forEachIndexed { index, shown ->
                // The slider rests on the later page of two; a drag may have left it on the first.
                for (from in setOf(shown.first, shown.last)) {
                    val back = PageSlider.step((from - 1).coerceAtLeast(0), from, shown, count)
                    val forward = PageSlider.step((from + 1).coerceAtMost(count - 1), from, shown, count)
                    assertEquals((index - 1).coerceAtLeast(0), layout.indexOf(back))
                    assertEquals((index + 1).coerceAtMost(layout.spreads.size - 1), layout.indexOf(forward))
                }
            }
        }
        // Asked for a page further off: that page.
        assertEquals(9, PageSlider.step(9, 4, Spread(3, 4), 12))
    }
}
