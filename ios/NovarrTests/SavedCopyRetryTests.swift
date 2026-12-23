import Foundation
import Testing
@testable import Novarr

@Suite("Saved copy: the offline pill and loading again")
struct SavedCopyRuleTests {
    @Test func thePillNeedsASavedCopyAndAFailureOrAnUnreachableServer() {
        #expect(SavedCopy.showsOfflinePill(showingSaved: true, fetchFailed: true, reachable: true))
        #expect(SavedCopy.showsOfflinePill(showingSaved: true, fetchFailed: false, reachable: false))
        // The first load is still running, online.
        #expect(!SavedCopy.showsOfflinePill(showingSaved: true, fetchFailed: false, reachable: true))
        #expect(!SavedCopy.showsOfflinePill(showingSaved: false, fetchFailed: true, reachable: false))
    }

    @Test func anAnswerSinceTheFailedFetchLoadsTheScreenAgain() {
        func reloads(saved: Bool = true, failed: Bool = true, loading: Bool = false, answers: Int = 4) -> Bool {
            SavedCopy.reloads(showingSaved: saved, fetchFailed: failed, loading: loading, answers: answers, answersSeen: 3)
        }
        #expect(reloads())
        #expect(!reloads(answers: 3))
        #expect(!reloads(saved: false))
        #expect(!reloads(failed: false))
        #expect(!reloads(loading: true))
    }
}

