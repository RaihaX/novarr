import Foundation
import Testing
@testable import Novarr

/// The series screen's main button: "Read again", "Start reading" or
/// "Continue · <chapter>" (android ContinueButtonTest), and when "Jump to
/// where I am" is offered (android ChapterScrollTest).
@Suite("Continue button")
struct ContinueButtonTests {
    private typealias Action = ContinueButton.Action

    private func chapter(_ id: Int, number: Double?, label: String = "", read: Bool = false,
                         downloaded: Bool = true) -> ChapterListItem {
        ChapterListItem(id: id, chapter: number, book: 0, label: label, downloaded: downloaded, read: read,
                        readProgress: nil, note: false, state: nil, reason: nil, downloadedAt: nil, wordCount: nil)
    }

    private func chapter(_ id: Int, label: String = "", read: Bool = false, downloaded: Bool = true) -> ChapterListItem {
        chapter(id, number: Double(id), label: label, read: read, downloaded: downloaded)
    }

    private func action(_ finished: Bool, _ started: Bool, _ resume: Int?, _ chapters: [ChapterListItem],
                        unit: ChapterUnit = .chapter) -> Action? {
        ContinueButton.action(finished: finished, started: started, resumeChapterId: resume, chapters: chapters, unit: unit)
    }

    @Test func finishedReadsAgainFromTheFirstChapter() {
        let chapters = [chapter(1, read: true), chapter(2, read: true), chapter(3, read: true)]
        #expect(action(true, true, 3, chapters) == Action(label: "Read again", chapterId: 1, again: true))
    }

    @Test func readAgainSkipsChaptersNotOnTheServer() {
        #expect(action(true, true, 2, [chapter(1, read: true, downloaded: false), chapter(2, read: true)])?.chapterId == 2)
    }

    @Test func readAgainBeforeTheListLoadsUsesTheResumeChapter() {
        #expect(action(true, true, 9, []) == Action(label: "Read again", chapterId: 9, again: true))
        #expect(action(true, true, nil, []) == nil)
    }

    @Test func nothingReadStarts() {
        #expect(action(false, false, 1, [chapter(1), chapter(2)]) == Action(label: "Start reading", chapterId: 1))
    }

    @Test func continueNamesTheChapterAsTheListShowsIt() {
        let chapters = [chapter(1, label: "Chapter 1: Ashes", read: true), chapter(2, label: "Chapter 2: A Small Mercy")]
        #expect(action(false, true, 2, chapters) == Action(label: "Continue · Chapter 2: A Small Mercy", chapterId: 2))
    }

    @Test func continueWithoutALabelUsesTheChapterNumber() {
        #expect(action(false, true, 12, [chapter(11, read: true), chapter(12)])?.label == "Continue · Chapter 12")
        // A comic's untitled issue, with the app's default label or none.
        #expect(action(false, true, 4, [chapter(4, label: "Chapter 4")], unit: .issue)?.label == "Continue · Issue 4")
        #expect(action(false, true, 4, [chapter(4)], unit: .issue)?.label == "Continue · Issue 4")
    }

    @Test func continueInABookUsesTheSectionTitle() {
        let chapters = [chapter(1, number: nil, label: "Prologue", read: true), chapter(2, number: nil, label: "  The Harbour  ")]
        #expect(action(false, true, 2, chapters)?.label == "Continue · The Harbour")
    }

    @Test func continueBeforeTheListLoadsSaysContinueReading() {
        #expect(action(false, true, 7, []) == Action(label: "Continue reading", chapterId: 7))
    }

    @Test func nothingToOpen() {
        #expect(action(false, true, nil, [chapter(1)]) == nil)
        #expect(action(false, false, nil, []) == nil)
    }

    // MARK: Jump to where I am

    @Test func jumpGoesWhereContinueGoes() {
        #expect(ChapterJump.target(Action(label: "", chapterId: 5), searching: false) == 5)
        #expect(ChapterJump.target(Action(label: "", chapterId: 5), searching: true) == nil)
        #expect(ChapterJump.target(Action(label: "", chapterId: 1, again: true), searching: false) == nil)
        #expect(ChapterJump.target(nil, searching: false) == nil)
    }

    @Test func jumpIsOfferedOnlyWhenTheRowIsOffScreen() {
        func offered(_ target: Int?, _ rows: Set<Int>, header: Bool = false) -> Bool {
            ChapterJump.offered(target: target, onScreen: rows, headerShown: header)
        }
        #expect(offered(281, Set(0...9)))
        #expect(offered(3, Set(100...110)))
        #expect(!offered(281, Set(275...290)))
        #expect(!offered(281, [281]))
        // No chapter row on screen (highlights fill it): the row is off screen.
        #expect(offered(5, []))
        // The header (with Continue) is on screen: Continue opens it, nothing covers the button.
        #expect(!offered(281, [], header: true))
        #expect(!offered(281, Set(0...3), header: true))
        #expect(!offered(nil, Set(0...9)))
    }
}
