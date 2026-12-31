import Foundation
import Testing
@testable import Novarr

private let madeAt: Int64 = 1_800_000_000_000

private func unsent(_ localId: Int, _ positionMs: Int64, _ note: String? = nil, tried: Bool = false) -> BookmarkWrite {
    BookmarkWrite(localId: localId, audiobookId: 12, positionMs: positionMs, note: note, madeAt: madeAt, tried: tried)
}

private func server(_ id: Int, _ positionMs: Int64, _ note: String? = nil, at: Int64? = madeAt + 1_000) -> AudiobookBookmark {
    AudiobookBookmark(id: id, positionMs: positionMs, note: note, createdAt: at.map(ListeningSync.isoOf))
}

/// The rules, as Android's AudiobookBookmarksTest.
@Suite("Audiobook bookmarks: the rules")
struct AudiobookBookmarksTests {
    @Test func aNewBookmarkIsKeptAsTheServerWillStoreIt() {
        func write(_ positionMs: Int64, of durationMs: Int64 = 8_000, _ note: String? = nil) -> BookmarkWrite {
            AudiobookBookmarks.write(localId: -1, audiobookId: 12, positionMs: positionMs, durationMs: durationMs, note: note, madeAt: madeAt)
        }
        #expect(write(9_000, "  a note \n") == unsent(-1, 8_000, "a note"))
        #expect(write(1, "   ").note == nil)
        #expect(write(1, String(repeating: "x", count: 600)).note?.count == 500)
        // An emoji of seven code points, never cut in half: 71 of them are 497.
        #expect(write(1, String(repeating: "👨‍👩‍👧‍👦", count: 100)).note == String(repeating: "👨‍👩‍👧‍👦", count: 71))
        // The length isn't known: the position stands.
        #expect(write(9_000, of: 0).positionMs == 9_000)
        #expect((0..<100).allSatisfy { _ in AudiobookBookmarks.isLocal(AudiobookBookmarks.newLocalId()) })
    }

    @Test func unsentOnesShowInTheirPlaceByPosition() {
        let shown = AudiobookBookmarks.shown([server(3, 5_000), server(4, 9_000)], [unsent(-7, 7_000, "here"), unsent(-2, 1_000)])
        #expect(shown.map(\.id) == [-2, 3, -7, 4])
        #expect(shown[2].note == "here")
        #expect(shown[2].createdAt == ListeningSync.isoOf(madeAt))
    }

    @Test func theServersIdReplacesTheLocalOneWithoutReordering() {
        // All at the same position (paused): the server's by id, then the unsent ones as made.
        let known = [server(4, 5_000, "b"), server(3, 5_000, "a")]
        let waiting = [unsent(-1, 5_000, "c"), unsent(-9, 5_000, "d")]
        #expect(AudiobookBookmarks.shown(known, waiting).map(\.note) == ["a", "b", "c", "d"])
        // The first was answered for, and is still in the queue for a moment.
        let after = AudiobookBookmarks.shown(known + [server(5, 5_000, "c")], waiting, answered: [-1])
        #expect(after.map(\.note) == ["a", "b", "c", "d"])
        #expect(after.map(\.id) == [3, 4, 5, -9])
    }

    @Test func aRefreshKeepsUnsentOnesAndHidesTheOneThatLanded() {
        let waiting = [unsent(-1, 5_000, "here", tried: true), unsent(-2, 6_000, tried: true)]
        #expect(AudiobookBookmarks.shown([server(9, 5_000, "here")], waiting).map(\.id) == [9, -2])
    }

    @Test func onlyTheSamePositionNoteAndTimeIsTheSameBookmark() {
        let write = unsent(-1, 5_000, "here", tried: true)
        let tolerance = AudiobookBookmarks.clockToleranceMs
        #expect(AudiobookBookmarks.isSame(server(9, 5_000, "here"), write))
        // Sent days after it was made.
        #expect(AudiobookBookmarks.isSame(server(9, 5_000, "here", at: madeAt + 5 * 86_400_000), write))
        // The device's clock a little ahead; no time from the server.
        #expect(AudiobookBookmarks.isSame(server(9, 5_000, "here", at: madeAt - tolerance), write))
        #expect(AudiobookBookmarks.isSame(server(9, 5_000, "here", at: nil), write))
        #expect(!AudiobookBookmarks.isSame(server(9, 5_000, "here", at: madeAt - tolerance - 1), write))
        #expect(!AudiobookBookmarks.isSame(server(9, 5_001, "here"), write))
        #expect(!AudiobookBookmarks.isSame(server(9, 5_000), write))
        #expect(AudiobookBookmarks.isSame(server(9, 5_000, ""), unsent(-1, 5_000)))
    }

