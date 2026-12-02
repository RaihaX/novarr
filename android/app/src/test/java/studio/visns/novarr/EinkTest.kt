package studio.visns.novarr

import android.view.KeyEvent
import androidx.datastore.preferences.core.PreferenceDataStoreFactory
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import studio.visns.novarr.domain.Eink
import studio.visns.novarr.domain.EinkMode
import studio.visns.novarr.domain.FullRefresh
import studio.visns.novarr.domain.LauncherIcon
import studio.visns.novarr.domain.SharpText
import studio.visns.novarr.domain.PageKeyMap
import studio.visns.novarr.domain.TextReadingMode
import studio.visns.novarr.store.AppPrefs

class EinkTest {
    @Test
    fun autoIsOnForOnyxOnly() {
        assertTrue(Eink.resolve(EinkMode.AUTO, "ONYX", "MAX3"))
        assertTrue(Eink.resolve(EinkMode.AUTO, "onyx", null))
        assertTrue(Eink.resolve(EinkMode.AUTO, "Unknown", "Onyx"))
        assertTrue(Eink.resolve(EinkMode.AUTO, null, "ONYX"))
        assertFalse(Eink.resolve(EinkMode.AUTO, "Google", "google"))
        assertFalse(Eink.resolve(EinkMode.AUTO, "onyx international", "boox"))
        assertFalse(Eink.resolve(EinkMode.AUTO, null, null))
    }

    @Test
    fun onAndOffIgnoreTheDevice() {
        assertTrue(Eink.resolve(EinkMode.ON, "Google", "google"))
        assertTrue(Eink.resolve(EinkMode.ON, null, null))
        assertFalse(Eink.resolve(EinkMode.OFF, "ONYX", "ONYX"))
    }

    @Test
    fun unknownStoredModeIsAuto() {
        assertEquals(EinkMode.AUTO, EinkMode.from(null))
        assertEquals(EinkMode.AUTO, EinkMode.from("sometimes"))
        assertEquals(EinkMode.OFF, EinkMode.from("OFF"))
    }

    @Test
    fun bolderTextFollowsTheModeUntilChosen() {
        assertTrue(Eink.bolderText(null, eink = true))
        assertFalse(Eink.bolderText(null, eink = false))
        assertFalse(Eink.bolderText(false, eink = true))
        assertTrue(Eink.bolderText(true, eink = false))
    }

    @Test
    fun statusLineAndSharperTextFollowTheModeUntilChosen() {
        assertTrue(Eink.statusLine(null, eink = true))
        assertFalse(Eink.statusLine(null, eink = false))
        assertFalse(Eink.statusLine(false, eink = true))
        assertTrue(Eink.statusLine(true, eink = false))
        assertTrue(Eink.sharperText(null, eink = true))
        assertFalse(Eink.sharperText(null, eink = false))
        assertFalse(Eink.sharperText(false, eink = true))
        assertTrue(Eink.sharperText(true, eink = false))
    }

    /** Applies a 4x5 matrix (Android's layout, 0..255) to one RGBA colour, clamping like the colour filter. */
    private fun applyMatrix(m: FloatArray, rgba: FloatArray): FloatArray = FloatArray(4) { row ->
        val v = (0 until 4).sumOf { (m[row * 5 + it] * rgba[it]).toDouble() } + m[row * 5 + 4]
        v.toFloat().coerceIn(0f, 255f)
    }

    @Test
    fun sharpTextSteepensAlphaOnly() {
        val m = SharpText.matrix()
        assertEquals(20, m.size)
        fun alpha(a: Float) = applyMatrix(m, floatArrayOf(10f, 120f, 240f, a))[3]
        // Alpha 0 stays 0, alpha 1 stays 1, the pivot stays where it is.
        assertEquals(0f, alpha(0f), 0.001f)
        assertEquals(255f, alpha(255f), 0.001f)
        assertEquals(255f * SharpText.PIVOT, alpha(255f * SharpText.PIVOT), 0.01f)
        // Lighter edges fade out, darker ones go solid, in between it is steeper.
        assertEquals(0f, alpha(255f * 0.2f), 0.001f)
        assertEquals(255f, alpha(255f * 0.8f), 0.001f)
        assertEquals(255f * 0.7f, alpha(255f * 0.5f), 0.01f)
        // Red, green and blue are untouched.
        val out = applyMatrix(m, floatArrayOf(10f, 120f, 240f, 100f))
        assertEquals(10f, out[0], 0f)
        assertEquals(120f, out[1], 0f)
        assertEquals(240f, out[2], 0f)
        // The alpha row is [0, 0, 0, gain, 255 * pivot * (1 - gain)].
        assertEquals(listOf(0f, 0f, 0f, SharpText.GAIN, 255f * SharpText.PIVOT * (1f - SharpText.GAIN)), m.slice(15 until 20))
        assertEquals(3.0f, SharpText.GAIN, 0f)
        assertEquals(0.4f, SharpText.PIVOT, 0f)
    }

