import Foundation
import Observation

/// The manga reader's state: a chapter's pages, where the reader is, and
/// progress by page under the text reader's rules (`ReaderModel`):
/// throttled positions through the write queue, the read mark on the last
/// page, and the latest-position prompt with its hold (`PositionHold`).
/// Android's `MangaReaderViewModel` over `BaseReaderViewModel`.
@MainActor
@Observable
final class MangaReaderModel: OpenReader {
    let novelId: Int
    private(set) var chapterId: Int
    private(set) var pages: MangaPages?
    private(set) var phase: LoadPhase = .idle
    private(set) var isShowingCache = false
    /// The saved copy's label, as in the text reader (`ReaderModel.retry`).
    let retry = SavedCopyRetry()
    /// Downloaded page images of the open chapter, by page number.
    private(set) var localFiles: [Int: URL] = [:]
    /// The page shown (0-based; the later one of two side by side), for "3 / 12" and the slider.
    var currentPage: Int { shown.last }
    /// The page, or the two side by side, on screen.
    private(set) var shown = ComicSpreads.Spread(0, 0)
    /// The page a change of layout goes back to (`ComicSpreads.place`): the
    /// one shown, or the one before it on the same screen.
    private(set) var keptPage = 0
    /// Pages that turned out wide when their image loaded, where the server gave no size.
    @ObservationIgnored private var foundWide: Set<Int> = []
    /// This device's choice for the series (not sent to the server).
    private(set) var override: MangaModeOverride = .follow
    /// Positions are ignored until the view has shown the restored page.
    var isTracking = false
    private(set) var latestOffer: ReaderModel.LatestOffer?
    /// Asks the view to show a page (restore, "Go to latest", a mode change).
    private(set) var scrollRequest: ReaderModel.ScrollRequest?
    /// A brief note over the reader (what "Jump to latest" did).
    private(set) var note: ReaderNote?
    /// The book's chapters (the Chapters sheet), as the text reader keeps them.
    let chapters: ReaderChapterList
    /// Chapters, or issues for a comic (from the saved series).
    private(set) var unit: ChapterUnit = .chapter

    /// The progress-write rules (throttling, the read mark once).
    @ObservationIgnored private var tracker = ProgressTracker()
    /// The wait before a position goes out, never the sending itself (`send`).
    @ObservationIgnored private var sendTask: Task<Void, Never>?
    @ObservationIgnored private let offersLatest: Bool
    @ObservationIgnored private var firstCheckStarted = false
    @ObservationIgnored private var fetchedPosition: ReadingPosition?
    /// The answer's `other` (another device's place before this one took over), for "Jump to latest".
    @ObservationIgnored private var fetchedOther: ReadingPosition?
    /// The answer's `furthest` (the furthest place another device has
    /// reached) and whether the server sent the key at all (older servers
    /// don't: then the old rules on `fetchedPosition` / `fetchedOther` apply).
    @ObservationIgnored private var fetchedFurthest: ReadingPosition?
    @ObservationIgnored private var fetchedHasFurthest = false
    @ObservationIgnored private var positionFetched = false
    /// The current check was started by "Jump to latest".
    @ObservationIgnored private var checkIsManual = false
    /// An automatic check failed or timed out: run it once more when the
    /// server is reachable again (`serverReachable`).
    @ObservationIgnored private var recheckWhenReachable = false
    /// Observed: "Jump to latest" is disabled while a check runs.
    private var hold = PositionHold()
    @ObservationIgnored private var backgroundedAt: Date?
    @ObservationIgnored private var forcedProgress: (chapterId: Int, progress: Int)?
    /// Taking the place of a reader that was open (`ReaderRoute.resumeAt`): the page it was at.
    @ObservationIgnored private var resumeAt: (chapterId: Int, page: Int)?
    @ObservationIgnored private var server: URL?

    init(route: ReaderRoute) {
        novelId = route.novelId
        chapterId = route.chapterId
        offersLatest = route.offerLatest
        chapters = ReaderChapterList(novelId: route.novelId)
        resumeAt = route.resumeAt.map { (route.chapterId, $0) }
    }

