package au.com.atomicinsights.novarr

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import au.com.atomicinsights.novarr.api.AuthUser
import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ServerMeta
import au.com.atomicinsights.novarr.domain.AppMove
import au.com.atomicinsights.novarr.domain.AppMove.Plan
import au.com.atomicinsights.novarr.domain.AppMove.PrefEntry
import au.com.atomicinsights.novarr.domain.AppUpdate
import au.com.atomicinsights.novarr.store.Credential

class AppMoveTest {
    private val me = "au.com.atomicinsights.novarr"

    private fun meta(appJson: String?): ServerMeta {
        val app = appJson?.let { ""","android_app":$it""" } ?: ""
        return NovarrJson.decodeFromString(
            ServerMeta.serializer(),
            """{"app":"novarr","api_version":1,"android":{"version":"9.9","build":999,"url":"https://host/app/android"}$app}""",
        )
    }

    private fun appRelease(pkg: String, build: Int) =
        """{"package":"$pkg","version":"1.40","build":$build,"url":"https://host/app/android-app","size":10,"sha256":"ab","notes":["x"]}"""

    private fun offered(meta: ServerMeta, installed: Int = 39): Boolean =
        AppUpdate.available(AppUpdate.ownRelease(meta, me, true), installed)

    // Update channel

    @Test
    fun missingAppReleaseOffersNothingAndNeverFallsBackToTheOldAppsKey() {
        // "android" (the old app's, build 999) is there; this app ignores it.
        assertNull(AppUpdate.ownRelease(meta(null), me, true))
        assertNull(AppUpdate.ownRelease(meta("null"), me, true))
        assertNull(AppUpdate.ownRelease(meta("\"yes\""), me, true))
        assertNull(AppUpdate.ownRelease(null, me, true))
        assertFalse(offered(meta(null)))
    }

    @Test
    fun anotherPackagesReleaseOffersNothing() {
        assertNull(AppUpdate.ownRelease(meta(appRelease("studio.visns.novarr", 50)), me, true))
        assertFalse(offered(meta(appRelease("studio.visns.novarr", 50))))
        // A release without a package is not this app's either.
        assertNull(AppUpdate.ownRelease(meta("""{"version":"1.40","build":50,"url":"https://host/x"}"""), me, true))
    }

    @Test
    fun ownPackageWithAHigherBuildIsAnUpdate() {
        val release = AppUpdate.ownRelease(meta(appRelease(me, 40)), me, true)
        assertEquals(me, release?.packageName)
        assertEquals(40, release?.build)
        assertEquals(listOf("x"), release?.notes)
        assertTrue(offered(meta(appRelease(me, 40))))
    }

    @Test
    fun selfUpdateOffOffersNothingEvenForANewerOwnRelease() {
        // The Google Play build (BuildConfig.SELF_UPDATE false): Play updates it.
        assertNull(AppUpdate.ownRelease(meta(appRelease(me, 40)), me, false))
        assertNull(AppUpdate.ownRelease(meta(appRelease(me, 999)), me, false))
        assertNull(AppUpdate.ownRelease(null, me, false))
        assertFalse(AppUpdate.available(AppUpdate.ownRelease(meta(appRelease(me, 40)), me, false), 39))
    }

    @Test
    fun ownPackageWithTheSameOrALowerBuildIsNoUpdate() {
        assertFalse(offered(meta(appRelease(me, 39))))
        assertFalse(offered(meta(appRelease(me, 38))))
    }

    // Prefs

    @Test
    fun prefsParseByType() {
        val entries = AppMove.parsePrefs(
            """{
                "reader.theme": {"t": "string", "v": "DARK"},
                "reader.justify": {"t": "boolean", "v": true},
                "reader.refreshEvery": {"t": "int", "v": 5},
                "checks.lastRun:update": {"t": "long", "v": 1733400000000},
                "reader.fontSize": {"t": "float", "v": 21.5}
            }""",
        )
        assertEquals(
            listOf(
                PrefEntry.Text("reader.theme", "DARK"),
                PrefEntry.Flag("reader.justify", true),
                PrefEntry.Whole("reader.refreshEvery", 5),
                PrefEntry.Big("checks.lastRun:update", 1733400000000L),
                PrefEntry.Decimal("reader.fontSize", 21.5f),
            ),
            entries,
        )
    }

