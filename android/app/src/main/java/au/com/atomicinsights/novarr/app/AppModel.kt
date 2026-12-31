package au.com.atomicinsights.novarr.app

import android.content.Context
import android.content.Intent
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.os.Build
import android.provider.Settings
import java.io.File
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import okhttp3.Cache
import okhttp3.OkHttpClient
import au.com.atomicinsights.novarr.BuildConfig
import au.com.atomicinsights.novarr.api.AndroidRelease
import au.com.atomicinsights.novarr.api.ApiClient
import au.com.atomicinsights.novarr.api.ApiError
import au.com.atomicinsights.novarr.api.AuthTokenResponse
import au.com.atomicinsights.novarr.api.DeviceIdentity
import au.com.atomicinsights.novarr.api.ServerMeta
import au.com.atomicinsights.novarr.api.ServerUrl
import au.com.atomicinsights.novarr.api.rethrowIfCancellation
import au.com.atomicinsights.novarr.domain.AppMove
import au.com.atomicinsights.novarr.domain.AppUpdate
import au.com.atomicinsights.novarr.playback.AudiobookDownloads
import au.com.atomicinsights.novarr.playback.AndroidSpeechAudio
import au.com.atomicinsights.novarr.playback.AndroidSpeechEngine
import au.com.atomicinsights.novarr.playback.ListeningModel
import au.com.atomicinsights.novarr.playback.ReadAloudModel
import au.com.atomicinsights.novarr.playback.ReadAloudService
import au.com.atomicinsights.novarr.domain.RequestFeed
import au.com.atomicinsights.novarr.domain.Requests
import au.com.atomicinsights.novarr.domain.ServerProbe
import au.com.atomicinsights.novarr.domain.StalledQueues
import au.com.atomicinsights.novarr.store.AppPrefs
import au.com.atomicinsights.novarr.store.Credential
import au.com.atomicinsights.novarr.store.CredentialStore
import au.com.atomicinsights.novarr.store.KeystoreSecretBox
import au.com.atomicinsights.novarr.store.OfflineStore
import au.com.atomicinsights.novarr.store.PendingWrite
import au.com.atomicinsights.novarr.store.WriteKind
import au.com.atomicinsights.novarr.store.WriteQueue
import au.com.atomicinsights.novarr.store.hasUnsentChapterWrite
import au.com.atomicinsights.novarr.store.unsentHighlights

/** Who the app is talking to, and as whom. */
sealed interface Session {
    /** Reading the saved server at launch. */
    data object Starting : Session

    /** No server yet: show Connect. */
    data object NoServer : Session

    /**
     * Sign-in is on for this server and nobody is signed in: show sign-in with
     * the server prefilled. There is no client, store or queue (queued writes
     * stay on disk for the next sign-in), so nothing can loop on 401.
     */
    data class SignIn(val server: String, val notice: String?, val lastUsername: String?) : Session

    /** Reading: a client (with the token, if any) and this (server, user)'s store and queue. */
    data class Active(
        val server: String,
        val client: ApiClient,
        val store: OfflineStore,
        val queue: WriteQueue,
        /** Null with sign-in off: everything is the owner's. */
        val account: Credential?,
    ) : Session {
        /** Changes whenever the server or user does, so screens are rebuilt and never show another account's data. */
        val id: String get() = "$server|${account?.user?.id ?: "-"}"
    }
}

/** A read that may have come from the offline cache. */
data class Loaded<T>(val value: T?, val fromCache: Boolean, val error: ApiError?)

/**
 * App-wide state (the iOS AppModel): the configured server, who is signed in
 * to it, its client, offline store and write queue, plus connectivity. All
 * state changes happen on the main thread.
 */
class AppModel(private val context: Context) {
    val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    val prefs = AppPrefs(context)
    private val credentials = CredentialStore(File(context.filesDir, "credentials"), KeystoreSecretBox())
    private val storageBase = File(context.filesDir, "Novarr/servers")

    /** API calls: a modest HTTP cache so ETag revalidation (304) works for the big lists. */
    val http: OkHttpClient = OkHttpClient.Builder()
        .cache(Cache(File(context.cacheDir, "http"), 64L shl 20))
        .connectTimeout(10, TimeUnit.SECONDS)
        .readTimeout(60, TimeUnit.SECONDS)
        .build()

    /** Images (covers, pre-signed manga pages): no cache of its own and never any credentials. */
    val imageHttp: OkHttpClient = http.newBuilder().cache(null).build()

    /** Audiobook streaming and downloads: no HTTP cache (big files); headers are added per request (playback.AudioDataSource). */
    val audioHttp: OkHttpClient = http.newBuilder().cache(null).readTimeout(30, TimeUnit.SECONDS).build()

    private val _session = MutableStateFlow<Session>(Session.Starting)
    val session: StateFlow<Session> = _session.asStateFlow()

    private val _meta = MutableStateFlow<ServerMeta?>(null)
    val serverMeta: StateFlow<ServerMeta?> = _meta.asStateFlow()

    /** When meta last answered (epoch ms); null until it has. */
    private var metaFetchedAt: Long? = null

    /** A meta request is running, or the launch one is still to come: [refreshMetaIfDue] waits for it. */
    private var metaRefreshing = true

    /** The launch has read the saved server and set the first session: [moveIn] waits for it. */
    private val started = CompletableDeferred<Unit>()

    /** "Remove the old Novarr app?" was asked in this app start (AppMove.shouldOfferRemoval). */
    var oldAppRemovalOffered = false

    /** Whether the last request reached the server. */
    private val _reachable = MutableStateFlow(true)
    val isReachable: StateFlow<Boolean> = _reachable.asStateFlow()

