import Foundation
import Observation

@MainActor
@Observable
final class ReaderModel: OpenReader {
    let novelId: Int
    private(set) var chapterId: Int
    private(set) var content: ChapterContent?
    private(set) var phase: LoadPhase = .idle
    private(set) var isShowingCache = false
    /// The saved copy's label: up while the last fetch failed, gone at the
    /// server's next answer. The chapter is not loaded again for it: a load
    /// restarts the page, the position and read-aloud, and the text is right.
    let retry = SavedCopyRetry()
    /// The chapter turned out to be manga (page images): the view opens the
    /// manga reader for it instead of showing the failure.
    private(set) var isMangaChapter = false
    /// Global UTF-16 offsets of the open chapter's paragraphs.
    private(set) var offsets = TextOffsets(lengths: [])
    /// Where the reader is: the offset (see `offsets`) of the first line on
    /// screen; in scroll mode, the top paragraph's start. Both modes keep it,
    /// so a re-pagination, rotation or switch between Scroll and Pages lands
    /// on the same text. Set on load to where the chapter should open.
    @ObservationIgnored var anchorOffset = 0
    /// Open at the end of the chapter (paging back from the next one).
    private(set) var restoreToEnd = false
    /// The position label's percentage, 0–100.
    private(set) var shownProgress = 0
    /// "Chapter 12 of 323", from the cached chapter list; nil when unknown.
    private(set) var chapterPosition: ChapterPosition?
    /// The open chapter's highlights (the server's, cached, and ones made
    /// here that may not have reached it yet), and the ranges to tint per paragraph.
    private(set) var highlights: [Highlight] = []
    private(set) var highlightRanges: [Int: [NSRange]] = [:]
    /// Scroll events are ignored until the view has restored the position,
    /// so the initial jump never reports a bogus progress value.
    var isTracking = false
    /// "Read more recently on another device" prompt, when it applies.
    private(set) var latestOffer: LatestOffer?
    /// Asks the view to scroll within the current chapter (Go to latest, same chapter).
    private(set) var scrollRequest: ScrollRequest?
    /// A brief note over the reader (what "Jump to latest" did).
    private(set) var note: ReaderNote?

    /// The progress-write rules (throttling, the read mark once).
    @ObservationIgnored private var tracker = ProgressTracker()
    /// The wait before a position goes out, never the sending itself (`send`).
    @ObservationIgnored private var sendTask: Task<Void, Never>?
    /// The end of the chapter is on screen: positions are not reported (a
    /// fling past the end keeps moving the top line, and those moves must
    /// not follow the read mark with a lower percentage).
    @ObservationIgnored private var atEnd = false

    // Latest-position check: once when the reader opens (if the route offers
    // it), and again on coming back from the background, for the chapter shown.
    @ObservationIgnored private let offersLatest: Bool
    @ObservationIgnored private var firstCheckStarted = false
    /// The current check's answer, once in (`positionFetched`); may be nil.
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
    /// Scroll positions wait here while a check or its prompt is open.
    /// Observed: "Jump to latest" is disabled while a check runs.
    private var hold = PositionHold()
    @ObservationIgnored private(set) var backgroundedAt: Date?
    /// "Go to latest" into another chapter: restore here, ignoring local progress.
    @ObservationIgnored private var forcedProgress: (chapterId: Int, progress: Int)?
    /// Taking the place of a reader that was open (`ReaderRoute.resumeAt`): the offset it was at.
    @ObservationIgnored private var resumeAt: (chapterId: Int, offset: Int)?
    /// Opened from a highlight: the chapter opens at its passage, as a
    /// look-up (`PositionHold.startLookup`). Cleared on moving on.
    @ObservationIgnored private var lookupHighlight: Highlight?
    /// Opened from a search inside chapters: the same, at the matched text.
    @ObservationIgnored private var lookupPassage: ChapterSearch.Passage?
    /// Paging back from the next chapter: open this one at its end.
    @ObservationIgnored private var openAtEndId: Int?

    // Highlights: the series' list is fetched once per reader (and cached
    // for offline); ones saved here are shown at once and kept until a
    // fetch has them.
    @ObservationIgnored private var seriesHighlights: [Highlight]?
    @ObservationIgnored private var highlightsFetched = false
    @ObservationIgnored private var savedHere: [Highlight] = []
    @ObservationIgnored private var previewIds = 0

