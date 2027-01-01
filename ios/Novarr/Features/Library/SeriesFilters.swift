import Foundation

/// What the Library's shelves and the Listen tab filter by in the same way.
/// Pure (unit tested). Mirrors android domain/LibraryFilter.kt.
enum FilterOptions {
    /// Names are compared without case or outer spaces ("TOR" is "Tor").
    static func key(_ name: String) -> String {
        name.trimmingCharacters(in: .whitespacesAndNewlines).lowercased()
    }

    /// Every genre some item has, the most common first, then by name.
    static func genres(_ items: some Sequence<[String]>) -> [String] {
        let counts = tally(items)
        return counts.keys.sorted { a, b in
            let (countA, countB) = (counts[a, default: 0], counts[b, default: 0])
            return countA == countB ? byName(a, b) : countA > countB
        }
    }

    /// How many items have each genre (an item counts once per genre).
    static func tally(_ items: some Sequence<[String]>) -> [String: Int] {
        var counts: [String: Int] = [:]
        for genres in items {
            for genre in Set(genres) { counts[genre, default: 0] += 1 }
        }
        return counts
    }

    /// Each distinct name once (the first spelling wins), sorted by name; blanks are dropped.
    static func names(_ all: some Sequence<String>) -> [String] {
        var seen = Set<String>()
        return all.map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }
            .filter { !$0.isEmpty && seen.insert(key($0)).inserted }
            .sorted(by: byName)
    }

    /// An item must have ALL the chosen genres: choosing more narrows.
    static func matches(_ genres: [String], chosen: [String]) -> Bool {
        chosen.allSatisfy(genres.contains)
    }

    /// The chosen genres some item has: the others (chosen on another shelf,
    /// or gone from the library) are ignored rather than emptying the list.
    static func effective(_ chosen: [String], _ items: some Sequence<[String]>) -> [String] {
        guard !chosen.isEmpty else { return [] }
        let present = Set(items.joined())
        return chosen.filter(present.contains)
    }

    // MARK: Remembered

    /// What `store` wrote; nil when it is missing or unreadable.
    static func stored<Value: Decodable>(_ key: String, _ defaults: UserDefaults) -> Value? {
        defaults.data(forKey: key).flatMap { try? JSONDecoder().decode(Value.self, from: $0) }
    }

    static func store(_ value: some Encodable, _ key: String, _ defaults: UserDefaults) {
        if let data = try? JSONEncoder().encode(value) { defaults.set(data, forKey: key) }
    }

    private static func byName(_ a: String, _ b: String) -> Bool {
        let order = a.localizedStandardCompare(b)
        return order == .orderedSame ? a < b : order == .orderedAscending
    }
}

/// Fiction or non-fiction, worked out by the server; unknown (nil) matches neither.
enum FictionFilter: String, CaseIterable, Identifiable, Codable, Sendable {
    case all, fiction, nonFiction
    var id: String { rawValue }
    var title: String {
        switch self {
        case .all: "All"
        case .fiction: "Fiction"
        case .nonFiction: "Non-fiction"
        }
    }

    func matches(_ fiction: Bool?) -> Bool {
        switch self {
        case .all: true
        case .fiction: fiction == true
        case .nonFiction: fiction == false
        }
    }
}

/// Whether the series itself is complete (not whether the reader finished it: that is the status filter).
enum SeriesStatusFilter: String, CaseIterable, Identifiable, Codable, Sendable {
    case all, completed, ongoing
    var id: String { rawValue }
    var title: String {
        switch self {
        case .all: "All"
        case .completed: "Completed"
        case .ongoing: "Ongoing"
        }
    }

    func matches(_ completed: Bool) -> Bool {
        switch self {
        case .all: true
        case .completed: completed
        case .ongoing: !completed
        }
    }
}

/// Books that can be listened to as well.
enum HasAudiobookFilter: String, CaseIterable, Identifiable, Codable, Sendable {
    case all, has
    var id: String { rawValue }
    var title: String {
        switch self {
        case .all: "All"
        case .has: "Has an audiobook"
        }
    }

    func matches(_ hasAudiobook: Bool) -> Bool { self == .all || hasAudiobook }
}

/// Books in a book series, or on their own.
enum InSeriesFilter: String, CaseIterable, Identifiable, Codable, Sendable {
    case all, inSeries, standalone
    var id: String { rawValue }
    var title: String {
        switch self {
        case .all: "All"
        case .inSeries: "In a series"
        case .standalone: "Standalone"
        }
    }

    func matches(_ series: String?) -> Bool {
        switch self {
        case .all: true
        case .inSeries: BookSeriesGrouping.key(series) != nil
        case .standalone: BookSeriesGrouping.key(series) == nil
        }
    }
}

