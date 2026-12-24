import Foundation
import Observation

/// The "Series by author" screen (`SeriesByAuthorRoute`): the saved copy
/// first, then the server's answer, which is saved for offline. A 404 is a
/// server from before the list.
@MainActor
@Observable
final class SeriesByAuthorModel {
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

    /// There is something to find in, or about to be.
    var offersFind: Bool {
        guard let answer else { return failure == nil }
        return answer.totals.series > 0
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        let key = Self.cacheKey
        if answer == nil, let cached = await app.cached(SeriesAuthors.self, key), !Task.isCancelled {
            show(cached)
            fromCache = true
        }
        let result = await app.load(key) { try await $0.seriesByAuthor() }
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

    /// Where the answer is saved for offline.
    nonisolated static let cacheKey = OfflineStore.Key.custom("series-by-author/all.json")
}
