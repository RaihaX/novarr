package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ReadingStatus

class ReadingStatusTest {
    @Test
    fun clockWakesAtTheNextMinute() {
        assertEquals(60_000L, ReadingStatus.millisUntilNextMinute(0L))
        assertEquals(60_000L, ReadingStatus.millisUntilNextMinute(1_800_000_000_000L)) // on the minute
        assertEquals(1L, ReadingStatus.millisUntilNextMinute(59_999L))
        assertEquals(30_000L, ReadingStatus.millisUntilNextMinute(90_000L))
        assertEquals(17_655L, ReadingStatus.millisUntilNextMinute(1_800_000_042_345L))
        // Before 1970 too (floor, not truncation).
        assertEquals(1_000L, ReadingStatus.millisUntilNextMinute(-1_000L))
    }

    @Test
    fun clockDelayIsAlwaysWithinAMinute() {
        listOf(Long.MIN_VALUE, -1L, 0L, 1L, 123_456_789L, Long.MAX_VALUE).forEach {
            val wait = ReadingStatus.millisUntilNextMinute(it)
            assertTrue("$it -> $wait", wait in 1L..60_000L)
        }
    }

    @Test
    fun itemPositionIsTheIndexPlusTheFraction() {
        assertEquals(3.0, ReadingStatus.itemPosition(3, 0, 200), 1e-9)
        assertEquals(3.5, ReadingStatus.itemPosition(3, 100, 200), 1e-9)
        assertEquals(4.0, ReadingStatus.itemPosition(3, 500, 200), 1e-9)
        assertEquals(3.0, ReadingStatus.itemPosition(3, -40, 200), 1e-9)
        // An item with no height: its start, never NaN.
        assertEquals(3.0, ReadingStatus.itemPosition(3, 0, 0), 1e-9)
        assertEquals(3.0, ReadingStatus.itemPosition(3, 10, 0), 1e-9)
    }

    @Test
    fun scrollPercentAtTheTopIsZero() {
        assertEquals(0, ReadingStatus.scrollPercent(top = 0.0, bottom = 5.0, total = 50))
        assertEquals(0, ReadingStatus.scrollPercent(top = -1.0, bottom = 5.0, total = 50))
    }

    @Test
    fun scrollPercentAtTheEndIsHundred() {
        // The last item's end is in view.
        assertEquals(100, ReadingStatus.scrollPercent(top = 45.0, bottom = 50.0, total = 50))
        // The footer, after the last item, is in view.
        assertEquals(100, ReadingStatus.scrollPercent(top = 46.5, bottom = 51.2, total = 50))
        // A chapter that fits on the screen.
        assertEquals(100, ReadingStatus.scrollPercent(top = 0.0, bottom = 3.0, total = 3))
        // Just short of the end is not yet 100.
        assertEquals(99, ReadingStatus.scrollPercent(top = 44.99, bottom = 49.99, total = 50))
    }

    @Test
    fun scrollPercentInTheMiddle() {
        // 50 items, 5 on screen: the top travels 45 items, so 22.5 is halfway.
        assertEquals(50, ReadingStatus.scrollPercent(top = 22.5, bottom = 27.5, total = 50))
        assertEquals(37, ReadingStatus.scrollPercent(top = 16.7, bottom = 21.7, total = 50))
    }

    @Test
    fun scrollPercentOfAnEmptyChapterIsHundred() {
        assertEquals(100, ReadingStatus.scrollPercent(top = 0.0, bottom = 0.0, total = 0))
        assertEquals(100, ReadingStatus.scrollPercent(top = 0.0, bottom = 1.0, total = -1))
    }

    @Test
    fun scrollPercentIsAlwaysWithinRange() {
        val values = listOf(Double.NaN, Double.NEGATIVE_INFINITY, -10.0, 0.0, 0.5, 3.0, 49.0, 50.0, 80.0, Double.POSITIVE_INFINITY)
        for (top in values) for (bottom in values) for (total in listOf(0, 1, 2, 50)) {
            val p = ReadingStatus.scrollPercent(top, bottom, total)
            assertTrue("$top $bottom $total -> $p", p in 0..100)
        }
    }
}
