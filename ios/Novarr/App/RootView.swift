import SwiftUI

struct RootView: View {
    @Environment(AppModel.self) private var app
    @Environment(\.horizontalSizeClass) private var sizeClass

    // Series are added on the Novarr website or asked for in Requests. A tab
    // remembered from an older build that no longer exists fails to decode
    // and falls back to Home. Highlights and Requests are sections of their
    // own only in the iPad sidebar; on a phone Highlights opens from the
    // Library and Requests from Home's top bar. Listen only on servers with
    // audiobooks.
    enum Tab: String, CaseIterable, Identifiable {
        case home, library, listen, requests, highlights, settings
        var id: String { rawValue }

        var title: String { rawValue.capitalized }

        var systemImage: String {
            switch self {
            case .home: "book"
            case .library: "books.vertical"
            case .listen: "headphones"
            case .requests: "tray.and.arrow.down"
            case .highlights: "highlighter"
            case .settings: "gearshape"
            }
        }
    }
    @SceneStorage("selectedTab") private var selection: Tab = .home
    /// What is open in each section, whichever layout shows it.
    @State private var stacks: ScreenStacks
    @State private var columns = SidebarColumns()
    /// Files opened from Files or the Share sheet, shown in an upload sheet.
    @State private var incoming: IncomingFiles?
    /// Settings › Home › "Start on", applied once per launch.
    @State private var startApplied = false
    #if DEBUG
    /// `-debugRoute matchsheet`: "Match to a book" with a made-up audiobook and answer.
    @State private var debugMatchSheet = false
    #endif

    init(stacks: ScreenStacks? = nil) {
        _stacks = State(initialValue: stacks ?? ScreenStacks())
    }

    private func stack(_ tab: Tab) -> ScreenStack { stacks.stack(tab, session: app.sessionID) }

    /// "Listen" only on servers with audiobooks (meta `audiobooks`).
    /// Until meta answers, as it was last time: a tab that turns up while a
    /// reader is open (straight from the widget) brings the tab bar back over it.
    private var listenOffered: Bool {
        app.serverMeta?.audiobooks ?? (listenServer == app.serverURL?.absoluteString)
    }
    /// The server that last had audiobooks.
    @AppStorage("tabs.listenServer") private var listenServer: String?
    /// Requests in the iPad sidebar only when the server offers them.
    private var requestsOffered: Bool { app.serverMeta?.requests == true }

    private var sidebarTabs: [Tab] {
        Tab.allCases.filter { tab in
            switch tab {
            case .listen: listenOffered
            case .requests: requestsOffered
            default: true
            }
        }
    }

    var body: some View {
        if app.serverURL == nil {
            ConnectView(isInitialSetup: true)
        } else if app.needsSignIn {
            SignInView()
        } else {
            Group {
                if sizeClass == .regular {
                    sidebarLayout
                } else {
                    tabLayout
                }
            }
            // Recreate the tabs (and their models) when the server or account changes.
            .id(app.sessionID)
            // A tapped notification: Home, then Requests or the series on top (as Android).
            .onNotificationRoute { route in
                selection = .home
                let home = stack(.home)
                home.path = NavigationPath()
                switch route {
                case .requests(let section, let novelId, let audiobookId):
                    home.path.append(RequestsRoute(section: section))
                    if let audiobookId {
                        home.path.append(PlayerRoute(id: audiobookId))
                    } else if let novelId {
                        home.path.append(NovelRoute(id: novelId, summary: nil))
                    }
                case .series(let id):
                    home.path.append(NovelRoute(id: id, summary: nil))
                case .home:
                    break
                }
            }
            .onContinueRoute { open($0) }
            .environment(\.openLibraryTab, OpenLibraryTabAction { selection = .library })
            .onOpenURL { url in
                // The app's own links (the Continue widget); one that isn't known does nothing.
                if AppLink.isOurs(url) {
                    if let link = AppLink(url) { Task { await ContinueCenter.shared.open(link) } }
                    return
                }
                if let files = IncomingFiles.receive(url) { incoming = files }
            }
            .sheet(item: $incoming) { files in
                NavigationStack {
                    Group {
                        switch files.kind {
                        case .books: BookUploadView(route: BookUploadRoute(files: files.files))
                        case .audio: AudiobookUploadView(route: AudiobookUploadRoute(files: files.files))
                        }
                    }
                    .novarrDestinations()
                }
            }
            .task(id: app.serverMeta?.audiobooks) {
                if let offered = app.serverMeta?.audiobooks { listenServer = offered ? app.serverURL?.absoluteString : nil }
                applyStartOn()
            }
            #if DEBUG
            .task { openDebugRoute() }
            .sheet(isPresented: $debugMatchSheet) {
                AudiobookMatchSheet(audiobook: AudiobookMatchModel.debugAudiobook, debugSample: true) { _ in }
            }
            #endif
        }
    }