    /// The chapter open now, at the page shown. The question about another
    /// device's place isn't asked again once answered.
    var place: ReaderRoute {
        ReaderRoute(novelId: novelId, chapterId: chapterId,
                    offerLatest: offersLatest && (!positionFetched || latestOffer != nil), manga: true,
                    resumeAt: phase == .loaded && pages?.chapter.id == chapterId ? keptPage
                        : resumeAt?.chapterId == chapterId ? resumeAt?.page : nil)
    }

    var pageCount: Int { pages?.pages.count ?? 0 }

    /// A latest-position check is waiting for the server (automatic or manual).
    var isCheckingLatest: Bool { hold.check != nil }

    /// Where the reader is, 0–100, as the text reader's `shownProgress`.
    private var shownProgress: Int { MangaProgress.progress(page: currentPage, count: pageCount) }

    /// The series' own mode, from the server.
    var seriesMode: MangaReadingMode { MangaReadingMode(raw: pages?.readingMode) }

    /// The layout in use: the series' mode unless overridden on this device.
    var mode: MangaReadingMode { override.resolve(seriesMode) }

    /// The image to show: the downloaded copy, else the pre-signed URL as given.
    func source(for page: MangaPage) -> URL? {
        localFiles[page.page] ?? page.url
    }

    /// Remembers the choice for this series on this device and re-lays the
    /// chapter out at the same page.
    func choose(_ value: MangaModeOverride) {
        guard value != override else { return }
        let before = mode
        override = value
        value.store(server: server, novelId: novelId)
        if mode != before, pages != nil {
            // Positions wait until the new layout has settled on the page.
            isTracking = false
            scrollRequest = ReaderModel.ScrollRequest(index: keptPage)
        }
    }

    // MARK: Pages side by side

    /// The chapter's pages as they are shown: two at a time (`sideBySide`) or one.
    func spreads(sideBySide: Bool) -> ComicSpreads {
        let pages = pages?.pages ?? []
        guard sideBySide else { return .single(pages.count) }
        let wide = pages.indices.filter { ComicSpreads.isWide(width: pages[$0].width, height: pages[$0].height) }
        return .paired(pages.count, wide: foundWide.union(wide))
    }

    /// The server gave no size for page `index`: its image says whether it is wide.
    func isSizeUnknown(_ index: Int) -> Bool {
        guard let pages = pages?.pages, pages.indices.contains(index) else { return false }
        return pages[index].aspect == nil
    }

    /// The size of page `index`'s image, now that it has loaded; true when it is news that the page is wide.
    func imageLoaded(_ index: Int, size: CGSize) -> Bool {
        guard isSizeUnknown(index), size.width > size.height else { return false }
        return foundWide.insert(index).inserted
    }

    // MARK: Loading

    /// The pages say nothing of the medium: the saved series (or library) does.
    private func loadUnit(app: AppModel) async {
        let id = novelId
        var medium = await app.cached(NovelDetail.self, .novel(id))?.summary.medium
        if medium == nil { medium = await app.cached([NovelSummary].self, .novels)?.first { $0.id == id }?.medium }
        unit = ChapterUnit.of(medium)
    }

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        let before = phase
        phase = .loading
        isTracking = false
        tracker.reset(read: false, progress: nil)
        scrollRequest = nil
        server = app.serverURL
        override = MangaModeOverride.stored(server: server, novelId: novelId)
        await loadUnit(app: app)

