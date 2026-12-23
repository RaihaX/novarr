import Foundation
import Observation

/// A BOOK series' page (`BookSeriesRoute`): shown at once from the members
/// the list had, then replaced by the server's full picture
/// (`GET /series?name=`), which is saved for offline. A 404 (no work of that
/// series, or a server before series pages) keeps the local members; so does
/// any other failure, with a quiet line only when the server can't be reached.
@MainActor
@Observable
final class BookSeriesModel {
    let name: String
    private(set) var detail: BookSeriesDetail
    /// The server's answer (or its saved copy) is shown.
    private(set) var loadedFromServer = false
    private(set) var loading = false
    /// The last load could not reach the server.
    private(set) var unreachable = false
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()

    init(route: BookSeriesRoute) {
        name = BookSeriesGrouping.displayName(route.name)
        detail = Self.local(name: name, books: route.books, audiobooks: route.audiobooks)
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        loading = true
        defer { loading = false }
        let name = name
        let result = await app.load(Self.cacheKey(name)) { try await $0.bookSeries(name: name) }
        guard !Task.isCancelled, !result.wasCancelled else { return }
        if let error = result.error, error.status == 404 {
            // Nothing (more) to show from the server: the members from the list stay.
            unreachable = false
            retry.fetchFailed = false
            return
        }
        if let value = result.value {
            detail = Self.merged(value, over: detail)
            loadedFromServer = true
        }
        unreachable = result.error?.isConnectivity == true
        retry.fetchFailed = unreachable
    }

    /// Where the server's answer is saved for offline, per series.
    nonisolated static func cacheKey(_ name: String) -> OfflineStore.Key {
        let key = BookSeriesGrouping.key(name) ?? "untitled"
        let slug = key.unicodeScalars
            .map { CharacterSet.alphanumerics.contains($0) && $0.isASCII ? String($0) : "-" }
            .joined()
        return .custom("book-series/\(slug.prefix(120)).json")
    }

    /// The server's series over what was shown: a blank name keeps the local
    /// one, and no entries at all keep the local members.
    nonisolated static func merged(_ server: BookSeriesDetail, over local: BookSeriesDetail) -> BookSeriesDetail {
        var result = server
        if result.name.isEmpty { result.name = local.name }
        if result.entries.isEmpty { result.entries = local.entries }
        if result.author == nil { result.author = local.author }
        return result
    }

    // MARK: From the list's members

    /// The series as far as the list knows it: one entry per book (with its
    /// audiobooks), one per audiobook not already under a book, in series order.
    nonisolated static func local(name: String, books: [NovelSummary], audiobooks: [AudiobookSummary]) -> BookSeriesDetail {
        var entries: [(entry: BookSeriesEntry, offset: Int)] = []
        var covered = Set<Int>()
        for book in books {
            let parts = book.audiobookParts.map { part in
                AudiobookSummary(id: part.id, novelId: book.id, title: part.title ?? book.name, author: book.author,
                                 coverUrl: book.coverUrl, durationMs: part.durationMs,
                                 foreignLanguage: part.foreignLanguage)
            }
            covered.formUnion(parts.map(\.id))
            entries.append((BookSeriesEntry(position: book.seriesIndex, title: book.name, author: book.author,
                                            coverUrl: book.coverUrl, inLibrary: true, novel: book, audiobooks: parts),
                            entries.count))
        }
        for audiobook in audiobooks where !covered.contains(audiobook.id) {
            entries.append((BookSeriesEntry(position: BookSeriesGrouping.index(audiobook.seriesIndex),
                                            title: audiobook.title, author: audiobook.authorOrNil,
                                            coverUrl: audiobook.coverUrl, inLibrary: true, audiobooks: [audiobook]),
                            entries.count))
        }
        let sorted = entries.sorted { a, b in
            BookSeriesGrouping.inOrder(a.entry.position, a.entry.title, a.offset,
                                       b.entry.position, b.entry.title, b.offset)
        }.map(\.entry)
        return BookSeriesDetail(name: name, author: sharedAuthor(sorted.compactMap(\.author)), entries: sorted)
    }

    /// The author every member names (ignoring case), or nil when they differ or none does.
    nonisolated static func sharedAuthor(_ authors: [String]) -> String? {
        let names = authors.compactMap(BookSeriesDetail.text)
        guard let first = names.first,
              names.allSatisfy({ $0.caseInsensitiveCompare(first) == .orderedSame }) else { return nil }
        return first
    }
}

extension BookSeriesEntry {
    /// The author to show on the row: only when it differs from the series' own.
    func shownAuthor(seriesAuthor: String?) -> String? {
        guard let author else { return nil }
        guard let seriesAuthor else { return author }
        return author.caseInsensitiveCompare(seriesAuthor) == .orderedSame ? nil : author
    }

    /// What to search Requests for: the server's query, else the title and author.
    var requestText: String {
        requestQuery ?? [title, author].compactMap { $0 }.joined(separator: " ")
    }
}

extension BookSeriesDetail {
    /// "4 books · Complete", "Ongoing", or nil when neither is known.
    var factsLine: String? {
        var parts: [String] = []
        if let booksCount, booksCount > 0 { parts.append(booksCount == 1 ? "1 book" : "\(booksCount) books") }
        if let completed { parts.append(completed ? "Complete" : "Ongoing") }
        return parts.isEmpty ? nil : parts.joined(separator: " · ")
    }
}
