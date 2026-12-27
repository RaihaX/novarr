package au.com.atomicinsights.novarr.ui

import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.EnterTransition
import androidx.compose.animation.ExitTransition
import androidx.compose.animation.core.tween
import androidx.compose.animation.expandIn
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.animation.shrinkOut
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.MenuBook
import androidx.compose.material.icons.outlined.CollectionsBookmark
import androidx.compose.material.icons.outlined.Headphones
import androidx.compose.material.icons.outlined.Settings
import androidx.compose.material3.Icon
import androidx.compose.material3.NavigationBar
import androidx.compose.material3.NavigationBarItem
import androidx.compose.material3.NavigationRail
import androidx.compose.material3.NavigationRailItem
import androidx.compose.material3.Scaffold
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.navigation.NavDestination.Companion.hasRoute
import androidx.navigation.NavDestination.Companion.hierarchy
import androidx.navigation.NavGraph.Companion.findStartDestination
import androidx.navigation.NavHostController
import androidx.navigation.compose.NavHost
import androidx.navigation.compose.composable
import androidx.navigation.compose.currentBackStackEntryAsState
import androidx.navigation.compose.rememberNavController
import androidx.navigation.toRoute
import kotlinx.serialization.Serializable
import au.com.atomicinsights.novarr.app.ContinueSurfaces
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookMatchScreen
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookUploadScreen
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobookUploadViewModel
import au.com.atomicinsights.novarr.ui.audiobooks.AudiobooksScreen
import au.com.atomicinsights.novarr.ui.audiobooks.MiniPlayer
import au.com.atomicinsights.novarr.ui.audiobooks.PlayerScreen
import au.com.atomicinsights.novarr.ui.components.LocalApp
import au.com.atomicinsights.novarr.ui.components.isWide
import au.com.atomicinsights.novarr.ui.connect.ConnectScreen
import au.com.atomicinsights.novarr.ui.highlights.HighlightsScreen
import au.com.atomicinsights.novarr.ui.home.HomeScreen
import au.com.atomicinsights.novarr.ui.library.CollectionScreen
import au.com.atomicinsights.novarr.ui.library.LibraryScreen
import au.com.atomicinsights.novarr.ui.lists.FolderScreen
import au.com.atomicinsights.novarr.ui.lists.ManageCategoriesScreen
import au.com.atomicinsights.novarr.ui.lists.WantToReadScreen
import au.com.atomicinsights.novarr.store.StartOn
import au.com.atomicinsights.novarr.ui.components.ReloadWhenServerAnswers
import au.com.atomicinsights.novarr.ui.novel.NovelScreen
import au.com.atomicinsights.novarr.ui.reader.MangaReaderScreen
import au.com.atomicinsights.novarr.ui.reader.ReaderSettingsScreen
import au.com.atomicinsights.novarr.ui.reader.TextReaderScreen
import au.com.atomicinsights.novarr.ui.components.RequestsIcon
import au.com.atomicinsights.novarr.ui.requests.RequestsScreen
import au.com.atomicinsights.novarr.ui.series.AuthorScreen
import au.com.atomicinsights.novarr.ui.series.BookSeriesScreen
import au.com.atomicinsights.novarr.ui.series.SeriesByAuthorScreen
import au.com.atomicinsights.novarr.ui.settings.DownloadsScreen
import au.com.atomicinsights.novarr.ui.settings.SettingsScreen
import au.com.atomicinsights.novarr.ui.settings.SettingsSectionScreen
import au.com.atomicinsights.novarr.ui.stats.StatsScreen
import au.com.atomicinsights.novarr.ui.theme.LocalEink

// Type-safe routes.
@Serializable data object HomeRoute
@Serializable data object LibraryRoute
@Serializable data object SettingsRoute

/** One section of Settings ([au.com.atomicinsights.novarr.domain.SettingsSections.Section]'s name), over the list. */
@Serializable data class SettingsSectionRoute(val section: String)
@Serializable data class NovelRoute(val id: Int)