    @Test func aServerBookmarkStandsForOneTriedWriteAtMost() {
        let twins = [unsent(-1, 5_000, tried: true), unsent(-2, 5_000, tried: true)]
        #expect(Set(AudiobookBookmarks.landed([server(9, 5_000)], twins).keys) == [-1])
        // Never sent: it can't be there.
        #expect(AudiobookBookmarks.landed([server(9, 5_000)], [unsent(-1, 5_000)]).isEmpty)
    }

    @Test func aListFetchedMeanwhileIsCorrected() {
        let fresh = [server(3, 1_000), server(4, 2_000)]
        #expect(AudiobookBookmarks.refreshed(fresh, sentSince: [server(4, 2_000), server(5, 500)], deleted: [3]).map(\.id) == [4, 5])
    }

    @Test func aBookmarkOnlyAdds() {
        func write(_ kind: PendingWrite.Kind, novelId: Int? = 1) -> PendingWrite {
            PendingWrite(id: UUID(), kind: kind, recordedAt: Date(), novelId: novelId)
        }
        let bookmark = write(.audiobookBookmark(unsent(-1, 1_000)), novelId: nil)
        for other in [write(.setRead(chapterId: 12, read: true)), bookmark, write(.bulkRead(.all(novelId: 1, read: true)))] {
            #expect(!WriteOrder.sameTarget(bookmark, other))
            #expect(!WriteOrder.sameTarget(other, bookmark))
        }
        #expect(!bookmark.kind.movesPosition)
        #expect(!PendingWrite.containsChapterWrite([bookmark], chapterId: 12))
    }
}

/// Bookmarks in the write queue, as Android's BookmarkWriteTest.
@Suite("Audiobook bookmarks: the queue")
struct BookmarkQueueTests {
    private static let offline: @Sendable (PendingWrite.Kind, Int) async throws -> QueuedReply = { _, _ in
        throw APIError.unreachable("no route")
    }

    private func client(contentType: String = "application/json", _ seen: Locked<[String]> = Locked([]),
                        _ answer: @escaping @Sendable (String) -> (Int, String)) -> APIClient {
        StubURLProtocol.client(contentType: contentType) { request, _ in
            let method = request.httpMethod ?? ""
            seen.mutate { $0.append(method) }
            let (status, body) = answer(method)
            return (status, Data(body.utf8))
        }
    }

    private static func detail(_ bookmarks: String) -> String {
        #"{"audiobook":{"id":12,"title":"The Book","bookmarks":[\#(bookmarks)]}}"#
    }

