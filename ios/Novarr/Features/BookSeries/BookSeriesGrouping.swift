import Foundation

/// Books and audiobooks of one BOOK series (Skyward, Mistborn …) shown as
/// one tile in a list. Not to be confused with the app's "series", which is
/// any work (a novel, a manga). The Comics shelf shows a comic COLLECTION
/// (related comic series the owner put together) the same way, by the same
/// rules. Pure, so it is unit tested.
enum BookSeriesGrouping {
    /// One place in the displayed list: an item on its own, or a book series
    /// of two or more listed items.
    enum Entry<Item: Identifiable>: Identifiable {
        case single(Item)
        /// `name` is the series as its first listed member spells it;
        /// `items` are in series order.
        case group(name: String, items: [Item])

        var id: String {
            switch self {
            case .single(let item): "item:\(item.id)"
            case .group(let name, _): "series:\(BookSeriesGrouping.key(name) ?? name)"
            }
        }
    }

    /// The name series are compared by: trimmed, inner whitespace collapsed to
    /// one space, case folded. Nil for no name (nil, empty or only spaces).
    static func key(_ name: String?) -> String? {
        guard let name else { return nil }
        let words = name.split(whereSeparator: \.isWhitespace)
        guard !words.isEmpty else { return nil }
        return words.joined(separator: " ").lowercased()
    }

    /// A series name for display: trimmed, inner whitespace collapsed.
    static func displayName(_ name: String) -> String {
        name.split(whereSeparator: \.isWhitespace).joined(separator: " ")
    }

    /// `items` in their current order, with every series that has TWO OR MORE
    /// of them made one group, placed where its first member was, its members
    /// in series order (`order`). Everything else stays where it was.
    static func group<Item: Identifiable>(
        _ items: [Item],
        series: (Item) -> String?,
        index: (Item) -> Double?,
        title: (Item) -> String
    ) -> [Entry<Item>] {
        // How many listed items each series has.
        var counts: [String: Int] = [:]
        for item in items {
            if let key = key(series(item)) { counts[key, default: 0] += 1 }
        }
        // Each grouped series' members, in list order (sorted below).
        var members: [String: [(offset: Int, item: Item)]] = [:]
        for (offset, item) in items.enumerated() {
            if let key = key(series(item)), counts[key, default: 0] >= 2 {
                members[key, default: []].append((offset, item))
            }
        }
        var placed = Set<String>()
        var result: [Entry<Item>] = []
        result.reserveCapacity(items.count)
        for item in items {
            guard let key = key(series(item)), let group = members[key] else {
                result.append(.single(item))
                continue
            }
            // The group goes where its first member was; later members are already in it.
            guard placed.insert(key).inserted else { continue }
            let sorted = group.sorted { a, b in
                inOrder(index(a.item), title(a.item), a.offset, index(b.item), title(b.item), b.offset)
            }
            result.append(.group(name: displayName(series(item) ?? ""), items: sorted.map(\.item)))
        }
        return result
    }

    /// Series order: by number ascending, items without a number last, then by
    /// title (natural order: "Book 2" before "Book 10"), then as listed.
    static func inOrder(_ indexA: Double?, _ titleA: String, _ offsetA: Int,
                        _ indexB: Double?, _ titleB: String, _ offsetB: Int) -> Bool {
        switch (indexA, indexB) {
        case let (a?, b?) where a != b: return a < b
        case (_?, nil): return true
        case (nil, _?): return false
        default:
            let order = titleA.localizedStandardCompare(titleB)
            return order == .orderedSame ? offsetA < offsetB : order == .orderedAscending
        }
    }

    /// A position in a series as written: "1", "2.1", "0.5" (a whole number
    /// has no ".0"); nil without one.
    static func position(_ value: Double?) -> String? {
        guard let value, value.isFinite else { return nil }
        if value == value.rounded(), abs(value) < 1e15 { return String(Int64(value)) }
        return String(value)
    }

    /// An audiobook summary's series number (sent as text by the app's model).
    static func index(_ raw: String?) -> Double? {
        guard let raw = raw?.trimmingCharacters(in: .whitespacesAndNewlines), !raw.isEmpty,
              let value = Double(raw), value.isFinite else { return nil }
        return value
    }
}