/**
 * A chapter to read. [offerLatest]: opened by choosing a chapter (continue,
 * resume, chapter list), so check whether another device read this series
 * more recently and offer to go there. Off for highlights.
 * [lookupExcerpt]: opened at a highlight (its excerpt): the reader starts at
 * that passage instead of the saved position, and treats the chapter as a
 * look-up, sending no reading position for it (BaseReaderViewModel).
 * [lookupMatch]: opened from a search inside chapters: the words found, which
 * [lookupExcerpt] starts with (domain.ChapterSearch.passage).
 * [chapterId] stays the chapter the reader was opened on; the one being read
 * is in the reader's saved state.
 */
@Serializable data class ReaderRoute(
    val novelId: Int,
    val chapterId: Int,
    val manga: Boolean = false,
    val offerLatest: Boolean = false,
    val lookupExcerpt: String = "",
    val lookupMatch: String = "",
)

/** All highlights, or one series' when [novelId] > 0. */
@Serializable data class HighlightsRoute(val novelId: Int = 0, val novelName: String = "")
@Serializable data object DownloadsRoute

/** The reader's own stats (Settings › Your stats, Home's stats card). */
@Serializable data object StatsRoute

/**
 * Reader requests, opened on [section] (Requests.Section's name: SEARCH, MINE, REVIEW).
 * [query]: a book to search for at once (a book series' missing book), on the Search part.
 */
@Serializable data class RequestsRoute(val section: String = "SEARCH", val query: String = "")

/** A book series' page (Skyward, Mistborn …), by its [name]: not a library series ([NovelRoute]). */
@Serializable data class BookSeriesRoute(val name: String)

/** A comic collection's page (related comics as one tile on the Comics shelf), by its [name]. */
@Serializable data class CollectionRoute(val name: String)

/** Every book series under its authors. */
@Serializable data object SeriesByAuthorRoute

/** An author's page: [author] as a book or a series names them, maybe several (the page is the first one's). */
@Serializable data class AuthorRoute(val author: String)
@Serializable data object ReaderSettingsRoute
@Serializable data object ChangeServerRoute

/** The reader's whole "Want to read" (Home's shelf "See all"). */
@Serializable data object WantToReadRoute

/** One category (a reading list) as a grid of covers (Home's "See all"). */
@Serializable data class FolderRoute(val id: Int)

/** Manage categories: create, rename, reorder, hide on Home, delete. */
@Serializable data object CategoriesRoute

/** Every audiobook (a tab when the server has them). */
@Serializable data object AudiobooksRoute

/** The full-screen audiobook player, opening audiobook [id] if another is loaded. */
@Serializable data class PlayerRoute(val id: Int)

/** "Upload an audiobook": for book [novelId] (0: none chosen, matched later), [title] shown with it. */
@Serializable data class AudiobookUploadRoute(val novelId: Int = 0, val title: String = "")

/** Owner: "Match to a book" for audiobook [id]; [title], [author] and [durationMs] say which one at the top. */
@Serializable data class AudiobookMatchRoute(val id: Int, val title: String, val author: String = "", val durationMs: Long = 0)

private data class Tab(val route: Any, val label: String, val icon: ImageVector)

private val homeTab = Tab(HomeRoute, "Home", Icons.AutoMirrored.Outlined.MenuBook)
private val libraryTab = Tab(LibraryRoute, "Library", Icons.Outlined.CollectionsBookmark)
private val audiobooksTab = Tab(AudiobooksRoute, "Listen", Icons.Outlined.Headphones)
private val settingsTab = Tab(SettingsRoute, "Settings", Icons.Outlined.Settings)

/** The tabs; "Listen" only on servers with audiobooks (meta `audiobooks`). */
private fun tabsFor(audiobooks: Boolean): List<Tab> =
    if (audiobooks) listOf(homeTab, libraryTab, audiobooksTab, settingsTab) else listOf(homeTab, libraryTab, settingsTab)

