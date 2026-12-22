import Foundation
import Testing
@testable import Novarr

/// Never ends by itself, so the request always comes first; cancelled with it.
private let never: @Sendable (TimeInterval) async throws -> Void = { _ in try await Task.sleep(for: .seconds(3600)) }
/// The period is over at once.
private let atOnce: @Sendable (TimeInterval) async throws -> Void = { _ in }

@Suite("Grace period for a saved chapter")
struct SavedCopyGraceTests {
    @Test func anAnswerInTimeIsUsed() async throws {
        #expect(try await SavedCopyGrace.answer(sleep: never) { "fresh" } == "fresh")
    }

    @Test func noAnswerInTimeIsNilAndCancelsTheRequest() async throws {
        let cancelled = Locked(false)
        let waited = Locked<[TimeInterval]>([])
        let answer = try await SavedCopyGrace.answer(sleep: { seconds in waited.mutate { $0.append(seconds) } }) {
            do {
                try await Task.sleep(for: .seconds(3600))
            } catch {
                cancelled.mutate { $0 = true }
                throw error
            }
            return "late"
        }
        #expect(answer == nil)
        #expect(cancelled.value)
        #expect(waited.value == [1.5])
    }

    @Test func anErrorInTimeIsPassedOn() async {
        await #expect(throws: APIError.http(status: 500, message: nil)) {
            _ = try await SavedCopyGrace.answer(sleep: never) { () async throws -> String in
                throw APIError.http(status: 500, message: nil)
            }
        }
    }
}

