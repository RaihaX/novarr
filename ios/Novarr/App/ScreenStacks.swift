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
        didSet { if path != oldValue { readers = [] } }
    }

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

/// Every section's stack, made as it is first shown. Another server or
/// account starts with none: its screens are not the last one's.
@MainActor
final class ScreenStacks {
    private var stacks: [RootView.Tab: ScreenStack] = [:]
    private var session: String?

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
