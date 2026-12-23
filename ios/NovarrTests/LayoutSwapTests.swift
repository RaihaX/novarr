import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// The app's own screens on a real window whose width class changes, as when
/// a large iPhone is turned round: the tab bar becomes the sidebar and back.
@Suite("Changing the layout with a chapter open") @MainActor
struct LayoutSwapTests {
    @Test func theChapterBeingReadStaysOpen() async throws {
        let scene = try await windowScene()
        let opened = Locked<[String]>([])
        let (base, session) = StubURLProtocol.register { request, _ in
            let path = request.url?.path ?? ""
            for id in [5, 6, 7] where path.hasSuffix("/chapters/\(id)") && request.httpMethod == "GET" {
                opened.mutate { $0.append("\(id)") }
                return (200, Data(#"{"chapter": {"id": \#(id), "novel_id": 2, "label": "c", "paragraphs": ["one", "two"], "next": {"id": \#(id + 1), "label": "n"}}}"#.utf8))
            }
            return (404, Data("{}".utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false,
                           readAloud: ReadAloudModel(engine: FakeSpeech(), audio: FakeSpeechAudio(),
                                                     controls: FakeReadAloudControls(), defaults: defaults))
        let stacks = ScreenStacks()
        let home = stacks.stack(.home, session: app.sessionID)
        let route = ReaderRoute(novelId: 2, chapterId: 5)
        home.path.append(route)

        // A light reader in a dark app (the default): the window follows the reader.
        let theme = UserDefaults.standard.object(forKey: ReaderKeys.theme)
        UserDefaults.standard.set(ReaderTheme.light.rawValue, forKey: ReaderKeys.theme)
        defer { UserDefaults.standard.set(theme, forKey: ReaderKeys.theme) }
        let window = UIWindow(windowScene: scene)
        window.frame = CGRect(x: 0, y: 0, width: 1200, height: 900)
        let host = UIHostingController(rootView: RootView(stacks: stacks).environment(app).environment(app.listening))
        host.traitOverrides.horizontalSizeClass = .compact
        window.rootViewController = host
        window.isHidden = false
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }
        try await eventually("the first chapter") { home.reader?.place.resumeAt != nil }
        let first = try #require(home.reader as? ReaderModel)
        await first.go(to: ChapterRef(id: 6, label: "n"), app: app)
        #expect(first.content?.id == 6)
        first.readAloud(app: app)
        #expect(app.readAloud.isReading(first))

        // At once, the old reader goes before the new one appears; animated (as
        // a turn of the device is), it goes only after.
        let swaps: [(UIUserInterfaceSizeClass, Bool, Comment)] = [
            (.regular, false, "wide"), (.compact, false, "narrow"), (.regular, true, "wide, animated")]
        for (width, animated, name) in swaps {
            let last = home.reader.map(ObjectIdentifier.init)
            if animated {
                UIView.animate(withDuration: 0.4) {
                    host.traitOverrides.horizontalSizeClass = width
                    host.view.layoutIfNeeded()
                }
            } else {
                host.traitOverrides.horizontalSizeClass = width
            }
            try await eventually(name) { home.reader.map(ObjectIdentifier.init) != last && home.reader?.place.resumeAt != nil }
            #expect(home.reader?.place.chapterId == 6)
            // The reader that went away must not undo what the new one set up:
            // the screen kept awake, and the window following the reader's theme.
            try await Task.sleep(for: .milliseconds(animated ? 2_000 : 200))
            // (Where the swap takes longer than that, as on a shared CI runner: once it has settled.)
            try await eventually("\(name): awake and light once settled") {
                UIApplication.shared.isIdleTimerDisabled && window.overrideUserInterfaceStyle == .light
            }
            // Read aloud all the while, now by the new reader.
            let reader = try #require(home.reader as? ReaderModel)
            try await eventually("\(name): read-aloud") { app.readAloud.isReading(reader) }
        }
        #expect(!opened.value.dropFirst().contains("5"))
        #expect(home.path.count == 1)
        // Closing the reader ends it.
        home.path = NavigationPath()
        try await eventually("the end of read-aloud") { app.readAloud.state == nil }
    }

    private func eventually(_ what: Comment, _ condition: @MainActor () async -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(10)
        while !(await condition()) {
            if ContinuousClock.now > deadline {
                Issue.record("Timed out waiting for \(what)")
                return
            }
            try await Task.sleep(for: .milliseconds(20))
        }
    }
}