/** Navigation for a signed-in (or sign-in-off) session. No Discover: this app only reads. */
@Composable
fun MainNavigation() {
    val nav = rememberNavController()
    val entry by nav.currentBackStackEntryAsState()
    val destination = entry?.destination
    // The reader and the player are full-screen: no tab chrome.
    val showTabs = destination?.hasRoute(ReaderRoute::class) != true && destination?.hasRoute(PlayerRoute::class) != true
    val app = LocalApp.current
    val audiobooksOffered by app.audiobooksOffered.collectAsStateWithLifecycle()
    val tabs = tabsFor(audiobooksOffered)
    val nowPlaying by app.listening.nowPlaying.collectAsStateWithLifecycle()
    val wide = isWide()
    val eink = LocalEink.current

    // Pushed screens (a series, highlights) keep the tab they were opened from lit.
    var lastTab by rememberSaveable { mutableIntStateOf(0) }

    fun select(tab: Tab) {
        // The tab's saved stack may come back with a pushed screen on top (a series opened from the
        // Library): that screen belongs to this tab, not to the one being left.
        lastTab = tabs.indexOf(tab)
        nav.navigate(tab.route) {
            popUpTo(nav.graph.findStartDestination().id) { saveState = true }
            launchSingleTop = true
            restoreState = true
        }
    }

    // The tab already lit, tapped again (a series or Requests opened from it): back to its first
    // screen, which sits on the stack under what was pushed. Already there: nothing to do.
    // Not on the stack at all: switch to it as usual.
    fun reselect(tab: Tab) {
        if (nav.currentDestination?.hasRoute(tab.route::class) == true) return
        if (!nav.popBackStack(tab.route, inclusive = false)) select(tab)
    }

    // Settings › Home › "Start on": once per launch (not after rotation), the chosen tab instead of Home.
    var startApplied by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(audiobooksOffered) {
        if (startApplied) return@LaunchedEffect
        val start = app.prefs.homeLayout.first().startOn
        // A shortcut or the widget opened something meanwhile: that is where this launch starts.
        if (startApplied) return@LaunchedEffect
        val tab = when (start) {
            StartOn.HOME -> null
            StartOn.LIBRARY -> libraryTab
            // "Listen" only where the server has audiobooks; otherwise Home.
            StartOn.LISTEN -> audiobooksTab.takeIf { audiobooksOffered }
        }
        // Listen may only become available once meta arrives: wait for it rather than settle on Home.
        if (start == StartOn.LISTEN && !audiobooksOffered && !app.metaKnown) return@LaunchedEffect
        startApplied = true
        if (tab != null && destination?.hasRoute(HomeRoute::class) != false) select(tab)
    }

    // The retired Home switches for Favourites / Want to read: carried over to the categories' eyes once
    // the server's lists are in and the server answers (a no-op once done).
    val listsLoaded by app.lists.loaded.collectAsStateWithLifecycle()
    val listsFromCache by app.lists.fromCache.collectAsStateWithLifecycle()
    val listsOffered by app.listsOffered.collectAsStateWithLifecycle()
    val reachable by app.isReachable.collectAsStateWithLifecycle()
    LaunchedEffect(listsLoaded, listsFromCache, listsOffered, reachable) { app.lists.carryOverHomeRows() }
    ReloadWhenServerAnswers(app.lists.retry, listsFromCache) { app.scope.launch { app.lists.refresh() } }

    // The playback notification: the full-screen player, over whatever was on screen.
    val openPlayer by app.openPlayerRequest.collectAsStateWithLifecycle()
    LaunchedEffect(openPlayer, nowPlaying?.id) {
        if (!openPlayer) return@LaunchedEffect
        val id = nowPlaying?.id ?: return@LaunchedEffect
        if (destination?.hasRoute(PlayerRoute::class) != true) nav.navigate(PlayerRoute(id)) { launchSingleTop = true }
        app.playerOpened()
    }

    // A tapped notification: Home, from wherever the app was (Home's banner offers the update).
    val openHome by app.openHomeRequest.collectAsStateWithLifecycle()
    LaunchedEffect(openHome) {
        if (!openHome) return@LaunchedEffect
        nav.navigate(HomeRoute) {
            popUpTo(nav.graph.findStartDestination().id)
            launchSingleTop = true
        }
        app.homeOpened()
    }

    // A tapped request notification: the Requests screen on its part (over Home), and the audiobook or series for an available one.
    val openRequests by app.openRequestsRequest.collectAsStateWithLifecycle()
    LaunchedEffect(openRequests) {
        val target = openRequests ?: return@LaunchedEffect
        nav.navigate(RequestsRoute(target.section.name)) {
            popUpTo(nav.graph.findStartDestination().id)
        }
        when {
            target.audiobookId != null -> nav.navigate(PlayerRoute(target.audiobookId))
            target.novelId != null -> nav.navigate(NovelRoute(target.novelId))
        }
        app.requestsOpened()
    }

    // A tapped new-chapters notification for one series: that series, over Home.
    val openSeries by app.openSeriesRequest.collectAsStateWithLifecycle()
    LaunchedEffect(openSeries) {
        val novelId = openSeries ?: return@LaunchedEffect
        nav.navigate(HomeRoute) {
            popUpTo(nav.graph.findStartDestination().id)
            launchSingleTop = true
        }
        lastTab = 0
        nav.navigate(NovelRoute(novelId))
        app.seriesOpened()
    }

    // A shortcut or the widget: the reader or the player, over Home. Already on it: it stays as it is.
    val openScreen by app.continueSurfaces.openScreen.collectAsStateWithLifecycle()
    LaunchedEffect(openScreen) {
        val screen = openScreen ?: return@LaunchedEffect
        startApplied = true
        val shown = nav.currentBackStackEntry
        val (route, alreadyShown) = when (screen) {
            is ContinueSurfaces.Screen.Reader -> {
                val open = shown?.takeIf { it.destination.hasRoute(ReaderRoute::class) }?.toRoute<ReaderRoute>()
                ReaderRoute(screen.novelId, screen.chapterId, manga = screen.manga, offerLatest = true) to
                    (open?.novelId == screen.novelId && open.lookupExcerpt.isEmpty())
            }
            is ContinueSurfaces.Screen.Player -> {
                val open = shown?.takeIf { it.destination.hasRoute(PlayerRoute::class) }?.toRoute<PlayerRoute>()
                PlayerRoute(screen.audiobookId) to (open?.id == screen.audiobookId)
            }
        }
        if (!alreadyShown) {
            nav.navigate(HomeRoute) {
                popUpTo(nav.graph.findStartDestination().id)
                launchSingleTop = true
            }
            lastTab = 0
            nav.navigate(route)
        }
        app.continueSurfaces.screenOpened()
    }

    // Requests: in the rail on tablets (only when the server offers them); on phones Home's top bar has it.
    val requestsOffered by app.requestsOffered.collectAsStateWithLifecycle()
    val unseenRequests by app.requestsUnseen.collectAsStateWithLifecycle(0)
    val onRequests = destination?.hasRoute(RequestsRoute::class) == true

    val current = tabs.indexOfFirst { tab -> destination?.hierarchy?.any { it.hasRoute(tab.route::class) } == true }
    val selected = if (current >= 0) current else lastTab
    SideEffect { lastTab = selected }
    // In the rail, Requests is lit itself instead of the tab it was opened from.
    fun isSelected(tab: Tab) = tabs.indexOf(tab) == selected && !(wide && onRequests)

    Scaffold(
        contentWindowInsets = WindowInsets(0),
        bottomBar = {
            // An audiobook loaded: the mini-player sits above the tabs (on tablets, at the bottom of the content).
            Column {
                val playing = nowPlaying
                if (playing != null && showTabs) {
                    MiniPlayer(
                        playing,
                        onOpen = { nav.navigate(PlayerRoute(playing.id)) { launchSingleTop = true } },
                        // Without the tab bar below it (tablets), it keeps clear of the system navigation itself.
                        modifier = if (wide) Modifier.navigationBarsPadding() else Modifier,
                    )
                }
                if (!wide) {
                    AnimatedVisibility(
                        showTabs,
                        // AnimatedVisibility's defaults, or none on e-ink.
                        enter = if (eink) EnterTransition.None else fadeIn() + expandIn(),
                        exit = if (eink) ExitTransition.None else shrinkOut() + fadeOut(),
                    ) {
                        NavigationBar {
                            tabs.forEach { tab ->
                                NavigationBarItem(
                                    selected = isSelected(tab),
                                    onClick = { if (isSelected(tab)) reselect(tab) else select(tab) },
                                    icon = { Icon(tab.icon, contentDescription = null) },
                                    label = { Text(tab.label) },
                                )
                            }
                        }
                    }
                }
            }
        },
    ) { padding ->
        Row(Modifier.fillMaxSize().padding(padding).consumeWindowInsets(padding)) {
            // Tablets and landscape: a rail, so content keeps its height and lines stay short.
            if (wide && showTabs) {
                NavigationRail {
                    tabs.forEach { tab ->
                        NavigationRailItem(
                            selected = isSelected(tab),
                            onClick = { if (isSelected(tab)) reselect(tab) else select(tab) },
                            icon = { Icon(tab.icon, contentDescription = null) },
                            label = { Text(tab.label) },
                        )
                    }
                    if (requestsOffered) {
                        NavigationRailItem(
                            selected = onRequests,
                            onClick = {
                                nav.navigate(RequestsRoute()) {
                                    popUpTo(nav.graph.findStartDestination().id)
                                    launchSingleTop = true
                                }
                            },
                            icon = { RequestsIcon(unseenRequests) },
                            label = { Text("Requests") },
                        )
                    }
                }
            }
            NovarrNavHost(nav)
        }
    }
}

