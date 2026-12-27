package au.com.atomicinsights.novarr.ui.settings

import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.Spacer
import au.com.atomicinsights.novarr.ui.theme.BrandFonts
import androidx.compose.ui.platform.LocalContext
import au.com.atomicinsights.novarr.ui.components.BrandLockup
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.filled.KeyboardArrowRight
import androidx.compose.material.icons.outlined.CheckCircle
import androidx.compose.material.icons.outlined.CloudOff
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.Icon
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Scaffold
import androidx.compose.material3.SegmentedButton
import androidx.compose.material3.SegmentedButtonDefaults
import androidx.compose.material3.SingleChoiceSegmentedButtonRow
import androidx.compose.material3.SnackbarHost
import androidx.compose.material3.SnackbarHostState
import androidx.compose.material3.Switch
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.material3.TopAppBar
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import android.os.Build
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.LifecycleResumeEffect
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.navigation.NavController
import kotlinx.coroutines.launch
import au.com.atomicinsights.novarr.BuildConfig
import au.com.atomicinsights.novarr.app.Notifications
import au.com.atomicinsights.novarr.app.Session
import au.com.atomicinsights.novarr.domain.AppAppearance
import au.com.atomicinsights.novarr.domain.ClearCacheWording
import au.com.atomicinsights.novarr.domain.Eink
import au.com.atomicinsights.novarr.domain.EinkMode
import au.com.atomicinsights.novarr.domain.OwnerWording
import au.com.atomicinsights.novarr.app.OldApp
import au.com.atomicinsights.novarr.domain.SettingsSections
import au.com.atomicinsights.novarr.ui.SettingsSectionRoute
import androidx.compose.material.icons.automirrored.filled.ArrowBack
import androidx.compose.material3.IconButton
import androidx.compose.ui.text.style.TextOverflow
import au.com.atomicinsights.novarr.store.ListeningPrefs
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.ui.CategoriesRoute
import au.com.atomicinsights.novarr.ui.ChangeServerRoute
import au.com.atomicinsights.novarr.ui.DownloadsRoute
import au.com.atomicinsights.novarr.ui.ReaderSettingsRoute
import au.com.atomicinsights.novarr.ui.StatsRoute
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.UpdateRow
import au.com.atomicinsights.novarr.ui.components.formatBytes
import au.com.atomicinsights.novarr.ui.components.openInBrowser
import au.com.atomicinsights.novarr.ui.components.openNotificationSettings
import au.com.atomicinsights.novarr.ui.components.rememberNotificationPermissionRequest
import au.com.atomicinsights.novarr.ui.components.readableWidth
import au.com.atomicinsights.novarr.ui.theme.LocalEink
import au.com.atomicinsights.novarr.ui.theme.success
import au.com.atomicinsights.novarr.ui.theme.warning