        let id = chapterId
        let novelId = self.novelId
        let cached = await app.store?.mangaChapter(id: id, novelId: novelId)
        var loaded: MangaPages?
        var failure: APIError?
        if let client = app.client {
            do {
                // A position still queued now may be delivered, and gone from the
                // queue, before an answer the server read without it comes in.
                let unsentBefore = await app.hasUnsentWrite(chapterId: id)
                // With the pages saved the server gets a short while to answer. No
                // answer in time (nil) isn't a failure: the saved copy is shown.
                let answer = cached == nil
                    ? try await client.mangaPages(id: id)
                    : try await SavedCopyGrace.answer(sleep: app.graceSleep) { try await client.mangaPages(id: id) }
                if var fresh = answer {
                    app.noteSuccess()
                    // Unsent local progress for this chapter is newer than what the server knows.
                    let unsentAfter = await app.hasUnsentWrite(chapterId: id)
                    if unsentBefore || unsentAfter, let cached {
                        fresh.chapter.progress = cached.chapter.progress
                        fresh.chapter.read = fresh.chapter.read || cached.chapter.read
                    }
                    loaded = fresh
                }
            } catch {
                failure = APIError.from(error)
                app.noteFailure(failure ?? .timedOut)
            }
        }
        guard id == chapterId else { return } // the user moved on meanwhile
        if failure == .cancelled {
            // The screen went away while it loaded: back to what was shown,
            // for the load that runs when it returns.
            if before == .loaded, let pages, pages.chapter.id == id {
                tracker.reset(read: pages.chapter.read, progress: pages.chapter.progress)
                scrollRequest = ReaderModel.ScrollRequest(index: keptPage)
                phase = before
            } else {
                phase = before == .loaded ? .idle : before
            }
            return
        }

