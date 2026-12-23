import Foundation
import Testing
import UIKit
@testable import Novarr

@Suite("novarr:// links")
struct AppLinkTests {
    private func link(_ text: String) -> AppLink? { URL(string: text).flatMap(AppLink.init) }

    @Test func theKnownLinks() {
        #expect(link("novarr://continue") == .continueReading)
        #expect(link("novarr://listen") == .resumeAudiobook)
        #expect(link("novarr://continue/40/1203") == .read(novelId: 40, chapterId: 1203, paged: false))
        #expect(link("novarr://continue/40/1203/pages") == .read(novelId: 40, chapterId: 1203, paged: true))
        #expect(link("novarr://listen/12") == .player(audiobookId: 12))
        #expect(link("NOVARR://Continue") == .continueReading)
    }

    @Test(arguments: [
        "novarr://", "novarr:continue", "novarr:///continue", "novarr://settings", "novarr://continue/", "novarr://continue/40",
        "novarr://continue/40/", "novarr://continue/40/x", "novarr://continue/40/12/other", "novarr://continue/40/12/pages/1",
        "novarr://continue/-4/12", "novarr://continue/+4/12", "novarr://continue/0/12", "novarr://continue/4.5/12",
        "novarr://continue/%34/12", "novarr://continue/٤/12", "novarr://continue/99999999999999999999/1",
        "novarr://continue?chapter=1", "novarr://continue#1", "novarr://user@continue", "novarr://continue:80",
        "novarr://listen/12/play", "novarr://listen/abc", "novarr://x/book.epub",
        "https://continue", "file:///continue", "file:///tmp/book.epub",
    ])
    func anythingElseIsNone(_ text: String) {
        #expect(link(text) == nil)
    }

    @Test(arguments: [AppLink.continueReading, .resumeAudiobook, .player(audiobookId: 7),
                      .read(novelId: 1, chapterId: 2, paged: false), .read(novelId: 1, chapterId: 2, paged: true)])
    func writtenAndReadBack(_ link: AppLink) {
        #expect(AppLink(link.url) == link)
    }

    @Test func filesAreNotOurs() {
        #expect(!AppLink.isOurs(URL(filePath: "/tmp/book.epub")))
        #expect(AppLink.isOurs(URL(string: "novarr://x/book.epub")!))
    }
}

/// Made-up items for the suites below.
private enum Make {
    static func date(_ iso: String) -> Date { Date(timeIntervalSince1970: Double(ListeningSync.parseInstant(iso) ?? 0) / 1000) }

    static func item(_ id: Int, chapter: Int, at: Date? = nil, medium: String = Medium.novel, label: String? = nil) -> ContinueItem {
        var novel = makeNovel(id: id, name: "Series \(id)", read: 25, total: 100, lastReadAt: at)
        novel.medium = medium
        return ContinueItem(novel: novel, chapter: ChapterRef(id: chapter, label: label ?? "Chapter \(chapter)", chapter: Double(chapter),
                                                              book: nil, downloaded: true))
    }

    static func book(_ id: Int, at position: Int64 = 60_000, of duration: Int64 = 600_000, finished: Bool = false,
                     updated: String? = nil) -> AudiobookSummary {
        AudiobookSummary(id: id, title: "Audiobook \(id)", durationMs: duration,
                         progress: AudiobookProgress(positionMs: position, finished: finished, updatedAt: updated))
    }

    static func record(_ id: Int, at position: Int64, _ iso: String, finished: Bool = false) -> ListeningRecord {
        ListeningRecord(audiobookId: id, positionMs: position, finished: finished, recordedAt: ListeningSync.parseInstant(iso) ?? 0)
    }
}

@Suite("What there is to continue")
struct ContinueRuleTests {
    private let morning = "2026-12-10T09:00:00Z", noon = "2026-12-10T12:00:00Z", evening = "2026-12-10T19:00:00Z"

    @Test func nothing() {
        #expect(ContinueRule.reading([]) == nil)
        #expect(ContinueRule.listening([]) == nil)
        #expect(ContinueRule.latest(nil, nil) == nil)
    }

    @Test func readingIsHomesFirst() {
        let items = [Make.item(1, chapter: 5, at: Make.date(morning)), Make.item(2, chapter: 9, at: Make.date(noon))]
        #expect(ContinueRule.reading(items)?.item.novel.id == 1)
        #expect(ContinueRule.reading(items)?.at == Make.date(morning))
        // Read here and not sent yet: later than the server knows.
        #expect(ContinueRule.reading(items, unsent: [1: Make.date(evening)])?.at == Make.date(evening))
    }

