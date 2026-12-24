import Foundation
import SwiftUI
import Testing
import UIKit
@testable import Novarr

/// "Series by author": the answer, the call, the wording, the find rule and the screen's loads.
@Suite("Series by author")
struct SeriesByAuthorTests {
    static let fullJSON = """
        {"authors": [
          {"key": "ada wren", "name": "Ada Wren", "initial": "A", "series": [
            {"key": "sea", "name": "Sea", "held": 2, "listed": 3, "known": true, "works": 2, "theirs": 1},
            {"key": "sky", "name": "Sky", "held": 1, "listed": 1, "known": false, "works": 1, "theirs": 1}]},
          {"key": "bo lark", "name": "Bo Lark", "initial": "B", "series": [
            {"key": "sea", "name": "Sea", "held": 2, "listed": 3, "known": true, "works": 2, "theirs": 1}]},
          {"key": "", "name": "Unknown author", "initial": "#", "series": [
            {"key": "tides", "name": "Tides", "held": 4, "listed": 4, "known": true, "works": 4, "theirs": 4}]}],
         "totals": {"authors": 541, "series": 1017}, "author": null, "filtered": false}
        """

    private static func series(_ name: String, held: Int = 1, listed: Int = 1, known: Bool = false,
                               works: Int = 1, theirs: Int = 1) -> AuthorSeries {
        AuthorSeries(key: name.lowercased(), name: name, held: held, listed: listed, known: known,
                     works: works, theirs: theirs)
    }

    private static func author(_ name: String, _ series: [String]) -> SeriesAuthor {
        SeriesAuthor(key: name.lowercased(), name: name, series: series.map { Self.series($0) })
    }

    // MARK: Decoding