/// A screen left with its saved copy loads again once per answer, never in a loop.
@Suite("Saved copy: a screen's loads")
@MainActor
struct SavedCopyRetryTests {
    static func makeApp(_ handler: @escaping StubURLProtocol.Handler) -> AppModel {
        let (base, session) = StubURLProtocol.register(handler)
        let id = UUID().uuidString
        let defaults = UserDefaults(suiteName: "novarr-tests-\(id)") ?? .standard
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        return AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                        storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                        refreshMetaOnLaunch: false)
    }

    @Test func oneReloadPerAnswerAndNoneWhileLoading() {
        let app = Self.makeApp { _, _ in (500, Data()) }
        let retry = SavedCopyRetry()
        retry.began(app)
        retry.fetchFailed = true
        app.noteSuccess()
        #expect(!retry.isDue(showingSaved: true, app: app))
        // An answer during the load counts once it ended.
        retry.ended()
        #expect(retry.isDue(showingSaved: true, app: app))
        retry.began(app)
        retry.ended()
        #expect(!retry.isDue(showingSaved: true, app: app))
        app.noteSuccess()
        #expect(retry.isDue(showingSaved: true, app: app))
        #expect(!retry.isDue(showingSaved: false, app: app))
    }

    /// Library: the series keep failing, the categories are answered each time.
    @Test func aReloadsOwnAnswersSetNothingOff() async {
        let listsAnswered = Locked(0)
        let app = Self.makeApp { request, _ in
            guard request.url?.path.hasSuffix("/lists") == true else { return (500, Data("{}".utf8)) }
            listsAnswered.mutate { $0 += 1 }
            return (200, Data(#"{"lists":[]}"#.utf8))
        }
        await app.store?.save([makeNovel(id: 1, name: "Saved")], as: .novels)
        let model = LibraryModel()
        await model.load(app: app)
        #expect(model.isShowingCache && model.retry.fetchFailed)
        #expect(app.serverAnswers == 1)
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.isShowingCache, app: app))
        await model.retry.reload { await model.load(app: app) }
        #expect(listsAnswered.value == 2)
        #expect(app.serverAnswers == 2)
        #expect(!model.retry.isDue(showingSaved: model.isShowingCache, app: app))
        #expect(model.phase == .loaded)
        #expect(model.novels.map(\.name) == ["Saved"])
    }

    @Test func thePillGoesWhenTheReloadSucceeds() async {
        let up = Locked(false)
        let app = Self.makeApp { _, _ in
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (200, Data(#"{"items":[],"audiobooks":[]}"#.utf8))
        }
        app.serverProbe.sleep = { _ in try await Task.sleep(for: .seconds(3600)) }
        await app.store?.save(AudiobooksPage(audiobooks: []), as: AudiobooksModel.listKey)
        let model = AudiobooksModel()
        await model.load(app: app)
        #expect(SavedCopy.showsOfflinePill(showingSaved: model.fromCache, fetchFailed: model.retry.fetchFailed,
                                           reachable: app.isReachable))
        up.mutate { $0 = true }
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.fromCache, app: app))
        await model.retry.reload { await model.load(app: app) }
        #expect(!model.fromCache && !model.retry.fetchFailed)
        app.noteSuccess()
        #expect(!model.retry.isDue(showingSaved: model.fromCache, app: app))
    }

    // MARK: The readers: only the label goes

    /// Down until `up`; how often the chapter was asked for is counted.
    private static func chapterApp(up: Locked<Bool>, asked: Locked<Int>) -> AppModel {
        let app = makeApp { request, _ in
            if request.httpMethod == "GET", request.url?.path.contains("/chapters/5") == true { asked.mutate { $0 += 1 } }
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (404, Data("{}".utf8))
        }
        app.serverProbe.sleep = { _ in try await Task.sleep(for: .seconds(3600)) }
        return app
    }

    @Test func theTextReadersLabelGoesWithoutLoadingTheChapterAgain() async throws {
        let up = Locked(false), asked = Locked(0)
        let app = Self.chapterApp(up: up, asked: asked)
        await app.store?.saveChapter(try Fixture.decode(ChapterContent.self, json: """
        {"id": 5, "novel_id": 2, "label": "Five", "paragraphs": ["one", "two", "three"], "read_progress": 50}
        """))
        let model = ReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5))
        await model.load(app: app)
        func labelled() -> Bool {
            SavedCopy.showsOfflinePill(showingSaved: model.isShowingCache, fetchFailed: model.retry.fetchFailed,
                                       reachable: app.isReachable)
        }
        #expect(model.phase == .loaded && labelled())
        let anchor = model.anchorOffset
        #expect(anchor > 0)
        up.mutate { $0 = true }
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.isShowingCache, app: app))
        await model.retry.reload { model.retry.fetchFailed = false } // as the view does
        #expect(!labelled())
        #expect(asked.value == 1)
        #expect(model.phase == .loaded && model.anchorOffset == anchor)
        app.noteSuccess()
        #expect(!model.retry.isDue(showingSaved: model.isShowingCache, app: app))
    }

    @Test func theMangaReaderKeepsItsLabelUntilTheServerAnswers() async throws {
        let up = Locked(false), asked = Locked(0)
        let app = Self.chapterApp(up: up, asked: asked)
        await app.store?.saveMangaIndex(try Fixture.decode(MangaPages.self, json: """
        {"chapter": {"id": 5, "novel_id": 2, "label": "Five"}, "pages": [{"page": 1, "url": "http://x.test/1"}]}
        """), novelId: 2)
        let model = MangaReaderModel(route: ReaderRoute(novelId: 2, chapterId: 5, manga: true))
        await model.load(app: app)
        #expect(model.isShowingCache && model.retry.fetchFailed && !app.isReachable)
        #expect(!model.retry.isDue(showingSaved: model.isShowingCache, app: app))
        app.noteSuccess()
        #expect(model.retry.isDue(showingSaved: model.isShowingCache, app: app))
    }

    // MARK: Discover: once until it loads

    @Test func discoverAsksAgainOnceUntilItLoads() async throws {
        let answer = Locked(502), asked = Locked(0)
        let app = Self.makeApp { request, _ in
            guard request.url?.path.hasSuffix("/requests/browse") == true else { return (404, Data("{}".utf8)) }
            asked.mutate { $0 += 1 }
            guard answer.value == 200 else { return (answer.value, Data(#"{"message":"Couldn't load this list."}"#.utf8)) }
            return (200, Data(#"{"medium":"book","lists":[{"id":"popular","name":"Popular"}],"list":"popular","page":1,"has_more":false,"results":[]}"#.utf8))
        }
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(UUID().uuidString)"))
        await app.store?.save(BrowsePage(medium: "book", lists: [BrowseList(id: "popular", name: "Popular")], list: "popular"),
                              as: .custom(Requests.browseCachePath("book", nil)))
        let model = RequestsModel(app: app, section: .search, hub: NotificationHub(prefs: NotificationPrefs(defaults: defaults)))
        func settled() async throws {
            for _ in 0..<400 where model.browseLoading { try await Task.sleep(for: .milliseconds(5)) }
            #expect(!model.browseLoading)
        }
        func isDue() -> Bool { model.browseRetry.isDue(showingSaved: model.browseWantsRetry, app: app) }
        try await settled()
        #expect(model.browseFromCache && model.browseRetry.fetchFailed)
        #expect(!isDue())
        app.noteSuccess()
        #expect(isDue())
        await model.browseRetry.reload { model.reloadBrowse() }
        #expect(model.browseError != nil) // the line reads the same while it is asked for
        try await settled()
        #expect(asked.value == 2)
        // The source is still down: not again by itself, however often the server answers.
        app.noteSuccess()
        #expect(!isDue())
        model.reloadBrowse()
        #expect(asked.value == 2)
        // Asked for by hand it loads, and the next failure has its one try again.
        answer.mutate { $0 = 200 }
        model.loadBrowse(list: "popular")
        try await settled()
        #expect(!model.browseFromCache && !model.browseRetry.fetchFailed && model.browseError == nil)
        answer.mutate { $0 = 502 }
        model.loadBrowse(list: "popular")
        try await settled()
        app.noteSuccess()
        #expect(isDue())
    }
}
