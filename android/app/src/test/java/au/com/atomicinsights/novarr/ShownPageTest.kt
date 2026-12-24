package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ShownPage

/** The manga reader's page when its layout is created, and the one the vertical layout reports. */
class ShownPageTest {
    @Test
    fun theSamePartOfAPageAtAnotherWidth() {
        // Half way down a strip page on the cover screen is half way down the taller one unfolded, and back.
        val share = ShownPage.share(1_620, 3_240)
        assertEquals(3_544, ShownPage.offset(share, 7_087))
        assertEquals(1_620, ShownPage.offset(ShownPage.share(3_544, 7_087), 3_240))
        // Deep in the taller page stays in this one, where the same pixels would be the next.
        assertEquals(2_286, ShownPage.offset(ShownPage.share(5_000, 7_087), 3_240))
        assertEquals(0, ShownPage.offset(0f, 3_240))
        assertEquals(3_239, ShownPage.offset(1f, 3_240))
        assertEquals(0f, ShownPage.share(10, 0))
        assertEquals(0, ShownPage.offset(0.5f, 0))
    }

    @Test
    fun aRequestNotActedOnYetWins() {
        // The saved place, a change of mode, "Jump to latest".
        assertEquals(4, ShownPage.start(requested = 4, current = 0, count = 12))
        assertEquals(0, ShownPage.start(requested = 0, current = 9, count = 12))
    }

    @Test
    fun aRecreatedScreenStaysOnThePageItWasOn() {
        // Opened at page 5, read on to 10, rotated: the request is spent.
        assertEquals(9, ShownPage.start(requested = null, current = 9, count = 12))
        assertEquals(0, ShownPage.start(requested = null, current = 0, count = 12))
    }

    @Test
    fun neverOutsideTheChapter() {
        assertEquals(11, ShownPage.start(requested = 40, current = 0, count = 12))
        assertEquals(0, ShownPage.start(requested = -1, current = 3, count = 12))
        assertEquals(0, ShownPage.start(requested = null, current = 3, count = 0))
    }

    @Test
    fun theLastPageCountsOnceItsBottomIsOnScreen() {
        assertEquals(3, ShownPage.vertical(first = 3, lastBottom = null, viewportEnd = 2_000, count = 6))
        assertEquals(4, ShownPage.vertical(first = 4, lastBottom = 2_400, viewportEnd = 2_000, count = 6))
        assertEquals(5, ShownPage.vertical(first = 4, lastBottom = 2_004, viewportEnd = 2_000, count = 6))
        // A one-page chapter that fits.
        assertEquals(0, ShownPage.vertical(first = 0, lastBottom = 900, viewportEnd = 2_000, count = 1))
        // Past the last page, on the end item.
        assertEquals(5, ShownPage.vertical(first = 6, lastBottom = null, viewportEnd = 2_000, count = 6))
    }
}