    @Test func decodesTheFullAnswer() throws {
        let answer = try Fixture.decode(SeriesAuthors.self, json: Self.fullJSON)
        #expect(answer.authors.map(\.name) == ["Ada Wren", "Bo Lark", "Unknown author"])
        #expect(answer.authors.map(\.key) == ["ada wren", "bo lark", ""])
        #expect(answer.authors.map(\.initial) == ["A", "B", "#"])
        #expect(answer.authors[0].series.first == AuthorSeries(key: "sea", name: "Sea", held: 2, listed: 3, known: true,
                                                               works: 2, theirs: 1))
        #expect(answer.totals == SeriesTotals(authors: 541, series: 1017))
        #expect(answer.author == nil)
        #expect(!answer.filtered)
        // The offline copy reads back the same.
        let again = try JSONCoding.decoder().decode(SeriesAuthors.self, from: JSONCoding.encoder().encode(answer))
        #expect(again == answer)
    }

    @Test func looseTypesAndJunkNeverFailTheAnswer() throws {
        let answer = try Fixture.decode(SeriesAuthors.self, json: """
            {"authors": [
               {"key": 1984, "name": 1984, "initial": null, "new": {"x": 1}, "series": [
                 {"key": "sea", "name": " Sea ", "held": "2", "listed": 3.0, "known": 1, "works": "2", "theirs": "1"},
                 {"key": "nameless", "held": 1}, "junk", null]},
               "not an author",
               {"key": "bo lark", "name": "Bo Lark", "series": "none"}],
             "totals": {"authors": "12", "series": []}, "author": "  Ada Wren ", "filtered": "1"}
            """)
        #expect(answer.authors.map(\.name) == ["1984", "Bo Lark"])
        #expect(answer.authors[0].series == [AuthorSeries(key: "sea", name: "Sea", held: 2, listed: 3, known: true,
                                                          works: 2, theirs: 1)])
        #expect(answer.authors[1].series.isEmpty)
        #expect(answer.totals == SeriesTotals(authors: 12, series: 1))
        #expect(answer.author == "Ada Wren")
        #expect(answer.filtered)
    }

    @Test func missingFieldsHaveSafeValues() throws {
        let bare = try Fixture.decode(SeriesAuthors.self, json: "{}")
        #expect(bare.authors.isEmpty)
        #expect(bare.totals == SeriesTotals(authors: 0, series: 0))
        let answer = try Fixture.decode(SeriesAuthors.self, json: """
            {"authors": [{"name": "Ada Wren", "series": [{"name": "Sea", "held": 2, "known": true}]},
                         {"name": "Bo Lark", "series": [{"name": "Sea"}]},
                         {"series": [{"name": "Tides"}]}], "totals": "?"}
            """)
        #expect(answer.authors.map(\.key) == ["ada wren", "bo lark", ""])
        #expect(answer.authors[2].name == "Unknown author")
        // Not "2 of 2": how many there are was not said.
        #expect(SeriesByAuthor.line(answer.authors[0].series[0]) == "2 books")
        // Counted: a co-written series once, "Unknown author" not an author.
        #expect(answer.totals == SeriesTotals(authors: 2, series: 2))
    }

    // MARK: The endpoint

    private static func askedURL(_ author: String?) async throws -> URL {
        let seen = Locked<URL?>(nil)
        let client = StubURLProtocol.client(token: "tok") { request, _ in
            seen.mutate { $0 = request.url }
            return (200, Data(fullJSON.utf8))
        }
        _ = try await client.seriesByAuthor(author: author)
        return try #require(seen.value)
    }

    @Test func asksForEverybodyOrOneAuthor() async throws {
        let all = try await Self.askedURL(nil)
        #expect(all.path == "/api/v1/series/authors")
        #expect((all.query ?? "").isEmpty)
        #expect((try await Self.askedURL("  ").query ?? "").isEmpty)
        let one = try await Self.askedURL(" Ada Wren, Bo + Lark ")
        #expect(one.path == "/api/v1/series/authors")
        let items = URLComponents(url: one, resolvingAgainstBaseURL: false)?.queryItems
        #expect(items == [URLQueryItem(name: "author", value: "Ada Wren, Bo + Lark")])
        #expect(one.absoluteString.contains("%2B"))
    }

    // MARK: Wording

    @Test func theSeriesLine() {
        let known = Self.series("Sea", held: 3, listed: 9, known: true, works: 3, theirs: 3)
        #expect(SeriesByAuthor.line(known) == "3 of 9")
        #expect(SeriesByAuthor.spokenLine(known) == "3 of 9 in your library")
        let shared = Self.series("Sea", held: 3, listed: 9, known: true, works: 3, theirs: 1)
        #expect(SeriesByAuthor.line(shared) == "3 of 9 · 1 by this author")
        #expect(SeriesByAuthor.spokenLine(shared) == "3 of 9 in your library, 1 by this author")
        #expect(SeriesByAuthor.line(Self.series("Sea", held: 1)) == "1 book")
        #expect(SeriesByAuthor.line(Self.series("Sea", held: 4, listed: 4, works: 4, theirs: 2)) == "4 books · 2 by this author")
        #expect(SeriesByAuthor.line(Self.series("Sea", held: 1234)) == "\(1234.formatted()) books")
    }

    @Test func completeOnlyWhenTheWholeIsKnown() {
        #expect(SeriesByAuthor.isComplete(Self.series("Sea", held: 3, listed: 3, known: true)))
        #expect(!SeriesByAuthor.isComplete(Self.series("Sea", held: 3, listed: 3, known: false)))
        #expect(!SeriesByAuthor.isComplete(Self.series("Sea", held: 2, listed: 3, known: true)))
    }

    @Test func theTotalsLine() {
        #expect(SeriesByAuthor.totalsLine(SeriesTotals(authors: 541, series: 1017)) == "\(1017.formatted()) series · 541 authors")
        #expect(SeriesByAuthor.totalsLine(SeriesTotals(authors: 1, series: 1)) == "1 series · 1 author")
        #expect(SeriesByAuthor.notFound("Cy Moor") == "No series by “Cy Moor” in your library.")
    }

    // MARK: Find

    private static let index = SeriesByAuthor.Index([
        author("Ada Wren", ["Sea", "Sky"]),
        author("Zoë Łark", ["Ada's Garden", "Sea", "Größe"]),
        author("Søren  Æble", ["“Tides”"]),
    ])

    private static func found(_ query: String) -> [String: [String]] {
        Dictionary(uniqueKeysWithValues: index.find(query).map { ($0.name, $0.series.map(\.name)) })
    }

    @Test func anEmptyQueryShowsEverythingInOrder() {
        #expect(Self.index.find("").map(\.name) == ["Ada Wren", "Zoë Łark", "Søren  Æble"])
        #expect(Self.index.find(" \n ").map(\.series.count) == [2, 3, 1])
    }

    @Test func anAuthorIsShownWithAllTheirSeriesAndOthersWithTheSeriesNamed() {
        #expect(Self.found("ada") == ["Ada Wren": ["Sea", "Sky"], "Zoë Łark": ["Ada's Garden"]])
        #expect(Self.found("sea") == ["Ada Wren": ["Sea"], "Zoë Łark": ["Sea"]])
        #expect(Self.found("sky") == ["Ada Wren": ["Sky"]])
        #expect(Self.found("nobody").isEmpty)
        // Not across an author and a series.
        #expect(Self.found("wren sea").isEmpty)
    }

    @Test func accentsCaseQuotesAndSpacesDoNotMatter() {
        #expect(Self.found("ZOE  LARK").keys.sorted() == ["Zoë Łark"])
        #expect(Self.found("łark").count == 1)
        #expect(Self.found("soren aeble").count == 1)
        #expect(Self.found("ada’s") == ["Zoë Łark": ["Ada's Garden"]])
        #expect(Self.found("\"tides\"").count == 1)
        #expect(Self.found("GROSSE") == ["Zoë Łark": ["Größe"]])
        #expect(SeriesByAuthor.fold("  Đorđe\u{00A0} Œuvre ‘x’ ") == "dorde oeuvre 'x'")
        #expect(SeriesByAuthor.fold("e\u{0301}") == "e")
    }

    @Test func rowsAreAHeadingThenItsSeriesEachWithItsOwnIdentity() throws {
        let answer = try Fixture.decode(SeriesAuthors.self, json: Self.fullJSON)
        let rows = SeriesByAuthor.rows(answer.authors)
        #expect(rows.count == 7)
        #expect(Set(rows.map(\.id)).count == 7)
        #expect(rows[0].content == .author(name: "Ada Wren", count: 2))
        #expect(rows[1].content == .series(answer.authors[0].series[0], last: false))
        #expect(rows[2].content == .series(answer.authors[0].series[1], last: true))
    }

    @Test func eachAskedNameHasItsOwnFile() {
        let all = SeriesByAuthorModel.cacheKey(nil).relativePath
        #expect(all == "series-by-author/all.json")
        #expect(SeriesByAuthorModel.cacheKey(" ").relativePath == all)
        #expect(SeriesByAuthorModel.cacheKey("all").relativePath != all)
        #expect(SeriesByAuthorModel.cacheKey(" Ada  Wren").relativePath == "series-by-author/author-ada-wren.json")
        #expect(SeriesByAuthorModel.cacheKey("Ада").relativePath != SeriesByAuthorModel.cacheKey("Ева").relativePath)
        #expect(!SeriesByAuthorModel.cacheKey("../a/b").relativePath.contains(".."))
    }
}

