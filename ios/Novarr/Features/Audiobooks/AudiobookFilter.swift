import Foundation

/// The Listen tab's filters, pure (unit tested): genre, fiction or
/// non-fiction, narrator, length and progress. They narrow the list of every
/// audiobook, together with the search. Same rules as the Library's
/// (`LibraryFilter.Choices`): a filter the audiobooks can't answer is not
/// offered, and a remembered choice for it is ignored.
/// Mirrors android domain/AudiobookFilter.kt.
struct AudiobookFilter: Codable, Equatable, Sendable {
    /// In the order they were chosen.
    var genres: [String] = []
    var fiction = FictionFilter.all
    /// Nil: every narrator.
    var narrator: String?
    var length = Length.all
    var progress = Progress.all

    enum Length: String, CaseIterable, Identifiable, Codable, Sendable {
        case all, under5, from5To10, from10To20, over20
        var id: String { rawValue }
        var title: String {
            switch self {
            case .all: "All"
            case .under5: "Under 5 hours"
            case .from5To10: "5 to 10 hours"
            case .from10To20: "10 to 20 hours"
            case .over20: "Over 20 hours"
            }
        }

        /// A bucket holds its lower end, not its upper one; an unknown length (0) is in none.
        func matches(_ durationMs: Int64) -> Bool {
            let hour: Int64 = 3_600_000
            return switch self {
            case .all: true
            case .under5: durationMs > 0 && durationMs < 5 * hour
            case .from5To10: durationMs >= 5 * hour && durationMs < 10 * hour
            case .from10To20: durationMs >= 10 * hour && durationMs < 20 * hour
            case .over20: durationMs >= 20 * hour
            }
        }
    }

    /// As the covers say it: "FINISHED", the time left, or only the length.
    enum Progress: String, CaseIterable, Identifiable, Codable, Sendable {
        case all, notStarted, inProgress, finished
        var id: String { rawValue }
        var title: String {
            switch self {
            case .all: "All"
            case .notStarted: "Not started"
            case .inProgress: "In progress"
            case .finished: "Finished"
            }
        }

        func matches(_ item: AudiobookSummary) -> Bool {
            let finished = item.progress?.finished == true
            return switch self {
            case .all: true
            case .notStarted: !item.started
            case .inProgress: item.started && !finished
            case .finished: finished
            }
        }
    }

    /// The filters, in the order the sheet shows them (the long list last).
    enum Kind: CaseIterable, Sendable { case progress, fiction, length, narrator, genre }

    /// The people a stored narrator names: split at commas and semicolons
    /// only ("A & B" may be one credit), trimmed, without blanks.
    static func narrators(_ stored: String?) -> [String] {
        (stored ?? "").split { $0 == "," || $0 == ";" }
            .map { $0.trimmingCharacters(in: .whitespacesAndNewlines) }
            .filter { !$0.isEmpty }
    }

    /// The Narrator filter's options, by name.
    static func narrators(in items: [AudiobookSummary]) -> [String] {
        FilterOptions.names(items.flatMap { narrators($0.narrator) })
    }

    static func offered(_ kind: Kind, _ items: [AudiobookSummary]) -> Bool {
        switch kind {
        case .genre: items.contains { !$0.genres.isEmpty }
        case .fiction: items.contains { $0.fiction != nil }
        case .narrator: items.contains { !narrators($0.narrator).isEmpty }
        case .length: items.contains { $0.durationMs > 0 }
        case .progress: items.contains(where: \.started)
        }
    }

    /// The choices in effect over `items` (every audiobook, whatever is searched for).
    func effective(_ items: [AudiobookSummary]) -> AudiobookFilter {
        guard isActive else { return self }
        var result = AudiobookFilter()
        result.genres = FilterOptions.effective(genres, items.lazy.map(\.genres))
        if fiction != .all, Self.offered(.fiction, items) { result.fiction = fiction }
        if let narrator, items.contains(where: { Self.narrated($0, by: narrator) }) { result.narrator = narrator }
        if length != .all, Self.offered(.length, items) { result.length = length }
        if progress != .all, Self.offered(.progress, items) { result.progress = progress }
        return result
    }

