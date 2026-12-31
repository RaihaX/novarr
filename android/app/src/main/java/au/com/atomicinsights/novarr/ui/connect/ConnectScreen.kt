package au.com.atomicinsights.novarr.ui.connect

import androidx.compose.material3.LocalTextStyle
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import au.com.atomicinsights.novarr.ui.components.BrandLockup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.imePadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material.icons.outlined.ErrorOutline
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.R
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.ServerUrl
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.readableWidth

/** Enter and verify the server address. Shown on first launch and from Settings / sign-in. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun ConnectScreen(initialSetup: Boolean, onDone: () -> Unit) {
    val app = LocalApp.current
    val scope = rememberCoroutineScope()
    var address by rememberSaveable { mutableStateOf(app.currentServer ?: au.com.atomicinsights.novarr.BuildConfig.DEFAULT_SERVER) }
    var checking by remember { mutableStateOf(false) }
    var error by remember { mutableStateOf<String?>(null) }
    /** Found, but over plain http on the internet: waits for the reader's answer. */
    var unencrypted by remember { mutableStateOf<ServerCheck.Result.Found?>(null) }
    val badCertificate = stringResource(R.string.connect_bad_certificate)
    val focus = remember { FocusRequester() }

    suspend fun connect(found: ServerCheck.Result.Found) {
        address = found.url
        app.connect(found.url, found.meta).join()
        onDone()
    }

    fun verify() {
        if (checking) return
        error = null
        val candidates = ServerUrl.candidates(address)
        if (candidates.isEmpty()) {
            error = ApiError.InvalidServerUrl.userMessage
            return
        }
        // With two to try, what was typed stays until one of them answers.
        candidates.singleOrNull()?.let { address = it }
        checking = true
        scope.launch {
            try {
                when (val result = ServerCheck.find(address, app.http)) {
                    is ServerCheck.Result.Found -> if (result.unencrypted) unencrypted = result else connect(result)
                    is ServerCheck.Result.Failed -> error = if (result.badCertificate) badCertificate else result.error.userMessage
                }
            } catch (e: Exception) {
                if (e is kotlinx.coroutines.CancellationException) throw e
                error = ApiError.from(e).userMessage
            } finally {
                checking = false
            }
        }
    }

    unencrypted?.let { found ->
        AlertDialog(
            onDismissRequest = { unencrypted = null },
            title = { Text(stringResource(R.string.connect_unencrypted_title)) },
            text = { Text(stringResource(R.string.connect_unencrypted_text)) },
            confirmButton = {
                TextButton(onClick = {
                    unencrypted = null
                    checking = true
                    scope.launch { try { connect(found) } finally { checking = false } }
                }) { Text(stringResource(R.string.connect_unencrypted_continue), color = MaterialTheme.colorScheme.error) }
            },
            dismissButton = { TextButton(onClick = { unencrypted = null }) { Text(stringResource(R.string.connect_unencrypted_back)) } },
        )
    }

    LaunchedEffect(Unit) { if (initialSetup) runCatching { focus.requestFocus() } }

    Scaffold(
        topBar = {
            if (!initialSetup) {
                TopAppBar(
                    title = { Text("Server") },
                    navigationIcon = {
                        IconButton(onClick = onDone) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                    },
                )
            }
        },
    ) { padding ->
        Column(
            Modifier
                .fillMaxSize()
                .padding(padding)
                .imePadding()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 24.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            Column(Modifier.readableWidth(520.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                if (initialSetup) {
                    Spacer(Modifier.height(64.dp))
                    BrandLockup(40.dp, Modifier.semantics { heading() })
                    Spacer(Modifier.height(8.dp))
                    Text(
                        "Connect to the Novarr server you run at home to read your library here.",
                        style = MaterialTheme.typography.bodyLarge,
                        color = MaterialTheme.colorScheme.onSurfaceVariant,
                        textAlign = TextAlign.Center,
                    )
                }
                Spacer(Modifier.height(32.dp))
                OutlinedTextField(
                    value = address,
                    onValueChange = { address = it; error = null },
                    label = { Text("Server address") },
                    textStyle = LocalTextStyle.current.copy(fontFamily = BrandFonts.GeistMono),
                    placeholder = { Text("http://192.168.0.10:8080") },
                    singleLine = true,
                    enabled = !checking,
                    isError = error != null,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Uri, imeAction = ImeAction.Go, autoCorrectEnabled = false),
                    keyboardActions = KeyboardActions(onGo = { verify() }),
                    supportingText = {
                        Text("Your server's LAN address, its address on Tailscale, or its public address. You can leave out “http://” or “https://”.")
                    },
                    modifier = Modifier.fillMaxWidth().focusRequester(focus),
                )
                error?.let {
                    Row(
                        Modifier.fillMaxWidth().padding(top = 8.dp).semantics { liveRegion = LiveRegionMode.Polite },
                        horizontalArrangement = Arrangement.spacedBy(8.dp),
                    ) {
                        Icon(Icons.Outlined.ErrorOutline, contentDescription = null, tint = MaterialTheme.colorScheme.error)
                        Text(it, color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodyMedium)
                    }
                }
                Spacer(Modifier.height(20.dp))
                Button(
                    onClick = { verify() },
                    enabled = !checking && address.isNotBlank(),
                    modifier = Modifier.fillMaxWidth().height(52.dp),
                ) {
                    if (checking) {
                        CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp)
                        Spacer(Modifier.width(10.dp))
                        Text("Checking…")
                    } else {
                        Text("Connect")
                    }
                }
                Spacer(Modifier.height(32.dp))
            }
        }
    }
}
