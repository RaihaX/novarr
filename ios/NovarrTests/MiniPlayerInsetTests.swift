import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// The app's own screens on a real window, scrolled to their end with an
/// audiobook loaded: the last row stops above the mini-player.
@Suite("Room for the mini-player", .serialized) @MainActor
struct MiniPlayerInsetTests {
    nonisolated private static let detail = #"""
    {"audiobook": {"id": 12, "title": "Book", "duration_ms": 600000,
     "parts": [{"index": 0, "url": "http://parts.test/0", "mime": "audio/mpeg", "duration_ms": 600000, "start_ms": 0, "size_bytes": 1}],
     "chapters": [], "bookmarks": []}}
    """#

    /// `tab`: Home, Library, Listen or Settings by its place in the tab bar;
    /// nil: the iPad sidebar's Home. `pushed`: on top of Home, Requests.
    @Test(arguments: [(0, false), (0, true), (1, false), (2, false), (3, false), (nil, false)] as [(Int?, Bool)])
    func theListsEndClearsTheBar(tab: Int?, pushed: Bool) async throws {
        let scene = try await windowScene()
        let (base, session) = StubURLProtocol.register { request, _ in
            switch request.url?.path {
            case "/api/v1/meta": return (200, Data(#"{"app": "novarr", "api_version": 1, "audiobooks": true, "requests": true}"#.utf8))
            case "/api/v1/audiobooks/12": return (200, Data(Self.detail.utf8))
            default: return (404, Data("{}".utf8))
            }
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        await app.refreshMeta()

        let stacks = ScreenStacks()
        if pushed { stacks.stack(.home, session: app.sessionID).path.append(RequestsRoute()) }
        let narrow = tab != nil
        let window = UIWindow(windowScene: scene)
        window.frame = narrow ? CGRect(x: 0, y: 0, width: 440, height: 956) : CGRect(x: 0, y: 0, width: 1200, height: 900)
        let host = UIHostingController(rootView: RootView(stacks: stacks).environment(app).environment(app.listening))
        host.traitOverrides.horizontalSizeClass = narrow ? .compact : .regular
        window.rootViewController = host
        // The test host's own window asks for a server address: its keyboard takes room here too.
        scene.windows.forEach { $0.endEditing(true) }
        window.isHidden = false
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }
        try await Task.sleep(for: .milliseconds(500))
        if let tab {
            let tabs = try #require(Self.tabs(host))
            // SwiftUI's tabs are not in `tabs` on every version (iOS 26.0 leaves it empty).
            if #available(iOS 18, *), tabs.tabs.indices.contains(tab) { tabs.selectedTab = tabs.tabs[tab] } else { tabs.selectedIndex = tab }
        }
        let title = pushed ? "Requests" : ["Home", "Library", "Listen", "Settings"][tab ?? 0]
        try await eventually("the screen") { Self.titles(host).contains(title) }
        try await Task.sleep(for: .milliseconds(700))
        let without = try #require(Self.screen(in: window)).adjustedContentInset.bottom

        app.listening.open(12, play: false)
        let bar = 65.0 // about: the cover's height decides it
        try await eventually("room for the bar") { (Self.screen(in: window)?.adjustedContentInset.bottom ?? 0) > without + bar - 5 }
        // It stays so: the room is given once, not by the system and again by us.
        try await Task.sleep(for: .milliseconds(900))
        let list = try #require(Self.screen(in: window))
        #expect(abs(list.adjustedContentInset.bottom - without - bar) < 5)

        app.listening.close()
        try await eventually("no room without a bar") { abs((Self.screen(in: window)?.adjustedContentInset.bottom ?? 0) - without) < 0.6 }
    }

    @Test func onlyWhatIsMissingIsAdded() {
        func missing(_ barTop: CGFloat, bar: CGFloat = 65, safe: CGFloat) -> CGFloat {
            MiniPlayerRoom.missing(height: 956, barTop: barTop, barHeight: bar, safeArea: safe)
        }
        // Above a tab bar 83 tall, not passed on, and passed on by the system.
        #expect(missing(808, safe: 83) == 65)
        #expect(missing(808, safe: 148) == 0)
        // No bar (hidden, nothing loaded).
        #expect(missing(873, bar: 0, safe: 83) == 0)
        // Raised by the keyboard: never more than the bar itself.
        #expect(missing(571, safe: 83) == 65)
        // The stack ends above the bar already.
        #expect(missing(960, safe: 0) == 0)
    }

    /// Selecting puts its actions at the foot of the screen: the mini-player
    /// makes way for them, and comes back after.
    @Test func selectingKeepsTheBarAway() async throws {
        let window = UIWindow(windowScene: try await windowScene())
        let id = UUID().uuidString
        let app = AppModel(defaults: try #require(UserDefaults(suiteName: "novarr-tests-\(id)")),
                           credentials: CredentialStore(secure: InMemorySecureStore()),
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        func screen(_ selecting: Bool) -> some View { Text("List").hidesMiniPlayer(selecting).environment(app) }
        let host = UIHostingController(rootView: screen(false))
        window.rootViewController = host
        window.isHidden = false
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }
        try await Task.sleep(for: .milliseconds(300))
        #expect(app.listening.readerScreens == 0)
        host.rootView = screen(true)
        try await eventually("the bar to go") { app.listening.readerScreens == 1 }
        host.rootView = screen(false)
        try await eventually("the bar to come back") { app.listening.readerScreens == 0 }
        // Left while selecting: nothing stays behind.
        host.rootView = screen(true)
        try await eventually("the bar to go again") { app.listening.readerScreens == 1 }
        window.rootViewController = UIViewController()
        try await eventually("the bar after leaving") { app.listening.readerScreens == 0 }
    }

    private static func tabs(_ controller: UIViewController) -> UITabBarController? {
        controller as? UITabBarController ?? controller.children.lazy.compactMap(tabs).first
    }

    /// The titles of the screens on top.
    private static func titles(_ controller: UIViewController) -> [String] {
        let own = controller.viewIfLoaded?.window == nil ? nil : (controller as? UINavigationController)?.topViewController?.navigationItem.title
        return [own].compactMap { $0 } + controller.children.flatMap(titles)
    }

    private func eventually(_ what: Comment, _ condition: @MainActor () -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(10)
        while !condition() {
            if ContinuousClock.now > deadline {
                Issue.record("Timed out waiting for \(what)")
                return
            }
            try await Task.sleep(for: .milliseconds(20))
        }
    }

    /// The largest vertical scroll view on screen.
    private static func screen(in window: UIWindow) -> UIScrollView? {
        var found: [UIScrollView] = []
        func look(_ view: UIView) {
            guard !view.isHidden, view.alpha > 0, view.bounds.width > 0 else { return }
            if let scroll = view as? UIScrollView { found.append(scroll) }
            view.subviews.forEach(look)
        }
        look(window)
        return found.max { $0.bounds.width * $0.bounds.height < $1.bounds.width * $1.bounds.height }
    }
}
