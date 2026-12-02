import Foundation

/// Books and audiobooks of one BOOK series (Skyward, Mistborn …) shown as
/// one tile in a list. Not to be confused with the app's "series", which is
/// any work (a novel, a manga). Pure, so it is unit tested.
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

    /// The Listen tab: audiobooks grouped by their series.
    static func audiobooks(_ items: [AudiobookSummary]) -> [Entry<AudiobookSummary>] {
        group(items, series: \.series, index: { index($0.seriesIndex) }, title: \.title)
    }

    /// Reading progress over a group's books: chapters read over chapters in all of them.
    static func readFraction(_ books: [NovelSummary]) -> Double {
        let total = books.reduce(0) { $0 + max($1.chaptersTotal, 0) }
        guard total > 0 else { return 0 }
        let read = books.reduce(0) { $0 + min(max($1.chaptersRead, 0), max($1.chaptersTotal, 0)) }
        return min(max(Double(read) / Double(total), 0), 1)
    }
}
