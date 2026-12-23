import Foundation
import Observation

@MainActor
@Observable
final class NovelModel {
    let novelId: Int
    private(set) var detail: NovelDetail?
    private(set) var placeholder: NovelSummary?
    private(set) var chapters: [ChapterListItem] = []
    private(set) var cachedIDs: Set<Int> = []
    private(set) var phase: LoadPhase = .idle
    /// The last fetch failed: what shows is the saved copy.
    private(set) var isShowingCache = false
    /// Loads again when the server answers after a failed fetch.
    let retry = SavedCopyRetry()
    private(set) var actionError: String?
    /// The newest few highlights in this novel (empty when none, or the server has no highlights API).
    private(set) var highlights: [Highlight] = []
    private(set) var hasMoreHighlights = false
    /// This series' writes not sent yet (the local resume rule).
    private(set) var unsentWrites: [PendingWrite] = []
    var chapterSearch = ""
    /// "Search in the text" is on: the chapter search asks the server for this
    /// series' text instead of filtering the list.
    var searchesText = false
    let textSearch: ChapterSearchModel

    static let highlightPreviewCount = 3

    init(route: NovelRoute) {
        novelId = route.id
        placeholder = route.summary
        textSearch = ChapterSearchModel(novelId: route.id)
    }

    var summary: NovelSummary? { detail?.summary ?? placeholder }

    /// Page images (manga or a comic): chapters open in the page reader and
    /// download as page images; no highlights.
    var isPaged: Bool { summary?.isPaged == true }

    /// A book: complete on arrival, never checked for new chapters.
    var isBook: Bool { summary?.isBook == true }

    /// Chapters, or issues for a comic.
    var unit: ChapterUnit { ChapterUnit.of(summary?.medium) }

    /// Where a chapter of this series opens.
    func readerRoute(chapterId: Int, offerLatest: Bool = true) -> ReaderRoute {
        ReaderRoute(novelId: novelId, chapterId: chapterId, offerLatest: offerLatest, manga: isPaged)
    }

    /// "Continue reading" rather than "Start reading": something is read or
    /// part-read, here or on the server.
    var hasStarted: Bool {
        ResumeRule.hasStarted(chapters: chapters, serverReadCount: summary?.chaptersRead ?? 0, pending: unsentWrites)
    }

    /// The chapters the search matches (the reader's chapter list searches the same way).
    var visibleChapters: [ChapterListItem] {
        ChapterList.matching(chapters, query: chapterSearch)
    }

    var firstUnread: ChapterListItem? {
        chapters.first { !$0.read && $0.downloaded && !$0.note } ?? chapters.first { !$0.read }
    }

    /// Where "Continue" opens: the server's choice plus this device's unsent
    /// reading, by the rule every device shares (`ResumeRule`).
    var resumeChapterId: Int? {
        ResumeRule.resolve(chapters: chapters, serverId: summary?.resumeChapterId, pending: unsentWrites)
    }

    /// The main button: "Continue · <chapter>", "Start reading" or "Read again"; nil with nothing to open.
    var continueAction: ContinueButton.Action? {
        ContinueButton.action(finished: summary?.finished ?? false, started: hasStarted,
                              resumeChapterId: resumeChapterId, chapters: chapters, unit: unit)
    }

    var readCount: Int { chapters.isEmpty ? (summary?.chaptersRead ?? 0) : chapters.lazy.filter(\.read).count }

    // MARK: Loading

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        if detail == nil && chapters.isEmpty {
            phase = .loading
            // Seed from the library listing so the header shows at once.
            if placeholder == nil {
                let id = novelId
                placeholder = await app.cached([NovelSummary].self, .novels)?.first { $0.id == id }
            }
            async let cachedDetail = app.cached(NovelDetail.self, .novel(novelId))
            async let cachedChapters = app.cached([ChapterListItem].self, .chapters(novelId))
            if let value = await cachedDetail { detail = value }
            if let value = await cachedChapters { chapters = value }
        }
        await refreshCachedIDs(app: app)
        await refreshUnsentWrites(app: app)

        let id = novelId
        async let detailResult = app.load(.novel(id)) { try await $0.novel(id: id) }
        async let chaptersResult = app.load(.chapters(id)) { try await $0.chapters(novelId: id) }
        let (d, c) = await (detailResult, chaptersResult)