    /// A series as the server sends it.
    private func sent(lastRead: String, place: String?) throws -> ContinueItem {
        let position = place.map { #", "position_at": \#($0)"# } ?? ""
        let novel = try Fixture.decode(NovelSummary.self, json: #"{"id": 1, "name": "Series 1", "last_read_at": "\#(lastRead)"\#(position)}"#)
        return ContinueItem(novel: novel, chapter: ChapterRef(id: 5, label: "Chapter 5"))
    }

    @Test func aChapterHalfReadOnAnotherDeviceCounts() throws {
        // Its last finished chapter is older than the audiobook, the place in the next one newer.
        let reading = ContinueRule.reading([try sent(lastRead: morning, place: "\"\(evening)\"")])
        #expect(reading?.at == Make.date(evening))
        let audiobook = ContinueRule.listening([Make.book(2, updated: noon)])
        #expect(ContinueRule.latest(reading, audiobook)?.key == "r-1")
        // The audiobook was listened to after that.
        let earlier = ContinueRule.reading([try sent(lastRead: "2026-12-09T09:00:00Z", place: "\"\(morning)\"")])
        #expect(earlier?.at == Make.date(morning))
        #expect(ContinueRule.latest(earlier, audiobook)?.key == "l-2")
        // A chapter marked read later than the place moved, and reading not sent yet.
        let marked = try sent(lastRead: evening, place: "\"\(morning)\"")
        #expect(ContinueRule.reading([marked])?.at == Make.date(evening))
        #expect(ContinueRule.reading([try sent(lastRead: morning, place: "\"\(noon)\"")], unsent: [1: Make.date(evening)])?.at == Make.date(evening))
    }

    @Test(arguments: [nil, "null"])
    func withoutAPlaceTheLastChapterReadTells(_ place: String?) throws {
        let item = try sent(lastRead: morning, place: place)
        #expect(item.novel.positionAt == nil)
        let reading = ContinueRule.reading([item])
        #expect(reading?.at == Make.date(morning))
        #expect(ContinueRule.latest(reading, ContinueRule.listening([Make.book(2, updated: noon)]))?.key == "l-2")
    }

    @Test func listeningIsTheLatestInProgress() {
        let items = [Make.book(1, updated: morning), Make.book(2, updated: noon), Make.book(3, finished: true, updated: evening),
                     Make.book(4, at: 0, updated: evening)]
        #expect(ContinueRule.listening(items)?.book.id == 2)
        #expect(ContinueRule.listening([items[2], items[3]]) == nil)
        // Without times: the server's order.
        #expect(ContinueRule.listening([Make.book(8), Make.book(7)])?.book.id == 8)
    }

    @Test func thisDevicesPositionsCount() {
        let items = [Make.book(2, updated: noon), Make.book(1, updated: morning)]
        let found = ContinueRule.listening(items, records: [Make.record(1, at: 300_000, evening)])
        #expect(found?.book.id == 1)
        #expect(found?.book.progress?.positionMs == 300_000)
        #expect(found?.at == Make.date(evening))
        // Finished here: the next one. An older record than the server's: no difference.
        #expect(ContinueRule.listening(items, records: [Make.record(2, at: 600_000, evening, finished: true)])?.book.id == 1)
        #expect(ContinueRule.listening(items, records: [Make.record(2, at: 1, morning)])?.book.progress?.positionMs == 60_000)
    }

    @Test func theLoadedAudiobookCountsOnceStarted() {
        let loaded = AudiobookSummary(id: 9, title: "New", durationMs: 600_000)
        #expect(ContinueRule.listening([], loaded: loaded) == nil)
        #expect(ContinueRule.listening([Make.book(2, updated: noon)], records: [Make.record(9, at: 5_000, evening)], loaded: loaded)?.book.id == 9)
    }

    @Test func whicheverWasUsedLast() {
        let reading = ContinueRule.Reading(item: Make.item(1, chapter: 5), at: Make.date(noon))
        func listening(_ at: String?) -> ContinueRule.Listening { .init(book: Make.book(2), at: at.map(Make.date)) }
        #expect(ContinueRule.latest(reading, listening(evening))?.key == "l-2")
        #expect(ContinueRule.latest(reading, listening(morning))?.key == "r-1")
        #expect(ContinueRule.latest(reading, listening(nil))?.key == "r-1")
        #expect(ContinueRule.latest(reading, nil)?.key == "r-1")
        #expect(ContinueRule.latest(nil, listening(nil))?.key == "l-2")
    }
}

@Suite("What was read last on this device")
struct RecentReadingTests {
    private let start = Date(timeIntervalSince1970: 1_800_000_000)
    private func chapters(_ count: Int, read: Int) -> [ChapterListItem] {
        (1...count).map {
            ChapterListItem(id: $0, chapter: Double($0), book: 0, label: "Chapter \($0)", downloaded: true, read: $0 <= read,
                            readProgress: nil, note: false, state: nil, reason: nil, downloadedAt: nil, wordCount: nil)
        }
    }

    @Test func aFinishedChapterLeadsToTheNext() {
        var recent = RecentReading()
        #expect(recent.readAt == nil)
        recent.add(.progress(chapterId: 5, progress: 100, read: true), novelId: 40, at: start)
        recent.add(.progress(chapterId: 6, progress: 0, read: false), novelId: 40, at: start + 60)
        // Opened, not read yet: when it was read is the chapter before.
        #expect(recent.readAt == start)
        #expect(recent.item(Make.item(40, chapter: 5), novel: nil, chapters: chapters(9, read: 4))?.chapter.id == 6)
        // Not in the saved Home: from the library.
        #expect(recent.item(nil, novel: makeNovel(id: 40, name: "S"), chapters: chapters(9, read: 4))?.chapter.label == "Chapter 6")
        #expect(recent.item(nil, novel: nil, chapters: chapters(9, read: 4)) == nil)
        #expect(recent.item(nil, novel: makeNovel(id: 40, name: "S"), chapters: []) == nil)
    }

    @Test func oneSeriesAndABoundedNumber() {
        var recent = RecentReading()
        recent.add(.setRead(chapterId: 1, read: true), novelId: 40, at: start) // a hand mark isn't reading
        #expect(recent.writes.isEmpty)
        for i in 1...50 { recent.add(.progress(chapterId: i, progress: 100, read: true), novelId: 40, at: start) }
        #expect(recent.writes.count == RecentReading.limit)
        recent.add(.progress(chapterId: 70, progress: 10, read: false), novelId: 41, at: start)
        recent.add(.progress(chapterId: 70, progress: 20, read: false), novelId: 41, at: start + 1)
        recent.add(.setRead(chapterId: 3, read: true), novelId: 40, at: start + 2)
        #expect(recent.novelId == 41)
        #expect(recent.writes.count == 1)
        #expect(recent.readAt == start + 1)
    }

    @Test func onceSentOnlyItsTimeStays() {
        var recent = RecentReading()
        recent.add(.progress(chapterId: 6, progress: 40, read: false), novelId: 40, at: start)
        recent = recent.settled
        #expect(recent.writes.isEmpty)
        #expect(recent.readAt == nil)
        #expect(recent.settled == recent)
        func dated(_ id: Int, _ at: Date?) -> Date? { recent.dated(.init(item: Make.item(id, chapter: 6), at: at))?.at }
        #expect(dated(40, start - 60) == start)
        #expect(dated(40, nil) == start)
        #expect(dated(40, start + 60) == start + 60) // read later on another device
        #expect(dated(41, start - 60) == start - 60)
        #expect(recent.dated(nil) == nil)
        recent.add(.progress(chapterId: 1, progress: 5, read: false), novelId: 41, at: start + 90)
        #expect(recent.settledAt == nil)
    }
}

@Suite("The Continue widget's snapshot")
struct ContinueSnapshotTests {
    @Test func wording() {
        #expect(ContinueText.place(Make.book(1, at: 42 * 60_000, of: 100 * 60_000)) == "42% · 58 min left")
        #expect(ContinueText.place(Make.book(1, at: 60 * 60_000, of: 250 * 60_000)) == "24% · 3 h 10 min left")
        #expect(ContinueText.place(Make.book(1, at: 599_999)) == "99% · 0 min left")
        #expect(ContinueText.place(Make.book(1, of: 0)) == "Audiobook")
        #expect(ContinueText.chapter(Make.item(1, chapter: 4, medium: Medium.comic)) == "Issue 4")
        #expect(ContinueText.chapter(Make.item(1, chapter: 4, label: "Chapter 4: Ashes")) == "Chapter 4: Ashes")
        let read = ContinueSnapshot(.reading(Make.item(1, chapter: 5)), owner: "a")
        #expect(read.spoken == "Continue reading: Series 1, Chapter 5")
        #expect(ContinueSnapshot(.listening(Make.book(2)), owner: "a").heading == "Continue listening")
        #expect(ContinueText.spokenNothing == "Novarr. Nothing in progress")
    }

    @Test func aTapGoesToThePlaceShown() {
        let read = ContinueSnapshot(.reading(Make.item(40, chapter: 7)), owner: "a")
        #expect(read.link == .read(novelId: 40, chapterId: 7, paged: false))
        #expect(read.fraction == 0.25)
        #expect(ContinueSnapshot(.reading(Make.item(40, chapter: 7, medium: Medium.manga)), owner: "a").link
                == .read(novelId: 40, chapterId: 7, paged: true))
        #expect(ContinueSnapshot(.listening(Make.book(12)), owner: "a").link == .player(audiobookId: 12))
    }

    @Test func savedAndReadBack() throws {
        let store = ContinueSnapshotStore(directory: temporaryFile("continue"))
        #expect(store.read() == nil)
        #expect(!store.remove())
        var snapshot = ContinueSnapshot(.listening(Make.book(12)), owner: "a")
        snapshot.cover = "one.jpg"
        try store.write(snapshot, cover: Data([1, 2]))
        #expect(store.read() == snapshot)
        #expect(store.coverData(snapshot) == Data([1, 2]))
        // The next one takes its cover's place.
        var next = snapshot
        next.cover = "two.jpg"
        try store.write(next, cover: Data([3]))
        #expect(!store.hasCover("one.jpg"))
        #expect(store.coverData(next) == Data([3]))
        // The same cover again: not handed over a second time, and kept.
        try store.write(next, cover: nil)
        #expect(store.hasCover("two.jpg"))
        #expect(store.remove())
        #expect(store.read() == nil)
    }

    @Test func aBrokenFileOrAStrayNameIsNothing() throws {
        let directory = temporaryFile("continue")
        try FileManager.default.createDirectory(at: directory, withIntermediateDirectories: true)
        try Data("{".utf8).write(to: directory.appending(path: ContinueSnapshotStore.fileName))
        let store = ContinueSnapshotStore(directory: directory)
        #expect(store.read() == nil)
        #expect(!store.hasCover("../continue/\(ContinueSnapshotStore.fileName)"))
        #expect(ContinueSnapshotStore(directory: nil).read() == nil)
    }

    @Test func theExtensionIsInTheApp() throws {
        let plugIns = try #require(Bundle.main.builtInPlugInsURL)
        let widgets = try #require(Bundle(url: plugIns.appending(path: "NovarrWidgets.appex")))
        #expect(widgets.bundleIdentifier == "au.com.atomicinsights.novarr.widgets")
        // iOS refuses an extension whose version isn't the app's.
        for key in ["CFBundleShortVersionString", "CFBundleVersion"] {
            #expect(widgets.infoDictionary?[key] as? String == Bundle.main.infoDictionary?[key] as? String)
        }
        #expect(ContinueSnapshotStore.shared.directory != nil)
    }
}

/// `ContinueCenter` against a stubbed server, with its own snapshot folder.
@Suite("Keeping the Continue widget up to date", .serialized)
@MainActor
struct ContinueCenterTests {
    private struct Setup {
        let app: AppModel
        let center: ContinueCenter
        let store: ContinueSnapshotStore
        let reloads: Counter
    }
    @MainActor private final class Counter { var count = 0 }

