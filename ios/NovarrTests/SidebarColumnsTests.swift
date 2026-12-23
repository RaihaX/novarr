import SwiftUI
import Testing
@testable import Novarr

/// A reader takes the whole width, and the sidebar is as it was afterwards.
@Suite("The sidebar and a reader") @MainActor
struct SidebarColumnsTests {
    private final class Reader: OpenReader {
        let place = ReaderRoute(novelId: 2, chapterId: 5)
    }

    @Test func theSidebarIsAwayWhileReadingAndBackAsItWas() {
        var columns = SidebarColumns()
        #expect(columns.shown(reading: false) == .all)
        #expect(columns.shown(reading: true) == .detailOnly)
        columns.readerChanged()
        #expect(columns.shown(reading: false) == .all)
        // Put away by hand: it stays away after the reader too.
        columns.show(.detailOnly, reading: false)
        columns.readerChanged()
        #expect(columns.shown(reading: false) == .detailOnly)
    }

    @Test func broughtOutBesideAReaderItIsForThatReaderOnly() {
        var columns = SidebarColumns()
        columns.show(.detailOnly, reading: false)
        columns.show(.all, reading: true)
        #expect(columns.shown(reading: true) == .all)
        #expect(columns.shown(reading: false) == .detailOnly)
        columns.readerChanged()
        #expect(columns.shown(reading: true) == .detailOnly)
    }

    @Test func theReaderIsToldWhetherTheSidebarIsOut() {
        var columns = SidebarColumns()
        #expect(columns.isOut(reading: false) && !columns.isOut(reading: true))
        columns.show(.all, reading: true)
        #expect(columns.isOut(reading: true))
        columns.show(.doubleColumn, reading: true)
        #expect(columns.isOut(reading: true))
        columns.show(.detailOnly, reading: false)
        #expect(!columns.isOut(reading: false))
    }

    @Test func aSectionThatIsLeftKeepsItsScreens() {
        let stacks = ScreenStacks()
        // Nothing chosen yet: what is shown can be gone back in.
        #expect(stacks.takesChange(to: .library, shown: .library, sidebar: true))
        stacks.chosen = .library
        #expect(stacks.takesChange(to: .library, shown: .library, sidebar: true))
        // Another one is chosen: the one being left isn't emptied, before the screen has changed or after.
        stacks.chosen = .home
        #expect(!stacks.takesChange(to: .library, shown: .library, sidebar: true))
        #expect(!stacks.takesChange(to: .library, shown: .home, sidebar: true))
        #expect(stacks.takesChange(to: .home, shown: .home, sidebar: true))
        // Tabs: the Library is also what shows for Highlights there.
        #expect(stacks.takesChange(to: .library, shown: .highlights, sidebar: false))
    }

    @Test func aStackIsReadingFromTheReaderComingUpUntilItIsLeft() {
        let stack = ScreenStack()
        stack.path.append(ReaderRoute(novelId: 2, chapterId: 5))
        #expect(!stack.isReading)
        let first = Reader(), second = Reader()
        stack.opened(first)
        #expect(stack.isReading)
        // The layout swapped, or another section is showing: still open.
        stack.closed(first)
        #expect(stack.isReading)
        stack.opened(second)
        #expect(stack.isReading)
        stack.path.removeLast()
        #expect(!stack.isReading)
        stack.closed(second)
        #expect(!stack.isReading)
    }
}
