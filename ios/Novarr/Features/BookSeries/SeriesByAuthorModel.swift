import Foundation
import Observation

/// The "Series by author" screen (`SeriesByAuthorRoute`): the saved copy
/// first, then the server's answer, which is saved for offline per asked
/// author. A 404 is a server from before the list.
@MainActor
@Observable
final class SeriesByAuthorModel {
    /// The author field asked for; nil: everybody.
    let asked: String?
    private(set) var answer: SeriesAuthors?
    /// What the list shows: the answer, narrowed by the find field.
    private(set) var rows: [SeriesByAuthor.Row] = []
    private(set) var fromCache = false
    /// Why there is nothing to show.
    private(set) var failure: String?
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()
    var search = "" {
        didSet { if search != oldValue { find() } }
    }
    @ObservationIgnored private var index = SeriesByAuthor.Index([])

    init(route: SeriesByAuthorRoute) {
        asked = BookSeriesDetail.text(route.author)
    }

    /// Everybody is listed (or about to be), so there is something to find in.
    var offersFind: Bool {
        guard let answer else { return asked == nil && failure == nil }
        return !answer.filtered && answer.totals.series > 0
    }

    /// The name asked, when the library has nobody of that name.
    var notFound: String? {
        guard let answer, !answer.filtered else { return nil }
        return answer.author
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        let asked = asked
        let key = Self.cacheKey(asked)
        if answer == nil, let cached = await app.cached(SeriesAuthors.self, key), !Task.isCancelled {
            show(cached)
            fromCache = true
        }
        let result = await app.load(key) { try await $0.seriesByAuthor(author: asked) }
        guard !Task.isCancelled, !result.wasCancelled else { return }
        if result.error?.status == 404 {
            show(nil)
            fromCache = false
            failure = SeriesByAuthor.unsupported
            retry.fetchFailed = false
            return
        }
        if let value = result.value { show(value) }
        fromCache = answer != nil && result.error != nil
        failure = answer != nil ? nil : (result.error?.localizedDescription ?? "Couldn't load your series.")
        retry.fetchFailed = result.error != nil
    }

    private func show(_ new: SeriesAuthors?) {
        guard new != answer else { return }
        answer = new
        index = SeriesByAuthor.Index(new?.authors ?? [])
        find()
    }

    private func find() {
        rows = SeriesByAuthor.rows(index.find(search))
    }

    /// Where the answer is saved for offline: per asked author, or the whole
    /// list. Anything but plain letters and digits is written as its code, so
    /// that two names in another script never share a file.
    nonisolated static func cacheKey(_ author: String?) -> OfflineStore.Key {
        guard let name = BookSeriesGrouping.key(author) else { return .custom("series-by-author/all.json") }
        let slug = name.unicodeScalars.map { (scalar: Unicode.Scalar) -> String in
            if scalar == " " { return "-" }
            return scalar.isASCII && CharacterSet.alphanumerics.contains(scalar)
                ? String(scalar) : "_" + String(scalar.value, radix: 16)
        }.joined()
        return .custom("series-by-author/author-\(slug.prefix(200)).json")
    }
}
