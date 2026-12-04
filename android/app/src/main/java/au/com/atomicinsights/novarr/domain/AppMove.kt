package au.com.atomicinsights.novarr.domain

import au.com.atomicinsights.novarr.api.NovarrJson
import au.com.atomicinsights.novarr.api.ServerUrl
import au.com.atomicinsights.novarr.store.Credential
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.longOrNull

/**
 * Moving in from the old app (studio.visns.novarr). Its last release (the
 * "bridge") installs this app and starts MoveInActivity with the reader's
 * server, sign-in and settings; this app takes them only from that app,
 * signed with the same key, and only while it has no server of its own.
 */
object AppMove {
    /** The old app's package: the only caller MoveInActivity accepts, and the app offered for removal. */
    const val OLD_PACKAGE = "studio.visns.novarr"

    /** The bridge's intent action for MoveInActivity. */
    const val ACTION_MOVE_IN = "au.com.atomicinsights.novarr.action.MOVE_IN"

    /** The server URL, exactly as the old app stored it (its `serverURL` preference). */
    const val EXTRA_SERVER = "server"

    /** store.Credential as JSON (`{token, user}`); absent when the reader was not signed in. */
    const val EXTRA_CREDENTIAL = "credential"

    /** Settings as JSON: `{"<key>": {"t": "string"|"boolean"|"int"|"long"|"float", "v": <value>}, …}`; may be absent. */
    const val EXTRA_PREFS = "prefs"

    /** The result's extra naming what happened ([OUTCOME_MOVED] or [OUTCOME_ALREADY]). */
    const val EXTRA_OUTCOME = "outcome"
    const val OUTCOME_MOVED = "moved"
    const val OUTCOME_ALREADY = "already"

    /** Preference keys never taken from `prefs`: the server comes from [EXTRA_SERVER]. */
    val EXCLUDED_KEYS = setOf("serverURL")

    /** One setting to write into the DataStore under [key], typed as it was in the old app. */
    sealed interface PrefEntry {
        val key: String

        data class Text(override val key: String, val value: String) : PrefEntry
        data class Flag(override val key: String, val value: Boolean) : PrefEntry
        data class Whole(override val key: String, val value: Int) : PrefEntry
        data class Big(override val key: String, val value: Long) : PrefEntry
        data class Decimal(override val key: String, val value: Float) : PrefEntry
    }

    /**
     * The settings in a `prefs` object, typed. An entry with an unknown type, a
     * value of the wrong type or not in `{t, v}` shape is skipped, as are
     * [EXCLUDED_KEYS]. Null when [json] is not a JSON object at all.
     */
    fun parsePrefs(json: String): List<PrefEntry>? {
        val root = runCatching { NovarrJson.parseToJsonElement(json).jsonObject }.getOrNull() ?: return null
        return root.mapNotNull { (key, element) -> if (key in EXCLUDED_KEYS) null else entry(key, element) }
    }

    private fun entry(key: String, element: JsonElement): PrefEntry? {
        val obj = element as? JsonObject ?: return null
        val type = (obj["t"] as? JsonPrimitive)?.takeIf { it.isString }?.content ?: return null
        val value = obj["v"] as? JsonPrimitive ?: return null
        return when (type) {
            "string" -> value.takeIf { it.isString }?.let { PrefEntry.Text(key, it.content) }
            "boolean" -> value.takeIf { !it.isString }?.booleanOrNull?.let { PrefEntry.Flag(key, it) }
            "int" -> value.takeIf { !it.isString }?.intOrNull?.let { PrefEntry.Whole(key, it) }
            "long" -> value.takeIf { !it.isString }?.longOrNull?.let { PrefEntry.Big(key, it) }
            "float" -> value.takeIf { !it.isString }?.doubleOrNull
                ?.takeIf { it.isFinite() }?.toFloat()?.takeIf { it.isFinite() }
                ?.let { PrefEntry.Decimal(key, it) }
            else -> null
        }
    }

    /** What MoveInActivity does with one hand-over. */
    sealed interface Plan {
        /** Not the old app (or not signed like this one): result CANCELED, change nothing, open nothing. */
        data object Reject : Plan

        /** This app already has a server: take nothing; result OK, outcome "already"; open the app. */
        data object Already : Plan

        /** Malformed extras (no server, unparsable JSON): take nothing; result CANCELED; open the app. */
        data object NothingToTake : Plan

        /** Take [prefs] first, then [server], then [credential] (null: not signed in); result OK, outcome "moved"; open the app. */
        data class Move(val server: String, val credential: Credential?, val prefs: List<PrefEntry>) : Plan
    }

    /**
     * The hand-over decision. [callerVerified]: the caller is [OLD_PACKAGE]
     * with this app's signature. [hasServer]: this app's `serverURL` is set.
     * The extras as received (null: absent). The server is kept exactly as sent,
     * but must be a usable address.
     */
    fun plan(callerVerified: Boolean, hasServer: Boolean, server: String?, credential: String?, prefs: String?): Plan {
        if (!callerVerified) return Plan.Reject
        if (hasServer) return Plan.Already
        if (server == null || ServerUrl.normalize(server) == null) return Plan.NothingToTake
        val parsedCredential = when (credential) {
            null -> null
            else -> runCatching { NovarrJson.decodeFromString(Credential.serializer(), credential) }.getOrNull() ?: return Plan.NothingToTake
        }
        val parsedPrefs = when (prefs) {
            null -> emptyList()
            else -> parsePrefs(prefs) ?: return Plan.NothingToTake
        }
        return Plan.Move(server, parsedCredential, parsedPrefs)
    }

    /**
     * Whether to ask, once per app start, to remove the old app: while it is
     * still [oldInstalled], this app [hasServer], and the question was not
     * [shownThisStart] already.
     */
    fun shouldOfferRemoval(oldInstalled: Boolean, hasServer: Boolean, shownThisStart: Boolean): Boolean =
        oldInstalled && hasServer && !shownThisStart
}
