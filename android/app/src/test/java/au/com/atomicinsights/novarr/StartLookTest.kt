package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Test
import au.com.atomicinsights.novarr.domain.AppAppearance
import au.com.atomicinsights.novarr.ui.theme.StartLook

/** The window shown before the app draws follows "Appearance"; only System follows the phone. */
class StartLookTest {
    @Test
    fun theChoiceDecidesTheWindow() {
        assertEquals(R.style.Theme_Novarr_Dark, StartLook.theme(AppAppearance.DARK, eink = false))
        assertEquals(R.style.Theme_Novarr_Light, StartLook.theme(AppAppearance.LIGHT, eink = false))
        assertEquals(R.style.Theme_Novarr, StartLook.theme(AppAppearance.SYSTEM, eink = false))
    }

    @Test
    fun eInkIsLightWhateverTheChoice() {
        AppAppearance.entries.forEach { assertEquals(R.style.Theme_Novarr_Light, StartLook.theme(it, eink = true)) }
    }
}
