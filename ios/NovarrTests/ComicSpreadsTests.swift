import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// The spreads as printed page numbers (from 1): "1 2-3 4".
private func shape(_ layout: ComicSpreads) -> String {
    layout.spreads.map { $0.isAlone ? "\($0.first + 1)" : "\($0.first + 1)-\($0.last + 1)" }.joined(separator: " ")
}

/// `wide` as printed page numbers.
private func paired(_ count: Int, _ wide: Int...) -> ComicSpreads {
    .paired(count, wide: Set(wide.map { $0 - 1 }))
}

/// Android's `ComicSpreadsTest`, case for case.
@Suite("Comics: pages side by side, and the page slider")
struct ComicSpreadsTests {
    @Test func theCoverIsAloneThenPairs() {
        #expect(shape(paired(5)) == "1 2-3 4-5")
        #expect(shape(paired(7)) == "1 2-3 4-5 6-7")
    }

    @Test func aLastPageWithoutAPartnerIsAlone() {
        #expect(shape(paired(6)) == "1 2-3 4-5 6")
        #expect(shape(paired(2)) == "1 2")
        #expect(shape(paired(3)) == "1 2-3")
    }

    @Test func veryShortChapters() {
        #expect(shape(paired(0)).isEmpty)
        #expect(shape(paired(1)) == "1")
        #expect(paired(0).index(of: 3) == 0)
        #expect(shape(.single(-1)).isEmpty)
    }

    @Test func aWidePageIsAloneAndPairingStartsAgainAfterIt() {
        // Where a pair would have started.
        #expect(shape(paired(8, 4)) == "1 2-3 4 5-6 7-8")
        // Where a pair would have ended: the page before it is alone too.
        #expect(shape(paired(8, 5)) == "1 2-3 4 5 6-7 8")
        // Straight after the cover.
        #expect(shape(paired(6, 2)) == "1 2 3-4 5-6")
        // The last page.
        #expect(shape(paired(4, 4)) == "1 2-3 4")
        #expect(shape(paired(5, 5)) == "1 2-3 4 5")
    }

    @Test func aWideCoverChangesNothing() {
        #expect(shape(paired(5, 1)) == "1 2-3 4-5")
    }

    @Test func severalWidePages() {
        #expect(shape(paired(7, 3, 4)) == "1 2 3 4 5-6 7")
        #expect(shape(paired(7, 3, 5)) == "1 2 3 4 5 6-7")
        #expect(shape(paired(4, 1, 2, 3, 4)) == "1 2 3 4")
    }

