package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import au.com.atomicinsights.novarr.domain.SettingsSections
import au.com.atomicinsights.novarr.domain.SettingsSections.Section

/** Settings' list of sections and the line under each. */
class SettingsSectionsTest {
    @Test
    fun listeningOnlyWithAudiobooks() {
        assertEquals(Section.entries.toList(), SettingsSections.visible(audiobooks = true))
        assertEquals(
            listOf(Section.SERVER, Section.HOME, Section.READING, Section.DISPLAY, Section.NOTIFICATIONS, Section.OFFLINE, Section.ABOUT),
            SettingsSections.visible(audiobooks = false),
        )
    }

    @Test
    fun notificationsHiddenWhenItHasNoSwitch() {
        // The Google Play build on a server offering neither requests nor new chapters.
        assertEquals(
            listOf(Section.SERVER, Section.HOME, Section.READING, Section.DISPLAY, Section.LISTENING, Section.OFFLINE, Section.ABOUT),
            SettingsSections.visible(audiobooks = true, notifications = false),
        )
        assertEquals(Section.entries.toList(), SettingsSections.visible(audiobooks = true, notifications = true))
    }

    @Test
    fun routesNameTheirSection() {
        Section.entries.forEach { assertEquals(it, Section.from(it.name)) }
        assertNull(Section.from("DOWNLOADS"))
        assertNull(Section.from(null))
    }

    @Test
    fun serverIsServerAndAccountOnlyWhenSignedIn() {
        assertEquals("Server & account", SettingsSections.title(Section.SERVER, signedIn = true))
        assertEquals("Server", SettingsSections.title(Section.SERVER, signedIn = false))
        assertEquals("Home", SettingsSections.title(Section.HOME, signedIn = true))
    }

    @Test
    fun summaries() {
        assertEquals("10.0.2.2:8150 · Connected", SettingsSections.serverSummary("http://10.0.2.2:8150/", reachable = true))
        assertEquals("Not set · Unreachable", SettingsSections.serverSummary(null, reachable = false))
        assertEquals("Start on Library · Continue off", SettingsSections.homeSummary("Library", showContinue = false))
        // Untouched volume keys show on, as the switch does.
        assertEquals("Reader defaults · Volume keys turn pages on", SettingsSections.readingSummary(null))
        assertEquals("Reader defaults · Volume keys turn pages off", SettingsSections.readingSummary(false))
        assertEquals("Appearance System · E-ink mode Auto", SettingsSections.displaySummary("System", "Auto"))
        assertEquals("App updates on", SettingsSections.notificationsSummary(true, null, null))
        assertEquals("App updates off · Requests on · New chapters off", SettingsSections.notificationsSummary(false, true, false))
        // The Google Play build: no app-update switch, so no word about updates.
        assertEquals("Requests on · New chapters off", SettingsSections.notificationsSummary(null, true, false))
        assertEquals("Skip back 15 s, forward 30 s · Wi-Fi only downloads", SettingsSections.listeningSummary(15, 30, true))
        assertEquals("Skip back 10 s, forward 10 s", SettingsSections.listeningSummary(10, 10, false))
        assertEquals("Version 2.4.0 · Update available", SettingsSections.aboutSummary("2.4.0", true))
        assertEquals("Version 2.4.0", SettingsSections.aboutSummary("2.4.0", false))
    }

    @Test
    fun offlineSaysWaitingUpdatesFirst() {
        assertEquals("Downloaded … · All saved data …", SettingsSections.offlineSummary(null, null, 0))
        assertEquals("Downloaded 12 MB · All saved data 40 MB", SettingsSections.offlineSummary("12 MB", "40 MB", 0))
        assertEquals("1 reading update waiting to sync · Downloaded 12 MB · All saved data 40 MB", SettingsSections.offlineSummary("12 MB", "40 MB", 1))
        assertEquals("3 reading updates waiting to sync · Downloaded 12 MB · All saved data 40 MB", SettingsSections.offlineSummary("12 MB", "40 MB", 3))
    }

    @Test
    fun privacyPageOfTheConnectedServer() {
        assertEquals("http://10.0.2.2:8150/privacy", SettingsSections.privacyUrl("http://10.0.2.2:8150"))
        assertEquals("https://books.example.com/privacy", SettingsSections.privacyUrl("https://books.example.com/"))
        assertEquals(null, SettingsSections.privacyUrl(null))
    }
}