    @Test
    fun sharpTextWithGainOneIsTheIdentity() {
        val identity = floatArrayOf(1f, 0f, 0f, 0f, 0f, 0f, 1f, 0f, 0f, 0f, 0f, 0f, 1f, 0f, 0f, 0f, 0f, 0f, 1f, 0f)
        assertTrue(identity.contentEquals(SharpText.matrix(gain = 1f, pivot = 0.4f)))
        assertTrue(identity.contentEquals(SharpText.matrix(gain = 1f, pivot = 0.9f)))
    }

    @Test
    fun fullRefreshEveryNTurns() {
        var count = 0
        val refreshes = (1..20).map { FullRefresh.turn(count, 5).also { count = it.count }.refresh }
        // Turns 5, 10, 15 and 20 refresh; the count starts again from zero each time.
        assertEquals(listOf(5, 10, 15, 20), refreshes.withIndex().filter { it.value }.map { it.index + 1 })
        assertEquals(0, count)
        assertEquals(FullRefresh.Turn(1, false), FullRefresh.turn(0, 5))
        assertEquals(FullRefresh.Turn(0, true), FullRefresh.turn(4, 5))
    }

    @Test
    fun fullRefreshNeverWhenOff() {
        assertEquals(FullRefresh.Turn(0, false), FullRefresh.turn(0, 0))
        assertEquals(FullRefresh.Turn(0, false), FullRefresh.turn(7, 0))
        assertEquals(FullRefresh.Turn(0, false), FullRefresh.turn(3, -5))
        assertEquals(listOf(0, 5, 10, 20), FullRefresh.CHOICES)
    }

    @Test
    fun fullRefreshFollowsAChangedInterval() {
        // 15 turns into 20, lowered to 10: the next turn refreshes.
        assertEquals(FullRefresh.Turn(0, true), FullRefresh.turn(15, 10))
        // 3 turns into 5, raised to 20: it keeps counting.
        assertEquals(FullRefresh.Turn(4, false), FullRefresh.turn(3, 20))
        // Every turn.
        assertEquals(FullRefresh.Turn(0, true), FullRefresh.turn(0, 1))
        // A negative count (never stored, but) counts from zero.
        assertEquals(FullRefresh.Turn(1, false), FullRefresh.turn(-3, 5))
    }

    @Test
    fun keyCodesMatchAndroid() {
        assertEquals(KeyEvent.KEYCODE_PAGE_DOWN, PageKeyMap.PAGE_DOWN)
        assertEquals(KeyEvent.KEYCODE_PAGE_UP, PageKeyMap.PAGE_UP)
        assertEquals(KeyEvent.KEYCODE_DPAD_RIGHT, PageKeyMap.DPAD_RIGHT)
        assertEquals(KeyEvent.KEYCODE_DPAD_LEFT, PageKeyMap.DPAD_LEFT)
        assertEquals(KeyEvent.KEYCODE_DPAD_DOWN, PageKeyMap.DPAD_DOWN)
        assertEquals(KeyEvent.KEYCODE_DPAD_UP, PageKeyMap.DPAD_UP)
        assertEquals(KeyEvent.KEYCODE_SPACE, PageKeyMap.SPACE)
        assertEquals(KeyEvent.KEYCODE_VOLUME_DOWN, PageKeyMap.VOLUME_DOWN)
        assertEquals(KeyEvent.KEYCODE_VOLUME_UP, PageKeyMap.VOLUME_UP)
    }

