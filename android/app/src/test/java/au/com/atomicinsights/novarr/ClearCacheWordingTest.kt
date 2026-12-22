package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.ClearCacheWording

class ClearCacheWordingTest {
    @Test
    fun namesDownloadedAudiobooksWithTheirSize() {
        assertEquals(
            "Offline chapters and 3 downloaded audiobooks (2.1 GB) will be removed from this device and need to be downloaded again.",
            ClearCacheWording.dialog(3, "2.1 GB"),
        )
        assertTrue(ClearCacheWording.dialog(1, "300 MB").contains("1 downloaded audiobook (300 MB) will"))
        assertTrue(ClearCacheWording.note(3, "2.1 GB").contains("3 downloaded audiobooks (2.1 GB)"))
    }

    @Test
    fun saysNothingOfAudiobooksWhenThereAreNone() {
        assertEquals("Offline chapters will need to be downloaded again.", ClearCacheWording.dialog(0, "0 B"))
        assertFalse(ClearCacheWording.note(0, "0 B").contains("audiobook"))
    }
}
