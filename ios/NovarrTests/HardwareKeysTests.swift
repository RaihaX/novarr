import SwiftUI
import Testing
import UIKit
@testable import Novarr

@Suite("Keys of a hardware keyboard, and taps in a smaller window") @MainActor
struct HardwareKeysTests {
    @Test func arrowsFollowTheTapZonesAndTheRestTheReadingOrder() {
        #expect(HardwareKey.right.pageAction() == .next)
        #expect(HardwareKey.left.pageAction() == .previous)
        #expect(HardwareKey.left.pageAction(rightToLeft: true) == .next)
        #expect(HardwareKey.right.pageAction(rightToLeft: true) == .previous)
        for rightToLeft in [false, true] {
            #expect(HardwareKey.left.pageAction(rightToLeft: rightToLeft)
                == TapZones.action(x: 5, width: 300, rightToLeft: rightToLeft))
            #expect(HardwareKey.space.pageAction(rightToLeft: rightToLeft) == .next)
            #expect(HardwareKey.pageDown.pageAction(rightToLeft: rightToLeft) == .next)
            #expect(HardwareKey.shiftSpace.pageAction(rightToLeft: rightToLeft) == .previous)
            #expect(HardwareKey.pageUp.pageAction(rightToLeft: rightToLeft) == .previous)
        }
    }

    @Test func thePlayersKeys() {
        #expect(HardwareKey.space.playerAction == .togglePlay)
        #expect(HardwareKey.left.playerAction == .skipBack)
        #expect(HardwareKey.right.playerAction == .skipForward)
        #expect(HardwareKey.pageDown.playerAction == nil)
    }

    /// A third of an iPad in Split View: the right edge of the window is the middle of the screen or less.
    @Test func tapZonesAreTheReadersOwn() {
        let area = CGRect(x: 0, y: 0, width: 375, height: 1_000)
        #expect(TapZones.action(at: CGPoint(x: 360, y: 500), in: area) == .next)
        #expect(TapZones.action(at: CGPoint(x: 360, y: 500), in: area, rightToLeft: true) == .previous)
        #expect(TapZones.action(at: CGPoint(x: 187, y: 500), in: area) == .toggleChrome)
        #expect(TapZones.action(at: CGPoint(x: 360, y: 150), in: area) == .toggleChrome)
        let moved = area.offsetBy(dx: 300, dy: 40)
        #expect(TapZones.action(at: CGPoint(x: 310, y: 500), in: moved) == .previous)
        #expect(TapZones.action(at: CGPoint(x: 660, y: 500), in: moved) == .next)
    }

    private func eventually(_ what: Comment, _ condition: () -> Bool) async throws {
        for _ in 0..<300 {
            if condition() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
        Issue.record("Timed out waiting for \(what)")
    }

    private final class Pan: UIPanGestureRecognizer {
        var now = UIGestureRecognizer.State.possible
        override var state: UIGestureRecognizer.State {
            get { now }
            set { now = newValue }
        }
    }

    @Test func onlyScrollingByHandIsTold() async throws {
        let window = UIWindow(windowScene: try await windowScene())
        window.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        let scroll = UIScrollView(frame: window.bounds)
        scroll.contentSize = CGSize(width: 390, height: 5_000)
        let content = UIView(frame: CGRect(x: 0, y: 0, width: 390, height: 5_000))
        let hand = HandScrollingView()
        var told: [String] = []
        hand.onBegin = { told.append("begin") }
        hand.onRest = { told.append("rest") }
        content.addSubview(hand)
        scroll.addSubview(content)
        window.addSubview(scroll)
        window.isHidden = false
        defer { window.isHidden = true }
        // The app's own scroll.
        scroll.setContentOffset(CGPoint(x: 0, y: 900), animated: false)
        try await Task.sleep(for: .milliseconds(300))
        #expect(told.isEmpty)
        let pan = Pan()
        pan.now = .began
        hand.panned(pan)
        #expect(told == ["begin"])
        pan.now = .ended
        hand.panned(pan)
        try await eventually("the scroll at rest") { told == ["begin", "rest"] }
    }

    @Test func aTextFieldKeepsItsKeysAndGivesThemBack() async throws {
        let window = UIWindow(windowScene: try await windowScene())
        window.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        let root = UIViewController()
        let field = UITextField(frame: CGRect(x: 10, y: 100, width: 200, height: 40))
        let keys = HardwareKeysView(keys: HardwareKey.paging)
        root.view.addSubview(field)
        root.view.addSubview(keys)
        window.rootViewController = root
        window.makeKeyAndVisible()
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }
        #expect(keys.keyCommands == nil)
        keys.active = true
        try await eventually("the keys") { keys.isFirstResponder }
        #expect(keys.keyCommands?.count == 6)
        #expect(keys.keyCommands?.allSatisfy(\.wantsPriorityOverSystemBehavior) == true)

        field.becomeFirstResponder()
        #expect(!keys.isFirstResponder)
        // Nothing takes them back while text is being typed.
        NotificationCenter.default.post(name: UIApplication.didBecomeActiveNotification, object: nil)
        try await Task.sleep(for: .milliseconds(900))
        #expect(field.isFirstResponder)

        field.resignFirstResponder()
        try await eventually("the keys again") { keys.isFirstResponder }
        // A sheet over the screen.
        keys.active = false
        #expect(!keys.isFirstResponder && !keys.canBecomeFirstResponder)
    }

    @Test func pageModeTakesTheKeysAndTurnsAPage() async throws {
        let window = UIWindow(windowScene: try await windowScene())
        window.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        let content = ChapterContent(
            id: 1, novelId: 1, novelName: "A Novel", label: "Chapter 1", chapter: 1, book: nil,
            downloaded: true, read: false, readProgress: nil,
            paragraphs: Array(repeating: String(repeating: "The quick brown fox. ", count: 30), count: 40), prev: nil, next: nil)
        let turns = Locked(0)
        let view = PagedChapterView(
            content: content, model: ReaderModel(route: ReaderRoute(novelId: 1, chapterId: 1)),
            typography: ReaderTypography(font: .georgia, size: 18, spacing: .normal, justify: false),
            theme: .light, columnWidth: 700, margin: 20, statusLine: true,
            onToggleChrome: {}, onTurn: { turns.mutate { $0 += 1 } }, onLongPress: { _ in },
            header: { Text("Chapter 1") }, footer: { Text("The end") })
            .environment(AppModel(defaults: defaults, refreshMetaOnLaunch: false))
        window.rootViewController = UIHostingController(rootView: view)
        window.makeKeyAndVisible()
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }
        func find(_ view: UIView) -> HardwareKeysView? {
            view as? HardwareKeysView ?? view.subviews.lazy.compactMap(find).first
        }
        try await eventually("the keys") { find(window)?.isFirstResponder == true }
        let keys = try #require(find(window))
        let right = try #require(keys.keyCommands?.first { $0.input == UIKeyCommand.inputRightArrow })
        // Until the chapter is measured there is no page to turn.
        try await eventually("a page turn") {
            if turns.value == 0 { _ = keys.perform(right.action, with: right) }
            return turns.value == 1
        }
    }
}