@Composable
private fun NovarrNavHost(nav: NavHostController) {
    val eink = LocalEink.current
    // NavHost's default cross-fade, or an instant switch on e-ink.
    NavHost(
        nav,
        startDestination = HomeRoute,
        enterTransition = { if (eink) EnterTransition.None else fadeIn(animationSpec = tween(700)) },
        exitTransition = { if (eink) ExitTransition.None else fadeOut(animationSpec = tween(700)) },
        popEnterTransition = { if (eink) EnterTransition.None else fadeIn(animationSpec = tween(700)) },
        popExitTransition = { if (eink) ExitTransition.None else fadeOut(animationSpec = tween(700)) },
    ) {
        composable<HomeRoute> { HomeScreen(nav) }
        composable<LibraryRoute> { LibraryScreen(nav) }
        composable<SettingsRoute> { SettingsScreen(nav) }
        composable<SettingsSectionRoute> { entry ->
            // An unknown section (a route from an older build): the list instead.
            val section = au.com.atomicinsights.novarr.domain.SettingsSections.Section.from(entry.toRoute<SettingsSectionRoute>().section)
            if (section != null) SettingsSectionScreen(nav, section) else SettingsScreen(nav)
        }
        composable<NovelRoute> { NovelScreen(nav, it.toRoute<NovelRoute>().id) }
        composable<ReaderRoute> {
            val route = it.toRoute<ReaderRoute>()
            if (route.manga) MangaReaderScreen(nav, route) else TextReaderScreen(nav, route)
        }
        composable<HighlightsRoute> { HighlightsScreen(nav, it.toRoute()) }
        composable<DownloadsRoute> { DownloadsScreen(nav) }
        composable<StatsRoute> { StatsScreen(nav) }
        composable<WantToReadRoute> { WantToReadScreen(nav) }
        composable<FolderRoute> { FolderScreen(nav, it.toRoute<FolderRoute>().id) }
        composable<CategoriesRoute> { ManageCategoriesScreen(nav) }
        composable<AudiobooksRoute> { AudiobooksScreen(nav) }
        composable<PlayerRoute> { PlayerScreen(nav, it.toRoute<PlayerRoute>().id) }
        composable<AudiobookUploadRoute> { entry ->
            val route = entry.toRoute<AudiobookUploadRoute>()
            val app = LocalApp.current
            val context = androidx.compose.ui.platform.LocalContext.current
            val model = androidx.lifecycle.viewmodel.compose.viewModel {
                AudiobookUploadViewModel(app, context.applicationContext.contentResolver, emptyList(), route.novelId, route.title)
            }
            AudiobookUploadScreen(model, onClose = { nav.popBackStack() })
        }
        composable<AudiobookMatchRoute> { AudiobookMatchScreen(nav, it.toRoute()) }
        composable<RequestsRoute> { RequestsScreen(nav, it.toRoute()) }
        composable<BookSeriesRoute> { BookSeriesScreen(nav, it.toRoute<BookSeriesRoute>().name) }
        composable<CollectionRoute> { CollectionScreen(nav, it.toRoute<CollectionRoute>().name) }
        composable<SeriesByAuthorRoute> { SeriesByAuthorScreen(nav) }
        composable<AuthorRoute> { AuthorScreen(nav, it.toRoute<AuthorRoute>().author) }
        composable<ReaderSettingsRoute> { ReaderSettingsScreen(nav) }
        composable<ChangeServerRoute> { ConnectScreen(initialSetup = false, onDone = { nav.popBackStack() }) }
    }
}