    /// Every arrangement of wide pages in chapters of up to 9 pages.
    @Test func everyPageIsShownExactlyOnceInOrder() {
        for count in 0...9 {
            for mask in 0..<(1 << count) {
                let wide = Set((0..<count).filter { mask >> $0 & 1 == 1 })
                let layout = ComicSpreads.paired(count, wide: wide)
                #expect(layout.spreads.flatMap { $0.leftToRight(rightToLeft: false) } == Array(0..<count))
                for pair in layout.spreads where !pair.isAlone {
                    #expect(pair.first > 0 && !wide.contains(pair.first) && !wide.contains(pair.last))
                }
                for page in 0..<count { #expect(layout.spreads[layout.index(of: page)].contains(page)) }
            }
        }
    }

    @Test func oneAtATimeEachPageIsItsOwn() {
        let single = ComicSpreads.single(4)
        #expect(shape(single) == "1 2 3 4")
        #expect((0...3).map(single.index(of:)) == [0, 1, 2, 3])
        #expect(shape(single.foundWide(3, shownThrough: 0)) == "1 2 3 4")
    }

    @Test func rightToLeftPutsTheFirstPageOfAPairOnTheRight() {
        let pair = paired(5).spreads[1]
        #expect(pair.leftToRight(rightToLeft: false) == [1, 2])
        #expect(pair.leftToRight(rightToLeft: true) == [2, 1])
        #expect(paired(5).spreads[0].leftToRight(rightToLeft: true) == [0])
    }

    @Test func theSliderLandsOnTheSpreadWithThePage() {
        // 1 | 2-3 | 4 | 5 (wide) | 6-7 | 8
        let layout = paired(8, 5)
        #expect((0...7).map(layout.index(of:)) == [0, 1, 1, 2, 3, 4, 4, 5])
        #expect(layout.index(of: 40) == 5)
        #expect(layout.index(of: -1) == 0)
    }

    @Test func aPageFoundWideRepairsOnlyWhatIsStillToCome() {
        let layout = paired(9)
        #expect(shape(layout) == "1 2-3 4-5 6-7 8-9")
        // Pages 2-3 on screen, 5 found wide while it loads ahead: 2-3 keeps its place.
        let later = layout.foundWide(4, shownThrough: 2)
        #expect(shape(later) == "1 2-3 4 5 6-7 8-9")
        #expect(later.index(of: 2) == layout.index(of: 2))
        // On screen already, or behind: nothing moves.
        #expect(layout.foundWide(2, shownThrough: 2) == layout)
        #expect(layout.foundWide(1, shownThrough: 4) == layout)
        // And it isn't let in by a later find either.
        #expect(shape(layout.foundWide(2, shownThrough: 4).foundWide(6, shownThrough: 4)) == "1 2-3 4-5 6 7 8-9")
    }

    @Test func wideMeansWiderThanTall() {
        #expect(ComicSpreads.isWide(width: 1800, height: 1200))
        #expect(!ComicSpreads.isWide(width: 1200, height: 1800))
        #expect(!ComicSpreads.isWide(width: 1200, height: 1200))
        #expect(!ComicSpreads.isWide(width: nil, height: 1200))
        #expect(!ComicSpreads.isWide(width: 1800, height: nil))
        #expect(!ComicSpreads.isWide(width: 1800, height: 0))
    }

    @Test func onlyWideLandscapeReadersShowTwo() {
        #expect(ComicSpreads.sideBySide(on: true, size: CGSize(width: 800, height: 360)))
        #expect(ComicSpreads.sideBySide(on: true, size: CGSize(width: 600, height: 599)))
        #expect(!ComicSpreads.sideBySide(on: true, size: CGSize(width: 599, height: 300)))
        #expect(!ComicSpreads.sideBySide(on: true, size: CGSize(width: 800, height: 1280)))
        #expect(!ComicSpreads.sideBySide(on: true, size: CGSize(width: 700, height: 700)))
        #expect(!ComicSpreads.sideBySide(on: false, size: CGSize(width: 1280, height: 800)))
    }

    @Test func rotatingKeepsThePage() {
        // Page 5 upright, then 4-5 side by side, then upright again: still 5.
        #expect(ComicSpreads.place(4, shown: .init(3, 4)) == 4)
        // Turned on to 6-7: upright it goes on from 6, and 7 isn't skipped.
        #expect(ComicSpreads.place(4, shown: .init(5, 6)) == 5)
        #expect(ComicSpreads.place(4, shown: .init(1, 2)) == 1)
    }

    @Test func theSliderCountsSinglePages() {
        #expect(!PageSlider.isOffered(count: 0))
        #expect(!PageSlider.isOffered(count: 1))
        #expect(PageSlider.isOffered(count: 2))
        #expect(PageSlider.page(79.4, count: 212) == 79)
        #expect(PageSlider.page(300, count: 212) == 211)
        #expect(PageSlider.page(-1, count: 212) == 0)
        #expect(PageSlider.label(79, count: 212) == "Page 80 of 212")
    }

    @Test func pagesStayBesideASidebarButGoUnderTheNotch() {
        // A Max iPhone on its side, with and without the sidebar over it.
        let beside = ComicSpreads.sidebar(EdgeInsets(top: 0, leading: 382, bottom: 21, trailing: 62), showing: true)
        #expect(beside == EdgeInsets(top: 0, leading: 382, bottom: 0, trailing: 0))
        let notches = EdgeInsets(top: 0, leading: 62, bottom: 21, trailing: 62)
        #expect(ComicSpreads.sidebar(notches, showing: false) == EdgeInsets())
        #expect(ComicSpreads.sidebar(notches, showing: true) == EdgeInsets())
        #expect(ComicSpreads.sidebar(EdgeInsets(), showing: true) == EdgeInsets())
    }

    /// The foldable iPhone's bar is on one side only: it is no sidebar.
    @Test func pagesGoUnderABarOnOneSide() {
        let bar = EdgeInsets(top: 0, leading: 0, bottom: 21, trailing: 84)
        #expect(ComicSpreads.sidebar(bar, showing: false) == EdgeInsets())
        // With the sidebar out as well, only that is kept clear.
        let both = EdgeInsets(top: 0, leading: 320, bottom: 21, trailing: 84)
        #expect(ComicSpreads.sidebar(both, showing: true) == EdgeInsets(top: 0, leading: 320, bottom: 0, trailing: 0))
    }

    /// iOS (seen on 26.0) sends the last value again right after the finger lifts.
    @Test func aDragEndsWhenTheFingerLifts() {
        var drag = PageSlider.Drag()
        #expect(drag.release() == nil)
        drag.move(to: 7.4)
        drag.move(to: 11.6)
        #expect(drag.value == 11.6)
        #expect(drag.release() == 11.6)
        #expect(drag.value == nil)
        drag.move(to: 11.6)
        #expect(drag.value == nil)
        #expect(drag.release() == nil)
        // The next drag counts, also back to where the last one ended.
        drag.move(to: 11)
        drag.move(to: 11.6)
        #expect(drag.release() == 11.6)
    }

    /// A step back from a pair leaves it (one page back would be the same pair again).
    @Test func voiceOverStepsPastTheWholePair() {
        #expect(PageSlider.step(forward: true, from: .init(3, 4), count: 8) == 5)
        #expect(PageSlider.step(forward: false, from: .init(3, 4), count: 8) == 2)
        #expect(PageSlider.step(forward: false, from: .init(0, 0), count: 8) == nil)
        #expect(PageSlider.step(forward: true, from: .init(7, 7), count: 8) == nil)
    }

    @Test func aKeyScrollsAScreenLessALineOrTwo() {
        #expect(KeyScroller.step(viewport: 800, overlap: 48) == 752)
        #expect(KeyScroller.step(viewport: 80, overlap: 48) == 40)
        #expect(KeyScroller.step(viewport: 800, overlap: -5) == 800)
        #expect(KeyScroller.step(viewport: 0, overlap: 48) == 1)
    }

    /// Turned to landscape, 79 counts as 80: the prompt measures reading on from there.
    @Test func layingOutAPairIsNotReadingOn() {
        var hold = PositionHold()
        _ = hold.resolveCheck(hold.startCheck(chapterId: 1), offered: true, at: 20)
        hold.stillAt(24, was: 20)
        #expect(hold.offerBaseline == 24 && !hold.movedSinceOffer)
        #expect(hold.leaving() == .discard)
        let stayed = hold.readerMoved(to: 28)
        #expect(!stayed && hold.offerShown)
        // Moved since: what it is measured from stays.
        hold.stillAt(32, was: 28)
        #expect(hold.offerBaseline == 24)
    }
}

/// The readers themselves in a window, against a stub server.
@Suite("Comics: the reader in landscape", .serialized) @MainActor
struct ComicReaderScreenTests {
    private static let landscape = CGSize(width: 1180, height: 820)
    private static let portrait = CGSize(width: 820, height: 1180)