        if let value = d.value { detail = value }
        if let value = c.value { chapters = value }
        guard !d.wasCancelled, !c.wasCancelled else { return }
        isShowingCache = d.error != nil || c.error != nil
        retry.fetchFailed = isShowingCache
        if detail == nil && placeholder == nil && chapters.isEmpty {
            phase = .failed((d.error ?? c.error)?.localizedDescription ?? "Couldn't load this novel.")
        } else {
            phase = .loaded
        }
        if d.error == nil { await loadHighlights(app: app) }
    }

    /// Best effort: a server without highlights simply shows no section.
    func loadHighlights(app: AppModel) async {
        // Manga and comics have pages, not text to highlight.
        guard !isPaged, let client = app.client,
              let page = try? await client.highlights(novelId: novelId, page: 1, perPage: Self.highlightPreviewCount)
        else { return }
        highlights = page.highlights
        hasMoreHighlights = page.hasMore
    }

    func refreshUnsentWrites(app: AppModel) async {
        unsentWrites = await app.unsentWrites(novelId: novelId)
    }

    func refreshCachedIDs(app: AppModel) async {
        cachedIDs = await app.store?.cachedChapterIDs(novelId: novelId) ?? []
    }

    // MARK: Read state

    func setRead(_ chapter: ChapterListItem, read: Bool, app: AppModel) async {
        apply(read: read) { $0.id == chapter.id }
        await persistLocalState(app: app)
        await app.record(.setRead(chapterId: chapter.id, read: read), novelId: novelId)
        await app.store?.updateChapterState(id: chapter.id, novelId: novelId, progress: read ? 100 : 0, read: read)
        await refreshDetailIfOnline(app: app)
        await refreshUnsentWrites(app: app)
    }

    func bulk(_ request: BulkReadRequest, app: AppModel) async {
        switch request.scope {
        case .all:
            apply(read: request.read) { _ in true }
        case .upTo, .from:
            guard let anchor = request.anchorId, let index = chapters.firstIndex(where: { $0.id == anchor }) else { break }
            let range = request.scope == .upTo ? chapters.startIndex...index : index...(chapters.endIndex - 1)
            let ids = Set(chapters[range].map(\.id))
            apply(read: request.read) { ids.contains($0.id) }
        case .ids:
            let ids = Set(request.ids ?? [])
            apply(read: request.read) { ids.contains($0.id) }
        }
        await persistLocalState(app: app)
        await app.record(.bulkRead(request), novelId: novelId)
        await refreshDetailIfOnline(app: app)
        await refreshUnsentWrites(app: app)
    }

    private func apply(read: Bool, where predicate: (ChapterListItem) -> Bool) {
        for index in chapters.indices where predicate(chapters[index]) {
            chapters[index].read = read
            chapters[index].readProgress = read ? 100 : nil
        }
        // Keep the header counts honest until the server's numbers arrive.
        if var detail {
            let readCount = chapters.lazy.filter(\.read).count
            detail.summary.chaptersRead = readCount
            if detail.summary.chaptersTotal > 0 {
                detail.summary.readPercent = Int((Double(readCount) / Double(detail.summary.chaptersTotal) * 100).rounded(.down))
            }
            detail.summary.finished = detail.summary.chaptersTotal > 0 && readCount >= detail.summary.chaptersTotal
            if detail.summary.finished || !read { detail.summary.chaptersNew = 0 }
            self.detail = detail
        }
    }

    private func persistLocalState(app: AppModel) async {
        await app.store?.save(chapters, as: .chapters(novelId))
        if let detail { await app.store?.save(detail, as: .novel(novelId)) }
    }

    private func refreshDetailIfOnline(app: AppModel) async {
        guard app.isReachable, app.pendingWrites == 0 else { return }
        let id = novelId
        let result = await app.load(.novel(id)) { try await $0.novel(id: id) }
        if let value = result.value, !result.fromCache { detail = value }
    }

    // MARK: Offline downloads

    enum DownloadSelection { case all, unread }

    func download(_ selection: DownloadSelection, app: AppModel) async {
        guard let client = app.client, let store = app.store else { return }
        await refreshCachedIDs(app: app)
        await refreshUnsentWrites(app: app)
        // The chapter Continue opens is wanted even when it is marked read
        // but not finished (the web reader marks read on open).
        let resume = chapters.first { $0.id == resumeChapterId }
            .flatMap { ResumeRule.isUnfinished(read: $0.read, progress: $0.readProgress) ? $0.id : nil }
        let ids = chapters
            .filter { $0.downloaded && !cachedIDs.contains($0.id) && (selection == .all || !$0.read || $0.id == resume) }
            .map(\.id)
        app.downloads.start(novelId: novelId, chapterIds: ids, manga: isPaged, client: client, store: store)
    }

    func removeDownloads(app: AppModel) async {
        guard let store = app.store else { return }
        await app.downloads.remove(novelId: novelId, store: store)
        await refreshCachedIDs(app: app)
    }
}
