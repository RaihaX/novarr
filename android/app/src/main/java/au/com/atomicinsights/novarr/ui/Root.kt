package au.com.atomicinsights.novarr.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import au.com.atomicinsights.novarr.app.OldApp
import au.com.atomicinsights.novarr.app.Session
import au.com.atomicinsights.novarr.domain.AppMove
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.connect.ConnectScreen
import au.com.atomicinsights.novarr.ui.connect.SignInScreen

/** Connect, sign in, or the app proper, following the session. */
@Composable
fun Root() {
    val app = LocalApp.current
    val session by app.session.collectAsStateWithLifecycle()
    when (val s = session) {
        Session.Starting -> Box(Modifier.fillMaxSize().background(MaterialTheme.colorScheme.background))
        Session.NoServer -> ConnectScreen(initialSetup = true, onDone = {})
        is Session.SignIn -> SignInScreen(s)
        // Recreate navigation (and every screen's model) when the server or account changes.
        is Session.Active -> key(s.id) { MainNavigation() }
    }
    RemoveOldAppPrompt(hasServer = session is Session.Active || session is Session.SignIn)
}

/** Once per app start, over the app: "Remove the old Novarr app?" while it is still installed. */
@Composable
private fun RemoveOldAppPrompt(hasServer: Boolean) {
    val app = LocalApp.current
    val context = LocalContext.current
    var showing by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(hasServer) {
        if (AppMove.shouldOfferRemoval(OldApp.isInstalled(context), hasServer, app.oldAppRemovalOffered)) {
            app.oldAppRemovalOffered = true
            showing = true
        }
    }
    if (!showing) return
    AlertDialog(
        onDismissRequest = { showing = false },
        title = { Text("Remove the old Novarr app?") },
        text = { Text("You are using the new Novarr app now. The old one is still installed and will not get any more updates.") },
        confirmButton = {
            TextButton(onClick = {
                showing = false
                OldApp.remove(context)
            }) { Text("Remove") }
        },
        dismissButton = { TextButton(onClick = { showing = false }) { Text("Later") } },
    )
}
