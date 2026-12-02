import Foundation
import Testing
@testable import Novarr

/// Book series (Skyward, Mistborn …): grouping a list into series tiles, the
/// position as written, the `GET /series` answer and the page's local fallback.
@Suite("Book series")
struct BookSeriesTests {
    struct Item: Identifiable, Equatable {
        var id: Int
        var title: String
        var series: String?
        var index: Double?
    }

    final class Seen: @unchecked Sendable {
        private let lock = NSLock()
        private var stored: [(URLRequest, Data?)] = []
        func add(_ request: URLRequest, _ body: Data?) { lock.withLock { stored.append((request, body)) } }
        var all: [(URLRequest, Data?)] { lock.withLock { stored } }
    }

    private func grouped(_ items: [Item]) -> [String] {
        BookSeriesGrouping.group(items, series: \.series, index: \.index, title: \.title).map { entry in
            switch entry {
            case .single(let item): "\(item.id)"
            case .group(let name, let items): "\(name)[\(items.map { "\($0.id)" }.joined(separator: ","))]"
            }
        }
    }

    // MARK: Grouping

    @Test func aSeriesOfTwoOrMoreIsOneGroupWhereItsFirstMemberWas() {
        let items = [
            Item(id: 1, title: "Dune"),
            Item(id: 2, title: "Starsight", series: "Skyward", index: 2),
            Item(id: 3, title: "Elantris"),
            Item(id: 4, title: "Skyward", series: "Skyward", index: 1),
            Item(id: 5, title: "Cytonic", series: "Skyward", index: 3),
            Item(id: 6, title: "Emma"),
        ]
        #expect(grouped(items) == ["1", "Skyward[4,2,5]", "3", "6"])
    }

    @Test func singletonsAndItemsWithoutASeriesStayWhereTheyWere() {
        let items = [
            Item(id: 1, title: "The Final Empire", series: "Mistborn", index: 1),
            Item(id: 2, title: "No series"),
            Item(id: 3, title: "Skyward", series: "Skyward", index: 1),
            Item(id: 4, title: "Blank", series: "   "),
            Item(id: 5, title: "Empty", series: ""),
        ]
        #expect(grouped(items) == ["1", "2", "3", "4", "5"])
    }

    @Test func namesMatchIgnoringCaseAndSpaces() {
        let items = [
            Item(id: 1, title: "A", series: "  The   Stormlight Archive ", index: 2),
            Item(id: 2, title: "B", series: "the stormlight\tarchive", index: 1),
            Item(id: 3, title: "C", series: "THE STORMLIGHT ARCHIVE", index: 3),
        ]
        // Shown as the first listed member spells it, tidied.
        #expect(grouped(items) == ["The Stormlight Archive[2,1,3]"])
        #expect(BookSeriesGrouping.key(" Wheel  of\nTime ") == "wheel of time")
        #expect(BookSeriesGrouping.key(" \t ") == nil)
        #expect(BookSeriesGrouping.key(nil) == nil)
    }

    @Test func membersWithoutANumberGoLastThenByTitle() {
        let items = [
            Item(id: 1, title: "Zeta", series: "S"),
            Item(id: 2, title: "Book 10", series: "S", index: 10),
            Item(id: 3, title: "Alpha", series: "S"),
            Item(id: 4, title: "Book 2.5", series: "S", index: 2.5),
            Item(id: 5, title: "Book 2", series: "S", index: 2),
        ]
        #expect(grouped(items) == ["S[5,4,2,3,1]"])
        // Same number: by title, naturally ("Part 2" before "Part 10"), then as listed.
        let same = [
            Item(id: 1, title: "Part 10", series: "S", index: 1),
            Item(id: 2, title: "Part 2", series: "S", index: 1),
            Item(id: 3, title: "Part 2", series: "S", index: 1),
        ]
        #expect(grouped(same) == ["S[2,3,1]"])
    }