    @Test func madeOfflineItSurvivesARestartAndIsSent() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000, "here")))
        #expect(await queue.flush(send: Self.offline) == .stalled(sent: 0, remaining: 1))
        let reopened = WriteQueue(fileURL: file)
        // Tried: the server may have it.
        #expect(PendingWrite.bookmarks(await reopened.items, audiobookId: 12) == [unsent(-1, 5_000, "here", tried: true)])
        #expect(PendingWrite.bookmarks(await reopened.items, audiobookId: 13).isEmpty)
        let seen = Locked<[String]>([])
        let client = client(seen) { $0 == "GET" ? (200, Self.detail("")) : (201, #"{"bookmark":{"id":9,"position_ms":5000}}"#) }
        #expect(await reopened.flush(using: client) == .drained(sent: 1, dropped: 0))
        #expect(seen.value == ["GET", "POST"])
        #expect(await WriteQueue(fileURL: file).count == 0)
    }

    @Test func triedIsOnDiskBeforeTheFirstSend() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000)))
        _ = await queue.flush { kind, _ in
            #expect(kind == .audiobookBookmark(unsent(-1, 5_000))) // it goes out as never tried
            #expect(await WriteQueue(fileURL: file).items.map(\.kind) == [.audiobookBookmark(unsent(-1, 5_000, tried: true))])
            throw APIError.unreachable("lost")
        }
    }

    @Test func theFirstSendAsksNothingFirst() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000)))
        let seen = Locked<[String]>([])
        _ = await queue.flush(using: client(seen) { _ in (201, #"{"bookmark":{"id":9,"position_ms":5000}}"#) })
        #expect(seen.value == ["POST"])
    }

    @Test func aLostAnswerNeverMakesASecondBookmark() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000, "here")))
        _ = await queue.flush(send: Self.offline)
        let created = ListeningSync.isoOf(madeAt + 500)
        let seen = Locked<[String]>([])
        let client = client(seen) { _ in (200, Self.detail(#"{"id":9,"position_ms":5000,"note":"here","created_at":"\#(created)"}"#)) }
        #expect(await queue.flush(using: client) == .drained(sent: 1, dropped: 0))
        #expect(seen.value == ["GET"])
    }

    @Test func deletedBeforeItWasSentItNeverIs() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000)))
        await queue.enqueue(.audiobookBookmark(unsent(-2, 6_000)))
        #expect(await queue.discardBookmark(-1))
        #expect(await !queue.discardBookmark(-1))
        #expect(await WriteQueue(fileURL: file).items.map(\.kind) == [.audiobookBookmark(unsent(-2, 6_000))])
    }

    @Test(arguments: [404, 422]) func refusedByNovarrItIsDroppedAndTheRestGoesOn(status: Int) async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000, tried: true))) // looks first: that refusal drops it too
        await queue.enqueue(.audiobookBookmark(unsent(-2, 6_000)))
        await queue.enqueue(.setRead(chapterId: 5, read: true), novelId: 1)
        let client = StubURLProtocol.client { request, _ in
            request.url?.path.contains("audiobooks") == true ? (status, Data(#"{"message":"gone"}"#.utf8)) : (200, Data("{}".utf8))
        }
        #expect(await queue.flush(using: client) == .drained(sent: 1, dropped: 2))
    }

    @Test(arguments: [false, true]) func aSignInPageOrAServerErrorIsNoAnswer(tried: Bool) async {
        for client in [client(contentType: "text/html") { _ in (200, "<html>Welcome</html>") }, client { _ in (503, "{}") }] {
            let queue = WriteQueue(fileURL: temporaryFile())
            await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000, tried: tried)))
            #expect(await queue.flush(using: client) == .stalled(sent: 0, remaining: 1))
        }
    }

    @Test func anAcceptedBookmarkWithAnUnreadableAnswerIsDelivered() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000)))
        #expect(await queue.flush(using: client { _ in (201, "[]") }) == .drained(sent: 1, dropped: 0))
    }

    @Test func signedOutItWaitsForTheNextSignIn() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.audiobookBookmark(unsent(-1, 5_000)))
        #expect(await queue.flush(using: client { _ in (401, #"{"code":"unauthenticated"}"#) }) == .unauthenticated(sent: 0, remaining: 1))
    }
}

/// The player's list while the server is away, slow or losing its answers.
@Suite("Audiobook bookmarks: the player", .serialized)
@MainActor
struct BookmarkPlayerTests {
    /// A server with one audiobook; `mode` says what becomes of a request.
    private final class Server: @unchecked Sendable {
        enum Mode { case up, down, losesAnswers }
        private let lock = NSLock()
        private var _mode = Mode.up
        private var marks: [[String: Any]] = [["id": 3, "position_ms": 5_000, "note": "First"]]
        private var nextId = 10
        private var log: [String] = []

        var mode: Mode {
            get { lock.withLock { _mode } }
            set { lock.withLock { _mode = newValue } }
        }
        var ids: [Int] { lock.withLock { marks.compactMap { $0["id"] as? Int } } }
        var requests: [String] { lock.withLock { log } }

        /// Holds the answer (already worked out) of the next request with this method.
        func holdNext(_ method: String, _ prepare: @escaping @Sendable (Data) -> StubURLProtocol.Held) {
            lock.withLock { holder = (method, prepare) }
        }
        private var holder: (method: String, prepare: @Sendable (Data) -> StubURLProtocol.Held)?

