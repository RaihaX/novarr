import Foundation
import SwiftUI
import Testing
@testable import Novarr

private typealias Location = HighlightMatcher.Location

/// The example of the server's contract.
private let answer = """
{"query":"dragon","page":1,"has_more":false,"results":[{
  "chapter":{"novel_id":1,"id":1,"chapter":12,"book":0,"label":"Chapter 12: 🐉 Épée","downloaded":true,"read":true,
    "read_progress":40,"note":false,"state":"downloaded","reason":null,"downloaded_at":"2026-12-22T05:24:56Z","word_count":55,"page_count":null},
  "novel":{"id":1,"name":"The Lantern Road","author":"Someone","medium":"novel","cover_url":null},
  "excerpt":"… go here.Filler words go here.🐉 Lin drew his épée & the dragon sang; a second dragon woke. …",
  "matches":[{"start":58,"length":6},{"start":80,"length":6}]}]}
"""

/// A page of results with these chapters, as the server sends it.
private func pageJSON(_ ids: [Int], more: Bool = false) -> String {
    let results = ids.map { #"{"chapter":{"id":\#($0),"label":"c"},"novel":{"id":7,"name":"n"},"excerpt":"","matches":[]}"# }
    return #"{"query":"dragon","page":1,"has_more":\#(more),"results":[\#(results.joined(separator: ","))]}"#
}

private func page(_ ids: Int..., more: Bool = false) throws -> ChapterHitsPage {
    try Fixture.decode(ChapterHitsPage.self, json: pageJSON(ids, more: more))
}

private func hit(_ id: Int, _ excerpt: String = "", _ matches: [(Int, Int)] = [], medium: String = "novel") throws -> ChapterHit {
    let chapter = try Fixture.decode(ChapterListItem.self, json: #"{"id":\#(id),"label":"c"}"#)
    var novel = makeNovel(id: 7, name: "n")
    novel.medium = medium
    return ChapterHit(chapter: chapter, novel: novel, excerpt: excerpt,
                      matches: matches.map { TextMatch(start: $0.0, length: $0.1) })
}

private func bold(_ hit: ChapterHit) -> [String] {
    ChapterSearch.boldRanges(hit).map { (hit.excerpt as NSString).substring(with: $0) }
}

@Suite("Search inside chapters: the rules")
struct ChapterSearchTests {
    typealias State = ChapterSearch.State

    // MARK: The contract

    @Test func decodesTheContractsExample() throws {
        let page = try Fixture.decode(ChapterHitsPage.self, json: answer)
        #expect(page.query == "dragon")
        #expect(page.page == 1)
        #expect(!page.hasMore)
        #expect(page.results.count == 1)
        let hit = try #require(page.results.first)
        #expect(hit.chapter.label == "Chapter 12: 🐉 Épée")
        #expect(hit.chapter.chapter == 12)
        #expect(hit.chapter.read)
        #expect(hit.novel.name == "The Lantern Road")
        #expect(hit.novel.coverUrl == nil)
        // UTF-16 units: the emoji before the matches counts as two.
        #expect(bold(hit) == ["dragon", "dragon"])
    }

    @Test func anAnswerWithoutResultsIsNotAnEmptyOne() throws {
        #expect(try Fixture.decode(ChapterHitsPage.self, json: #"{"results":[]}"#).results.isEmpty)
        #expect(throws: DecodingError.self) { try Fixture.decode(ChapterHitsPage.self, json: #"{"query":"a"}"#) }
    }

    @Test func metaOffersItOnlyWhenItSaysSo() throws {
        #expect(try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1,"search":true}"#).search)
        #expect(try !Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1}"#).search)
    }

    @Test func theRequestCarriesTheQueryTheSeriesAndThePage() async throws {
        let requests = Locked<[URLRequest]>([])
        let client = StubURLProtocol.client(token: "t") { request, _ in
            requests.mutate { $0.append(request) }
            return (200, Data(answer.utf8))
        }
        _ = try await client.searchChapters(" épée & c++ ", novelId: 5, page: 2)
        _ = try await client.searchChapters("dragon")
        let urls = requests.value.compactMap { $0.url?.absoluteString }
        try #require(urls.count == 2)
        #expect(urls[0].hasSuffix("/api/v1/search?q=%C3%A9p%C3%A9e%20%26%20c%2B%2B&novel_id=5&page=2"))
        #expect(urls[1].hasSuffix("/api/v1/search?q=dragon&page=1"))
        #expect(requests.value[0].value(forHTTPHeaderField: "Authorization") == "Bearer t")
    }

    @Test func aRefusalReadsAsTheServerPutIt() async {
        let tooLong = "The search may not be greater than 200 characters."
        let client = StubURLProtocol.client { _, _ in
            (422, Data(#"{"message":"\#(tooLong)","errors":{"q":["\#(tooLong)"]}}"#.utf8))
        }
        do {
            _ = try await client.searchChapters(String(repeating: "x", count: 201))
            Issue.record("refused")
        } catch {
            #expect(ChapterSearch.message(APIError.from(error)) == tooLong)
        }
        #expect(ChapterSearch.message(.http(status: 429, message: "Wait.")) == "Wait.")
        // Anything else: the app's usual text.
        for error in [APIError.http(status: 500, message: "Server Error"), .timedOut, .http(status: 422, message: " ")] {
            #expect(ChapterSearch.message(error) == error.localizedDescription)
        }
    }

    // MARK: Two characters

    @Test func twoCharactersAfterTrimming() {
        for typed in ["", " ", "x", "  x ", "🐉"] { #expect(ChapterSearch.isTooShort(typed), "“\(typed)”") }
        for typed in ["ab", " ab ", "龍王", "🐉🐉"] { #expect(!ChapterSearch.isTooShort(typed), "“\(typed)”") }
    }

    // MARK: Pages

    @Test func pagesAddUpWithoutRepeats() throws {
        var state = State(query: "dragon")
        state.asking()
        #expect(state.nextPage == nil) // the first page is on its way
        state.received(try page(1, 2, more: true))
        #expect(state.nextPage == 2)
        state.asking()
        #expect(state.nextPage == nil) // one at a time
        // A chapter that moved to the next page meanwhile is not listed twice.
        state.received(try page(2, 3))
        #expect(state.results.map(\.id) == [1, 2, 3])
        #expect(state.nextPage == nil) // that was the last page
    }

    @Test func aFailedPageKeepsTheResultsAndWaitsForTryAgain() throws {
        var state = State(query: "dragon")
        state.received(try page(1, more: true))
        state.asking()
        state.failed("Too many requests.")
        #expect(state.nextPage == nil) // not asked for again by scrolling
        #expect(ChapterSearch.display(state, typed: "dragon", offline: false)
            == .results(state.results, loadingMore: false, error: "Too many requests."))
        state.asking()
        state.received(try page(2))
        #expect(state.results.map(\.id) == [1, 2])
        #expect(state.error == nil)
    }

    @Test func neverPastTheServersLastPageNorAnEmptyOne() throws {
        var state = State(query: "a b")
        for n in 1...999 { state.received(try page(n, more: true)) }
        #expect(state.nextPage == 1000)
        state.received(try page(1000, more: true))
        #expect(state.nextPage == nil)

        var empty = State(query: "a b")
        empty.received(try page(1, more: true))
        empty.received(try page(more: true))
        #expect(empty.nextPage == nil)
    }

    // MARK: What is shown

    @Test func theLineShownInsteadOfResults() throws {
        var asking = State(query: "dragon")
        asking.asking()
        var none = asking
        none.received(try page())
        var broken = asking
        broken.failed("Broken")
        var found = asking
        found.received(try page(1))
        #expect(ChapterSearch.display(State(), typed: "x", offline: false) == .note("Type at least 2 characters."))
        #expect(ChapterSearch.display(State(), typed: "dragon", offline: false) == .note(ChapterSearch.prompt))
        #expect(ChapterSearch.display(asking, typed: " dragon ", offline: false) == .note("Searching…"))
        #expect(ChapterSearch.display(none, typed: "dragon", offline: false) == .note("No chapters mention “dragon”."))
        #expect(ChapterSearch.display(broken, typed: "dragon", offline: false) == .note("Broken", retry: true))
        #expect(ChapterSearch.display(State(), typed: "dragon", offline: true) == .note("Searching in chapters needs your server."))
        #expect(ChapterSearch.display(State(), typed: "x", offline: true) == .note("Searching in chapters needs your server."))
        // Typing on: the old answer is not the answer to this.
        #expect(ChapterSearch.display(none, typed: "dragons", offline: false) == .note(ChapterSearch.prompt))
        #expect(ChapterSearch.display(found, typed: "dragons", offline: false) == .note(ChapterSearch.prompt))
        // Results already here stay offline.
        #expect(ChapterSearch.display(found, typed: "dragon", offline: true)
            == .results(found.results, loadingMore: false, error: nil))
    }

    // MARK: Bold

    @Test func rangesOutsideTheTextAreIgnored() throws {
        let matches = [(-1, 3), (2, 6), (2, 7), (8, 1), (3, 0), (3, -2), (1, Int.max), (Int.max, 1)]
        #expect(bold(try hit(1, "a dragon", matches)) == ["dragon"])
        #expect(bold(try hit(1, "", [(0, 1)])).isEmpty)
    }

    @Test func neverHalfASurrogatePair() throws {
        let text = "a🐉b" // 🐉 is 1..2
        #expect(bold(try hit(1, text, [(1, 2)])) == ["🐉"])
        #expect(bold(try hit(1, text, [(1, 1)])) == ["🐉"])
        #expect(bold(try hit(1, text, [(2, 2)])) == ["🐉b"])
    }

    @Test func theExcerptIsTheTextWithItsMatchesBold() throws {
        func boldRuns(_ hit: ChapterHit) -> [String] {
            let text = ChapterSearch.excerptText(hit, bold: .body.bold())
            #expect(String(text.characters) == hit.excerpt)
            return text.runs.filter { $0.font == .body.bold() }.map { String(text[$0.range].characters) }
        }
        #expect(boldRuns(try hit(1, "the dragon & the dragon", [(4, 6), (17, 6), (20, 9)])) == ["dragon", "dragon"])
        #expect(boldRuns(try hit(1, "🐉 the dragon", [(1, 1), (7, 6)])) == ["🐉", "dragon"])
        #expect(boldRuns(try hit(1, "nothing")).isEmpty)
        #expect(boldRuns(try #require(try Fixture.decode(ChapterHitsPage.self, json: answer).results.first)) == ["dragon", "dragon"])
    }

    // MARK: Opening a result

    @Test func opensAtTheFirstMatch() throws {
        let hit = try #require(try Fixture.decode(ChapterHitsPage.self, json: answer).results.first)
        let route = ChapterSearch.readerRoute(hit)
        #expect(route.passage == ChapterSearch.Passage(text: "dragon sang; a second dragon woke.", match: "dragon"))
        #expect(!route.manga)
        #expect(!route.offerLatest)
    }

    @Test func withoutAMatchInTheTextTheChapterOpensAsUsual() throws {
        let title = ChapterSearch.readerRoute(try hit(3, "The first lines of the chapter …"))
        #expect(title == ReaderRoute(novelId: 7, chapterId: 3, offerLatest: true))
        #expect(ChapterSearch.readerRoute(try hit(3, medium: "manga")).manga)
    }

    @Test func thePassageIsFoundAcrossParagraphsTheExcerptRunsTogether() throws {
        let chapter = ["A dragon slept.", "They saw the dragon.", "It woke, and  they ran."]
        // The first "dragon" is not the one of the result.
        let found = try #require(HighlightMatcher.locatePassage("dragon.It woke, and they", match: "dragon", in: chapter))
        #expect(found.start == Location(paragraph: 1, offset: 13))
        #expect(found.end == Location(paragraph: 2, offset: 18))
        // Text that differs further on: the matched words, wherever they come first.
        let word = try #require(HighlightMatcher.locatePassage("dragon. Something else", match: "dragon", in: chapter))
        #expect(word.start == Location(paragraph: 0, offset: 2))
        #expect(word.end == Location(paragraph: 0, offset: 8))
        #expect(HighlightMatcher.locatePassage("wyvern", match: "wyvern", in: chapter) == nil)
        // A highlight is still matched as before.
        #expect(HighlightMatcher.locate("dragon.It woke", in: chapter) == nil)
    }
}

/// The search and the reader it opens, against a stub server.
@Suite("Search inside chapters: asking and opening")
@MainActor
struct ChapterSearchModelTests {
    private func makeApp(_ handler: @escaping StubURLProtocol.Handler) -> AppModel {
        let (base, session) = StubURLProtocol.register(handler)
        let id = UUID().uuidString
        let defaults = UserDefaults(suiteName: "novarr-tests-\(id)") ?? .standard
        defaults.set(base.absoluteString, forKey: AppModel.serverDefaultsKey)
        return AppModel(defaults: defaults, credentials: CredentialStore(secure: InMemorySecureStore()), session: session,
                        storageBase: FileManager.default.temporaryDirectory.appending(path: "novarr-tests-\(id)"),
                        refreshMetaOnLaunch: false)
    }

    private func settled(_ model: ChapterSearchModel) async throws {
        let deadline = ContinuousClock.now + .seconds(5)
        while model.state.loading {
            try #require(ContinuousClock.now < deadline, "the search never ended")
            try await Task.sleep(for: .milliseconds(10))
        }
    }

    @Test func searchesOnceSubmittedAndPagesOn() async throws {
        let asked = Locked<[String]>([])
        let app = makeApp { request, _ in
            asked.mutate { $0.append(request.url?.query ?? "") }
            let second = request.url?.query?.contains("page=2") == true
            return (200, Data(pageJSON(second ? [3] : [1, 2], more: !second).utf8))
        }
        let model = ChapterSearchModel(novelId: 7)
        model.submit(" x ", app: app)
        #expect(model.state == ChapterSearch.State())
        model.loadMore(app: app) // nothing searched yet
        model.submit(" dragon ", app: app)
        try await settled(model)
        model.loadMore(app: app)
        model.loadMore(app: app) // already on its way
        try await settled(model)
        model.loadMore(app: app) // no more
        #expect(model.state.results.map(\.id) == [1, 2, 3])
        #expect(asked.value == ["q=dragon&novel_id=7&page=1", "q=dragon&novel_id=7&page=2"])
    }

    @Test func aNewerSearchReplacesOneStillOut() async throws {
        let held = StubURLProtocol.Held(body: pageJSON([1]))
        let app = makeApp { request, _ in
            if request.url?.query?.contains("q=slow") == true { throw held }
            return (200, Data(pageJSON([2]).utf8))
        }
        let model = ChapterSearchModel()
        model.submit("slow", app: app)
        try await Task.sleep(for: .milliseconds(50))
        model.submit("quick", app: app)
        held.release()
        try await settled(model)
        try await Task.sleep(for: .milliseconds(50))
        #expect(model.state.query == "quick")
        #expect(model.state.results.map(\.id) == [2])
        #expect(model.state.error == nil)
    }

    @Test func offlineTheServerIsLookedForFirst() async throws {
        let up = Locked(false)
        let asked = Locked<[String]>([])
        let app = makeApp { request, _ in
            let path = request.url?.path ?? ""
            asked.mutate { $0.append(path) }
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (200, Data((path.hasSuffix("/meta") ? #"{"app":"novarr","api_version":1,"search":true}"# : pageJSON([1])).utf8))
        }
        app.noteFailure(.unreachable("x"))
        let model = ChapterSearchModel()
        model.submit("dragon", app: app)
        try await settled(model)
        #expect(!asked.value.contains("/api/v1/search"))
        #expect(ChapterSearch.display(model.state, typed: "dragon", offline: !app.isReachable) == .note(ChapterSearch.offline))
        up.mutate { $0 = true }
        model.submit("dragon", app: app)
        try await settled(model)
        #expect(app.isReachable)
        #expect(model.state.results.map(\.id) == [1])
    }

    @Test func aSlowSearchDoesNotMakeTheServerUnreachable() async throws {
        let app = makeApp { _, _ in throw URLError(.timedOut) }
        let model = ChapterSearchModel()
        model.submit("dragon", app: app)
        try await settled(model)
        #expect(app.isReachable)
        #expect(model.state.error == APIError.timedOut.localizedDescription)
        let gone = makeApp { _, _ in throw URLError(.cannotConnectToHost) }
        model.retry(app: gone)
        try await settled(model)
        #expect(!gone.isReachable)
    }

    @Test func typingInChaptersOnHomeSendsNothing() async throws {
        let asked = Locked(0)
        let app = makeApp { _, _ in
            asked.mutate { $0 += 1 }
            return (200, Data("{}".utf8))
        }
        let meta = try Fixture.decode(ServerMeta.self, json: #"{"app":"novarr","api_version":1,"search":true,"audiobooks":true}"#)
        app.apply(meta, for: try #require(app.serverURL))
        try await Task.sleep(for: .milliseconds(300)) // what a session asks for as it starts
        let before = asked.value
        let home = HomeModel()
        home.chooseScope(chapters: true, app: app)
        home.search("dragon", app: app)
        #expect(home.query == "dragon")
        #expect(!home.searchingAudiobooks)
        try await Task.sleep(for: .milliseconds(600))
        #expect(asked.value == before)
        // Titles again: what was typed is looked up there.
        home.chooseScope(chapters: false, app: app)
        #expect(home.searchingAudiobooks)
    }

    @Test func aTitleTypedBeforeTheLibraryLoadedIsFoundOnceItHas() async throws {
        let app = makeApp { request, _ in
            let novels = request.url?.path.hasSuffix("/novels") == true
            return (200, Data((novels ? #"{"novels":[{"id":4,"name":"The Silent Sword Saint"}]}"# : "{}").utf8))
        }
        let home = HomeModel()
        home.search("sword", app: app)
        #expect(home.seriesResults.isEmpty)
        await home.refreshLibrary(app: app)
        #expect(home.seriesResults.map(\.id) == [4])
    }

    @Test func aResultOpensAtItsMatchAndSendsNoPosition() async throws {
        let posts = Locked<[String]>([])
        let app = makeApp { request, _ in
            let path = request.url?.path ?? ""
            if request.httpMethod == "POST" { posts.mutate { $0.append(path) } }
            guard path.hasSuffix("/chapters/5") || path.hasSuffix("/chapters/6") else { return (404, Data("{}".utf8)) }
            let id = path.hasSuffix("5") ? 5 : 6
            return (200, Data(#"""
            {"chapter": {"id": \#(id), "novel_id": 7, "label": "c", "read_progress": 66,
              "paragraphs": ["A dragon slept.", "They saw the dragon.", "It woke."], "next": {"id": 6, "label": "n"}}}
            """#.utf8))
        }
        var found = try hit(5, "They saw the dragon.It woke. …", [(13, 6)])
        found.chapter.id = 5
        let route = ChapterSearch.readerRoute(found)
        let model = ReaderModel(route: route)
        await model.load(app: app)
        #expect(model.isLookup)
        #expect(model.anchorOffset == TextOffsets(paragraphs: ["A dragon slept.", "They saw the dragon.", "It woke."]).paragraphStart(1) + 13)
        #expect(model.highlightRanges.isEmpty)
        // A reader that takes its place (the layout was swapped) is a look-up too.
        #expect(model.place.passage == route.passage)
        #expect(ReaderModel(route: model.place).isLookup)
        model.isTracking = true
        model.scrolled(toParagraph: 2, app: app)
        await model.leave(app: app, waitForServer: false)
        #expect(await app.queue?.items.isEmpty == true)
        #expect(posts.value.isEmpty)
        // Moving on to another chapter is reading again.
        await model.go(to: ChapterRef(id: 6, label: "n"), app: app)
        #expect(!model.isLookup)
        #expect(model.place.passage == nil)
    }

    @Test func aResultsChapterIsReadOnlyOnceTheReaderHasMoved() async throws {
        let marked = Locked<[String]>([])
        let app = makeApp { request, body in
            let path = request.url?.path ?? ""
            if request.httpMethod == "POST", let body { marked.mutate { $0.append(String(decoding: body, as: UTF8.self)) } }
            guard path.hasSuffix("/chapters/5") else { return (404, Data("{}".utf8)) }
            return (200, Data(#"{"chapter": {"id": 5, "novel_id": 7, "label": "c", "paragraphs": ["A dragon slept.", "It woke."]}}"#.utf8))
        }
        var found = try hit(5, "A dragon slept.", [(2, 6)])
        found.chapter.id = 5
        let route = ChapterSearch.readerRoute(found)
        let model = ReaderModel(route: route)
        await model.load(app: app)
        // All of it is on screen from the start, and again after a rotation.
        model.isTracking = true
        model.endVisible(true, app: app)
        model.endVisible(true, app: app)
        #expect(model.content?.read == false)
        #expect(!model.place.lookupMoved)
        #expect(await app.queue?.items.isEmpty == true)
        #expect(marked.value.isEmpty)

        // Scrolled away and back to the end.
        model.movedByHand()
        #expect(model.content?.read == false)
        #expect(ReaderModel(route: model.place).place.lookupMoved)
        model.endVisible(false, app: app)
        model.endVisible(true, app: app)
        #expect(model.content?.read == true)
        #expect(model.isLookup)

        // Read aloud to its end, untouched.
        let heard = ReaderModel(route: route)
        await heard.load(app: app)
        heard.isTracking = true
        heard.aloud.app = app
        heard.readToEnd()
        #expect(heard.content?.read == true)

        // Opened the ordinary way: read as soon as its end is on screen.
        let plain = ReaderModel(route: ReaderRoute(novelId: 7, chapterId: 5))
        await plain.load(app: app)
        plain.isTracking = true
        plain.endVisible(true, app: app)
        #expect(plain.content?.read == true)
    }
}
