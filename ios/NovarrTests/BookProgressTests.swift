import Foundation
import Testing
@testable import Novarr

/// How far through the whole book, for the status line's right-hand figure
/// (android BookProgressTest.kt, case for case), and what the status row says.
@Suite("Book progress")
struct BookProgressTests {
    private func chapter(_ id: Int, words: Int? = nil, pages: Int? = nil) -> ChapterListItem {
        ChapterListItem(id: id, chapter: Double(id), book: 0, label: "Chapter \(id)", downloaded: true,
                        read: false, readProgress: nil, note: false, state: nil, reason: nil,
                        downloadedAt: nil, wordCount: words, pageCount: pages)
    }

    private var fourEqual: [ChapterListItem] { (1...4).map { chapter($0, words: 1_000) } }

    private func approx(_ a: Double, _ b: Double) -> Bool { abs(a - b) < 1e-9 }

    @Test func noListOrUnknownChapterGivesNothing() {
        #expect(BookProgress.percent([], currentId: 1, fractionInChapter: 0.5) == nil)
        #expect(BookProgress.percent(fourEqual, currentId: 99, fractionInChapter: 0.5) == nil)
        #expect(BookProgress.span([], currentId: 1) == nil)
    }

    @Test func chaptersBeforePlusTheFractionOfThisOne() {
        #expect(BookProgress.percent(fourEqual, currentId: 1, fractionInChapter: 0) == 0)
        #expect(BookProgress.percent(fourEqual, currentId: 1, fractionInChapter: 0.5) == 12) // 12.5 rounds down
        #expect(BookProgress.percent(fourEqual, currentId: 2, fractionInChapter: 0) == 25)
        #expect(BookProgress.percent(fourEqual, currentId: 3, fractionInChapter: 0.5) == 62)
        #expect(BookProgress.percent(fourEqual, currentId: 4, fractionInChapter: 0) == 75)
    }

    @Test func wordCountsWeighTheChapters() {
        let chapters = [chapter(1, words: 1_000), chapter(2, words: 3_000), chapter(3, words: 6_000)]
        #expect(BookProgress.percent(chapters, currentId: 2, fractionInChapter: 0) == 10)
        #expect(BookProgress.percent(chapters, currentId: 2, fractionInChapter: 0.5) == 25)
        #expect(BookProgress.percent(chapters, currentId: 3, fractionInChapter: 0) == 40)
        #expect(BookProgress.percent(chapters, currentId: 3, fractionInChapter: 0.5) == 70)
    }

    @Test func missingCountsTakeTheAverageOfTheKnownOnes() throws {
        // Known: 1000 and 3000, average 2000; chapters 3 and 4 count 2000 each (total 8000).
        let chapters = [chapter(1, words: 1_000), chapter(2, words: 3_000), chapter(3), chapter(4, words: 0)]
        #expect(BookProgress.percent(chapters, currentId: 3, fractionInChapter: 0) == 50)
        #expect(BookProgress.percent(chapters, currentId: 4, fractionInChapter: 0) == 75)
        let span = try #require(BookProgress.span(chapters, currentId: 3))
        #expect(approx(span.before, 4_000))
        #expect(approx(span.size, 2_000))
        #expect(approx(span.total, 8_000))
    }

    @Test func noCountsAtAllCountsChaptersTheSame() {
        let chapters = (1...5).map { chapter($0) }
        #expect(BookProgress.percent(chapters, currentId: 3, fractionInChapter: 0) == 40)
        #expect(BookProgress.percent(chapters, currentId: 3, fractionInChapter: 0.5) == 50)
    }

    @Test func hundredOnlyAtTheEndOfTheLastChapter() {
        #expect(BookProgress.percent(fourEqual, currentId: 4, fractionInChapter: 1) == 100)
        #expect(BookProgress.percent(fourEqual, currentId: 4, fractionInChapter: 0.999) == 99)
        // The end of an earlier chapter is where the next one starts, never 100.
        #expect(BookProgress.percent(fourEqual, currentId: 2, fractionInChapter: 1) == 50)
        // A tiny last chapter: its start is still below 100.
        let tinyLast = [chapter(1, words: 1_000_000), chapter(2, words: 1)]
        #expect(BookProgress.percent(tinyLast, currentId: 2, fractionInChapter: 0) == 99)
        #expect(BookProgress.percent(tinyLast, currentId: 2, fractionInChapter: 1) == 100)
    }

    @Test func singleChapterBookIsTheChapterFraction() {
        let one = [chapter(7)]
        #expect(BookProgress.percent(one, currentId: 7, fractionInChapter: 0) == 0)
        #expect(BookProgress.percent(one, currentId: 7, fractionInChapter: 0.37) == 37)
        #expect(BookProgress.percent(one, currentId: 7, fractionInChapter: 1) == 100)
    }

