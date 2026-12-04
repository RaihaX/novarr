package studio.visns.novarr

import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.float
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import studio.visns.novarr.api.AndroidRelease
import studio.visns.novarr.api.NovarrJson
import studio.visns.novarr.api.ServerMeta
import studio.visns.novarr.domain.AppMove
import studio.visns.novarr.domain.AppMove.Dialog

class AppMoveTest {
    private fun meta(json: String): ServerMeta = NovarrJson.decodeFromString(ServerMeta.serializer(), json)

    // Meta

    @Test
    fun metaDecodesTheNewAppWithItsPackage() {
        val m = meta(
            """{"app":"novarr","android":{"version":"1.37","build":38,"url":"https://h/app/android"},
               "android_app":{"package":"au.com.atomicinsights.novarr","version":"2.0","build":1,"url":"https://h/app/android-new",
               "size":123,"sha256":"ab","notes":["New"]}}""",
        )
        val app = m.androidApp!!
        assertEquals("au.com.atomicinsights.novarr", app.packageName)
        assertEquals(1, app.build)
        assertEquals(123L, app.size)
        assertEquals(listOf("New"), app.notes)
        assertEquals(38, m.android?.build)
        assertNull(m.android?.packageName)
    }

    @Test
    fun aMissingNullOrMalformedNewAppIsNull() {
        assertNull(meta("""{"app":"novarr"}""").androidApp)
        assertNull(meta("""{"app":"novarr","android_app":null}""").androidApp)
        assertNull(meta("""{"app":"novarr","android_app":"soon"}""").androidApp)
        assertNull(meta("""{"app":"novarr","android_app":[1]}""").androidApp)
    }

    // The successor

    @Test
    fun theSuccessorIsOnlyTheNewPackage() {
        val newApp = AndroidRelease("2.0", 1, "https://h/new", packageName = AppMove.NEW_PACKAGE)
        assertEquals(newApp, AppMove.successor(ServerMeta(androidApp = newApp)))
        assertNull(AppMove.successor(ServerMeta(androidApp = newApp.copy(packageName = "com.example.other"))))
        assertNull(AppMove.successor(ServerMeta(androidApp = newApp.copy(packageName = null))))
        assertNull(AppMove.successor(ServerMeta(androidApp = null)))
        assertNull(AppMove.successor(null))
        // The regular release never counts, whatever it says.
        assertNull(AppMove.successor(ServerMeta(android = newApp)))
    }

    // What to show

    @Test
    fun noSuccessorShowsNothing() {
        for (installed in listOf(true, false)) for (done in listOf(true, false)) for (shown in listOf(true, false)) {
            assertEquals(Dialog.NONE, AppMove.dialog(hasSuccessor = false, installed = installed, moveDone = done, shownThisStart = shown))
        }
    }

    @Test
    fun notInstalledOffersTheInstall() {
        assertEquals(Dialog.INSTALL, AppMove.dialog(hasSuccessor = true, installed = false, moveDone = false, shownThisStart = false))
    }

    @Test
    fun installedOffersToOpenIt() {
        assertEquals(Dialog.OPEN, AppMove.dialog(hasSuccessor = true, installed = true, moveDone = false, shownThisStart = false))
    }

    @Test
    fun aRememberedMoveSaysSo() {
        assertEquals(Dialog.MOVED, AppMove.dialog(hasSuccessor = true, installed = true, moveDone = true, shownThisStart = false))
    }

    @Test
    fun onlyOncePerStart() {
        assertEquals(Dialog.NONE, AppMove.dialog(hasSuccessor = true, installed = false, moveDone = false, shownThisStart = true))
        assertEquals(Dialog.NONE, AppMove.dialog(hasSuccessor = true, installed = true, moveDone = false, shownThisStart = true))
        assertEquals(Dialog.NONE, AppMove.dialog(hasSuccessor = true, installed = true, moveDone = true, shownThisStart = true))
    }

    @Test
    fun settingsRowOpensTheDialogEvenAfterOneWasShown() {
        assertEquals(Dialog.INSTALL, AppMove.requested(installed = false, moveDone = false))
        assertEquals(Dialog.OPEN, AppMove.requested(installed = true, moveDone = false))
        assertEquals(Dialog.MOVED, AppMove.requested(installed = true, moveDone = true))
    }

    @Test
    fun aRememberedMoveWithTheNewAppRemovedOffersTheInstall() {
        assertEquals(Dialog.INSTALL, AppMove.dialog(hasSuccessor = true, installed = false, moveDone = true, shownThisStart = false))
    }

    // The new app's answer

    @Test
    fun onlyMovedOrAlreadyWithOkIsRemembered() {
        assertTrue(AppMove.moveDone(resultOk = true, outcome = "moved"))
        assertTrue(AppMove.moveDone(resultOk = true, outcome = "already"))
        assertFalse(AppMove.moveDone(resultOk = true, outcome = null))
        assertFalse(AppMove.moveDone(resultOk = true, outcome = "failed"))
        assertFalse(AppMove.moveDone(resultOk = false, outcome = "moved"))
        assertFalse(AppMove.moveDone(resultOk = false, outcome = null))
    }

    // The settings handed over

    @Test
    fun serverUrlIsNotExported() = assertFalse(AppMove.exported("serverURL"))

    @Test
    fun newChaptersStateIsNotExported() {
        assertFalse(AppMove.exported("newChapters.state"))
        // Only that exact key: the switch goes.
        assertTrue(AppMove.exported("newChapters.notify"))
    }

