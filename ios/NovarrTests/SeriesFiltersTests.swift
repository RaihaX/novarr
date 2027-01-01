import Foundation
import Testing
@testable import Novarr

@Suite("Library filters: genre, fiction, series status, audiobook, series, publisher")
struct SeriesFiltersTests {
    typealias Choices = LibraryFilter.Choices

    private func item(_ id: Int, _ medium: String = Medium.novel, genres: [String] = [], fiction: Bool? = nil,
                      completed: Bool = false, audiobook: Bool = false, series: String? = nil,
                      publisher: String? = nil, read: Int = 0) -> NovelSummary {
        var novel = makeNovel(id: id, name: "Series \(id)", read: read)
        novel.medium = medium
        novel.genres = genres
        novel.fiction = fiction
        novel.completed = completed
        novel.audiobook = audiobook ? AudiobookRef(id: id) : nil
        novel.series = series
        novel.publisher = publisher
        return novel
    }

    private var books: [NovelSummary] {
        [
            item(1, Medium.book, genres: ["Fantasy", "Romance"], fiction: true, audiobook: true, series: "Skyward"),
            item(2, Medium.book, genres: ["Fantasy"], fiction: true),
            item(3, Medium.book, genres: ["History"], fiction: false, series: "  "),
            item(4, Medium.book, read: 5),
        ]
    }

    private func ids(_ novels: [NovelSummary], _ choices: Choices, filter: LibraryFilter.Filter = .all,
                     search: String = "", list: ReadingList? = nil) -> [Int] {
        LibraryFilter.apply(novels, filter: filter, sort: .name, search: search, list: list, choices: choices).map(\.id)
    }

    // MARK: Matching

    @Test func aSeriesMustHaveEveryChosenGenre() {
        #expect(ids(books, Choices(genres: ["Fantasy"])) == [1, 2])
        #expect(ids(books, Choices(genres: ["Fantasy", "Romance"])) == [1])
        #expect(ids(books, Choices(genres: ["Romance", "History"])).isEmpty)
        #expect(ids(books, Choices()) == [1, 2, 3, 4])
    }

    @Test func unknownFictionIsNeither() {
        #expect(ids(books, Choices(fiction: .fiction)) == [1, 2])
        #expect(ids(books, Choices(fiction: .nonFiction)) == [3])
    }

    @Test func audiobookAndBookSeries() {
        #expect(ids(books, Choices(audiobook: .has)) == [1])
        #expect(ids(books, Choices(inSeries: .inSeries)) == [1])
        #expect(ids(books, Choices(inSeries: .standalone)) == [2, 3, 4])
    }

    @Test func seriesStatusIsTheSeriesOwnNotTheReaders() {
        var read = item(1)
        read.finished = true
        let novels = [read, item(2, completed: true)]
        #expect(ids(novels, Choices(seriesStatus: .completed)) == [2])
        #expect(ids(novels, Choices(seriesStatus: .ongoing)) == [1])
    }

    @Test func publisherIgnoresCaseAndSkipsComicsWithoutOne() {
        let comics = [item(1, Medium.comic, publisher: "Image"), item(2, Medium.comic, publisher: "IMAGE"),
                      item(3, Medium.comic, publisher: "Image Plus"), item(4, Medium.comic)]
        #expect(ids(comics, Choices(publisher: "image")) == [1, 2])
    }

    @Test func combinesWithStatusSearchListAndEachOther() {
        #expect(ids(books, Choices(genres: ["Fantasy"], audiobook: .has)) == [1])
        #expect(ids(books, Choices(genres: ["Fantasy"]), filter: .reading).isEmpty)
        #expect(ids(books, Choices(inSeries: .standalone), filter: .reading) == [4])
        #expect(ids(books, Choices(genres: ["Fantasy"]), search: "series 2") == [2])
    }

    // MARK: Offered and in effect

