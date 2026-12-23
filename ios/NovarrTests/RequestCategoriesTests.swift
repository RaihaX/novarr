import Foundation
import Testing
@testable import Novarr

/// My requests › "Categories": who is offered it, what is ticked, and what is sent.
@Suite("Categories of a request")
struct RequestCategoriesTests {
    private func request(_ status: String, medium: String = "novel", novelId: Int? = nil, categories: [Int] = []) -> ReaderRequest {
        ReaderRequest(id: 5, title: "Quiet Orchard", medium: medium, status: status, novelId: novelId,
                      mine: "requester", requestedCategories: categories)
    }

    private func list(_ id: Int, _ novels: [Int] = []) -> ReadingList {
        ReadingList(id: id, name: "List \(id)", count: novels.count, novelIds: novels)
    }

    @Test func offeredWhileTheServerTakesThem() {
        #expect(Requests.offersCategories(request("pending")))
        #expect(Requests.offersCategories(request("approved")))
        #expect(Requests.offersCategories(request("available", novelId: 9)))
        // An audiobook with no book in the library: the server answers 409.
        #expect(!Requests.offersCategories(request("available", medium: "audiobook")))
        #expect(!Requests.offersCategories(request("declined", novelId: 9)))
        #expect(!Requests.offersCategories(request("new-status")))
    }

    @Test func beforeItArrivesTheRequestsOwnCategoriesAreTicked() {
        // 3 was deleted since.
        let card = Requests.categoriesCard(request("approved", novelId: 9, categories: [1, 3]), lists: [list(1), list(2, [9])])
        #expect(Categories.preTicked(card) == [1])
        #expect(Categories.browseAction(card, chosen: [1]) == .nothing)
        #expect(Categories.browseAction(card, chosen: [2]) == .request(categories: [2]))
        #expect(Categories.browseAction(card, chosen: []) == .request(categories: []))
    }

    @Test func onlyWhoAskedOrJoinedIsOffered() {
        var one = request("pending")
        one.mine = "follower"
        #expect(Requests.offersCategories(one))
        one.mine = nil
        #expect(!Requests.offersCategories(one))
    }

    @Test @MainActor func onceItIsHereTheSeriesOwnCategoriesAreChanged() async throws {
        let (model, app) = try makeModel { _, _ in (404, "{}") }
        await model.openRequestCategories(request("available", novelId: 9, categories: [1]))
        #expect(model.requestCategories == .series(novelId: 9))
        // Never through the request, which could only add.
        model.confirmRequestCategories([2])
        #expect(!model.categorySending)
        model.savedSeriesCategories()
        #expect(model.requestCategories == nil)
        #expect(model.notice == "Saved.")
        withExtendedLifetime(app) {}
    }

    // MARK: What is asked of the server

    @MainActor
    private func makeModel(_ answer: @escaping @Sendable (URLRequest, Data?) -> (Int, String)) throws -> (RequestsModel, AppModel) {
        let (base, session) = StubURLProtocol.register { request, body in
            switch (request.httpMethod ?? "", request.url?.path ?? "") {
            case ("GET", "/api/v1/lists"):
                return (200, Data(#"{"lists": [{"id": 1, "name": "Action", "count": 0, "novel_ids": []}, {"id": 2, "name": "Calm", "count": 0, "novel_ids": []}]}"#.utf8))
            case ("GET", "/api/v1/requests"):
                return (200, Data(#"{"requests": [{"id": 5, "title": "Quiet Orchard", "status": "pending", "mine": "requester", "requested_categories": [1]}], "page": 1, "has_more": false, "can_decide": false}"#.utf8))
            default:
                let (status, text) = answer(request, body)
                return (status, Data(text.utf8))
            }
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        app.lists.attach(app)
        return (RequestsModel(app: app, section: .mine, hub: NotificationHub(prefs: NotificationPrefs(defaults: defaults))), app)
    }

    @MainActor
    private func settle(_ model: RequestsModel) async throws {
        for _ in 0..<400 where model.categorySending { try await Task.sleep(for: .milliseconds(5)) }
        #expect(!model.categorySending)
    }

    @Test @MainActor func savingReplacesTheRequestsCategories() async throws {
        let sent = Locked<[String]>([])
        let (model, app) = try makeModel { request, body in
            // The Discover shelf loads beside it.
            guard request.httpMethod != "GET" else { return (404, "{}") }
            sent.mutate { $0.append("\(request.httpMethod ?? "") \(request.url?.path ?? "") \(String(decoding: body ?? Data(), as: UTF8.self))") }
            return (200, #"{"request": {"id": 5, "title": "Quiet Orchard", "status": "pending", "mine": "requester", "requested_categories": [2]}}"#)
        }
        await model.reloadLists()
        await model.openRequestCategories(try #require(model.mine.first))
        guard case .request(5, let card) = model.requestCategories else {
            Issue.record("no sheet")
            return
        }
        #expect(Categories.preTicked(card) == [1])
        model.confirmRequestCategories([2])
        try await settle(model)
        #expect(sent.value == [#"PUT /api/v1/requests/5/categories {"categories":[2]}"#])
        #expect(model.requestCategories == nil)
        #expect(model.mine.first?.requestedCategories == [2])
        #expect(model.notice == "Saved: it goes into your categories once it's in the library.")
        #expect(Requests.categoriesSaved([]) == "Saved.")
        withExtendedLifetime(app) {}
    }

    @Test @MainActor func aRefusalIsExplained() async throws {
        let status = Locked(503)
        let (model, app) = try makeModel { _, _ in
            (status.value, #"{"message": "This request has already been decided.", "code": "not_open"}"#)
        }
        await model.reloadLists()
        let mine = try #require(model.mine.first)
        await model.openRequestCategories(mine)
        model.confirmRequestCategories([2])
        try await settle(model)
        // The sheet stays, with the choice, for another try.
        #expect(model.requestCategories != nil)
        #expect(model.sheetError == "This request has already been decided.")
        // Decided meanwhile: the sheet closes and says so.
        status.mutate { $0 = 409 }
        model.confirmRequestCategories([2])
        try await settle(model)
        #expect(model.requestCategories == nil)
        #expect(model.notice == "This request has already been decided.")
        #expect(model.mine.first?.requestedCategories == [1])
        withExtendedLifetime(app) {}
    }
}