extension BookSeriesGrouping {
    /// The Library's Books shelf: books grouped by their series.
    static func books(_ novels: [NovelSummary]) -> [Entry<NovelSummary>] {
        group(novels, series: { $0.isBook ? $0.series : nil }, index: \.seriesIndex, title: \.name)
    }

    /// The Library's Comics shelf: comics grouped by their collection (a
    /// comic's `series` is its collection's name, `seriesIndex` its place in it).
    static func comics(_ novels: [NovelSummary]) -> [Entry<NovelSummary>] {
        group(novels, series: { $0.isComic ? $0.series : nil }, index: \.seriesIndex, title: \.name)
    }

    /// The comics of the collection `name` in a library, in collection order
    /// (its screen); one that is left alone in it too.
    static func collection(_ name: String, in novels: [NovelSummary]) -> [NovelSummary] {
        guard let wanted = key(name) else { return [] }
        let members = novels.filter { $0.isComic && key($0.series) == wanted }
        guard case .group(_, let items)? = comics(members).first else { return members }
        return items
    }

    /// A comic's title on its collection's screen, without the collection's
    /// name in front ("Season 8"), which would push the rest off the cell.
    /// `name` as it is when it doesn't start with that name and a separator,
    /// or when what is left says too little: nothing, only marks, "(2019)".
    static func collectionTitle(_ name: String, in collection: String) -> String {
        let full = name.trimmingCharacters(in: .whitespacesAndNewlines)
        let prefix = collection.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !prefix.isEmpty,
              let start = full.range(of: prefix, options: [.anchored, .caseInsensitive]) else { return name }
        let rest = full[start.upperBound...]
        let isSeparator = { (c: Character) -> Bool in c.isWhitespace || ":-–—,".contains(c) }
        guard let next = rest.first, isSeparator(next) else { return name }
        let short = rest.drop(while: isSeparator)
        guard !short.hasPrefix("("), short.contains(where: { $0.isLetter || $0.isNumber }) else { return name }
        return String(short)
    }

    /// The Listen tab: audiobooks grouped by their series.
    static func audiobooks(_ items: [AudiobookSummary]) -> [Entry<AudiobookSummary>] {
        group(items, series: \.series, index: { index($0.seriesIndex) }, title: \.title)
    }

    /// Reading progress over a group's books or comics: chapters read over chapters in all of them.
    static func readFraction(_ books: [NovelSummary]) -> Double {
        let total = books.reduce(0) { $0 + max($1.chaptersTotal, 0) }
        guard total > 0 else { return 0 }
        let read = books.reduce(0) { $0 + min(max($1.chaptersRead, 0), max($1.chaptersTotal, 0)) }
        return min(max(Double(read) / Double(total), 0), 1)
    }
}

/// What a shared tile of the Library stands for, and its words: a book series
/// on Books, a collection of comics on Comics (where "series" is one comic,
/// so the group is never called one).
enum LibraryGroupKind: Equatable, Sendable {
    case bookSeries, comicCollection

    /// The shelf's series with this kind's groups made one entry each.
    func entries(_ novels: [NovelSummary]) -> [BookSeriesGrouping.Entry<NovelSummary>] {
        switch self {
        case .bookSeries: BookSeriesGrouping.books(novels)
        case .comicCollection: BookSeriesGrouping.comics(novels)
        }
    }

    /// "4 books", "4 series".
    func count(_ count: Int) -> String {
        switch self {
        case .bookSeries: "\(count) books"
        case .comicCollection: "\(count) series"
        }
    }

    /// The line under the tile's name: "4 SERIES", "4 SERIES · FINISHED".
    func caption(_ count: Int, finished: Bool) -> String {
        self.count(count).uppercased() + (finished ? " · FINISHED" : "")
    }

    /// The tile as VoiceOver reads it: "Buffy the Vampire Slayer, collection, 4 series".
    func label(_ name: String, count: Int) -> String {
        switch self {
        case .bookSeries: "\(name), series, \(self.count(count))"
        case .comicCollection: "\(name), collection, \(self.count(count))"
        }
    }

    var hint: String {
        switch self {
        case .bookSeries: "Opens the series"
        case .comicCollection: "Opens the collection"
        }
    }

    var selectTitle: String {
        switch self {
        case .bookSeries: "Select these books"
        case .comicCollection: "Select these series"
        }
    }
}
