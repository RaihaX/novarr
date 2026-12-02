import Foundation
import Testing
@testable import Novarr

/// The reader's chapter list: when the Chapters button shows, where the
/// sheet opens, read marks made here, and what the search finds
/// (android ChapterListTest.kt).
@Suite("Chapter list")
struct ChapterListTests {
    private func chapter(_ id: Int, number: Double? = nil, label: String? = nil, read: Bool = false,
                         progress: Int? = nil) -> ChapterListItem {
        ChapterListItem(id: id, chapter: number, book: 0, label: label ?? "Chapter \(id)", downloaded: true,
                        read: read, readProgress: progress, note: false, state: nil, reason: nil,
                        downloadedAt: nil, wordCount: nil)
    }

    private func book(_ count: Int) -> [ChapterListItem] {
        (1...count).map { chapter(1000 + $0, number: Double($0), label: "Chapter \($0)") }
    }

    @Test func offeredWhenAChapterHasNeighbours() {
        #expect(ChapterList.offered(hasNeighbours: true, listSize: nil))
        // The neighbours win over a list that hasn't caught up yet.
        #expect(ChapterList.offered(hasNeighbours: true, listSize: 1))
    }

    @Test func singleChapterBookOffersNoList() {
        // An ePub read as one chapter: no neighbours, no list loaded yet.
        #expect(!ChapterList.offered(hasNeighbours: false, listSize: nil))
        #expect(!ChapterList.offered(hasNeighbours: false, listSize: 0))
        #expect(!ChapterList.offered(hasNeighbours: false, listSize: 1))
    }

    @Test func aLoadedListOfSeveralOffersItWithoutNeighbours() {
        #expect(ChapterList.offered(hasNeighbours: false, listSize: 2))
    }

    @Test func theSheetCentresOnTheChapterBeingRead() {
        let list = book(3000)
        #expect(ChapterList.centreIndex(current: 1501, in: list) == 500)
        #expect(ChapterList.centreIndex(current: 1001, in: list) == 0)
        #expect(ChapterList.centreIndex(current: 4000, in: list) == 2999)
    }

    @Test func currentOutsideTheListStartsAtTheTop() {
        // Nothing to scroll to: the list opens at its top.
        #expect(ChapterList.centreIndex(current: 7, in: book(100)) == nil)
        #expect(ChapterList.centreIndex(current: 1001, in: []) == nil)
    }

    @Test func chaptersFinishedHereShowRead() {
        let list = [chapter(1, read: true, progress: 100), chapter(2, progress: 40), chapter(3)]
        let shown = ChapterList.withReadHere(list, readHere: [2])
        #expect(shown[1].read)
        #expect(shown[1].readProgress == 100)
        #expect(!shown[2].read)
        #expect(shown[0] == list[0])
        // Already read on the server: left as it is.
        #expect(ChapterList.withReadHere(list, readHere: [1]) == list)
    }

    @Test func nothingFinishedHereKeepsTheList() {
        let list = [chapter(1)]
        #expect(ChapterList.withReadHere(list, readHere: []) == list)
    }

    @Test func searchFindsAChapterByItsNumber() {
        let list = book(323)
        // "12" is Chapter 12 by number, plus every label containing 12 (112, 120…).
        let found = ChapterList.matching(list, query: "12")
        #expect(found.first?.id == 1012)
        #expect(found.contains { $0.id == 1112 })
        #expect(found.allSatisfy { $0.chapter == 12 || $0.label.contains("12") })
        // A number whose label doesn't say it (a titled chapter) is still found.
        let titled = [chapter(1, number: 1, label: "Prologue"), chapter(2, number: 2, label: "The Storm")]
        #expect(ChapterList.matching(titled, query: " 2 ").map(\.id) == [2])
    }

    @Test func searchMatchesTheTitleWhateverItsCase() {
        let list = [chapter(1, label: "Prologue"), chapter(2, label: "Café Nights"), chapter(3, label: "The End")]
        #expect(ChapterList.matching(list, query: "cafe").map(\.id) == [2])
        #expect(ChapterList.matching(list, query: "THE").map(\.id) == [3])
        #expect(ChapterList.matching(list, query: "nothing like it").isEmpty)
    }

    @Test func anEmptySearchShowsEveryChapter() {
        let list = book(5)
        #expect(ChapterList.matching(list, query: "") == list)
        #expect(ChapterList.matching(list, query: "   ") == list)
    }
}
