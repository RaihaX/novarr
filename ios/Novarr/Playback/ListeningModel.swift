import AVFoundation
import Foundation
import Observation
import os

/// What the player shows: the audiobook loaded (playing or paused) and where it is.
struct NowPlaying: Equatable, Sendable {
    /// The session (server and account) it belongs to: another one never sees it.
    var sessionId: String
    var detail: AudiobookDetail
    var timeline: AudiobookTimeline
    /// Whole-book position.
    var positionMs: Int64
    /// Listened to (as last recorded on this device or by the server): a
    /// finished book opens at the start but stays finished until played.
    var finished = false
    var playing = false
    var buffering = false
    var speed: Double = 1
    var sleep: SleepTimer = .off
    var bookmarks: [AudiobookBookmark] = []
    /// Playing from this device's download.
    var local = false
    var error: String?

    var id: Int { detail.id }
    var chapterIndex: Int { timeline.chapterIndexAt(positionMs) }
    var chapterTitle: String? { timeline.chapterAt(positionMs)?.label }
}

/// The audiobook player for the whole app (android playback/ListeningModel.kt):
/// drives `BookPlayer` in whole-book positions (`AudiobookTimeline`), keeps
/// `nowPlaying` for the UI, the lock screen and the remote controls, runs the
/// sleep timer and saves progress (`ListeningStore`: every 15 s while playing,
/// on pause, stop, seek and when the app goes to the background; kept offline
/// and sent later, last write wins by when it was recorded on this device).
/// The server turns those positions into the reader's listening activity;
/// each also carries the real time played and not yet acknowledged
/// (`PlayedTime`), measured from the player's samples here.
@MainActor
@Observable
final class ListeningModel {
    private(set) var nowPlaying: NowPlaying?
    /// A failure to open an audiobook, for the screen that asked (cleared by the next open).
    private(set) var lastError: String?
    /// Settings › Listening.
    var prefs: ListeningPrefs {
        didSet {
            guard prefs != oldValue else { return }
            prefs.save(defaults)
            applyPrefs()
            if prefs.wifiOnlyDownloads != oldValue.wifiOnlyDownloads || prefs.wifiOnlyUploads != oldValue.wifiOnlyUploads {
                network.wakeAll()
            }
        }
    }
    /// How many full players are on screen (the mini-player hides meanwhile).
    private(set) var playerScreens = 0
    /// How many readers (text, manga) are on screen: full-screen reading
    /// surfaces, so the mini-player hides meanwhile too (playback carries on).
    private(set) var readerScreens = 0
    /// Audiobooks marked unread or finished on this device (and their records
    /// since), laid over the screens' server data so a mark shows at once.
    private(set) var marks = AudiobookMarkOverlay()
    /// The last mark, for its toast with Undo (cleared by the toast).
    var markNotice: MarkNotice?

    let network: NetworkConditions
    let downloads: AudiobookDownloads
    let uploads: AudiobookUploadManager