    @Test func severalSeriesEachTakeTheirFirstPlace() {
        let items = [
            Item(id: 1, title: "M2", series: "Mistborn", index: 2),
            Item(id: 2, title: "S1", series: "Skyward", index: 1),
            Item(id: 3, title: "M1", series: "Mistborn", index: 1),
            Item(id: 4, title: "Alone", series: "Elsewhere", index: 1),
            Item(id: 5, title: "S2", series: "Skyward", index: 2),
        ]
        #expect(grouped(items) == ["Mistborn[3,1]", "Skyward[2,5]", "4"])
        #expect(grouped([]) == [])
    }

    @Test func entryIdsAreStableAndDistinct() {
        let entries = BookSeriesGrouping.group(
            [Item(id: 1, title: "A", series: "Skyward", index: 1), Item(id: 2, title: "B", series: "skyward ", index: 2),
             Item(id: 3, title: "C")],
            series: \.series, index: \.index, title: \.title)
        #expect(entries.map(\.id) == ["series:skyward", "item:3"])
    }

    @Test func libraryGroupsOnlyBooks() {
        var book1 = makeNovel(id: 1, name: "Skyward", read: 50, total: 100)
        book1.medium = Medium.book
        book1.series = "Skyward"
        book1.seriesIndex = 1
        var book2 = makeNovel(id: 2, name: "Starsight", read: 0, total: 100)
        book2.medium = Medium.book
        book2.series = "Skyward"
        book2.seriesIndex = 2
        var novel = makeNovel(id: 3, name: "A web novel")
        novel.series = "Skyward"
        let entries = BookSeriesGrouping.books([book2, novel, book1])
        #expect(entries.map(\.id) == ["series:skyward", "item:3"])
        if case .group(_, let books) = entries[0] {
            #expect(books.map(\.id) == [1, 2])
            #expect(BookSeriesGrouping.readFraction(books) == 0.25)
        } else {
            Issue.record("expected a group")
        }
    }

    @Test func listenTabGroupsAudiobooksByTheirSeriesNumberText() {
        let items = [
            AudiobookSummary(id: 1, title: "Starsight", durationMs: 1000, series: "Skyward", seriesIndex: "2"),
            AudiobookSummary(id: 2, title: "Skyward", durationMs: 1000, series: "Skyward", seriesIndex: "1.0"),
            AudiobookSummary(id: 3, title: "Dune", series: nil),
            AudiobookSummary(id: 4, title: "Defiant", series: "skyward", seriesIndex: "x"),
        ]
        let entries = BookSeriesGrouping.audiobooks(items)
        #expect(entries.map(\.id) == ["series:skyward", "item:3"])
        if case .group(_, let members) = entries[0] {
            #expect(members.map(\.id) == [2, 1, 4])
        }
        #expect(BookSeriesGrouping.index(" 2.5 ") == 2.5)
        #expect(BookSeriesGrouping.index("") == nil)
        #expect(BookSeriesGrouping.index("nan") == nil)
    }

    // MARK: Position

    @Test func positionsAreWrittenWithoutATrailingZero() {
        #expect(BookSeriesGrouping.position(1.0) == "1")
        #expect(BookSeriesGrouping.position(2.1) == "2.1")
        #expect(BookSeriesGrouping.position(0.5) == "0.5")
        #expect(BookSeriesGrouping.position(0) == "0")
        #expect(BookSeriesGrouping.position(12) == "12")
        #expect(BookSeriesGrouping.position(nil) == nil)
        #expect(BookSeriesGrouping.position(.nan) == nil)
        #expect(BookSeriesGrouping.position(.infinity) == nil)
    }

    // MARK: Decoding GET /series

