import Foundation
import Testing
@testable import Novarr

/// The owner's "Decided" list: which requests it keeps, how its pages join,
/// what a row says, who is offered it, and what is asked of the server.
@Suite("Decided requests")
struct DecidedRequestsTests {
    private func request(_ id: Int, _ status: String = "approved") -> ReaderRequest {
        ReaderRequest(id: id, title: "Title \(id)", status: status)
    }

    private func page(_ requests: [ReaderRequest], more: Bool = false) -> RequestsPage {
        RequestsPage(requests: requests, hasMore: more, canDecide: true)
    }

    // MARK: Content and paging

    @Test func keepsWhatIsNoLongerPendingInTheServersOrder() {
        let all = [request(9, "available"), request(8, "pending"), request(3, "declined"), request(7, "approved"), request(6, "new-status")]
        #expect(Requests.decidedOnly(all).map(\.id) == [9, 3, 7, 6])
        #expect(Requests.decidedOnly([]).isEmpty)
    }

    @Test func pagesJoinWithoutDuplicates() {
        var list = Requests.DecidedList()
        #expect(!list.loaded)
        #expect(list.nextPage == 1)
        list.add(page([request(9), request(8, "pending"), request(7)], more: true))
        #expect(list.loaded)
        #expect(list.hasMore)
        #expect(list.nextPage == 2)
        // A new request moved 7 on to the next page: kept once, where it was.
        list.add(page([request(7, "available"), request(6), request(6)]))
        #expect(list.requests.map(\.id) == [9, 7, 6])
        #expect(list.requests[1].status == "approved")
        #expect(!list.hasMore)
        #expect(list.page == 2)
    }

    @Test func aPageOfPendingRequestsStillLeadsToTheNext() {
        var list = Requests.DecidedList()
        list.add(page([request(2, "pending")], more: true))
        #expect(list.requests.isEmpty)
        #expect(list.loaded)
        #expect(list.hasMore)
        list.add(page([request(1)]))
        #expect(list.requests.map(\.id) == [1])
    }

    // MARK: Who is offered it

    @Test func onlyWhoCanDecideIsOfferedTheList() {
        #expect(Requests.sections(isAdmin: true, canDecide: true, loaded: true) == [.search, .mine, .review, .decided])
        // The owner on the public address: the review explains itself, no Decided.
        #expect(Requests.sections(isAdmin: true, canDecide: false, loaded: true) == [.search, .mine, .review])
        #expect(Requests.sections(isAdmin: true, canDecide: false, loaded: false) == [.search, .mine])
        for loaded in [true, false] {
            #expect(Requests.sections(isAdmin: false, canDecide: false, loaded: loaded) == [.search, .mine])
        }
    }

    @Test func theSectionShownWhenTheWantedOneIsNotOffered() {
        let reader: [RequestsRoute.Section] = [.search, .mine]
        let away: [RequestsRoute.Section] = [.search, .mine, .review]
        for wanted in [RequestsRoute.Section.review, .decided] {
            #expect(Requests.section(wanted, in: reader, loaded: false) == .mine)
            #expect(Requests.section(wanted, in: reader, loaded: true) == .search)
            #expect(Requests.section(wanted, in: away, loaded: true) == .review)
            #expect(Requests.section(wanted, in: away + [.decided], loaded: true) == wanted)
        }
        #expect(Requests.section(.mine, in: reader, loaded: false) == .mine)
        #expect(Requests.section(.search, in: away, loaded: true) == .search)
    }

    @Test func decidedIsInsideToReview() {
        #expect(Requests.tabs([.search, .mine, .review, .decided]) == [.search, .mine, .review])
        #expect(Requests.tabs([.search, .mine]) == [.search, .mine])
        #expect(RequestsRoute.Section.allCases.map(Requests.tab) == [.search, .mine, .review, .review])
    }

    // MARK: A row

    @Test func whoAskedAndWhen() throws {
        let zone = try #require(TimeZone(identifier: "UTC"))
        var asked = request(1)
        #expect(Requests.requestedLine(asked, zone: zone) == "A reader requested")
        asked.requestedBy = Requester(id: 2, name: "")
        asked.createdAt = "2026-11-03T10:00:00+00:00"
        #expect(Requests.requestedLine(asked, zone: zone) == "A reader requested · 3 Nov 2026")
        asked.requestedBy = Requester(id: 2, name: "Sam")
        #expect(Requests.requestedLine(asked, zone: zone) == "Sam requested · 3 Nov 2026")
    }

    @Test func whenItWasDecided() throws {
        let now = try #require(Requests.instant("2026-11-10T10:00:00+00:00"))
        var one = request(1)
        one.medium = "book"
        #expect(Requests.decidedAgo(one, now: now) == nil)
        #expect(Requests.decidedByline(one, now: now) == "Book")
        one.author = "Ann Author"
        one.decidedAt = "2026-11-07T10:00:00+00:00"
        #expect(Requests.decidedByline(one, now: now) == "Ann Author · Book · decided 3 days ago")
        one.decidedAt = "2026-11-10T09:59:50+00:00"
        #expect(Requests.decidedAgo(one, now: now) == "decided just now")
        one.decidedAt = "soon"
        #expect(Requests.decidedAgo(one, now: now) == nil)
        one.decidedAt = "2026-11-07T10:00:00+00:00"
        one.status = "pending"
        #expect(Requests.decidedAgo(one, now: now) == nil)
    }