/// The screen's loads: the answer, the saved copy, an older server, a failure.
@Suite("Series by author: loading")
@MainActor
struct SeriesByAuthorLoadingTests {
    nonisolated private static let filteredJSON = """
        {"authors": [{"key": "ada wren", "name": "Ada Wren", "series": [{"key": "sea", "name": "Sea", "held": 1}]}],
         "totals": {"authors": 2, "series": 5}, "author": "Ada Wren", "filtered": true}
        """

    private static func app(_ handler: @escaping StubURLProtocol.Handler) -> AppModel {
        let app = SavedCopyRetryTests.makeApp(handler)
        app.serverProbe.sleep = { _ in try await Task.sleep(for: .seconds(3600)) }
        return app
    }

    @Test func theFindFieldNarrowsTheListAndAnAuthorsPageHasNone() async {
        let app = Self.app { request, _ in
            (200, Data((request.url?.query == nil ? SeriesByAuthorTests.fullJSON : Self.filteredJSON).utf8))
        }
        let all = SeriesByAuthorModel(route: SeriesByAuthorRoute())
        await all.load(app: app)
        #expect(all.offersFind && all.notFound == nil && all.rows.count == 7)
        all.search = "tides"
        #expect(all.rows.count == 2)
        all.search = "nobody"
        #expect(all.rows.isEmpty)
        let one = SeriesByAuthorModel(route: SeriesByAuthorRoute(author: "Ada Wren"))
        #expect(!one.offersFind)
        await one.load(app: app)
        #expect(!one.offersFind && one.notFound == nil && one.rows.count == 2)
    }

