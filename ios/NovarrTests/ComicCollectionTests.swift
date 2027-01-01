import Foundation
import Testing
@testable import Novarr

/// Comic collections (related comic series the owner put together): one tile
/// on the Comics shelf, and the collection's screen.
@Suite("Comic collections", .serialized)
@MainActor
struct ComicCollectionTests {
    private static let buffy = "Buffy the Vampire Slayer"

    private func item(_ id: Int, _ name: String, medium: String = Medium.comic, in series: String? = nil,
                      _ index: Double? = nil, read: Int = 0) -> NovelSummary {
        var novel = makeNovel(id: id, name: name, read: read)
        novel.medium = medium
        novel.series = series
        novel.seriesIndex = index
        return novel
    }

    /// A group as "Name[ids]", anything else as its id.
    private func layout(_ entries: [BookSeriesGrouping.Entry<NovelSummary>]) -> [String] {
        entries.map { entry in
            switch entry {
            case .single(let novel): "\(novel.id)"
            case .group(let name, let items): "\(name)[\(items.map { "\($0.id)" }.joined(separator: ","))]"
            }
        }
    }

    /// A Library model with `novels` loaded, on `shelf`, with nothing filtered.
    /// `requests` counts what the server is asked.
    private func library(_ novels: [NovelSummary], shelf: LibraryFilter.Shelf,
                         requests: Locked<Int> = Locked(0)) async -> (LibraryModel, AppModel) {
        let app = SavedCopyRetryTests.makeApp { _, _ in
            requests.mutate { $0 += 1 }
            return (500, Data("{}".utf8))
        }
        await app.store?.save(novels, as: .novels)
        let model = LibraryModel()
        await model.load(app: app)
        model.shelfChoice = shelf
        model.clearFilters(comics: true)
        model.search = ""
        return (model, app)
    }

    /// The remembered choices the model writes, put back afterwards.
    private func keepingChoices(_ body: () async throws -> Void) async rethrows {
        let defaults = UserDefaults.standard
        let keys = ["library.shelf", "library.filter", "library.origin"] + LibraryFilter.Shelf.allCases.map(LibraryFilter.Choices.key)
        let before = keys.map { defaults.object(forKey: $0) }
        defer { for (key, value) in zip(keys, before) { defaults.set(value, forKey: key) } }
        try await body()
    }

    // MARK: Grouping

    @Test func comicsOfOneCollectionShareATileInCollectionOrder() {
        let entries = BookSeriesGrouping.comics([
            item(1, "Saga"),
            item(2, "Buffy Season 10", in: Self.buffy, 3),
            item(3, "Buffy Season 8", in: "buffy the  vampire slayer", 1),
            item(4, "Hellboy"),
            item(5, "Buffy Season 9", in: Self.buffy, 2),
        ])
        #expect(layout(entries) == ["1", "\(Self.buffy)[3,5,2]", "4"])
    }

    @Test func comicsWithoutANumberGoByNameInNaturalOrder() {
        let entries = BookSeriesGrouping.comics([
            item(1, "Buffy Season 10", in: Self.buffy), item(2, "Buffy Season 9", in: Self.buffy),
            item(3, "Fray", in: Self.buffy, 7),
        ])
        #expect(layout(entries) == ["\(Self.buffy)[3,2,1]"])
    }

    @Test func aComicAloneInItsCollectionStaysSingle() {
        let entries = BookSeriesGrouping.comics([item(1, "Buffy Season 8", in: Self.buffy, 1), item(2, "Saga")])
        #expect(layout(entries) == ["1", "2"])
    }

    @Test func aBookSeriesAndACollectionOfTheSameNameStayApart() {
        let all = [
            item(1, "Season 8", in: "Buffy", 1), item(2, "Book One", medium: Medium.book, in: "Buffy", 1),
            item(3, "Season 9", in: "Buffy", 2), item(4, "Book Two", medium: Medium.book, in: "Buffy", 2),
            item(5, "Manga", medium: Medium.manga, in: "Buffy", 3),
        ]
        #expect(layout(BookSeriesGrouping.comics(all)) == ["Buffy[1,3]", "2", "4", "5"])
        #expect(layout(BookSeriesGrouping.books(all)) == ["1", "Buffy[2,4]", "3", "5"])
        // One of each is no pair.
        #expect(layout(BookSeriesGrouping.comics(Array(all.prefix(2)))) == ["1", "2"])
        #expect(layout(BookSeriesGrouping.books(Array(all.prefix(2)))) == ["1", "2"])
        #expect(BookSeriesGrouping.collection("Buffy", in: all).map(\.id) == [1, 3])
    }

    // MARK: The shelf

    @Test func onlyTheBooksAndComicsShelvesGroup() async {
        await keepingChoices {
            let (model, _) = await library([item(1, "A"), item(2, "B", medium: Medium.book)], shelf: .comics)
            #expect(model.grouping(comics: true) == .comicCollection)
            model.shelfChoice = .books
            #expect(model.grouping(comics: true) == .bookSeries)
            model.shelfChoice = .manga
            #expect(model.grouping(comics: true) == nil)
            model.shelfChoice = .novels
            #expect(model.grouping(comics: true) == nil)
        }
    }

