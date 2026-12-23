import Foundation
import Testing
@testable import Novarr

/// What the Listen tab's multi-select offers, and its messages.
@Suite("Audiobook selection")
struct AudiobookSelectionTests {
    private func book(_ id: Int, novel: Int? = nil, position: Int64 = 0, finished: Bool = false) -> AudiobookSummary {
        AudiobookSummary(id: id, novelId: novel, title: "Book \(id)",
                         progress: position > 0 || finished ? AudiobookProgress(positionMs: position, finished: finished) : nil)
    }

    // android AudiobookMarkTest.aSelectionOffersWhatAnyOfItTakes
    @Test func aSelectionOffersWhatAnyOfItTakes() {
        #expect(AudiobookSelection(chosen: [book(1), book(2, finished: true)]).marks == [.unread, .finished])
        #expect(AudiobookSelection(chosen: [book(1), book(2)]).marks == [.finished])
        #expect(AudiobookSelection(chosen: [book(1, position: 9, finished: true)]).marks == [.unread])
        #expect(AudiobookSelection(chosen: []).marks.isEmpty)
    }

    @Test func aMarkGoesOnlyToTheOnesItChanges() {
        let selection = AudiobookSelection(chosen: [book(1), book(2, position: 60_000), book(3, finished: true)])
        #expect(selection.targets(.unread).map(\.id) == [2, 3])
        #expect(selection.targets(.finished).map(\.id) == [1, 2])
        #expect(selection.title == "3 selected")
    }

    @Test func categoriesAndBookMarksNeedAMatchedBook() {
        let none = AudiobookSelection(chosen: [book(1), book(2)], listsOffered: true)
        #expect(!none.offersCategories && !none.offersBookMarks)
        // Two audiobooks of one book: the book once.
        let some = AudiobookSelection(chosen: [book(1, novel: 7), book(2, novel: 7), book(3, novel: 5), book(4)], listsOffered: true)
        #expect(some.books == [7, 5])
        #expect(some.offersCategories && some.offersBookMarks)
        // A server without categories.
        #expect(!AudiobookSelection(chosen: [book(1, novel: 7)]).offersCategories)
    }

    @Test func theOnesWithoutABookAreSaidToBeLeftOut() {
        #expect(AudiobookSelection(chosen: [book(1, novel: 7)]).skippedNote == nil)
        #expect(AudiobookSelection(chosen: [book(1, novel: 7), book(2)]).skippedNote
                == "1 audiobook has no matching book, so it was left out.")
        #expect(AudiobookSelection(chosen: [book(1, novel: 7), book(2), book(3)]).skippedNote
                == "2 audiobooks have no matching book, so they were left out.")
    }

    @Test func matchingIsForTheOwnerAndOneWithoutABook() {
        #expect(AudiobookSelection(chosen: [book(1)], isOwner: true).toMatch?.id == 1)
        #expect(AudiobookSelection(chosen: [book(1)]).toMatch == nil)
        #expect(AudiobookSelection(chosen: [book(1, novel: 7)], isOwner: true).toMatch == nil)
        #expect(AudiobookSelection(chosen: [book(1), book(2)], isOwner: true).toMatch == nil)
    }

    @Test func messagesCountTheAudiobooks() {
        #expect(BulkActions.audiobookDownloadMessage(1) == "Downloading 1 audiobook.")
        #expect(BulkActions.audiobookDownloadMessage(3) == "Downloading 3 audiobooks.")
        #expect(BulkActions.audiobookRemovalMessage(1) == "Removed 1 downloaded audiobook.")
        #expect(BulkActions.audiobookRemovalMessage(2) == "Removed 2 downloaded audiobooks.")
    }

    @Test func severalMarksShareOneNotice() throws {
        let notices = (1...3).map { MarkNotice(audiobookId: $0, mark: .finished, previous: AudiobookState()) }
        let together = try #require(MarkNotice.together(notices))
        #expect(together.message == "Marked 3 audiobooks as finished")
        #expect(([together] + together.others).map(\.audiobookId) == [1, 2, 3])
        #expect(MarkNotice.together([notices[0]])?.message == "Marked as finished")
        #expect(MarkNotice.together([]) == nil)
    }
}
