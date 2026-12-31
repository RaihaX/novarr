import Foundation
import Testing
@testable import Novarr

@Suite("Chapter downloads: another try, and Wi-Fi only")
@MainActor
struct ChapterDownloadTests {
    private let store = OfflineStore(root: temporaryFile("store").deletingLastPathComponent())
    private let waits = Locked<[Duration]>([])

    private func manager(wifiOnly: Bool = false) throws -> (manager: DownloadManager, network: NetworkConditions) {
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        let network = NetworkConditions()
        let manager = DownloadManager(network: network, defaults: defaults)
        let waits = waits
        manager.retrySleep = { wait in waits.mutate { $0.append(wait) } }
        manager.wifiOnly = wifiOnly
        return (manager, network)
    }

    /// A server that answers the chapter requests with `statuses` in turn (nil: no connection), then with the chapter.
    private func client(_ statuses: [Int?], asked: Locked<Int>) -> APIClient {
        StubURLProtocol.client { _, _ in
            asked.mutate { $0 += 1 }
            let turn = asked.value - 1
            if statuses.indices.contains(turn) {
                guard let status = statuses[turn] else { throw URLError(.networkConnectionLost) }
                return (status, Data("{}".utf8))
            }
            return (200, Data(#"{"chapter": {"id": 5, "novel_id": 7, "label": "Chapter 5", "downloaded": true, "paragraphs": ["Text."]}}"#.utf8))
        }
    }

    private func eventually(_ what: Comment, _ condition: () -> Bool) async throws {
        for _ in 0..<500 {
            if condition() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
        Issue.record("Timed out waiting for \(what)")
    }

    @Test func whatIsTriedAgain() {
        #expect(ChapterRetry.delay(afterAttempt: 1, .timedOut) == .seconds(1))
        #expect(ChapterRetry.delay(afterAttempt: 2, .unreachable("")) == .seconds(3))
        #expect(ChapterRetry.delay(afterAttempt: 3, .timedOut) == nil)
        #expect(ChapterRetry.delay(afterAttempt: 1, .http(status: 503, message: nil)) == .seconds(1))
        for status in [400, 401, 403, 404, 408, 422, 429] {
            #expect(ChapterRetry.delay(afterAttempt: 1, .http(status: status, message: nil)) == nil)
        }
        #expect(ChapterRetry.delay(afterAttempt: 1, .cancelled) == nil)
        #expect(ChapterRetry.delay(afterAttempt: 1, .decoding("")) == nil)
    }

    @Test func aDropAndAServerErrorAreTriedAgain() async throws {
        let (manager, _) = try manager()
        let asked = Locked(0)
        manager.start(novelId: 7, chapterIds: [5], client: client([nil, 502], asked: asked), store: store)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(asked.value == 3)
        #expect(waits.value == [.seconds(1), .seconds(3)])
        #expect(manager.lastMessage[7] == "Saved 1 chapters for offline reading.")
        #expect(await store.hasChapter(id: 5, novelId: 7))
    }

    @Test func threeFailuresAreEnough() async throws {
        let (manager, _) = try manager()
        let asked = Locked(0)
        manager.start(novelId: 7, chapterIds: [5], client: client([500, 500, 500, 500], asked: asked), store: store)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(asked.value == 3)
        #expect(manager.lastMessage[7] == "Saved 0 chapters; 1 couldn't be fetched.")
    }

    @Test func aRefusalIsNot() async throws {
        let (manager, _) = try manager()
        let asked = Locked(0)
        manager.start(novelId: 7, chapterIds: [5], client: client([404], asked: asked), store: store)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(asked.value == 1)
        #expect(waits.value.isEmpty)
    }

    @Test func aMangaPageThatFailsIsReportedForAnotherTry() async throws {
        let (base, session) = StubURLProtocol.register { _, _ in (503, Data()) }
        let pages = try Fixture.decode(MangaPages.self, json: """
        {"chapter": {"id": 11, "novel_id": 7, "label": "Chapter 11"}, "pages": [{"page": 1, "url": "\(base.absoluteString)/1"}]}
        """)
        await #expect(throws: APIError.http(status: 503, message: nil)) {
            try await DownloadManager.saveManga(pages, novelId: 7, store: store, session: session)
        }
    }

    @Test func theSwitchIsOffAndIsKept() throws {
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        let network = NetworkConditions()
        let manager = DownloadManager(network: network, defaults: defaults)
        #expect(!manager.wifiOnly)
        manager.wifiOnly = true
        #expect(DownloadManager(network: network, defaults: defaults).wifiOnly)
    }

    /// Wi-Fi only, on a mobile network: waiting, nothing asked.
    private func waiting(_ asked: Locked<Int>) async throws -> (manager: DownloadManager, network: NetworkConditions) {
        let (manager, network) = try manager(wifiOnly: true)
        try await Task.sleep(for: .milliseconds(200)) // the monitor's own first word
        network.update(connected: true, expensive: true)
        manager.start(novelId: 7, chapterIds: [5], client: client([], asked: asked), store: store)
        try await eventually("the wait") { manager.jobs[7]?.waitingForWifi == true }
        try await Task.sleep(for: .milliseconds(100))
        #expect(asked.value == 0)
        return (manager, network)
    }

    @Test func onWifiOnlyItWaitsAndCarriesOnWithWifi() async throws {
        let asked = Locked(0)
        let (manager, network) = try await waiting(asked)
        network.update(connected: false, expensive: false)
        try await Task.sleep(for: .milliseconds(100))
        #expect(manager.jobs[7]?.waitingForWifi == true)
        network.update(connected: true, expensive: false)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(asked.value == 1)
        #expect(manager.lastMessage[7] == "Saved 1 chapters for offline reading.")
    }

    @Test func turningTheSwitchOffLetsItGo() async throws {
        let (manager, _) = try await waiting(Locked(0))
        manager.wifiOnly = false
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(manager.lastMessage[7] == "Saved 1 chapters for offline reading.")
    }

    @Test func aWaitingDownloadCanBeCancelled() async throws {
        let asked = Locked(0)
        let (manager, _) = try await waiting(asked)
        manager.cancel(novelId: 7)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(asked.value == 0)
        #expect(manager.lastMessage[7] == "Download cancelled after 0 chapters.")
    }

    // MARK: Cut short, continued and cleaned up

    /// Page 1 of a manga chapter, saved without the index that would complete it.
    private func partial(_ chapterId: Int, novelId: Int = 7) throws -> URL {
        let page = store.pageFile(novelId: novelId, chapterId: chapterId, page: 1)
        try FileManager.default.createDirectory(at: page.deletingLastPathComponent(), withIntermediateDirectories: true)
        try Data([1]).write(to: page)
        return page.deletingLastPathComponent()
    }

    private func exists(_ url: URL) -> Bool { FileManager.default.fileExists(atPath: url.path) }

    @Test func whatTheConnectionCutShortStaysWantedAndGoesOn() async throws {
        let (manager, _) = try manager()
        let asked = Locked(0)
        manager.start(novelId: 7, chapterIds: [5], client: client([nil, nil, nil], asked: asked), store: store)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(await store.wantedChapters() == [7: .init(chapters: [5], manga: false)])

        // The app is started again.
        let (next, _) = try self.manager()
        let client = client([], asked: Locked(0))
        await next.resume(client: client, store: store) { false } // another session by now
        #expect(!next.isDownloading(7))
        await next.resume(client: client, store: store) { true }
        #expect(next.isDownloading(7))
        try await eventually("the end") { !next.isDownloading(7) }
        #expect(await store.hasChapter(id: 5, novelId: 7))
        #expect(await store.wantedChapters() == [:])
    }

    @Test func aRefusedChapterIsNotAskedForAgain() async throws {
        let (manager, _) = try manager()
        manager.start(novelId: 7, chapterIds: [5], client: client([404], asked: Locked(0)), store: store)
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(await store.wantedChapters() == [:])
    }

    @Test func whatIsHereAlreadyIsntFetchedAgain() async throws {
        let asked = Locked(0)
        let client = client([], asked: asked)
        await store.saveChapter(try await client.chapter(id: 5))
        await store.want(novelId: 7, chapterIds: [5], manga: false)
        let (manager, _) = try manager()
        await manager.resume(client: client, store: store) { true }
        #expect(!manager.isDownloading(7))
        #expect(asked.value == 1)
        #expect(await store.wantedChapters() == [:])
    }

    @Test(arguments: [false, true]) func cancellingCleansUpButTheEndOfTheSessionDoesNot(session: Bool) async throws {
        let (manager, _) = try manager()
        let client = StubURLProtocol.client { _, _ in throw StubURLProtocol.NoAnswer() }
        let pages = try partial(5)
        manager.start(novelId: 7, chapterIds: [5, 6], manga: true, client: client, store: store)
        try await Task.sleep(for: .milliseconds(100))
        #expect(await store.wantedChapters()?[7]?.chapters == [5, 6])
        if session { manager.cancelAll() } else { manager.cancel(novelId: 7) }
        try await eventually("the end") { !manager.isDownloading(7) }
        #expect(await store.wantedChapters()?[7]?.chapters == (session ? [5, 6] : nil))
        #expect(exists(pages) == session)
    }

    @Test func theLaunchSweepTakesOnlyTheUnwanted() async throws {
        let orphan = try partial(5), wanted = try partial(6), other = try partial(9, novelId: 8), complete = try partial(10)
        await store.saveMangaIndex(try Fixture.decode(MangaPages.self, json: #"{"chapter": {"id": 10}}"#), novelId: 7)
        await store.want(novelId: 7, chapterIds: [6], manga: true)
        await store.sweepPartialChapters()
        #expect(!exists(orphan) && !exists(other))
        #expect(exists(wanted) && exists(complete))
    }

    @Test func askingForMoreKeepsWhatWasWanted() async {
        await store.want(novelId: 7, chapterIds: [1, 2], manga: true)
        await store.want(novelId: 7, chapterIds: [2, 3], manga: true)
        #expect(await store.wantedChapters() == [7: .init(chapters: [1, 2, 3], manga: true)])
        await store.settle(novelId: 7, chapterIds: [1])
        #expect(await store.wantedChapters() == [7: .init(chapters: [2, 3], manga: true)])
        await store.settle(novelId: 7)
        #expect(await store.wantedChapters() == [:])
    }
}