    @Test func noGroupingWhileSearchingFilteringOrSelecting() async {
        await keepingChoices {
            var korean = item(1, "A", in: Self.buffy)
            korean.originCountry = "KR"
            let (model, _) = await library([korean, item(2, "B", medium: Medium.book)], shelf: .comics)
            for (shelf, kind) in [(LibraryFilter.Shelf.comics, LibraryGroupKind.comicCollection), (.books, .bookSeries)] {
                model.shelfChoice = shelf
                #expect(model.grouping(comics: true) == kind)
                model.search = "buffy"
                #expect(model.grouping(comics: true) == nil)
                model.search = "  "
                #expect(model.grouping(comics: true) == kind)
                model.filter = .reading
                #expect(model.grouping(comics: true) == nil)
                model.filter = .all
                model.selection.longPress(1)
                #expect(model.grouping(comics: true) == nil)
                model.selection.exit()
                #expect(model.grouping(comics: true) == kind)
            }
            model.shelfChoice = .comics
            model.originChoice = .korean
            #expect(model.grouping(comics: true) == nil)
        }
    }

    // MARK: Words

    @Test func theTileSaysCollectionAndSeries() {
        let comics = LibraryGroupKind.comicCollection
        #expect(comics.caption(4, finished: false) == "4 SERIES")
        #expect(comics.caption(4, finished: true) == "4 SERIES · FINISHED")
        #expect(comics.label("Buffy", count: 4) == "Buffy, collection, 4 series")
        #expect(comics.hint == "Opens the collection")
        // The book tile reads as it did.
        let books = LibraryGroupKind.bookSeries
        #expect(books.caption(2, finished: false) == "2 BOOKS")
        #expect(books.caption(2, finished: true) == "2 BOOKS · FINISHED")
        #expect(books.label("Skyward", count: 2) == "Skyward, series, 2 books")
        #expect(books.hint == "Opens the series")
        #expect(books.selectTitle == "Select these books")
    }

    // MARK: The collection's screen

    @Test func theScreenListsTheCollectionsComicsInOrder() {
        let all = [
            item(1, "Buffy Season 10", in: Self.buffy, 3), item(2, "Saga"),
            item(3, "Buffy Season 8", in: Self.buffy.uppercased(), 1), item(4, "Angel", in: "Angel", 1),
            item(5, "Buffy Season 9", in: Self.buffy, 2),
        ]
        #expect(BookSeriesGrouping.collection(Self.buffy, in: all).map(\.id) == [3, 5, 1])
        // Left alone in it (the others taken out since): still listed.
        #expect(BookSeriesGrouping.collection("angel ", in: all).map(\.id) == [4])
        #expect(BookSeriesGrouping.collection("Gone", in: all).isEmpty)
        #expect(BookSeriesGrouping.collection(" ", in: all).isEmpty)
    }

    @Test func titlesOnTheScreenLeaveOutTheCollectionsName() {
        let cases = [
            ("Buffy the Vampire Slayer Season 8", "Season 8"),
            ("Buffy the Vampire Slayer: Season 11", "Season 11"),
            ("BUFFY THE VAMPIRE SLAYER season 9", "season 9"),
            ("  Buffy the Vampire Slayer \u{2013} Season 10 ", "Season 10"),
            ("Buffy the Vampire Slayer \u{2014} Tales", "Tales"),
            ("Buffy the Vampire Slayer, Omnibus", "Omnibus"),
            // Too little left, no separator, or another name: as it is.
            ("Buffy the Vampire Slayer (2019)", "Buffy the Vampire Slayer (2019)"),
            ("Buffy: The Last Vampire Slayer (2023)", "Buffy: The Last Vampire Slayer (2023)"),
            ("Buffy the Vampire Slayers", "Buffy the Vampire Slayers"),
            ("Buffy the Vampire Slayer", "Buffy the Vampire Slayer"),
            ("Buffy the Vampire Slayer - !", "Buffy the Vampire Slayer - !"),
        ]
        for (name, short) in cases {
            #expect(BookSeriesGrouping.collectionTitle(name, in: Self.buffy) == short)
        }
        #expect(BookSeriesGrouping.collectionTitle("Sherlock Holmes (1955) #1", in: "Sherlock Holmes (1955)") == "#1")
        #expect(BookSeriesGrouping.collectionTitle("Season 8", in: "  ") == "Season 8")
        #expect(BookSeriesGrouping.collectionTitle("Buffy the Vampire Slayer Season 8", in: " \(Self.buffy) ") == "Season 8")
    }

    @Test func theScreenFollowsTheLibraryAndAsksNothingOnOpening() async {
        await keepingChoices {
            let requests = Locked(0)
            let (model, app) = await library([item(1, "Season 8", in: Self.buffy, 1), item(2, "Season 9", in: Self.buffy, 2)],
                                             shelf: .comics, requests: requests)
            let route = ComicCollectionRoute(name: Self.buffy, library: model)
            let asked = requests.value
            await model.refreshIfReadSince(app: app)
            #expect(requests.value == asked)

            // A mark made there shows in the Library too, and its Undo is that screen's.
            let selection = SeriesSelection(bulk: BulkActions(wait: { try await Task.sleep(for: .seconds(3600)) },
                                                              send: { _, _, _ in nil }))
            route.library.markRead(true, ids: [1], on: selection)
            #expect(BookSeriesGrouping.collection(route.name, in: model.novels).map(\.chaptersRead) == [100, 0])
            #expect(model.selection.undoable == nil)
            if let undoable = selection.undoable { selection.undo(undoable) } else { Issue.record("expected an Undo") }
            #expect(BookSeriesGrouping.collection(route.name, in: model.novels).map(\.chaptersRead) == [0, 0])
        }
    }

    @Test func routesAreTheSameForTheSameNameAndLibrary() {
        let model = LibraryModel()
        let route = ComicCollectionRoute(name: "Buffy", library: model)
        #expect(route == ComicCollectionRoute(name: "Buffy", library: model))
        #expect(route.hashValue == ComicCollectionRoute(name: "Buffy", library: model).hashValue)
        #expect(route != ComicCollectionRoute(name: "Angel", library: model))
        #expect(route != ComicCollectionRoute(name: "Buffy", library: LibraryModel()))
    }
}