/**
 * Settings: Your stats, then the sections as a short list, each with a line
 * of what is inside, opening [SettingsSectionScreen]. Tapping the Settings
 * tab again from a section comes back here (MainNavigation's reselect).
 */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SettingsScreen(nav: NavController) {
    val app = LocalApp.current
    val session by app.session.collectAsStateWithLifecycle()
    val active = session as? Session.Active
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val pending by app.waitingToSync.collectAsStateWithLifecycle(0)
    val audiobooksOffered by app.audiobooksOffered.collectAsStateWithLifecycle()
    val requestsOffered by app.requestsOffered.collectAsStateWithLifecycle()
    val updatesOffered by app.updatesOffered.collectAsStateWithLifecycle()
    val homeLayout by app.prefs.homeLayout.collectAsStateWithLifecycle(au.com.atomicinsights.novarr.store.HomeLayout())
    val volumeKeys by app.prefs.volumeKeys.collectAsStateWithLifecycle(null)
    val appearance by app.prefs.appearance.collectAsStateWithLifecycle(AppAppearance.SYSTEM)
    val einkMode by app.prefs.einkMode.collectAsStateWithLifecycle(EinkMode.AUTO)
    val listeningPrefs by app.prefs.listening.collectAsStateWithLifecycle(ListeningPrefs())
    val notifyUpdates by app.prefs.updateNotifications.collectAsStateWithLifecycle(true)
    val notifyRequests by app.prefs.requestNotifications.collectAsStateWithLifecycle(true)
    val notifyNewChapters by app.prefs.newChapterNotifications.collectAsStateWithLifecycle(true)
    val update by app.availableUpdate.collectAsStateWithLifecycle(null)
    val downloadRevision by app.downloads.revision.collectAsStateWithLifecycle()
    val audiobookRevision by app.listening.downloadsRevision.collectAsStateWithLifecycle()
    val context = LocalContext.current
    var downloadedBytes by remember { mutableStateOf<Long?>(null) }
    var totalBytes by remember { mutableStateOf<Long?>(null) }
    // As the switches show them: off while Android blocks the channel.
    var allowed by remember { mutableStateOf(Triple(true, true, true)) }
    LifecycleResumeEffect(Unit) {
        allowed = Triple(
            Notifications.canPost(context, Notifications.NotifyChannel.APP_UPDATES),
            Notifications.canPost(context, Notifications.NotifyChannel.REQUESTS),
            Notifications.canPost(context, Notifications.NotifyChannel.NEW_CHAPTERS),
        )
        onPauseOrDispose {}
    }
    // Always on opening Settings: server version, sign-in switch and a newer app build.
    LaunchedEffect(Unit) { app.refreshMeta() }
    LaunchedEffect(update) { update?.let(app::updateShown) }
    LaunchedEffect(downloadRevision, audiobookRevision) {
        downloadedBytes = (active?.store?.offlineChaptersSize() ?: 0) + (active?.store?.audiobookDownloads()?.sumOf { it.bytes } ?: 0)
        val images = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { OfflineStore.sizeOf(app.coverCacheDir()) }
        totalBytes = (active?.store?.totalSize() ?: 0) + images
    }

    fun summary(section: SettingsSections.Section): String = when (section) {
        SettingsSections.Section.SERVER -> SettingsSections.serverSummary(active?.server, reachable)
        SettingsSections.Section.HOME -> SettingsSections.homeSummary(homeLayout.startOn.title, homeLayout.showContinue)
        SettingsSections.Section.READING -> SettingsSections.readingSummary(volumeKeys)
        SettingsSections.Section.DISPLAY -> SettingsSections.displaySummary(appearance.title, einkMode.title)
        SettingsSections.Section.NOTIFICATIONS -> SettingsSections.notificationsSummary(
            (notifyUpdates && allowed.first).takeIf { BuildConfig.SELF_UPDATE },
            (notifyRequests && allowed.second).takeIf { requestsOffered },
            (notifyNewChapters && allowed.third).takeIf { updatesOffered },
        )
        SettingsSections.Section.LISTENING ->
            SettingsSections.listeningSummary(listeningPrefs.skipBackSeconds, listeningPrefs.skipForwardSeconds, listeningPrefs.wifiOnlyDownloads)
        SettingsSections.Section.OFFLINE -> SettingsSections.offlineSummary(downloadedBytes?.let(::formatBytes), totalBytes?.let(::formatBytes), pending)
        SettingsSections.Section.ABOUT -> SettingsSections.aboutSummary(BuildConfig.VERSION_NAME, update != null)
    }

    Scaffold(topBar = { TopAppBar(title = { Text("Settings") }) }) { padding ->
        Column(Modifier.fillMaxSize().padding(padding).verticalScroll(rememberScrollState())) {
            Column(Modifier.readableWidth(720.dp)) {
                // Streaks, totals and graphs of the reader's own reading and listening.
                Link("Your stats", trailing = "Streaks, totals, graphs", chevron = true) { nav.navigate(StatsRoute) }
                HorizontalDivider(Modifier.padding(vertical = 4.dp))
                SettingsSections.visible(audiobooksOffered, BuildConfig.SELF_UPDATE || requestsOffered || updatesOffered).forEach { section ->
                    SectionRow(SettingsSections.title(section, signedIn = active?.account != null), summary(section)) {
                        nav.navigate(SettingsSectionRoute(section.name))
                    }
                }
            }
        }
    }
}