    static let fullJSON = """
        {"series": {
          "name": "Skyward", "author": "Brandon Sanderson", "description": "A girl and her starship.",
          "books_count": 4, "completed": true, "in_library": 3, "source": "hardcover",
          "url": "https://hardcover.app/series/skyward-brandon-sanderson",
          "entries": [
            {"position": 1.0, "title": "Skyward", "author": "Brandon Sanderson", "year": 2018,
             "cover_url": "https://example.test/1.jpg", "in_library": true,
             "novel": {"id": 7, "name": "Skyward", "medium": "book", "series": "Skyward", "series_index": 1.0},
             "audiobooks": [{"id": 12, "novel_id": 7, "title": "Skyward", "duration_ms": 41000000,
                             "series": "Skyward", "series_index": 1.0}],
             "request_query": null},
            {"position": 2.0, "title": "Starsight", "author": "Brandon Sanderson", "year": 2019,
             "cover_url": "https://example.test/2.jpg", "in_library": false, "novel": null, "audiobooks": [],
             "request_query": "Starsight Brandon Sanderson"},
            {"position": 3.5, "title": "Sunreach", "author": "Brandon Sanderson & Janci Patterson", "year": 2021,
             "cover_url": null, "in_library": true, "novel": null,
             "audiobooks": [{"id": 14, "title": "Sunreach", "duration_ms": 21600000}], "request_query": null}
          ]}}
        """

    @Test func decodesTheFullAnswer() throws {
        let series = try Fixture.decode(BookSeriesEnvelope.self, json: Self.fullJSON).series
        #expect(series.name == "Skyward")
        #expect(series.author == "Brandon Sanderson")
        #expect(series.description == "A girl and her starship.")
        #expect(series.booksCount == 4)
        #expect(series.completed == true)
        #expect(series.inLibrary == 3)
        #expect(series.inLibraryCount == 3)
        #expect(series.source == "hardcover")
        #expect(series.url?.host == "hardcover.app")
        #expect(series.factsLine == "4 books · Complete")
        #expect(series.entries.map(\.position) == [1, 2, 3.5])
        #expect(series.entries.map(\.title) == ["Skyward", "Starsight", "Sunreach"])
        #expect(series.entries.map(\.inLibrary) == [true, false, true])

        let first = series.entries[0]
        #expect(first.year == 2018)
        #expect(first.novel?.id == 7)
        #expect(first.novel?.isBook == true)
        #expect(first.novel?.series == "Skyward")
        #expect(first.novel?.seriesIndex == 1)
        #expect(first.audiobooks.map(\.id) == [12])
        #expect(first.audiobooks.first?.novelId == 7)
        #expect(first.requestQuery == nil)
        #expect(first.shownAuthor(seriesAuthor: series.author) == nil)

        let missing = series.entries[1]
        #expect(missing.novel == nil)
        #expect(missing.audiobooks.isEmpty)
        #expect(missing.requestQuery == "Starsight Brandon Sanderson")
        #expect(missing.requestText == "Starsight Brandon Sanderson")
        #expect(missing.cover?.lastPathComponent == "2.jpg")

        // An audiobook-only entry: no book, its audiobook, an author unlike the series'.
        let audioOnly = series.entries[2]
        #expect(audioOnly.novel == nil)
        #expect(audioOnly.audiobooks.map(\.id) == [14])
        #expect(audioOnly.audiobooks.first?.novelId == nil)
        #expect(audioOnly.cover == nil)
        #expect(audioOnly.shownAuthor(seriesAuthor: series.author) == "Brandon Sanderson & Janci Patterson")
    }

