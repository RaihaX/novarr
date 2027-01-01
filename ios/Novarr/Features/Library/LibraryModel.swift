import Foundation
import Observation

/// The Library: the medium shelves, the category tabs, the status, origin
/// and other filters, sort and search (each remembered), and the multi-select.
/// Mirrors android ui/library/LibraryScreen.kt (LibraryViewModel).
@MainActor
@Observable
final class LibraryModel {
    private(set) var novels: [NovelSummary] = []
    private(set) var phase: LoadPhase = .idle
    private(set) var isShowingCache = false
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()
    private var loadedRevision = -1
    private var loadedAt: Date?

    /// Long-press / context-menu multi-select and its actions.
    let selection = SeriesSelection()

    var search = ""
    var filter: LibraryFilter.Filter {
        didSet { UserDefaults.standard.set(filter.rawValue, forKey: "library.filter") }
    }
    var sort: LibraryFilter.Sort {
        didSet { UserDefaults.standard.set(sort.rawValue, forKey: "library.sort") }
    }
    /// The chosen shelf, remembered; see `shelf(comics:)` for the one in effect.
    var shelfChoice: LibraryFilter.Shelf {
        didSet { UserDefaults.standard.set(shelfChoice.rawValue, forKey: "library.shelf") }
    }
    /// The chosen Origin option, remembered; ignored while the filter is hidden.
    var originChoice: SeriesOrigin.Filter {
        didSet { UserDefaults.standard.set(originChoice.rawValue, forKey: "library.origin") }
    }
    /// Each shelf's own filters as chosen, remembered; see `choices(comics:)` for those in effect.
    private var shelfChoices: [LibraryFilter.Shelf: LibraryFilter.Choices]
    /// The chosen category tab (`Categories.Tab.key`: "all", "none" or a category's id), remembered.
    private(set) var tabKey: String

    init() {
        let defaults = UserDefaults.standard
        filter = defaults.string(forKey: "library.filter").flatMap(LibraryFilter.Filter.init) ?? .all
        sort = defaults.string(forKey: "library.sort").flatMap(LibraryFilter.Sort.init) ?? .lastRead
        shelfChoice = defaults.string(forKey: "library.shelf").flatMap(LibraryFilter.Shelf.init) ?? .novels
        originChoice = defaults.string(forKey: "library.origin").flatMap(SeriesOrigin.Filter.init) ?? .all
        shelfChoices = Dictionary(uniqueKeysWithValues: LibraryFilter.Shelf.allCases.map { ($0, .stored($0, defaults)) })
        tabKey = defaults.string(forKey: "library.list").flatMap { $0.isEmpty ? nil : $0 } ?? "all"
    }

    func select(_ tab: Categories.Tab) {
        tabKey = tab.key
        UserDefaults.standard.set(tab.key, forKey: "library.list")
    }

    /// The tab in effect: a remembered category deleted elsewhere is nil (the screen goes back to All).
    func tab(_ lists: [ReadingList]) -> Categories.Tab? { Categories.Tab.from(tabKey, lists: lists) }

    /// Books only when the library has a book; Comics when the server knows comics (or the library has one).
    func shelves(comics: Bool) -> [LibraryFilter.Shelf] { LibraryFilter.shelves(novels, comics: comics) }

    /// The shelf shown: a remembered Books shelf with no books left falls back to Novels (the choice is kept).
    func shelf(comics: Bool) -> LibraryFilter.Shelf { LibraryFilter.effectiveShelf(shelfChoice, novels, comics: comics) }

    func onShelf(comics: Bool) -> [NovelSummary] { LibraryFilter.shelf(novels, shelf(comics: comics)) }

    /// Offered only when some series has an origin (an older server sends none), and never on Books.
    func originOffered(comics: Bool) -> Bool { shelf(comics: comics) != .books && SeriesOrigin.offered(novels) }

    func origin(comics: Bool) -> SeriesOrigin.Filter {
        originOffered(comics: comics) ? SeriesOrigin.effective(originChoice, novels) : .all
    }

    /// The genre, series status… choices in effect on the shelf shown.
    func choices(comics: Bool) -> LibraryFilter.Choices {
        let shelf = shelf(comics: comics)
        return self[chosenOn: shelf].effective(on: shelf, LibraryFilter.shelf(novels, shelf))
    }

    /// A shelf's own filters as chosen, whether in effect or not (one hidden just now is kept).
    subscript(chosenOn shelf: LibraryFilter.Shelf) -> LibraryFilter.Choices {
        get { shelfChoices[shelf] ?? LibraryFilter.Choices() }
        set {
            shelfChoices[shelf] = newValue
            newValue.store(shelf, .standard)
        }
    }

    /// Every choice in effect (the Filters control and its chips).
    func activeChoices(comics: Bool) -> [LibraryFilter.ActiveChoice] {
        LibraryFilter.activeChoices(filter: filter, origin: origin(comics: comics), choices: choices(comics: comics))
    }