/** A section in Settings' list: its title, the line of what is inside, a chevron. */
@Composable
private fun SectionRow(title: String, summary: String, onClick: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClick = onClick)
            .heightIn(min = 64.dp)
            .padding(horizontal = 16.dp, vertical = 10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Column(Modifier.weight(1f)) {
            Text(title, style = MaterialTheme.typography.bodyLarge)
            Text(summary, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, maxLines = 2, overflow = TextOverflow.Ellipsis)
        }
        Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

/** One section of Settings, opened from its list; Back returns to the list. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SettingsSectionScreen(nav: NavController, section: SettingsSections.Section) {
    val app = LocalApp.current
    val scope = rememberCoroutineScope()
    val session by app.session.collectAsStateWithLifecycle()
    val meta by app.serverMeta.collectAsStateWithLifecycle()
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    val pending by app.waitingToSync.collectAsStateWithLifecycle(0)
    val downloadRevision by app.downloads.revision.collectAsStateWithLifecycle()
    val active = session as? Session.Active
    var offlineBytes by remember { mutableStateOf<Long?>(null) }
    var imageBytes by remember { mutableStateOf<Long?>(null) }
    var totalBytes by remember { mutableStateOf<Long?>(null) }
    var showFonts by remember { mutableStateOf(false) }
    var audiobookCount by remember { mutableStateOf(0) }
    var audiobookBytes by remember { mutableStateOf(0L) }
    val snackbar = remember { SnackbarHostState() }
    var confirmClear by remember { mutableStateOf(false) }
    var confirmSignOut by remember { mutableStateOf(false) }
    var signingOut by remember { mutableStateOf(false) }
    var syncing by remember { mutableStateOf(false) }

    suspend fun measure() {
        // Offline chapters and downloaded audiobooks (both listed on Downloaded).
        val audiobooks = active?.store?.audiobookDownloads().orEmpty()
        audiobookCount = audiobooks.size
        audiobookBytes = audiobooks.sumOf { it.bytes }
        offlineBytes = (active?.store?.offlineChaptersSize() ?: 0) + audiobookBytes
        val images = kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) { OfflineStore.sizeOf(app.coverCacheDir()) }
        imageBytes = images
        // Everything this account keeps on the device: lists, chapters and images.
        totalBytes = (active?.store?.totalSize() ?: 0) + images
    }
    val update by app.availableUpdate.collectAsStateWithLifecycle(null)
    val context = LocalContext.current
    val notifyUpdates by app.prefs.updateNotifications.collectAsStateWithLifecycle(true)
    val notifyRequests by app.prefs.requestNotifications.collectAsStateWithLifecycle(true)
    val requestsOffered by app.requestsOffered.collectAsStateWithLifecycle()
    val notifyNewChapters by app.prefs.newChapterNotifications.collectAsStateWithLifecycle(true)
    val updatesOffered by app.updatesOffered.collectAsStateWithLifecycle()
    val appearance by app.prefs.appearance.collectAsStateWithLifecycle(AppAppearance.SYSTEM)
    val einkMode by app.prefs.einkMode.collectAsStateWithLifecycle(EinkMode.AUTO)
    val eink = LocalEink.current
    val volumeKeys by app.prefs.volumeKeys.collectAsStateWithLifecycle(null)
    val sleepCover by app.prefs.sleepCover.collectAsStateWithLifecycle(false)
    val audiobooksOffered by app.audiobooksOffered.collectAsStateWithLifecycle()
    val listeningPrefs by app.prefs.listening.collectAsStateWithLifecycle(ListeningPrefs())
    val wifiOnlyChapters by app.prefs.wifiOnlyChapters.collectAsStateWithLifecycle(false)
    val audiobookRevision by app.listening.downloadsRevision.collectAsStateWithLifecycle()
    // Re-read on every return: the user may have changed them in Android's settings (each channel can be muted).
    var notificationsAllowed by remember { mutableStateOf(Notifications.canPost(context, Notifications.NotifyChannel.APP_UPDATES)) }
    var requestNotificationsAllowed by remember { mutableStateOf(Notifications.canPost(context, Notifications.NotifyChannel.REQUESTS)) }
    var newChaptersAllowed by remember { mutableStateOf(Notifications.canPost(context, Notifications.NotifyChannel.NEW_CHAPTERS)) }
    fun recheckNotifications() {
        notificationsAllowed = Notifications.canPost(context, Notifications.NotifyChannel.APP_UPDATES)
        requestNotificationsAllowed = Notifications.canPost(context, Notifications.NotifyChannel.REQUESTS)
        newChaptersAllowed = Notifications.canPost(context, Notifications.NotifyChannel.NEW_CHAPTERS)
    }
    // Re-read on every return too: the reader may just have removed it.
    var oldAppInstalled by remember { mutableStateOf(false) }
    LifecycleResumeEffect(Unit) {
        recheckNotifications()
        oldAppInstalled = OldApp.isInstalled(context)
        onPauseOrDispose {}
    }
    // One permission prompt for every switch.
    val askNotifications = rememberNotificationPermissionRequest { recheckNotifications() }
    LaunchedEffect(downloadRevision, audiobookRevision) { measure() }

    Scaffold(
        snackbarHost = { SnackbarHost(snackbar) },
        topBar = {
            TopAppBar(
                title = { Text(SettingsSections.title(section, signedIn = active?.account != null)) },
                navigationIcon = {
                    IconButton(onClick = { nav.popBackStack() }) { Icon(Icons.AutoMirrored.Filled.ArrowBack, contentDescription = "Back") }
                },
            )
        },
    ) { padding ->
        Column(Modifier.fillMaxSize().padding(padding).verticalScroll(rememberScrollState())) {
            Column(Modifier.readableWidth(720.dp)) {
                // One section of what was one long page: the same controls, in the same order.
                if (section == SettingsSections.Section.SERVER) {
                Value("Address", active?.server ?: "Not set")
                Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).padding(horizontal = 16.dp), verticalAlignment = Alignment.CenterVertically) {
                    Text("Status", style = MaterialTheme.typography.bodyLarge, modifier = Modifier.weight(1f))
                    val color = if (reachable) MaterialTheme.colorScheme.success else MaterialTheme.colorScheme.warning
                    Icon(if (reachable) Icons.Outlined.CheckCircle else Icons.Outlined.CloudOff, contentDescription = null, tint = color, modifier = Modifier.size(18.dp))
                    Text(if (reachable) "  Connected" else "  Unreachable", color = color, style = MaterialTheme.typography.bodyMedium)
                }
                Link("Change server…") { nav.navigate(ChangeServerRoute) }

                // Only on servers with sign-in on; with it off there is no account.
                active?.account?.user?.let { user ->
                    Section("Account")
                    Value("Signed in as", "${user.displayName} (@${user.username})")
                    Value("Role", user.roleLabel)
                    if (signingOut) {
                        Row(Modifier.padding(16.dp), verticalAlignment = Alignment.CenterVertically) {
                            CircularProgressIndicator(Modifier.size(18.dp), strokeWidth = 2.dp)
                            Text("  Signing out…")
                        }
                    } else {
                        Link("Sign out", color = MaterialTheme.colorScheme.error) { confirmSignOut = true }
                    }
                }
                }

                if (section == SettingsSections.Section.HOME) {
                val homeLayout by app.prefs.homeLayout.collectAsStateWithLifecycle(au.com.atomicinsights.novarr.store.HomeLayout())
                StartOnChoice(homeLayout.startOn, listen = audiobooksOffered) { start -> scope.launch { app.prefs.updateHomeLayout { it.copy(startOn = start) } } }
                val listsOffered by app.listsOffered.collectAsStateWithLifecycle()
                // Each category's row on Home (Favourites and Want to read included) is shown or hidden there.
                if (listsOffered) Link("Choose what Home shows", chevron = true) { nav.navigate(CategoriesRoute) }
                // 1.18's Home is the categories; 1.16's shelves come back here.
                SwitchRow("Show Continue on Home", homeLayout.showContinue) { on ->
                    scope.launch { app.prefs.updateHomeLayout { it.copy(showContinue = on) } }
                }
                if (homeLayout.showContinue) {
                    SwitchRow("Continue reading", homeLayout.continueReading) { on ->
                        scope.launch { app.prefs.updateHomeLayout { it.copy(continueReading = on) } }
                    }
                    if (audiobooksOffered) {
                        SwitchRow("Continue listening", homeLayout.continueListening) { on ->
                            scope.launch { app.prefs.updateHomeLayout { it.copy(continueListening = on) } }
                        }
                    }
                }
                SwitchRow(if (audiobooksOffered) "Show Reading & listening on Home" else "Show Reading on Home", homeLayout.showInProgress) { on ->
                    scope.launch { app.prefs.updateHomeLayout { it.copy(showInProgress = on) } }
                }
                // The account's, not this device's: only where the server keeps it (meta `home_prefs`), and like the categories' eyes only online.
                val promptOffered = listsOffered && meta?.homePrefs == true
                if (promptOffered) {
                    val prompt by app.categoryPrompt.state.collectAsStateWithLifecycle()
                    LaunchedEffect(Unit) { app.categoryPrompt.loadSaved() }
                    SwitchRow("Suggest categories on Home", prompt.shown ?: true, enabled = reachable) { on ->
                        scope.launch { app.categoryPrompt.set(on)?.let { snackbar.showSnackbar(it) } }
                    }
                }
                Note(
                    "Home shows a row for each of your categories, Favourites and Want to read included (show, hide or reorder them in Choose what Home shows), and new chapters. Switch on the shelves you'd like back from before. Everything in progress also stays under Library and Listen." +
                        (if (promptOffered) " Switch off Suggest categories on Home to hide the “Create your first category” card for your account, on the web and your other devices too." else "") +
                        (if (promptOffered && !reachable) " You're offline, so that one can't be changed right now." else ""),
                )
                }

                if (section == SettingsSections.Section.READING) {
                Link("Reader defaults", chevron = true) { nav.navigate(ReaderSettingsRoute) }
                // Untouched, it shows on: the volume keys turn pages in the novel Pages mode (everywhere on e-ink).
                SwitchRow("Volume keys turn pages", volumeKeys ?: true) { on -> scope.launch { app.prefs.setVolumeKeys(on) } }
                Note(
                    when {
                        volumeKeys == false -> "The volume keys change the volume, also in the reader. Page, arrow and space keys still turn pages."
                        volumeKeys == null && !eink -> "In the Pages mode for web novels; switch off and on again to use them in every reading mode. Page, arrow and space keys always turn pages."
                        else -> "Volume down goes to the next page and volume up to the previous one, in every reading mode. Page, arrow and space keys always turn pages."
                    },
                )
                }

                if (section == SettingsSections.Section.DISPLAY) {
                Text("Appearance", style = MaterialTheme.typography.bodyLarge, modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp))
                SingleChoiceSegmentedButtonRow(
                    Modifier.fillMaxWidth().padding(horizontal = 16.dp).semantics { contentDescription = "Appearance" },
                ) {
                    AppAppearance.entries.forEachIndexed { index, choice ->
                        SegmentedButton(
                            selected = choice == appearance,
                            onClick = { scope.launch { app.prefs.setAppearance(choice) } },
                            shape = SegmentedButtonDefaults.itemShape(index, AppAppearance.entries.size),
                            modifier = Modifier.heightIn(min = 48.dp),
                            label = { Text(choice.title) },
                        )
                    }
                }
                Note("Dark is Novarr's own look. The reader keeps its own theme." + if (eink) " E-ink mode is on, so the app stays black on white." else "")
                Text("E-ink mode", style = MaterialTheme.typography.bodyLarge, modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp))
                SingleChoiceSegmentedButtonRow(
                    Modifier.fillMaxWidth().padding(horizontal = 16.dp).semantics { contentDescription = "E-ink mode" },
                ) {
                    EinkMode.entries.forEachIndexed { index, mode ->
                        SegmentedButton(
                            selected = mode == einkMode,
                            onClick = { scope.launch { app.prefs.setEinkMode(mode) } },
                            shape = SegmentedButtonDefaults.itemShape(index, EinkMode.entries.size),
                            modifier = Modifier.heightIn(min = 48.dp),
                            label = { Text(mode.title) },
                        )
                    }
                }
                val onyx = Eink.isOnyx(Build.MANUFACTURER, Build.BRAND)
                Note(
                    "Black on white, no animations, bolder text and page-button support, for e-ink screens. " +
                        "Auto turns it on for Onyx Boox devices." + if (onyx) " Onyx Boox detected." else "",
                )
                // Only where the Boox can take it (and in debug builds, to try it out).
                if (app.sleepCover.supported) {
                    SwitchRow("Book cover when asleep", sleepCover) { on -> app.sleepCover.setEnabled(on) }
                    Note("The Boox shows the cover of the book you're reading when it sleeps, from the next book you open. To go back, switch this off and choose a screensaver in the Boox's settings.")
                }
                }

                if (section == SettingsSections.Section.NOTIFICATIONS) {
                // Not in the Google Play build: Play updates it.
                if (BuildConfig.SELF_UPDATE) {
                // Shows off while Android blocks them, whatever the saved choice.
                SwitchRow("Notify me about app updates", notifyUpdates && notificationsAllowed) { on ->
                    app.setUpdateNotifications(on)
                    if (on && !notificationsAllowed) askNotifications()
                }
                if (notifyUpdates && !notificationsAllowed) {
                    Note("Notifications from Novarr are blocked in Android's settings, so new versions only show here and on Home.")
                    Link("Open notification settings") { openNotificationSettings(context) }
                } else {
                    Note("Checks your server for a newer Novarr about twice a day, even while the app is closed.")
                }
                }
                // Only on servers that take requests.
                if (requestsOffered) {
                    SwitchRow("Notify me about requests", notifyRequests && requestNotificationsAllowed) { on ->
                        app.setRequestNotifications(on)
                        if (on && !requestNotificationsAllowed) askNotifications()
                    }
                    if (notifyRequests && !requestNotificationsAllowed) {
                        Note("Request notifications are blocked in Android's settings, so news about requests only shows as a dot on Requests.")
                        if (!(BuildConfig.SELF_UPDATE && notifyUpdates && !notificationsAllowed)) Link("Open notification settings") { openNotificationSettings(context) }
                    } else {
                        Note(OwnerWording.text(OwnerWording.Line.REQUEST_NOTIFICATIONS, app.isAdmin))
                    }
                }
                // Only on servers that send new chapters for it (meta `updates`).
                if (updatesOffered) {
                    SwitchRow("New chapter notifications", notifyNewChapters && newChaptersAllowed) { on ->
                        app.setNewChapterNotifications(on)
                        if (on && !newChaptersAllowed) askNotifications()
                    }
                    if (notifyNewChapters && !newChaptersAllowed) {
                        Note("New chapter notifications are blocked in Android's settings (or their “New chapters” category is off), so new chapters only show on Home.")
                        Link("Open notification settings") { openNotificationSettings(context) }
                    } else {
                        Note("One notification when series you'd caught up on get new chapters. Checked about every 2 hours while the app is closed; never makes a sound more than once in 6 hours, or between 10 pm and 7 am.")
                    }
                }

                }

                // Only on servers with audiobooks (meta `audiobooks`).
                if (section == SettingsSections.Section.LISTENING && audiobooksOffered) {
                    SkipChoice("Skip back", listeningPrefs.skipBackSeconds) { s -> scope.launch { app.prefs.updateListening { it.copy(skipBackSeconds = s) } } }
                    SkipChoice("Skip forward", listeningPrefs.skipForwardSeconds) { s -> scope.launch { app.prefs.updateListening { it.copy(skipForwardSeconds = s) } } }
                    SwitchRow("Skip silence", listeningPrefs.skipSilence) { on -> app.listening.setSkipSilence(on) }
                    SwitchRow("Volume boost", listeningPrefs.boost) { on -> app.listening.setBoost(on) }
                    SwitchRow("Download audiobooks on Wi-Fi only", listeningPrefs.wifiOnlyDownloads) { on ->
                        scope.launch { app.prefs.updateListening { it.copy(wifiOnlyDownloads = on) } }
                    }
                    Note("Audiobooks are large: on Wi-Fi only, a download waits for Wi-Fi. Applies to downloads started from now on.")
                    SwitchRow("Upload audiobooks on Wi-Fi only", listeningPrefs.wifiOnlyUploads) { on ->
                        scope.launch { app.prefs.updateListening { it.copy(wifiOnlyUploads = on) } }
                    }
                    Note("An audiobook you upload waits for Wi-Fi. Applies to uploads started from now on.")
                }

                if (section == SettingsSections.Section.OFFLINE) {
                Link("Downloaded", trailing = offlineBytes?.let(::formatBytes) ?: "…", chevron = true) { nav.navigate(DownloadsRoute) }
                Value("Cover and page images", imageBytes?.let(::formatBytes) ?: "…")
                Value("All saved data", totalBytes?.let(::formatBytes) ?: "…")
                if (pending > 0) {
                    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).padding(horizontal = 16.dp), verticalAlignment = Alignment.CenterVertically) {
                        Text(SettingsSections.waitingToSync(pending), style = MaterialTheme.typography.bodyMedium, modifier = Modifier.weight(1f))
                        if (syncing) {
                            CircularProgressIndicator(Modifier.size(18.dp), strokeWidth = 2.dp)
                        } else {
                            TextButton(onClick = { app.scope.launch { syncing = true; app.syncAll(); syncing = false } }) { Text("Sync now") }
                        }
                    }
                }
                SwitchRow("Download chapters on Wi-Fi only", wifiOnlyChapters) { on -> scope.launch { app.prefs.setWifiOnlyChapters(on) } }
                Note("Chapters, manga and comics you download wait for Wi-Fi, and carry on when it is back while Novarr is open.")
                Link("Clear cache…", color = MaterialTheme.colorScheme.error) { confirmClear = true }
                Note(ClearCacheWording.note(audiobookCount, formatBytes(audiobookBytes)))
                }

                if (section == SettingsSections.Section.ABOUT) {
                BrandLockup(28.dp, Modifier.padding(horizontal = 16.dp, vertical = 12.dp))
                Value("App version", "${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})")
                update?.let { UpdateRow(it) }
                if (oldAppInstalled) Link("Remove the old Novarr app") { OldApp.remove(context) }
                Value("Server version", meta?.let { it.serverVersion ?: "Unknown" } ?: if (reachable) "…" else "Unavailable offline")
                meta?.let { Value("API version", "v${it.apiVersion}") }
                Link("Fonts", trailing = "Geist, Geist Mono, Literata", chevron = true) { showFonts = true }
                SettingsSections.privacyUrl(active?.server)?.let { url -> Link("Privacy policy") { openInBrowser(context, url) } }
                Note("Fonts: Geist, Geist Mono, Literata — SIL Open Font License.")
                }
            }
        }
    }

    if (showFonts) FontLicences { showFonts = false }

    if (confirmClear) {
        AlertDialog(
            onDismissRequest = { confirmClear = false },
            title = { Text("Clear all cached data?") },
            text = { Text(ClearCacheWording.dialog(audiobookCount, formatBytes(audiobookBytes))) },
            confirmButton = {
                TextButton(onClick = {
                    confirmClear = false
                    scope.launch { app.clearCaches(); measure() }
                }) { Text("Clear cache", color = MaterialTheme.colorScheme.error) }
            },
            dismissButton = { TextButton(onClick = { confirmClear = false }) { Text("Cancel") } },
        )
    }
    if (confirmSignOut) {
        AlertDialog(
            onDismissRequest = { confirmSignOut = false },
            title = { Text("Sign out of this server?") },
            text = {
                Text(
                    if (pending > 0) "Some of your reading or listening progress hasn't synced yet. It stays on this device and is sent the next time you sign in to this account."
                    else "Your offline chapters for this account stay on this device.",
                )
            },
            confirmButton = {
                TextButton(onClick = {
                    confirmSignOut = false
                    scope.launch { signingOut = true; app.signOut(); signingOut = false }
                }) { Text("Sign out", color = MaterialTheme.colorScheme.error) }
            },
            dismissButton = { TextButton(onClick = { confirmSignOut = false }) { Text("Cancel") } },
        )
    }
}

@Composable
private fun Section(title: String) {
    Column {
        HorizontalDivider(Modifier.padding(top = 12.dp))
        Text(
            title,
            style = MaterialTheme.typography.titleSmall,
            color = MaterialTheme.colorScheme.primary,
            modifier = Modifier.padding(start = 16.dp, top = 16.dp, bottom = 4.dp).semantics { heading() },
        )
    }
}

@Composable
private fun Value(label: String, value: String) {
    Row(
        Modifier.fillMaxWidth().heightIn(min = 48.dp).padding(horizontal = 16.dp, vertical = 8.dp).semantics(mergeDescendants = true) {},
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(label, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.weight(1f))
        Text(value, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant, modifier = Modifier.padding(start = 12.dp))
    }
}

@Composable
private fun Link(title: String, trailing: String? = null, chevron: Boolean = false, color: Color = MaterialTheme.colorScheme.primary, onClick: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .clickable(role = Role.Button, onClick = onClick)
            .heightIn(min = 48.dp)
            .padding(horizontal = 16.dp, vertical = 8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(title, style = MaterialTheme.typography.bodyLarge, color = if (chevron) MaterialTheme.colorScheme.onSurface else color, modifier = Modifier.weight(1f))
        trailing?.let { Text(it, style = MaterialTheme.typography.bodyMedium, color = MaterialTheme.colorScheme.onSurfaceVariant) }
        if (chevron) Icon(Icons.AutoMirrored.Filled.KeyboardArrowRight, contentDescription = null, tint = MaterialTheme.colorScheme.onSurfaceVariant)
    }
}

@Composable
private fun SwitchRow(title: String, checked: Boolean, enabled: Boolean = true, onChange: (Boolean) -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .toggleable(value = checked, enabled = enabled, role = Role.Switch, onValueChange = onChange)
            .heightIn(min = 48.dp)
            .padding(horizontal = 16.dp, vertical = 4.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(
            title,
            style = MaterialTheme.typography.bodyLarge,
            color = if (enabled) Color.Unspecified else MaterialTheme.colorScheme.onSurfaceVariant,
            modifier = Modifier.weight(1f),
        )
        Switch(checked = checked, onCheckedChange = null, enabled = enabled)
    }
}

/** "Start on": the tab the app opens on (Listen only on servers with audiobooks). */
@Composable
private fun StartOnChoice(current: au.com.atomicinsights.novarr.store.StartOn, listen: Boolean, onChange: (au.com.atomicinsights.novarr.store.StartOn) -> Unit) {
    Text("Start on", style = MaterialTheme.typography.bodyLarge, modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp))
    val choices = au.com.atomicinsights.novarr.store.StartOn.entries.filter { listen || it != au.com.atomicinsights.novarr.store.StartOn.LISTEN }
    SingleChoiceSegmentedButtonRow(Modifier.fillMaxWidth().padding(horizontal = 16.dp).semantics { contentDescription = "Start on" }) {
        choices.forEachIndexed { index, choice ->
            SegmentedButton(
                selected = choice == current,
                onClick = { onChange(choice) },
                shape = SegmentedButtonDefaults.itemShape(index, choices.size),
                modifier = Modifier.heightIn(min = 48.dp),
                label = { Text(choice.title) },
            )
        }
    }
}