        isShowingCache = loaded == nil && cached != nil
        retry.fetchFailed = failure != nil
        guard var chapter = loaded ?? cached else {
            phase = .failed(failure?.localizedDescription ?? "This chapter isn't available.")
            await evaluateLatestOffer(app: app)
            return
        }
        if let store = app.store {
            let fm = FileManager.default
            localFiles = Dictionary(uniqueKeysWithValues: chapter.pages.compactMap { page in
                let file = store.pageFile(novelId: novelId, chapterId: id, page: page.page)
                return fm.fileExists(atPath: file.path) ? (page.page, file) : nil
            })
        } else {
            localFiles = [:]
        }
        // The saved list decides whether a chapter without links offers the list.
        await chapters.loadCached(app: app)
        guard id == chapterId else { return }
        let forced = forcedProgress.flatMap { $0.chapterId == id ? $0.progress : nil }
        forcedProgress = nil
        if let forced {
            // Go to latest: the other device's position wins over anything saved here.
            chapter.chapter.progress = forced
            await app.store?.updateChapterState(id: id, novelId: novelId, progress: forced, read: nil)
            guard id == chapterId else { return }
        }
        let progress = forced ?? chapter.chapter.progress
        var restore: Int?
        if forced == nil, let resumeAt, resumeAt.chapterId == id {
            restore = min(max(resumeAt.page, 0), max(chapter.pages.count - 1, 0))
        } else if let progress, forced != nil || progress < 100 {
            restore = MangaProgress.page(progress: progress, count: chapter.pages.count)
        }
        resumeAt = nil
        pages = chapter
        chapters.opened(prev: chapter.prev, next: chapter.next)
        foundWide = []
        keptPage = restore ?? 0
        shown = ComicSpreads.Spread(keptPage, keptPage)
        tracker.reset(read: chapter.chapter.read, progress: chapter.chapter.progress)
        scrollRequest = ReaderModel.ScrollRequest(index: keptPage)
        phase = .loaded
        await evaluateLatestOffer(app: app)
    }

    /// Opens `ref`. Moving on to the open chapter's next chapter (Next
    /// chapter in the bars or on the end page, a tap or swipe past the last
    /// page) finishes the one being left first: it is marked read
    /// (`ReadMark`), even if its last page never reached the tracker.
    /// `finishing` false: a jump that says nothing about this chapter ("Go to latest").
    func go(to ref: ChapterRef, finishing: Bool = true, app: AppModel) async {
        let loaded = phase == .loaded && pages?.chapter.id == chapterId && !(pages?.pages.isEmpty ?? true)
        if finishing, ReadMark.finishesOnOpen(target: ref.id, next: pages?.next?.id, loaded: loaded) {
            markFinished(app: app)
        }
        // Moving on answers the prompt ("stay") as far as this reader is concerned.
        latestOffer = nil
        apply(hold.moveOn(), app: app)
        // Without saved pages there is no copy on the phone to take the
        // position from if the reader comes straight back while it is still
        // being sent (`load`), so that chapter's position waits for the
        // server as before. It was being read from the server anyway.
        let saved = await app.store?.mangaChapter(id: chapterId, novelId: novelId) != nil
        await leave(app: app, waitForServer: !saved)
        chapterId = ref.id
        pages = nil
        await load(app: app)
    }

    /// A chapter chosen in the chapter list: opened as Next/Previous do, but
    /// the chapter being left is never marked read (`finishing: false`).
    func jump(toChapter id: Int, app: AppModel) async {
        guard id != chapterId else { return }
        await go(to: ChapterRef(id: id, label: ""), finishing: false, app: app)
    }

    /// The Chapters sheet opened: refresh the list (once per reader), and
    /// the saved list at once so the button shows for a book with several.
    func loadChapterList(app: AppModel) async {
        await chapters.refresh(app: app)
    }

    // MARK: Progress

    /// To `page` of this chapter: the slider was let go there, or another
    /// device is there. Counts as a page turn once the view has gone there.
    func jump(toPage page: Int) {
        keptPage = page
        shown = ComicSpreads.Spread(page, page)
        scrollRequest = ReaderModel.ScrollRequest(index: page)
    }

    /// The chapter was laid out (opened, rotated, another mode) with `spread`
    /// on screen. Not a move by the reader: no position goes out and a prompt
    /// stays; only the end of the chapter counts.
    func laidOut(_ spread: ComicSpreads.Spread, app: AppModel) {
        stay(on: spread)
        if spread.last >= pageCount - 1 { reachedEnd(app: app) }
    }

    /// The layout has settled: positions count from here on.
    func startTracking(app: AppModel) {
        isTracking = true
        if shown.last >= pageCount - 1 { reachedEnd(app: app) }
    }

    private func stay(on spread: ComicSpreads.Spread) {
        let before = shownProgress
        shown = spread
        keptPage = ComicSpreads.place(keptPage, shown: spread)
        hold.stillAt(shownProgress, was: before)
    }

    /// One page is on screen (vertical: the top page, or the last one once
    /// its bottom is in view).
    func pageShown(_ index: Int, app: AppModel) {
        pagesShown(ComicSpreads.Spread(index, index), app: app)
    }

    /// The reader turned to `spread`: the later page of two is the position.
    /// The last page is the end of the chapter (the read mark), not a position.
    func pagesShown(_ spread: ComicSpreads.Spread, app: AppModel) {
        shown = spread
        keptPage = ComicSpreads.place(keptPage, shown: spread)
        let index = spread.last
        guard isTracking, pageCount > 0 else { return }
        if index >= pageCount - 1 {
            reachedEnd(app: app)
            return
        }
        let progress = MangaProgress.progress(page: index, count: pageCount)
        // Reading on behind the prompt is an implicit "Stay here" (no decline
        // stored): it closes, and this position goes out as usual below.
        if hold.offerShown, hold.readerMoved(to: progress) {
            latestOffer = nil
        }
        switch tracker.moved(progress, now: Date(), holding: hold.isHolding) {
        case .sendNow:
            send(app: app)
        case .sendAfter(let delay):
            send(after: delay, app: app)
        case .alreadyScheduled, .held:
            break
        }
    }

    /// The last page is on screen: mark the chapter read, once.
    func reachedEnd(app: AppModel) {
        guard isTracking, let current = pages, !current.pages.isEmpty else { return }
        markFinished(app: app)
    }

    /// Marks the open chapter read (once): position 100 with the read flag,
    /// queued like any write. The read mark goes out regardless of the hold,
    /// and answers any prompt.
    private func markFinished(app: AppModel) {
        sendTask?.cancel()
        sendTask = nil
        guard var current = pages, tracker.reachedEnd(now: Date()) else { return }
        if latestOffer != nil {
            latestOffer = nil
            apply(hold.dismissOffer(), app: app)
        }
        current.chapter.read = true
        current.chapter.progress = 100
        pages = current
        chapters.markedRead(chapterId)
        let id = chapterId, novelId = self.novelId
        Task {
            await app.store?.updateChapterState(id: id, novelId: novelId, progress: 100, read: true)
            await app.record(.progress(chapterId: id, progress: 100, read: true), novelId: novelId)
        }
    }

    /// Sends any unsent position (queue and local copy); call when leaving
    /// the chapter or the app. A check still waiting ends without a prompt;
    /// with a prompt up, the position goes out only if the reader moved
    /// since it appeared (`PositionHold.leaving`).
    /// `waitForServer` false (moving to another chapter): returns once the
    /// position is queued on disk and sends it in the background, so a server
    /// that doesn't answer never delays the next chapter. Leaving the reader
    /// or the app waits, as the background time given for it depends on that.
    func leave(app: AppModel, waitForServer: Bool = true) async {
        sendTask?.cancel()
        sendTask = nil
        switch hold.leaving() {
        // The prompt may still be up (and holding): leaving sends regardless.
        case .send: await sendPending(app: app, force: true, waitForServer: waitForServer)
        case .discard: discardPending()
        case .keep: break
        }
    }

    /// Carries out what the hold says about the unsent position: once
    /// nothing holds it, it goes out straight away.
    private func apply(_ release: PositionHold.Release, app: AppModel) {
        switch release {
        case .send:
            guard tracker.pending != nil else { return }
            send(app: app)
        case .discard: discardPending()
        case .keep: break
        }
    }

    private func discardPending() {
        sendTask?.cancel()
        sendTask = nil
        tracker.discardPending()
    }

    /// Sends the unsent position, now or after `delay`. Only the wait can be
    /// called off (`sendTask`); once it is over the send runs on its own, so
    /// scrolling on never cuts off a position already on its way.
    private func send(after delay: TimeInterval? = nil, app: AppModel) {
        sendTask?.cancel()
        sendTask = nil
        guard let delay else {
            Task { await sendPending(app: app) }
            return
        }
        sendTask = Task {
            try? await Task.sleep(for: .seconds(delay))
            guard !Task.isCancelled else { return }
            Task { await sendPending(app: app) }
        }
    }

    /// `force`: leaving says it goes out even though the prompt still holds.
    private func sendPending(app: AppModel, force: Bool = false, waitForServer: Bool = true) async {
        guard let progress = tracker.takePending(now: Date(), holding: !force && hold.isHolding) else { return }
        let id = chapterId
        await app.store?.updateChapterState(id: id, novelId: novelId, progress: progress, read: nil)
        await app.enqueue(.progress(chapterId: id, progress: progress, read: false), novelId: novelId)
        if waitForServer {
            await app.flushWrites()
        } else {
            // Does nothing if a flush is already running: that one takes this write too.
            Task { await app.flushWrites() }
        }
    }

    // MARK: Latest position

    func checkLatestPosition(app: AppModel) async {
        guard offersLatest, !firstCheckStarted else { return }
        firstCheckStarted = true
        await runCheck(app: app)
    }

    func enteredBackground() {
        if backgroundedAt == nil { backgroundedAt = Date() }
    }

    /// Back in the foreground: check again after a while away, or at once
    /// when leaving cut a check short.
    func becameActive(app: AppModel) async {
        let since = backgroundedAt
        backgroundedAt = nil
        let cutShort = hold.takeCutShort()
        guard cutShort || LatestPosition.shouldRecheck(backgroundedAt: since, now: Date()) else { return }
        await runCheck(app: app)
    }

    /// The server answers again: an automatic check that failed or timed
    /// out runs once more, as in the text reader.
    func serverReachable(app: AppModel) async {
        guard recheckWhenReachable, hold.check == nil else { return }
        recheckWhenReachable = false
        await runCheck(app: app, retry: false)
    }

    /// "Jump to latest", as in the text reader (`ReaderModel.jumpToLatest`).
    func jumpToLatest(app: AppModel) async {
        guard hold.check == nil else { return }
        guard app.client != nil else {
            show(LatestPosition.manualMessage(nil, position: nil))
            return
        }
        await runCheck(app: app, manual: true)
    }

    private func runCheck(app: AppModel, manual: Bool = false, retry: Bool = true) async {
        guard let client = app.client else { return }
        let round = hold.startCheck(chapterId: chapterId, manual: manual)
        fetchedPosition = nil
        fetchedOther = nil
        fetchedFurthest = nil
        fetchedHasFurthest = false
        positionFetched = false
        checkIsManual = manual
        let wait = manual ? ReaderModel.manualCheckTimeout : ReaderModel.checkTimeout
        let timeout = Task { [weak self] in
            try? await Task.sleep(for: .seconds(wait))
            guard !Task.isCancelled, let self, self.hold.isCurrent(round), !self.positionFetched else { return }
            self.checkFailed(round, manual: manual, retry: retry, app: app)
        }
        let answer: PositionEnvelope?
        var failed = false
        do {
            // Where the reader is now, so the server can say whether
            // `furthest` is ahead of it (progress left out while unknown).
            answer = try await client.latestPositions(novelId: novelId, chapterId: chapterId,
                                                      progress: currentProgress, timeout: wait - 0.5)
        } catch {
            answer = nil
            failed = true
            app.noteFailure(APIError.from(error))
        }
        timeout.cancel()
        guard hold.isCurrent(round), !positionFetched else { return }
        if failed {
            checkFailed(round, manual: manual, retry: retry, app: app)
            return
        }
        // Old servers: the prompt uses `position` only; `other` is for the
        // manual jump. With `furthest`, both use that.
        fetchedPosition = answer?.position
        fetchedOther = answer?.other
        fetchedFurthest = answer?.furthest
        fetchedHasFurthest = answer?.hasFurthest ?? false
        positionFetched = true
        await evaluateLatestOffer(app: app)
    }

    private func checkFailed(_ round: Int, manual: Bool, retry: Bool, app: AppModel) {
        guard hold.isCurrent(round) else { return }
        endCheck(round, offered: false, app: app)
        if manual {
            show(LatestPosition.manualMessage(nil, position: nil))
        } else if retry {
            recheckWhenReachable = true
        }
    }

    private func evaluateLatestOffer(app: AppModel) async {
        guard let check = hold.check, positionFetched else { return }
        if checkIsManual {
            await evaluateManualJump(check, app: app)
            return
        }
        let round = check.round
        let failed = if case .failed = phase { true } else { false }
        // The place to offer: `furthest` when the server sends it (never
        // backwards), else the latest `position` (older servers).
        let useFurthest = fetchedHasFurthest
        guard let position = useFurthest ? fetchedFurthest : fetchedPosition,
              chapterId == check.chapterId, !failed else {
            endCheck(round, offered: false, app: app)
            return
        }
        guard phase == .loaded, pages?.chapter.id == check.chapterId else { return }

        // Unsent reading here only matters to the old rule: `furthest` was
        // measured against where this reader is.
        var localNewer = false
        if !useFurthest {
            var localTimes = await app.unsentWriteTimes(novelId: novelId)
            // Positions taken during the hold don't count (`pendingSince` skips them).
            if let pendingSince = tracker.pendingSince { localTimes.append(pendingSince) }
            localNewer = LatestPosition.localIsNewer(
                localWriteTimes: localTimes, ageSeconds: position.ageSeconds, now: Date())
        }
        let canOpen = await isOpenable(position, checkedChapter: check.chapterId, app: app)
        guard hold.isCurrent(round) else { return }
        guard chapterId == check.chapterId else {
            endCheck(round, offered: false, app: app)
            return
        }
        let declinedAt = app.declinedLatestPosition(novelId: novelId)
        let offered = useFurthest
            ? LatestPosition.shouldOfferFurthest(
                furthest: position, deviceID: app.device.id, chapterID: check.chapterId,
                localProgress: currentProgress, declinedAt: declinedAt, canOpen: canOpen)
            : LatestPosition.shouldOffer(
                position: position, deviceID: app.device.id, chapterID: check.chapterId,
                localProgress: currentProgress, localNewer: localNewer,
                declinedAt: declinedAt, canOpen: canOpen)
        if offered {
            latestOffer = ReaderModel.LatestOffer(position: position, message: LatestPosition.message(for: position))
        }
        endCheck(round, offered: offered, app: app)
    }

    /// "Jump to latest" with the server's answer in: go, or say why not.
    private func evaluateManualJump(_ check: PositionHold.Check, app: AppModel) async {
        let round = check.round
        // Wait for a chapter still loading (a failed one has nothing to wait for).
        if phase == .loading || phase == .idle { return }
        let position = fetchedPosition
        let outcome: LatestPosition.ManualOutcome
        if fetchedHasFurthest {
            // The furthest place another device has reached, if further on than here.
            let furthest = fetchedFurthest
            var canOpen = false
            if let furthest { canOpen = await isOpenable(furthest, checkedChapter: check.chapterId, app: app) }
            guard hold.isCurrent(round) else { return } // the reader left or moved on meanwhile
            outcome = LatestPosition.manualFurthestDecision(
                position: position, furthest: furthest, chapterID: chapterId,
                localProgress: currentProgress, canOpen: canOpen)
        } else {
            let other = fetchedOther
            var localNewer = false
            var canOpen = true
            var canOpenOther = false
            if let position {
                var localTimes = await app.unsentWriteTimes(novelId: novelId)
                // As for the prompt: positions held here (behind it, or during
                // this check) don't count, so the jump drops them as "Go to latest" does.
                if let pendingSince = tracker.pendingSince { localTimes.append(pendingSince) }
                localNewer = LatestPosition.localIsNewer(
                    localWriteTimes: localTimes, ageSeconds: position.ageSeconds, now: Date())
                canOpen = await isOpenable(position, checkedChapter: check.chapterId, app: app)
            }
            if let other { canOpenOther = await isOpenable(other, checkedChapter: check.chapterId, app: app) }
            guard hold.isCurrent(round) else { return }
            outcome = LatestPosition.manualDecision(
                position: position, other: other, deviceID: app.device.id, chapterID: chapterId,
                localProgress: currentProgress, localNewer: localNewer,
                canOpen: canOpen, canOpenOther: canOpenOther)
        }
        show(LatestPosition.manualMessage(outcome.decision, position: outcome.target))
        guard outcome.decision == .go, let target = outcome.target else {
            endCheck(round, offered: false, app: app)
            return
        }
        // The check ends here without sending: `go(to:)` drops the position here.
        _ = hold.resolveCheck(round, offered: false)
        // Answered: the automatic prompt won't ask about this position (or
        // an older one) again. Never moved back: `other` can be older than
        // a place answered before.
        if let at = target.at, app.declinedLatestPosition(novelId: novelId).map({ $0 < at }) ?? true {
            app.declineLatestPosition(at: at, novelId: novelId)
        }
        await go(to: target, app: app)
    }

    /// The chapter the check was for, one the server has, or one saved here.
    private func isOpenable(_ position: ReadingPosition, checkedChapter: Int, app: AppModel) async -> Bool {
        if position.chapterId == checkedChapter || position.downloaded == true { return true }
        return await app.store?.hasChapter(id: position.chapterId, novelId: novelId) ?? false
    }

    private func endCheck(_ round: Int, offered: Bool, app: AppModel) {
        // Where the reader is as a prompt appears: reading on is measured from here.
        apply(hold.resolveCheck(round, offered: offered, at: shownProgress), app: app)
    }

    /// This device's position in the open chapter, 0–100.
    private var currentProgress: Int? {
        tracker.current ?? pages?.chapter.progress
    }

    /// "Go to latest": the other device's chapter at its page.
    func acceptLatestOffer(app: AppModel) async {
        guard let offer = latestOffer else { return }
        await go(to: offer.position, app: app)
    }

    /// Goes to another device's position: the prompt's "Go to latest" and
    /// "Jump to latest" both end here.
    private func go(to target: ReadingPosition, app: AppModel) async {
        latestOffer = nil
        apply(hold.goToLatest(), app: app)
        if target.chapterId == chapterId {
            guard let progress = target.progress else { return }
            jump(toPage: MangaProgress.page(progress: progress, count: pageCount) ?? 0)
        } else {
            forcedProgress = (target.chapterId, target.progress ?? 0)
            await go(to: ChapterRef(id: target.chapterId, label: ""), finishing: false, app: app)
        }
    }

    /// "Stay here": don't offer this position again.
    func declineLatestOffer(app: AppModel) {
        guard let offer = latestOffer else { return }
        latestOffer = nil
        if let at = offer.position.at {
            app.declineLatestPosition(at: at, novelId: novelId)
        }
        apply(hold.stay(), app: app)
    }

    private func show(_ text: String) {
        note = ReaderNote(text: text)
    }

    /// The note's time is up (a newer one stays).
    func dismissNote(_ shown: ReaderNote) {
        if note == shown { note = nil }
    }
}
