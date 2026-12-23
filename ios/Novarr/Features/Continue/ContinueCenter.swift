import Foundation
import Observation
import SwiftUI
import WidgetKit
import os

/// Where the widget and the Shortcuts actions lead, for the root view.
enum ContinueRoute: Equatable, Sendable {
    case reader(ReaderRoute)
    case player(Int)
}

/// Between the app and what iOS shows of it outside: keeps the Continue
/// widget's snapshot up to date and carries out `novarr://` links and the
/// Shortcuts actions. One for the app, tied to the app's own `AppModel`
/// (`attach`); calls about any other (the tests') are ignored.
@MainActor
@Observable
final class ContinueCenter {
    static let shared = ContinueCenter()

    /// How much of the network a look at what is in progress may use.
    enum Freshness: Sendable {
        /// None: what this device has saved.
        case saved
        /// The server, if it answers soon (`SavedCopyGrace`): someone is waiting.
        case quick
        /// The server, for as long as a request takes.
        case fresh
    }

    /// What was asked for last. Told apart by `number`: the same can be asked for twice.
    struct Arrival: Equatable, Sendable {
        var number: Int
        var route: ContinueRoute
    }

    /// Where to go, until the root view has gone there (`consumeRoute`).
    private(set) var route: ContinueRoute?
    /// As `route`, but it stays, for screens that have to make way.
    private(set) var arrival: Arrival?

