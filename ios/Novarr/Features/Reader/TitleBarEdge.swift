import SwiftUI

/// How far down the title bar reaches over the reader, so Pages can start its
/// text below it. Bars differ by device and system version, so it is measured,
/// once for each size of the reader: showing and hiding the controls moves
/// the bar, and must not lay the pages out again.
struct TitleBarEdge: Equatable, Sendable {
    /// What the bar is measured for: the whole reader, and what the sidebar covers of it.
    struct Place: Equatable, Sendable {
        var width: CGFloat
        var height: CGFloat
        var sidebar: CGFloat = 0
    }

    struct Reading: Equatable, Sendable {
        var place: Place
        var edge: CGFloat
    }

    /// On its way in a bar passes through other heights: a reading counts once it has stayed this long.
    static let settling: Duration = .milliseconds(120)

    /// The settled edge. While another size is being measured, still the last one's.
    private(set) var edge: CGFloat = 0
    /// Seen, but not settled yet.
    private(set) var pending: Reading?
    private var place: Place?

    /// The edge is known for the reader's size now: the pages can be laid out.
    var isSettled: Bool { place != nil && pending == nil }

    /// No title bar: nothing to wait for.
    static let none = TitleBarEdge(place: Place(width: 0, height: 0))

    init() {}
    private init(place: Place) { self.place = place }

    mutating func saw(_ reading: Reading) {
        if reading.place == place {
            // Measured already; back at this size before another one settled.
            pending = nil
        } else {
            pending = reading
        }
    }

    /// `reading` has stayed as it is for `settling`.
    mutating func settle(_ reading: Reading) {
        guard reading == pending else { return }
        edge = reading.edge
        place = reading.place
        pending = nil
    }

    /// The room above the text: below the bar, and never less than `usual`.
    static func topRoom(usual: CGFloat, edge: CGFloat) -> CGFloat { max(usual, edge) }
}
