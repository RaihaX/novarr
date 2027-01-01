import Foundation
import Testing
@testable import Novarr

@Suite("Listen filters")
struct AudiobookFilterTests {
    private static let hour: Int64 = 3_600_000

    private func item(_ id: Int, hours: Int64 = 0, narrator: String? = nil, genres: [String] = [], fiction: Bool? = nil,
                      at position: Int64? = nil, finished: Bool = false) -> AudiobookSummary {
        AudiobookSummary(id: id, title: "Audiobook \(id)", narrator: narrator, durationMs: hours * Self.hour,
                         progress: position.map { AudiobookProgress(positionMs: $0, finished: finished) },
                         genres: genres, fiction: fiction)
    }

    private var all: [AudiobookSummary] {
        [
            item(1, hours: 4, narrator: "Ann Lee, Bo Ray", genres: ["Fantasy", "Romance"], fiction: true),
            item(2, hours: 12, narrator: "ann lee", genres: ["Fantasy"], fiction: true, at: 5),
            item(3, hours: 25, narrator: "Cy & Di", genres: ["History"], fiction: false, at: 9, finished: true),
            item(4, at: 0),
        ]
    }

    private func ids(_ filter: AudiobookFilter) -> [Int] { filter.apply(all).map(\.id) }

    @Test func genreAndFiction() {
        #expect(ids(AudiobookFilter(genres: ["Fantasy"])) == [1, 2])
        #expect(ids(AudiobookFilter(genres: ["Fantasy", "Romance"])) == [1])
        #expect(ids(AudiobookFilter(fiction: .fiction)) == [1, 2])
        #expect(ids(AudiobookFilter(fiction: .nonFiction)) == [3])
        #expect(ids(AudiobookFilter()) == [1, 2, 3, 4])
    }

    @Test func narratorsSplitAtCommasAndSemicolonsOnly() {
        #expect(AudiobookFilter.narrators("A, B;C ,, ") == ["A", "B", "C"])
        #expect(AudiobookFilter.narrators("A & B") == ["A & B"])
        #expect(AudiobookFilter.narrators("A and B") == ["A and B"])
        #expect(AudiobookFilter.narrators(nil).isEmpty)
        #expect(AudiobookFilter.narrators(" ; ").isEmpty)
        #expect(AudiobookFilter.narrators(in: all) == ["Ann Lee", "Bo Ray", "Cy & Di"])
    }

    @Test func narratorMatchesAnyOfTheNames() {
        #expect(ids(AudiobookFilter(narrator: "ANN LEE")) == [1, 2])
        #expect(ids(AudiobookFilter(narrator: "Bo Ray")) == [1])
        #expect(ids(AudiobookFilter(narrator: "Ann")).isEmpty)
    }

