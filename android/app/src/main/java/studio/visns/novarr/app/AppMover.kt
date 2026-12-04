package studio.visns.novarr.app

import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.withContext
import studio.visns.novarr.api.NovarrJson
import studio.visns.novarr.domain.AppMove
import studio.visns.novarr.store.AppPrefs
import studio.visns.novarr.store.Credential

/**
 * The Android side of the move to Novarr's new app ([AppMove]): whether it is
 * installed, the hand-over intent, and what the new app answered. The
 * install itself is [AppUpdater.startSuccessor]; the dialogs are
 * ui.components.AppMoveHost, which starts the hand-over for a result.
 */
class AppMover(
    private val context: Context,
    private val prefs: AppPrefs,
    /** The signed-in account for the current server; null when nobody is signed in. */
    private val credential: () -> Credential?,
) {
    private val _installed = MutableStateFlow(isInstalled())

    /** Whether the new app is installed (re-read in the foreground and after its install). */
    val installed: StateFlow<Boolean> = _installed.asStateFlow()

    /** A move dialog has been shown since the app started (one per start; "Not now" waits for the next). */
    var shownThisStart = false

    private val _handOverRequest = MutableStateFlow(false)

    /** The new app was just installed: the host hands over (once it is on screen) and clears this. */
    val handOverRequest: StateFlow<Boolean> = _handOverRequest.asStateFlow()

    private val _dialogRequest = MutableStateFlow(false)

    /** Settings' "Move to the new Novarr app" asked for the dialog; the host shows it and clears this. */
    val dialogRequest: StateFlow<Boolean> = _dialogRequest.asStateFlow()

    fun refreshInstalled() {
        _installed.value = isInstalled()
    }

    /** From [AppUpdater]: the new app's install succeeded. */
    fun onInstalled() {
        refreshInstalled()
        _handOverRequest.value = true
    }

    fun handOverTaken() {
        _handOverRequest.value = false
    }

    fun requestDialog() {
        _dialogRequest.value = true
    }

    fun dialogRequestTaken() {
        _dialogRequest.value = false
    }

    /** What to start for the hand-over. */
    sealed interface HandOver {
        /** The new app's MoveInActivity with the data, started for a result. */
        data class ForResult(val intent: Intent) : HandOver

        /** Just open the new app (no data: not signed with this key, no server yet, or already moved). */
        data class Launch(val intent: Intent) : HandOver

        /** The new app is not installed (any more). */
        data object NotInstalled : HandOver
    }

    /** The new app's launcher intent; null when it is not installed. */
    fun launchIntent(): Intent? = context.packageManager.getLaunchIntentForPackage(AppMove.NEW_PACKAGE)

    /**
     * The hand-over: the MoveInActivity intent with the server, the sign-in
     * and the settings, but only to an app signed with this app's key, only
     * with a server, and only until the move is remembered; otherwise just
     * the new app's launcher intent.
     */
    suspend fun handOver(): HandOver {
        refreshInstalled()
        val launch = launchIntent() ?: return HandOver.NotInstalled
        if (prefs.moveDone.first()) return HandOver.Launch(launch)
        if (context.packageManager.checkSignatures(context.packageName, AppMove.NEW_PACKAGE) != PackageManager.SIGNATURE_MATCH) {
            return HandOver.Launch(launch)
        }
        val server = prefs.serverUrl() ?: return HandOver.Launch(launch)
        val entries = prefs.entries()
        val json = withContext(Dispatchers.Default) { AppMove.prefsJson(entries).toString() }
        val intent = Intent(AppMove.ACTION_MOVE_IN)
            .setComponent(ComponentName(AppMove.NEW_PACKAGE, AppMove.MOVE_IN_ACTIVITY))
            .putExtra(AppMove.EXTRA_SERVER, server)
            .putExtra(AppMove.EXTRA_PREFS, json)
        credential()?.let { intent.putExtra(AppMove.EXTRA_CREDENTIAL, NovarrJson.encodeToString(Credential.serializer(), it)) }
        return HandOver.ForResult(intent)
    }

    /** The new app's answer to the hand-over: "moved" or "already" is remembered; anything else is not. */
    suspend fun onResult(resultOk: Boolean, outcome: String?) {
        if (AppMove.moveDone(resultOk, outcome)) prefs.setMoveDone()
    }

    private fun isInstalled(): Boolean = runCatching {
        @Suppress("DEPRECATION")
        context.packageManager.getPackageInfo(AppMove.NEW_PACKAGE, 0)
        true
    }.getOrDefault(false)
}