    /// From the widget or a Shortcuts action: the reader or the player over
    /// Home, as Home's Continue opens it. One that is already open stays as it is.
    private func open(_ route: ContinueRoute) {
        startApplied = true // asked for by name: "Start on" doesn't take over
        incoming = nil
        let home = stack(.home)
        var path = NavigationPath()
        switch route {
        case .reader(let reader):
            if stack(selection).reader?.place.novelId == reader.novelId { return }
            path.append(reader)
        case .player(let id):
            if app.listening.playerScreens > 0, app.listening.nowPlaying?.id == id { return }
            path.append(PlayerRoute(id: id))
        }
        selection = .home
        home.path = path
    }

    /// A section's screens, on its own stack.
    private func screens(_ tab: Tab, @ViewBuilder root: () -> some View) -> some View {
        let stack = stack(tab)
        let path = Binding<NavigationPath>(get: { stack.path }, set: { path in
            guard stacks.takesChange(to: tab, shown: selection, sidebar: sizeClass == .regular) else { return }
            stack.path = path
        })
        return NavigationStack(path: path) { root().novarrDestinations(stack: stack) }
    }

    /// iPhone (and compact iPad windows): the tab bar.
    private var tabLayout: some View {
        // Highlights (sidebar only) shows as the Library tab here, Requests as
        // Home (its button is in Home's top bar), Listen as Home on a server
        // without audiobooks.
        let tab = Binding<Tab>(get: {
            switch selection {
            case .highlights: .library
            case .requests: .home
            case .listen where !listenOffered: .home
            default: selection
            }
        }, set: { selection = $0 })
        return TabView(selection: tab) {
            screens(.home) { HomeView() }
                .miniPlayerInset()
                .tabItem { Label("Home", systemImage: "book") }
                .tag(Tab.home)
            screens(.library) { LibraryView() }
                .miniPlayerInset()
                .tabItem { Label("Library", systemImage: "books.vertical") }
                .tag(Tab.library)
            if listenOffered {
                screens(.listen) { AudiobooksView() }
                    .miniPlayerInset()
                    .tabItem { Label("Listen", systemImage: "headphones") }
                    .tag(Tab.listen)
            }
            screens(.settings) { SettingsView() }
                .miniPlayerInset()
                .tabItem { Label("Settings", systemImage: "gearshape") }
                .tag(Tab.settings)
        }
    }