    /** The network in use is Wi-Fi, or another unmetered one (what WorkManager calls UNMETERED for the audiobook downloads). */
    private val _onWifi = MutableStateFlow(false)
    val onWifi: StateFlow<Boolean> = _onWifi.asStateFlow()

    /**
     * Bumped each time a request is known to have reached the server
     * ([noteSuccess], meta, writes sent), so a screen whose own request failed
     * can try once more when the server answers again, even when
     * [isReachable] never went false.
     */
    private val _serverAnswered = MutableStateFlow(0)
    val serverAnswered: StateFlow<Int> = _serverAnswered.asStateFlow()

    private val _pending = MutableStateFlow(0)
    val pendingWrites: StateFlow<Int> = _pending.asStateFlow()

    /** What a flush left behind, reading and listening, tried again while the app is in the foreground. */
    val stalledQueues = StalledQueues(scope) { inForeground() }

    /** Asks for meta while the server is marked unreachable, so the app finds out by itself that it is back. */
    val serverProbe = ServerProbe(
        scope,
        needed = { !_reachable.value && currentServer != null },
        inForeground = { inForeground() },
        // One already running (Settings, a chapter search) answers just as well.
        ask = { if (!metaRefreshing) refreshMeta() },
    )

    /** Bumped after read-state or library changes so list screens know to reload. */
    private val _revision = MutableStateFlow(0)
    val readStateRevision: StateFlow<Int> = _revision.asStateFlow()

    /**
     * Bumped whenever the write queue changed (a write queued, or some sent),
     * position-only writes included, so screens that apply the unsent writes
     * locally (Continue: [au.com.atomicinsights.novarr.domain.ResumeRule]) re-read them.
     */
    private val _queueRevision = MutableStateFlow(0)
    val queueRevision: StateFlow<Int> = _queueRevision.asStateFlow()

    lateinit var device: DeviceIdentity
        private set

    val downloads = DownloadManager(this)

    /** In-app update: downloads the server's APK and hands it to Android's installer. */
    val updater = AppUpdater(context, imageHttp, scope, prefs)

    /** Settings' "Book cover when asleep": the book being read as an Onyx Boox's sleep image. */
    val sleepCover = SleepCoverPublisher(context, prefs, scope)

    /** The launcher entry's icon (light on an Onyx Boox), set when the app goes to the background. */
    val appIcon = AppIcon(context, scope)
    val checks = ChapterChecks(onChaptersChanged = { libraryChanged() })

    val active: Session.Active? get() = _session.value as? Session.Active

    /** A tapped notification asked for Home; MainNavigation goes there and clears it. */
    private val _openHome = MutableStateFlow(false)
    val openHomeRequest: StateFlow<Boolean> = _openHome.asStateFlow()

    /** The request notification feed (background, foreground and the Requests screen). */
    val requestFeed = RequestFeedSync(context, prefs)

    /** Whether the current server offers reader requests (its last meta; saved, so known offline). */
    private val _requestsOffered = MutableStateFlow(false)
    val requestsOffered: StateFlow<Boolean> = _requestsOffered.asStateFlow()

    /** A tapped request notification asked for the Requests screen; MainNavigation goes there and clears it. */
    private val _openRequests = MutableStateFlow<RequestFeed.Target?>(null)
    val openRequestsRequest: StateFlow<RequestFeed.Target?> = _openRequests.asStateFlow()

    /** The new-chapters notification's state (background check, app start, tap, swipe). */
    val chapterUpdates = ChapterUpdatesSync(context, prefs)

    /** Whether the current server sends new chapters for the combined notification (meta `updates`; saved). */
    private val _updatesOffered = MutableStateFlow(false)
    val updatesOffered: StateFlow<Boolean> = _updatesOffered.asStateFlow()

    /** Whether the current server has reading lists (meta `lists`; saved, so known offline). Without it lists are hidden. */
    private val _listsOffered = MutableStateFlow(false)
    val listsOffered: StateFlow<Boolean> = _listsOffered.asStateFlow()

    /** The reader's lists for this session (Library and the series screen). */
    val lists = ListsModel(this)

    /** Whether Home suggests making a first category: the account's choice (Home and Settings). */
    val categoryPrompt = CategoryPromptModel(this)

    /** Whether the current server has audiobooks (meta `audiobooks`; saved, so known offline). Without it they are hidden. */
    /** The built-in "Favourites" list (meta `favourites`): the heart, the Favourites screen and the car's folder. */
    private val _favouritesOffered = MutableStateFlow(false)
    val favouritesOffered: StateFlow<Boolean> = _favouritesOffered.asStateFlow()

    private val _audiobooksOffered = MutableStateFlow(false)
    val audiobooksOffered: StateFlow<Boolean> = _audiobooksOffered.asStateFlow()

    /** Whether the current server knows comics (meta `comics`; saved, so known offline): Library's Comics tab, the Comics request option. */
    private val _comicsOffered = MutableStateFlow(false)
    val comicsOffered: StateFlow<Boolean> = _comicsOffered.asStateFlow()

    /** Whether the current server searches inside chapters (meta `search`; saved, so known offline). Without it that search is hidden. */
    private val _chapterSearchOffered = MutableStateFlow(false)
    val chapterSearchOffered: StateFlow<Boolean> = _chapterSearchOffered.asStateFlow()

    /** Whether the current server has the Series by author list and the author's page (meta `series_authors`; saved, so known offline). Without it nothing leads there. */
    private val _seriesAuthorsOffered = MutableStateFlow(false)
    val seriesAuthorsOffered: StateFlow<Boolean> = _seriesAuthorsOffered.asStateFlow()

