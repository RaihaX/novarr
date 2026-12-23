import SwiftUI

/// Which pages of a manga or comic chapter are shown together, pure (the
/// same rule as Android's `ComicSpreads`). Pages are numbered from 0 here.
///
/// Two pages side by side (`paired`):
/// - the first page (the cover) is alone;
/// - a wide page (wider than tall: a double-page scan) is alone;
/// - any other page is shown with the one after it, unless that one is wide
///   or there is none: then it is alone. Pairing starts again after every
///   page shown alone.
///
/// One page at a time (`single`): every page is alone, so the reader has one
/// way of working for both.
struct ComicSpreads: Equatable {
    /// The pages shown together, `first` read before `last`; the same page twice when it is alone.
    struct Spread: Equatable {
        let first: Int
        let last: Int

        init(_ first: Int, _ last: Int) {
            self.first = first
            self.last = last
        }

        var isAlone: Bool { first == last }

        func contains(_ page: Int) -> Bool { (first...last).contains(page) }

        /// The pages as they stand on screen, from left to right.
        func leftToRight(rightToLeft: Bool) -> [Int] {
            isAlone ? [first] : rightToLeft ? [last, first] : [first, last]
        }
    }

    /// In reading order; every page is in exactly one.
    let spreads: [Spread]
    private let count: Int
    private let wide: Set<Int>
    private let sideBySide: Bool
    private let spreadByPage: [Int]

    private init(count: Int, wide: Set<Int>, sideBySide: Bool) {
        self.count = count
        self.wide = wide
        self.sideBySide = sideBySide
        var spreads: [Spread] = []
        var spreadByPage: [Int] = []
        var page = 0
        while page < count {
            let next = page + 1
            let pair = sideBySide && page > 0 && !wide.contains(page) && next < count && !wide.contains(next)
            let spread = Spread(page, pair ? next : page)
            spreadByPage += Array(repeating: spreads.count, count: pair ? 2 : 1)
            spreads.append(spread)
            page = spread.last + 1
        }
        self.spreads = spreads
        self.spreadByPage = spreadByPage
    }

    static func single(_ count: Int) -> ComicSpreads {
        ComicSpreads(count: max(count, 0), wide: [], sideBySide: false)
    }

    static func paired(_ count: Int, wide: Set<Int>) -> ComicSpreads {
        ComicSpreads(count: max(count, 0), wide: wide, sideBySide: true)
    }

    /// The spread that shows `page`: where the slider, the saved place and a change of layout land.
    func index(of page: Int) -> Int {
        count == 0 ? 0 : spreadByPage[min(max(page, 0), count - 1)]
    }

    /// `page` turned out to be wide once its image had loaded (the server
    /// didn't know its size). Only pages after `shownThrough`, the last one
    /// on screen, are paired anew: what is on screen, and the way back from
    /// it, stays as it is until the chapter is laid out again.
    func foundWide(_ page: Int, shownThrough: Int) -> ComicSpreads {
        page <= shownThrough || wide.contains(page) ? self
            : ComicSpreads(count: count, wide: wide.union([page]), sideBySide: sideBySide)
    }

    /// Narrower readers show one page at a time (points).
    static let minimumWidth: CGFloat = 600

    /// Whether a reader this size shows two pages: switched on, landscape, and at least `minimumWidth` wide.
    static func sideBySide(on: Bool, size: CGSize) -> Bool {
        on && size.width > size.height && size.width >= minimumWidth
    }

    /// What the app's own sidebar covers of the reader, from its safe area:
    /// it lies over the larger side. Without one `showing` nothing is covered,
    /// however uneven the insets are: pages go under a phone's notch and the
    /// bar a foldable iPhone keeps on one side.
    static func sidebar(_ insets: EdgeInsets, showing: Bool) -> EdgeInsets {
        guard showing else { return EdgeInsets() }
        return EdgeInsets(top: 0, leading: insets.leading > insets.trailing ? insets.leading : 0,
                   bottom: 0, trailing: insets.trailing > insets.leading ? insets.trailing : 0)
    }

    /// A double-page scan; false while the size isn't known.
    static func isWide(width: Int?, height: Int?) -> Bool {
        guard let width, let height, height > 0 else { return false }
        return width > height
    }

    /// The page to keep when the layout changes (a rotated screen): the one
    /// the reader came with (`place`) for as long as it is on screen, else
    /// the first one of `shown`, so no page is skipped and turning the
    /// device back and forth never drifts.
    static func place(_ place: Int, shown: Spread) -> Int {
        shown.contains(place) ? place : shown.first
    }
}

/// The page slider under a manga or comic chapter: single pages, numbered
/// from 0 here and from 1 on screen.
enum PageSlider {
    /// The slider while it is dragged. iOS (seen on 26.0) reports the last value once more
    /// just after the finger lifts, as if a new drag began that never ends:
    /// that one is not a drag, or its page label would stay on screen.
    struct Drag: Equatable {
        /// Where the finger is; nil when nothing is dragged.
        private(set) var value: Double?
        private var released: Double?

        mutating func move(to value: Double) {
            guard value != released else { return }
            released = nil
            self.value = value
        }

        /// The finger lifted: the value to go to, once.
        mutating func release() -> Double? {
            guard let value else { return nil }
            released = value
            self.value = nil
            return value
        }
    }

    /// One page has nowhere to go.
    static func isOffered(count: Int) -> Bool { count > 1 }

    /// The page the slider's `value` stands for.
    static func page(_ value: Double, count: Int) -> Int {
        min(max(Int(value.rounded()), 0), max(count - 1, 0))
    }

    /// "Page 80 of 212".
    static func label(_ page: Int, count: Int) -> String { "Page \(page + 1) of \(count)" }

    /// One step of VoiceOver's swipe up or down: the page after those on
    /// screen, or the one before them; nil at either end.
    static func step(forward: Bool, from shown: ComicSpreads.Spread, count: Int) -> Int? {
        let page = forward ? shown.last + 1 : shown.first - 1
        return (0..<max(count, 0)).contains(page) ? page : nil
    }
}