    @Test func nullsAndMissingFieldsNeverFail() throws {
        let allNull = try Fixture.decode(BookSeriesEnvelope.self, json: """
            {"series": {"name": "Skyward", "author": null, "description": null, "books_count": null,
              "completed": null, "in_library": null, "source": null, "url": null,
              "entries": [{"position": null, "title": "Skyward", "author": null, "year": null, "cover_url": null,
                           "in_library": null, "novel": null, "audiobooks": null, "request_query": null}]}}
            """).series
        #expect(allNull.author == nil)
        #expect(allNull.description == nil)
        #expect(allNull.booksCount == nil)
        #expect(allNull.completed == nil)
        #expect(allNull.source == nil)
        #expect(allNull.url == nil)
        #expect(allNull.factsLine == nil)
        #expect(allNull.entries.count == 1)
        #expect(allNull.entries[0].position == nil)
        #expect(allNull.entries[0].inLibrary == false)
        #expect(allNull.entries[0].audiobooks.isEmpty)
        #expect(allNull.inLibraryCount == 0)
        #expect(allNull.entries[0].requestText == "Skyward")

        let bare = try Fixture.decode(BookSeriesEnvelope.self, json: #"{"series": {}}"#).series
        #expect(bare.name == "")
        #expect(bare.entries.isEmpty)

        let emptyEntry = try Fixture.decode(BookSeriesEnvelope.self, json: #"{"series": {"entries": [{}]}}"#).series
        #expect(emptyEntry.entries.map(\.title) == ["Untitled"])
        #expect(BookSeriesDetail(name: "x", completed: false).factsLine == "Ongoing")
        #expect(BookSeriesDetail(name: "x", booksCount: 1).factsLine == "1 book")
    }

    @Test func unknownFieldsAndOddShapesAreIgnored() throws {
        let series = try Fixture.decode(BookSeriesEnvelope.self, json: """
            {"series": {"name": "Skyward", "books_count": "4", "completed": 1, "in_library": "2",
              "genres": ["sf"], "rating": {"score": 4.5},
              "entries": [
                {"position": "2.1", "title": "Defending Elysium", "year": "2016", "in_library": "1",
                 "novel": {"id": 9, "name": "Defending Elysium", "medium": "book", "shelf": "x"},
                 "audiobooks": [{"id": 3}, {"title": "no id"}, "junk"], "goodreads_id": 12345},
                "not an entry",
                {"title": "Bad novel", "novel": {"name": "no id"}, "in_library": false, "request_query": "  "}
              ]}}
            """).series
        #expect(series.booksCount == 4)
        #expect(series.completed == true)
        #expect(series.inLibrary == 2)
        #expect(series.entries.count == 2)
        #expect(series.entries[0].position == 2.1)
        #expect(series.entries[0].year == 2016)
        #expect(series.entries[0].inLibrary)
        #expect(series.entries[0].novel?.id == 9)
        #expect(series.entries[0].audiobooks.map(\.id) == [3])
        // A novel without an id is dropped, not the entry; a blank query is none.
        #expect(series.entries[1].novel == nil)
        #expect(series.entries[1].requestQuery == nil)
        #expect(series.entries[1].requestText == "Bad novel")
    }

    @Test func theOfflineCopyReadsBackTheSame() throws {
        let series = try Fixture.decode(BookSeriesEnvelope.self, json: Self.fullJSON).series
        let data = try JSONCoding.encoder().encode(series)
        #expect(try JSONCoding.decoder().decode(BookSeriesDetail.self, from: data) == series)
    }

    @Test func novelSummariesCarryTheirSeries() throws {
        let book = try Fixture.decode(NovelSummary.self, json: """
            {"id": 7, "name": "Starsight", "medium": "book", "series": "Skyward", "series_index": "2"}
            """)
        #expect(book.series == "Skyward")
        #expect(book.seriesIndex == 2)
        let none = try Fixture.decode(NovelSummary.self, json: #"{"id": 8, "name": "N", "series": " ", "series_index": null}"#)
        #expect(none.series == nil)
        #expect(none.seriesIndex == nil)
        let older = try Fixture.decode(NovelSummary.self, json: #"{"id": 9, "name": "Old"}"#)
        #expect(older.series == nil)
        // The library's offline copy keeps them.
        let again = try JSONCoding.decoder().decode([NovelSummary].self, from: JSONCoding.encoder().encode([book]))
        #expect(again == [book])
    }

    // MARK: The endpoint

    @Test func asksForTheSeriesByName() async throws {
        let seen = Seen()
        let client = StubURLProtocol.client(token: "tok") { request, body in
            seen.add(request, body)
            return (200, Data(Self.fullJSON.utf8))
        }
        let series = try await client.bookSeries(name: "Skyward & Co + Friends")
        #expect(series.entries.count == 3)
        let request = try #require(seen.all.first?.0)
        #expect(request.url?.path == "/api/v1/series")
        let items = URLComponents(url: try #require(request.url), resolvingAgainstBaseURL: false)?.percentEncodedQuery
        #expect(items == "name=Skyward%20%26%20Co%20%2B%20Friends")
        #expect(request.value(forHTTPHeaderField: "Authorization") == "Bearer tok")
    }

    @Test func aMissingSeriesOrAnOlderServerIs404() async throws {
        let client = StubURLProtocol.client { _, _ in (404, Data(#"{"message":"Not found"}"#.utf8)) }
        do {
            _ = try await client.bookSeries(name: "Nothing")
            Issue.record("expected a 404")
        } catch let error as APIError {
            #expect(error.status == 404)
            #expect(!error.isConnectivity)
        }
    }

    // MARK: The page's local members

    @Test func thePageOpensFromTheListsMembersInSeriesOrder() {
        var b1 = makeNovel(id: 1, name: "Skyward", author: "Brandon Sanderson")
        b1.medium = Medium.book
        b1.series = "Skyward"
        b1.seriesIndex = 1
        b1.audiobooks = [AudiobookRef(id: 12, durationMs: 100, title: "Skyward")]
        var b3 = makeNovel(id: 3, name: "Cytonic", author: "brandon sanderson")
        b3.medium = Medium.book
        b3.seriesIndex = 3
        let local = BookSeriesModel.local(name: "Skyward", books: [b3, b1], audiobooks: [])
        #expect(local.entries.map(\.title) == ["Skyward", "Cytonic"])
        #expect(local.entries[0].audiobooks.map(\.id) == [12])
        #expect(local.entries[0].audiobooks.first?.novelId == 1)
        #expect(local.author == "Brandon Sanderson")
        #expect(local.inLibraryCount == 2)
        #expect(local.factsLine == nil)

        let listen = BookSeriesModel.local(name: "Skyward", books: [b1], audiobooks: [
            AudiobookSummary(id: 12, novelId: 1, title: "Skyward", series: "Skyward", seriesIndex: "1"),
            AudiobookSummary(id: 20, title: "Starsight", author: "Someone Else", series: "Skyward", seriesIndex: "2"),
        ])
        // The book's own audiobook is not listed twice; the other is an audiobook-only entry.
        #expect(listen.entries.map(\.title) == ["Skyward", "Starsight"])
        #expect(listen.entries[1].novel == nil)
        #expect(listen.entries[1].position == 2)
        #expect(listen.author == nil)
    }

    @Test func theServersAnswerReplacesTheLocalOne() {
        let local = BookSeriesDetail(name: "Skyward", author: "B", entries: [BookSeriesEntry(title: "Skyward", inLibrary: true)])
        let full = BookSeriesModel.merged(BookSeriesDetail(name: "Skyward", booksCount: 4, entries: [
            BookSeriesEntry(position: 1, title: "Skyward", inLibrary: true),
            BookSeriesEntry(position: 2, title: "Starsight", inLibrary: false, requestQuery: "Starsight"),
        ]), over: local)
        #expect(full.entries.count == 2)
        #expect(full.author == "B")
        let blank = BookSeriesModel.merged(BookSeriesDetail(name: ""), over: local)
        #expect(blank.name == "Skyward")
        #expect(blank.entries == local.entries)
    }

    @Test func theCacheKeyIsAPlainFileName() {
        #expect(BookSeriesModel.cacheKey(" The  Stormlight/Archive ").relativePath == "book-series/the-stormlight-archive.json")
        #expect(BookSeriesModel.cacheKey("Skyward").relativePath == BookSeriesModel.cacheKey("SKYWARD ").relativePath)
    }
}
