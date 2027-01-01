import SwiftUI

/// A reader on screen, as `ScreenStack` remembers it.
@MainActor
protocol OpenReader: AnyObject {
    /// Where it is now, as a route that opens a new reader right there.
    var place: ReaderRoute { get }
}

/// One section's navigation: the screens pushed on it and, when a reader is
/// on top, where that reader is.
///
/// Kept outside the tab bar and the sidebar, which swap when the window's
/// width changes (a Plus or Max iPhone turned round, an iPad window
/// resized), as do the sidebar's sections when another is chosen. The views
/// are made again then, from the path; and the reader's route in it still
/// says the chapter that was opened first, not the one read since. (It
/// can't be brought up to date there: a changed route is another screen to
/// a navigation stack, so it would close the reader and open a new one at
/// every chapter.)
@MainActor
@Observable
final class ScreenStack {
    var path = NavigationPath() {
        // Something was pushed, or the reader was left: opening the same
        // chapter again later starts afresh.
        didSet {
            guard path != oldValue else { return }
            readers = []
            isReading = false
        }
    }

    /// A reader is on top, on screen or not (another section or the other
    /// layout may be showing): from when it comes up until it is left.
    private(set) var isReading = false

    /// The reader on top. A reader never pushes a screen, so there is one at
    /// most, but for the moment one takes another's place.
    var reader: (any OpenReader)? { readers.last }

    /// Those on screen, in the order they came up; the last one to go stays
    /// until another comes up, which starts where it was.
    @ObservationIgnored private var readers: [any OpenReader] = []
    /// The last one has gone.
    @ObservationIgnored private var isEmpty = false

    func opened(_ reader: any OpenReader) {
        if isEmpty { readers = [] }
        isEmpty = false
        if !isReading { isReading = true }
        readers.removeAll { $0 === reader }
        readers.append(reader)
    }

    /// `reader` went away. Not always the older one: turning a phone round,
    /// SwiftUI can put up two and take the second away again at once.
    func closed(_ reader: any OpenReader) {
        guard readers.contains(where: { $0 === reader }) else { return }
        if readers.count > 1 {
            readers.removeAll { $0 === reader }
        } else {
            isEmpty = true
        }
    }

    /// Whether another reader is up in `reader`'s place, asked as that goes
    /// away. When the change is animated the old one goes only after the new
    /// one appeared, and must leave what that has set up for the whole app
    /// (the screen kept awake, the window's light or dark style) as it is.
    func hasReplaced(_ reader: any OpenReader) -> Bool {
        readers.contains { $0 !== reader }
    }

    /// Where a reader made for `route` starts: where the one it replaces was, if there was one.
    func current(_ route: ReaderRoute) -> ReaderRoute {
        guard let place = reader?.place, place.novelId == route.novelId else { return route }
        return place
    }
}

/// Whether the sidebar is out. A reader gets the whole width: the sidebar goes
/// away as one opens and is back as it was when it is left. Brought out beside
/// a reader with the system's button, it stays for that reader only.
struct SidebarColumns: Equatable {
    private var chosen = NavigationSplitViewVisibility.all
    private var besideReader = NavigationSplitViewVisibility.detailOnly
    /// The sidebar kept as it is while the section picked in it comes on screen.
    private var held: NavigationSplitViewVisibility?

    func shown(reading: Bool) -> NavigationSplitViewVisibility { held ?? (reading ? besideReader : chosen) }

    func isOut(reading: Bool) -> Bool { shown(reading: reading) != .detailOnly }

    mutating func show(_ columns: NavigationSplitViewVisibility, reading: Bool) {
        held = nil
        if reading { besideReader = columns } else { chosen = columns }
    }

    /// Another reader or section: a reader starts with the whole width.
    mutating func readerChanged() { besideReader = .detailOnly }

    /// A section is picked in a sidebar brought out beside a reader, and the
    /// sidebar is otherwise kept away: it stays out until `settle()`. Closed in
    /// the same update that puts the new section on screen, the section's
    /// search field came up empty and dead (iPadOS 27).
    mutating func hold(reading: Bool) {
        let now = shown(reading: reading)
        if reading, now != chosen { held = now }
    }

    /// The picked section is on screen: the sidebar goes back to how it was left.
    mutating func settle() { held = nil }

    var isHeld: Bool { held != nil }

    /// Milliseconds the sidebar is held: long enough for the section to be drawn.
    static let settleDelay = 50
}

/// Every section's stack, made as it is first shown. Another server or
/// account starts with none: its screens are not the last one's.
@MainActor
final class ScreenStacks {
    private var stacks: [RootView.Tab: ScreenStack] = [:]
    private var session: String?
    /// The section chosen in the sidebar, at once as it is chosen.
    var chosen: RootView.Tab?

    /// Whether what SwiftUI makes of a section's stack is taken. When another
    /// section is chosen in the sidebar it empties the stack of the one being
    /// left, an open reader with it. That isn't the reader's doing (only the
    /// section on screen can go back or open anything), so it stays as it was
    /// left. `shown`: the section on screen, which may not know of the choice yet.
    func takesChange(to tab: RootView.Tab, shown: RootView.Tab, sidebar: Bool) -> Bool {
        !sidebar || (shown == tab && (chosen ?? shown) == tab)
    }

    func stack(_ tab: RootView.Tab, session: String) -> ScreenStack {
        if self.session != session {
            stacks = [:]
            self.session = session
        }
        if let stack = stacks[tab] { return stack }
        let stack = ScreenStack()
        stacks[tab] = stack
        return stack
    }
}