/// The readers themselves, against a stub server.
@Suite("Opening a saved chapter")
@MainActor
struct SavedChapterLoadTests {
    private func makeApp(_ handler: @escaping StubURLProtocol.Handler) -> AppModel {
        let (base, session) = StubURLProtocol.register(handler)
        let id = UUID().uuidString
        let defaults = UserDefaults(suiteName: "novarr-tests-\(id)") ?? .standard
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        return AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                        storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                        refreshMetaOnLaunch: false)
    }

    private func chapter(_ text: String) throws -> ChapterContent {
        try Fixture.decode(ChapterContent.self, json: #"{"id": 5, "novel_id": 2, "label": "Five", "paragraphs": ["\#(text)"]}"#)
    }

    private func pages(_ label: String) throws -> MangaPages {
        try Fixture.decode(MangaPages.self, json: """
        {"chapter": {"id": 5, "novel_id": 2, "label": "\(label)"}, "pages": [{"page": 1, "url": "http://x.test/1"}]}
        """)
    }

    @Test func theSavedTextShowsWhenTheServerIsSilent() async throws {
        let app = makeApp { _, _ in throw StubURLProtocol.NoAnswer() }
        app.graceSleep = atOnce
        await app.store?.saveChapter(try chapter("saved"))
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        #expect(model.phase == .loaded)
        #expect(model.isShowingCache)
        #expect(model.content?.paragraphs == ["saved"])
        #expect(app.isReachable) // running out of time isn't a failure
    }

    @Test func aQuickAnswerStillReplacesTheSavedText() async throws {
        let app = makeApp { _, _ in
            (200, Data(#"{"chapter": {"id": 5, "novel_id": 2, "label": "Five", "paragraphs": ["fresh"]}}"#.utf8))
        }
        app.graceSleep = never
        await app.store?.saveChapter(try chapter("saved"))
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        #expect(!model.isShowingCache)
        #expect(model.content?.paragraphs == ["fresh"])
        #expect(await app.store?.chapter(id: 5, novelId: 2)?.paragraphs == ["fresh"])
    }

    @Test func withoutASavedCopyThereIsNoGracePeriod() async {
        let app = makeApp { _, _ in (500, Data(#"{"message":"Server Error"}"#.utf8)) }
        app.graceSleep = { _ in Issue.record("nothing saved: the full wait applies") }
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        #expect(model.phase == .failed(APIError.http(status: 500, message: "Server Error").localizedDescription))
    }

    @Test func savedMangaPagesShowWhenTheServerIsSilent() async throws {
        let app = makeApp { _, _ in throw StubURLProtocol.NoAnswer() }
        app.graceSleep = atOnce
        await app.store?.saveMangaIndex(try pages("saved"), novelId: 2)
        let model = MangaReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        #expect(model.phase == .loaded)
        #expect(model.isShowingCache)
        #expect(model.pages?.chapter.label == "saved")
        #expect(app.isReachable)
    }
}

/// Moving between chapters while a position is on its way to the server.
@Suite("Changing chapter with a position to send")
@MainActor
struct ChapterChangeTests {
    /// Chapters 4, 5 and 6 of series 2, text and manga. The server answers
    /// reads; the first `answered` writes too, and later ones never.
    private struct Server {
        let app: AppModel
        let storage: URL
        let base: URL
        let posts: Locked<[String]>
    }

    private func server(answered: Int) -> Server {
        let posts = Locked<[String]>([])
        let (base, session) = StubURLProtocol.register { request, _ in
            let path = request.url?.path ?? ""
            if request.httpMethod == "POST" {
                posts.mutate { $0.append(path) }
                guard posts.value.count <= answered else { throw StubURLProtocol.NoAnswer() }
                return (200, Data("{}".utf8))
            }
            for id in [4, 5, 6] {
                if path.hasSuffix("/chapters/\(id)") { return (200, Data(Self.text(id, progress: nil).utf8)) }
                if path.hasSuffix("/chapters/\(id)/pages") { return (200, Data(Self.manga(id, progress: nil).utf8)) }
            }
            return (404, Data("{}".utf8))
        }
        let (app, storage) = makeApp(base, session)
        return Server(app: app, storage: storage, base: base, posts: posts)
    }

    private func makeApp(_ base: URL, _ session: URLSession) -> (AppModel, URL) {
        let id = UUID().uuidString
        let defaults = UserDefaults(suiteName: "novarr-tests-\(id)") ?? .standard
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let storage = FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)")
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: storage, refreshMetaOnLaunch: false)
        app.graceSleep = never
        return (app, storage)
    }

    nonisolated private static func links(_ id: Int) -> String {
        #""prev": {"id": \#(id - 1), "label": "p"}, "next": {"id": \#(id + 1), "label": "n"}"#
    }

    nonisolated private static func text(_ id: Int, progress: Int?) -> String {
        let paragraphs = (0..<20).map { "\"p\($0)\"" }.joined(separator: ",")
        return #"{"chapter": {"id": \#(id), "novel_id": 2, "label": "c", "read_progress": \#(progress.map(String.init) ?? "null"), "paragraphs": [\#(paragraphs)], \#(links(id))}}"#
    }

    nonisolated private static func manga(_ id: Int, progress: Int?) -> String {
        let pages = (1...20).map { #"{"page": \#($0), "url": "http://x.test/\#($0)"}"# }.joined(separator: ",")
        return #"{"chapter": {"id": \#(id), "novel_id": 2, "label": "c", "progress": \#(progress.map(String.init) ?? "null")}, "pages": [\#(pages)], \#(links(id))}"#
    }

    private func eventually(_ what: Comment, _ condition: @MainActor () async -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(5)
        while !(await condition()) {
            if ContinuousClock.now > deadline {
                Issue.record("Timed out waiting for \(what)")
                return
            }
            try await Task.sleep(for: .milliseconds(10))
        }
    }

    /// Chapter 5 open with one position sent and a newer one (`moved` to a
    /// second place) still waiting for its turn, and no flush running.
    private func readingText(_ server: Server) async throws -> ReaderModel {
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: server.app)
        model.isTracking = true
        model.scrolled(toParagraph: 4, app: server.app)
        try await eventually("first position sent") {
            let left = await server.app.queue?.count
            return server.posts.value.count == 1 && left == 0
        }
        model.scrolled(toParagraph: 10, app: server.app)
        return model
    }

    /// What a later flush, against a server that answers again, sends.
    private func laterFlush(_ server: Server) async -> [String] {
        let sent = Locked<[String]>([])
        let client = StubURLProtocol.client { request, _ in
            sent.mutate { $0.append(request.url?.path ?? "") }
            return (200, Data("{}".utf8))
        }
        let file = OfflineStore.directory(for: server.base, base: server.storage).appending(path: OfflineStore.writeQueueFileName)
        _ = await WriteQueue(fileURL: file).flush(using: client)
        return sent.value
    }

    @Test func thePreviousChapterDoesNotWaitForThePosition() async throws {
        let server = server(answered: 1)
        let model = try await readingText(server)
        let moving = Task { await model.go(to: ChapterRef(id: 4, label: "p"), app: server.app) }
        try await eventually("previous chapter") { model.content?.id == 4 && model.phase == .loaded }
        await moving.value
        #expect(await server.app.queue?.items.map(\.kind) == [
            .progress(chapterId: 5, progress: ProgressTracker.progress(index: 10, count: 20), read: false)])
        // It was put on the wire, once.
        try await eventually("the position's request") { server.posts.value.count == 2 }
        #expect(await laterFlush(server) == ["/api/v1/chapters/5/progress"])
    }

    @Test func theNextChapterDoesNotWaitForTheReadMark() async throws {
        let server = server(answered: 1)
        let model = try await readingText(server)
        let moving = Task { await model.go(to: ChapterRef(id: 6, label: "n"), app: server.app) }
        try await eventually("next chapter") { model.content?.id == 6 && model.phase == .loaded }
        await moving.value
        try await eventually("the read mark queued") {
            await server.app.queue?.items.last?.kind == .progress(chapterId: 5, progress: 100, read: true)
        }
        #expect(await laterFlush(server).last == "/api/v1/chapters/5/progress")
    }

    @Test func theNextMangaChapterChosenInTheListDoesNotWaitEither() async throws {
        let server = server(answered: 1)
        let model = MangaReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: server.app)
        model.isTracking = true
        model.pageShown(4, app: server.app)
        try await eventually("first position sent") {
            let left = await server.app.queue?.count
            return server.posts.value.count == 1 && left == 0
        }
        model.pageShown(10, app: server.app)
        let moving = Task { await model.jump(toChapter: 6, app: server.app) }
        try await eventually("next chapter") { model.pages?.chapter.id == 6 && model.phase == .loaded }
        await moving.value
        #expect(await server.app.queue?.items.map(\.kind) == [
            .progress(chapterId: 5, progress: MangaProgress.progress(page: 10, count: 20), read: false)])
        #expect(await laterFlush(server) == ["/api/v1/chapters/5/progress"])
    }

    @Test func leavingTheReaderStillWaitsForThePosition() async throws {
        let server = server(answered: 1)
        let model = try await readingText(server)
        let left = Locked(false)
        let leaving = Task {
            await model.leave(app: server.app)
            left.mutate { $0 = true }
        }
        try await eventually("the position's request") { server.posts.value.count == 2 }
        try await Task.sleep(for: .milliseconds(100))
        #expect(!left.value)
        leaving.cancel() // ends the request that would never be answered
        await leaving.value
        #expect(await server.app.queue?.count == 1)
    }

    // MARK: Coming back to a chapter whose position is on the wire

    /// The server reads the chapter for the GET before it stores the
    /// position, but the position's answer arrives first: the write is queued
    /// when the load starts and gone when the (old) chapter comes in.
    private func racingApp(_ old: String) -> (AppModel, Locked<Bool>) {
        let posted = Locked(false)
        let (base, session) = StubURLProtocol.register { request, _ in
            let isWrite = request.httpMethod == "POST"
            if isWrite { posted.mutate { $0 = true } }
            Thread.sleep(forTimeInterval: 0.15)
            return (200, Data((isWrite ? "{}" : old).utf8))
        }
        return (makeApp(base, session).0, posted)
    }

    private func startSending(_ app: AppModel, _ posted: Locked<Bool>) async throws -> Task<WriteQueue.FlushOutcome?, Never> {
        await app.queue?.enqueue(.progress(chapterId: 5, progress: 80, read: false), novelId: 2)
        let flush = Task { await app.flushWrites() }
        try await eventually("the position's request") { posted.value }
        #expect(await app.hasUnsentWrite(chapterId: 5))
        return flush
    }

    @Test func aPositionDeliveredDuringTheLoadIsNotUndone() async throws {
        let (app, posted) = racingApp(Self.text(5, progress: 10))
        var saved = try Fixture.decode(ChapterEnvelope.self, json: Self.text(5, progress: 80)).chapter
        saved.read = true
        await app.store?.saveChapter(saved)
        let flush = try await startSending(app, posted)
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        // Which flush call delivered it doesn't matter (the app starts its own
        // too, and a second one answers "busy"): only that it has left the queue.
        _ = await flush.value
        try await eventually("the position's delivery") { await !app.hasUnsentWrite(chapterId: 5) }
        #expect(!model.isShowingCache)
        #expect(model.content?.readProgress == 80)
        #expect(model.content?.read == true)
        #expect(await app.store?.chapter(id: 5, novelId: 2)?.readProgress == 80)
    }

    @Test func aMangaPositionDeliveredDuringTheLoadIsNotUndone() async throws {
        let (app, posted) = racingApp(Self.manga(5, progress: 10))
        await app.store?.saveMangaIndex(try Fixture.decode(MangaPages.self, json: Self.manga(5, progress: 80)), novelId: 2)
        let flush = try await startSending(app, posted)
        let model = MangaReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        // Which flush call delivered it doesn't matter (the app starts its own
        // too, and a second one answers "busy"): only that it has left the queue.
        _ = await flush.value
        try await eventually("the position's delivery") { await !app.hasUnsentWrite(chapterId: 5) }
        #expect(!model.isShowingCache)
        #expect(model.pages?.chapter.progress == 80)
        #expect(await app.store?.mangaChapter(id: 5, novelId: 2)?.chapter.progress == 80)
    }
}