    /** Whether meta has answered since launch (a saved "not offered" is only acted on after a real answer). */
    val metaKnown: Boolean get() = _meta.value != null

    /** A tapped playback notification asked for the player; MainNavigation opens it and clears it. */
    private val _openPlayer = MutableStateFlow(false)
    val openPlayerRequest: StateFlow<Boolean> = _openPlayer.asStateFlow()
    fun openPlayer() { _openPlayer.value = true }
    fun playerOpened() { _openPlayer.value = false }

    /** A tapped new-chapters notification asked for one series; MainNavigation opens it (over Home) and clears it. */
    private val _openSeries = MutableStateFlow<Int?>(null)
    val openSeriesRequest: StateFlow<Int?> = _openSeries.asStateFlow()

    /**
     * The sign-in code and link-code steps after the password form: in
     * memory here, so rotation keeps them and process death drops them.
     */
    val signInFlow = SignInFlow(
        scope = scope,
        client = { server, token -> ApiClient(server, http, device, token) },
        device = { device },
        complete = { server, response, username -> completeSignIn(server, response, username) },
    )

    /** The Requests screen's search, per session (Session.Active.id), so it survives leaving the screen. */
    var requestSearchMemory: Pair<String, Requests.SearchMemory>? = null

    /**
     * The members of the book series tile last tapped (Library, Listen), by
     * [au.com.atomicinsights.novarr.domain.BookSeries.key], so its page opens with them
     * at once. In memory only: after a restart the page reads the saved lists.
     */
    val bookSeriesSeeds = mutableMapOf<String, Pair<List<au.com.atomicinsights.novarr.api.NovelSummary>, List<au.com.atomicinsights.novarr.api.AudiobookSummary>>>()

    /** The library as a screen shows it; [fromCache]: its saved copy, not (yet) the server's. */
    class ShownLibrary(val novels: List<au.com.atomicinsights.novarr.api.NovelSummary>, val fromCache: Boolean)

    /**
     * The Library's list when a comic collection's tile was tapped, so its
     * page opens at once with what the Library showed, without a request.
     * Taken (and cleared) by that page; after a restart it reads the saved list.
     */
    var collectionLibrary: ShownLibrary? = null

    /**
     * Owner: what the Match to a book screen did to an audiobook (matched,
     * kept on its own, its ebook asked for), for the screen it closes back
     * to: the player refreshes that audiobook and shows [AudiobookMatchOutcome.message]
     * (empty: nothing to say), Listen reloads its list. Cleared by whoever showed it.
     */
    val audiobookMatchOutcome = MutableStateFlow<au.com.atomicinsights.novarr.domain.AudiobookMatchOutcome?>(null)

    /** The audiobook player (its ExoPlayer lives in playback.PlaybackService). */
    val listening: ListeningModel = ListeningModel(context, this)

    /** Read-aloud in the text reader (its notification is playback.ReadAloudService's). */
    val readAloud = ReadAloudModel(
        scope,
        AndroidSpeechEngine(context),
        AndroidSpeechAudio(context),
        loadPrefs = prefs::readAloud,
        savePrefs = { prefs.setReadAloud(it) },
        audiobookPlaying = listening.nowPlaying.map { it?.playing == true },
        pauseAudiobook = listening::pause,
        // Started from the reader, so the app is in front. Without the service it still reads, with no notification.
        onStarted = { runCatching { context.startService(Intent(context, ReadAloudService::class.java)) } },
    )

    /** Everything recorded here and not sent yet: reading writes and listening positions (Settings). */
    val waitingToSync: Flow<Int> = combine(_pending, listening.unsent) { reading, listening -> reading + listening }

    /** The "Continue" widget and the launcher shortcuts. */
    val continueSurfaces = ContinueSurfaces(context, this)

    /** Audiobook downloads for offline listening (WorkManager). */
    val audiobookDownloads = AudiobookDownloads(context, this)

    /** Audiobooks this account uploads to the server (WorkManager, chunked and resumable). */
    val audiobookUploads = AudiobookUploadManager(context, this)

    init {
        // The Google Play build never updates itself: the updater is never started.
        if (BuildConfig.SELF_UPDATE) updater.cleanUp()
        Notifications.ensureChannels(context)
        scope.launch {
            clearInstalledUpdateNotice()
            // KEEP: a schedule that already exists keeps its timing.
            BackgroundChecks.sync(context, prefs)
        }
        scope.launch {
            val (identity, isNew) = DeviceIdentity.resolve(prefs.deviceId(), deviceName())
            if (isNew) prefs.setDeviceId(identity.id)
            device = identity
            val server = prefs.serverUrl()?.let(ServerUrl::normalize)
            if (server == null) {
                metaRefreshing = false
                _session.value = Session.NoServer
                started.complete(Unit)
            } else {
                _requestsOffered.value = prefs.requestsOffered(server) == true
                _updatesOffered.value = prefs.featureOffered(server, FEATURE_UPDATES) == true
                _listsOffered.value = prefs.featureOffered(server, FEATURE_LISTS) == true
                _audiobooksOffered.value = prefs.featureOffered(server, FEATURE_AUDIOBOOKS) == true
                _favouritesOffered.value = prefs.featureOffered(server, FEATURE_FAVOURITES) == true
                _comicsOffered.value = prefs.featureOffered(server, FEATURE_COMICS) == true
                _chapterSearchOffered.value = prefs.featureOffered(server, FEATURE_SEARCH) == true
                _seriesAuthorsOffered.value = prefs.featureOffered(server, FEATURE_SERIES_AUTHORS) == true
                configure(server, notice = null)
                started.complete(Unit)
                // Learn whether the server now wants a sign-in (it may have turned auth on
                // since last time) and whether it publishes a newer app.
                refreshMeta()
            }
        }
        scope.launch { _reachable.collect { if (it) serverProbe.stop() else serverProbe.lost() } }
        watchConnectivity()
    }