    @Test func whatEachShelfOffers() {
        let all = [
            item(1, genres: ["Fantasy"], fiction: true, audiobook: true, series: "S", publisher: "P"),
        ]
        func offered(_ shelf: LibraryFilter.Shelf, _ novels: [NovelSummary]) -> [Choices.Kind] {
            Choices.Kind.allCases.filter { Choices.offered($0, on: shelf, novels) }
        }
        #expect(offered(.novels, all) == [.seriesStatus, .genre])
        #expect(offered(.manga, all) == [.seriesStatus, .genre])
        #expect(offered(.comics, all) == [.seriesStatus, .publisher, .genre])
        #expect(offered(.books, all) == [.fiction, .audiobook, .inSeries, .genre])
        // An older server: nothing to go by but what it always sent.
        #expect(offered(.comics, [item(1, Medium.comic)]) == [.seriesStatus])
        #expect(offered(.books, [item(1, Medium.book)]).isEmpty)
        for shelf in LibraryFilter.Shelf.allCases { #expect(offered(shelf, []).isEmpty) }
    }

    @Test func nonFictionAloneIsEnoughToOfferFiction() {
        #expect(Choices.offered(.fiction, on: .books, [item(1, Medium.book, fiction: false)]))
        #expect(!Choices.offered(.fiction, on: .books, [item(1, Medium.book)]))
    }

    @Test func aChoiceTheShelfCantAnswerIsIgnored() {
        let choice = Choices(genres: ["Romance", "Isekai"], fiction: .fiction, seriesStatus: .completed,
                           audiobook: .has, inSeries: .inSeries, publisher: "image")
        #expect(choice.effective(on: .books, books)
                == Choices(genres: ["Romance"], fiction: .fiction, audiobook: .has, inSeries: .inSeries))
        let comics = [item(1, Medium.comic, genres: ["Isekai"], publisher: "Image")]
        #expect(choice.effective(on: .comics, comics)
                == Choices(genres: ["Isekai"], seriesStatus: .completed, publisher: "image"))
        #expect(choice.effective(on: .comics, [item(1, Medium.comic, publisher: "Dark Horse")])
                == Choices(seriesStatus: .completed))
        #expect(choice.effective(on: .manga, []) == Choices())
        #expect(Choices().effective(on: .books, books) == Choices())
    }

    // MARK: Options and counts

    @Test func genresGoByCountThenName() {
        #expect(FilterOptions.genres([["Romance", "Fantasy"], ["Fantasy"], ["Drama"], []]) == ["Fantasy", "Drama", "Romance"])
        #expect(FilterOptions.genres([[String]]()).isEmpty)
        #expect(FilterOptions.tally([["Drama", "Drama"], ["Drama"]]) == ["Drama": 2])
    }

    @Test func namesAreDistinctFirstSpellingFirstSortedByName() {
        #expect(FilterOptions.names(["Tor", " image ", "TOR", "", "Ace", "Image"]) == ["Ace", "image", "Tor"])
        let comics = [item(1, Medium.comic, publisher: "Image"), item(2, Medium.comic), item(3, Medium.comic, publisher: "DC")]
        #expect(LibraryFilter.publishers(comics) == ["DC", "Image"])
    }

    @Test func countsSayWhatAnOptionLeaves() {
        let chosen = Choices(genres: ["Fantasy"])
        #expect(LibraryFilter.count(books, list: nil, filter: .all, choices: chosen) == 2)
        #expect(LibraryFilter.genreCounts(books, filter: .all, origin: .all, choices: chosen) == ["Fantasy": 2, "Romance": 1])
        let comics = [item(1, Medium.comic, genres: ["Horror"], publisher: "Image"),
                      item(2, Medium.comic, publisher: "IMAGE"), item(3, Medium.comic, publisher: "DC"), item(4, Medium.comic)]
        // The chosen publisher doesn't hide the others' counts; another filter does count.
        #expect(LibraryFilter.publisherCounts(comics, filter: .all, origin: .all, choices: Choices(publisher: "DC"))
                == ["image": 2, "dc": 1])
        #expect(LibraryFilter.publisherCounts(comics, filter: .all, origin: .all, choices: Choices(genres: ["Horror"]))
                == ["image": 1])
    }

    // MARK: Chips

    @Test func everyChoiceIsAChipAndCounts() {
        let choices = Choices(genres: ["Fantasy", "Romance"], fiction: .nonFiction, seriesStatus: .ongoing, audiobook: .has,
                          inSeries: .standalone, publisher: "Image")
        let active = LibraryFilter.activeChoices(filter: .reading, origin: .korean, choices: choices)
        #expect(active.map(\.title) == ["Reading", "Korean", "Fantasy", "Romance", "Non-fiction", "Ongoing", "Has an audiobook",
                                         "Standalone", "Image"])
        #expect(Set(active.map(\.id)).count == active.count)
        #expect(LibraryFilter.activeCount(filter: .reading, origin: .korean, choices: choices) == 9)
        #expect(LibraryFilter.activeChoices(filter: .all, origin: .all, choices: Choices()).isEmpty)
    }

    @Test func togglingAGenre() {
        var choices = Choices()
        choices.toggle(genre: "Fantasy")
        choices.toggle(genre: "Drama")
        #expect(choices.genres == ["Fantasy", "Drama"])
        choices.toggle(genre: "Fantasy")
        #expect(choices.genres == ["Drama"])
    }

    @Test func choicesAreRememberedPerShelf() throws {
        let defaults = try #require(UserDefaults(suiteName: "filters-\(UUID().uuidString)"))
        #expect(Choices.stored(.books, defaults) == Choices())
        let books = Choices(genres: ["Fantasy"], fiction: .fiction, audiobook: .has, inSeries: .inSeries)
        let comics = Choices(seriesStatus: .completed, publisher: "Image")
        books.store(.books, defaults)
        comics.store(.comics, defaults)
        #expect(Choices.stored(.books, defaults) == books)
        #expect(Choices.stored(.comics, defaults) == comics)
        #expect(Choices.stored(.manga, defaults) == Choices())
        defaults.set(Data("?".utf8), forKey: Choices.key(.books)) // unreadable: nothing chosen
        #expect(Choices.stored(.books, defaults) == Choices())
    }

    // MARK: The Library's model

    /// Chips, Clear all and a book series' tiles; each shelf has its own choices.
    @Test @MainActor func eachShelfKeepsItsOwnChoices() async {
        let defaults = UserDefaults.standard
        let keys = ["library.shelf", "library.filter", "library.origin"] + LibraryFilter.Shelf.allCases.map(Choices.key)
        let before = keys.map { defaults.object(forKey: $0) }
        defer { for (key, value) in zip(keys, before) { defaults.set(value, forKey: key) } }
        let app = SavedCopyRetryTests.makeApp { _, _ in (500, Data("{}".utf8)) }
        await app.store?.save(books + [item(9, Medium.comic, genres: ["Fantasy"]), item(10, Medium.comic)], as: .novels)
        let model = LibraryModel()
        await model.load(app: app)
        model.search = ""
        for shelf in [LibraryFilter.Shelf.comics, .books] {
            model.shelfChoice = shelf
            model.clearFilters(comics: true)
        }
        #expect(model.grouping(comics: true) == .bookSeries)
        model[chosenOn: .books].toggle(genre: "Fantasy")
        model[chosenOn: .books].inSeries = .standalone
        #expect(model.visible(list: nil, comics: true).map(\.id) == [2])
        #expect(model.activeChoices(comics: true).map(\.title) == ["Fantasy", "Standalone"])
        #expect(model.grouping(comics: true) == nil)
        // Comics has the genre too, but nothing was chosen there.
        model.shelfChoice = .comics
        #expect(model.activeChoices(comics: true).isEmpty)
        #expect(model.visible(list: nil, comics: true).count == 2)
        // Clear all there leaves Books' own; the status is shared.
        model.filter = .reading
        model.clearFilters(comics: true)
        model.shelfChoice = .books
        #expect(model.activeChoices(comics: true).map(\.title) == ["Fantasy", "Standalone"])
        model.clear(.inSeries(.standalone), comics: true)
        #expect(model.visible(list: nil, comics: true).count == 2)
        model.clear(.genre("Fantasy"), comics: true)
        #expect(model.activeChoices(comics: true).isEmpty)
        // A genre no book has is ignored but stays remembered.
        model[chosenOn: .books].genres = ["Isekai"]
        #expect(model.activeChoices(comics: true).isEmpty)
        #expect(Choices.stored(.books, defaults).genres == ["Isekai"])
        model.clearFilters(comics: true)
        #expect(model[chosenOn: .books] == Choices())
    }

    // MARK: Decoding

    @Test func fieldsDecodeAndDefaultWhenAbsent() throws {
        let novel = try Fixture.decode(NovelSummary.self, json: """
        {"id": 1, "name": "A", "medium": "book", "genres": ["Fantasy", "Horror"], "fiction": false, "publisher": " Image "}
        """)
        #expect(novel.genres == ["Fantasy", "Horror"])
        #expect(novel.fiction == false)
        #expect(novel.publisher == "Image")
        for json in [#"{"id": 1, "name": "A"}"#, #"{"id": 1, "name": "A", "genres": null, "fiction": null, "publisher": ""}"#] {
            let older = try Fixture.decode(NovelSummary.self, json: json)
            #expect(older.genres.isEmpty && older.fiction == nil && older.publisher == nil)
        }
        let back = try JSONCoding.decoder().decode(NovelSummary.self, from: JSONCoding.encoder().encode(novel))
        #expect(back == novel)
    }
}
