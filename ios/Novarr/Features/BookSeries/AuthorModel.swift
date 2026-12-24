import CryptoKit
import Foundation
import Observation

/// An author's page (`AuthorRoute`): the saved copy first, then the server's
/// answer, which is saved for offline per asked author. The owner's Add and
/// Add all need the server: they are never queued.
@MainActor
@Observable
final class AuthorModel {
    /// The author field asked for, maybe several people: the page is the first one's.
    let asked: String
    /// Nil until there is something to show.
    private(set) var page: AuthorPage.Page?
    /// The library has nothing by this author: the server's words for it.
    private(set) var unknown: String?
    /// Why there is nothing to show.
    private(set) var failure: String?
    private(set) var fromCache = false
    /// The series whose books show (`AuthorPage.Card.id`), and whether the
    /// minor ones do: kept here, so scrolling away keeps them.
    private(set) var expanded: Set<String> = []
    private(set) var minorShown = false
    /// Books being added (`AuthorPage.Entry.id`) and series being added whole (`AuthorPage.Card.id`).
    private(set) var adding: Set<String> = []
    /// The series Add all asks about.
    var confirming: AuthorPage.Card?
    /// A line for the toast, which clears it once shown.
    var notice: String?
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()

    init(route: AuthorRoute) {
        asked = BookSeriesDetail.text(route.author) ?? ""
    }

    var title: String { page?.name ?? asked }

    var rows: [AuthorPage.Row] {
        page.map { AuthorPage.rows($0, expanded: expanded, minorShown: minorShown) } ?? []
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        let asked = asked
        let key = Self.cacheKey(asked)
        if page == nil, let cached = await app.cached(AuthorCatalogueAnswer.self, key), !Task.isCancelled {
            show(AuthorPage.page(cached, asked: asked))
            fromCache = true
        }
        let result = await app.load(key) { try await $0.authorCatalogue(author: asked) }
        guard !Task.isCancelled, !result.wasCancelled else { return }
        if let error = result.error, error.status == 404 {
            // Nothing by them any more, or a server without the page: a saved copy would be of what is gone.
            let nobody = error.code == AuthorPage.unknownAuthorCode
            show(nil)
            fromCache = false
            unknown = nobody ? Requests.message(error) : nil
            failure = nobody ? nil : AuthorPage.unsupported
            retry.fetchFailed = false
            return
        }
        // A failed fetch's saved copy only where there is nothing: what is shown may be newer (an Add).
        if let value = result.value, !result.fromCache || page == nil { show(AuthorPage.page(value, asked: asked)) }
        unknown = nil
        fromCache = page != nil && result.error != nil
        failure = page != nil ? nil : (result.error?.localizedDescription ?? "Couldn't load this author.")
        retry.fetchFailed = result.error != nil
    }

    private func show(_ new: AuthorPage.Page?) {
        if new != page { page = new }
    }

    func toggleBooks(_ card: AuthorPage.Card) {
        if expanded.remove(card.id) == nil { expanded.insert(card.id) }
    }

    func toggleMinor() { minorShown.toggle() }

    // MARK: The owner's Add

    /// The book onto the wanted list.
    func add(_ entry: AuthorPage.Entry, app: AppModel) async {
        await send(entry.id, app: app) { client in
            let answer = try await client.addWanted(title: entry.title, author: entry.author, coverURL: entry.coverURL)
            app.noteSuccess()
            if let page { show(AuthorPage.added(page, entryID: entry.id, label: answer.label)) }
            notice = answer.message ?? answer.label ?? AuthorPage.onWantedList
        }
    }

    /// Add all, once confirmed: the series' missing books onto the wanted list.
    func addAll(_ card: AuthorPage.Card, app: AppModel) async {
        confirming = nil
        guard let name = page?.name, let hardcoverID = card.hardcoverID else { return }
        await send(card.id, app: app) { client in
            let answer = try await client.addWantedSeries(author: name, hardcoverID: hardcoverID)
            app.noteSuccess()
            notice = answer.message ?? AuthorPage.addedAll
            // The button waits for the new figures.
            await load(app: app)
        }
    }

    private func send(_ id: String, app: AppModel, _ work: @MainActor (APIClient) async throws -> Void) async {
        guard let client = app.client, adding.insert(id).inserted else { return }
        defer { adding.remove(id) }
        do {
            try await work(client)
        } catch {
            let error = APIError.from(error)
            guard error != .cancelled else { return }
            app.noteFailure(error)
            notice = Requests.message(error)
            // The book arrived, or the author turned out uncertain, since the page was loaded: show it so.
            if error.code == AuthorPage.inLibraryCode || error.code == AuthorPage.uncertainCode { await load(app: app) }
        }
    }

    /// Where the answer is saved for offline, by the author asked for
    /// (compared as series names are). Hashed: a field of many names, or in
    /// another script, makes too long a file name, and a cut one could be
    /// somebody else's.
    nonisolated static func cacheKey(_ author: String) -> OfflineStore.Key {
        let name = BookSeriesGrouping.key(author) ?? ""
        let hash = SHA256.hash(data: Data(name.utf8)).map { String(format: "%02x", $0) }.joined()
        return .custom("author-catalogue/\(hash).json")
    }
}