    // Server

    /** Saves a server that ApiClient.meta() already verified. */
    fun connect(server: String, meta: ServerMeta) = scope.launch {
        saveServer(server)
        prefs.setAuthRequired(server, meta.requiresSignIn)
        _meta.value = meta
        metaFetchedAt = System.currentTimeMillis()
        noteAnswered()
        _requestsOffered.value = meta.requests
        _updatesOffered.value = meta.updates
        _listsOffered.value = meta.lists
        _audiobooksOffered.value = meta.audiobooks
        _favouritesOffered.value = meta.favourites
        _comicsOffered.value = meta.comics
        _chapterSearchOffered.value = meta.search
        _seriesAuthorsOffered.value = meta.seriesAuthors
        noteRequestsOffered(server, meta.requests)
        noteFeaturesOffered(server, meta)
        configure(server, notice = null)
    }

    /** The first part of [connect] (and of [moveIn]): [server] becomes this app's server. */
    private suspend fun saveServer(server: String) {
        // Another server: its new-chapters cursor and pending series start over.
        if (prefs.serverUrl()?.let(ServerUrl::normalize) != ServerUrl.normalize(server)) chapterUpdates.reset()
        // A code or link code belongs to the server it was asked from.
        signInFlow.reset()
        prefs.setServerUrl(server)
    }

    /**
     * Moving in from the old app (MoveInActivity, AppMove.Plan.Move): its
     * settings ([entries]) first, then its [server] as [connect] saves one,
     * then its sign-in ([credential]; null: it was not signed in) through the
     * same ending as every sign-in ([signedIn]). Meta is then fetched as at
     * launch (sign-in switch, features, a newer app). False when this app
     * already had a server by then (nothing is taken).
     */
    suspend fun moveIn(server: String, credential: Credential?, entries: List<AppMove.PrefEntry>): Boolean {
        started.await()
        if (!prefs.serverUrl().isNullOrEmpty()) return false
        // Stored exactly as sent; the session uses it normalized, as the launch does.
        val base = ServerUrl.normalize(server) ?: return false
        prefs.importEntries(entries)
        // The old app's device id came with its settings: this run speaks as that device from here
        // on (its token, its reading positions), not as the one made at launch.
        prefs.deviceId()?.takeIf(DeviceIdentity::isValidId)?.let { device = device.copy(id = it) }
        saveServer(server)
        if (credential != null) {
            signedIn(base, credential, credential.user.username)
        } else {
            configure(base, notice = null)
        }
        scope.launch { refreshMeta() }
        return true
    }

    private suspend fun configure(server: String, notice: String?) {
        val required = prefs.authRequired(server)
        val credential = if (required != false) credentials.credential(server) else null
        when {
            credential != null -> activate(server, credential)
            required == true -> requireSignIn(server, notice)
            else -> activate(server, null)
        }
    }

    /** Starts a session: a client (with the token, if any) and the store and queue for this server and user. */
    private suspend fun activate(server: String, credential: Credential?) {
        checks.cancelAll()
        downloads.cancelAll()
        // Signed in (or sign-in is off): no code screen or link code is left running.
        signInFlow.reset()
        val client = ApiClient(server, http, device, credential?.token) { rejected ->
            scope.launch { handleUnauthorized(rejected) }
        }
        val directory = withContext(Dispatchers.IO) { OfflineStore.resolveDirectory(storageBase, server, credential?.user) }
        val store = OfflineStore(directory)
        val queue = withContext(Dispatchers.IO) { WriteQueue(store.writeQueueFile) }
        lists.reset()
        categoryPrompt.reset()
        _session.value = Session.Active(server, client, store, queue, credential)
        _pending.value = queue.count()
        _revision.update { it + 1 }
        // Never in the caller's scope: the screen that started this (sign-in)
        // goes away with the session change, and a flush cancelled between a
        // write's send and its removal would send it twice.
        scope.launch { flushWrites() }
        // What the last run of the app was still downloading, and what it left behind.
        scope.launch { downloads.resume() }
        scope.launch { audiobookDownloads.sweep() }
        // Just signed in: request news for this account, as the dot on Requests.
        pollRequestFeed()
    }

    /** Ends the session without touching anything on disk: the queue file stays for the next sign-in. */
    private suspend fun requireSignIn(server: String, notice: String?) {
        checks.cancelAll()
        downloads.cancelAll()
        val unsent = _pending.value + listening.unsent.value
        val text = if (notice != null && unsent > 0) {
            "$notice Your unsynced progress is kept and will be sent after you sign in."
        } else {
            notice
        }
        _pending.value = 0
        lists.reset()
        categoryPrompt.reset()
        _session.value = Session.SignIn(server, text, prefs.lastUsername(server))
        _revision.update { it + 1 }
    }

    val currentServer: String?
        get() = when (val s = _session.value) {
            is Session.Active -> s.server
            is Session.SignIn -> s.server
            else -> null
        }

    suspend fun refreshMeta() {
        val server = currentServer ?: return
        metaRefreshing = true
        try {
            // Meta is public, so this works signed out too.
            val meta = ApiClient(server, http).meta()
            if (currentServer != server) return
            metaFetchedAt = System.currentTimeMillis()
            apply(meta, server)
            SavedCopyRetry.noteAnswer()
            noteSuccess()
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            noteFailure(ApiError.from(e))
            return
        } finally {
            metaRefreshing = false
        }
        refreshAccount()
        // Launch (or Settings): anything new since last time, as the dot on Requests.
        pollRequestFeed()
    }

