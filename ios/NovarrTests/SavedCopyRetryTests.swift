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
}
