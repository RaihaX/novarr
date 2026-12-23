import Foundation
import Observation

/// Runs searches inside chapters for a screen: the whole library, or series `novelId` only.
@MainActor
@Observable
final class ChapterSearchModel {
    private(set) var state = ChapterSearch.State()
    private let novelId: Int?
    @ObservationIgnored private var task: Task<Void, Never>?

    init(novelId: Int? = nil) {
        self.novelId = novelId
    }

    /// The search key was pressed. Too short: nothing is sent (the hint shows).
    func submit(_ typed: String, app: AppModel) {
        guard !ChapterSearch.isTooShort(typed) else { return }
        task?.cancel()
        state = ChapterSearch.State(query: typed)
        ask(app: app)
    }

    /// The list nears its end: the next page, if there is one to ask for.
    func loadMore(app: AppModel) {
        if state.nextPage != nil { ask(app: app) }
    }

    /// "Try again": the page that failed, once more.
    func retry(app: AppModel) {
        if state.error != nil { ask(app: app) }
    }

    private func ask(app: AppModel) {
        state.asking()
        task = Task { await fetch(app: app) }
    }

    /// Offline no search is sent: the server is looked for (its public meta),
    /// and the search goes out only once that has answered.
    private func fetch(app: AppModel) async {
        if !app.isReachable { await app.refreshMeta() }
        // A newer search took over: the state is that one's.
        guard !Task.isCancelled else { return }
        guard let client = app.client, app.isReachable else {
            state.failed(ChapterSearch.offline)
            return
        }
        do {
            let answer = try await client.searchChapters(state.query, novelId: novelId, page: state.hits.nextPage)
            app.noteSuccess()
            guard !Task.isCancelled else { return }
            state.received(answer)
        } catch {
            guard !Task.isCancelled else { return }
            let error = APIError.from(error)
            // A search that takes too long says nothing about the server being away.
            if error != .timedOut { app.noteFailure(error) }
            state.failed(ChapterSearch.message(error))
        }
    }
}