    /**
     * Meta outside launch and Settings (back in the foreground, Home): only
     * when the last answer is older than [AppUpdate.META_REFRESH_MS], so a
     * newly published APK is noticed without asking on every screen.
     */
    fun refreshMetaIfDue() {
        if (metaRefreshing || !AppUpdate.metaDue(metaFetchedAt, System.currentTimeMillis())) return
        scope.launch { refreshMeta() }
    }

    /** The server's APK when it is newer than this app, else null (the Settings row). */
    val availableUpdate: Flow<AndroidRelease?> = _meta.map { meta ->
        AppUpdate.ownRelease(meta, BuildConfig.APPLICATION_ID, BuildConfig.SELF_UPDATE)?.takeIf { AppUpdate.available(it, BuildConfig.VERSION_CODE) }
    }

    /** [availableUpdate] unless its banner was dismissed (Home). */
    val updateBanner: Flow<AndroidRelease?> = combine(_meta, prefs.dismissedUpdateBuild) { meta, dismissed ->
        AppUpdate.ownRelease(meta, BuildConfig.APPLICATION_ID, BuildConfig.SELF_UPDATE)?.takeIf { AppUpdate.available(it, BuildConfig.VERSION_CODE, dismissed) }
    }

    /** Hides the banner for [release]'s build; a newer build brings it back. */
    fun dismissUpdate(release: AndroidRelease) {
        val build = release.build ?: return
        scope.launch { prefs.setDismissedUpdateBuild(build) }
    }

    /**
     * The banner or Settings row is showing [release]: a notification about it
     * goes, and the background check won't post one for this build later.
     */
    fun updateShown(release: AndroidRelease) {
        Notifications.cancel(context, Notifications.APP_UPDATE_ID)
        val build = release.build ?: return
        scope.launch { prefs.noteUpdateNotified(build) }
    }

    /** After an update installed: the "newer version" notification for that build (or an older one) goes. */
    suspend fun clearInstalledUpdateNotice() {
        val notified = prefs.notifiedUpdateBuild() ?: return
        if (notified <= BuildConfig.VERSION_CODE) Notifications.cancel(context, Notifications.APP_UPDATE_ID)
    }

    /** Settings' "Notify me about app updates": schedules or cancels the background check. */
    fun setUpdateNotifications(on: Boolean) = scope.launch {
        prefs.setUpdateNotifications(on)
        if (!on) Notifications.cancel(context, Notifications.APP_UPDATE_ID)
        BackgroundChecks.sync(context, prefs)
    }

    /**
     * Whether Home should ask for the notification permission now: Android
     * 13+, not granted, the switch on, and never asked before (asking counts
     * as asked, whatever the answer).
     */
    suspend fun takeNotificationPermissionPrompt(): Boolean {
        if (!Notifications.needsPermission(context)) return false
        val wanted = (BuildConfig.SELF_UPDATE && prefs.updateNotifications.first()) ||
            (_requestsOffered.value && prefs.requestNotifications.first()) ||
            (_updatesOffered.value && prefs.newChapterNotifications.first())
        if (!wanted || prefs.notificationPermissionAsked()) return false
        prefs.setNotificationPermissionAsked()
        return true
    }

    // New chapters and reading lists

    /**
     * The server's offer of the new-chapters feed and of reading lists, from
     * a meta answer: saved per server (for the worker and offline launches),
     * the background work rescheduled when the feed's offer changed.
     */
    suspend fun noteFeaturesOffered(server: String, meta: ServerMeta) {
        if (server == currentServer) {
            _updatesOffered.value = meta.updates
            _listsOffered.value = meta.lists
            _audiobooksOffered.value = meta.audiobooks
            _favouritesOffered.value = meta.favourites
            _comicsOffered.value = meta.comics
            _chapterSearchOffered.value = meta.search
            _seriesAuthorsOffered.value = meta.seriesAuthors
        }
        prefs.setFeatureOffered(server, FEATURE_LISTS, meta.lists)
        prefs.setFeatureOffered(server, FEATURE_FAVOURITES, meta.favourites)
        prefs.setFeatureOffered(server, FEATURE_AUDIOBOOKS, meta.audiobooks)
        prefs.setFeatureOffered(server, FEATURE_COMICS, meta.comics)
        prefs.setFeatureOffered(server, FEATURE_SEARCH, meta.search)
        prefs.setFeatureOffered(server, FEATURE_SERIES_AUTHORS, meta.seriesAuthors)
        if (prefs.featureOffered(server, FEATURE_UPDATES) == meta.updates) return
        prefs.setFeatureOffered(server, FEATURE_UPDATES, meta.updates)
        if (!meta.updates) chapterUpdates.reset()
        BackgroundChecks.sync(context, prefs)
    }

    /** Settings' "New chapter notifications": off cancels it, forgets what was pending and stops the check. */
    fun setNewChapterNotifications(on: Boolean) = scope.launch {
        prefs.setNewChapterNotifications(on)
        if (!on) chapterUpdates.reset()
        BackgroundChecks.sync(context, prefs)
    }

    /** In the app (back in the foreground, or the notification tapped): the new-chapters notification is seen. */
    fun clearNewChapters() {
        scope.launch { chapterUpdates.clearPending() }
    }

    fun openSeries(novelId: Int) {
        _openSeries.value = novelId
    }

    fun seriesOpened() {
        _openSeries.value = null
    }

    // Reader requests

