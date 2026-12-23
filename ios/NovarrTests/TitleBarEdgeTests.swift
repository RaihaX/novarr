import SwiftUI
import Testing
@testable import Novarr

/// Pages starts its text below the title bar, measured once for each size of the reader.
@Suite("Room under the title bar")
struct TitleBarEdgeTests {
    private let closed = TitleBarEdge.Place(width: 466, height: 678)
    private let open = TitleBarEdge.Place(width: 951, height: 669)

    private func settled(_ edge: CGFloat, _ place: TitleBarEdge.Place) -> TitleBarEdge {
        var bar = TitleBarEdge()
        bar.saw(.init(place: place, edge: edge))
        bar.settle(.init(place: place, edge: edge))
        return bar
    }

    @Test func theLargerOfTheTwoWins() {
        #expect(TitleBarEdge.topRoom(usual: 68, edge: 82) == 82)
        #expect(TitleBarEdge.topRoom(usual: 116, edge: 122) == 122)
        #expect(TitleBarEdge.topRoom(usual: 116, edge: 98) == 116)
        #expect(TitleBarEdge.topRoom(usual: 68, edge: TitleBarEdge.none.edge) == 68)
        #expect(TitleBarEdge.none.isSettled)
    }

    @Test func onlyAReadingThatStaysCounts() {
        var bar = TitleBarEdge()
        #expect(!bar.isSettled)
        let passing = TitleBarEdge.Reading(place: closed, edge: 174)
        bar.saw(passing)
        #expect(!bar.isSettled)
        bar.saw(.init(place: closed, edge: 82))
        bar.settle(passing) // too late: it has changed since
        #expect(!bar.isSettled && bar.edge == 0)
        bar.settle(.init(place: closed, edge: 82))
        #expect(bar.isSettled && bar.edge == 82)
    }

    @Test func theControlsComingAndGoingChangeNothing() {
        var bar = settled(82, closed)
        let before = bar
        bar.saw(.init(place: closed, edge: 0))
        #expect(bar == before && bar.isSettled)
        bar.saw(.init(place: closed, edge: 90))
        #expect(bar == before)
    }

    @Test func anotherSizeIsMeasuredAgain() {
        var bar = settled(82, closed)
        bar.saw(.init(place: open, edge: 60))
        // The last edge until then, and no layout yet.
        #expect(!bar.isSettled && bar.edge == 82)
        bar.settle(.init(place: open, edge: 60))
        #expect(bar.isSettled && bar.edge == 60)
        // The sidebar coming out is another size too.
        var beside = open
        beside.sidebar = 320
        bar.saw(.init(place: beside, edge: 60))
        #expect(!bar.isSettled)
        // And back before it settled: known already.
        bar.saw(.init(place: open, edge: 0))
        #expect(bar.isSettled && bar.edge == 60)
    }
}