        func answer(_ request: URLRequest, _ body: Data?) throws -> (status: Int, body: Data) {
            try lock.withLock {
                let method = request.httpMethod ?? ""
                guard request.url?.path.contains("/audiobooks/12") == true else { return (404, Data("{}".utf8)) }
                if request.url?.path.hasSuffix("/progress") == true { return (200, Data("{}".utf8)) }
                if _mode == .down { throw URLError(.notConnectedToInternet) }
                log.append(method)
                var status = 200
                var out: [String: Any] = [:]
                switch method {
                case "POST":
                    var mark = (body.flatMap { try? JSONSerialization.jsonObject(with: $0) } as? [String: Any]) ?? [:]
                    mark["id"] = nextId
                    mark["created_at"] = ListeningSync.isoOf(ListeningSync.nowMs())
                    nextId += 1
                    marks.append(mark)
                    status = 201
                    out = ["bookmark": mark]
                case "DELETE":
                    marks.removeAll { $0["id"] as? Int == request.url.flatMap { Int($0.lastPathComponent) } }
                    status = 204
                default:
                    out = ["audiobook": ["id": 12, "title": "Book", "duration_ms": 600_000, "bookmarks": marks,
                                         "parts": [["index": 0, "url": "http://parts.test/0", "mime": "audio/mpeg",
                                                    "duration_ms": 600_000, "start_ms": 0, "size_bytes": 1]]]]
                }
                if _mode == .losesAnswers { throw URLError(.networkConnectionLost) }
                let data = status == 204 ? Data() : try JSONSerialization.data(withJSONObject: out)
                if let holder, holder.method == method {
                    self.holder = nil
                    throw holder.prepare(data)
                }
                return (status, data)
            }
        }
    }

    private struct Setup {
        let server = Server()
        let defaults: UserDefaults
        let storage: URL
        let session: URLSession

        init() throws {
            let server = server
            let (base, session) = StubURLProtocol.register { try server.answer($0, $1) }
            self.session = session
            let id = UUID().uuidString
            defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
            defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
            storage = FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)")
        }

