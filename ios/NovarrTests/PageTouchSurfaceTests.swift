import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// Page mode on a real window: which view a touch lands on. The page only
/// covers the text column, so the margins and the strips above and below it
/// have their own layer; a touch there used to land on nothing.
@Suite("Page mode touches") @MainActor
struct PageTouchSurfaceTests {
    private static func content() -> ChapterContent {
        ChapterContent(
            id: 1, novelId: 1, novelName: "A Novel", label: "Chapter 1", chapter: 1, book: nil,
            downloaded: true, read: false, readProgress: nil,
            paragraphs: Array(repeating: String(repeating: "The quick brown fox jumps over the lazy dog. ", count: 12),
                              count: 40),
            prev: nil, next: nil)
    }

    private static func find<T: UIView>(_ type: T.Type, in view: UIView) -> T? {
        if let match = view as? T { return match }
        for sub in view.subviews {
            if let match = find(type, in: sub) { return match }
        }
        return nil
    }

    @Test func theMarginsAndTheStripsAroundTheTextTakeTouches() async throws {
        let scene = try await windowScene()
        let window = UIWindow(windowScene: scene)
        window.frame = CGRect(x: 0, y: 0, width: 390, height: 844)
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        let app = AppModel(defaults: defaults, refreshMetaOnLaunch: false)
        let view = PagedChapterView(
            content: Self.content(), model: ReaderModel(route: ReaderRoute(novelId: 1, chapterId: 1)),
            typography: ReaderTypography(font: .georgia, size: 18, spacing: .normal, justify: false),
            theme: .light, columnWidth: 700, margin: ReaderMargins.wide.padding, statusLine: true,
            onToggleChrome: {}, onTurn: {}, onLongPress: { _ in },
            header: { Text("Chapter 1") }, footer: { Text("The end") })
            .environment(app)
        window.rootViewController = UIHostingController(rootView: view)
        window.isHidden = false
        defer {
            window.isHidden = true
            window.rootViewController = nil
        }

        // The chapter is measured off the main thread: wait for its first page
        // (it comes within a second on a Mac; a shared CI runner can take many).
        var canvas: PageCanvasView?
        for _ in 0..<600 where canvas == nil {
            try await Task.sleep(for: .milliseconds(50))
            window.layoutIfNeeded()
            canvas = Self.find(PageCanvasView.self, in: window)
        }
        let page = try #require(canvas, "the first page was never shown")
        let frame = page.convert(page.bounds, to: window)
        // Wide margins: the page stops well short of both edges, and of the top and bottom.
        #expect(frame.minX >= 40 && frame.maxX <= 350)
        #expect(frame.minY > 40 && frame.maxY < 800)

        // On the text: the page itself.
        #expect(window.hitTest(CGPoint(x: frame.midX, y: frame.midY), with: nil) is PageCanvasView)
        // The left and right margins, above the first line, under the last, the page number.
        let around = [CGPoint(x: 6, y: frame.midY), CGPoint(x: 384, y: frame.midY),
                      CGPoint(x: 6, y: frame.minY - 10), CGPoint(x: 384, y: frame.maxY + 10),
                      CGPoint(x: 195, y: frame.maxY + 30), CGPoint(x: 195, y: 820), CGPoint(x: 195, y: 8)]
        for point in around {
            #expect(window.hitTest(point, with: nil) is PageTouchSurfaceView, "nothing takes a touch at \(point)")
        }
        // "Clock and progress" (on by default): the clock at the bottom left of the
        // text column and the book's percentage at its bottom right take no touch.
        // (hitTest sees UIKit views only: it shows the surface is under the row, while
        // the row's `allowsHitTesting(false)` is what keeps SwiftUI taps off it.)
        for point in [CGPoint(x: frame.minX + 6, y: frame.maxY + 32), CGPoint(x: frame.maxX - 6, y: frame.maxY + 32)] {
            #expect(window.hitTest(point, with: nil) is PageTouchSurfaceView, "the status row takes a touch at \(point)")
        }

        // What a tap there does: the same thirds of the screen as on the text.
        let surface = try #require(Self.find(PageTouchSurfaceView.self, in: window))
        let at = { (x: CGFloat, y: CGFloat) in surface.zoneAction(at: surface.convert(CGPoint(x: x, y: y), from: window)) }
        #expect(at(6, 500) == .previous)
        #expect(at(384, 500) == .next)
        #expect(at(384, 820) == .next)
        #expect(at(195, 500) == .toggleChrome)
        #expect(at(384, 60) == .toggleChrome)   // the top band shows the controls, edge to edge
        #expect(page.zoneAction(at: page.convert(CGPoint(x: frame.minX + 4, y: 500), from: window)) == .previous)
    }
}