    @Test
    fun prefsSkipUnknownTypesWrongValuesAndTheServer() {
        val entries = AppMove.parsePrefs(
            """{
                "serverURL": {"t": "string", "v": "http://other"},
                "a": {"t": "set", "v": "x"},
                "b": {"t": "int", "v": "5"},
                "c": {"t": "int", "v": 1.5},
                "d": {"t": "int", "v": 3000000000},
                "e": {"t": "boolean", "v": "true"},
                "f": {"t": "string", "v": 5},
                "g": {"t": "float", "v": "1.0"},
                "h": "plain",
                "i": {"v": 1},
                "j": {"t": "string"},
                "k": {"t": "string", "v": null},
                "l": {"t": "long", "v": 3000000000},
                "m": {"t": "float", "v": 2}
            }""",
        )
        assertEquals(listOf(PrefEntry.Big("l", 3000000000L), PrefEntry.Decimal("m", 2f)), entries)
    }

    @Test
    fun prefsThatAreNotAnObjectAreUnparsable() {
        assertNull(AppMove.parsePrefs("not json"))
        assertNull(AppMove.parsePrefs("[1,2]"))
        assertEquals(emptyList<PrefEntry>(), AppMove.parsePrefs("{}"))
    }

    // The decision

    private val credential = Credential("tok", AuthUser(id = 7, name = "Rey", username = "rey"))
    private val credentialJson = NovarrJson.encodeToString(Credential.serializer(), credential)

    @Test
    fun anUnverifiedCallerIsRejectedWhateverItSends() {
        assertEquals(Plan.Reject, AppMove.plan(false, hasServer = false, server = "http://nas:8080", credential = credentialJson, prefs = "{}"))
        assertEquals(Plan.Reject, AppMove.plan(false, hasServer = true, server = "http://nas:8080", credential = null, prefs = null))
    }

    @Test
    fun anAppWithAServerTakesNothing() {
        assertEquals(Plan.Already, AppMove.plan(true, hasServer = true, server = "http://nas:8080", credential = credentialJson, prefs = "{}"))
        assertEquals(Plan.Already, AppMove.plan(true, hasServer = true, server = null, credential = "junk", prefs = "junk"))
    }

    @Test
    fun malformedExtrasAreNothingToTake() {
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = null, credential = credentialJson, prefs = null))
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = "", credential = null, prefs = null))
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = "not a url", credential = null, prefs = null))
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = "http://nas:8080", credential = "{oops", prefs = null))
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = "http://nas:8080", credential = """{"token":"t"}""", prefs = null))
        assertEquals(Plan.NothingToTake, AppMove.plan(true, false, server = "http://nas:8080", credential = null, prefs = "nope"))
    }

    @Test
    fun aGoodHandOverMovesIn() {
        assertEquals(
            Plan.Move("http://nas:8080", credential, listOf(PrefEntry.Flag("reader.justify", true))),
            AppMove.plan(
                true,
                false,
                server = "http://nas:8080",
                credential = credentialJson,
                prefs = """{"reader.justify":{"t":"boolean","v":true},"serverURL":{"t":"string","v":"http://x"}}""",
            ),
        )
        // Not signed in, no settings: just the server, kept exactly as sent.
        assertEquals(Plan.Move("nas.local:8080/", null, emptyList()), AppMove.plan(true, false, "nas.local:8080/", null, null))
    }

    // Removing the old app

    @Test
    fun removalIsOfferedOncePerStartWhileTheOldAppIsInstalledAndAServerIsSet() {
        assertTrue(AppMove.shouldOfferRemoval(oldInstalled = true, hasServer = true, shownThisStart = false))
        assertFalse(AppMove.shouldOfferRemoval(oldInstalled = true, hasServer = true, shownThisStart = true))
        assertFalse(AppMove.shouldOfferRemoval(oldInstalled = false, hasServer = true, shownThisStart = false))
        assertFalse(AppMove.shouldOfferRemoval(oldInstalled = true, hasServer = false, shownThisStart = false))
    }
}