    /// Something other than "All" is chosen.
    var isActive: Bool { self != AudiobookFilter() }

    func matches(_ item: AudiobookSummary) -> Bool {
        FilterOptions.matches(item.genres, chosen: genres)
            && fiction.matches(item.fiction)
            && (narrator.map { Self.narrated(item, by: $0) } ?? true)
            && length.matches(item.durationMs)
            && progress.matches(item)
    }

    /// The matching items, in the order they came.
    func apply(_ items: [AudiobookSummary]) -> [AudiobookSummary] {
        isActive ? items.filter(matches) : items
    }

    /// Any of its narrators; an audiobook without one matches none.
    private static func narrated(_ item: AudiobookSummary, by narrator: String) -> Bool {
        narrators(item.narrator).contains { FilterOptions.key($0) == FilterOptions.key(narrator) }
    }

    /// Chooses `genre`, or takes it off again.
    mutating func toggle(genre: String) {
        if genres.contains(genre) { genres.removeAll { $0 == genre } } else { genres.append(genre) }
    }

    /// This with one filter changed (an option's count).
    func with<Value>(_ path: WritableKeyPath<AudiobookFilter, Value>, _ value: Value) -> AudiobookFilter {
        var copy = self
        copy[keyPath: path] = value
        return copy
    }

    // MARK: Counts

    func count(_ items: [AudiobookSummary]) -> Int { items.lazy.filter(matches).count }

    /// Each genre's count: the audiobooks left if it is chosen too.
    func genreCounts(_ items: [AudiobookSummary]) -> [String: Int] {
        FilterOptions.tally(items.lazy.filter(matches).map(\.genres))
    }

    /// Each narrator's count (by `FilterOptions.key`), whoever is chosen now.
    func narratorCounts(_ items: [AudiobookSummary]) -> [String: Int] {
        let any = with(\.narrator, nil)
        return FilterOptions.tally(items.lazy.filter(any.matches)
            .map { Self.narrators($0.narrator).map(FilterOptions.key) })
    }

    // MARK: Chips

    /// One choice in effect under the Filters control (a removable chip).
    enum ActiveChoice: Hashable, Identifiable, Sendable {
        case genre(String)
        case fiction(FictionFilter)
        case narrator(String)
        case length(Length)
        case progress(Progress)

        var id: String {
            switch self {
            case .genre(let name): "genre." + name
            case .fiction(let fiction): "fiction." + fiction.rawValue
            case .narrator(let name): "narrator." + name
            case .length(let length): "length." + length.rawValue
            case .progress(let progress): "progress." + progress.rawValue
            }
        }

        var title: String {
            switch self {
            case .genre(let name), .narrator(let name): name
            case .fiction(let fiction): fiction.title
            case .length(let length): length.title
            case .progress(let progress): progress.title
            }
        }
    }

    /// Every choice other than "All" (of the filter in effect).
    var activeChoices: [ActiveChoice] {
        var choices = genres.map(ActiveChoice.genre)
        if fiction != .all { choices.append(.fiction(fiction)) }
        if let narrator { choices.append(.narrator(narrator)) }
        if length != .all { choices.append(.length(length)) }
        if progress != .all { choices.append(.progress(progress)) }
        return choices
    }

    /// Removes one chip's choice.
    mutating func clear(_ choice: ActiveChoice) {
        switch choice {
        case .genre(let name): genres.removeAll { $0 == name }
        case .fiction: fiction = .all
        case .narrator: narrator = nil
        case .length: length = .all
        case .progress: progress = .all
        }
    }

    // MARK: Remembered

    static let key = "listen.choices"

    static func stored(_ defaults: UserDefaults) -> AudiobookFilter {
        FilterOptions.stored(key, defaults) ?? AudiobookFilter()
    }

    func store(_ defaults: UserDefaults) { FilterOptions.store(self, Self.key, defaults) }
}
