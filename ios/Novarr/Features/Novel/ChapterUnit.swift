import Foundation

/// What a series' parts are called: comics go by issues, everything else by
/// chapters (a book's are named by their section titles, so its labels stay
/// as sent). Mirrors the website's App\Support\LibraryMedium wording.
enum ChapterUnit: Equatable, Sendable {
    case chapter, issue

    static func of(_ medium: String?) -> ChapterUnit {
        medium?.trimmingCharacters(in: .whitespaces).lowercased() == Medium.comic ? .issue : .chapter
    }

    /// "chapter" / "issue", in running text.
    var noun: String { self == .issue ? "issue" : "chapter" }
    /// "chapters" / "issues", in running text.
    var plural: String { noun + "s" }
    /// "Chapter" / "Issue", at the start of a label.
    var title: String { self == .issue ? "Issue" : "Chapter" }
    /// "Chapters" / "Issues": headers and buttons.
    var titlePlural: String { title + "s" }

    /// "1 issue", "12 chapters".
    func count(_ n: Int) -> String { n == 1 ? "1 \(noun)" : "\(n.formatted()) \(plural)" }

    /// The app's default label ("Chapter 3", or "Chapter" without a number)
    /// in this unit ("Issue 3"); a label the server sent stays as it is.
    func label(_ label: String, number: Double?) -> String {
        guard self != .chapter, label == ChapterRef.fallbackLabel(number) else { return label }
        return title + label.dropFirst(ChapterUnit.chapter.title.count)
    }
}

/// A run of issues the comic's numbering skips (`missing_issues` on the
/// series detail): issues `from` to `to`, `count` of them.
struct MissingIssues: Codable, Hashable, Sendable {
    var from: Int
    var to: Int
    var count: Int
}

/// The issue list with each missing run in its place (unit tested).
enum IssueList {
    enum Row: Hashable, Identifiable {
        case chapter(ChapterListItem)
        case missing(MissingIssues)

        var id: String {
            switch self {
            case .chapter(let chapter): "c\(chapter.id)"
            case .missing(let run): "m\(run.from)-\(run.to)"
            }
        }
    }

    /// `chapters` in the server's (ascending) order with each run placed
    /// before the first numbered chapter past it; runs past the last chapter
    /// go at the end. Unnumbered chapters keep their place.
    static func rows(_ chapters: [ChapterListItem], missing: [MissingIssues]) -> [Row] {
        var pending = missing.filter { $0.count > 0 && $0.to >= $0.from }.sorted { $0.from < $1.from }[...]
        var rows: [Row] = []
        rows.reserveCapacity(chapters.count + pending.count)
        for chapter in chapters {
            if let number = chapter.chapter {
                while let run = pending.first, Double(run.to) < number {
                    rows.append(.missing(run))
                    pending.removeFirst()
                }
            }
            rows.append(.chapter(chapter))
        }
        rows += pending.map(Row.missing)
        return rows
    }

    /// "Issue 7 is not in the library", "Issues 7–9 · 3 not in the library".
    static func text(_ run: MissingIssues) -> String {
        run.count == 1 && run.from == run.to
            ? "Issue \(run.from) is not in the library"
            : "Issues \(run.from)–\(run.to) · \(run.count) not in the library"
    }
}
