package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.PlayerFit

/** The audiobook player in portrait: the cover gives way before a control leaves the screen. */
class PlayerFitTest {
    private fun fit(room: Int, rows: Int = 400, count: Int = 10) =
        PlayerFit.fit(room, rows, count, cover = 280, minCover = 64, underCover = 6, gap = 10, tightGap = 4)

    private fun height(fit: PlayerFit.Fit, rows: Int = 400, count: Int = 10) =
        rows + if (fit.coverWidth > 0) PlayerFit.coverHeight(fit.coverWidth) + 6 + (count + 1) * fit.gap else (count - 1) * fit.gap

    @Test
    fun withRoomEnoughNothingChanges() {
        assertEquals(PlayerFit.Fit(280, 10), fit(room = 936))
        assertEquals(PlayerFit.Fit(280, 10), fit(room = 2_000))
    }

    @Test
    fun theCoverShrinksFirstThenTheGapsThenTheCoverGoes() {
        assertEquals(PlayerFit.Fit(200, 10), fit(room = 816))
        assertEquals(PlayerFit.Fit(64, 10), fit(room = 612))
        assertEquals(4, fit(room = 605).gap)
        assertTrue(fit(room = 605).coverWidth >= 64)
        assertEquals(PlayerFit.Fit(0, 10), fit(room = 500))
        assertEquals(PlayerFit.Fit(0, 4), fit(room = 450))
    }

    @Test
    fun everythingFitsWheneverTheRowsAloneDo() {
        for (room in 436..1_200) assertTrue("room $room", height(fit(room)) <= room)
    }

    @Test
    fun rowsTallerThanTheScreenAreLeftToScroll() {
        assertEquals(PlayerFit.Fit(0, 4), fit(room = 300))
    }

    @Test
    fun aCoverNarrowerThanTheSmallestKeepsItsWidth() {
        assertEquals(PlayerFit.Fit(50, 10), PlayerFit.fit(room = 900, rows = 400, count = 10, cover = 50, minCover = 64, underCover = 6, gap = 10, tightGap = 4))
    }
}