    @ObservationIgnored private weak var app: AppModel?
    @ObservationIgnored private let defaults: UserDefaults
    @ObservationIgnored private lazy var player: BookPlayer = makePlayer()
    @ObservationIgnored private var playerMade = false
    @ObservationIgnored private let remote = RemoteControls()
    @ObservationIgnored private var store: ListeningStore?
    @ObservationIgnored private var storeSession: String?
    @ObservationIgnored private var storage: AudioStorage?
    /// The audiobook whose parts are on the player (nil: nothing, or another one).
    @ObservationIgnored private var preparedFor: Int?
    /// Play was asked for and nothing has paused it since. Whatever gets the
    /// parts ready reads it at the end, so a pause meanwhile wins.
    @ObservationIgnored private var wantsPlay = false
    /// The audiobook on its way from `open`. Asked for again meanwhile (the
    /// player's screen coming up after "Resume audiobook"), it is joined: a
    /// second load would stop what the first one has just started.
    @ObservationIgnored private var opening: Opening?
    private struct Opening {
        let id: Int
        let token = UUID()
        var play: Bool
        /// `pauses` when play was asked for.
        var pauses: Int
    }
    /// The audiobook whose parts are being made ready (`prepare`).
    @ObservationIgnored private var preparing: (id: Int, token: UUID)?
    /// Counts the pauses, for a play that is still opening its audiobook.
    @ObservationIgnored private var pauses = 0
    /// Streaming stopped with the connection and plays on when it is back.
    @ObservationIgnored private var recovery: StreamRecovery?
    @ObservationIgnored private var recoveryWait: Task<Void, Never>?
    @ObservationIgnored private var ticker: Task<Void, Never>?
    @ObservationIgnored private var lastSyncAt: Int64 = 0
    /// The last sample of real playback (`PlayedTime`); nil: no baseline.
    @ObservationIgnored private var playedSample: PlayedTime.Sample?
    /// Played time measured since each audiobook's last record (handed to the store by `record()`).
    @ObservationIgnored private var unrecordedPlayed: [Int: Int64] = [:]
    @ObservationIgnored private var lastUrlRefresh: Int64 = -.max / 2
    /// When the loaded detail was fetched from the server (nil: from the offline cache).
    @ObservationIgnored private var detailFetchedAt: Date?
    /// Paused by an interruption (a call): resumed when it ends, if the system says so.
    @ObservationIgnored private var interrupted = false
    @ObservationIgnored private var sessionObservers: [NSObjectProtocol] = []
    /// The loaded audiobook whose position is not recorded again until the
    /// reader plays or seeks: just marked (the periodic, pause and background
    /// saves must not send the old position over the mark), or opened finished
    /// (shown at the start, it stays finished until played).
    @ObservationIgnored private var holdPosition: Int?
    /// The loaded audiobook's place as last recorded, or taken over when it
    /// was loaded or moved: a save records only a place that differs (`ListeningSync.isSamePlace`).
    @ObservationIgnored private var knownPlace: ListeningSync.Place?
    /// Audiobooks the server is being asked about (`checkPlace`): another
    /// device may have a newer place. Until that is over nothing is recorded
    /// for them: the place here may be an old one, and recording it now would
    /// make it win over the newer one.
    @ObservationIgnored private var placeChecks: [Int: PlaceCheck] = [:]
    private struct PlaceCheck {
        let id = UUID()
        /// It took longer than a start waits for (`SavedCopyGrace.audiobookPeriod`).
        var late = false
        /// The newest position to record once the check is over, if the place here stands.
        var held: ListeningRecord?
    }
    /// When the server last answered about an audiobook's place.
    @ObservationIgnored private var placeAnsweredAt: [Int: ContinuousClock.Instant] = [:]
    @ObservationIgnored var clock: () -> ContinuousClock.Instant = { .now }
    /// Play was pressed and waits for the place check, until `timer` ends it.
    @ObservationIgnored private var waitingToPlay: (id: Int, timer: Task<Void, Never>)?
    /// Bookmarks accepted in this session, in the order they were sent; with
    /// `deletedBookmarks` it corrects a list fetched meanwhile.
    @ObservationIgnored private var sentBookmarks: [SentBookmark] = []
    /// The server's ids of bookmarks deleted here in this session.
    @ObservationIgnored private var deletedBookmarks: Set<Int> = []
    @ObservationIgnored private var savedDetailWork: Task<Void, Never>?
    @ObservationIgnored private let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "Listening")

    /// Signed part URLs last 24 h; a cached detail older than this gets fresh ones before streaming.
    static let urlMaxAge: TimeInterval = 20 * 60 * 60

    init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
        let prefs = ListeningPrefs.load(defaults)
        self.prefs = prefs
        let network = NetworkConditions()
        self.network = network
        var current: () -> ListeningPrefs = { prefs }
        downloads = AudiobookDownloads(network: network, prefs: { current() })
        uploads = AudiobookUploadManager(network: network, prefs: { current() })
        current = { [weak self] in self?.prefs ?? prefs }
        downloads.onChange = { [weak self] in self?.downloadsChanged() }
    }

    func attach(_ app: AppModel) {
        self.app = app
    }

    // MARK: Sessions

    /// The server or account changed (or the session ended): nothing of the
    /// last one may keep playing or show; its unsent positions stay in its file.
    func sessionChanged() {
        let active = app.flatMap { app -> (String, APIClient, OfflineStore)? in
            guard let client = app.client, let store = app.store, !app.needsSignIn else { return nil }
            return (app.sessionID, client, store)
        }
        let id = active?.0
        guard id != storeSession else { return }
        if let now = nowPlaying, now.sessionId != id {
            saveNow()
            if playerMade { player.clear() }
            preparedFor = nil
            stopWanting()
            preparing = nil
            ticker?.cancel()
            nowPlaying = nil
            remote.clear()
        }
        cancelWaitingToPlay()
        opening = nil
        // No answer will come for these any more: what was played is kept.
        for held in placeChecks.values.compactMap(\.held) { save(held) }
        placeChecks = [:]
        placeAnsweredAt = [:]
        knownPlace = nil
        storeSession = id
        // What was measured belongs to the last session (already saved with it above).
        playedSample = nil
        unrecordedPlayed = [:]
        marks.removeAll()
        markNotice = nil
        sentBookmarks = []
        deletedBookmarks = []
        holdPosition = nil
        if let active {
            let (_, client, offline) = active
            let storage = AudioStorage(storeRoot: offline.root)
            self.storage = storage
            store = ListeningStore(fileURL: storage.listeningFile)
            downloads.sessionChanged(storage: storage, client: client)
            uploads.sessionChanged(storage: storage, client: client)
            Task {
                await restoreLast()
                await flush()
            }
        } else {
            storage = nil
            store = nil
            downloads.sessionChanged(storage: nil, client: nil)
            uploads.sessionChanged(storage: nil, client: nil)
        }
    }

    /// The server stopped offering audiobooks (meta `audiobooks: false`).
    func audiobooksOffered(_ offered: Bool) {
        if !offered, nowPlaying != nil { close() }
    }

    /// The app is back in front: send what is waiting and carry on with downloads and uploads.
    func becameActive() {
        downloads.becameActive()
        Task {
            await flush()
            await uploads.refresh()
        }
    }

    // MARK: Opening

    /// Loads an audiobook at its resume position (the newer of this device's
    /// and the server's), playing if `play`. Reopening the one already loaded
    /// only plays it (or, paused, picks up bookmarks and a newer place from other devices).
    /// A downloaded one doesn't wait long for a server that doesn't answer (`SavedCopyGrace`).
    func open(_ id: Int, play: Bool) {
        if let current = nowPlaying, current.id == id {
            if play { self.play() } else if !isUnderway(current) { checkPlace(id) }
            return
        }
        if opening?.id == id {
            if play { opening?.play = true; opening?.pauses = pauses }
            return
        }
        let first = Opening(id: id, play: play, pauses: pauses)
        opening = first
        Task {
            defer { if opening?.token == first.token { opening = nil } }
            guard let app, let client = app.client, let offline = app.store, let session = storeSession else { return }
            // Leaving another book: its position is saved first.
            if nowPlaying != nil {
                refreshFromPlayer()
                record()
            }
            let sentBefore = sentBookmarks.count
            let cached = await offline.load(AudiobookDetail.self, as: Self.detailKey(id)) ?? downloads.savedDetail(id)
            let downloaded = cached.map { downloads.localFiles(id, partCount: $0.parts.count) != nil } ?? false
            var fresh: AudiobookDetail?
            var late = false
            do {
                fresh = downloaded
                    ? try await SavedCopyGrace.answer(within: SavedCopyGrace.audiobookPeriod, sleep: app.graceSleep) {
                        try await client.audiobook(id: id)
                    }
                    : try await client.audiobook(id: id)
                // No answer in time isn't a failure: the saved copy opens.
                if fresh != nil { app.noteSuccess() } else { late = true }
            } catch {
                app.noteFailure(APIError.from(error))
            }
            guard var detail = fresh ?? cached else {
                lastError = "Couldn't load this audiobook. Check your connection and try again."
                return
            }
            if let fresh {
                detail = await saveDetail(fresh, session: session, sentBefore: sentBefore, in: offline)
                detailFetchedAt = Date()
            } else {
                detailFetchedAt = nil
            }
            guard storeSession == session else { return }
            lastError = nil
            if let fresh {
                placeAnsweredAt[id] = clock()
                if placeChecks[id] != nil {
                    // Opened before, and that check is still out: this answer settles it.
                    let newer = await newerPlace(id, server: fresh.summary.progress)
                    if let held = placeChecks.removeValue(forKey: id)?.held, newer == nil { await save(held).value }
                }
            }
            await load(detail, session: session, sentBefore: sentBefore)
            guard storeSession == session, nowPlaying?.id == id else { return }
            // Asked again, with the usual wait.
            if late { checkPlace(id, late: true) }
            let asked = opening.flatMap { $0.token == first.token ? $0 : nil } ?? first
            if asked.play && pauses == asked.pauses { start() }
        }
    }

    static func detailKey(_ id: Int) -> OfflineStore.Key { .custom("audiobooks/\(id).json") }

    private func load(_ detail: AudiobookDetail, session: String, sentBefore: Int) async {
        let unsent = await unsentBookmarks(detail.id)
        let timeline = AudiobookTimeline.of(detail)
        var local = await store?.latest(detail.id)
        if let held = placeChecks[detail.id]?.held { local = held }
        let resolved = ListeningSync.resolve(local, detail.summary.progress)
        let start = ListeningSync.startPosition(resolved, totalMs: timeline.totalMs)
        cancelWaitingToPlay()
        stopWanting()
        preparing = nil
        preparedFor = nil
        if playerMade { player.clear() }
        playedSample = nil
        knownPlace = ListeningSync.Place(audiobookId: detail.id, positionMs: start, finished: resolved.finished)
        holdPosition = resolved.finished ? detail.id : nil
        let detail = corrected(detail, sentBefore: sentBefore)
        nowPlaying = NowPlaying(sessionId: session, detail: detail, timeline: timeline, positionMs: start,
                                finished: resolved.finished, speed: prefs.speed, bookmarks: shownBookmarks(detail, unsent),
                                local: downloads.localFiles(detail.id, partCount: detail.parts.count) != nil)
        await store?.setLastAudiobookId(detail.id)
        await showBookmarks() // one may have been added or sent since the queue was read
        showRemote()
    }

    /// At launch (or a sign-in): the last audiobook comes back paused where it was, from the cache.
    private func restoreLast() async {
        guard nowPlaying == nil, app?.serverMeta?.audiobooks != false, let session = storeSession,
              let id = await store?.lastAudiobookId(), let offline = app?.store else { return }
        let sentBefore = sentBookmarks.count
        guard let cached = await offline.load(AudiobookDetail.self, as: Self.detailKey(id)) ?? downloads.savedDetail(id),
              storeSession == session, nowPlaying == nil else { return }
        detailFetchedAt = nil
        await load(cached, session: session, sentBefore: sentBefore)
    }

    /// Asks the server whether another device has a newer place, unless it is
    /// being asked already: before a book starts to play, when its player
    /// opens, and after it was opened without the answer. A newer place is
    /// taken over even if the book is playing by then, since its positions were
    /// held back for that. Then positions are recorded again.
    private func checkPlace(_ id: Int, late: Bool = false) {
        guard placeChecks[id] == nil else {
            if late { placeChecks[id]?.late = true }
            return
        }
        let check = PlaceCheck(late: late)
        placeChecks[id] = check
        Task {
            await refreshDetail(id, check: check.id)
            // No answer: the place here stands.
            if placeChecks[id]?.id == check.id, let held = placeChecks.removeValue(forKey: id)?.held { save(held) }
            startWaiting(id)
        }
    }

    /// The listener chose a place (a seek, a skip, a mark): it stands,
    /// whatever an open check brings, and is recorded at once.
    private func placeChosen(_ id: Int) {
        placeChecks[id] = nil
    }

    /// The server's place for an audiobook, if it is newer than this device's last recorded one.
    private func newerPlace(_ id: Int, server: AudiobookProgress?) async -> ListeningSync.Resolved? {
        guard let server else { return nil }
        let resolved = ListeningSync.resolve(await store?.latest(id), server)
        return resolved.fromLocal ? nil : resolved
    }

    /// Records a position that waited for `checkPlace`. The task ends once it is on disk.
    @discardableResult
    private func save(_ held: ListeningRecord) -> Task<Void, Never> {
        let target = store
        return Task {
            await target?.record(held)
            Task { await flush() }
        }
    }

    // MARK: Transport

    func togglePlay() { toggle { play() } }

    private func toggle(_ play: () -> Void) {
        guard let now = nowPlaying else { return }
        if isUnderway(now) || isAboutToPlay { pause() } else { play() }
    }

    /// Playing, or about to (waiting for data): neither checked nor moved.
    private func isUnderway(_ now: NowPlaying) -> Bool {
        now.playing || playerMade && player.wantsToPlay && preparedFor == now.id
    }

    /// Play was pressed, but the place check, the parts or the connection are still awaited.
    private var isAboutToPlay: Bool { waitingToPlay != nil || isGettingReady }

    /// Past the place check: it plays as soon as the parts or the connection are there.
    private var isGettingReady: Bool { wantsPlay && (preparing != nil || recovery != nil) }

    /// Paused, stopped or replaced: nothing starts by itself any more.
    private func stopWanting() {
        wantsPlay = false
        recovery = nil
        recoveryWait?.cancel()
        recoveryWait = nil
    }

    /// Plays the loaded audiobook. Unless the server was asked just now, it is
    /// asked first whether another device has a newer place, for as long as
    /// `SavedCopyGrace` allows; after that it plays from here, and the answer
    /// may still move it (`checkPlace`).
    func play() {
        guard let now = nowPlaying else { return }
        guard needsCheck(now), placeChecks[now.id]?.late != true, let grace = app?.graceSleep else { return start() }
        guard waitingToPlay == nil else { return }
        let id = now.id
        waitingToPlay = (id, Task {
            try? await grace(SavedCopyGrace.audiobookPeriod)
            guard !Task.isCancelled else { return }
            placeChecks[id]?.late = true
            startWaiting(id)
        })
        nowPlaying?.buffering = true
        nowPlaying?.error = nil
        checkPlace(id)
    }

    /// Plays at once and asks the server meanwhile, for a play that comes from
    /// the system (the lock screen, a headset, a call that ended). The command
    /// has to be answered on the spot, and in the background the app may start
    /// audio only then: a wait could end with it suspended and silent.
    func playAtOnce() {
        guard let now = nowPlaying else { return }
        if needsCheck(now) { checkPlace(now.id, late: true) }
        start()
    }

    private func needsCheck(_ now: NowPlaying) -> Bool {
        !isUnderway(now) && !isGettingReady && ListeningSync.needsPlaceCheck(answeredAt: placeAnsweredAt[now.id], now: clock())
    }

    /// The wait for the check is over (answered, too slow, or no longer needed): play.
    private func startWaiting(_ id: Int) {
        guard waitingToPlay?.id == id, nowPlaying?.id == id else { return }
        start()
    }

    private func cancelWaitingToPlay() {
        guard let waiting = waitingToPlay else { return }
        waiting.timer.cancel()
        waitingToPlay = nil
        if nowPlaying?.id == waiting.id { nowPlaying?.buffering = false }
    }

    private func start() {
        cancelWaitingToPlay()
        guard let now = nowPlaying else { return }
        interrupted = false
        onStart()
        stopWanting() // a new start: an earlier drop no longer counts
        wantsPlay = true
        activateAudioSession()
        if preparedFor != now.id || !player.hasItems {
            beginPreparing()
        } else {
            if now.positionMs >= now.timeline.totalMs { seekTo(0) }
            player.play()
            nowPlaying?.error = nil
        }
        startTicker()
    }

    func pause() {
        pauses += 1
        cancelWaitingToPlay()
        stopWanting()
        player.pause()
        nowPlaying?.playing = false
        nowPlaying?.buffering = false
        saveNow()
        showRemote()
    }

    /// Seeks to a whole-book position (scrubber, chapter, bookmark).
    func seekTo(_ positionMs: Int64) {
        // What played up to the seek counts; the jump itself doesn't.
        refreshFromPlayer()
        guard var now = nowPlaying else { return }
        holdPosition = nil
        placeChosen(now.id)
        let target = min(max(positionMs, 0), now.timeline.totalMs)
        if preparedFor == now.id, player.hasItems {
            let part = now.timeline.toPart(target)
            player.seek(part: part.partIndex, offsetMs: part.offsetMs)
        }
        rebasePlayed(at: target)
        now.positionMs = target
        recovery?.positionMs = target
        now.sleep = SleepTimer.retarget(now.sleep, now.timeline, positionMs: target)
        nowPlaying = now
        record(chosen: true)
        showRemote()
        startWaiting(now.id)
    }

    var skipBackMs: Int64 { Int64(prefs.skipBackSeconds) * 1000 }
    var skipForwardMs: Int64 { Int64(prefs.skipForwardSeconds) * 1000 }

    func skipBack() { skip(by: -skipBackMs) }
    func skipForward() { skip(by: skipForwardMs) }

    private func skip(by delta: Int64) {
        refreshFromPlayer()
        guard let now = nowPlaying else { return }
        seekTo(now.timeline.skip(now.positionMs, delta))
    }

    func previousChapter() {
        refreshFromPlayer()
        guard let now = nowPlaying else { return }
        seekTo(now.timeline.previousChapterTarget(now.positionMs))
    }

    func nextChapter() {
        refreshFromPlayer()
        guard let now = nowPlaying, let target = now.timeline.nextChapterTarget(now.positionMs) else { return }
        seekTo(target)
    }

    func setSpeed(_ speed: Double) {
        prefs.speed = ListeningPrefs.validSpeed(speed)
    }

    // MARK: Sleep timer

    func sleepIn(_ minutes: Int) {
        nowPlaying?.sleep = SleepTimer.minutes(minutes, now: SleepTimer.monotonicNow())
        startTicker()
    }

    func sleepAtChapterEnd() {
        refreshFromPlayer()
        guard let now = nowPlaying else { return }
        nowPlaying?.sleep = SleepTimer.endOfChapter(now.timeline, positionMs: now.positionMs)
        startTicker()
    }

    func extendSleep(_ minutes: Int = 5) {
        player.volume = 1
        guard let now = nowPlaying else { return }
        nowPlaying?.sleep = SleepTimer.extend(now.sleep, minutes: minutes, now: SleepTimer.monotonicNow())
    }

    func cancelSleep() {
        player.volume = 1
        nowPlaying?.sleep = .off
    }

    // MARK: Bookmarks
    // Added through the write queue (works offline); deleting one the server has needs it to answer.

    /// A bookmark the server accepted while this session ran, and the local id it had until then.
    private struct SentBookmark {
        var localId: Int
        var audiobookId: Int
        var bookmark: AudiobookBookmark
    }

    /// Adds a bookmark here: it shows at once and is sent when the server can
    /// be reached. The error message on failure.
    func addBookmark(note: String?) async -> String? {
        refreshFromPlayer()
        guard let now = nowPlaying else { return nil }
        guard let app, app.queue != nil, now.sessionId == storeSession else { return "Not connected." }
        // The server would refuse it, perhaps long after it was made.
        guard now.bookmarks.count < AudiobookBookmarks.maxPerAudiobook else { return AudiobookBookmarks.fullMessage }
        let write = AudiobookBookmarks.write(audiobookId: now.id, positionMs: now.positionMs,
                                             durationMs: now.detail.summary.durationMs, note: note, madeAt: ListeningSync.nowMs())
        await app.enqueue(.audiobookBookmark(write))
        await showBookmarks()
        Task { await app.flushWrites() }
        return nil
    }

    /// Deletes a bookmark: one not sent yet never is, one the server has needs
    /// it to answer. The error message on failure.
    func deleteBookmark(_ bookmarkId: Int) async -> String? {
        guard let now = nowPlaying else { return nil }
        guard let app, let client = app.client, let queue = app.queue, now.sessionId == storeSession else { return "Not connected." }
        // Sent since the list was drawn, or just now: the server's one.
        func serverId() -> Int { sentBookmarks.first { $0.localId == bookmarkId }?.bookmark.id ?? bookmarkId }
        if AudiobookBookmarks.isLocal(serverId()) { await app.discardBookmark(bookmarkId) }
        let id = serverId()
        guard !AudiobookBookmarks.isLocal(id) else {
            await showBookmarks()
            return nil
        }
        do {
            try await client.deleteAudiobookBookmark(id: now.id, bookmarkId: id)
        } catch {
            return APIError.from(error).errorDescription
        }
        guard app.queue === queue else { return nil }
        deletedBookmarks.insert(id)
        // The same one still waiting (its answer was lost) would only bring it back.
        let known = nowPlaying?.id == now.id ? nowPlaying?.detail.bookmarks : nil
        let unsent = PendingWrite.bookmarks(await queue.items, audiobookId: now.id)
        for (localId, server) in AudiobookBookmarks.landed(known ?? now.detail.bookmarks, unsent) where server.id == id {
            await app.discardBookmark(localId)
        }
        let left = PendingWrite.bookmarks(await queue.items, audiobookId: now.id)
        await changeBookmarks(now.id, unsent: left, queue: queue, saved: app.store) { $0.filter { $0.id != id } }
        return nil
    }

    /// Sends a queued bookmark (`AppModel.flushWrites`) and puts the server's
    /// in its place. The queue decides by the reply whether it stays.
    func sendBookmark(_ write: BookmarkWrite, client: APIClient, queue: WriteQueue, saved: OfflineStore?) async throws -> QueuedReply {
        try await QueuedReply.of {
            let answer = try await client.deliver(write)
            let unsent = PendingWrite.bookmarks(await queue.items, audiobookId: write.audiobookId)
            guard unsent.contains(where: { $0.localId == write.localId }) else {
                // Deleted here while it was on its way.
                if let answer, (try? await client.deleteAudiobookBookmark(id: write.audiobookId, bookmarkId: answer.id)) != nil,
                   app?.queue === queue { deletedBookmarks.insert(answer.id) }
                return
            }
            // An answer that couldn't be read: shown as it was until the next refresh.
            let bookmark = answer ?? AudiobookBookmarks.local(write)
            if app?.queue === queue {
                sentBookmarks.append(SentBookmark(localId: write.localId, audiobookId: write.audiobookId, bookmark: bookmark))
            }
            await changeBookmarks(write.audiobookId, unsent: unsent, queue: queue, saved: saved) { list in
                list.filter { $0.id != bookmark.id } + [bookmark]
            }
        }
    }

    /// The loaded audiobook's list again, from the server's bookmarks and the queue (`AudiobookBookmarks.shown`).
    func showBookmarks() async {
        guard let id = nowPlaying?.id else { return }
        let session = storeSession
        let unsent = await unsentBookmarks(id)
        guard storeSession == session, let now = nowPlaying, now.id == id else { return }
        let list = shownBookmarks(now.detail, unsent)
        if list != now.bookmarks { nowPlaying?.bookmarks = list }
    }

    private func unsentBookmarks(_ id: Int) async -> [BookmarkWrite] {
        PendingWrite.bookmarks(await app?.queue?.items ?? [], audiobookId: id)
    }

    private func shownBookmarks(_ detail: AudiobookDetail, _ unsent: [BookmarkWrite]) -> [AudiobookBookmark] {
        AudiobookBookmarks.shown(detail.bookmarks, unsent, answered: Set(sentBookmarks.map(\.localId)))
    }

    /// `detail` with the bookmarks sent and deleted here since `sentBefore`
    /// (`sentBookmarks.count` when it was asked for).
    private func corrected(_ detail: AudiobookDetail, sentBefore: Int) -> AudiobookDetail {
        var detail = detail
        let sent = sentBookmarks.dropFirst(sentBefore).filter { $0.audiobookId == detail.id }.map(\.bookmark)
        detail.bookmarks = AudiobookBookmarks.refreshed(detail.bookmarks, sentSince: sent, deleted: deletedBookmarks)
        return detail
    }

    /// Changes the server's bookmarks of audiobook `id` as this device knows
    /// them: in the player (with the list shown, in one update) and in the saved copy.
    private func changeBookmarks(_ id: Int, unsent: [BookmarkWrite], queue: WriteQueue, saved: OfflineStore?,
                                 _ change: @escaping ([AudiobookBookmark]) -> [AudiobookBookmark]) async {
        var known: AudiobookDetail?
        if app?.queue === queue, var now = nowPlaying, now.id == id {
            now.detail.bookmarks = change(now.detail.bookmarks)
            now.bookmarks = shownBookmarks(now.detail, unsent)
            nowPlaying = now
            known = now.detail
        } else if app?.queue === queue {
            known = downloads.savedDetail(id)
        }
        await inSavedOrder {
            // Without a saved copy (the cache was cleared): from what is loaded, or the download's own.
            guard let saved, var detail = await saved.load(AudiobookDetail.self, as: Self.detailKey(id)) ?? known else { return }
            detail.bookmarks = change(detail.bookmarks)
            await saved.save(detail, as: Self.detailKey(id))
        }
    }

    /// Saves an answer from the server, with what was sent and deleted meanwhile.
    private func saveDetail(_ fresh: AudiobookDetail, session: String?, sentBefore: Int, in offline: OfflineStore) async -> AudiobookDetail {
        var detail = fresh
        await inSavedOrder { [self] in
            if storeSession == session { detail = corrected(fresh, sentBefore: sentBefore) }
            await offline.save(detail, as: Self.detailKey(fresh.id))
        }
        return detail
    }

    /// One change of a saved detail at a time, so neither a refresh nor a sent bookmark undoes the other.
    private func inSavedOrder(_ work: @escaping @MainActor () async -> Void) async {
        let last = savedDetailWork
        let task = Task {
            await last?.value
            await work()
        }
        savedDetailWork = task
        await task.value
    }

    // MARK: Stopping

    /// The mini-player's close: saved, stopped and forgotten (nothing comes back at the next launch).
    func close() {
        refreshFromPlayer()
        saveNow()
        pauses += 1
        cancelWaitingToPlay()
        stopWanting()
        preparing = nil
        if playerMade { player.clear() }
        preparedFor = nil
        playedSample = nil
        ticker?.cancel()
        ticker = nil
        nowPlaying = nil
        remote.clear()
        let store = store
        Task { await store?.setLastAudiobookId(nil) }
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
    }

    /// Saves the current position now (pause, the app going to the background, a stop).
    func saveNow() {
        guard nowPlaying != nil else { return }
        refreshFromPlayer()
        record()
    }

    // MARK: Read-aloud

    /// An audiobook starts to play: read-aloud stops (`AppModel` sets it).
    @ObservationIgnored var onStart: () -> Void = {}

    /// Read-aloud has the sound: what plays here is paused, and the lock
    /// screen and headset are its own until it is done (false).
    func yield(toReadAloud yielded: Bool) {
        if yielded, let now = nowPlaying, isUnderway(now) || isAboutToPlay { pause() }
        remote.yielded = yielded
        if !yielded { showRemote() }
    }

    // MARK: Player screens

    func playerAppeared() { playerScreens += 1 }
    func playerDisappeared() { playerScreens = max(playerScreens - 1, 0) }
    func readerAppeared() { readerScreens += 1 }
    func readerDisappeared() { readerScreens = max(readerScreens - 1, 0) }

    /// The mini-player shows while an audiobook is loaded, unless a full
    /// player or a reader is on screen. Counters, not flags, so nested
    /// readers (the text reader handing over to the manga reader) and the
    /// overlap of one screen leaving as the next arrives never bring it back.
    nonisolated static func showsMiniPlayer(loaded: Bool, playerScreens: Int, readerScreens: Int) -> Bool {
        loaded && playerScreens == 0 && readerScreens == 0
    }

    // MARK: Downloads

    func downloadsChanged() {
        refreshFromPlayer()
        guard let now = nowPlaying else { return }
        // Switch to (or away from) local files at the next play; never in the middle of playback.
        if !now.playing { preparedFor = nil }
    }

    // MARK: Progress

    /// Saves the current position with the played time measured since the
    /// last record (the store adds it to what the server is owed; a record made
    /// while nothing played carries whatever is still owed, possibly 0). A
    /// place that is still the one last known isn't recorded again, only the
    /// time played is kept, unless the listener chose it (`chosen`).
    private func record(finished: Bool = false, chosen: Bool = false) {
        guard let now = nowPlaying, let target = store, now.sessionId == storeSession else { return }
        // Marked (or opened finished) and not played or moved since: nothing new to record.
        guard holdPosition != now.id else { return }
        let position = finished ? now.timeline.totalMs : now.positionMs
        let record = ListeningRecord(audiobookId: now.id, positionMs: position, speed: now.speed, finished: finished,
                                     recordedAt: ListeningSync.nowMs())
        lastSyncAt = SleepTimer.monotonicNow()
        let played = unrecordedPlayed.removeValue(forKey: now.id) ?? 0
        let place = ListeningSync.Place(audiobookId: now.id, positionMs: position, finished: finished)
        guard chosen || !ListeningSync.isSamePlace(place, known: knownPlace) else {
            Task { await target.addPlayed(played, to: now.id) }
            return
        }
        knownPlace = place
        // Played to the end: that stands like a place chosen.
        if finished { placeChosen(now.id) }
        if nowPlaying?.finished != finished { nowPlaying?.finished = finished }
        // A marked audiobook played again: the screens follow this device's position.
        if marks.contains(now.id) { marks.set(record) }
        if placeChecks[now.id] != nil {
            // Not yet: the server may still answer with a newer place. The played time counts either way.
            placeChecks[now.id]?.held = record
            Task { await target.addPlayed(played, to: now.id) }
            return
        }
        Task {
            await target.record(record, played: played)
            if let app { ContinueCenter.shared.listeningChanged(app) }
            await flush()
        }
    }

    // MARK: Marks (unread / finished)

    /// Where an audiobook stands for its menus: the player's when it is the
    /// loaded one, else the server's `progress` with this device's marks over it.
    func markState(_ audiobookId: Int, server progress: AudiobookProgress?) -> AudiobookState {
        if let now = nowPlaying, now.id == audiobookId {
            return AudiobookState(positionMs: now.positionMs, finished: now.finished, speed: now.speed)
        }
        let shown = marks.progress(audiobookId, server: progress)
        return AudiobookState(positionMs: shown?.positionMs ?? 0, finished: shown?.finished ?? false,
                              speed: AudiobookMarks.validSpeed(shown?.speed))
    }

    /// Marks an audiobook unread or finished: recorded and sent like any
    /// position (kept offline, sent later), shown everywhere at once, with a
    /// toast offering Undo. `progress` is the server's, as the screen has it.
    /// `announce` takes the toast's notice instead (several marked at once share one).
    func mark(_ mark: AudiobookMark, audiobookId: Int, server progress: AudiobookProgress?,
              announce: (@MainActor (MarkNotice) -> Void)? = nil) {
        guard let session = storeSession, store != nil else { return }
        // Every screen shows it at once (the stored record follows, the same or newer).
        marks.set(AudiobookMarks.record(mark, audiobookId: audiobookId, from: markState(audiobookId, server: progress),
                                        now: ListeningSync.nowMs()))
        placeChosen(audiobookId)
        var played: Int64 = 0
        var loaded: NowPlaying?
        if var now = nowPlaying, now.id == audiobookId, now.sessionId == session {
            // The loaded one: paused first (what played up to here still counts),
            // and nothing of the old position is recorded after the mark.
            refreshFromPlayer()
            cancelWaitingToPlay()
            stopWanting()
            now = nowPlaying ?? now
            holdPosition = audiobookId
            interrupted = false
            if playerMade { player.pause() }
            now.playing = false
            now.buffering = false
            played = unrecordedPlayed.removeValue(forKey: audiobookId) ?? 0
            playedSample = nil
            loaded = now
            // Shown on the player at once.
            if mark == .unread {
                now.sleep = .off
                moveLoaded(to: 0, &now)
            }
            now.finished = mark == .finished
            nowPlaying = now
            knownPlace = ListeningSync.Place(audiobookId: audiobookId, positionMs: now.positionMs, finished: now.finished)
            showRemote()
        }
        Task {
            guard let store = self.store, self.storeSession == session else { return }
            let latest = await store.latest(audiobookId)
            var previous = AudiobookMarks.state(local: latest, server: progress)
            if let loaded {
                // The player's own place (a finished one shows the start: keep the recorded position).
                previous = AudiobookState(positionMs: loaded.finished ? previous.positionMs : loaded.positionMs,
                                          finished: loaded.finished, speed: loaded.speed)
            }
            let record = AudiobookMarks.record(mark, audiobookId: audiobookId, from: previous, now: ListeningSync.nowMs())
            let stored = await store.recordMark(record, played: played)
            guard self.storeSession == session else { return }
            self.marks.set(stored)
            if let app = self.app { ContinueCenter.shared.listeningChanged(app) }
            let notice = MarkNotice(audiobookId: audiobookId, mark: mark, previous: previous)
            if let announce { announce(notice) } else { self.markNotice = notice }
            await self.flush()
        }
    }

    /// Undo on a mark's toast: a new record puts the previous state back
    /// (newer than the mark, so it wins on this device and on the server).
    /// False when it is too late: the loaded audiobook was played or moved since.
    @discardableResult
    func undoMark(_ notice: MarkNotice) -> Bool {
        if markNotice?.id == notice.id { markNotice = nil }
        guard let session = storeSession, store != nil else { return false }
        let id = notice.audiobookId
        if var now = nowPlaying, now.id == id {
            guard holdPosition == id else { return false }
            // Back where it was on the player (a finished one opens at the start).
            if !notice.previous.finished { moveLoaded(to: notice.previous.positionMs, &now) }
            now.finished = notice.previous.finished
            nowPlaying = now
            knownPlace = ListeningSync.Place(audiobookId: id, positionMs: now.positionMs, finished: now.finished)
            showRemote()
        }
        placeChosen(id)
        let record = AudiobookMarks.restore(notice.previous, audiobookId: id, now: ListeningSync.nowMs())
        marks.set(record)
        Task {
            guard let store = self.store, self.storeSession == session else { return }
            let stored = await store.recordMark(record)
            guard self.storeSession == session else { return }
            self.marks.set(stored)
            if let app = self.app { ContinueCenter.shared.listeningChanged(app) }
            await self.flush()
        }
        return true
    }

    /// Moves the loaded audiobook (and its player, when its parts are on it) without recording.
    private func moveLoaded(to positionMs: Int64, _ now: inout NowPlaying) {
        let target = min(max(positionMs, 0), now.timeline.totalMs)
        if playerMade, preparedFor == now.id, player.hasItems {
            let part = now.timeline.toPart(target)
            player.seek(part: part.partIndex, offsetMs: part.offsetMs)
        }
        now.positionMs = target
        playedSample = nil
    }

    /// This device's latest position of each of `ids` that has one (sent or not).
    func latestRecords(_ ids: [Int]) async -> [ListeningRecord] {
        guard let store else { return [] }
        var found: [ListeningRecord] = []
        for id in ids { if let record = await store.latest(id) { found.append(record) } }
        return found
    }

    /// Sends unsent positions (also when the app returns and the network comes back).
    func flush() async {
        guard let client = app?.client, let store else { return }
        let outcome = await store.flush { record in
            _ = try await client.saveAudiobookProgress(id: record.audiobookId, positionMs: record.positionMs,
                                                       speed: record.speed, finished: record.finished,
                                                       recordedAt: ListeningSync.isoOf(record.recordedAt),
                                                       playedMs: record.playedMs)
        }
        if case .stalled = outcome { app?.noteFailure(.unreachable("Listening progress is waiting to be sent.")) }
    }

    // MARK: Internals

    private func makePlayer() -> BookPlayer {
        playerMade = true
        let player = BookPlayer()
        player.onEvent = { [weak self] event in self?.handle(event) }
        remote.register(RemoteControls.Actions(
            play: { [weak self] in self?.playAtOnce() },
            pause: { [weak self] in self?.pause() },
            toggle: { [weak self] in self?.toggle { self?.playAtOnce() } },
            skipForward: { [weak self] in self?.skipForward() },
            skipBack: { [weak self] in self?.skipBack() },
            seek: { [weak self] in self?.seekTo($0) }))
        remote.onArtwork = { [weak self] in self?.showRemote() }
        remote.setSkipIntervals(back: prefs.skipBackSeconds, forward: prefs.skipForwardSeconds)
        observeAudioSession()
        return player
    }

    private func handle(_ event: BookPlayer.Event) {
        switch event {
        case .changed:
            let wasPlaying = nowPlaying?.playing == true
            refreshFromPlayer()
            let playing = nowPlaying?.playing == true
            if wasPlaying && !playing && nowPlaying?.buffering != true { saveNow() }
            if playing {
                holdPosition = nil // played again: its positions count
                startTicker()
            }
            showRemote()
        case .ended:
            guard var now = nowPlaying else { return }
            // Played to the end: the last stretch counts.
            samplePlayed(positionMs: now.timeline.totalMs, playing: false)
            now.positionMs = now.timeline.totalMs
            now.playing = false
            now.buffering = false
            now.sleep = .off
            nowPlaying = now
            stopWanting()
            record(finished: true)
            showRemote()
        case .failed(let message, let network):
            // One failure can be told twice; the first took the parts off (`preparedFor`).
            guard let now = nowPlaying, preparedFor == now.id else { return }
            partFailed(now, message: message, network: network || !self.network.connected)
        }
    }

    /// The part playing couldn't play on (`StreamRecovery.onFailure`). In every
    /// case its parts are put on the player afresh before it plays again.
    private func partFailed(_ now: NowPlaying, message: String, network: Bool) {
        refreshFromPlayer()
        player.pause()
        saveNow()
        preparedFor = nil
        nowPlaying?.playing = false
        nowPlaying?.buffering = false
        let monotonic = SleepTimer.monotonicNow()
        switch StreamRecovery.onFailure(wantsPlay: wantsPlay, local: now.local, network: network,
                                        reloadedLately: monotonic - lastUrlRefresh <= 60_000) {
        case .stayPaused:
            break
        case .reload:
            // The pre-signed part URLs last 24 h: fetch fresh ones and carry on from here (once a minute at most).
            lastUrlRefresh = monotonic
            beginPreparing(freshDetail: true)
        case .recover:
            let first = recovery == nil
            if first {
                recovery = StreamRecovery(at: clock(), positionMs: nowPlaying?.positionMs ?? now.positionMs)
            } else {
                recovery?.failedAgain(at: clock())
            }
            nowPlaying?.buffering = true
            // Often only the connection that was open is gone: one try at once.
            if first && self.network.connected { beginPreparing(freshDetail: true) } else { waitForConnection() }
        case .giveUp:
            giveUp(now.local ? "The downloaded audio couldn't be played (\(message))." : Self.streamFailed)
        }
        showRemote()
    }

    private static let streamFailed =
        "Can't play this audio right now. Check your connection, or download the audiobook to listen offline."

    /// It won't play by itself any more: paused where it is, with `message`.
    private func giveUp(_ message: String) {
        stopWanting()
        nowPlaying?.playing = false
        nowPlaying?.buffering = false
        nowPlaying?.error = message
        showRemote()
    }

    /// Waits for the network and tries again (`StreamRecovery.step`), or gives
    /// up. `stopWanting` ends it.
    private func waitForConnection() {
        recoveryWait?.cancel()
        // Silent, the app would soon be suspended in the background.
        let time = BackgroundTime("Wait for the connection")
        recoveryWait = Task { [weak self] in
            defer { time.end() }
            while let self, !Task.isCancelled,
                  let step = self.recovery?.step(now: self.clock(), connected: self.network.connected) {
                switch step {
                case .retry: return self.beginPreparing(freshDetail: true)
                case .giveUp: return self.giveUp(Self.streamFailed)
                case .wait: try? await Task.sleep(for: .milliseconds(500))
                }
            }
        }
    }

    /// Makes the loaded audiobook's parts ready, unless that is under way; it
    /// plays then if play is still wanted. `freshDetail`: with new addresses.
    private func beginPreparing(freshDetail: Bool = false) {
        guard let now = nowPlaying else { return }
        nowPlaying?.buffering = true
        nowPlaying?.error = nil
        guard preparing?.id != now.id else { return }
        let token = UUID()
        preparing = (now.id, token)
        Task {
            if freshDetail { await refreshDetail(now.id) }
            if preparing?.token == token { await prepare(token) }
            guard preparing?.token == token else { return }
            preparing = nil
            // Nothing went on the player (no parts, no addresses): it isn't about to play.
            guard preparedFor != now.id else { return }
            stopWanting()
            nowPlaying?.buffering = false
            showRemote()
        }
    }

    /// Puts the loaded audiobook's parts on the player at the current
    /// position, playing if that is still wanted by then (`token`: unless
    /// another audiobook was loaded meanwhile).
    private func prepare(_ token: UUID) async {
        guard var now = nowPlaying else { return }
        var files = downloads.localFiles(now.id, partCount: now.detail.parts.count)
        // Streaming from a cached detail: its signed URLs may have expired, so try for fresh ones first.
        if files == nil, detailFetchedAt.map({ Date().timeIntervalSince($0) > Self.urlMaxAge }) ?? true {
            await refreshDetail(now.id)
            guard preparing?.token == token, let refreshed = nowPlaying, refreshed.id == now.id else { return }
            now = refreshed
            files = downloads.localFiles(now.id, partCount: now.detail.parts.count)
        }
        guard !now.detail.parts.isEmpty else {
            nowPlaying?.error = "This audiobook has no audio files."
            return
        }
        let urls = now.detail.parts.compactMap { files?[$0.index] ?? $0.url }
        guard urls.count == now.detail.parts.count else {
            nowPlaying?.error = "Can't reach your server. Download the audiobook to listen offline."
            return
        }
        // Suspended while it was on its way: too late to start by itself.
        if recovery?.isOver(clock()) == true { return giveUp(Self.streamFailed) }
        let part = now.timeline.toPart(now.positionMs)
        // New parts on the player: a new baseline (anything before was counted when it was read).
        playedSample = nil
        player.load(urls, part: part.partIndex, offsetMs: part.offsetMs, speed: prefs.speed, play: wantsPlay)
        preparedFor = now.id
        nowPlaying?.buffering = wantsPlay
        nowPlaying?.local = files != nil
        nowPlaying?.speed = prefs.speed
        nowPlaying?.error = nil
        showRemote()
    }

    /// The audiobook again from the server (after the owner matched it to a
    /// book or asked for its ebook), keeping the place; quiet offline.
    func refreshAudiobook(_ id: Int) async {
        await refreshDetail(id)
    }

    /// Fresh part URLs and bookmarks from the server; quiet offline. For a
    /// place check (`check`) also the server's place, if that is newer and
    /// the listener hasn't chosen another since: the book is moved there,
    /// playing or not, and what was held back is dropped. Without one it is never moved.
    private func refreshDetail(_ id: Int, check: UUID? = nil) async {
        let session = storeSession
        let sentBefore = sentBookmarks.count
        guard let client = app?.client, let offline = app?.store,
              let answer = try? await client.audiobook(id: id), storeSession == session else { return }
        let fresh = await saveDetail(answer, session: session, sentBefore: sentBefore, in: offline)
        let unsent = await unsentBookmarks(id)
        var newer = check == nil ? nil : await newerPlace(id, server: fresh.summary.progress)
        guard storeSession == session else { return }
        if check != nil { placeAnsweredAt[id] = clock() }
        if let check, placeChecks[id]?.id == check {
            if let held = placeChecks.removeValue(forKey: id)?.held, newer == nil { save(held) }
        } else {
            newer = nil // the listener chose a place, or another answer settled it
        }
        refreshFromPlayer()
        guard var now = nowPlaying, now.id == id else { return }
        detailFetchedAt = Date()
        let timeline = AudiobookTimeline.of(fresh)
        var position = now.positionMs
        if let newer {
            position = ListeningSync.startPosition(newer, totalMs: timeline.totalMs)
            // As when it opens: a finished one shows the start and stays
            // finished until played. Already playing, it is being listened to again.
            now.finished = newer.finished && !isUnderway(now)
            holdPosition = now.finished ? id : nil
            knownPlace = ListeningSync.Place(audiobookId: id, positionMs: position, finished: now.finished)
        }
        let moved = position != now.positionMs
        now.detail = corrected(fresh, sentBefore: sentBefore)
        now.timeline = timeline
        now.bookmarks = shownBookmarks(now.detail, unsent)
        now.positionMs = position
        if moved { now.sleep = SleepTimer.retarget(now.sleep, timeline, positionMs: position) }
        nowPlaying = now
        if moved, preparedFor == id, player.hasItems {
            let part = timeline.toPart(position)
            player.seek(part: part.partIndex, offsetMs: part.offsetMs)
            rebasePlayed(at: position)
        }
        await showBookmarks() // one may have been added since the queue was read
    }

    /// Reads the player's position into `nowPlaying` (as a whole-book position).
    private func refreshFromPlayer() {
        guard playerMade, var now = nowPlaying, preparedFor == now.id, let position = player.position else { return }
        now.positionMs = now.timeline.toBook(position.part, position.offsetMs)
        now.playing = player.isPlaying
        now.buffering = player.isBuffering || waitingToPlay?.id == now.id
        if now.playing, recovery?.hasRecovered(positionMs: now.positionMs) == true { recovery = nil }
        if now != nowPlaying { nowPlaying = now }
        samplePlayed(positionMs: now.positionMs, playing: now.playing)
    }

    /// Counts the real playback since the last sample (`PlayedTime.credit`:
    /// only while the player was really playing, bounded by how far the
    /// position moved, so a long gap between ticks or a suspended app counts
    /// only what was heard) toward the loaded audiobook, and makes this the
    /// new baseline.
    private func samplePlayed(positionMs: Int64, playing: Bool) {
        guard let now = nowPlaying else { return }
        let sample = PlayedTime.Sample(audiobookId: now.id, clockMs: SleepTimer.monotonicNow(), positionMs: positionMs,
                                       playing: playing, speed: now.speed)
        let credit = PlayedTime.credit(from: playedSample, to: sample)
        if credit > 0 { unrecordedPlayed[now.id, default: 0] += credit }
        playedSample = sample
    }

    /// After a seek: the baseline moves to the target (the jump isn't listening).
    private func rebasePlayed(at positionMs: Int64) {
        guard var sample = playedSample, sample.audiobookId == nowPlaying?.id else { return }
        sample.clockMs = SleepTimer.monotonicNow()
        sample.positionMs = positionMs
        playedSample = sample
    }

    /// While something is playing: the position for the UI, the sleep timer and the 15-second sync.
    private func startTicker() {
        guard ticker == nil else { return }
        ticker = Task { [weak self] in
            while !Task.isCancelled {
                guard let self else { return }
                self.refreshFromPlayer()
                guard let now = self.nowPlaying else { break }
                self.tickSleep(now)
                if now.playing, SleepTimer.monotonicNow() - self.lastSyncAt >= ListeningSync.syncIntervalMs { self.record() }
                self.showRemote()
                let waiting = self.player.wantsToPlay && self.preparedFor == now.id
                // Paused: only a duration sleep timer keeps counting.
                if !now.playing && !now.buffering && !waiting && now.sleep.durationMinutes == nil { break }
                try? await Task.sleep(for: .milliseconds(now.playing ? 500 : 1000))
            }
            self?.ticker = nil
        }
    }

    private func tickSleep(_ now: NowPlaying) {
        switch SleepTimer.decide(now.sleep, now: SleepTimer.monotonicNow(), positionMs: now.positionMs) {
        case .keep:
            break
        case .fade(let volume):
            if now.playing { player.volume = volume }
        case .stop:
            cancelWaitingToPlay()
            stopWanting()
            player.pause()
            player.volume = 1
            nowPlaying?.sleep = .off
            nowPlaying?.playing = false
            nowPlaying?.buffering = false
            saveNow()
            showRemote()
        }
    }

    private func applyPrefs() {
        if playerMade {
            player.setSpeed(prefs.speed)
            remote.setSkipIntervals(back: prefs.skipBackSeconds, forward: prefs.skipForwardSeconds)
        }
        if nowPlaying?.speed != prefs.speed { nowPlaying?.speed = prefs.speed }
        showRemote()
    }

    private func showRemote() {
        guard playerMade else { return }
        if let now = nowPlaying { remote.show(now) } else { remote.clear() }
    }

    // MARK: Audio session

    private func activateAudioSession() {
        let session = AVAudioSession.sharedInstance()
        do {
            try session.setCategory(.playback, mode: .spokenAudio, policy: .longFormAudio)
            try session.setActive(true)
        } catch {
            log.error("Audio session: \(error.localizedDescription, privacy: .public)")
        }
    }

    private func observeAudioSession() {
        let center = NotificationCenter.default
        sessionObservers.append(center.addObserver(forName: AVAudioSession.interruptionNotification, object: nil,
                                                   queue: .main) { [weak self] note in
            let type = (note.userInfo?[AVAudioSessionInterruptionTypeKey] as? UInt).flatMap(AVAudioSession.InterruptionType.init)
            let options = (note.userInfo?[AVAudioSessionInterruptionOptionKey] as? UInt)
                .map(AVAudioSession.InterruptionOptions.init(rawValue:)) ?? []
            MainActor.assumeIsolated { self?.interruption(type, shouldResume: options.contains(.shouldResume)) }
        })
        sessionObservers.append(center.addObserver(forName: AVAudioSession.routeChangeNotification, object: nil,
                                                   queue: .main) { [weak self] note in
            let reason = (note.userInfo?[AVAudioSessionRouteChangeReasonKey] as? UInt)
                .flatMap(AVAudioSession.RouteChangeReason.init)
            // Headphones unplugged (or a Bluetooth device gone): pause, as Android's "becoming noisy".
            guard reason == .oldDeviceUnavailable else { return }
            MainActor.assumeIsolated { self?.pause() }
        })
    }

    private func interruption(_ type: AVAudioSession.InterruptionType?, shouldResume: Bool) {
        switch type {
        case .began:
            // About to play counts too: it must not start in the middle of the call.
            if nowPlaying?.playing == true || isAboutToPlay { interrupted = true }
            pauses += 1
            cancelWaitingToPlay()
            stopWanting()
            refreshFromPlayer()
            nowPlaying?.playing = false
            nowPlaying?.buffering = false
            saveNow()
            showRemote()
        case .ended:
            if interrupted && shouldResume { playAtOnce() }
            interrupted = false
        default:
            break
        }
    }
}
