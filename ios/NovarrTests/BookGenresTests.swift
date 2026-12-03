import Foundation
import Testing
@testable import Novarr

/// Discover books by Fiction / Non-fiction and genre: decoding `genre` and
/// `genres` (and their absence), the chart kept or fallen back to, the
/// heading, the cache key and the request carrying the genre.
@Suite("Requests: book genres")
struct BookGenresTests {
    private static let genresJSON = """
    {"shelves":[{"id":"fiction","name":"Fiction","all_name":"All fiction",
                 "genres":[{"id":"fiction:fantasy","name":"Fantasy"},{"name":"no id"},{"id":"fiction:horror"}]},
                {"id":"nonfiction","name":"Non-fiction","all_name":"All non-fiction",
                 "genres":[{"id":"nonfiction:history","name":"History"}]},
                {"name":"shelf without id"}],
     "lists":[{"id":"popular","name":"Most read"},{"id":"trending","name":"Reading now"},
              {"id":"top","name":"Top rated"},{"id":"new","name":"Recent"}]}
    """

    private func page(genre: String = "null", genres: String) throws -> BrowsePage {
        try Fixture.decode(BrowsePage.self, json: """
        {"medium":"book","lists":[{"id":"popular","name":"Most read"}],"list":"popular","page":1,"has_more":true,
         "results":[{"key":"k1","title":"A"}],"genre":\(genre),"genres":\(genres)}
        """)
    }

    // MARK: Decoding

