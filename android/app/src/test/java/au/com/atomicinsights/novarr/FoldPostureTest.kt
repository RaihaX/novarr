package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.FoldPosture
import au.com.atomicinsights.novarr.domain.FoldPosture.Split

/** What a fold in the window means for the layout. */
class FoldPostureTest {
    private fun book(at: Int, width: Int = 0, halfOpen: Boolean = false, occluding: Boolean = false) =
        FoldPosture(vertical = true, halfOpen, left = at, top = 0, right = at + width, bottom = 1840, occluding = occluding)

    private fun lying(at: Int, width: Int = 0, halfOpen: Boolean = false, separating: Boolean = halfOpen) =
        FoldPosture(vertical = false, halfOpen, left = 0, top = at, right = 1840, bottom = at + width, separating = separating)

    @Test
    fun aFlatCreaseTakesNoRoomButTheColumnsMeetOnIt() {
        assertFalse(book(1104).parts)
        assertEquals(Split(1104, 0, 1104), FoldPosture.columns(book(1104), 2208))
        // A crease reported with a width: they meet in its middle.
        assertEquals(Split(1100, 0, 1108), FoldPosture.columns(book(1080, width = 40), 2208))
    }

    @Test
    fun aFoldThatPartsTheWindowKeepsItsWidthClear() {
        assertEquals(Split(1080, 40, 1088), FoldPosture.columns(book(1080, width = 40, halfOpen = true), 2208))
        assertEquals(Split(1350, 84, 1350), FoldPosture.columns(book(1350, width = 84, occluding = true), 2784))
    }

    @Test
    fun withoutAFoldDownTheMiddleTheColumnsAreHalves() {
        assertEquals(Split(400, 0, 401), FoldPosture.columns(null, 801))
        assertEquals(Split(1104, 0, 1104), FoldPosture.columns(lying(1104), 2208))
        // Near an edge (a window over part of the screen): not two columns' worth.
        assertFalse(FoldPosture.dividesWidth(book(300), 1200))
        assertEquals(Split(600, 0, 600), FoldPosture.columns(book(300), 1200))
        assertTrue(FoldPosture.dividesWidth(book(500), 1200))
    }

    @Test
    fun rowsOnlyForAPhoneStandingHalfOpen() {
        assertEquals(Split(1104, 0, 1104), FoldPosture.rows(lying(1104, halfOpen = true), 2208))
        assertEquals(Split(1080, 48, 1080), FoldPosture.rows(lying(1080, width = 48, halfOpen = true), 2208))
        // Two panels one above the other, flat: also in two.
        assertEquals(Split(1350, 84, 1350), FoldPosture.rows(lying(1350, width = 84, separating = true), 2784))
        assertNull(FoldPosture.rows(lying(1104), 2208))
        assertNull(FoldPosture.rows(book(1104, halfOpen = true), 1840))
        assertNull(FoldPosture.rows(lying(300, halfOpen = true), 2208))
        assertNull(FoldPosture.rows(null, 2208))
    }

    @Test
    fun boundsOutsideTheWindowAreCutToIt() {
        assertFalse(FoldPosture.dividesWidth(book(3000), 2208))
        assertFalse(FoldPosture.dividesWidth(book(-10), 2208))
        assertFalse(FoldPosture.dividesWidth(book(0), 0) && FoldPosture.columns(book(0), 0) != Split(0, 0, 0))
    }
}