    /**
     * The server's offer of requests, from a meta answer: saved per server
     * (so the hourly worker and an offline launch know it), and the
     * background work rescheduled when it changed.
     */
    suspend fun noteRequestsOffered(server: String, offered: Boolean) {
        if (server == currentServer) _requestsOffered.value = offered
        if (prefs.requestsOffered(server) == offered) return
        prefs.setRequestsOffered(server, offered)
        BackgroundChecks.sync(context, prefs)
    }

    /** Settings' "Notify me about requests": the worker runs hourly while it is on. */
    fun setRequestNotifications(on: Boolean) = scope.launch {
        prefs.setRequestNotifications(on)
        BackgroundChecks.sync(context, prefs)
    }

    /** The signed-in account is the owner (always, with sign-in off). */
    val isAdmin: Boolean
        get() = active?.let { it.account == null || it.account.user.role.equals("admin", ignoreCase = true) } == true

    /** Unseen feed items for this session: the dot on the Requests entry. */
    @OptIn(ExperimentalCoroutinesApi::class)
    val requestsUnseen: Flow<Int> = _session.flatMapLatest { session ->
        if (session is Session.Active) prefs.requestsUnseen(RequestFeedSync.scope(session)) else flowOf(0)
    }

    /**
     * In the foreground (back in the app, launch, the Requests screen):
     * reads the feed into the dot. Silent on failure; the next one tries again.
     */
    fun pollRequestFeed() {
        val session = active ?: return
        if (!_requestsOffered.value) return
        scope.launch {
            // Started in the background (by the worker), the worker reads the feed itself, quietly on a 401.
            if (!inForeground()) return@launch
            try {
                requestFeed.poll(session, session.client, reportUnauthorized = true)
            } catch (e: Exception) {
                e.rethrowIfCancellation()
            }
        }
    }

    /** The Requests screen is showing ([visible]) or went away: it clears the dot and the notifications while open. */
    fun requestsScreenVisible(visible: Boolean) {
        requestFeed.screenVisible = visible
        if (!visible) return
        Notifications.cancelRequests(context)
        val session = active ?: return
        scope.launch { prefs.clearRequestsUnseen(RequestFeedSync.scope(session)) }
        pollRequestFeed()
    }

    fun openRequests(target: RequestFeed.Target) {
        _openRequests.value = target
    }

    fun requestsOpened() {
        _openRequests.value = null
    }

    fun requestHome() {
        _openHome.value = true
    }

    fun homeOpened() {
        _openHome.value = false
    }

    /** Follows the server's sign-in switch: on → sign in (or keep the session); off → no accounts at all. */
    private suspend fun apply(meta: ServerMeta, server: String) {
        _meta.value = meta
        prefs.setAuthRequired(server, meta.requiresSignIn)
        noteRequestsOffered(server, meta.requests)
        noteFeaturesOffered(server, meta)
        val session = _session.value
        if (meta.requiresSignIn) {
            if (session is Session.Active && session.account == null) {
                val credential = credentials.credential(server)
                if (credential != null) activate(server, credential) else requireSignIn(server, null)
            }
        } else if ((session is Session.Active && session.account != null) || session is Session.SignIn) {
            // The saved sign-in is kept (unused) in case sign-in comes back on.
            activate(server, null)
        }
    }

    /** Picks up a changed name or role. A 401 here ends the session like any other request. */
    private suspend fun refreshAccount() {
        val session = active ?: return
        val current = session.account ?: return
        val user = runCatching { session.client.me() }.getOrNull() ?: return
        val now = active ?: return
        if (now.account != current || user.id != current.user.id || user == current.user) return
        val updated = current.copy(user = user)
        credentials.save(updated, now.server)
        _session.value = now.copy(account = updated)
    }

    // Sign-in

    /**
     * Password sign-in. Signed in, or the code screen comes up
     * ([signInFlow]'s second step). Throws ApiError (422 wrong name or
     * password, 429 throttled, 403 `second_step_unavailable`, connectivity).
     * The password is not kept anywhere.
     */
    suspend fun signIn(username: String, password: String) {
        val server = currentServer ?: throw ApiError.InvalidServerUrl
        signInFlow.signIn(server, username, password)
    }

    /**
     * Every way of signing in ends here (password, sign-in code, link code):
     * the credential is saved and the session starts. [username] prefills the
     * next sign-in form.
     */
    private suspend fun completeSignIn(server: String, response: AuthTokenResponse, username: String) {
        if (currentServer != server) return
        signedIn(server, Credential(response.token, response.user), username)
    }

    /** The end of [completeSignIn] (and of [moveIn]): [credential] is saved and the session starts. */
    private suspend fun signedIn(server: String, credential: Credential, username: String) {
        // If saving fails the token still works until the app quits.
        credentials.save(credential, server)
        prefs.setAuthRequired(server, true)
        if (username.isNotBlank()) prefs.setLastUsername(server, username)
        clearHttpCache()
        noteAnswered()
        activate(server, credential)
    }

    /**
     * Revokes the token on the server (best effort: offline still signs out
     * here), forgets it and returns to sign-in. Queued writes stay in this
     * user's directory for their next sign-in.
     */
    suspend fun signOut() {
        val session = active ?: return
        if (session.account == null) return
        runCatching { session.client.signOut() }
        if (currentServer != session.server) return
        credentials.remove(session.server)
        clearHttpCache()
        chapterUpdates.reset()
        requireSignIn(session.server, null)
    }