    @Test func genresDecodeLeniently() throws {
        let page = try page(genre: #""fiction:fantasy""#, genres: Self.genresJSON)
        #expect(page.genre == "fiction:fantasy")
        let genres = try #require(page.genres)
        #expect(genres.shelves.map(\.id) == ["fiction", "nonfiction"])
        #expect(genres.shelves[0].allName == "All fiction")
        #expect(genres.shelves[0].genres.map(\.id) == ["fiction:fantasy", "fiction:horror"])
        #expect(genres.shelves[0].genres[1].label == "fiction:horror")
        #expect(genres.lists.map(\.id) == ["popular", "trending", "top", "new"])
        #expect(page.results.count == 1)
    }

    @Test func absentGenresMeanNoControls() throws {
        let manga = try Fixture.decode(BrowsePage.self, json: #"{"medium":"manga","lists":[{"id":"a"}],"results":[{"key":"k"}]}"#)
        #expect(manga.genres == nil)
        #expect(manga.genre == nil)
        #expect(manga.results.count == 1)
        let allBooks = try page(genres: Self.genresJSON)
        #expect(allBooks.genre == nil)
        #expect(allBooks.genres != nil)
    }

    @Test func malformedGenresNeverFailThePage() throws {
        for bad in [#""fiction""#, "[1,2]", "42", "null", #"{"shelves":"x"}"#, #"{"shelves":[]}"#,
                    #"{"shelves":[{"name":"no id"}],"lists":[{"id":"popular"}]}"#] {
            let page = try page(genre: #"{"x":1}"#, genres: bad)
            #expect(page.genres == nil, "\(bad)")
            #expect(page.genre == nil)
            #expect(page.results.count == 1)
            #expect(page.list == "popular")
        }
        // A missing all_name falls back to the shelf's name.
        let bare = try page(genres: #"{"shelves":[{"id":"fiction","name":"Fiction"}]}"#)
        #expect(bare.genres?.shelves.first?.allLabel == "All fiction")
        #expect(bare.genres?.lists.isEmpty == true)
    }

    @Test func genresSurviveTheCacheRoundTrip() throws {
        let page = try page(genre: #""nonfiction""#, genres: Self.genresJSON)
        let data = try JSONCoding.encoder().encode(page)
        let back = try JSONCoding.decoder().decode(BrowsePage.self, from: data)
        #expect(back == page)
    }

    // MARK: Charts, names and heading

    private let genreCharts = [BrowseList(id: "popular", name: "Most read"), BrowseList(id: "trending", name: "Reading now"),
                               BrowseList(id: "top", name: "Top rated"), BrowseList(id: "new", name: "Recent")]
    private let usualCharts = [BrowseList(id: "popular", name: "Popular this week"),
                               BrowseList(id: "trending", name: "Trending today"), BrowseList(id: "classics", name: "Classics")]

    @Test func changingShelfKeepsTheChartOrFallsBackToTheFirst() {
        #expect(Requests.chart(keeping: "trending", in: genreCharts) == "trending")
        #expect(Requests.chart(keeping: "classics", in: genreCharts) == "popular")
        #expect(Requests.chart(keeping: "top", in: usualCharts) == "popular")
        #expect(Requests.chart(keeping: nil, in: usualCharts) == "popular")
        #expect(Requests.chart(keeping: "top", in: []) == nil)
    }

    @Test func genreShelvesNamesAndHeading() throws {
        let genres = try #require(try page(genres: Self.genresJSON).genres)
        #expect(Requests.genreShelf(nil) == nil)
        #expect(Requests.genreShelf("") == nil)
        #expect(Requests.genreShelf("fiction") == "fiction")
        #expect(Requests.genreShelf("fiction:fantasy") == "fiction")
        #expect(Requests.genreName(nil, in: genres) == "All books")
        #expect(Requests.genreName("fiction", in: genres) == "All fiction")
        #expect(Requests.genreName("nonfiction:history", in: genres) == "History")
        #expect(Requests.genreName("fiction:unknown", in: genres) == "All fiction")
        #expect(Requests.shelfHeading(genre: "fiction:fantasy", genres: genres, list: "popular", lists: genreCharts)
                == "Fantasy · Most read")
        #expect(Requests.shelfHeading(genre: nil, genres: genres, list: "classics", lists: usualCharts) == "All books · Classics")
        #expect(Requests.shelfHeading(genre: "nonfiction", genres: genres, list: nil, lists: []) == "All non-fiction")
        // No genres (other media, an older server): no heading, as before.
        #expect(Requests.shelfHeading(genre: nil, genres: nil, list: "popular", lists: usualCharts) == nil)
    }

    // MARK: Cache and wire

    @Test func cacheKeysIncludeTheGenre() {
        #expect(Requests.browseCachePath("book", "popular") == "requests/browse/book/popular.json")
        #expect(Requests.browseCachePath("book", "popular", genre: nil) == "requests/browse/book/popular.json")
        #expect(Requests.browseCachePath("book", "popular", genre: "fiction:fantasy")
                == "requests/browse/book/genre/fiction__fantasy/popular.json")
        #expect(Requests.browseCachePath("book", nil, genre: "fiction") == "requests/browse/book/genre/fiction/_first.json")
        #expect(Requests.browseCachePath("book", "popular", genre: "fiction")
                != Requests.browseCachePath("book", "popular", genre: "fiction:fantasy"))
        #expect(Requests.browseCachePath("book", "x", genre: "../../etc") == "requests/browse/book/genre/etc/x.json")
    }

    @Test func browseSendsTheGenre() async throws {
        let page = try await StubURLProtocol.client(token: "t") { request, _ in
            let items = URLComponents(url: request.url!, resolvingAgainstBaseURL: false)?.queryItems ?? []
            #expect(items.first { $0.name == "genre" }?.value == "fiction:fantasy")
            #expect(items.first { $0.name == "list" }?.value == "top")
            #expect(items.first { $0.name == "page" }?.value == "2")
            return (200, Data(#"{"medium":"book","lists":[],"genre":"fiction:fantasy","results":[]}"#.utf8))
        }.requestBrowse(medium: "book", list: "top", page: 2, genre: "fiction:fantasy")
        #expect(page.genre == "fiction:fantasy")
        _ = try await StubURLProtocol.client(token: "t") { request, _ in
            let items = URLComponents(url: request.url!, resolvingAgainstBaseURL: false)?.queryItems ?? []
            #expect(!items.contains { $0.name == "genre" })
            return (200, Data(#"{"medium":"book","results":[]}"#.utf8))
        }.requestBrowse(medium: "book", list: nil)
    }

    @Test func shelfRequestCarriesTheGenre() async throws {
        _ = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["genre"] as? String == "fiction:fantasy")
            #expect(json?["list"] as? String == "popular")
            #expect(json?["page"] as? Int == 3)
            #expect(json?["key"] as? String == "b1")
            return (201, Data(#"{"request":{"id":7}}"#.utf8))
        }.createRequestFromBrowse(medium: "book", list: "popular", page: 3, key: "b1", note: nil, genre: "fiction:fantasy")
        _ = try await StubURLProtocol.client(token: "t") { _, body in
            let json = try JSONSerialization.jsonObject(with: body ?? Data()) as? [String: Any]
            #expect(json?["genre"] == nil)
            return (201, Data(#"{"request":{"id":8}}"#.utf8))
        }.createRequestFromBrowse(medium: "book", list: "popular", page: 1, key: "b1", note: nil)
    }
}