    @Test
    fun pageKeysMapToDirections() {
        listOf(PageKeyMap.PAGE_DOWN, PageKeyMap.DPAD_RIGHT, PageKeyMap.DPAD_DOWN, PageKeyMap.SPACE).forEach {
            assertEquals(true, PageKeyMap.direction(it, shift = false, volumeKeys = false))
        }
        listOf(PageKeyMap.PAGE_UP, PageKeyMap.DPAD_LEFT, PageKeyMap.DPAD_UP).forEach {
            assertEquals(false, PageKeyMap.direction(it, shift = false, volumeKeys = false))
        }
        // Shift+space goes back; shift doesn't change the other keys.
        assertEquals(false, PageKeyMap.direction(PageKeyMap.SPACE, shift = true, volumeKeys = false))
        assertEquals(true, PageKeyMap.direction(PageKeyMap.PAGE_DOWN, shift = true, volumeKeys = false))
        // Anything else is left to the system.
        assertNull(PageKeyMap.direction(KeyEvent.KEYCODE_ENTER, shift = false, volumeKeys = true))
        assertNull(PageKeyMap.direction(KeyEvent.KEYCODE_A, shift = false, volumeKeys = true))
    }

    @Test
    fun volumeKeysOnlyWhenAllowed() {
        assertEquals(true, PageKeyMap.direction(PageKeyMap.VOLUME_DOWN, shift = false, volumeKeys = true))
        assertEquals(false, PageKeyMap.direction(PageKeyMap.VOLUME_UP, shift = false, volumeKeys = true))
        assertNull(PageKeyMap.direction(PageKeyMap.VOLUME_DOWN, shift = false, volumeKeys = false))
        assertNull(PageKeyMap.direction(PageKeyMap.VOLUME_UP, shift = false, volumeKeys = false))
    }

    @Test
    fun volumeKeysDefaultAsBeforeOutsideEink() {
        // Untouched: the novel Pages mode only (as in 1.7), or every mode on e-ink.
        assertTrue(PageKeyMap.volumeKeys(null, eink = false, novelPaged = true))
        assertFalse(PageKeyMap.volumeKeys(null, eink = false, novelPaged = false))
        assertTrue(PageKeyMap.volumeKeys(null, eink = true, novelPaged = false))
        // The switch wins once touched.
        assertFalse(PageKeyMap.volumeKeys(false, eink = true, novelPaged = true))
        assertTrue(PageKeyMap.volumeKeys(true, eink = false, novelPaged = false))
    }

    @Test
    fun keyDirectionIgnoresReadingDirection() {
        // There is no reading-direction input: forward is the next page in right-to-left manga too,
        // where the reader's turn(true) moves the pager to the next index.
        assertEquals(PageKeyMap.direction(PageKeyMap.DPAD_RIGHT, false, false), PageKeyMap.direction(PageKeyMap.PAGE_DOWN, false, false))
        assertEquals(true, PageKeyMap.direction(PageKeyMap.DPAD_RIGHT, false, false))
    }

    @Test
    fun scrollStepIsAScreenLessTheOverlap() {
        assertEquals(1700, PageKeyMap.scrollStep(1800, 100))
        // A huge overlap still moves at least half a screen.
        assertEquals(400, PageKeyMap.scrollStep(800, 700))
        assertEquals(800, PageKeyMap.scrollStep(800, -5))
        // Never zero, so a press always moves.
        assertEquals(1, PageKeyMap.scrollStep(0, 48))
        assertEquals(1, PageKeyMap.scrollStep(1, 0))
    }
}

class EinkPrefsTest {
    private fun withPrefs(block: suspend (AppPrefs) -> Unit) = runBlocking {
        val dir = Files.createTempDirectory("prefs").toFile()
        val scope = CoroutineScope(Dispatchers.IO + SupervisorJob())
        try {
            block(AppPrefs(PreferenceDataStoreFactory.create(scope = scope) { File(dir, "novarr.preferences_pb") }))
        } finally {
            scope.cancel()
        }
    }

    @Test
    fun modeDefaultsToAuto() = withPrefs { prefs ->
        assertEquals(EinkMode.AUTO, prefs.einkMode.first())
        prefs.setEinkMode(EinkMode.OFF)
        assertEquals(EinkMode.OFF, prefs.einkMode.first())
    }

    @Test
    fun einkDefaultsApplyOnce() = withPrefs { prefs ->
        assertTrue(prefs.applyEinkDefaultsOnce())
        val settings = prefs.readerSettings.first()
        assertEquals(TextReadingMode.PAGES, settings.mode)
        assertFalse(settings.keepScreenOn)
        // The reader changes them back: never applied again.
        prefs.updateReader { it.copy(mode = TextReadingMode.SCROLL, keepScreenOn = true) }
        assertFalse(prefs.applyEinkDefaultsOnce())
        assertEquals(TextReadingMode.SCROLL, prefs.readerSettings.first().mode)
        assertTrue(prefs.readerSettings.first().keepScreenOn)
    }

