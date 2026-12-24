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
    /// How often this screen changed the wanted list: an answer asked for before the last change is not shown.
    @ObservationIgnored private var changes = 0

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
            let built = await Self.build(cached, asked: asked, shown: nil)
            // Another load may have been quicker.
            if page == nil, !Task.isCancelled {
                page = built.page
                fromCache = true
            }
        }
        var result: Loaded<AuthorCatalogueAnswer>
        var before: Int
        repeat {
            before = changes
            result = await app.load(key) { try await $0.authorCatalogue(author: asked) }
            guard !Task.isCancelled, !result.wasCancelled else { return }
            // A failed fetch's saved copy only where there is nothing: what is shown may be newer (an Add).
            if let value = result.value, !result.fromCache || page == nil {
                let built = await Self.build(value, asked: asked, shown: page)
                if changes == before, page == nil || !(built.same || result.fromCache) { page = built.page }
            }
            // Something was added meanwhile: this answer would bring its Add back.
        } while result.error == nil && changes != before
        if let error = result.error, error.status == 404, error.code == AuthorPage.unknownAuthorCode {
            // Nothing by them any more: a saved copy would be of books that are gone.
            page = nil
            fromCache = false
            unknown = Requests.message(error)
            failure = nil
            retry.fetchFailed = false
            await app.removeCached(key)
            return
        }
        // Any other 404 is a server from before the page: said only where there is nothing to show.
        let unsupported = page == nil && result.error?.status == 404
        unknown = nil
        fromCache = page != nil && result.error != nil
        failure = page != nil ? nil : unsupported ? AuthorPage.unsupported
            : (result.error?.localizedDescription ?? "Couldn't load this author.")
        // A 404 is the server's answer, not a lost connection: no offline note over the saved copy, as on Android.
        retry.fetchFailed = result.error != nil && result.error?.status != 404
    }

    /// The answer's page, and whether it is the one `shown`. Off the main
    /// actor: a prolific author's answer is several MB.
    nonisolated private static func build(_ answer: AuthorCatalogueAnswer, asked: String,
                                          shown: AuthorPage.Page?) async -> (page: AuthorPage.Page, same: Bool) {
        await Task.detached(priority: .userInitiated) { () -> (page: AuthorPage.Page, same: Bool) in
            let page = AuthorPage.page(answer, asked: asked)
            return (page: page, same: page == shown)
        }.value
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
            changes += 1
            if let page { self.page = AuthorPage.added(page, entryID: entry.id, label: answer.label) }
            notice = answer.message ?? answer.label ?? AuthorPage.onWantedList
        }
    }

    /// Add all, once confirmed: the series' missing books onto the wanted list.
    func addAll(_ card: AuthorPage.Card, app: AppModel) async {
        confirming = nil
        guard let name = page?.name, let hardcoverID = card.hardcoverID else { return }
        await send(card.id, app: app) { client in
            do {
                // Refused too: a page asked for before may not show why.
                defer { changes += 1 }
                let answer = try await client.addWantedSeries(author: name, hardcoverID: hardcoverID)
                app.noteSuccess()
                notice = answer.message ?? AuthorPage.addedAll
            } catch {
                let error = APIError.from(error)
                let answered = error.status.map { (status: Int) -> Bool in AuthorPage.isAnswer(status: status) } ?? false
                guard error != .cancelled, !answered else { throw error }
                // No answer, or only a gateway's: some may have been added. The load finds out whether the server is there.
                notice = AuthorPage.addAllNoAnswer
            }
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