extension LibraryFilter {
    /// The filters that depend on the shelf, chosen and remembered for each
    /// shelf on its own (the status and the origin are shared): a genre chosen
    /// on Books says nothing about Comics. What is remembered may not be
    /// offered now: pass it through `effective` before using it.
    struct Choices: Codable, Equatable, Sendable {
        /// In the order they were chosen.
        var genres: [String] = []
        var fiction = FictionFilter.all
        var seriesStatus = SeriesStatusFilter.all
        var audiobook = HasAudiobookFilter.all
        var inSeries = InSeriesFilter.all
        /// Nil: every publisher.
        var publisher: String?

        /// The filters, in the order the sheet shows them (the long list last).
        enum Kind: CaseIterable, Sendable {
            case seriesStatus, fiction, audiobook, inSeries, publisher, genre
        }

        /// Whether `shelf` has the filter and its series (`novels`: those on
        /// the shelf) can answer it: an older server sends no genres, and a
        /// library without book series has nothing to tell apart.
        static func offered(_ kind: Kind, on shelf: Shelf, _ novels: [NovelSummary]) -> Bool {
            switch kind {
            case .genre: novels.contains { !$0.genres.isEmpty }
            case .fiction: shelf == .books && novels.contains { $0.fiction != nil }
            case .seriesStatus: shelf != .books && !novels.isEmpty
            case .audiobook: shelf == .books && novels.contains(where: \.hasAudiobook)
            case .inSeries: shelf == .books && novels.contains { InSeriesFilter.inSeries.matches($0.series) }
            case .publisher: shelf == .comics && novels.contains { $0.publisher != nil }
            }
        }

        /// The choices in effect on `shelf`: a remembered one is ignored while
        /// its filter is hidden, as are a genre and a publisher no series there has.
        func effective(on shelf: Shelf, _ novels: [NovelSummary]) -> Choices {
            // Most of the time nothing is chosen: no need to look through the shelf.
            guard self != Choices() else { return self }
            func offered(_ kind: Kind) -> Bool { Self.offered(kind, on: shelf, novels) }
            var result = Choices()
            result.genres = FilterOptions.effective(genres, novels.lazy.map(\.genres))
            if fiction != .all, offered(.fiction) { result.fiction = fiction }
            if seriesStatus != .all, offered(.seriesStatus) { result.seriesStatus = seriesStatus }
            if audiobook != .all, offered(.audiobook) { result.audiobook = audiobook }
            if inSeries != .all, offered(.inSeries) { result.inSeries = inSeries }
            if let publisher, shelf == .comics, novels.contains(where: { Self.published($0, by: publisher) }) {
                result.publisher = publisher
            }
            return result
        }

        func matches(_ novel: NovelSummary) -> Bool {
            FilterOptions.matches(novel.genres, chosen: genres)
                && fiction.matches(novel.fiction)
                && seriesStatus.matches(novel.completed)
                && audiobook.matches(novel.hasAudiobook)
                && inSeries.matches(novel.series)
                && (publisher.map { Self.published(novel, by: $0) } ?? true)
        }

        /// A comic without a publisher matches none.
        private static func published(_ novel: NovelSummary, by publisher: String) -> Bool {
            novel.publisher.map { FilterOptions.key($0) == FilterOptions.key(publisher) } ?? false
        }

        /// Chooses `genre`, or takes it off again.
        mutating func toggle(genre: String) {
            if genres.contains(genre) { genres.removeAll { $0 == genre } } else { genres.append(genre) }
        }

        /// This with one filter changed (an option's count, a cleared chip).
        func with<Value>(_ path: WritableKeyPath<Choices, Value>, _ value: Value) -> Choices {
            var copy = self
            copy[keyPath: path] = value
            return copy
        }

        // MARK: Remembered

        static func key(_ shelf: Shelf) -> String { "library.choices." + shelf.rawValue }

        static func stored(_ shelf: Shelf, _ defaults: UserDefaults) -> Choices {
            FilterOptions.stored(key(shelf), defaults) ?? Choices()
        }

        func store(_ shelf: Shelf, _ defaults: UserDefaults) { FilterOptions.store(self, Self.key(shelf), defaults) }
    }

    /// The Publisher filter's options, by name.
    static func publishers(_ novels: [NovelSummary]) -> [String] {
        FilterOptions.names(novels.compactMap(\.publisher))
    }

    /// Each genre's count: the series left if it is chosen too.
    static func genreCounts(_ novels: [NovelSummary], filter: Filter, origin: SeriesOrigin.Filter,
                            choices: Choices) -> [String: Int] {
        FilterOptions.tally(novels.lazy.filter { filter.matches($0) && origin.matches($0) && choices.matches($0) }.map(\.genres))
    }

    /// Each publisher's count (by `FilterOptions.key`), whichever is chosen now.
    static func publisherCounts(_ novels: [NovelSummary], filter: Filter, origin: SeriesOrigin.Filter,
                                choices: Choices) -> [String: Int] {
        let any = choices.with(\.publisher, nil)
        return FilterOptions.tally(novels.lazy
            .filter { filter.matches($0) && origin.matches($0) && any.matches($0) }
            .map { $0.publisher.map { [FilterOptions.key($0)] } ?? [] })
    }
}