    /// Removes one chip's choice (on the shelf shown).
    func clear(_ choice: LibraryFilter.ActiveChoice, comics: Bool) {
        let shelf = shelf(comics: comics)
        switch choice {
        case .status: filter = .all
        case .genre(let name): self[chosenOn: shelf].genres.removeAll { $0 == name }
        case .fiction: self[chosenOn: shelf].fiction = .all
        case .seriesStatus: self[chosenOn: shelf].seriesStatus = .all
        case .audiobook: self[chosenOn: shelf].audiobook = .all
        case .inSeries: self[chosenOn: shelf].inSeries = .all
        case .publisher: self[chosenOn: shelf].publisher = nil
        case .origin: originChoice = .all
        }
    }

    /// The Filters sheet's "Clear all": the status, the origin and the shown
    /// shelf's own filters (the other shelves keep theirs).
    func clearFilters(comics: Bool) {
        filter = .all
        originChoice = .all
        self[chosenOn: shelf(comics: comics)] = LibraryFilter.Choices()
    }

    func visible(list: ReadingList?, comics: Bool) -> [NovelSummary] {
        LibraryFilter.apply(onShelf(comics: comics), filter: filter, sort: sort, search: search, list: list,
                            origin: origin(comics: comics), choices: choices(comics: comics))
    }

    /// The Books shelf shows a book series of two or more books as one tile,
    /// the Comics shelf a collection of two or more comics
    /// (`BookSeriesGrouping`), in All and in a category, but not (nil) while
    /// searching, while a filter (Reading, Korean, Fantasy…) hides
    /// part of the shelf, or while selecting (selection is per series).
    func grouping(comics: Bool) -> LibraryGroupKind? {
        guard activeChoices(comics: comics).isEmpty,
              search.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty, !selection.active else { return nil }
        switch shelf(comics: comics) {
        case .books: return .bookSeries
        case .comics: return .comicCollection
        case .novels, .manga: return nil
        }
    }

    func count(_ shelf: LibraryFilter.Shelf, list: ReadingList?) -> Int {
        ReadingLists.filter(LibraryFilter.shelf(novels, shelf), list: list).count
    }

    /// Mark as read / unread for `ids` (the selection, or one series): the
    /// covers change at once (and back on Undo or a refusal); the library
    /// is fetched again once the server has it. `other`: the selection of a
    /// screen over this one (a comic collection), whose toast has the Undo.
    func markRead(_ read: Bool, ids: Set<Int>? = nil, on other: SeriesSelection? = nil) {
        (other ?? selection).markRead(read, series: ids) { [weak self] ids, value in
            guard let self else { return {} }
            let before = Dictionary(self.novels.filter { ids.contains($0.id) }.map { ($0.id, $0) }, uniquingKeysWith: { a, _ in a })
            self.novels = self.novels.map { ids.contains($0.id) ? Categories.marked($0, read: value) : $0 }
            // Undo: these series as they were (whatever else changed since stays).
            return { [weak self] in
                guard let self else { return }
                self.novels = self.novels.map { before[$0.id] ?? $0 }
            }
        }
    }

    /// Reloads when read state changed elsewhere or the data is a while old.
    func refreshIfStale(app: AppModel) async {
        let stale = loadedAt.map { Date().timeIntervalSince($0) > 60 } ?? true
        if stale || loadedRevision != app.readStateRevision {
            await load(app: app)
        }
    }

    /// Reloads only when read state changed since the last load (coming back
    /// to a comic collection after reading): opening one asks the server nothing.
    func refreshIfReadSince(app: AppModel) async {
        if loadedRevision != app.readStateRevision { await load(app: app) }
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        selection.attach(app)
        if novels.isEmpty {
            phase = .loading
            // Show the saved copy straight away while the network request runs.
            if let cached = await app.cached([NovelSummary].self, .novels) {
                novels = cached
                isShowingCache = true
            }
        }
        loadedRevision = app.readStateRevision
        // Lists come with the library refresh (and are saved for offline with it).
        async let lists: Void = app.lists.refresh()
        let result = await app.load(.novels) { try await $0.novels() }
        guard !result.wasCancelled else {
            loadedAt = nil // not loaded: the next visit asks again
            return await lists
        }
        if let value = result.value {
            novels = value
            phase = .loaded
            loadedAt = result.fromCache ? nil : Date()
            // A series gone from the library is no longer selected.
            selection.retain(value.map(\.id))
        } else if novels.isEmpty {
            phase = .failed(result.error?.localizedDescription ?? "Couldn't load the library.")
        } else {
            phase = .loaded
        }
        isShowingCache = result.fromCache || (result.error != nil && !novels.isEmpty)
        retry.fetchFailed = result.error != nil
        await lists
    }
}