    private struct Screen {
        let window: UIWindow
        let posts: Locked<[String]>

        @MainActor func all<T: UIView>(_ type: T.Type) -> [T] {
            func find(_ view: UIView) -> [T] { (view as? T).map { [$0] } ?? view.subviews.flatMap(find) }
            return find(window)
        }

        /// The outermost scroll view: the strip of pages, or the text.
        @MainActor var strip: UIScrollView? { all(UIScrollView.self).max { $0.contentSize.width * $0.contentSize.height < $1.contentSize.width * $1.contentSize.height } }

        /// How many screens the strip holds.
        @MainActor var screens: Int {
            guard let strip, strip.bounds.width > 0 else { return 0 }
            return Int((strip.contentSize.width / strip.bounds.width).rounded())
        }

        /// The screen it is at, in reading order.
        @MainActor func index(rightToLeft: Bool = false) -> Int {
            guard let strip, strip.bounds.width > 0 else { return -1 }
            let index = Int((strip.contentOffset.x / strip.bounds.width).rounded())
            return rightToLeft ? screens - 1 - index : index
        }

        /// Where the page images are drawn that are on screen, from left to right.
        @MainActor var drawn: [CGRect] {
            func find(_ layer: CALayer) -> [CGRect] {
                let frame = layer.convert(layer.bounds, to: window.layer)
                // Not the bars' blurred backgrounds (iOS 26.0), wider than the window.
                let own = layer.contents != nil && frame.height > 200 && frame.width <= window.bounds.width && frame.intersects(window.bounds.insetBy(dx: 1, dy: 1)) ? [frame] : []
                return own + (layer.sublayers ?? []).flatMap(find)
            }
            return find(window.layer).sorted { $0.minX < $1.minX }
        }