    /// What read-aloud needs to know of this reader (ReaderReadAloud.swift).
    @ObservationIgnored var aloud = ReaderReadAloud()

    /// The book's chapters (the Chapters sheet, and "Chapter 12 of 323").
    let chapters: ReaderChapterList

    /// The series is a book (per the saved library listing or detail):
    /// complete on arrival, so its last chapter offers no "check for new chapters".
    private(set) var isBook = false

    struct ChapterPosition: Equatable {
        var number: Int
        var count: Int
    }

    struct LatestOffer: Equatable {
        var position: ReadingPosition
        var message: String
    }

    struct ScrollRequest: Equatable {
        var index: Int
        var token = UUID()
    }

    /// Minimum seconds between progress writes while scrolling.
    static let progressInterval: TimeInterval = ProgressTracker.defaultInterval
    /// Longest wait for the server's latest position before giving up on the prompt.
    static let checkTimeout: TimeInterval = 3.5
    /// "Jump to latest" was asked for, so it can wait longer for the answer.
    static let manualCheckTimeout: TimeInterval = 8

    init(route: ReaderRoute) {
        novelId = route.novelId
        chapterId = route.chapterId
        offersLatest = route.offerLatest
        chapters = ReaderChapterList(novelId: route.novelId)
        resumeAt = route.resumeAt.map { (route.chapterId, $0) }
        if let highlight = route.highlight, highlight.chapterId == route.chapterId {
            lookupHighlight = highlight
            hold.startLookup(moved: route.lookupMoved)
        } else if let passage = route.passage {
            lookupPassage = passage
            hold.startLookup(moved: route.lookupMoved)
        }
    }

    /// The chapter open now, at the line on top. A look-up stays one; the
    /// question about another device's place isn't asked again once answered.
    var place: ReaderRoute {
        ReaderRoute(novelId: novelId, chapterId: chapterId,
                    offerLatest: offersLatest && (!positionFetched || latestOffer != nil),
                    highlight: hold.lookup ? lookupHighlight : nil,
                    passage: hold.lookup ? lookupPassage : nil,
                    lookupMoved: hold.lookup && !hold.endWaitsForMove, manga: isMangaChapter,
                    resumeAt: phase == .loaded && content?.id == chapterId ? anchorOffset
                        : resumeAt?.chapterId == chapterId ? resumeAt?.offset : nil)
    }

    var paragraphCount: Int { content?.paragraphs.count ?? 0 }

    /// The chapter was opened at a highlight or a search result and nothing about the position is sent.
    var isLookup: Bool { hold.lookup }

    /// A latest-position check is waiting for the server (automatic or manual).
    var isCheckingLatest: Bool { hold.check != nil }

    /// Paragraph the scroll view should show at the top when it appears; nil means the header.
    var restoreParagraph: Int? {
        guard paragraphCount > 0 else { return nil }
        if restoreToEnd { return paragraphCount - 1 }
        return anchorOffset > 0 ? offsets.paragraphAt(anchorOffset) : nil
    }

    /// 0–99 for paragraph `index`, the rule every progress write uses
    /// (100 is reserved for actually reaching the end of the chapter).
    func progress(forParagraph index: Int) -> Int {
        ProgressTracker.progress(index: index, count: paragraphCount)
    }

    // MARK: Loading