    @Test func lengthBucketsHoldTheirLowerEnd() {
        func buckets(_ ms: Int64) -> [AudiobookFilter.Length] {
            AudiobookFilter.Length.allCases.filter { $0 != .all && $0.matches(ms) }
        }
        #expect(buckets(0).isEmpty)
        #expect(buckets(1) == [.under5])
        #expect(buckets(5 * Self.hour - 1) == [.under5])
        #expect(buckets(5 * Self.hour) == [.from5To10])
        #expect(buckets(10 * Self.hour) == [.from10To20])
        #expect(buckets(20 * Self.hour - 1) == [.from10To20])
        #expect(buckets(20 * Self.hour) == [.over20])
        #expect(AudiobookFilter.Length.all.matches(0))
        #expect(AudiobookFilter.Length.allCases.map(\.title)
                == ["All", "Under 5 hours", "5 to 10 hours", "10 to 20 hours", "Over 20 hours"])
    }

    @Test func progress() {
        #expect(ids(AudiobookFilter(progress: .notStarted)) == [1, 4])
        #expect(ids(AudiobookFilter(progress: .inProgress)) == [2])
        #expect(ids(AudiobookFilter(progress: .finished)) == [3])
        // Finished without a position is finished, not "not started".
        let marked = item(5, at: 0, finished: true)
        #expect(AudiobookFilter.Progress.allCases.filter { $0.matches(marked) } == [.all, .finished])
    }

    @Test func offeredOnlyWhenTheAudiobooksCanAnswer() {
        func offered(_ items: [AudiobookSummary]) -> [AudiobookFilter.Kind] {
            AudiobookFilter.Kind.allCases.filter { AudiobookFilter.offered($0, items) }
        }
        #expect(offered(all) == AudiobookFilter.Kind.allCases)
        #expect(offered([item(1)]).isEmpty)
        #expect(offered([item(1, at: 1)]) == [.progress])
        #expect(offered([item(1, hours: 1, narrator: " , ")]) == [.length])
        #expect(offered([]).isEmpty)
    }

    @Test func aChoiceNoneCanAnswerIsIgnored() {
        let choice = AudiobookFilter(genres: ["Isekai", "Fantasy"], fiction: .fiction, narrator: "ann lee",
                                     length: .over20, progress: .finished)
        #expect(choice.effective(all) == choice.with(\.genres, ["Fantasy"]))
        #expect(choice.effective([item(1, at: 1)]) == AudiobookFilter(progress: .finished))
        #expect(choice.effective([]) == AudiobookFilter())
    }

    @Test func counts() {
        #expect(AudiobookFilter(genres: ["Fantasy"]).genreCounts(all) == ["Fantasy": 2, "Romance": 1])
        #expect(AudiobookFilter(narrator: "Bo Ray").narratorCounts(all) == ["ann lee": 2, "bo ray": 1, "cy & di": 1])
        #expect(AudiobookFilter(fiction: .fiction).with(\.length, .under5).count(all) == 1)
    }

    @Test func chipsAndClearing() {
        var filter = AudiobookFilter(genres: ["Fantasy", "Romance"], fiction: .fiction, narrator: "Ann Lee",
                                     length: .under5, progress: .inProgress)
        #expect(filter.activeChoices.map(\.title)
                == ["Fantasy", "Romance", "Fiction", "Ann Lee", "Under 5 hours", "In progress"])
        #expect(LibraryFilter.filtersLabel(activeCount: filter.activeChoices.count) == "Filters · 6")
        #expect(Set(filter.activeChoices.map(\.id)).count == 6)
        filter.clear(.genre("Fantasy"))
        #expect(filter.genres == ["Romance"])
        for choice in filter.activeChoices { filter.clear(choice) }
        #expect(filter == AudiobookFilter() && !filter.isActive)
    }

    @Test func choicesAreRemembered() throws {
        let defaults = try #require(UserDefaults(suiteName: "listen-\(UUID().uuidString)"))
        #expect(AudiobookFilter.stored(defaults) == AudiobookFilter())
        let filter = AudiobookFilter(genres: ["Fantasy"], fiction: .nonFiction, narrator: "Ann Lee",
                                     length: .from5To10, progress: .finished)
        filter.store(defaults)
        #expect(AudiobookFilter.stored(defaults) == filter)
        defaults.set(Data("?".utf8), forKey: AudiobookFilter.key) // unreadable: nothing chosen
        #expect(AudiobookFilter.stored(defaults) == AudiobookFilter())
    }

    @Test func fieldsDecodeAndDefaultWhenAbsent() throws {
        let item = try Fixture.decode(AudiobookSummary.self, json: #"{"id": 1, "genres": ["Fantasy"], "fiction": true}"#)
        #expect(item.genres == ["Fantasy"] && item.fiction == true)
        let older = try Fixture.decode(AudiobookSummary.self, json: #"{"id": 1}"#)
        #expect(older.genres.isEmpty && older.fiction == nil)
        let back = try JSONCoding.decoder().decode(AudiobookSummary.self, from: JSONCoding.encoder().encode(item))
        #expect(back == item)
    }
}

/// The server sends the audiobooks in pages and knows nothing of the filters.
@Suite("Listen filters over a paged list", .serialized)
@MainActor
struct AudiobookFilterPagingTests {
    /// Three pages of one audiobook; only the last is read by Bo. A search finds 1 and 3.
    private func app(failingFrom: Int = .max) -> AppModel {
        SavedCopyRetryTests.makeApp { request, _ in
            guard let url = request.url, url.path.hasSuffix("/audiobooks") else {
                return (200, Data(#"{"audiobooks": []}"#.utf8))
            }
            let query = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems ?? []
            let page = query.first { $0.name == "page" }?.value.flatMap(Int.init) ?? 1
            guard page < failingFrom else { throw URLError(.cannotConnectToHost) }
            let found = query.contains { $0.name == "search" } ? [1, 3] : [1, 2, 3]
            let id = found[min(page, found.count) - 1]
            return (200, Data("""
            {"audiobooks": [{"id": \(id), "title": "T\(id)", "narrator": "\(id == 3 ? "Bo" : "Ann")"}],
             "page": \(page), "has_more": \(page < found.count)}
            """.utf8))
        }
    }

    private func keepingChoices(_ body: () async throws -> Void) async rethrows {
        let defaults = UserDefaults.standard
        let before = defaults.object(forKey: AudiobookFilter.key)
        defer { defaults.set(before, forKey: AudiobookFilter.key) }
        try await body()
    }

    private func shown(_ model: AudiobooksModel) -> [Int] { model.filter.apply(model.items).map(\.id) }

    @Test func withoutAFilterPagesComeAsBefore() async {
        await keepingChoices {
            let app = app(), model = AudiobooksModel()
            model.filterChoice = AudiobookFilter()
            await model.load(app: app)
            #expect(model.items.map(\.id) == [1] && model.hasMore)
            await model.loadMore(app: app)
            #expect(model.items.map(\.id) == [1, 2] && model.hasMore)
            // Opening the sheet gets the rest: its options are every audiobook's.
            await model.loadAll(app: app)
            #expect(model.items.map(\.id) == [1, 2, 3] && !model.hasMore && !model.isCompleting)
        }
    }

    @Test func aFilterLooksThroughEveryPage() async {
        await keepingChoices {
            let app = app(), model = AudiobooksModel()
            model.filterChoice = AudiobookFilter(narrator: "Bo")
            await model.load(app: app)
            #expect(shown(model) == [3])
            #expect(!model.hasMore && !model.isCompleting)
        }
    }

    @Test func aFilterNarrowsASearchAndIsNotForgottenByIt() async {
        await keepingChoices {
            let app = app(), model = AudiobooksModel()
            model.filterChoice = AudiobookFilter(narrator: "Bo")
            await model.load(app: app)
            model.search = "t"
            await model.load(app: app)
            #expect(model.items.map(\.id) == [1, 3])
            #expect(model.allItems.map(\.id) == [1, 2, 3])
            #expect(shown(model) == [3])
            model.search = ""
            await model.load(app: app)
            #expect(model.items.map(\.id) == [1, 2, 3])
        }
    }

    @Test func aPageThatFailsLeavesWhatCameAndIgnoresAnUnknownNarrator() async {
        await keepingChoices {
            let app = app(failingFrom: 2), model = AudiobooksModel()
            model.filterChoice = AudiobookFilter(narrator: "Bo")
            await model.load(app: app)
            #expect(model.hasMore && !model.isCompleting)
            #expect(!model.filter.isActive)
            #expect(shown(model) == [1])
        }
    }
}