    @Test func aNameNobodyHasShowsEverybody() async {
        let json = SeriesByAuthorTests.fullJSON.replacingOccurrences(of: #""author": null"#, with: #""author": "Cy Moor""#)
        let model = SeriesByAuthorModel(route: SeriesByAuthorRoute(author: "Cy Moor"))
        await model.load(app: Self.app { _, _ in (200, Data(json.utf8)) })
        #expect(model.notFound == "Cy Moor" && model.offersFind && model.rows.count == 7)
    }

    @Test func offlineShowsTheSavedCopyAndLoadsAgainWhenTheServerAnswers() async {
        let up = Locked(true)
        let app = Self.app { _, _ in
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (200, Data(SeriesByAuthorTests.fullJSON.utf8))
        }
        await SeriesByAuthorModel(route: SeriesByAuthorRoute()).load(app: app)
        up.mutate { $0 = false }
        let model = SeriesByAuthorModel(route: SeriesByAuthorRoute())
        await model.load(app: app)
        #expect(model.rows.count == 7 && model.fromCache && model.failure == nil && model.retry.fetchFailed)
        // Nothing saved for this author: the failure.
        let other = SeriesByAuthorModel(route: SeriesByAuthorRoute(author: "Ada Wren"))
        await other.load(app: app)
        #expect(other.answer == nil && other.failure != nil && other.failure != SeriesByAuthor.unsupported)
        #expect(other.retry.fetchFailed)
        up.mutate { $0 = true }
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.retry.fetchFailed, app: app))
        await model.retry.reload { await model.load(app: app) }
        #expect(!model.fromCache && !model.retry.fetchFailed)
    }

    @Test func anOlderServerIsSaidSo() async {
        let model = SeriesByAuthorModel(route: SeriesByAuthorRoute())
        await model.load(app: Self.app { _, _ in (404, Data(#"{"message":"Not found"}"#.utf8)) })
        #expect(model.failure == SeriesByAuthor.unsupported)
        #expect(!model.offersFind && !model.retry.fetchFailed)
    }

    /// The find field comes with the answer when a name was asked: that must not load the screen again and again.
    @Test func theFindFieldAppearingDoesNotKeepLoading() async throws {
        let asked = Locked(0)
        let json = SeriesByAuthorTests.fullJSON.replacingOccurrences(of: #""author": null"#, with: #""author": "Cy Moor""#)
        let app = Self.app { request, _ in
            guard request.url?.path.hasSuffix("/series/authors") == true else { return (404, Data("{}".utf8)) }
            asked.mutate { $0 += 1 }
            return (200, Data(json.utf8))
        }
        let window = UIWindow(windowScene: try await windowScene())
        window.rootViewController = UIHostingController(rootView: NavigationStack {
            SeriesByAuthorView(route: SeriesByAuthorRoute(author: "Cy Moor"))
        }.environment(app))
        window.isHidden = false
        defer { window.isHidden = true }
        for _ in 0..<100 where asked.value == 0 { try await Task.sleep(for: .milliseconds(50)) }
        try await Task.sleep(for: .seconds(1))
        #expect(asked.value == 1)
    }
}