    @Test
    fun updateKeysAreNotExportedButTheSwitchIs() {
        assertFalse(AppMove.exported("update.dismissedBuild"))
        assertFalse(AppMove.exported("update.notifiedBuild"))
        assertFalse(AppMove.exported("update.attemptedBuild"))
        assertFalse(AppMove.exported("update.unfinishedBuild"))
        assertTrue(AppMove.exported("update.notify"))
    }

    @Test
    fun sleepCoverStateIsNotExportedButTheSwitchIs() {
        assertFalse(AppMove.exported("eink.sleepCover.fingerprint"))
        assertFalse(AppMove.exported("eink.sleepCover.file"))
        assertTrue(AppMove.exported("eink.sleepCover"))
    }

    @Test
    fun checkTimesAreNotExported() = assertFalse(AppMove.exported("checks.lastRun:update"))

    @Test
    fun feedCursorIsNotExported() = assertFalse(AppMove.exported("requests.feedCursor:https://h|user-1"))

    @Test
    fun feedLastIdIsNotExported() = assertFalse(AppMove.exported("requests.feedLastId:https://h|user-1"))

    @Test
    fun unseenCountIsNotExported() = assertFalse(AppMove.exported("requests.unseen:https://h|user-1"))

    @Test
    fun declinedPositionsAreNotExported() = assertFalse(AppMove.exported("latestDeclined:https://h|user-1#5"))

    @Test
    fun everythingElseIsExported() {
        listOf(
            "deviceID", "reader.fontSize", "reader.font2", "eink.mode", "requests.notify", "authRequired:h",
            "lastUsername:h", "offered.lists:h", "mangaMode:h#3", "home.startOn", "listening.speed",
        ).forEach { assertTrue(it, AppMove.exported(it)) }
    }

    private fun entry(json: JsonObject, key: String): Pair<String, JsonPrimitive> {
        val o = json[key]!!.jsonObject
        return o["t"]!!.jsonPrimitive.content to o["v"]!!.jsonPrimitive
    }

    @Test
    fun aStringIsTyped() {
        val (t, v) = entry(AppMove.prefsJson(mapOf("reader.theme" to "SEPIA")), "reader.theme")
        assertEquals("string", t)
        assertTrue(v.isString)
        assertEquals("SEPIA", v.content)
    }

    @Test
    fun aBooleanIsTyped() {
        val (t, v) = entry(AppMove.prefsJson(mapOf("reader.justify" to true)), "reader.justify")
        assertEquals("boolean", t)
        assertEquals(true, v.boolean)
        assertFalse(v.isString)
    }

    @Test
    fun anIntIsTyped() {
        val (t, v) = entry(AppMove.prefsJson(mapOf("listening.skipBack" to 15)), "listening.skipBack")
        assertEquals("int", t)
        assertEquals(15, v.int)
    }

    @Test
    fun aLongIsTyped() {
        val (t, v) = entry(AppMove.prefsJson(mapOf("someLong" to 5_000_000_000L)), "someLong")
        assertEquals("long", t)
        assertEquals(5_000_000_000L, v.long)
    }

    @Test
    fun aFloatIsTyped() {
        val (t, v) = entry(AppMove.prefsJson(mapOf("reader.fontSize" to 21.5f)), "reader.fontSize")
        assertEquals("float", t)
        assertEquals(21.5f, v.float)
    }

    @Test
    fun otherTypesAndExcludedKeysAreLeftOut() {
        val json = AppMove.prefsJson(
            mapOf(
                "a.set" to setOf("x", "y"),
                "a.double" to 1.5,
                "a.null" to null,
                "serverURL" to "https://h",
                "update.dismissedBuild" to 37,
                "update.notify" to false,
                "deviceID" to "abc",
            ),
        )
        assertEquals(setOf("update.notify", "deviceID"), json.keys)
    }

    @Test
    fun theJsonReadsBack() {
        val text = AppMove.prefsJson(mapOf("reader.fontSize" to 19f, "eink.sleepCover" to true)).toString()
        val back = NovarrJson.parseToJsonElement(text).jsonObject
        assertEquals("float", back["reader.fontSize"]!!.jsonObject["t"]!!.jsonPrimitive.content)
        assertEquals("boolean", back["eink.sleepCover"]!!.jsonObject["t"]!!.jsonPrimitive.content)
        assertEquals(true, back["eink.sleepCover"]!!.jsonObject["v"]!!.jsonPrimitive.boolean)
    }

    // The downloaded file

    @Test
    fun theArchiveMustBeTheNewPackageSignedTheSame() {
        val own = listOf(byteArrayOf(1, 2, 3))
        assertTrue(AppMove.archiveMatches(AppMove.NEW_PACKAGE, listOf(byteArrayOf(1, 2, 3)), own))
        assertFalse(AppMove.archiveMatches("studio.visns.novarr", listOf(byteArrayOf(1, 2, 3)), own))
        assertFalse(AppMove.archiveMatches(null, listOf(byteArrayOf(1, 2, 3)), own))
        assertFalse(AppMove.archiveMatches(AppMove.NEW_PACKAGE, listOf(byteArrayOf(9)), own))
        assertFalse(AppMove.archiveMatches(AppMove.NEW_PACKAGE, listOf(byteArrayOf(1, 2, 3), byteArrayOf(9)), own))
        assertFalse(AppMove.archiveMatches(AppMove.NEW_PACKAGE, null, own))
        assertFalse(AppMove.archiveMatches(AppMove.NEW_PACKAGE, emptyList(), own))
        assertFalse(AppMove.archiveMatches(AppMove.NEW_PACKAGE, listOf(byteArrayOf(1, 2, 3)), null))
    }
}
