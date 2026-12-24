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

    private fun arrangement(width: Float, height: Float, above: Float? = null, below: Float? = null) =
        PlayerFit.arrangement(width, height, above, below)

    @Test
    fun oneColumnOnPhonesAndTablets() {
        for ((width, height) in listOf(411f to 797f, 320f to 568f, 797f to 411f, 673f to 841f, 701f to 841f, 420f to 701f, 1280f to 800f, 800f to 1280f)) {
            assertEquals("$width x $height", PlayerFit.Arrangement.STACKED, arrangement(width, height))
        }
    }

    @Test
    fun besideEachOtherInAWindowAboutSquareAndNotTall() {
        assertEquals(PlayerFit.Arrangement.BESIDE, arrangement(841f, 701f))
        assertEquals(PlayerFit.Arrangement.BESIDE, arrangement(841f, 673f))
        assertEquals(PlayerFit.Arrangement.BESIDE, arrangement(883f, 852f))
        assertEquals(PlayerFit.Arrangement.STACKED, arrangement(640f, 600f))
    }

    @Test
    fun aboveAndBelowAFoldWithRoomOnBothSides() {
        assertEquals(PlayerFit.Arrangement.ABOVE_BELOW, arrangement(701f, 841f, above = 332f, below = 396f))
        // Turned so that the fold lies flat: before the two columns.
        assertEquals(PlayerFit.Arrangement.ABOVE_BELOW, arrangement(841f, 673f, above = 248f, below = 312f))
        assertEquals(PlayerFit.Arrangement.STACKED, arrangement(701f, 841f, above = 150f, below = 500f))
        assertEquals(PlayerFit.Arrangement.STACKED, arrangement(701f, 841f, above = 500f, below = 200f))
    }

    @Test
    fun aCoverNarrowerThanTheSmallestKeepsItsWidth() {
        assertEquals(PlayerFit.Fit(50, 10), PlayerFit.fit(room = 900, rows = 400, count = 10, cover = 50, minCover = 64, underCover = 6, gap = 10, tightGap = 4))
    }
}