    @Test func opensWhateverTheServerNames() {
        func one(_ status: String, medium: String = "book", novelId: Int? = nil, audiobookId: Int? = nil) -> ReaderRequest {
            ReaderRequest(id: 1, medium: medium, status: status, novelId: novelId, audiobookId: audiobookId)
        }
        // Whatever the status: declined and unknown ones too.
        for status in ["approved", "available", "declined", "new-status"] {
            #expect(Requests.decidedOpenTarget(one(status, novelId: 4)) == .novel(4))
            #expect(Requests.decidedOpenTarget(one(status)) == nil)
            #expect(Requests.decidedOpenTarget(one(status, medium: "audiobook", novelId: 4, audiobookId: 9)) == .audiobook(9))
            // Its audiobook isn't here yet: the book is.
            #expect(Requests.decidedOpenTarget(one(status, medium: "audiobook", novelId: 4)) == .novel(4))
        }
        #expect(Requests.decidedOpenTarget(one("available", novelId: 4, audiobookId: 9)) == .novel(4))
        #expect(Requests.decidedOpenTarget(one("available", audiobookId: 9)) == nil)
    }

    @Test func alsoWantedIsACountHereNotNames() {
        var one = request(1)
        #expect(Requests.alsoWantedLabel(one, named: false) == nil)
        one.followers = [Requester(id: 1, name: "Ana")]
        #expect(Requests.alsoWantedLabel(one, named: false) == "Also wanted by 1 reader")
        one.alsoWantedBy = 3
        #expect(Requests.alsoWantedLabel(one, named: false) == "Also wanted by 3 readers")
        #expect(Requests.alsoWantedLabel(one) == "Also wanted by Ana and 2 more readers")
    }

    // MARK: What is asked of the server

    /// Two pages of everyone's requests; what was asked is noted as "scope/status/page".
    @MainActor
    private func makeModel(canDecide: Bool, asked: Locked<[String]>,
                           failing: Locked<Set<String>> = Locked([])) throws -> (RequestsModel, AppModel) {
        let (base, session) = StubURLProtocol.register { request, _ in
            guard let url = request.url, url.path == "/api/v1/requests",
                  let items = URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems else {
                return (404, Data("{}".utf8))
            }
            func value(_ name: String) -> String { items.first { $0.name == name }?.value ?? "-" }
            let key = "\(value("scope"))/\(value("status"))/\(value("page"))"
            asked.mutate { $0.append(key) }
            if failing.value.contains(key) { return (500, Data(#"{"message": "Not now."}"#.utf8)) }
            let rows = switch key {
            case "all/-/1": #"{"id": 5, "status": "pending"}, {"id": 4, "status": "approved"}, {"id": 3, "status": "declined"}"#
            case "all/-/2": #"{"id": 3, "status": "declined"}, {"id": 2, "status": "available"}"#
            default: ""
            }
            return (200, Data(#"{"requests": [\#(rows)], "page": \#(value("page")), "has_more": \#(key == "all/-/1"), "can_decide": \#(canDecide)}"#.utf8))
        }
        let id = UUID().uuidString
        let defaults = try #require(UserDefaults(suiteName: "novarr-tests-\(id)"))
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        let app = AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                           storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                           refreshMetaOnLaunch: false)
        let hub = NotificationHub(prefs: NotificationPrefs(defaults: defaults))
        return (RequestsModel(app: app, section: .decided, hub: hub), app)
    }

    @Test @MainActor func withoutTheRightToDecideEveryonesRequestsAreNeverAskedFor() async throws {
        let asked = Locked<[String]>([])
        let (model, app) = try makeModel(canDecide: false, asked: asked)
        await model.reloadDecided()
        await model.reloadLists()
        await model.reloadDecided()
        await model.loadMoreDecided()
        await model.refreshDecided()
        #expect(asked.value == ["mine/-/1", "mine/-/1"])
        #expect(!model.sections.contains(.decided))
        #expect(!model.decided.loaded)
        withExtendedLifetime(app) {}
    }

    @Test @MainActor func theOwnerPagesThroughTheList() async throws {
        let asked = Locked<[String]>([])
        let (model, app) = try makeModel(canDecide: true, asked: asked)
        await model.reloadLists()
        #expect(model.currentSection == .decided)
        // Not asked for until its section is shown.
        #expect(asked.value == ["mine/-/1", "all/pending/1"])

        await model.reloadDecided()
        #expect(model.decided.requests.map(\.id) == [4, 3])
        #expect(model.decided.hasMore)
        await model.loadMoreDecided()
        #expect(model.decided.requests.map(\.id) == [4, 3, 2])
        #expect(!model.decided.hasMore)
        await model.loadMoreDecided()
        // Coming back asks again for as much as was shown.
        await model.reloadDecided()
        #expect(model.decided.requests.map(\.id) == [4, 3, 2])
        #expect(Array(asked.value.dropFirst(2)) == ["all/-/1", "all/-/2", "all/-/1", "all/-/2"])
        withExtendedLifetime(app) {}
    }

    @Test @MainActor func aFailureKeepsWhatIsShown() async throws {
        let failing = Locked<Set<String>>(["all/-/1"])
        let (model, app) = try makeModel(canDecide: true, asked: Locked([]), failing: failing)
        await model.reloadLists()
        await model.reloadDecided()
        #expect(model.decidedFailure == "Not now.")
        #expect(!model.decided.loaded)

        failing.mutate { $0 = ["all/-/2"] }
        await model.reloadDecided()
        #expect(model.decidedFailure == nil)
        await model.loadMoreDecided()
        #expect(model.notice == "Not now.")
        #expect(!model.decidedLoadingMore)
        #expect(model.decided.requests.map(\.id) == [4, 3])
        #expect(model.decided.hasMore)

        failing.mutate { $0 = ["all/-/1"] }
        await model.reloadDecided()
        #expect(model.decided.requests.map(\.id) == [4, 3])
        withExtendedLifetime(app) {}
    }
}