    /// iPad at regular width: a sidebar of sections, each with its own stack.
    private var sidebarLayout: some View {
        let sidebar = Binding<Tab?>(get: { selection }, set: { value in
            guard let value else { return }
            if value != selection { columns.hold(reading: stack(selection).isReading) }
            stacks.chosen = value
            selection = value
        })
        let reading = stack(selection).isReading
        let visibility = Binding<NavigationSplitViewVisibility>(
            get: { columns.shown(reading: reading) }, set: { columns.show($0, reading: reading) })
        return NavigationSplitView(columnVisibility: visibility) {
            List(sidebarTabs, selection: sidebar) { tab in
                NavigationLink(value: tab) {
                    Label(tab.title, systemImage: tab.systemImage)
                }
            }
            .navigationTitle("Novarr")
        } detail: {
            Group {
                switch selection {
                case .home:
                    screens(.home) { HomeView() }
                case .library:
                    screens(.library) { LibraryView() }
                case .listen:
                    screens(.listen) { AudiobooksView() }
                case .requests:
                    screens(.requests) { RequestsRootView() }
                case .highlights:
                    screens(.highlights) { HighlightsView(route: HighlightsRoute(novelId: nil, novelName: nil)) }
                case .settings:
                    screens(.settings) { SettingsView() }
                }
            }
            .id(selection)
        }
        // Side by side in portrait too, as the iPad Settings app; collapsible.
        .navigationSplitViewStyle(.balanced)
        // Around the split view: inside the detail column it would be part of
        // each section's first screen, and gone from the screens pushed there.
        .sidebarMiniPlayerInset()
        // Out here: set inside the detail column it doesn't reach the screens pushed there.
        .environment(\.sidebarShown, columns.isOut(reading: reading))
        .onChange(of: reading) { columns.readerChanged() }
        .onChange(of: selection, initial: true) { stacks.chosen = selection }
        .onChange(of: selection) { columns.readerChanged() }
        .task(id: columns.isHeld) {
            guard columns.isHeld else { return }
            // Once the picked section has been drawn with the sidebar still out.
            try? await Task.sleep(for: .milliseconds(SidebarColumns.settleDelay))
            withAnimation { columns.settle() }
        }
    }

    /// Settings › Home › "Start on": once per launch, the chosen tab instead
    /// of Home. Listen waits for meta (it may only become available then).
    private func applyStartOn() {
        guard !startApplied else { return }
        let start = StartOn(rawValue: UserDefaults.standard.string(forKey: StartOn.defaultsKey) ?? "") ?? .home
        if start == .listen, app.serverMeta == nil { return }
        startApplied = true
        guard selection == .home else { return }
        switch start {
        case .home: break
        case .library: selection = .library
        case .listen: if listenOffered { selection = .listen }
        }
    }

    #if DEBUG
    /// Debug builds only: `-debugRoute settings|library|listen|requests|stats|categories|wanttoread|highlights|highlights:<novelId>|novel:<id>|reader:<novelId>:<chapterId>|latest:<novelId>:<chapterId>|manga:<novelId>:<chapterId>|folder:<listId>|player:<audiobookId>|downloads|audiobookupload|matchsheet`
    /// opens a screen at launch, for simulator screenshots without UI automation.
    private func openDebugRoute() {
        guard let route = UserDefaults.standard.string(forKey: "debugRoute") else { return }
        let parts = route.split(separator: ":").compactMap { Int($0) }
        let library = stack(.library)
        switch route.split(separator: ":").first {
        case "settings": selection = .settings
        case "library": selection = .library
        case "listen": selection = .listen
        case "requests":
            selection = .library
            library.path.append(RequestsRoute())
        case "stats":
            selection = .library
            library.path.append(StatsRoute())
        case "categories":
            selection = .library
            library.path.append(CategoriesRoute())
        case "wanttoread":
            selection = .library
            library.path.append(WantToReadRoute())
        case "folder" where parts.count == 1:
            selection = .library
            library.path.append(FolderRoute(id: parts[0]))
        case "player" where parts.count == 1:
            selection = .library
            library.path.append(PlayerRoute(id: parts[0]))
        case "highlights":
            selection = .library
            library.path.append(HighlightsRoute(novelId: parts.first, novelName: nil))
        case "novel" where parts.count == 1:
            selection = .library
            library.path.append(NovelRoute(id: parts[0], summary: nil))
        case "reader" where parts.count == 2:
            selection = .library
            library.path.append(NovelRoute(id: parts[0], summary: nil))
            library.path.append(ReaderRoute(novelId: parts[0], chapterId: parts[1]))
        case "downloads":
            selection = .library
            library.path.append(DebugDownloadsRoute())
        case "audiobookupload":
            selection = .library
            library.path.append(AudiobookUploadRoute())
        case "matchsheet":
            selection = .library
            debugMatchSheet = true
        case "manga" where parts.count == 2: // the manga reader, with the latest-position check
            selection = .library
            library.path.append(NovelRoute(id: parts[0], summary: nil))
            library.path.append(ReaderRoute(novelId: parts[0], chapterId: parts[1], offerLatest: true, manga: true))
        case "latest" where parts.count == 2: // reader with the latest-position check
            selection = .library
            library.path.append(NovelRoute(id: parts[0], summary: nil))
            library.path.append(ReaderRoute(novelId: parts[0], chapterId: parts[1], offerLatest: true))
        default: break
        }
    }
    #endif
}

