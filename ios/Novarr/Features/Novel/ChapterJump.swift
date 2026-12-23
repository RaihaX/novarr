import SwiftUI

/// "Jump to where I am" in a long chapter list: when it is offered
/// (android domain/ChapterScroll.kt, `offersJump`).
enum ChapterJump {
    static let title = "Jump to where I am"

    /// The chapter to jump to: the one Continue opens. None for a finished
    /// series ("Read again") or while searching.
    static func target(_ action: ContinueButton.Action?, searching: Bool) -> Int? {
        guard let action, !action.again, !searching else { return nil }
        return action.chapterId
    }

    /// Offered when the reader has a place in the list (`target`) and its row
    /// is not one of those on screen. Not while the page's header is on
    /// screen: its Continue button opens that chapter, and the control would
    /// sit on top of it.
    static func offered(target: Int?, onScreen: Set<Int>, headerShown: Bool) -> Bool {
        guard let target, !headerShown else { return false }
        return !onScreen.contains(target)
    }
}

/// Which of the series screen's rows are on screen. Only the jump control
/// reads it, so scrolling redraws that and not the list.
@MainActor
@Observable
final class NovelRowsOnScreen {
    enum HeaderPart { case title, primary, downloads }

    private(set) var chapters: Set<Int> = []
    private(set) var header: Set<HeaderPart> = []

    func chapter(_ id: Int, shown: Bool) {
        if shown { chapters.insert(id) } else { chapters.remove(id) }
    }

    func header(_ part: HeaderPart, shown: Bool) {
        if shown { header.insert(part) } else { header.remove(part) }
    }
}

extension View {
    /// Notes the row as on screen while it is.
    func onScreen(_ change: @escaping (Bool) -> Void) -> some View {
        onAppear { change(true) }.onDisappear { change(false) }
    }
}

struct JumpToPlaceButton: View {
    let target: Int?
    let rows: NovelRowsOnScreen
    let jump: (Int) -> Void

    var body: some View {
        let offered = ChapterJump.offered(target: target, onScreen: rows.chapters, headerShown: !rows.header.isEmpty)
        Group {
            if offered, let target {
                Button { jump(target) } label: {
                    Label(ChapterJump.title, systemImage: "location")
                        .font(.ui(.callout, .semibold))
                        .padding(.horizontal, 18)
                        .frame(minHeight: 48)
                        .foregroundStyle(Color.onAccent)
                        .background(Color.brandAccent, in: Capsule())
                        .shadow(color: .black.opacity(0.2), radius: 6, y: 3)
                }
                .buttonStyle(.plain)
                .transition(.opacity)
            }
        }
        .animation(.easeOut(duration: 0.2), value: offered)
    }
}