    @ObservationIgnored private weak var app: AppModel?
    @ObservationIgnored private let store: ContinueSnapshotStore
    @ObservationIgnored private let coverImage: @Sendable (URL) async -> UIImage?
    @ObservationIgnored private let reloadWidget: @MainActor () -> Void
    /// The wait that gathers changes into one refresh.
    @ObservationIgnored private let settle: Duration
    @ObservationIgnored private var refreshing: Task<Void, Never>?
    @ObservationIgnored private var gathering: Task<Void, Never>?
    @ObservationIgnored private var gathered = Freshness.saved
    @ObservationIgnored private var fetchedAt: ContinuousClock.Instant?
    /// What was read last here (nil: not looked up yet for this session).
    @ObservationIgnored private var recent: RecentReading?
    @ObservationIgnored private let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "Continue")

    /// While reading, the server is asked at most this often; leaving the app always asks.
    static let fetchSpacing: Duration = .seconds(60)
    /// The cover's longer side in pixels: enough for the medium widget at 3x.
    static let coverPixels: CGFloat = 420

    init(store: ContinueSnapshotStore = .shared, settle: Duration = .seconds(2),
         coverImage: @escaping @Sendable (URL) async -> UIImage? = {
             await CoverCache.shared.image(for: $0, maxPixel: ContinueCenter.coverPixels)
         },
         reloadWidget: @escaping @MainActor () -> Void = {
             WidgetCenter.shared.reloadTimelines(ofKind: ContinueSnapshotStore.widgetKind)
         }) {
        self.store = store
        self.settle = settle
        self.coverImage = coverImage
        self.reloadWidget = reloadWidget
    }

    // MARK: Following the app

    func attach(_ app: AppModel) {
        self.app = app
        sessionChanged(app)
    }

    /// Signed in or out, or another server: the last one's snapshot goes at once.
    func sessionChanged(_ app: AppModel) {
        guard self.app === app else { return }
        route = nil
        fetchedAt = nil
        recent = nil
        let owner = Self.owner(app)
        if owner == nil || store.read().map({ $0.owner != owner }) ?? false { clear() }
        if owner != nil { Task { await refresh(.saved) } }
    }

    /// A read-state write was made on this device.
    func recorded(_ kind: PendingWrite.Kind, novelId: Int?, in app: AppModel) async {
        guard self.app === app, let novelId, let store = app.store else { return }
        var now = await recentReading(app)
        now.add(kind, novelId: novelId, at: Date())
        guard now != recent, app.store === store else { return }
        recent = now
        await store.save(now, as: RecentReading.key)
    }

    private func recentReading(_ app: AppModel) async -> RecentReading {
        if let recent { return recent }
        let store = app.store
        let saved = await app.cached(RecentReading.self, RecentReading.key) ?? RecentReading()
        // Looked up twice at once, or for a session that is over: the first stands.
        if recent == nil, app.store === store { recent = saved }
        return recent ?? saved
    }

    /// Reading progress went to the server (or was kept for later).
    func readingChanged(_ app: AppModel) {
        guard self.app === app else { return }
        // Sent writes are the server's to tell; too soon to ask again, leaving the app will.
        if app.pendingWrites == 0, let fetchedAt, ContinuousClock.now - fetchedAt < Self.fetchSpacing { return }
        gather(app.pendingWrites == 0 ? .fresh : .saved)
    }

    /// A listening position was recorded on this device: no need to ask the server.
    func listeningChanged(_ app: AppModel) {
        guard self.app === app else { return }
        gather(.saved)
    }

    private func gather(_ freshness: Freshness) {
        if freshness == .fresh { gathered = .fresh }
        guard gathering == nil else { return }
        gathering = Task {
            try? await Task.sleep(for: settle)
            gathering = nil
            let freshness = gathered
            gathered = .saved
            await refresh(freshness)
        }
    }

    // MARK: The snapshot

    /// Rewrites the widget's snapshot, one refresh after another.
    func refresh(_ freshness: Freshness) async {
        let last = refreshing
        let task = Task {
            await last?.value
            await publish(freshness)
        }
        refreshing = task
        // Called off (iOS ends a background refresh): so are the requests.
        await withTaskCancellationHandler { await task.value } onCancel: { task.cancel() }
    }

    private func publish(_ freshness: Freshness) async {
        guard let app, let owner = Self.owner(app), !Task.isCancelled else { return }
        if freshness == .fresh { fetchedAt = .now }
        let reading = await reading(app, freshness)
        let listening = await listening(app, freshness)
        // Neither could be read (offline with nothing saved): what is shown stays.
        guard Self.owner(app) == owner, reading.known || listening.known else { return }
        guard let latest = ContinueRule.latest(reading.found, listening.found) else { return clear() }
        let snapshot = ContinueSnapshot(latest, owner: owner)
        let before = store.read()
        await write(snapshot, coverUrl: latest.coverUrl, owner: owner, unless: before)
    }

    private func write(_ snapshot: ContinueSnapshot, coverUrl: URL?, owner: String, unless before: ContinueSnapshot?) async {
        var snapshot = snapshot
        var cover: Data?
        if let name = snapshot.cover, let coverUrl, !store.hasCover(name) {
            cover = await coverImage(coverUrl)?.jpegData(compressionQuality: 0.8)
            // Not to be had now: shown without, and tried again next time.
            if cover == nil { snapshot.cover = nil }
        }
        // Signed out while the cover was on its way.
        guard let app, Self.owner(app) == owner, snapshot != before else { return }
        do {
            try store.write(snapshot, cover: cover)
            reloadWidget()
        } catch {
            log.error("Couldn't save what the widget shows: \(error.localizedDescription, privacy: .public)")
        }
    }

    private func clear() {
        if store.remove() { reloadWidget() }
    }

    /// Nil without a session (no server yet, or signed out).
    private static func owner(_ app: AppModel) -> String? {
        app.client == nil || app.needsSignIn ? nil : ContinueSnapshot.digest(app.sessionID)
    }

    // MARK: What is in progress

    private func reading(_ app: AppModel, _ freshness: Freshness) async -> (known: Bool, found: ContinueRule.Reading?) {
        let asked = Date()
        let feed: (value: HomeFeed, fresh: Bool)? = await load(app, .home, freshness) { try await $0.home() }
        let items = await HomeModel.applyingUnsentReading(feed?.value.continueReading ?? [], app: app)
        var unsent: [Int: Date] = [:]
        if let first = items.first { unsent[first.novel.id] = await app.unsentWriteTimes(novelId: first.novel.id).max() }
        var found = ContinueRule.reading(items, unsent: unsent)
        let here = await recentReading(app)
        if feed?.fresh == true, app.pendingWrites == 0, here.writes.allSatisfy({ $0.recordedAt < asked }) {
            // The server knows all of it: its answer stands from now on, but for the time.
            if !here.writes.isEmpty, recent == here {
                recent = here.settled
                await app.store?.save(here.settled, as: RecentReading.key)
            }
        } else if let at = here.readAt, at > (found?.at ?? .distantPast), let item = await item(here, in: items, app) {
            found = ContinueRule.Reading(item: item, at: at)
        }
        found = here.dated(found)
        return (feed != nil || found != nil, found)
    }

    private func item(_ here: RecentReading, in items: [ContinueItem], _ app: AppModel) async -> ContinueItem? {
        guard let id = here.novelId else { return nil }
        let chapters = await app.cached([ChapterListItem].self, .chapters(id)) ?? []
        if let known = items.first(where: { $0.novel.id == id }) { return here.item(known, novel: nil, chapters: chapters) }
        var novel = await app.cached([NovelSummary].self, .novels)?.first { $0.id == id }
        if novel == nil { novel = await app.cached(NovelDetail.self, .novel(id))?.summary }
        return here.item(nil, novel: novel, chapters: chapters)
    }

    private func listening(_ app: AppModel, _ freshness: Freshness) async -> (known: Bool, found: ContinueRule.Listening?) {
        // Not known yet right after a launch: then the saved list tells.
        guard app.serverMeta?.audiobooks != false else { return (false, nil) }
        let offered = app.serverMeta?.audiobooks == true
        let answer: (value: [AudiobookSummary], fresh: Bool)? =
            await load(app, HomeModel.listeningKey, offered ? freshness : .saved) { try await $0.continueListening() }
        let items = answer?.value
        let loaded = app.listening.nowPlaying?.detail.summary
        let records = await app.listening.latestRecords(Set((items ?? []).map(\.id) + [loaded?.id].compactMap { $0 }).sorted())
        return (items != nil || loaded != nil, ContinueRule.listening(items ?? [], records: records, loaded: loaded))
    }

    private func load<Value: Codable & Sendable>(_ app: AppModel, _ key: OfflineStore.Key, _ freshness: Freshness,
                                                 _ fetch: @escaping @Sendable (APIClient) async throws -> Value) async
        -> (value: Value, fresh: Bool)? {
        var answer: Loaded<Value>?
        switch freshness {
        case .saved:
            break
        case .quick:
            answer = (try? await SavedCopyGrace.answer(within: SavedCopyGrace.audiobookPeriod, sleep: app.graceSleep) {
                await app.load(key, fetch: fetch)
            }) ?? nil
        case .fresh:
            answer = await app.load(key, fetch: fetch)
        }
        if let answer, let value = answer.value { return (value, !answer.fromCache) }
        return await app.cached(Value.self, key).map { ($0, false) }
    }

    // MARK: Opening

    func open(_ link: AppLink) async {
        switch link {
        case .continueReading:
            await continueReading()
        case .resumeAudiobook:
            await resumeAudiobook()
        case .read(let novelId, let chapterId, let paged):
            guard let app, let store = app.store else { return }
            if !(await store.hasChapter(id: chapterId, novelId: novelId)),
               await isGone(app, { _ = try await $0.chapter(id: chapterId) }) { return await refresh(.fresh) }
            go(.reader(ReaderRoute(novelId: novelId, chapterId: chapterId, offerLatest: true, manga: paged)))
        case .player(let id):
            guard let app else { return }
            if app.listening.downloads.savedDetail(id) == nil,
               await isGone(app, { _ = try await $0.audiobook(id: id) }) { return await refresh(.fresh) }
            go(.player(id))
        }
    }

    /// The server says it isn't there any more (then a tap only opens the
    /// app). Anything else, no answer soon included, is for the screen to show.
    private func isGone(_ app: AppModel, _ ask: @escaping @Sendable (APIClient) async throws -> Void) async -> Bool {
        guard let client = app.client else { return false }
        do {
            _ = try await SavedCopyGrace.answer(sleep: app.graceSleep) { try await ask(client) }
            return false
        } catch {
            return APIError.from(error).status == 404
        }
    }

    /// Opens the reader where Home's Continue would. The series' title, or
    /// nil when there is nothing to continue (or nobody is signed in).
    @discardableResult
    func continueReading() async -> String? {
        guard let app, let owner = Self.owner(app), let item = await reading(app, .quick).found?.item,
              Self.owner(app) == owner else { return nil }
        go(.reader(ReaderRoute(novelId: item.novel.id, chapterId: item.chapter.id, offerLatest: true, manga: item.novel.isPaged)))
        return item.novel.name
    }

    /// Plays the audiobook last listened to, with its player open. Its title, or nil as above.
    @discardableResult
    func resumeAudiobook() async -> String? {
        guard let app, let owner = Self.owner(app) else { return nil }
        // Playing already: that is the one.
        var book = app.listening.nowPlaying.flatMap { $0.playing ? $0.detail.summary : nil }
        if book == nil { book = await listening(app, .quick).found?.book }
        guard let book, Self.owner(app) == owner else { return nil }
        app.listening.open(book.id, play: true)
        go(.player(book.id))
        return book.title
    }

    private func go(_ route: ContinueRoute) {
        guard let app, Self.owner(app) != nil else { return }
        arrival = Arrival(number: (arrival?.number ?? 0) + 1, route: route)
        self.route = route
    }

    /// The root view has gone there.
    func consumeRoute() { route = nil }
}

extension View {
    /// Calls `perform` once for each place the widget or a Shortcuts action
    /// asks for. For the root view, which owns the tabs and their stacks.
    func onContinueRoute(_ perform: @escaping (ContinueRoute) -> Void) -> some View {
        modifier(ContinueRouteModifier(perform: perform))
    }
}

private struct ContinueRouteModifier: ViewModifier {
    let perform: (ContinueRoute) -> Void
    private var center: ContinueCenter { .shared }

    func body(content: Content) -> some View {
        content
            .onAppear { deliver() }
            .onChange(of: center.route) { _, _ in deliver() }
    }

    private func deliver() {
        guard let route = center.route else { return }
        center.consumeRoute()
        perform(route)
    }
}
