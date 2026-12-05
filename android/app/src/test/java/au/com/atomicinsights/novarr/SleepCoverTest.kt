package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.SleepCover
import au.com.atomicinsights.novarr.domain.SleepCover.Rect
import au.com.atomicinsights.novarr.domain.SleepCover.Size

class SleepCoverTest {
    private val panel = Size(1264, 1680)

    @Test
    fun supportedOnOnyxFromAndroid11OrInDebug() {
        assertTrue(SleepCover.supported("ONYX", "MAX3", 31, debug = false))
        assertTrue(SleepCover.supported("Unknown", "onyx", 30, debug = false))
        assertFalse(SleepCover.supported("ONYX", "ONYX", 29, debug = false))
        assertFalse(SleepCover.supported("Google", "google", 34, debug = false))
        assertTrue(SleepCover.supported("Google", "google", 26, debug = true))
        assertFalse(SleepCover.supported(null, null, 34, debug = false))
    }

    @Test
    fun fingerprintChangesWithBookCoverAndPanel() {
        val base = SleepCover.fingerprint(7, "https://x/c.jpg", panel)
        assertEquals(base, SleepCover.fingerprint(7, "https://x/c.jpg", Size(1264, 1680)))
        assertNotEquals(base, SleepCover.fingerprint(8, "https://x/c.jpg", panel))
        assertNotEquals(base, SleepCover.fingerprint(7, "https://x/d.jpg", panel))
        assertNotEquals(base, SleepCover.fingerprint(7, "https://x/c.jpg", Size(1072, 1448)))
        assertNotEquals(base, SleepCover.fingerprint(7, null, panel))
    }

    @Test
    fun publishesOnlyWhenOnSupportedAndNew() {
        val print = SleepCover.fingerprint(7, "c", panel)
        assertTrue(SleepCover.shouldPublish(true, true, print, null))
        assertTrue(SleepCover.shouldPublish(true, true, print, SleepCover.fingerprint(8, "c", panel)))
        assertFalse(SleepCover.shouldPublish(true, true, print, print))
        assertFalse(SleepCover.shouldPublish(false, true, print, null))
        assertFalse(SleepCover.shouldPublish(true, false, print, null))
    }

    @Test
    fun panelIsPortrait() {
        assertEquals(Size(1264, 1680), SleepCover.portrait(1680, 1264))
        assertEquals(Size(1264, 1680), SleepCover.portrait(1264, 1680))
        assertEquals(Size(1000, 1000), SleepCover.portrait(1000, 1000))
    }

    @Test
    fun portraitCoverFillsTheWidthOrHeight() {
        // 2:3 cover on 1264x1680: height-limited (1680 * 2/3 = 1120 wide), centred across.
        assertEquals(Rect(72, 0, 1120, 1680), SleepCover.fit(Size(400, 600), panel))
        // A narrower panel than the cover's ratio: width-limited, centred down.
        assertEquals(Rect(0, 140, 1000, 1500), SleepCover.fit(Size(800, 1200), Size(1000, 1780)))
    }

    @Test
    fun landscapeCoverIsWidthLimitedAndCentredVertically() {
        assertEquals(Rect(0, 524, 1264, 632), SleepCover.fit(Size(1000, 500), panel))
    }

    @Test
    fun squareCover() {
        assertEquals(Rect(0, 208, 1264, 1264), SleepCover.fit(Size(500, 500), panel))
    }

    @Test
    fun smallCoverIsScaledUpToFitAndBigOneDown() {
        assertEquals(Rect(72, 0, 1120, 1680), SleepCover.fit(Size(100, 150), panel))
        assertEquals(Rect(72, 0, 1120, 1680), SleepCover.fit(Size(4000, 6000), panel))
    }

    @Test
    fun fitStaysInsideThePanel() {
        for ((w, h) in listOf(1 to 10_000, 10_000 to 1, 333 to 777, 1263 to 1681, 3 to 7)) {
            val r = SleepCover.fit(Size(w, h), panel)!!
            assertTrue(r.left >= 0 && r.top >= 0)
            assertTrue(r.width >= 1 && r.height >= 1)
            assertTrue(r.left + r.width <= panel.width && r.top + r.height <= panel.height)
        }
    }

    @Test
    fun zeroSizesFitNothing() {
        assertNull(SleepCover.fit(Size(0, 600), panel))
        assertNull(SleepCover.fit(Size(400, 0), panel))
        assertNull(SleepCover.fit(Size(400, 600), Size(0, 1680)))
        assertNull(SleepCover.fit(Size(400, 600), Size(1264, 0)))
        assertNull(SleepCover.fit(Size(-1, 600), panel))
    }

    @Test
    fun fileNamesAreNewAndOurs() {
        assertEquals("novarr-sleep-1764633600000.png", SleepCover.fileName(1_764_633_600_000))
        assertEquals("novarr-sleep-1764633600000.jpg", SleepCover.fileName(1_764_633_600_000, jpeg = true))
        assertEquals("novarr-sleep-0000000000042.png", SleepCover.fileName(42))
        assertTrue(SleepCover.isOurs(SleepCover.fileName(1_764_633_600_000)))
        assertTrue(SleepCover.isOurs(SleepCover.fileName(1_764_633_600_000, jpeg = true)))
        assertFalse(SleepCover.isOurs("novarr-sleep-176463360000.png"))
        assertFalse(SleepCover.isOurs("novarr-sleep-17646336000000.png"))
        assertFalse(SleepCover.isOurs("novarr-sleep-1764633600000.jpeg"))
        assertFalse(SleepCover.isOurs("writing-novarr-sleep-1764633600000.png"))
        assertFalse(SleepCover.isOurs("IMG_0001.png"))
        assertFalse(SleepCover.isOurs("novarr-sleep-1764633600000.png.bak"))
    }

    @Test
    fun staleKeepsCurrentAndPreviousAndLeavesOthersAlone() {
        val names = listOf(
            "novarr-sleep-1000000000001.png",
            "novarr-sleep-1000000000002.jpg",
            "novarr-sleep-1000000000003.png",
            "novarr-sleep-1000000000004.png",
            "holiday.png",
            "writing-novarr-sleep-1000000000005.png",
            "Novarr",
        )
        assertEquals(
            listOf("novarr-sleep-1000000000001.png", "novarr-sleep-1000000000002.jpg"),
            SleepCover.stale(names, current = "novarr-sleep-1000000000004.png", previous = "novarr-sleep-1000000000003.png"),
        )
        // No previous one (the first hand-over): only the current one stays.
        assertEquals(
            listOf("novarr-sleep-1000000000001.png", "novarr-sleep-1000000000002.jpg", "novarr-sleep-1000000000003.png"),
            SleepCover.stale(names, current = "novarr-sleep-1000000000004.png", previous = null),
        )
        assertEquals(emptyList<String>(), SleepCover.stale(emptyList(), "novarr-sleep-1000000000004.png", null))
    }

    @Test
    fun aStandInIsNotTheCoversFingerprintSoTheCoverIsStillHandedOverLater() {
        val print = SleepCover.fingerprint(7, "https://x.test/c.jpg", SleepCover.Size(1264, 1680))
        val standIn = SleepCover.standIn(print)
        assertNotEquals(print, standIn)
        assertEquals(standIn, SleepCover.standIn(print))
        // The title was shown last: the cover is still due, the title is not shown again.
        assertTrue(SleepCover.shouldPublish(enabled = true, supported = true, fingerprint = print, lastFingerprint = standIn))
        assertFalse(SleepCover.shouldPublish(enabled = true, supported = true, fingerprint = standIn, lastFingerprint = standIn))
    }
}
