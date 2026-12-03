import Foundation
import Testing
@testable import Novarr

/// 1.19: comics (medium "comic"), a page medium like manga (android
/// ComicsTest.kt; its shelf and request cases belong to the Library and
/// Requests suites).
@Suite("Comics")
struct ComicsTests {
    private func summary(_ id: Int, medium: String) throws -> NovelSummary {
        try Fixture.decode(NovelSummary.self, json: #"{"id": \#(id), "name": "N\#(id)", "medium": "\#(medium)"}"#)
    }

    // MARK: The medium

    @Test func comicIsAPageMediumLikeManga() throws {
        let comic = try summary(1, medium: "comic")
        #expect(comic.isComic)
        #expect(comic.isPaged)
        #expect(!comic.isManga)
        #expect(!comic.isBook)
        #expect(try summary(2, medium: "manga").isPaged)
        #expect(try summary(3, medium: "Comic").isPaged)
        #expect(try !summary(4, medium: "novel").isPaged)
        #expect(try !summary(5, medium: "book").isPaged)
        #expect(try !summary(6, medium: "").isPaged)
        #expect(Medium.isPaged("comic"))
        #expect(!Medium.isPaged(nil))
    }

    @Test func mediumLabels() {
        #expect(Medium.label("comic") == "Comic")
        #expect(Medium.label("manga") == "Manga")
        #expect(Medium.label("book") == "Book")
        #expect(Medium.label("novel") == "Web novel")
        #expect(Medium.label(nil) == "Web novel")
    }

    @Test func comicsParseFromTheLibraryListing() throws {
        let novels = try Fixture.decode(NovelsEnvelope.self, json: """
        {"novels":[{"id":7,"name":"Saga","medium":"comic","origin_country":"EN","chapters_total":54},{"id":8,"name":"Berserk","medium":"manga"}]}
        """).novels
        #expect(novels[0].medium == "comic")
        #expect(novels[0].isComic)
        #expect(novels[0].chaptersTotal == 54)
        #expect(novels[1].isManga)
    }

    @Test func metaSaysWhetherTheServerKnowsComics() throws {
        #expect(try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1,"comics":true}"#).comics)
        #expect(try !Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1}"#).comics)
    }

    // MARK: Where a chapter opens and how it downloads

    @MainActor
    @Test func pageMediumsOpenInThePageReaderAndBooksInTheTextReader() throws {
        for (medium, paged) in [("comic", true), ("manga", true), ("book", false), ("novel", false)] {
            let model = NovelModel(route: NovelRoute(id: 1, summary: try summary(1, medium: medium)))
            #expect(model.readerRoute(chapterId: 5).manga == paged, "\(medium)")
            #expect(model.isPaged == paged, "\(medium)")
            #expect(model.isBook == (medium == "book"), "\(medium)")
        }
    }

    // MARK: The reader's direction

    private func pages(_ mode: String?) throws -> MangaPages {
        let extra = mode.map { #","reading_mode":"\#($0)""# } ?? ""
        return try Fixture.decode(MangaPages.self, json: """
        {"chapter":{"id":1,"novel_id":7,"label":"Issue 1","number":1,"page_count":1,"read":false,"progress":null},
         "pages":[{"page":1,"url":"https://example.test/u1","width":800,"height":1200}],"prev":null,"next":null\(extra)}
        """)
    }

    @Test func comicsReadLeftToRightUnlessTheServerSaysOtherwise() throws {
        // No reading_mode (or "ltr"): left to right.
        #expect(MangaReadingMode(raw: try pages(nil).readingMode) == .leftToRight)
        #expect(MangaReadingMode(raw: try pages("ltr").readingMode) == .leftToRight)
        // A comic file that says it is manga, or the reader's choice on the web: right to left.
        #expect(MangaReadingMode(raw: try pages("rtl").readingMode) == .rightToLeft)
        // This device's Pages / Scroll choice applies to comics as to manga.
        #expect(MangaModeOverride.scroll.resolve(.leftToRight) == .vertical)
        #expect(MangaModeOverride.pages.resolve(.rightToLeft) == .rightToLeft)
    }

    @Test func theTextEndpointsRefusalOpensThePageReader() async {
        func client(_ body: String, status: Int = 422) -> APIClient {
            StubURLProtocol.client { _, _ in (status, Data(body.utf8)) }
        }
        await #expect(throws: APIError.mangaChapter) {
            _ = try await client(#"{"message":"This chapter is page images.","medium":"comic","pages":true}"#).chapter(id: 1)
        }
        await #expect(throws: APIError.mangaChapter) {
            _ = try await client(#"{"message":"This chapter is page images.","medium":"manga","pages":true}"#).chapter(id: 1)
        }
        // An older server's manga refusal had no `pages`.
        await #expect(throws: APIError.mangaChapter) {
            _ = try await client(#"{"medium":"manga"}"#).chapter(id: 1)
        }
        await #expect(throws: APIError.http(status: 422, message: "nope")) {
            _ = try await client(#"{"message":"nope"}"#).chapter(id: 1)
        }
        await #expect(throws: APIError.http(status: 404, message: nil)) {
            _ = try await client(#"{"medium":"comic","pages":true}"#, status: 404).chapter(id: 1)
        }
    }
}

/// The parts of the shared resume rule iOS lacked (android ResumeRuleTest).
@Suite("Resume rule: started")
struct ResumeRuleStartedTests {
    private func list(_ n: Int, read: Int = 0, progress: [Int: Int] = [:]) -> [ChapterListItem] {
        (1...n).map { i in
            ChapterListItem(id: 100 + i, chapter: Double(i), book: 0, label: "Chapter \(i)", downloaded: true,
                            read: i <= read, readProgress: progress[i] ?? (i <= read ? 100 : nil), note: false,
                            state: nil, reason: nil, downloadedAt: nil, wordCount: nil)
        }
    }

    private func write(_ kind: PendingWrite.Kind, at seconds: TimeInterval) -> PendingWrite {
        PendingWrite(id: UUID(), kind: kind, recordedAt: Date(timeIntervalSince1970: 1_800_000_000 + seconds), novelId: 1)
    }

    @Test func highlightsAreNotReading() throws {
        let draft = try #require(HighlightDraft(chapterId: 109, excerpt: "a passage", note: nil))
        let pending = [write(.highlight(draft), at: 9)]
        #expect(ResumeRule.resolve(chapters: list(10, read: 4), serverId: 105, pending: pending) == 105)
    }

    @Test func startedCountsPartReadAndUnsentReading() {
        #expect(!ResumeRule.hasStarted(chapters: list(10), serverReadCount: 0, pending: []))
        #expect(ResumeRule.hasStarted(chapters: list(10), serverReadCount: 2, pending: []))
        // Part-read on the server (unread, 40 %): the server counts no chapter read.
        #expect(ResumeRule.hasStarted(chapters: list(10, progress: [1: 40]), serverReadCount: 0, pending: []))
        // Read in this app, not sent yet.
        #expect(ResumeRule.hasStarted(chapters: list(10), serverReadCount: 0,
                                      pending: [write(.progress(chapterId: 101, progress: 30, read: false), at: 1)]))
        #expect(!ResumeRule.hasStarted(chapters: list(10), serverReadCount: 0,
                                       pending: [write(.progress(chapterId: 101, progress: 0, read: false), at: 1)]))
    }
}