/// Switches to the Library tab (Home's "Open the full Library").
struct OpenLibraryTabAction {
    var action: @MainActor () -> Void = {}
    @MainActor func callAsFunction() { action() }
}

private struct OpenLibraryTabKey: EnvironmentKey {
    static let defaultValue: OpenLibraryTabAction? = nil
}

private struct SidebarShownKey: EnvironmentKey {
    static let defaultValue = false
}

extension EnvironmentValues {
    /// The app's own sidebar is out beside this screen. False with the tab bar.
    var sidebarShown: Bool {
        get { self[SidebarShownKey.self] }
        set { self[SidebarShownKey.self] = newValue }
    }

    /// Nil outside the tabbed root (then Home pushes the Library instead).
    var openLibraryTab: OpenLibraryTabAction? {
        get { self[OpenLibraryTabKey.self] }
        set { self[OpenLibraryTabKey.self] = newValue }
    }
}

extension SearchFieldPlacement {
    /// Where a section's search field is. In the sidebar layout on an iPhone
    /// the system puts it at the foot of the screen, where the mini-player is:
    /// there it goes under the title instead, as with the tab bar.
    @MainActor static func section(wide: Bool) -> SearchFieldPlacement {
        wide && UIDevice.current.userInterfaceIdiom == .phone ? .navigationBarDrawer(displayMode: .always) : .automatic
    }
}

extension View {
    /// Room for the mini-player at the bottom while an audiobook is loaded.
    func miniPlayerInset() -> some View {
        safeAreaInset(edge: .bottom, spacing: 0) { MiniPlayerBar().background(MiniPlayerRoom()) }
    }

    /// The same around a split view, at the foot of its detail column.
    func sidebarMiniPlayerInset() -> some View {
        safeAreaInset(edge: .bottom, spacing: 0) { SidebarMiniPlayer() }
    }

    /// A reader on screen: the mini-player stays out of the way until it is left.
    /// `active`: only then (selecting: the selection's actions are at the foot
    /// of the screen, where the mini-player would cover them).
    func hidesMiniPlayer(_ active: Bool = true) -> some View { modifier(HidesMiniPlayer(active: active)) }
}

/// The sidebar layout's mini-player: at the foot of the detail column only.
private struct SidebarMiniPlayer: View {
    @Environment(\.layoutDirection) private var direction
    /// What of the window's width is the sidebar's; nil until it is known.
    @State private var span: MiniPlayerRoom.Span?

    var body: some View {
        let left = span?.left ?? 0
        let right = span?.right ?? 0
        // Not over the sides: the foldable iPhone has the screen's own buttons
        // there (Home's search), which this bar, outside the screen, would cover.
        MiniPlayerBar(bleeds: .bottom)
            .padding(.leading, direction == .leftToRight ? left : right)
            .padding(.trailing, direction == .leftToRight ? right : left)
            .opacity(span == nil ? 0 : 1)
            .background(MiniPlayerRoom { span = $0 })
    }
}

private struct HidesMiniPlayer: ViewModifier {
    @Environment(AppModel.self) private var app
    let active: Bool
    /// Whether this screen is keeping it away now, so each time counts once.
    @State private var hiding = false

    func body(content: Content) -> some View {
        content
            .onAppear { hide(active) }
            .onChange(of: active) { _, active in hide(active) }
            .onDisappear { hide(false) }
    }

    private func hide(_ hide: Bool) {
        guard hide != hiding else { return }
        hiding = hide
        if hide { app.listening.readerAppeared() } else { app.listening.readerDisappeared() }
    }
}

#if DEBUG
/// Debug builds only: the Downloads screen as a push destination, for `-debugRoute downloads`.
struct DebugDownloadsRoute: Hashable {}
#endif