    @Test func fractionIsClampedAndNeverNaN() throws {
        #expect(BookProgress.percent(fourEqual, currentId: 1, fractionInChapter: -1) == 0)
        #expect(BookProgress.percent(fourEqual, currentId: 1, fractionInChapter: .nan) == 0)
        #expect(BookProgress.percent(fourEqual, currentId: 4, fractionInChapter: 5) == 100)
        for step in 0...100 {
            for c in fourEqual {
                let value = try #require(BookProgress.percent(fourEqual, currentId: c.id,
                                                              fractionInChapter: Double(step) / 100))
                #expect((0...100).contains(value), "\(step) \(c.id) -> \(value)")
            }
        }
    }

    @Test func wholePercentsDoNotFloorDownThroughRoundingError() {
        let hundred = (1...100).map { chapter($0, words: 1) }
        for id in 1...100 {
            #expect(BookProgress.percent(hundred, currentId: id, fractionInChapter: 0) == id - 1)
        }
        // 0.37 of a single chapter is 37, not 36.
        #expect(BookProgress.percent([chapter(1, words: 3)], currentId: 1, fractionInChapter: 0.37) == 37)
    }

    @Test func pagesCanSizeTheChapters() throws {
        let chapters = [chapter(1, pages: 10), chapter(2, pages: 30)]
        let span = try #require(BookProgress.span(chapters, currentId: 2) { $0.pageCount })
        #expect(BookProgress.percent(span, fractionInChapter: 0) == 25)
    }

    @Test func pageFractionIsThePagesBeforeTheOneShown() {
        #expect(approx(BookProgress.pageFraction(index: 0, pageCount: 4, lastChapter: false), 0))
        #expect(approx(BookProgress.pageFraction(index: 2, pageCount: 4, lastChapter: false), 0.5))
        #expect(approx(BookProgress.pageFraction(index: 3, pageCount: 4, lastChapter: false), 0.75))
        // The last page of the last chapter is the whole chapter.
        #expect(approx(BookProgress.pageFraction(index: 3, pageCount: 4, lastChapter: true), 1))
        #expect(approx(BookProgress.pageFraction(index: 2, pageCount: 4, lastChapter: true), 0.5))
        // The end page past the text counts as the last page.
        #expect(approx(BookProgress.pageFraction(index: 4, pageCount: 4, lastChapter: false), 0.75))
        #expect(approx(BookProgress.pageFraction(index: 4, pageCount: 4, lastChapter: true), 1))
        #expect(approx(BookProgress.pageFraction(index: 0, pageCount: 0, lastChapter: true), 0))
    }

    @Test func lastPageOfTheLastChapterReachesHundred() throws {
        let last = try #require(BookProgress.span(fourEqual, currentId: 4))
        #expect(BookProgress.percent(last, fractionInChapter:
            BookProgress.pageFraction(index: 2, pageCount: 4, lastChapter: last.last)) == 87)
        #expect(BookProgress.percent(last, fractionInChapter:
            BookProgress.pageFraction(index: 3, pageCount: 4, lastChapter: last.last)) == 100)
        // The last page of an earlier chapter stays below where the next one starts.
        let second = try #require(BookProgress.span(fourEqual, currentId: 2))
        #expect(BookProgress.percent(second, fractionInChapter:
            BookProgress.pageFraction(index: 3, pageCount: 4, lastChapter: second.last)) == 43)
    }

    // MARK: The status row's text

    @Test func pageModeShowsThePageCountAndTheBookUpToThePageShown() {
        let span = BookProgress.span(fourEqual, currentId: 3)
        // Page 3 of 8 (index 2) of chapter 3: 50% + 2/8 of 25%.
        #expect(ReaderStatusText.paged(page: 2, pageCount: 8, span: span)
                == ReaderStatusText(middle: "3 / 8", book: "56%"))
        // The end page past the text reads as the last page.
        #expect(ReaderStatusText.paged(page: 8, pageCount: 8, span: span)
                == ReaderStatusText(middle: "8 / 8", book: "71%"))
        // The book's last page of its last chapter is 100%.
        #expect(ReaderStatusText.paged(page: 7, pageCount: 8, span: BookProgress.span(fourEqual, currentId: 4))
                == ReaderStatusText(middle: "8 / 8", book: "100%"))
        // No chapter list: the counter alone.
        #expect(ReaderStatusText.paged(page: 0, pageCount: 8, span: nil) == ReaderStatusText(middle: "1 / 8", book: nil))
    }

    @Test func scrollModeShowsTheChapterPercentageTheReaderShows() {
        let span = BookProgress.span(fourEqual, currentId: 2)
        #expect(ReaderStatusText.scrolled(shownProgress: 42, hasText: true, span: span)
                == ReaderStatusText(middle: "42%", book: "35%"))
        #expect(ReaderStatusText.scrolled(shownProgress: 42, hasText: true, span: nil)
                == ReaderStatusText(middle: "42%", book: nil))
        // A chapter not downloaded yet: no place in it, the book's figure still shows.
        #expect(ReaderStatusText.scrolled(shownProgress: 0, hasText: false, span: span)
                == ReaderStatusText(middle: nil, book: "25%"))
    }
}

/// The place between the bottom bar's buttons: whole, and never at the cost of a button.
@Suite("Reader bottom bar: the position")
struct ReaderPositionTextTests {
    @Test func oneLineOrTwo() {
        #expect(ReaderPositionText.lines(number: 12, count: 323, percent: 45, stacked: false) == ["Chapter 12 of 323 · 45%"])
        #expect(ReaderPositionText.lines(number: 12, count: 323, percent: 45, stacked: true) == ["Chapter 12", "of 323 · 45%"])
        // The chapter count isn't known (yet).
        #expect(ReaderPositionText.lines(number: nil, count: nil, percent: 45, stacked: true) == ["45%"])
    }

    @Test func itFitsBesideTheButtons() {
        // A phone upright, then on its side.
        #expect(ReaderPositionText.fit(readerWidth: 440, scale: 1) == .init(stacked: true, width: 90))
        #expect(ReaderPositionText.fit(readerWidth: 390, scale: 1.3) == .init(stacked: true, width: 88))
        #expect(ReaderPositionText.fit(readerWidth: 844, scale: 1) == .init(stacked: false, width: 168))
        // No room: the buttons stay.
        #expect(ReaderPositionText.fit(readerWidth: 320, scale: 1) == nil)
        #expect(ReaderPositionText.fit(readerWidth: 0, scale: 1) == nil)
    }
}