    /**
     * A request was rejected with 401. Acts once per token: a late 401 from a
     * token already replaced by a new sign-in is ignored, and once on the
     * sign-in screen there is no client left to send anything, so this can't loop.
     */
    suspend fun handleUnauthorized(rejectedToken: String?) {
        val session = active ?: return
        if (rejectedToken != session.account?.token) return
        val wasSignedIn = session.account != null
        if (wasSignedIn) credentials.remove(session.server)
        // Signed out all the same: nothing about this account's series may show.
        chapterUpdates.reset()
        prefs.setAuthRequired(session.server, true)
        clearHttpCache()
        requireSignIn(
            session.server,
            if (wasSignedIn) "You've been signed out. Sign in again to continue." else "This server now asks you to sign in.",
        )
    }

    /** Responses carry per-user read state: never revalidate one account's cached copy for another. */
    private suspend fun clearHttpCache() = withContext(Dispatchers.IO) { runCatching { http.cache?.evictAll() } }

    // Reads with offline fallback

    /**
     * Fetches from the server and caches the result; if that fails, returns
     * the cached copy (marked `fromCache`) with the error.
     */
    suspend fun <T> load(key: OfflineStore.Key<T>, fetch: suspend (ApiClient) -> T): Loaded<T> {
        val session = active ?: return Loaded(null, false, ApiError.InvalidServerUrl)
        return try {
            val value = fetch(session.client)
            SavedCopyRetry.noteAnswer()
            noteSuccess()
            session.store.save(value, key)
            continueSurfaces.noteSaved(key)
            Loaded(value, false, null)
        } catch (e: Exception) {
            e.rethrowIfCancellation()
            val error = ApiError.from(e)
            noteFailure(error)
            val cached = session.store.load(key)
            Loaded(cached, cached != null, error)
        }
    }

    suspend fun <T> cached(key: OfflineStore.Key<T>): T? = active?.store?.load(key)

    /** Deletes the saved copy of [key]. */
    suspend fun removeCached(key: OfflineStore.Key<*>) {
        active?.store?.remove(key)
    }

    /**
     * A book was opened for reading: its cover becomes the Boox's sleep image
     * when that is switched on. Title, author and cover come from what the app
     * already saved (the series' page, else the library listing): no request.
     */
    fun bookOpened(novelId: Int) {
        if (!sleepCover.supported) return
        scope.launch {
            if (!prefs.sleepCover.first()) return@launch
            val summary = cached(OfflineStore.Key.novel(novelId))?.summary
                ?: cached(OfflineStore.Key.novels)?.firstOrNull { it.id == novelId }
                ?: return@launch
            sleepCover.publish(novelId, summary.name, summary.authorOrNull, summary.coverLargeUrl ?: summary.coverUrl)
        }
    }

    // Writes

    /**
     * Queues a read-state write (persisted immediately) and tries to send it.
     * The send runs in the app's scope so leaving a screen can't cut it short.
     */
    suspend fun record(kind: WriteKind, novelId: Int?) {
        val session = active ?: return
        session.queue.enqueue(kind, novelId)
        continueSurfaces.noteReading(session.store, kind, novelId)
        _pending.value = session.queue.count()
        _queueRevision.update { it + 1 }
        if (kind.changesReadState) _revision.update { it + 1 }
        scope.launch { flushWrites() }
    }

    /**
     * Sends everything waiting, reading and listening ("Sync now", the
     * background worker), after any flush already under way: when it returns,
     * each was tried. On the main thread, like every state change here.
     */
    suspend fun syncAll() = withContext(Dispatchers.Main.immediate) {
        active?.queue?.awaitIdle()
        flushWrites()
        listening.flushAll()
    }

    /**
     * Sends the queued writes. A queue left stalled is tried again with
     * backoff ([StalledQueues]: 5 s doubling to 60 s), since with the network
     * up and the server unreachable nothing else would send it until the next
     * write, network change or return to the app.
     */
    suspend fun flushWrites() {
        val session = active ?: return stalledQueues.settled(StalledQueues.Queue.READING)
        if (session.queue.count() == 0) {
            _pending.value = 0
            stalledQueues.settled(StalledQueues.Queue.READING)
            return
        }
        val outcome = session.queue.flush { kind, age ->
            if (kind is WriteKind.CreateBookmark) listening.sendBookmark(session, kind) else session.client.send(kind, age)
        }
        // The session may have ended (401) while this flush ran.
        if (active?.queue !== session.queue) return
        _pending.value = session.queue.count()
        val sent = when (outcome) {
            is WriteQueue.FlushOutcome.Drained -> outcome.sent + outcome.dropped
            is WriteQueue.FlushOutcome.Held -> outcome.sent + outcome.dropped
            is WriteQueue.FlushOutcome.Stalled -> outcome.sent
            is WriteQueue.FlushOutcome.Unauthenticated -> outcome.sent
            WriteQueue.FlushOutcome.Busy -> 0
        }
        if (sent > 0) _queueRevision.update { it + 1 }
        when (outcome) {
            is WriteQueue.FlushOutcome.Drained -> {
                stalledQueues.settled(StalledQueues.Queue.READING)
                if (outcome.sent > 0) {
                    noteAnswered()
                    _revision.update { it + 1 }
                }
            }
            // Refused by something in between, for these writes: no sign that the server can't be reached.
            // They are still tried again meanwhile, like a stalled queue.
            is WriteQueue.FlushOutcome.Held -> {
                if (outcome.sent > 0) {
                    noteAnswered()
                    _revision.update { it + 1 }
                }
                stalledQueues.stalled(StalledQueues.Queue.READING, ::flushWrites)
            }
            is WriteQueue.FlushOutcome.Stalled -> {
                _reachable.value = false
                stalledQueues.stalled(StalledQueues.Queue.READING, ::flushWrites)
            }
            // The client already reported it; the writes stay queued on disk.
            is WriteQueue.FlushOutcome.Unauthenticated -> stalledQueues.settled(StalledQueues.Queue.READING)
            // Another flush is running: its outcome decides.
            WriteQueue.FlushOutcome.Busy -> Unit
        }
        // Without the bookmarks the server refused for good.
        listening.showBookmarks()
    }

