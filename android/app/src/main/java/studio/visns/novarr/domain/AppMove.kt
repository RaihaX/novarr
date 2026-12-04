package studio.visns.novarr.domain

import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import studio.visns.novarr.api.AndroidRelease
import studio.visns.novarr.api.ServerMeta

/**
 * The move to Novarr's new app (`au.com.atomicinsights.novarr`, a different
 * package signed with the same key). This build is the last of the old app:
 * when the server announces the new app (`meta.android_app`), it installs it
 * and hands over the server, the sign-in and the settings. The rules here are
 * pure; app.AppMover does the Android side.
 */
object AppMove {
    /** The new app's applicationId. */
    const val NEW_PACKAGE = "au.com.atomicinsights.novarr"

    /** The new app's activity that takes the hand-over (started for a result). */
    const val MOVE_IN_ACTIVITY = "au.com.atomicinsights.novarr.MoveInActivity"
    const val ACTION_MOVE_IN = "au.com.atomicinsights.novarr.action.MOVE_IN"

    // String extras of the hand-over intent.
    const val EXTRA_SERVER = "server"
    const val EXTRA_CREDENTIAL = "credential"
    const val EXTRA_PREFS = "prefs"

    /** String extra of the new app's RESULT_OK: [OUTCOME_MOVED] or [OUTCOME_ALREADY]. */
    const val EXTRA_OUTCOME = "outcome"
    const val OUTCOME_MOVED = "moved"
    const val OUTCOME_ALREADY = "already"

    /** The boolean preference that remembers a finished move. */
    const val DONE_PREF = "move.done"

    /** The new app as the server announces it; null (no successor) for anything but [NEW_PACKAGE]. */
    fun successor(meta: ServerMeta?): AndroidRelease? = meta?.androidApp?.takeIf { it.packageName == NEW_PACKAGE }

    /** What the app shows about the move. */
    enum class Dialog {
        NONE,

        /** "Novarr has a new app": install it. */
        INSTALL,

        /** "Open the new Novarr app": installed, the hand-over is still to do. */
        OPEN,

        /** "You have moved to the new Novarr app": the move is remembered as done. */
        MOVED,
    }

    /**
     * The dialog for this app start. Nothing without a successor, nor once
     * one was already shown since the app started ("Not now" waits for the
     * next start). Otherwise: not installed → [Dialog.INSTALL]; installed →
     * [Dialog.MOVED] once the move is remembered, else [Dialog.OPEN].
     */
    fun dialog(hasSuccessor: Boolean, installed: Boolean, moveDone: Boolean, shownThisStart: Boolean): Dialog = when {
        !hasSuccessor || shownThisStart -> Dialog.NONE
        else -> requested(installed, moveDone)
    }

    /** The dialog Settings' "Move to the new Novarr app" opens (any time while there is a successor). */
    fun requested(installed: Boolean, moveDone: Boolean): Dialog = when {
        !installed -> Dialog.INSTALL
        moveDone -> Dialog.MOVED
        else -> Dialog.OPEN
    }

    /** Whether the new app's answer means the move is done (only RESULT_OK with a known outcome). */
    fun moveDone(resultOk: Boolean, outcome: String?): Boolean =
        resultOk && (outcome == OUTCOME_MOVED || outcome == OUTCOME_ALREADY)

    /** Preference keys never handed over, exactly. */
    private val EXCLUDED_KEYS = setOf("serverURL", "newChapters.state")

    /** Preference key prefixes never handed over (`update.notify` is kept: see [exported]). */
    private val EXCLUDED_PREFIXES = listOf(
        "update.",
        "eink.sleepCover.",
        "checks.",
        "requests.feedCursor",
        "requests.feedLastId",
        "requests.unseen",
        "latestDeclined",
    )

    /** Whether the preference [key] goes to the new app. */
    fun exported(key: String): Boolean = when {
        key == "update.notify" -> true
        key in EXCLUDED_KEYS -> false
        else -> EXCLUDED_PREFIXES.none { key.startsWith(it) }
    }

    /**
     * The settings for the new app: `{"<key>": {"t": <type>, "v": <value>}}`
     * for every [exported] entry whose value is a String, Boolean, Int, Long
     * or Float; anything else (string sets, doubles) is left out.
     */
    fun prefsJson(entries: Map<String, Any?>): JsonObject = JsonObject(
        entries.entries
            .filter { exported(it.key) }
            .mapNotNull { (key, value) -> typed(value)?.let { key to it } }
            .toMap(),
    )

    private fun typed(value: Any?): JsonObject? {
        val (type, primitive) = when (value) {
            is String -> "string" to JsonPrimitive(value)
            is Boolean -> "boolean" to JsonPrimitive(value)
            is Int -> "int" to JsonPrimitive(value)
            is Long -> "long" to JsonPrimitive(value)
            is Float -> "float" to JsonPrimitive(value)
            else -> return null
        }
        return JsonObject(mapOf("t" to JsonPrimitive(type), "v" to primitive))
    }

    /**
     * Whether a downloaded APK is the new app signed like this one: its
     * package is [NEW_PACKAGE] and its signing certificates (DER bytes) are
     * the same set as [ownCerts]. Nothing known (null or empty) never matches.
     */
    fun archiveMatches(packageName: String?, archiveCerts: List<ByteArray>?, ownCerts: List<ByteArray>?): Boolean {
        if (packageName != NEW_PACKAGE) return false
        if (archiveCerts.isNullOrEmpty() || ownCerts.isNullOrEmpty()) return false
        val a = archiveCerts.map { it.toList() }.toSet()
        val b = ownCerts.map { it.toList() }.toSet()
        return a == b
    }
}
