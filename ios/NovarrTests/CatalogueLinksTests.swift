import Foundation
import Testing
@testable import Novarr

/// `catalogue_links` on a request, a novel, an audiobook and a book series,
/// and which of them the "Details" line shows.
@Suite("Catalogue links")
struct CatalogueLinksTests {
    // MARK: Decoding

    /// What decodes `catalogue_links` for each object, given the text after its other keys.
    static let decoders: [(name: String, links: @Sendable (String) throws -> [CatalogueLink])] = [
        ("request", { extra in
            let request = try Fixture.decode(RequestEnvelope.self, json: #"{"request": {"id": 1, "title": "T"\#(extra)}}"#).request
            #expect(request.title == "T")
            return request.catalogueLinks
        }),
        ("novel", { extra in
            let novel = try Fixture.decode(NovelEnvelope.self, json: #"{"novel": {"id": 1, "name": "T"\#(extra)}}"#).novel
            #expect(novel.summary.name == "T")
            return novel.catalogueLinks
        }),
        ("audiobook", { extra in
            let audiobook = try Fixture.decode(AudiobookEnvelope.self, json: #"{"audiobook": {"id": 1, "title": "T"\#(extra)}}"#).audiobook
            #expect(audiobook.summary.title == "T")
            return audiobook.catalogueLinks
        }),
        ("series", { extra in
            let series = try Fixture.decode(BookSeriesEnvelope.self, json: #"{"series": {"name": "T"\#(extra)}}"#).series
            #expect(series.name == "T")
            return series.catalogueLinks
        }),
    ]

    @Test(arguments: decoders.indices)
    func missingOrOddFieldsAreNoLinks(_ index: Int) throws {
        let (name, links) = Self.decoders[index]
        for extra in ["", #", "catalogue_links": null"#, #", "catalogue_links": "none""#, #", "catalogue_links": 3"#,
                      #", "catalogue_links": {"label": "A", "url": "https://a.example"}"#, #", "catalogue_links": []"#] {
            #expect(try links(extra).isEmpty, "\(name)\(extra)")
        }
    }

    @Test(arguments: decoders.indices)
    func badEntriesAreDroppedAndTheGoodOnesKept(_ index: Int) throws {
        let (name, links) = Self.decoders[index]
        let decoded = try links("""
            , "catalogue_links": [
              {"catalogue": "comicvine", "label": "Comic Vine", "url": "https://comicvine.gamespot.com/volume/4050-1/", "exact": true, "kind": "catalogue"},
              null, "text", 7, [], {}, {"label": "No url"}, {"url": "https://no-label.example"},
              {"label": 5, "url": "https://a.example"}, {"label": "A", "url": {"href": "x"}},
              {"label": "No exact", "url": "https://b.example"},
              {"label": "Odd exact", "url": "https://c.example", "exact": "yes"},
              {"label": "Search MangaUpdates", "url": "https://www.mangaupdates.com/?search=Berserk", "exact": false}
            ]
            """)
        #expect(decoded == [
            CatalogueLink(label: "Comic Vine", url: "https://comicvine.gamespot.com/volume/4050-1/", exact: true),
            CatalogueLink(label: "No exact", url: "https://b.example", exact: false),
            CatalogueLink(label: "Odd exact", url: "https://c.example", exact: false),
            CatalogueLink(label: "Search MangaUpdates", url: "https://www.mangaupdates.com/?search=Berserk", exact: false),
        ], "\(name)")
    }

    /// The copies kept for offline: with links they read back the same.
    @Test func savedCopiesKeepTheLinks() throws {
        let links = [CatalogueLink(label: "Audible", url: "https://www.audible.com/pd/B1", exact: true)]
        func again<T: Codable>(_ value: T) throws -> T {
            try JSONCoding.decoder().decode(T.self, from: JSONCoding.encoder().encode(value))
        }
        let request = ReaderRequest(id: 1, title: "T", catalogueLinks: links)
        #expect(try again(request) == request)
        let novel = NovelDetail(summary: try Fixture.decode(NovelSummary.self, json: #"{"id": 1, "name": "T"}"#),
                                catalogueLinks: links)
        #expect(try again(novel).catalogueLinks == links)
        let audiobook = AudiobookDetail(summary: AudiobookSummary(id: 1, title: "T"), catalogueLinks: links)
        #expect(try again(audiobook).catalogueLinks == links)
        let series = BookSeriesDetail(name: "T", catalogueLinks: links)
        #expect(try again(series) == series)
        // The series page shows the server's answer over the list's members.
        #expect(BookSeriesModel.merged(series, over: BookSeriesDetail(name: "T")).catalogueLinks == links)
    }

    // MARK: What is shown

    private func labels(_ links: [CatalogueLink]) -> [String] { CatalogueLinks.shown(links).map(\.label) }

    @Test func keepsTheOrderAndTheLabelsAsSent() {
        let shown = CatalogueLinks.shown([
            CatalogueLink(label: "novelfire.net", url: "https://novelfire.net/book/x", exact: true),
            CatalogueLink(label: "Search MangaUpdates", url: "https://www.mangaupdates.com/site/search/result?search=Berserk"),
            CatalogueLink(label: " Comic Vine ", url: "http://comicvine.gamespot.com/volume/4050-1/", exact: true),
        ])
        #expect(shown.map(\.label) == ["novelfire.net", "Search MangaUpdates", " Comic Vine "])
        #expect(shown.map(\.exact) == [true, false, true])
        #expect(shown[1].url.absoluteString == "https://www.mangaupdates.com/site/search/result?search=Berserk")
        #expect(CatalogueLinks.shown([]).isEmpty)
    }

    @Test func dropsBlankLabels() {
        #expect(labels(["", "  ", "\n\t", "Kept"].map { CatalogueLink(label: $0, url: "https://a.example") }) == ["Kept"])
    }

    @Test(arguments: ["", " ", "javascript:alert(1)", "file:///etc/hosts", "intent://a.example#Intent;end", "novarr://open",
                      "/requests/4", "a.example/book", "//a.example/book", "https:", "https://", "https:///book",
                      "http:book", "ftp://a.example", "mailto:a@a.example"])
    func dropsWhatIsNotAWebAddress(_ url: String) {
        #expect(CatalogueLinks.shown([CatalogueLink(label: "A", url: url, exact: true)]).isEmpty)
    }

    @Test(arguments: ["HTTPS://a.example/x", "Http://a.example", "http://192.168.1.4:8080/x"])
    func acceptsAnyCaseOfHttp(_ url: String) {
        #expect(labels([CatalogueLink(label: "A", url: url)]) == ["A"])
    }

    @Test func showsAtMostFourCountingOnlyUsableOnes() {
        #expect(CatalogueLinks.maxLinks == 4)
        let links = [CatalogueLink(label: "Bad", url: "javascript:1")]
            + (1...6).map { CatalogueLink(label: "L\($0)", url: "https://a.example/\($0)") }
        #expect(labels(links) == ["L1", "L2", "L3", "L4"])
    }
}