    @Test
    fun einkDefaultsKeepAChosenScreenSetting() = withPrefs { prefs ->
        prefs.updateReader { it.copy(keepScreenOn = false) }
        prefs.updateReader { it.copy(keepScreenOn = true) }
        assertTrue(prefs.applyEinkDefaultsOnce())
        assertTrue(prefs.readerSettings.first().keepScreenOn)
        assertEquals(TextReadingMode.PAGES, prefs.readerSettings.first().mode)
    }

    @Test
    fun bolderTextIsStoredOnlyOnceChosen() = withPrefs { prefs ->
        assertNull(prefs.readerSettings.first().bolder)
        prefs.updateReader { it.copy(fontSize = 21f) }
        assertNull(prefs.readerSettings.first().bolder)
        prefs.updateReader { it.copy(bolder = false) }
        assertEquals(false, prefs.readerSettings.first().bolder)
        prefs.updateReader { it.copy(fontSize = 22f) }
        assertEquals(false, prefs.readerSettings.first().bolder)
    }

    @Test
    fun statusLineSharperAndRefreshAreStoredOnlyOnceChosen() = withPrefs { prefs ->
        val fresh = prefs.readerSettings.first()
        assertNull(fresh.statusLine)
        assertNull(fresh.sharper)
        assertEquals(0, fresh.refreshEvery)
        prefs.updateReader { it.copy(fontSize = 21f) }
        assertNull(prefs.readerSettings.first().statusLine)
        assertNull(prefs.readerSettings.first().sharper)
        prefs.updateReader { it.copy(statusLine = false, sharper = true, refreshEvery = 10) }
        prefs.updateReader { it.copy(fontSize = 22f) }
        val chosen = prefs.readerSettings.first()
        assertEquals(false, chosen.statusLine)
        assertEquals(true, chosen.sharper)
        assertEquals(10, chosen.refreshEvery)
    }

    @Test
    fun lightIconFollowsTheDeviceUntilChosen() {
        assertTrue(Eink.lightIcon(null, onyx = true))
        assertFalse(Eink.lightIcon(null, onyx = false))
        assertFalse(Eink.lightIcon(false, onyx = true))
        assertTrue(Eink.lightIcon(true, onyx = false))
    }

    @Test
    fun launcherIconSwitchesOnlyWhenItDiffers() {
        // Already as wanted: nothing to call.
        assertNull(LauncherIcon.plan(light = false, standardEnabled = true, lightEnabled = false))
        assertNull(LauncherIcon.plan(light = true, standardEnabled = false, lightEnabled = true))
        // To light, and back: the wanted one is enabled, the other disabled.
        assertEquals(
            LauncherIcon.Switch(enable = LauncherIcon.LIGHT, disable = LauncherIcon.STANDARD),
            LauncherIcon.plan(light = true, standardEnabled = true, lightEnabled = false),
        )
        assertEquals(
            LauncherIcon.Switch(enable = LauncherIcon.STANDARD, disable = LauncherIcon.LIGHT),
            LauncherIcon.plan(light = false, standardEnabled = false, lightEnabled = true),
        )
        // A half-done switch (both on, or both off) is repaired.
        assertEquals(
            LauncherIcon.Switch(enable = LauncherIcon.LIGHT, disable = LauncherIcon.STANDARD),
            LauncherIcon.plan(light = true, standardEnabled = true, lightEnabled = true),
        )
        assertEquals(
            LauncherIcon.Switch(enable = LauncherIcon.STANDARD, disable = LauncherIcon.LIGHT),
            LauncherIcon.plan(light = false, standardEnabled = false, lightEnabled = false),
        )
        assertEquals(
            LauncherIcon.Switch(enable = LauncherIcon.STANDARD, disable = LauncherIcon.LIGHT),
            LauncherIcon.plan(light = false, standardEnabled = true, lightEnabled = true),
        )
    }

    @Test
    fun lightIconIsUnsetUntilChosen() = withPrefs { prefs ->
        assertNull(prefs.lightIcon.first())
        prefs.setLightIcon(false)
        assertEquals(false, prefs.lightIcon.first())
        prefs.setLightIcon(true)
        assertEquals(true, prefs.lightIcon.first())
    }

    @Test
    fun volumeKeysSwitchIsUnsetUntilTouched() = withPrefs { prefs ->
        assertNull(prefs.volumeKeys.first())
        prefs.setVolumeKeys(false)
        assertEquals(false, prefs.volumeKeys.first())
    }
}