        /// The app as launched (again).
        @MainActor func launch() -> AppModel {
            let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                               storageBase: storage, refreshMetaOnLaunch: false)
            app.retrySleep = { _ in try await Task.sleep(for: .seconds(3600)) } // the tests say when
            return app
        }
    }

    private func opened(_ setup: Setup) async throws -> AppModel {
        let app = setup.launch()
        app.listening.open(12, play: false)
        try await eventually("the audiobook") { app.listening.nowPlaying != nil }
        return app
    }

    private func ids(_ app: AppModel) -> [Int] { app.listening.nowPlaying?.bookmarks.map(\.id) ?? [] }
    private func notes(_ app: AppModel) -> [String?] { app.listening.nowPlaying?.bookmarks.map(\.note) ?? [] }
    private func saved(_ app: AppModel) async -> [Int] {
        await app.store?.load(AudiobookDetail.self, as: ListeningModel.detailKey(12))?.bookmarks.map(\.id) ?? []
    }

    /// Sends what is queued, the way the app's retry loop does (its wait is
    /// the tests' to end, `Setup.launch`). The app flushes by itself too: when
    /// it starts, when the network monitor first reports, after a bookmark is
    /// made. A flush asked for while one of those runs is `.busy` and sends
    /// nothing, so it is asked again until one is this test's own or finds
    /// the queue empty.
    private func flushed(_ app: AppModel) async throws {
        try await eventually("a flush that isn't busy") { await app.flushWrites() != .busy }
    }

    private func eventually(_ what: Comment, _ condition: @MainActor () async -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(10)
        while !(await condition()) {
            if ContinuousClock.now > deadline {
                Issue.record("Timed out waiting for \(what)")
                return
            }
            try await Task.sleep(for: .milliseconds(10))
        }
    }

    @Test func madeOfflineItShowsAtOnceSurvivesARestartAndIsSent() async throws {
        let setup = try Setup()
        var app = try await opened(setup)
        setup.server.mode = .down
        app.listening.seekTo(60_000)
        #expect(await app.listening.addBookmark(note: " here ") == nil)
        #expect(notes(app) == ["First", "here"])
        #expect(app.pendingWrites == 1)
        try await eventually("the failed send") { !app.isReachable }

        app = setup.launch()
        try await eventually("the audiobook back") { self.notes(app) == ["First", "here"] }
        #expect(ids(app).last.map(AudiobookBookmarks.isLocal) == true)
        // An unsent one is a place like any other.
        app.listening.seekTo(app.listening.nowPlaying?.bookmarks.last?.positionMs ?? 0)
        #expect(app.listening.nowPlaying?.positionMs == 60_000)

        setup.server.mode = .up
        try await flushed(app)
        #expect(ids(app) == [3, 10])
        #expect(notes(app) == ["First", "here"])
        #expect(await saved(app) == [3, 10])
        #expect(app.pendingWrites == 0)
        #expect(setup.server.ids == [3, 10])
    }

    @Test func aLostAnswerIsFoundAgain() async throws {
        let setup = try Setup()
        let app = try await opened(setup)
        setup.server.mode = .losesAnswers
        app.listening.seekTo(60_000)
        _ = await app.listening.addBookmark(note: nil)
        try await eventually("the lost answer") { !app.isReachable }
        #expect(setup.server.ids == [3, 10])
        setup.server.mode = .up
        // A refresh meanwhile shows the server's, once.
        await app.listening.refreshAudiobook(12)
        #expect(ids(app) == [3, 10])
        try await flushed(app)
        #expect(ids(app) == [3, 10])
        #expect(setup.server.ids == [3, 10])
        #expect(app.pendingWrites == 0)
    }

    @Test func deletedOfflineBeforeItWasSent() async throws {
        let setup = try Setup()
        let app = try await opened(setup)
        setup.server.mode = .down
        app.listening.seekTo(60_000)
        _ = await app.listening.addBookmark(note: nil)
        let local = try #require(ids(app).last)
        #expect(await app.listening.deleteBookmark(local) == nil)
        #expect(ids(app) == [3])
        #expect(app.pendingWrites == 0)
        // One the server has still needs it.
        #expect(await app.listening.deleteBookmark(3) != nil)
        #expect(ids(app) == [3])
        setup.server.mode = .up
        try await flushed(app)
        #expect(setup.server.ids == [3])
        #expect(await app.listening.deleteBookmark(3) == nil)
        #expect(ids(app).isEmpty)
        #expect(await saved(app).isEmpty)
    }

    @Test func deletedWhileItIsOnItsWayTheServersCopyGoesToo() async throws {
        let setup = try Setup()
        let app = try await opened(setup)
        let held = Locked<StubURLProtocol.Held?>(nil)
        setup.server.holdNext("POST") { data in
            let answer = StubURLProtocol.Held(status: 201, body: String(decoding: data, as: UTF8.self))
            held.mutate { $0 = answer }
            return answer
        }
        app.listening.seekTo(60_000)
        _ = await app.listening.addBookmark(note: nil)
        try await eventually("the send") { held.value != nil }
        let local = try #require(ids(app).last)
        #expect(await app.listening.deleteBookmark(local) == nil)
        #expect(ids(app) == [3])
        held.value?.release()
        try await eventually("the server's copy gone") { setup.server.ids == [3] }
        #expect(ids(app) == [3])
    }

    @Test func aRefreshOnItsWayLosesNothing() async throws {
        let setup = try Setup()
        let app = try await opened(setup)
        let held = Locked<StubURLProtocol.Held?>(nil)
        // The list as it was before the bookmark below was made, and with the one deleted below.
        setup.server.holdNext("GET") { data in
            let answer = StubURLProtocol.Held(body: String(decoding: data, as: UTF8.self))
            held.mutate { $0 = answer }
            return answer
        }
        let refresh = Task { await app.listening.refreshAudiobook(12) }
        try await eventually("the refresh") { held.value != nil }
        app.listening.seekTo(60_000)
        _ = await app.listening.addBookmark(note: nil)
        try await eventually("the bookmark sent") { self.ids(app) == [3, 10] }
        #expect(await app.listening.deleteBookmark(3) == nil)
        held.value?.release()
        await refresh.value
        #expect(ids(app) == [10])
        #expect(await saved(app) == [10])
    }

    @Test func aFullAudiobookRefusesHere() async throws {
        let setup = try Setup()
        let app = try await opened(setup)
        setup.server.mode = .down
        for _ in 1..<500 { await app.queue?.enqueue(.audiobookBookmark(AudiobookBookmarks.write(audiobookId: 12, positionMs: 1, durationMs: 0, note: nil, madeAt: 1))) }
        await app.listening.showBookmarks()
        #expect(ids(app).count == 500)
        #expect(await app.listening.addBookmark(note: nil) == "You have 500 bookmarks in this audiobook already: delete some first.")
        #expect(await app.queue?.count == 499)
    }
}