    nonisolated private static func home(chapter: Int, at: String) -> String {
        #"{"continue": [{"novel": {"id": 40, "name": "Skyward", "cover_url": "http://covers.test/40.jpg", "last_read_at": "\#(at)"}, "chapter": {"id": \#(chapter), "label": "Chapter \#(chapter)"}}], "new_chapters": []}"#
    }
    nonisolated private static let books = #"{"audiobooks": [{"id": 12, "title": "Sunreach", "duration_ms": 600000, "progress": {"position_ms": 60000, "finished": false, "updated_at": "2026-12-10T09:00:00Z"}}]}"#

    private func setup(home: @escaping @Sendable () -> String?, books: String? = ContinueCenterTests.books,
                       cover: Bool = true) async throws -> Setup {
        let (base, session) = StubURLProtocol.register { request, _ in
            let path = request.url?.path ?? ""
            if path.hasSuffix("/home"), let body = home() { return (200, Data(body.utf8)) }
            if path.hasSuffix("/audiobooks/continue"), let books { return (200, Data(books.utf8)) }
            throw URLError(.cannotConnectToHost)
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        app.apply(try Fixture.decode(ServerMeta.self, json: #"{"audiobooks": true}"#), for: base)
        let store = ContinueSnapshotStore(directory: temporaryFile("continue"))
        let reloads = Counter()
        let center = ContinueCenter(store: store, settle: .milliseconds(10), coverImage: { _ in
            guard cover else { return nil }
            return UIGraphicsImageRenderer(size: CGSize(width: 2, height: 3)).image { $0.fill(CGRect(x: 0, y: 0, width: 2, height: 3)) }
        }, reloadWidget: { reloads.count += 1 })
        center.attach(app)
        return Setup(app: app, center: center, store: store, reloads: reloads)
    }

    @Test func writtenOnceForEachChange() async throws {
        let chapter = Locked(5)
        let setup = try await setup(home: { Self.home(chapter: chapter.value, at: "2026-12-10T10:00:00Z") })
        await setup.center.refresh(.fresh)
        let first = try #require(setup.store.read())
        #expect(first.title == "Skyward")
        #expect(first.subtitle == "Chapter 5")
        #expect(setup.store.coverData(first)?.isEmpty == false)
        #expect(setup.reloads.count == 1)
        await setup.center.refresh(.fresh)
        #expect(setup.reloads.count == 1)
        chapter.mutate { $0 = 6 }
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.chapterId == 6)
        #expect(setup.store.coverData(try #require(setup.store.read())) != nil)
        #expect(setup.reloads.count == 2)
    }

    @Test func nothingOfTheServersAddressIsInIt() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") })
        await setup.center.refresh(.fresh)
        let text = String(decoding: try JSONEncoder().encode(try #require(setup.store.read())), as: UTF8.self)
        #expect(!text.contains(try #require(setup.app.serverURL?.host)))
        #expect(!text.contains("covers.test"))
    }

    @Test func theAudiobookWhenItWasLater() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T08:00:00Z") })
        await setup.center.refresh(.fresh)
        let shown = try #require(setup.store.read())
        #expect(shown.kind == .listening)
        #expect(shown.subtitle == "10% · 9 min left")
        #expect(shown.link == .player(audiobookId: 12))
    }

    /// The server dates a series by the last chapter finished; a place inside one is later.
    @Test func readingPartOfAChapterAfterListeningIsLater() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T08:00:00Z") })
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.kind == .listening)
        await setup.center.recorded(.progress(chapterId: 5, progress: 30, read: false), novelId: 40, in: setup.app)
        for freshness in [ContinueCenter.Freshness.fresh, .saved, .fresh] {
            await setup.center.refresh(freshness)
            #expect(setup.store.read()?.kind == .reading)
        }
    }