/// Comics go by issues; a comic's skipped issues sit in their place in the list.
@Suite("Comics: issues")
struct ComicIssuesTests {
    private func chapter(_ id: Int, _ number: Double?) -> ChapterListItem {
        ChapterListItem(id: id, chapter: number, book: nil, label: "#\(id)", downloaded: true, read: false,
                        readProgress: nil, note: false, state: nil, reason: nil, downloadedAt: nil, wordCount: nil)
    }

    private func layout(_ rows: [IssueList.Row]) -> [String] {
        rows.map { row in
            switch row {
            case .chapter(let c): "\(c.id)"
            case .missing(let run): "\(run.from)-\(run.to)"
            }
        }
    }

    @Test func unitNounFollowsTheMedium() {
        #expect(ChapterUnit.of("comic") == .issue)
        #expect(ChapterUnit.of(" Comic ") == .issue)
        for medium in ["novel", "manga", "book", "", nil] as [String?] { #expect(ChapterUnit.of(medium) == .chapter) }
        #expect(ChapterUnit.issue.titlePlural == "Issues")
        #expect(ChapterUnit.chapter.titlePlural == "Chapters")
        #expect(ChapterUnit.issue.count(1) == "1 issue")
        #expect(ChapterUnit.issue.count(3) == "3 issues")
        #expect(ChapterUnit.chapter.count(2) == "2 chapters")
    }

    @Test func defaultLabelsReadAsIssues() {
        #expect(ChapterUnit.issue.label("Chapter 3", number: 3) == "Issue 3")
        #expect(ChapterUnit.issue.label("Chapter 2.5", number: 2.5) == "Issue 2.5")
        #expect(ChapterUnit.issue.label("Chapter", number: nil) == "Issue")
        // A label the server sent stays as it is.
        #expect(ChapterUnit.issue.label("#1 – The Crossing", number: 1) == "#1 – The Crossing")
        #expect(ChapterUnit.issue.label("Chapter 3", number: 4) == "Chapter 3")
        #expect(ChapterUnit.chapter.label("Chapter 3", number: 3) == "Chapter 3")
    }

    @Test func missingRunsSitInTheirPlace() {
        // Issues 1, 2, 4, 7 (the demo's Night Ferry): 3 and 5–6 are missing.
        let chapters = [chapter(1, 1), chapter(2, 2), chapter(4, 4), chapter(7, 7)]
        let missing = [MissingIssues(from: 5, to: 6, count: 2), MissingIssues(from: 3, to: 3, count: 1)]
        #expect(layout(IssueList.rows(chapters, missing: missing)) == ["1", "2", "3-3", "4", "5-6", "7"])
    }

    @Test func missingRunsBeforeTheFirstAndAfterTheLast() {
        let chapters = [chapter(10, 3), chapter(11, nil), chapter(12, 4)]
        let missing = [MissingIssues(from: 1, to: 2, count: 2), MissingIssues(from: 5, to: 9, count: 5)]
        #expect(layout(IssueList.rows(chapters, missing: missing)) == ["1-2", "10", "11", "12", "5-9"])
    }

    @Test func noRunsLeavesTheListAsItIs() {
        let chapters = [chapter(1, 1), chapter(2, 2)]
        #expect(layout(IssueList.rows(chapters, missing: [])) == ["1", "2"])
        #expect(layout(IssueList.rows([], missing: [MissingIssues(from: 1, to: 1, count: 1)])) == ["1-1"])
        // A nonsense run (empty or backwards) is not shown.
        #expect(layout(IssueList.rows(chapters, missing: [MissingIssues(from: 4, to: 3, count: 0)])) == ["1", "2"])
    }

    @Test func missingRunWording() {
        #expect(IssueList.text(MissingIssues(from: 7, to: 7, count: 1)) == "Issue 7 is not in the library")
        #expect(IssueList.text(MissingIssues(from: 7, to: 9, count: 3)) == "Issues 7–9 · 3 not in the library")
    }

    @Test func detailDecodesMissingIssuesWhenSent() throws {
        let detail = try Fixture.decode(NovelEnvelope.self, json: """
        {"novel": {"id": 46, "name": "Night Ferry", "medium": "comic",
          "missing_issues": [{"from": 3, "to": 3, "count": 1}, {"from": 5, "to": 6, "count": 2}]}}
        """).novel
        #expect(detail.missingIssues == [MissingIssues(from: 3, to: 3, count: 1), MissingIssues(from: 5, to: 6, count: 2)])
        let older = try Fixture.decode(NovelEnvelope.self, json: #"{"novel": {"id": 46, "name": "Night Ferry"}}"#).novel
        #expect(older.missingIssues.isEmpty)
        // Kept in the saved copy.
        let saved = try JSONCoding.decoder().decode(NovelDetail.self, from: JSONCoding.encoder().encode(detail))
        #expect(saved.missingIssues == detail.missingIssues)
    }
}

/// A check and the Library's filter speak of issues on comics.
@Suite("Comic check and filter wording")
struct ComicCheckWordingTests {
    @Test func checkStatusInIssues() {
        #expect(CheckDisplay.found(2).text(.issue) == "2 new issues")
        #expect(CheckDisplay.found(1).text(.issue) == "1 new issue")
        #expect(CheckDisplay.noneYet.text(.issue) == "No new issues yet")
        #expect(CheckDisplay.checking(found: 0).text(.issue) == "Checking for new issues…")
        #expect(CheckDisplay.found(3).text == "3 new chapters")
    }

    @Test func newChaptersFilterOnTheComicsTab() {
        #expect(LibraryFilter.Filter.newChapters.title(LibraryFilter.Shelf.comics.unit) == "New issues")
        #expect(LibraryFilter.Filter.newChapters.title(LibraryFilter.Shelf.manga.unit) == "New chapters")
        #expect(LibraryFilter.ActiveChoice.status(.newChapters).title(.issue) == "New issues")
        #expect(LibraryFilter.Filter.reading.title(.issue) == "Reading")
    }
}
