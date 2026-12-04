package studio.visns.novarr.ui.components

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.util.Log
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import kotlinx.coroutines.launch
import studio.visns.novarr.api.AndroidRelease
import studio.visns.novarr.app.AppMover
import studio.visns.novarr.app.Session
import studio.visns.novarr.domain.AppMove
import studio.visns.novarr.domain.UpdateState

/**
 * The move to Novarr's new app ([AppMove]): the app-start dialog (once per
 * start, over the main UI or the connect/sign-in screen), the one Settings
 * opens, the new app's install (through the updater, with its progress and
 * messages) and the hand-over, started for a result from this activity.
 * Shows nothing while the server announces no new app.
 */
@Composable
fun AppMoveHost() {
    val app = LocalApp.current
    val mover = app.mover
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val session by app.session.collectAsStateWithLifecycle()
    val successor by app.successor.collectAsStateWithLifecycle(null)
    val installed by mover.installed.collectAsStateWithLifecycle()
    // Null until DataStore answers, so a remembered move is never taken for "not moved".
    val moveDone by app.prefs.moveDone.collectAsStateWithLifecycle(null)
    val handOverRequest by mover.handOverRequest.collectAsStateWithLifecycle()
    val dialogRequest by mover.dialogRequest.collectAsStateWithLifecycle()
    var showing by rememberSaveable { mutableStateOf(AppMove.Dialog.NONE) }

    val launcher = rememberLauncherForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
        val outcome = result.data?.getStringExtra(AppMove.EXTRA_OUTCOME)
        app.scope.launch { mover.onResult(result.resultCode == Activity.RESULT_OK, outcome) }
    }

    fun handOver() {
        scope.launch {
            when (val handOver = mover.handOver()) {
                is AppMover.HandOver.ForResult -> try {
                    launcher.launch(handOver.intent)
                } catch (e: ActivityNotFoundException) {
                    // A new app without the hand-over screen: just open it.
                    Log.w(TAG, "No MoveInActivity in the new app", e)
                    mover.launchIntent()?.let { open(context, it) }
                }
                is AppMover.HandOver.Launch -> open(context, handOver.intent)
                // Removed since: offer the install again.
                AppMover.HandOver.NotInstalled -> showing = AppMove.Dialog.INSTALL
            }
        }
    }

    // App start: one dialog, once the first screen is up and what it depends on is known.
    val ready = session != Session.Starting && moveDone != null
    LaunchedEffect(ready, successor, installed, moveDone) {
        if (!ready) return@LaunchedEffect
        val dialog = AppMove.dialog(successor != null, installed, moveDone == true, mover.shownThisStart)
        if (dialog != AppMove.Dialog.NONE) {
            mover.shownThisStart = true
            showing = dialog
        }
    }
    // Settings' "Move to the new Novarr app".
    LaunchedEffect(dialogRequest, moveDone) {
        if (!dialogRequest || moveDone == null) return@LaunchedEffect
        mover.dialogRequestTaken()
        mover.shownThisStart = true
        showing = AppMove.requested(installed, moveDone == true)
    }
    // The new app was just installed: hand over at once (here, so it starts from the activity).
    LaunchedEffect(handOverRequest) {
        if (!handOverRequest) return@LaunchedEffect
        mover.handOverTaken()
        showing = AppMove.Dialog.NONE
        handOver()
    }

    val release = successor
    when (showing) {
        AppMove.Dialog.NONE -> Unit
        // The server stopped announcing it (a refresh): nothing to install.
        AppMove.Dialog.INSTALL -> release?.let { InstallDialog(it, onClose = { showing = AppMove.Dialog.NONE }) }
        AppMove.Dialog.OPEN -> AlertDialog(
            onDismissRequest = { showing = AppMove.Dialog.NONE },
            title = { Text("Open the new Novarr app") },
            text = { Text("The new Novarr app is installed. Open it to carry on there; this old app will not get any more updates.") },
            confirmButton = {
                TextButton(onClick = {
                    showing = AppMove.Dialog.NONE
                    handOver()
                }) { Text("Open the new app") }
            },
            dismissButton = { TextButton(onClick = { showing = AppMove.Dialog.NONE }) { Text("Not now") } },
        )
        AppMove.Dialog.MOVED -> AlertDialog(
            onDismissRequest = { showing = AppMove.Dialog.NONE },
            title = { Text("You have moved to the new Novarr app") },
            text = { Text("Open the new app to carry on. You can remove this old one; the new app offers to do it for you.") },
            confirmButton = {
                TextButton(onClick = {
                    showing = AppMove.Dialog.NONE
                    val launch = mover.launchIntent()
                    if (launch != null) open(context, launch) else showing = AppMove.Dialog.INSTALL
                }) { Text("Open the new app") }
            },
            dismissButton = { TextButton(onClick = { showing = AppMove.Dialog.NONE }) { Text("Not now") } },
        )
    }
}

/** "Novarr has a new app": Install downloads, checks and installs it, showing the updater's progress and messages. */
@Composable
private fun InstallDialog(release: AndroidRelease, onClose: () -> Unit) {
    val app = LocalApp.current
    val updater = app.updater
    val context = LocalContext.current
    val state by updater.state.collectAsStateWithLifecycle()
    AlertDialog(
        // While it runs the dialog stays; Cancel stops it instead.
        onDismissRequest = { if (!state.busy) onClose() },
        title = { Text("Novarr has a new app") },
        text = {
            Column(verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text("Novarr has moved to a new app, and this one will not get any more updates. Install the new app and you stay signed in, with your settings. Books and audiobooks you downloaded need downloading again.")
                statusText(state)?.let {
                    Text(
                        it,
                        style = MaterialTheme.typography.bodySmall,
                        // A failure is read out when it appears.
                        modifier = Modifier.semantics { liveRegion = LiveRegionMode.Polite },
                    )
                }
                DownloadProgress(state, Modifier.padding(top = 4.dp))
            }
        },
        confirmButton = {
            when (state) {
                UpdateState.Idle -> TextButton(onClick = { updater.startSuccessor(release) }) { Text("Install the new app") }
                is UpdateState.Downloading, UpdateState.Verifying -> TextButton(onClick = updater::cancel) { Text("Cancel") }
                UpdateState.NeedsPermission -> Row {
                    TextButton(onClick = updater::cancel) { Text("Cancel") }
                    TextButton(onClick = { openInstallPermission(context, updater) }) { Text("Allow") }
                }
                UpdateState.AwaitingConfirmation -> Row {
                    TextButton(onClick = updater::cancel) { Text("Cancel") }
                    TextButton(onClick = { updater.showConfirmation() }) { Text("Install") }
                }
                is UpdateState.Failed -> TextButton(onClick = { updater.startSuccessor(release) }) { Text("Try again") }
            }
        },
        dismissButton = {
            when (state) {
                UpdateState.Idle -> TextButton(onClick = onClose) { Text("Not now") }
                is UpdateState.Failed -> Row {
                    TextButton(onClick = onClose) { Text("Not now") }
                    TextButton(onClick = { openDownload(context, release.url) }) { Text("Open in browser") }
                }
                else -> Unit
            }
        },
    )
}

private fun open(context: Context, intent: Intent) {
    runCatching { context.startActivity(Intent(intent).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)) }
        .onFailure { Log.w(TAG, "Couldn't open the new app", it) }
}

private const val TAG = "NovarrMove"