    @Test func offlineTheSavedOneStays() async throws {
        let online = Locked(true)
        let setup = try await setup(home: { online.value ? Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") : nil })
        await setup.center.refresh(.fresh)
        online.mutate { $0 = false }
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.chapterId == 5)
        #expect(setup.reloads.count == 1)
    }

    /// The write was sent and Home could not be fetched since: what was just read still shows.
    @Test func readingSentSinceTheSavedHomeCounts() async throws {
        let online = Locked(true)
        let setup = try await setup(home: { online.value ? Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") : nil })
        await setup.center.refresh(.fresh)
        let chapters = (5...7).map {
            ChapterListItem(id: $0, chapter: Double($0), book: 0, label: "Chapter \($0)", downloaded: true, read: false,
                            readProgress: nil, note: false, state: nil, reason: nil, downloadedAt: nil, wordCount: nil)
        }
        await setup.app.store?.save(chapters, as: .chapters(40))
        online.mutate { $0 = false }
        await setup.center.recorded(.progress(chapterId: 5, progress: 100, read: true), novelId: 40, in: setup.app)
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.chapterId == 6)
        // The server answers again: its word counts.
        online.mutate { $0 = true }
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.chapterId == 5)
        await setup.center.refresh(.saved)
        #expect(setup.store.read()?.chapterId == 5)
    }

    @Test func aTapOnSomethingGoneOnlyOpensTheApp() async throws {
        let (base, session) = StubURLProtocol.register { request, _ in
            let path = request.url?.path ?? ""
            if path.hasSuffix("/chapters/6") || path.hasSuffix("/audiobooks/13") { throw URLError(.cannotConnectToHost) }
            return (404, Data("{}".utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        let center = ContinueCenter(store: ContinueSnapshotStore(directory: nil), reloadWidget: {})
        center.attach(app)
        await center.open(.read(novelId: 40, chapterId: 5, paged: false))
        await center.open(.player(audiobookId: 12))
        #expect(center.route == nil)
        // Not to be reached is another matter: the screen says so.
        await center.open(.read(novelId: 40, chapterId: 6, paged: false))
        #expect(center.route == .reader(ReaderRoute(novelId: 40, chapterId: 6, offerLatest: true)))
        await center.open(.player(audiobookId: 13))
        #expect(center.route == .player(13))
    }

    @Test func aCoverThatCannotBeHadIsLeftOut() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") }, cover: false)
        await setup.center.refresh(.fresh)
        #expect(setup.store.read()?.title == "Skyward")
        #expect(setup.store.read()?.cover == nil)
    }

    @Test func signedOutItGoesAtOnce() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") })
        await setup.center.refresh(.fresh)
        #expect(setup.store.read() != nil)
        // The server asks for a sign-in now, and there is none (nothing here is attached to the shared one).
        setup.app.handleUnauthorized(rejectedToken: nil)
        #expect(setup.app.needsSignIn)
        setup.center.sessionChanged(setup.app)
        #expect(setup.store.read() == nil)
        #expect(setup.reloads.count == 2)
        #expect(await setup.center.continueReading() == nil)
        #expect(await setup.center.resumeAudiobook() == nil)
        await setup.center.open(.read(novelId: 1, chapterId: 2, paged: false))
        #expect(setup.center.route == nil)
    }

    @Test func anotherAccountsIsRemoved() async throws {
        let setup = try await setup(home: { nil }, books: nil)
        try setup.store.write(ContinueSnapshot(.listening(Make.book(1)), owner: "someone else"), cover: nil)
        setup.center.sessionChanged(setup.app)
        #expect(setup.store.read() == nil)
    }

    @Test func nothingInProgress() async throws {
        let setup = try await setup(home: { #"{"continue": [], "new_chapters": []}"# }, books: #"{"audiobooks": []}"#)
        await setup.center.refresh(.fresh)
        #expect(setup.store.read() == nil)
        #expect(await setup.center.continueReading() == nil)
        #expect(await setup.center.resumeAudiobook() == nil)
        #expect(setup.center.route == nil)
    }

    @Test func continueReadingOpensTheChapter() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") })
        #expect(await setup.center.continueReading() == "Skyward")
        #expect(setup.center.route == .reader(ReaderRoute(novelId: 40, chapterId: 5, offerLatest: true)))
        setup.center.consumeRoute()
        #expect(setup.center.route == nil)
        await setup.center.open(.continueReading)
        #expect(setup.center.arrival?.number == 2)
    }

    @Test func aSilentServerDoesNotHoldItUp() async throws {
        let silent = Locked(false)
        let (base, session) = StubURLProtocol.register { _, _ in
            if silent.value { throw StubURLProtocol.NoAnswer() }
            return (200, Data(Self.home(chapter: 5, at: "2026-12-10T10:00:00Z").utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        app.graceSleep = { _ in }
        let feed: Loaded<HomeFeed> = await app.load(.home) { try await $0.home() }
        #expect(feed.value != nil)
        silent.mutate { $0 = true }
        let center = ContinueCenter(store: ContinueSnapshotStore(directory: nil), reloadWidget: {})
        center.attach(app)
        #expect(await center.continueReading() == "Skyward")
    }

    @Test func anotherAppModelIsIgnored() async throws {
        let setup = try await setup(home: { Self.home(chapter: 5, at: "2026-12-10T10:00:00Z") })
        await setup.center.refresh(.fresh)
        let other = AppModel(defaults: try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)")),
                             credentials: CredentialStore(secure: InMemorySecureStore()), refreshMetaOnLaunch: false)
        setup.center.sessionChanged(other)
        #expect(setup.store.read() != nil)
    }
}