    /** Forgets a bookmark deleted before it was sent; false when it isn't waiting. */
    suspend fun discardBookmark(localId: Int): Boolean {
        val session = active ?: return false
        if (!session.queue.discardBookmark(localId)) return false
        _pending.value = session.queue.count()
        _queueRevision.update { it + 1 }
        return true
    }

    /** Position-moving writes for a series still waiting to be sent, by when they were recorded. */
    suspend fun unsentWriteTimes(novelId: Int): List<Long> =
        active?.queue?.items().orEmpty().filter { it.novelId == novelId && it.kind.movesPosition }.map { it.recordedAt }

    /** One series' writes not sent yet, oldest first (the local resume rule, [au.com.atomicinsights.novarr.domain.ResumeRule]). */
    suspend fun unsentWrites(novelId: Int): List<PendingWrite> =
        active?.queue?.items().orEmpty().filter { it.novelId == novelId }

    /** New highlights for a series still waiting to be sent. */
    suspend fun unsentHighlights(novelId: Int): List<WriteKind.CreateHighlight> =
        unsentHighlights(active?.queue?.items().orEmpty(), novelId)

    /** Whether a progress or read/unread write for this chapter is still waiting to be sent. */
    suspend fun hasUnsentWrite(chapterId: Int): Boolean =
        hasUnsentChapterWrite(active?.queue?.items().orEmpty(), chapterId)

    // Latest-position prompt

    private fun declineScope(session: Session.Active): String =
        session.server + (session.account?.let { "|user-${it.user.id}" } ?: "")

    suspend fun declinedLatestPosition(novelId: Int): Long? = active?.let { prefs.declinedAt(declineScope(it), novelId) }

    /**
     * Remembers [at] as answered for the series. Never moves back: "Jump to
     * latest" can go to another device's older place, and storing that time
     * would make the prompt ask again about newer positions already answered.
     */
    suspend fun declineLatestPosition(at: Long, novelId: Int) {
        val session = active ?: return
        val scope = declineScope(session)
        val known = prefs.declinedAt(scope, novelId)
        if (known == null || at > known) prefs.decline(scope, novelId, at)
    }

    // Library changes and checks

    fun libraryChanged() = _revision.update { it + 1 }

    fun startCheck(novelId: Int) {
        val session = active ?: return
        checks.start(novelId, session.client, scope)
    }

    // Connectivity bookkeeping

    fun noteSuccess() {
        val wasUnreachable = !_reachable.value
        noteAnswered()
        if (wasUnreachable && _pending.value > 0) scope.launch { flushWrites() }
    }

    /** The bookkeeping alone, where the queued writes are being sent already or a new session is about to send them. */
    private fun noteAnswered() {
        _reachable.value = true
        _serverAnswered.update { it + 1 }
    }

    fun noteFailure(error: ApiError) {
        if (error.isConnectivity) _reachable.value = false
    }

    /**
     * An image couldn't be fetched because its host wasn't reached. That may
     * not be the server, so nothing is marked: the server is asked, which
     * tells (and has it asked again until it answers, if it doesn't).
     */
    fun imageUnreachable() {
        if (_reachable.value && !metaRefreshing) scope.launch { refreshMeta() }
    }

    private fun watchConnectivity() {
        val manager = context.getSystemService(ConnectivityManager::class.java) ?: return
        runCatching {
            manager.registerDefaultNetworkCallback(object : ConnectivityManager.NetworkCallback() {
                override fun onAvailable(network: Network) {
                    scope.launch { flushWrites() }
                    scope.launch { listening.flush() }
                    scope.launch { serverProbe.now() }
                }

                // Always follows onAvailable, and comes again when the network changes.
                override fun onCapabilitiesChanged(network: Network, capabilities: NetworkCapabilities) {
                    _onWifi.value = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_NOT_METERED)
                }

                override fun onLost(network: Network) {
                    _onWifi.value = false
                }
            })
        }
    }

    // Storage

    suspend fun clearCaches() {
        // Downloaded audiobooks go too: nothing may be playing from them or still writing them.
        listening.pauseIfLocal()
        audiobookDownloads.cancelAll()
        active?.store?.let { downloads.clearAll(it) }
        listening.downloadsChanged()
        clearHttpCache()
        withContext(Dispatchers.IO) {
            coverCacheDir().deleteRecursively()
            // The car's copies of covers (playback.Artwork); fetched again when next shown.
            File(context.filesDir, "artwork").deleteRecursively()
        }
        downloads.contentChanged()
    }

    fun coverCacheDir(): File = File(context.cacheDir, "covers")

    /** The user's name for this device ("Pixel 8"), else the model. */
    private fun deviceName(): String {
        val userName = runCatching { Settings.Global.getString(context.contentResolver, Settings.Global.DEVICE_NAME) }.getOrNull()
        return DeviceIdentity.cleanName(userName?.takeIf { it.isNotBlank() } ?: Build.MODEL)
    }

    companion object {
        /** Meta keys for optional server features, as saved per server (AppPrefs.featureOffered). */
        const val FEATURE_UPDATES = "updates"
        const val FEATURE_LISTS = "lists"
        const val FEATURE_AUDIOBOOKS = "audiobooks"
        const val FEATURE_FAVOURITES = "favourites"
        const val FEATURE_COMICS = "comics"
        const val FEATURE_SEARCH = "search"
        const val FEATURE_SERIES_AUTHORS = "series_authors"
    }
}
