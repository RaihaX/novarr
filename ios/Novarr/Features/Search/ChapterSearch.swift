import Foundation
import SwiftUI

/// Full-text search inside chapters (`GET /search`, meta `search`), for
/// Home's search ("In chapters") and a series' chapter search ("Search in the
/// text"): when a search may be sent, how pages add up, what is shown, and
/// where a result opens. The server allows 30 searches a minute, so one is
/// sent when the reader submits it, never while typing. Mirrors android
/// domain/ChapterSearch.kt.
enum ChapterSearch {
    static let minLength = 2
    /// The last page the server answers.
    static let maxPage = 1000
    /// The next page is fetched once a row this close to the end is on screen.
    static let nearEnd = 8

    static let scopeTitles = "Titles"
    static let scopeChapters = "In chapters"
    static let inTheText = "Search in the text"
    static let tooShort = "Type at least 2 characters."
    static let offline = "Searching in chapters needs your server."
    static let prompt = "Press search on the keyboard to look inside chapters."
    static let searching = "Searching…"

    static func nothingFound(_ query: String) -> String { "No chapters mention “\(query)”." }

    static func trimmed(_ typed: String) -> String { typed.trimmingCharacters(in: .whitespacesAndNewlines) }

    /// Under `minLength` characters, as the server counts them (code points), once trimmed: it would refuse it.
    static func isTooShort(_ typed: String) -> Bool { trimmed(typed).unicodeScalars.count < minLength }

    /// The server's own words for a refused search (422) and for too many (429); the app's usual text otherwise.
    static func message(_ error: APIError) -> String {
        if error.status == 422 || error.status == 429, let said = error.serverMessage, !trimmed(said).isEmpty { return said }
        return error.localizedDescription
    }

    /// The search last submitted (`query`, trimmed; empty before the first) and what came back so far.
    struct State: Equatable, Sendable {
        private(set) var query = ""
        private(set) var hits = PagedList<ChapterHit>()
        private(set) var loading = false
        private(set) var error: String?

        init(query: String = "") { self.query = ChapterSearch.trimmed(query) }

        var results: [ChapterHit] { hits.items }

        /// Whether this is the search for what is typed now.
        func isFor(_ typed: String) -> Bool { !query.isEmpty && query == ChapterSearch.trimmed(typed) }

        /// The page to ask for as the list nears its end; nil when there is none, one is on its way, or the last one failed.
        var nextPage: Int? {
            hits.canLoadMore && !loading && error == nil && hits.nextPage <= ChapterSearch.maxPage ? hits.nextPage : nil
        }

        /// Asking for a page: the next one, or a failed one again.
        mutating func asking() {
            loading = true
            error = nil
        }

        /// The answer for the page asked for; a chapter an earlier page already had is left out.
        mutating func received(_ answer: ChapterHitsPage) {
            hits.apply(page: hits.nextPage, items: answer.results, hasMore: answer.hasMore)
            loading = false
            error = nil
        }

        mutating func failed(_ message: String) {
            loading = false
            error = message
        }
    }

    /// What the results area shows.
    enum Display: Equatable {
        /// A line instead of results; `retry`: with "Try again".
        case note(String, retry: Bool = false)
        /// The results, then a page on its way (`loadingMore`) or why it did not come (`error`, with "Try again").
        case results([ChapterHit], loadingMore: Bool, error: String?)
    }

    /// What to show for `state` with `typed` in the field. Results stay only
    /// while the field holds the search they answer. `offline`: results
    /// already here stay readable, anything else needs the server.
    static func display(_ state: State, typed: String, offline: Bool) -> Display {
        let current = state.isFor(typed)
        if current, !state.results.isEmpty {
            return .results(state.results, loadingMore: state.loading, error: state.error)
        }
        if offline { return .note(Self.offline) }
        if isTooShort(typed) { return .note(tooShort) }
        if !current { return .note(prompt) }
        if state.loading { return .note(searching) }
        if let error = state.error { return .note(error, retry: true) }
        return .note(nothingFound(state.query))
    }

    // MARK: The excerpt

    /// The parts of the excerpt to show in bold: `matches` in order, without
    /// any that reach outside the text, and never half of a surrogate pair
    /// (the range grows to hold the whole character).
    static func boldRanges(_ hit: ChapterHit) -> [NSRange] {
        let text = hit.excerpt as NSString
        return HighlightMatcher.merge(hit.matches.compactMap { match in
            guard match.start >= 0, match.start < text.length,
                  match.length > 0, match.length <= text.length - match.start else { return nil }
            var start = match.start
            var end = match.start + match.length
            if splitsPair(text, at: start) { start -= 1 }
            if splitsPair(text, at: end) { end += 1 }
            return NSRange(location: start, length: end - start)
        })
    }

    private static func splitsPair(_ text: NSString, at index: Int) -> Bool {
        index > 0 && index < text.length
            && UTF16.isLeadSurrogate(text.character(at: index - 1)) && UTF16.isTrailSurrogate(text.character(at: index))
    }

    /// The excerpt with its matches in `bold`.
    static func excerptText(_ hit: ChapterHit, bold: Font) -> AttributedString {
        var text = AttributedString(hit.excerpt)
        for range in boldRanges(hit) {
            if let range = Range(range, in: text) { text[range].font = bold }
        }
        return text
    }

    // MARK: Opening a result

    /// Where a result opens: `text` is the excerpt from its first match on (so
    /// the reader lands on the match itself), `match` the matched words alone.
    struct Passage: Hashable, Sendable {
        var text: String
        var match: String
    }

    /// Nil when no text matched (only the title did, or the chapter has no text): the chapter then opens as usual.
    static func passage(_ hit: ChapterHit) -> Passage? {
        guard let first = boldRanges(hit).first else { return nil }
        let excerpt = hit.excerpt as NSString
        let match = trimmed(excerpt.substring(with: first))
        guard !match.isEmpty else { return nil }
        // The server ends a cut excerpt with " …", which is not in the chapter.
        var text = excerpt.substring(from: first.location)
        if text.hasSuffix("…") { text.removeLast() }
        return Passage(text: trimmed(text), match: match)
    }

    /// At the first match, as a look-up like a highlight; without one, the chapter as from its list.
    static func readerRoute(_ hit: ChapterHit) -> ReaderRoute {
        let passage = passage(hit)
        return ReaderRoute(novelId: hit.novel.id, chapterId: hit.chapter.id, offerLatest: passage == nil,
                           passage: passage, manga: hit.novel.isPaged)
    }
}