    func load(app: AppModel) async {
        retry.began(app)
        defer { retry.ended() }
        let before = phase
        phase = .loading
        isTracking = false
        atEnd = false
        tracker.reset(read: false, progress: nil)
        restoreToEnd = false
        if !isBookKnown { await lookUpMedium(app: app) }

        let id = chapterId
        let novelId = self.novelId
        let cached = await app.store?.chapter(id: id, novelId: novelId)
        var loaded: ChapterContent?
        var failure: APIError?

        if let client = app.client {
            do {
                // A position still queued now may be delivered, and gone from the
                // queue, before an answer the server read without it comes in.
                let unsentBefore = await app.hasUnsentWrite(chapterId: id)
                // With a saved copy the server gets a short while to answer. No
                // answer in time (nil) isn't a failure: the saved copy is shown.
                let answer = cached == nil
                    ? try await client.chapter(id: id)
                    : try await SavedCopyGrace.answer(sleep: app.graceSleep) { try await client.chapter(id: id) }
                if var fresh = answer {
                    app.noteSuccess()
                    if fresh.novelId == 0 { fresh.novelId = novelId }
                    // Unsent local progress for this chapter is newer than what the server knows.
                    let unsentAfter = await app.hasUnsentWrite(chapterId: id)
                    if unsentBefore || unsentAfter, let cached {
                        fresh.readProgress = cached.readProgress
                        fresh.read = fresh.read || cached.read
                    }
                    await app.store?.saveChapter(fresh)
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
            if before == .loaded, let content, content.id == id {
                tracker.reset(read: content.read, progress: content.readProgress)
                phase = before
            } else {
                phase = before == .loaded ? .idle : before
            }
            return
        }

        if loaded == nil, let cached {
            loaded = cached
            isShowingCache = true
        } else {
            isShowingCache = false
        }
        retry.fetchFailed = failure != nil

        // A manga chapter (the server's 422, or pages saved offline) belongs
        // in the manga reader; the view swaps itself for it.
        if loaded == nil, let failure, failure == .mangaChapter || failure.isConnectivity {
            var manga = failure == .mangaChapter
            if !manga, let store = app.store { manga = await store.mangaChapter(id: id, novelId: novelId) != nil }
            guard id == chapterId else { return }
            isMangaChapter = manga
        }
        guard var loaded else {
            phase = .failed(failure?.localizedDescription ?? "This chapter isn't available.")
            await evaluateLatestOffer(app: app) // ends a check waiting for this chapter
            return
        }
        let forced = forcedProgress.flatMap { $0.chapterId == id ? $0.progress : nil }
        forcedProgress = nil
        if let forced {
            // Go to latest: the other device's position wins over anything saved here.
            loaded.readProgress = forced
            await app.store?.updateChapterState(id: id, novelId: novelId, progress: forced, read: nil)
            guard id == chapterId else { return }
        }
        let offsets = TextOffsets(paragraphs: loaded.paragraphs)
        let count = loaded.paragraphs.count
        // Where to open: "Go to latest", where the reader this one replaces
        // was, a highlight's or search result's passage, the end (paging back), else the saved
        // progress. A passage not found in the text
        // falls back to the saved progress.
        var anchor: Int?
        if let forced {
            anchor = LatestPosition.paragraphIndex(progress: forced, paragraphCount: count).map(offsets.paragraphStart)
        } else if let resumeAt, resumeAt.chapterId == id {
            anchor = min(max(resumeAt.offset, 0), max(offsets.total - 1, 0))
        } else if let lookupHighlight, lookupHighlight.chapterId == id,
                  let found = HighlightMatcher.locate(lookupHighlight.excerpt, in: loaded.paragraphs) {
            anchor = offsets.paragraphStart(found.start.paragraph) + found.start.offset
        } else if let lookupPassage,
                  let found = HighlightMatcher.locatePassage(lookupPassage.text, match: lookupPassage.match, in: loaded.paragraphs) {
            anchor = offsets.paragraphStart(found.start.paragraph) + found.start.offset
        } else if openAtEndId == id, count > 0 {
            restoreToEnd = true
            anchor = offsets.paragraphStart(count - 1)
        } else if let progress = loaded.readProgress, progress < 100 {
            anchor = LatestPosition.paragraphIndex(progress: progress, paragraphCount: count).map(offsets.paragraphStart)
        }
        openAtEndId = nil
        resumeAt = nil
        self.offsets = offsets
        anchorOffset = anchor ?? 0
        content = loaded
        chapters.opened(prev: loaded.prev, next: loaded.next)
        tracker.reset(read: loaded.read, progress: loaded.readProgress)
        highlights = []
        highlightRanges = [:]
        shownProgress = restoreToEnd ? 100 : progress(forParagraph: offsets.paragraphAt(anchorOffset))
        phase = .loaded
        if loaded.downloaded { app.downloads.contentChanged() }
        prefetch(loaded.next, app: app)
        Task {
            await locateChapter(id, app: app)
            await loadHighlights(chapterId: id, app: app)
        }
        await evaluateLatestOffer(app: app)
    }

    /// "Chapter 12 of 323" from the cached chapter list (the chapter API
    /// doesn't say how many there are); nil when the list isn't cached.
    private func locateChapter(_ id: Int, app: AppModel) async {
        await chapters.loadCached(app: app)
        guard id == chapterId else { return }
        chapterPosition = chapters.chapters.flatMap { list in
            list.firstIndex { $0.id == id }.map { ChapterPosition(number: $0 + 1, count: list.count) }
        }
    }

    /// Fetches the next chapter in the background so it's ready (and offline).
    private func prefetch(_ ref: ChapterRef?, app: AppModel) {
        guard let ref, ref.downloaded != false, let client = app.client, let store = app.store else { return }
        let novelId = self.novelId
        Task(priority: .utility) {
            guard await !store.hasChapter(id: ref.id, novelId: novelId),
                  var chapter = try? await client.chapter(id: ref.id) else { return }
            if chapter.novelId == 0 { chapter.novelId = novelId }
            await store.saveChapter(chapter)
        }
    }

    /// Re-reads only the chapter's `next` link (after a check found new
    /// chapters), leaving the text and scroll position alone.
    func refreshNext(app: AppModel) async {
        guard let client = app.client, let current = content,
              current.next == nil || current.next?.downloaded == false else { return }
        let id = chapterId
        guard let fresh = try? await client.chapter(id: id),
              var latest = content, latest.id == id, fresh.next != latest.next else { return }
        latest.next = fresh.next
        content = latest
        prefetch(fresh.next, app: app)
    }

    /// Opens `ref`. Moving on to the open chapter's next chapter (Next
    /// chapter in the bars or on the end page, a tap or swipe past the last
    /// page) finishes the one being left first: it is marked read
    /// (`ReadMark`), even if its last lines never reached the tracker.
    func go(to ref: ChapterRef, app: AppModel) async {
        if ReadMark.finishesOnOpen(target: ref.id, next: content?.next?.id, loaded: hasLoadedText) {
            markFinished(app: app)
        }
        await open(chapterId: ref.id, app: app)
    }

    /// A chapter chosen in the chapter list: opened as Next/Previous do
    /// (the position in the chapter being left is saved, offline copies are
    /// used), but the chapter being left is never marked read, even when the
    /// one chosen is its next (`ReadMark.finishesOnOpen`: only moving on does).
    func jump(toChapter id: Int, app: AppModel) async {
        guard id != chapterId else { return }
        await open(chapterId: id, app: app)
    }

    /// The Chapters sheet opened: refresh the list (once per reader) and
    /// with it "Chapter 12 of 323".
    func loadChapterList(app: AppModel) async {
        await chapters.refresh(app: app)
        await locateChapter(chapterId, app: app)
    }

    /// The status line is on: it needs the chapter list for the book's
    /// percentage. The list normally comes from the cache the book page
    /// writes; a reader opened without that cache (from Home, on a fresh
    /// install) fetches it here, once, as the Chapters sheet would.
    func loadChapterListIfMissing(app: AppModel) async {
        await chapters.loadCached(app: app)
        guard chapters.chapters == nil else { return }
        await loadChapterList(app: app)
    }

    @ObservationIgnored private var spanCache: (chapterId: Int, list: [ChapterListItem]?, span: BookProgress.Span?)?

    /// Where chapter `id` sits in the whole book (`BookProgress.span`), for
    /// the status line; nil without a list or when the chapter isn't in it.
    /// Worked out again only when the list or the chapter changes, not on
    /// every page turn or scroll (comparing an unchanged array is a pointer check).
    func bookSpan(for id: Int) -> BookProgress.Span? {
        let list = chapters.chapters
        if let cached = spanCache, cached.chapterId == id, cached.list == list { return cached.span }
        let span = list.flatMap { BookProgress.span($0, currentId: id) }
        spanCache = (id, list, span)
        return span
    }

    /// The chapter on screen is the one asked for and has text to read.
    var hasLoadedText: Bool {
        guard phase == .loaded, let content else { return false }
        return content.id == chapterId && content.downloaded && !content.paragraphs.isEmpty
    }

    @ObservationIgnored private var isBookKnown = false

    /// Whether the series is a book: the saved library listing, else the saved detail.
    private func lookUpMedium(app: AppModel) async {
        let id = novelId
        if let listed = await app.cached([NovelSummary].self, .novels)?.first(where: { $0.id == id }) {
            isBook = listed.isBook
        } else if let detail = await app.cached(NovelDetail.self, .novel(id)) {
            isBook = detail.summary.isBook
        } else {
            return
        }
        isBookKnown = true
    }

    /// Opens `ref` at its end (paging back past the first page).
    func openAtEnd(_ ref: ChapterRef, app: AppModel) async {
        openAtEndId = ref.id
        await open(chapterId: ref.id, app: app)
    }

    /// Read-aloud goes on into `ref`: opened as Next and Previous do, but
    /// from its start, whatever was read of it before.
    func readOn(into ref: ChapterRef, app: AppModel) async {
        aloud.openingId = ref.id
        resumeAt = (ref.id, 0)
        await go(to: ref, app: app)
        if aloud.openingId == ref.id { aloud.openingId = nil }
    }

    private func open(chapterId id: Int, app: AppModel) async {
        // Anywhere it isn't going itself ends read-aloud.
        if aloud.openingId != id { app.readAloud.leave(self) }
        // Moving on answers the prompt ("stay") as far as this reader is
        // concerned, and ends a look-up (its position is dropped).
        latestOffer = nil
        lookupHighlight = nil
        lookupPassage = nil
        apply(hold.moveOn(), app: app)
        await leave(app: app, waitForServer: false)
        chapterId = id
        content = nil
        await load(app: app)
    }

    // MARK: Latest position

    /// First open: asks the server where this series was last read. Runs
    /// alongside `load`; any failure or slow answer simply means no prompt.
    func checkLatestPosition(app: AppModel) async {
        guard offersLatest, !firstCheckStarted else { return }
        firstCheckStarted = true
        await runCheck(app: app)
    }

    func enteredBackground() {
        if backgroundedAt == nil { backgroundedAt = Date() }
    }

    /// Back in the foreground: after a while away another device may have
    /// read further, so check again for the chapter shown (whatever the route).
    /// A check that leaving cut short runs again however short the time away.
    func becameActive(app: AppModel) async {
        let since = backgroundedAt
        backgroundedAt = nil
        let cutShort = hold.takeCutShort()
        // A look-up never asks: checking a passage isn't reading there.
        guard !hold.lookup,
              cutShort || LatestPosition.shouldRecheck(backgroundedAt: since, now: Date()) else { return }
        await runCheck(app: app)
    }

    /// The server answers again: an automatic check that failed or timed
    /// out runs once more (still under the prompt's usual rules). A reader
    /// kept on screen (keep-screen-on) never goes through the background,
    /// so this is its only second chance.
    func serverReachable(app: AppModel) async {
        guard recheckWhenReachable, !hold.lookup, hold.check == nil else { return }
        recheckWhenReachable = false
        await runCheck(app: app, retry: false)
    }

    /// "Jump to latest": asks the server now and goes there without a
    /// prompt, or says why not (`note`). Taps while a check runs are ignored.
    func jumpToLatest(app: AppModel) async {
        guard hold.check == nil else { return }
        guard app.client != nil else {
            show(LatestPosition.manualMessage(nil, position: nil))
            return
        }
        await runCheck(app: app, manual: true)
    }

    /// Holds scroll writes from now until the check ends: answered and
    /// evaluated, failed, or given up on after `checkTimeout`
    /// (`manualCheckTimeout` for "Jump to latest"). A failed automatic check
    /// is retried once when the server is reachable again (`retry`).
    private func runCheck(app: AppModel, manual: Bool = false, retry: Bool = true) async {
        guard let client = app.client else { return }
        let round = hold.startCheck(chapterId: chapterId, manual: manual)
        fetchedPosition = nil
        fetchedOther = nil
        fetchedFurthest = nil
        fetchedHasFurthest = false
        positionFetched = false
        checkIsManual = manual
        let wait = manual ? Self.manualCheckTimeout : Self.checkTimeout
        let timeout = Task { [weak self] in
            try? await Task.sleep(for: .seconds(wait))
            guard !Task.isCancelled, let self, self.hold.isCurrent(round), !self.positionFetched else { return }
            self.checkFailed(round, manual: manual, retry: retry, app: app)
        }
        let answer: PositionEnvelope?
        var failed = false
        do {
            // The request gives up just before the reader does, so a slow
            // server reads as unreachable rather than as no answer.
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
        guard hold.isCurrent(round), !positionFetched else { return } // timed out or superseded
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

    /// No answer (offline, an error, or too slow): no prompt; the manual
    /// jump says so, and an automatic check is retried once later.
    private func checkFailed(_ round: Int, manual: Bool, retry: Bool, app: AppModel) {
        guard hold.isCurrent(round) else { return }
        endCheck(round, offered: false, app: app)
        if manual {
            show(LatestPosition.manualMessage(nil, position: nil))
        } else if retry {
            recheckWhenReachable = true
        }
    }

    /// Decides once both the chapter and the server's answer are in, then
    /// ends the check. Waits (returns) only while the check's chapter is
    /// still loading; `load` calls back here when it's done.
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
        guard phase == .loaded, content?.id == check.chapterId else { return }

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
        // Ended meanwhile (the user turned the page, or a newer check started).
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
            latestOffer = LatestOffer(position: position, message: LatestPosition.message(for: position))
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
            guard hold.isCurrent(round) else { return } // the reader left or moved on meanwhile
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

    /// Whether `position` can be opened here: the chapter the check was for,
    /// one the server has downloaded, or one saved on this device (what the
    /// prompt checks before offering, and "Jump to latest" before going).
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
        tracker.current ?? content?.readProgress
    }

    /// "Go to latest": the other device's chapter at its position.
    func acceptLatestOffer(app: AppModel) async {
        guard let offer = latestOffer else { return }
        await go(to: offer.position, app: app)
    }

    /// Goes to another device's position: the prompt's "Go to latest" and
    /// "Jump to latest" both end here.
    private func go(to target: ReadingPosition, app: AppModel) async {
        latestOffer = nil
        // The position here must not replace the one being gone to.
        apply(hold.goToLatest(), app: app)
        if target.chapterId == chapterId {
            guard let progress = target.progress else { return }
            app.readAloud.leave(self)
            let index = LatestPosition.paragraphIndex(progress: progress, paragraphCount: paragraphCount) ?? 0
            anchorOffset = offsets.paragraphStart(index)
            scrollRequest = ScrollRequest(index: index)
        } else {
            forcedProgress = (target.chapterId, target.progress ?? 0)
            await open(chapterId: target.chapterId, app: app)
        }
    }

    /// Asks the view to go to the reading position: read-aloud moved it out of sight.
    func showPlace() {
        scrollRequest = ScrollRequest(index: offsets.paragraphAt(anchorOffset))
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

    func show(_ text: String) {
        note = ReaderNote(text: text)
    }

    /// The note's time is up (a newer one stays).
    func dismissNote(_ shown: ReaderNote) {
        if note == shown { note = nil }
    }

    // MARK: Progress

    /// Called as the top visible paragraph changes (scroll mode), or a page
    /// is turned to (pages mode: `offset` is the page's first line).
    func scrolled(toParagraph index: Int, offset: Int? = nil, app: AppModel) {
        guard !app.readAloud.keepsPlace(self) else { return }
        moved(toParagraph: index, offset: offset, app: app)
    }

    /// The reading position is at paragraph `index`: scrolled or turned to, or read aloud.
    func moved(toParagraph index: Int, offset: Int? = nil, app: AppModel) {
        guard isTracking, paragraphCount > 0, content?.downloaded == true else { return }
        anchorOffset = offset ?? offsets.paragraphStart(index)
        // While the end is on screen the read mark stands (and the label shows 100%).
        guard !atEnd else { return }
        let progress = progress(forParagraph: index)
        shownProgress = progress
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

    /// The end of the chapter came into view (its footer or last page, or
    /// the bottom of 95% of a scrolled chapter's paragraphs) or left it.
    /// `finished`: read aloud to its end.
    func endVisible(_ visible: Bool, finished: Bool = false, app: AppModel) {
        atEnd = visible && isTracking && content?.downloaded == true
        if visible { reachedEnd(finished: finished, app: app) }
    }

    /// The end of the chapter is on screen: mark it read, once (a look-up's
    /// chapter only after `movedByHand`).
    func reachedEnd(finished: Bool = false, app: AppModel) {
        guard isTracking, let content, content.downloaded else { return }
        shownProgress = 100
        guard hold.endCounts(finished: finished) else { return }
        markFinished(app: app)
    }

    /// The reader scrolled or turned a page themselves: from here on the end
    /// of a look-up's chapter counts. Called for gestures, taps and keys only,
    /// never for a scroll of the app's own.
    func movedByHand() {
        if hold.endWaitsForMove { hold.movedByHand() }
    }

    /// Marks the open chapter read (once): position 100 with the read flag,
    /// queued like any write. The read mark goes out regardless of the hold,
    /// and answers any prompt (it is dismissed, not declined).
    private func markFinished(app: AppModel) {
        sendTask?.cancel()
        sendTask = nil
        guard var content, tracker.reachedEnd(now: Date()) else { return }
        if latestOffer != nil {
            latestOffer = nil
            apply(hold.dismissOffer(), app: app)
        }
        content.read = true
        content.readProgress = 100
        self.content = content
        chapters.markedRead(chapterId)
        let id = chapterId, novelId = self.novelId
        // A look-up's read mark is flagged so the series' latest position
        // stays put; its position (held) is still never sent.
        let write: PendingWrite.Kind = hold.lookup
            ? .lookupRead(chapterId: id)
            : .progress(chapterId: id, progress: 100, read: true)
        Task {
            await app.store?.updateChapterState(id: id, novelId: novelId, progress: 100, read: true)
            await app.record(write, novelId: novelId)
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
        // A send scheduled before a check started waits for the hold to end.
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

    // MARK: Highlights

    /// Shows what is known at once (this session's or the cached list, plus
    /// highlights still queued), then fetches the series' list once per reader.
    private func loadHighlights(chapterId id: Int, app: AppModel) async {
        if seriesHighlights == nil {
            seriesHighlights = await app.cached([Highlight].self, .highlights(novelId))
        }
        await applyHighlights(chapterId: id, app: app)
        guard !highlightsFetched, let client = app.client,
              let fresh = await Self.fetchHighlights(novelId: novelId, client: client) else { return }
        highlightsFetched = true
        seriesHighlights = fresh
        await app.store?.save(fresh, as: .highlights(novelId))
        await applyHighlights(chapterId: id, app: app)
    }

    /// Every highlight in the series, page by page; nil if any page fails
    /// (offline, or a server without highlights).
    private static func fetchHighlights(novelId: Int, client: APIClient) async -> [Highlight]? {
        var all: [Highlight] = []
        // The list has no chapter filter; 25 pages of 200 is far beyond real use.
        for page in 1...25 {
            guard let answer = try? await client.highlights(novelId: novelId, page: page, perPage: 200) else { return nil }
            all += answer.highlights
            if !answer.hasMore || answer.highlights.isEmpty { break }
        }
        return all
    }

    /// The chapter's highlights: the series' list, ones saved here and ones
    /// still queued from earlier, each excerpt once; then where to tint.
    private func applyHighlights(chapterId id: Int, app: AppModel) async {
        let queued = PendingWrite.highlightDrafts(await app.queue?.items ?? [], chapterId: id)
        guard id == chapterId, let content, content.id == id else { return }
        var list: [Highlight] = []
        var seen = Set<String>()
        func add(_ highlight: Highlight) {
            if seen.insert(HighlightMatcher.normalize(highlight.excerpt)).inserted { list.append(highlight) }
        }
        (seriesHighlights ?? []).filter { $0.chapterId == id }.forEach(add)
        savedHere.filter { $0.chapterId == id }.forEach(add)
        for draft in queued {
            previewIds -= 1
            add(draft.preview(id: previewIds, novelId: novelId, novelName: content.novelName, chapterLabel: content.label))
        }
        highlights = list
        let matches = HighlightMatcher.matches(list, in: content.paragraphs)
        highlightRanges = HighlightMatcher.ranges(for: matches, lengths: content.paragraphs.map { $0.utf16.count })
    }

    /// Saves a highlight of the open chapter through the write queue (sent
    /// now when online, kept until it can be otherwise) and tints it at once.
    /// False when the text is empty or over the server's limits.
    @discardableResult
    func saveHighlight(excerpt: String, note: String?, app: AppModel) async -> Bool {
        guard let content, content.id == chapterId,
              let draft = HighlightDraft(chapterId: content.id, excerpt: excerpt, note: note) else { return false }
        previewIds -= 1
        let preview = draft.preview(id: previewIds, novelId: novelId, novelName: content.novelName,
                                    chapterLabel: content.label)
        savedHere.append(preview)
        // Kept with the offline copy too, so it shows when reopened offline
        // even after it was sent; the next fetch replaces the list.
        var cached = seriesHighlights ?? []
        cached.append(preview)
        seriesHighlights = cached
        await app.store?.save(cached, as: .highlights(novelId))
        await app.record(.highlight(draft), novelId: novelId)
        await applyHighlights(chapterId: content.id, app: app)
        return true
    }
}