        @MainActor func press(_ input: String) {
            guard let keys = all(HardwareKeysView.self).first,
                  let command = keys.keyCommands?.first(where: { $0.input == input && $0.modifierFlags.isEmpty })
            else { return }
            _ = keys.perform(command.action, with: command)
        }

        @MainActor func close() {
            window.isHidden = true
            window.rootViewController = nil
        }
    }

    private func imageFile(_ size: CGSize) throws -> URL {
        let format = UIGraphicsImageRendererFormat()
        format.scale = 1
        let data = UIGraphicsImageRenderer(size: size, format: format).pngData { context in
            UIColor.orange.setFill()
            context.fill(CGRect(origin: .zero, size: size))
        }
        let file = FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(UUID().uuidString).png")
        try data.write(to: file)
        return file
    }

    /// Chapter 5: 12 pages, page 5 of them wide.
    private func open(mode: String, sized: Bool = true, progress: Int? = nil, size: CGSize, sidebar: Bool = false,
                      wholeApp: Bool = false) async throws -> Screen {
        let tall = try imageFile(CGSize(width: 80, height: 120)), wide = try imageFile(CGSize(width: 160, height: 120))
        let pages = (1...12).map { page in
            let dimensions = sized ? #", "width": \#(page == 5 ? 160 : 80), "height": 120"# : ""
            return #"{"page": \#(page), "url": "\#((page == 5 ? wide : tall).absoluteString)"\#(dimensions)}"#
        }.joined(separator: ",")
        let body = #"{"chapter": {"id": 5, "novel_id": 2, "label": "c", "progress": \#(progress.map(String.init) ?? "null")}, "pages": [\#(pages)], "reading_mode": "\#(mode)"}"#
        let posts = Locked<[String]>([])
        let (base, session) = StubURLProtocol.register { request, data in
            if request.httpMethod == "POST" {
                posts.mutate { $0.append(data.map { String(decoding: $0, as: UTF8.self) } ?? "") }
                return (200, Data("{}".utf8))
            }
            return request.url?.path.hasSuffix("/chapters/5/pages") == true ? (200, Data(body.utf8)) : (404, Data("{}".utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        let window = UIWindow(windowScene: try await windowScene())
        window.frame = CGRect(origin: .zero, size: size)
        let route = ReaderRoute(novelId: 2, chapterId: 5, manga: true)
        let reader = NavigationStack { MangaReaderView(route: route) }
        if wholeApp {
            window.traitOverrides.horizontalSizeClass = .regular
            window.traitOverrides.userInterfaceIdiom = .pad
            let stacks = ScreenStacks()
            stacks.stack(.home, session: app.sessionID).path.append(route)
            window.rootViewController = UIHostingController(
                rootView: RootView(stacks: stacks).environment(app).environment(app.listening))
        } else if sidebar {
            window.traitOverrides.horizontalSizeClass = .regular
            window.traitOverrides.userInterfaceIdiom = .pad
            window.rootViewController = UIHostingController(rootView: NavigationSplitView(columnVisibility: .constant(.all)) {
                List { Text("Home") }
            } detail: { reader.environment(\.sidebarShown, true) }.navigationSplitViewStyle(.balanced).environment(app))
        } else {
            window.rootViewController = UIHostingController(rootView: reader.environment(app))
        }
        window.makeKeyAndVisible()
        return Screen(window: window, posts: posts)
    }

    private func eventually(_ what: Comment, _ condition: () -> Bool) async throws {
        for _ in 0..<800 {
            if condition() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
        Issue.record("Timed out waiting for \(what)")
    }

    /// 1 | 2-3 | 4 | 5 | 6-7 | 8-9 | 10-11 | 12 | end
    @Test(arguments: ["ltr", "rtl"])
    func landscapeShowsPairsAndRotatingKeepsThePage(mode: String) async throws {
        let rightToLeft = mode == "rtl"
        let screen = try await open(mode: mode, size: Self.landscape)
        defer { screen.close() }
        try await eventually("nine screens") { screen.screens == 9 && screen.index(rightToLeft: rightToLeft) == 0 }
        try await Task.sleep(for: .milliseconds(900))
        #expect(screen.posts.value.isEmpty)

        // The right arrow is the next page in either direction, as on Android.
        screen.press(UIKeyCommand.inputRightArrow)
        try await eventually("pages 2-3") { screen.index(rightToLeft: rightToLeft) == 1 }
        // Page 3 of 12 is the position.
        try await eventually("the position") { screen.posts.value.contains { $0.contains(#""progress":18"#) } }

        screen.window.frame = CGRect(origin: .zero, size: Self.portrait)
        try await eventually("page 2 of thirteen screens") {
            screen.screens == 13 && screen.index(rightToLeft: rightToLeft) == 1
        }
        screen.window.frame = CGRect(origin: .zero, size: Self.landscape)
        try await eventually("pages 2-3 again") { screen.screens == 9 && screen.index(rightToLeft: rightToLeft) == 1 }
        #expect(screen.posts.value.count == 1)
    }

    /// A window resized, or a phone turned round with one page at a time.
    @Test(arguments: ["ltr", "rtl"])
    func aNewSizeStaysOnThePage(mode: String) async throws {
        let screen = try await open(mode: mode, progress: 45, size: Self.portrait)
        defer { screen.close() }
        try await eventually("page 6") { screen.index(rightToLeft: mode == "rtl") == 5 }
        try await Task.sleep(for: .milliseconds(900))
        for width in [700.0, 402, 1_000] {
            screen.window.frame = CGRect(x: 0, y: 0, width: width, height: 1_500)
            try await eventually("page 6 alone, in the middle") {
                screen.index(rightToLeft: mode == "rtl") == 5 && screen.drawn.count == 1
                    && abs(screen.drawn[0].midX - width / 2) < 1
            }
        }
        #expect(screen.posts.value.isEmpty)
    }

    /// An iPad's sidebar lies over the reader: the pages share what is left.
    @Test func pagesStayBesideTheSidebar() async throws {
        let screen = try await open(mode: "rtl", progress: 45, size: Self.landscape, sidebar: true)
        defer { screen.close() }
        // As wide as the system makes it: 320 points on iOS 27, 330 on 26.
        var sidebar: CGFloat { screen.strip?.safeAreaInsets.left ?? 0 }
        // Less the page before, which the strip cuts off at the sidebar.
        func besideTheSidebar() -> Bool {
            let edge = sidebar, middle = (edge + 1_180) / 2
            let drawn = screen.drawn.filter { $0.maxX > edge + 1 }
            return edge > 250 && drawn.count == 2 && abs(drawn[0].minX - edge) < 1 && abs(drawn[0].maxX - middle) < 1
                && abs(drawn[1].minX - middle) < 1 && abs(drawn[1].maxX - 1_180) < 1
        }
        try await eventually("both pages") { besideTheSidebar() }
        let slider = try #require(screen.all(UISlider.self).first)
        #expect(slider.convert(slider.bounds, to: screen.window).minX > sidebar)

        let strip = try #require(screen.strip)
        let start = strip.contentOffset.x
        screen.press(UIKeyCommand.inputRightArrow)
        try await eventually("the next pages") { abs(strip.contentOffset.x - start + 1_180 - sidebar) < 1 && besideTheSidebar() }
    }

    /// In the app itself: the reader, a screen pushed in the sidebar's detail
    /// column, is told when the sidebar comes out and when it goes.
    @Test func theAppTellsTheReaderAboutItsSidebar() async throws {
        let screen = try await open(mode: "ltr", progress: 45, size: Self.landscape, wholeApp: true)
        defer { screen.close() }
        func split(in controller: UIViewController?) -> UISplitViewController? {
            guard let controller else { return nil }
            if let split = controller as? UISplitViewController { return split }
            return controller.children.lazy.compactMap { split(in: $0) }.first
        }
        try await eventually("the split view") { split(in: screen.window.rootViewController) != nil && screen.strip != nil }
        let columns = try #require(split(in: screen.window.rootViewController))
        for _ in 0..<2 {
            columns.show(.primary)
            try await eventually("pages meeting in the middle of what the sidebar leaves") {
                let sidebar = screen.strip?.safeAreaInsets.left ?? 0
                return sidebar > 250 && screen.drawn.contains { abs($0.minX - (sidebar + 1_180) / 2) < 1 }
            }
            columns.hide(.primary)
            try await eventually("pages meeting in the middle of the window") {
                screen.drawn.contains { abs($0.minX - 590) < 1 }
            }
        }
    }

    @Test func aSavedPlaceOpensThePairWithItWithoutMovingIt() async throws {
        // Page 6 of 12, shown with 7.
        let screen = try await open(mode: "ltr", progress: MangaProgress.progress(page: 5, count: 12), size: Self.landscape)
        defer { screen.close() }
        try await eventually("pages 6-7") { screen.screens == 9 && screen.index() == 4 }
        try await Task.sleep(for: .milliseconds(1_000))
        #expect(screen.posts.value.isEmpty)
    }

    @Test func thePagesOfAPairMeetInTheMiddle() async throws {
        let screen = try await open(mode: "ltr", progress: MangaProgress.progress(page: 5, count: 12), size: Self.landscape)
        defer { screen.close() }
        try await eventually("both pages") { screen.index() == 4 && screen.drawn.count == 2 }
        let drawn = screen.drawn
        try #require(drawn.count == 2)
        #expect(abs(drawn[0].maxX - 590) < 1 && abs(drawn[1].minX - 590) < 1)
        #expect(drawn.allSatisfy { abs($0.height - 820) < 1 })
    }

    /// In the bar where there is room, else in a row above it; right to left in a right-to-left series.
    @Test(arguments: [CGSize(width: 1180, height: 820), CGSize(width: 874, height: 402), CGSize(width: 402, height: 874)])
    func theSliderJumpsWhenItIsLetGo(size: CGSize) async throws {
        let screen = try await open(mode: "rtl", size: size)
        defer { screen.close() }
        let pairs = size.width > 600
        try await eventually("the reader") { screen.screens == (pairs ? 9 : 13) && screen.all(UISlider.self).count == 1 }
        try await Task.sleep(for: .milliseconds(900))
        let slider = try #require(screen.all(UISlider.self).first)
        let frame = slider.convert(slider.bounds, to: screen.window)
        #expect(frame.minX >= 20 && frame.maxX <= size.width - 20 && frame.width > size.width / 3)
        #expect(slider.effectiveUserInterfaceLayoutDirection == .rightToLeft)

        slider.sendActions(for: .touchDown)
        slider.setValue(slider.minimumValue + (slider.maximumValue - slider.minimumValue) * 5 / 11, animated: false)
        slider.sendActions(for: .valueChanged)
        try await Task.sleep(for: .milliseconds(300))
        slider.sendActions(for: .touchUpInside)
        try await eventually("page 6") { screen.index(rightToLeft: true) == (pairs ? 4 : 5) }
        // With 7 beside it, 7 is the position.
        let position = MangaProgress.progress(page: pairs ? 6 : 5, count: 12)
        try await eventually("the position") { screen.posts.value.contains { $0.contains("\"progress\":\(position)") } }
        #expect(screen.all(UISlider.self).count == 1) // the controls stay
    }

    /// 1 | 2-3 | 4-5 | … (8 screens) until page 5 has loaded ahead of its turn, then as above.
    @Test func aWidePageOfUnknownSizeIsPutOnItsOwnBeforeItIsReached() async throws {
        let screen = try await open(mode: "ltr", sized: false, size: Self.landscape)
        defer { screen.close() }
        try await eventually("eight screens") { screen.screens == 8 }
        try await Task.sleep(for: .milliseconds(900))
        #expect(screen.screens == 8)
        screen.press(UIKeyCommand.inputRightArrow)
        try await eventually("nine screens, at 2-3") { screen.screens == 9 && screen.index() == 1 }
    }

    @Test func keysScrollAVerticalChapterByAScreen() async throws {
        let screen = try await open(mode: "vertical", size: Self.portrait)
        defer { screen.close() }
        try await eventually("the strip") { (screen.strip?.contentSize.height ?? 0) > 3_000 && screen.all(HardwareKeysView.self).first?.isFirstResponder == true }
        try await Task.sleep(for: .milliseconds(900))
        let strip = try #require(screen.strip)
        let start = strip.contentOffset.y
        let step = strip.bounds.height - strip.safeAreaInsets.top - strip.safeAreaInsets.bottom - 48
        screen.press(UIKeyCommand.inputDownArrow)
        try await eventually("a screen down") { abs(strip.contentOffset.y - start - step) < 2 }
        try await Task.sleep(for: .milliseconds(500))
        // Two quick presses are two screens.
        screen.press(" ")
        screen.press(UIKeyCommand.inputPageDown)
        try await eventually("two more") { abs(strip.contentOffset.y - start - step * 3) < 2 }
        try await Task.sleep(for: .milliseconds(500))
        screen.press(UIKeyCommand.inputUpArrow)
        try await eventually("one back") { abs(strip.contentOffset.y - start - step * 2) < 2 }
        // Sideways means nothing here.
        #expect(screen.all(HardwareKeysView.self).first?.keyCommands?.contains { $0.input == UIKeyCommand.inputRightArrow } == false)
    }

    @Test func keysScrollTheTextReader() async throws {
        let content = ChapterContent(
            id: 1, novelId: 1, novelName: "A Novel", label: "Chapter 1", chapter: 1, book: nil,
            downloaded: true, read: false, readProgress: nil,
            paragraphs: Array(repeating: String(repeating: "The quick brown fox. ", count: 30), count: 40), prev: nil, next: nil)
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        let window = UIWindow(windowScene: try await windowScene())
        window.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        window.rootViewController = UIHostingController(rootView: ScrollChapterView(
            content: content, model: ReaderModel(route: ReaderRoute(novelId: 1, chapterId: 1)),
            typography: ReaderTypography(font: .georgia, size: 18, spacing: .normal, justify: false),
            theme: .light, columnWidth: 700, margin: 20, statusLine: true,
            onToggleChrome: {}, onHighlight: { _ in },
            header: { Text("Chapter 1") }, footer: { Text("The end") }, missing: { EmptyView() })
            .environment(AppModel(defaults: defaults, refreshMetaOnLaunch: false)))
        window.makeKeyAndVisible()
        let screen = Screen(window: window, posts: Locked([]))
        defer { screen.close() }
        try await eventually("the text") { (screen.strip?.contentSize.height ?? 0) > 2_000 && screen.all(HardwareKeysView.self).first?.isFirstResponder == true }
        try await Task.sleep(for: .milliseconds(900))
        let strip = try #require(screen.strip)
        let start = strip.contentOffset.y
        screen.press(" ")
        try await eventually("a screen of text") {
            let moved = strip.contentOffset.y - start
            return moved > strip.bounds.height * 0.7 && moved < strip.bounds.height - 40
        }

        // Text being read gives the keys back once nothing in it is selected.
        let text = try #require(screen.all(UITextView.self).first)
        text.becomeFirstResponder()
        text.selectedRange = NSRange(location: 0, length: 5)
        #expect(HardwareKeysView.isTyping(in: window))
        text.selectedRange = NSRange(location: 0, length: 0)
        #expect(!HardwareKeysView.isTyping(in: window))
    }
}

/// Where the reader is, page by page, as the model keeps it.
@Suite("Comics: the place in a chapter shown in pairs") @MainActor
struct ComicPlaceTests {
    private func model(progress: Int? = nil) async throws -> (MangaReaderModel, AppModel) {
        let pages = (1...20).map { #"{"page": \#($0), "url": "http://x.test/\#($0)"}"# }.joined(separator: ",")
        let body = #"{"chapter": {"id": 5, "novel_id": 2, "label": "c", "progress": \#(progress.map(String.init) ?? "null")}, "pages": [\#(pages)]}"#
        let (base, session) = StubURLProtocol.register { request, _ in
            request.url?.path.hasSuffix("/pages") == true ? (200, Data(body.utf8)) : (200, Data("{}".utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        let model = MangaReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5, manga: true))
        await model.load(app: app)
        return (model, app)
    }

    @Test func theLaterPageCountsAndTheOneComeWithIsKept() async throws {
        let (model, app) = try await model()
        model.isTracking = true
        model.pageShown(4, app: app)
        model.laidOut(.init(3, 4), app: app)
        #expect(model.currentPage == 4 && model.keptPage == 4)
        model.pagesShown(.init(5, 6), app: app)
        #expect(model.currentPage == 6 && model.keptPage == 5)
        // A reader made again in its place (a Max iPhone turned round) opens there too.
        #expect(model.place.resumeAt == 5)
        model.laidOut(.init(5, 5), app: app)
        #expect(model.currentPage == 5 && model.keptPage == 5)
    }

    @Test func aJumpToTheFirstOfAPairCountsAsTheSecond() async throws {
        let (model, app) = try await model()
        model.isTracking = true
        model.jump(toPage: 11)
        #expect(model.scrollRequest?.index == 11)
        model.pagesShown(.init(11, 12), app: app)
        #expect(model.currentPage == 12 && model.keptPage == 11)
    }

    @Test func aPairWithTheLastPageMarksTheChapterRead() async throws {
        let (model, app) = try await model()
        model.laidOut(.init(18, 19), app: app)
        #expect(model.pages?.chapter.read == false) // still opening
        model.startTracking(app: app)
        #expect(model.pages?.chapter.read == true)
    }

    @Test func onlyNewsOfAWidePageOfUnknownSizeCounts() async throws {
        let (model, _) = try await model()
        #expect(!model.imageLoaded(3, size: CGSize(width: 80, height: 120)))
        #expect(model.imageLoaded(3, size: CGSize(width: 160, height: 120)))
        #expect(!model.imageLoaded(3, size: CGSize(width: 160, height: 120)))
        #expect(!model.imageLoaded(40, size: CGSize(width: 160, height: 120)))
        #expect(model.spreads(sideBySide: true).index(of: 4) == 3) // 1 | 2-3 | 4 | 5-6
        #expect(model.spreads(sideBySide: false).spreads.count == 20)
    }
}
