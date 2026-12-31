import SwiftUI

@main
struct NovarrApp: App {
    @State private var app: AppModel
    @Environment(\.scenePhase) private var scenePhase
    @AppStorage(AppAppearance.defaultsKey) private var appearance = AppAppearance.dark

    init() {
        Self.styleNavigationBars()
        // Before launch finishes: the app-refresh task and notification taps.
        BackgroundRefresh.register()
        NotificationDelegate.install()
        Task.detached(priority: .utility) { IncomingFiles.sweepLeftovers() }
        let app = AppModel()
        _app = State(initialValue: app)
        // The Continue widget and the Shortcuts actions (also when iOS starts the app in the background).
        ContinueCenter.shared.attach(app)
    }

    var body: some Scene {
        WindowGroup {
            RootView()
                .environment(app)
                .tint(.brandAccent)
                // Geist wherever a view doesn't choose its own font.
                .font(.ui(.body))
                // On the window rather than preferredColorScheme, so a themed
                // reader can switch it while shown (ReaderView).
                .onAppear { AppAppearance.applyToWindows(appearance.interfaceStyle) }
                .onChange(of: appearance) { _, value in AppAppearance.applyToWindows(value.interfaceStyle) }
        }
        .onChange(of: scenePhase) { _, phase in
            // Unsent writes retry with backoff only in the foreground.
            app.setActive(phase == .active)
            if phase == .active { Task { await app.flushWrites() } }
            // On the way out, with a little background time: what is queued
            // (the reader's last position among it) reaches the server now,
            // not when the app is next opened.
            if phase == .background {
                app.withBackgroundTime("Send reading progress") {
                    // The widget first with what is known here: the server may take its time.
                    await ContinueCenter.shared.refresh(.saved)
                    await app.flushBeforeSuspension()
                    await ContinueCenter.shared.refresh(.fresh)
                }
            }
            // Listening: the position is saved on the way out; unsent ones and uploads go on return.
            if phase == .active { app.listening.becameActive() }
            if phase == .background { app.listening.saveNow() }
            // Checks poll only in the foreground and look again on return.
            switch phase {
            case .active:
                app.checks.setForeground(true)
                // Request news into the dot; the new-chapters notification is seen.
                Task { await NotificationHub.shared.appBecameActive(app) }
            case .background:
                app.checks.setForeground(false)
                BackgroundRefresh.schedule()
            default: break
            }
        }
    }
}

extension NovarrApp {
    /// Screen titles in Geist SemiBold (the hand-off's page title), scaling with Dynamic Type.
    private static func styleNavigationBars() {
        func geist(_ size: CGFloat, _ style: UIFont.TextStyle) -> UIFont? {
            UIFont(name: BrandFont.geistSemiBold, size: size).map { UIFontMetrics(forTextStyle: style).scaledFont(for: $0) }
        }
        let bar = UINavigationBar.appearance()
        if let large = geist(34, .largeTitle) { bar.largeTitleTextAttributes = [.font: large] }
        if let inline = geist(17, .headline) { bar.titleTextAttributes = [.font: inline] }
    }
}

/// Navigation values shared by every tab's stack.
struct NovelRoute: Hashable {
    var id: Int
    /// Shown immediately while the full detail loads.
    var summary: NovelSummary?
}

struct ReaderRoute: Hashable {
    var novelId: Int
    var chapterId: Int
    /// Opened by choosing a chapter (continue, resume, chapter list): check
    /// whether another device read this series more recently and offer to go
    /// there. Off for highlights and debug routes.
    var offerLatest = false
    /// Opened from a highlight: the reader goes to its passage instead of
    /// the saved progress, as a look-up (no position asked for or sent
    /// until the reader moves to another chapter).
    var highlight: Highlight? = nil
    /// Opened from a search inside chapters: at the matched text, as a
    /// look-up like a highlight's.
    var passage: ChapterSearch.Passage? = nil
    /// The reader had scrolled or turned a page in that look-up. Only for a
    /// reader that takes the place of one already open (`ScreenStack`).
    var lookupMoved = false
    /// A manga chapter: opens the manga reader (pages) instead of the text one.
    var manga = false
    /// Where in the chapter to open instead of the saved progress: the text
    /// offset (`ReaderModel.anchorOffset`) or the manga page. Only for a
    /// reader that takes the place of one already open (`ScreenStack`).
    var resumeAt: Int? = nil
}

/// All highlights, or one novel's when `novelId` is set.
struct HighlightsRoute: Hashable {
    var novelId: Int?
    var novelName: String?
}

extension View {
    /// Registers the app's push destinations on a NavigationStack.
    /// `stack`: the section's, for the screens that push on it or are
    /// remembered by it. Handed to each, not set around the NavigationStack:
    /// inside a split view (the sidebar layout) pushed screens don't get
    /// what is set there.
    func novarrDestinations(stack: ScreenStack? = nil) -> some View {
        navigationDestination(for: NovelRoute.self) { route in
            NovelView(route: route).environment(stack)
        }
        .navigationDestination(for: ReaderRoute.self) { route in
            ReaderDestination(route: route).environment(stack)
        }
        .navigationDestination(for: HighlightsRoute.self) { route in
            HighlightsView(route: route)
        }
        .navigationDestination(for: ComicCollectionRoute.self) { route in
            ComicCollectionView(route: route)
        }
        .listsDestinations()
        .requestsDestinations()
        .audiobooksDestinations()
        .bookSeriesDestinations()
        .statsDestinations()
        .settingsDestinations()
        #if DEBUG
        .navigationDestination(for: DebugDownloadsRoute.self) { _ in DownloadsView() }
        #endif
    }
}

/// The reader a route opens, or, when the layout around it was swapped, a
/// new one where the last one was (`ScreenStack`).
struct ReaderDestination: View {
    let route: ReaderRoute
    @Environment(ScreenStack.self) private var stack: ScreenStack?

    var body: some View {
        ReaderScreen(route: stack?.current(route) ?? route)
    }
}

/// Pages for manga, text otherwise.
private struct ReaderScreen: View {
    /// As it was when this screen appeared: reading on must not swap one reader for the other.
    @State private var route: ReaderRoute

    init(route: ReaderRoute) {
        _route = State(initialValue: route)
    }

    var body: some View {
        if route.manga {
            MangaReaderView(route: route)
        } else {
            ReaderView(route: route)
        }
    }
}
