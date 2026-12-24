import Foundation

/// The rules of the "Series by author" screen: its wording, the find field
/// and the rows of the list. Pure, so it is unit tested. The find rule is the
/// website's (resources/views/series/authors.blade.php).
enum SeriesByAuthor {
    static let title = "Series by author"
    static let nothingMatches = "Nothing matches."
    static let emptyLibrary = "No book series in your library yet."
    static let unsupported = "This server can't list series by author yet — update Novarr."

    // MARK: Wording

    /// "3 of 9", "4 books", "3 of 9 · 1 by this author" (a co-written series).
    static func line(_ series: AuthorSeries) -> String {
        [series.known ? of(series) : books(series.held), theirs(series)].compactMap { $0 }.joined(separator: " · ")
    }

    /// The same for VoiceOver: "3 of 9 in your library, 1 by this author".
    static func spokenLine(_ series: AuthorSeries) -> String {
        [series.known ? "\(of(series)) in your library" : books(series.held), theirs(series)]
            .compactMap { $0 }.joined(separator: ", ")
    }

    private static func of(_ series: AuthorSeries) -> String {
        "\(series.held.formatted()) of \(series.listed.formatted())"
    }

    private static func books(_ count: Int) -> String { count == 1 ? "1 book" : "\(count.formatted()) books" }

    private static func theirs(_ series: AuthorSeries) -> String? {
        series.theirs < series.works ? "\(series.theirs.formatted()) by this author" : nil
    }

    /// The library has every book of the series.
    static func isComplete(_ series: AuthorSeries) -> Bool { series.known && series.held == series.listed }

    /// "1,017 series" ("1 series" for one).
    static func seriesCount(_ count: Int) -> String { "\(count.formatted()) series" }

    /// "1,017 series · 541 authors".
    static func totalsLine(_ totals: SeriesTotals) -> String {
        "\(seriesCount(totals.series)) · \(totals.authors.formatted()) \(totals.authors == 1 ? "author" : "authors")"
    }

    // MARK: Find

    /// A name as the find field compares it: lower case, no accents, straight
    /// quotes, whitespace collapsed and trimmed.
    static func fold(_ text: String) -> String {
        var result = String.UnicodeScalarView()
        var pendingSpace = false
        for scalar in text.lowercased().decomposedStringWithCanonicalMapping.unicodeScalars {
            if (0x0300...0x036F).contains(scalar.value) { continue }
            if scalar.properties.isWhitespace {
                pendingSpace = !result.isEmpty
                continue
            }
            if pendingSpace {
                result.append(" ")
                pendingSpace = false
            }
            if let written = whole[scalar] {
                result.append(contentsOf: written.unicodeScalars)
            } else {
                result.append(scalar)
            }
        }
        return String(result)
    }

    /// The letters decomposing leaves whole, and a phone keyboard's curly quotes.
    private static let whole: [Unicode.Scalar: String] = [
        "ł": "l", "ø": "o", "đ": "d", "ß": "ss", "æ": "ae", "œ": "oe",
        "‘": "'", "’": "'", "“": "\"", "”": "\"",
    ]

    /// The authors with their names folded once, so a keystroke only compares.
    struct Index: Sendable {
        private struct Entry: Sendable {
            let author: SeriesAuthor
            let name: String
            let series: [String]
        }

        private let entries: [Entry]

        init(_ authors: [SeriesAuthor]) {
            entries = authors.map { author in
                Entry(author: author, name: SeriesByAuthor.fold(author.name),
                      series: author.series.map { SeriesByAuthor.fold($0.name) })
            }
        }

        /// The authors the query names with all their series, else the series
        /// it names under their authors. An empty query: everything.
        func find(_ query: String) -> [SeriesAuthor] {
            let wanted = SeriesByAuthor.fold(query)
            return entries.compactMap { (entry: Entry) -> SeriesAuthor? in
                var author = entry.author
                if !wanted.isEmpty, !Self.contains(entry.name, wanted) {
                    author.series = zip(entry.author.series, entry.series)
                        .filter { Self.contains($0.1, wanted) }.map(\.0)
                }
                return author.series.isEmpty ? nil : author
            }
        }

        private static func contains(_ name: String, _ wanted: String) -> Bool {
            name.range(of: wanted, options: .literal) != nil
        }
    }

    // MARK: Rows

    /// One row of the list. Flat (a heading, then its series), so that a long
    /// list stays lazy.
    struct Row: Identifiable, Hashable, Sendable {
        /// The same series is under each of its authors: both keys.
        struct ID: Hashable, Sendable {
            var author: String
            /// Nil for the author's heading.
            var series: String?
        }

        enum Content: Hashable, Sendable {
            /// `known`: somebody, with a page of their own; false for "Unknown author".
            case author(name: String, count: Int, known: Bool)
            /// `last`: no divider under it.
            case series(AuthorSeries, last: Bool)
        }

        var id: ID
        var content: Content
    }

    static func rows(_ authors: [SeriesAuthor]) -> [Row] {
        var rows: [Row] = []
        for author in authors {
            rows.append(Row(id: .init(author: author.key, series: nil),
                            content: .author(name: author.name, count: author.series.count,
                                             known: !author.key.isEmpty)))
            for (offset, series) in author.series.enumerated() {
                rows.append(Row(id: .init(author: author.key, series: series.key),
                                content: .series(series, last: offset == author.series.count - 1)))
            }
        }
        return rows
    }
}