/** A skip interval: 10, 15, 30, 45 or 60 seconds. */
@Composable
private fun SkipChoice(title: String, seconds: Int, onChange: (Int) -> Unit) {
    Text(title, style = MaterialTheme.typography.bodyLarge, modifier = Modifier.padding(horizontal = 16.dp, vertical = 8.dp))
    SingleChoiceSegmentedButtonRow(Modifier.fillMaxWidth().padding(horizontal = 16.dp).semantics { contentDescription = "$title seconds" }) {
        val choices = ListeningPrefs.SKIP_CHOICES
        choices.forEachIndexed { index, choice ->
            SegmentedButton(
                selected = choice == seconds,
                onClick = { onChange(choice) },
                shape = SegmentedButtonDefaults.itemShape(index, choices.size),
                modifier = Modifier.heightIn(min = 48.dp),
                label = { Text("${choice}s") },
            )
        }
    }
}

@Composable
private fun Note(text: String) {
    Text(
        text,
        style = MaterialTheme.typography.bodySmall,
        color = MaterialTheme.colorScheme.onSurfaceVariant,
        modifier = Modifier.padding(horizontal = 16.dp, vertical = 4.dp),
    )
}

/** The bundled fonts' licences (assets/licenses), as the SIL OFL asks. */
@Composable
private fun FontLicences(onDismiss: () -> Unit) {
    val context = LocalContext.current
    val text = remember {
        listOf("OFL-Geist.txt", "OFL-Literata.txt").joinToString("\n\n") { name ->
            runCatching { context.assets.open("licenses/$name").bufferedReader().use { it.readText() } }.getOrDefault("")
        }
    }
    AlertDialog(
        onDismissRequest = onDismiss,
        title = { Text("Fonts") },
        text = {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                Text("Geist and Geist Mono (Vercel) and Literata (TypeTogether for Google) are used under the SIL Open Font License 1.1.", style = MaterialTheme.typography.bodyMedium)
                Spacer(Modifier.height(12.dp))
                Text(text, style = MaterialTheme.typography.bodySmall.copy(fontFamily = BrandFonts.GeistMono), color = MaterialTheme.colorScheme.onSurfaceVariant)
            }
        },
        confirmButton = { TextButton(onClick = onDismiss) { Text("Done") } },
    )
}
