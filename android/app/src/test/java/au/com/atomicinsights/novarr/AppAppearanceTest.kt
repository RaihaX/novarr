package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.domain.AppAppearance

class AppAppearanceTest {
    @Test
    fun systemFollowsAndroidAndTheOthersDoNot() {
        assertTrue(AppAppearance.SYSTEM.isDark(systemDark = true))
        assertFalse(AppAppearance.SYSTEM.isDark(systemDark = false))
        assertFalse(AppAppearance.LIGHT.isDark(systemDark = true))
        assertTrue(AppAppearance.DARK.isDark(systemDark = false))
    }

    @Test
    fun storedNamesAndTheDefault() {
        AppAppearance.entries.forEach { assertEquals(it, AppAppearance.from(it.name)) }
        assertEquals(AppAppearance.SYSTEM, AppAppearance.from(null))
        assertEquals(AppAppearance.SYSTEM, AppAppearance.from("sepia"))
        assertEquals(listOf("System", "Light", "Dark"), AppAppearance.entries.map { it.title })
    }
}
