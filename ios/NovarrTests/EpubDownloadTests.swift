import Foundation
import Testing
@testable import Novarr

/// "Download ePub": when a build is started, waited for or given up on, and
/// what is asked of the server.
@Suite("Download ePub")
struct EpubDownloadTests {
    // MARK: The steps

    @Test func aFileThatIsUpToDateIsDownloaded() {
        #expect(EpubDownload.next(EpubState(status: "ready"), waited: false, isBook: false) == .download)
    }

    @Test func noFileAnOldOneOrAFailedBuildStartsOne() {
        for state in [EpubState(status: "missing"), EpubState(status: "ready", stale: true), EpubState(status: "failed", message: "Earlier.")] {
            #expect(EpubDownload.next(state, waited: false, isBook: false) == .build)
        }
    }

    @Test func aBookIsNeverBuilt() {
        let url = URL(string: "http://inside.test/novels/7/epub")
        for status in ["ready", "missing", "failed", "building", ""] {
            for waited in [true, false] {
                #expect(EpubDownload.next(EpubState(status: status, stale: true, downloadUrl: url), waited: waited, isBook: true) == .download)
                #expect(EpubDownload.next(EpubState(status: status), waited: waited, isBook: true)
                        == .failed("This book's file is missing from the library."))
            }
        }
    }

    @Test func aBuildIsAskedAboutLessOftenAfterAMinute() {
        #expect(EpubDownload.pollDelay(elapsed: 0) == 3)
        #expect(EpubDownload.pollDelay(elapsed: 59) == 3)
        #expect(EpubDownload.pollDelay(elapsed: 60) == 10)
    }

    @Test func aRunningBuildIsWaitedFor() {
        for waited in [true, false] {
            #expect(EpubDownload.next(EpubState(status: "building"), waited: waited, isBook: false) == .wait)
        }
    }

    @Test func aBuildIsNeverStartedTwice() {
        // Chapters arrived while it was built: this file is still what was asked for.
        #expect(EpubDownload.next(EpubState(status: "ready", stale: true), waited: true, isBook: false) == .download)
        #expect(EpubDownload.next(EpubState(status: "failed", message: "The EPUB build failed: no room."), waited: true, isBook: false)
                == .failed("The EPUB build failed: no room."))
        #expect(EpubDownload.next(EpubState(status: "missing", message: " "), waited: true, isBook: false)
                == .failed(EpubDownload.failedFallback))
    }

    // MARK: The file

    @Test func theFileIsFetchedFromTheServerTheAppIsSignedInTo() throws {
        let base = try #require(URL(string: "https://novarr.test:8443"))
        #expect(EpubDownload.fileURL(URL(string: "http://other.test/novels/7/epub?v=2"), on: base)?.absoluteString
                == "https://novarr.test:8443/novels/7/epub?v=2")
        #expect(EpubDownload.fileURL(URL(string: "/novels/7/epub"), on: base)?.absoluteString
                == "https://novarr.test:8443/novels/7/epub")
        #expect(EpubDownload.fileURL(nil, on: base) == nil)
    }

    @Test func theFileNameIsSafe() {
        #expect(EpubDownload.filename("The Quiet Orchard - Ann Author.epub") == "The Quiet Orchard - Ann Author.epub")
        #expect(EpubDownload.filename("a/b: c.EPUB") == "a b  c.epub")
        #expect(!EpubDownload.filename("../../a.epub").contains("/"))
        #expect(!EpubDownload.filename("../../a.epub").hasPrefix("."))
        #expect(EpubDownload.filename(nil) == "Book.epub")
        #expect(EpubDownload.filename(".epub") == "Book.epub")
        #expect(EpubDownload.filename(String(repeating: "本", count: 300) + ".epub").utf8.count <= 205)
    }

    // MARK: Against a server

    /// Answers each GET of the state with the next of `states` (the last one again after that).
    private func client(_ states: [String], built: String? = nil, file: (Int, String) = (200, "PK-the-file"),
                        medium: String = "novel",
                        asked: Locked<[String]>) -> APIClient {
        let left = Locked(states)
        return StubURLProtocol.client(token: "secret") { request, _ in
            let method = request.httpMethod ?? ""
            let path = request.url?.path ?? ""
            asked.mutate { $0.append("\(method) \(path)") }
            guard request.value(forHTTPHeaderField: "Authorization") == "Bearer secret" else { return (401, Data("{}".utf8)) }
            if path == "/novels/7/epub" { return (file.0, Data(file.1.utf8)) }
            if path == "/api/v1/novels/7" { return (200, Data(#"{"novel": {"id": 7, "name": "Quiet Orchard", "medium": "\#(medium)"}}"#.utf8)) }
            guard path == "/api/v1/novels/7/epub" else { return (404, Data("{}".utf8)) }
            if method == "POST", let built {
                return built.hasPrefix("422 ") ? (422, Data(built.dropFirst(4).utf8)) : (202, Data(built.utf8))
            }
            let now = left.value.first ?? "{}"
            left.mutate { if $0.count > 1 { $0.removeFirst() } }
            return (200, Data(now.utf8))
        }
    }

    private func state(_ status: String, stale: Bool = false, message: String? = nil) -> String {
        let ready = status == "ready"
        return """
        {"epub": {"status": "\(status)", "stale": \(stale), "size": null, "generated_at": null,
        "filename": \(ready ? "\"Quiet Orchard.epub\"" : "null"),
        "download_url": \(ready ? "\"http://inside.test/novels/7/epub\"" : "null"),
        "message": \(message.map { "\"\($0)\"" } ?? "null")}}
        """
    }

    private let get = "GET /api/v1/novels/7/epub"
    private let series = "GET /api/v1/novels/7"
    private let post = "POST /api/v1/novels/7/epub"
    private let download = "GET /novels/7/epub"

    @Test func aReadyFileIsFetchedWithTheSignIn() async throws {
        let asked = Locked<[String]>([])
        let url = try await EpubDownload.fetch(novelId: 7, isBook: false, client: client([state("ready")], asked: asked)) { _ in }
        defer { try? FileManager.default.removeItem(at: url.deletingLastPathComponent()) }
        #expect(asked.value == [get, download])
        #expect(url.lastPathComponent == "Quiet Orchard.epub")
        #expect(try Data(contentsOf: url) == Data("PK-the-file".utf8))
    }

    @Test func aMissingOneIsBuiltAndWaitedFor() async throws {
        let asked = Locked<[String]>([])
        let stages = Locked<[EpubDownload.Stage]>([])
        let server = client([state("missing"), state("building"), state("ready", stale: true)], built: state("building"), asked: asked)
        let url = try await EpubDownload.fetch(novelId: 7, isBook: false, client: server, pollDelay: { _ in 0.01 }) { stage in
            stages.mutate { $0.append(stage) }
        }
        try? FileManager.default.removeItem(at: url.deletingLastPathComponent())
        #expect(asked.value == [get, series, post, get, get, download])
        #expect(Array(stages.value.prefix(4)) == [.checking, .building, .building, .building])
        #expect(stages.value.contains(.saving(nil)))
    }

    @Test func aBookTheAppTookForANovelIsStillNotBuilt() async throws {
        let asked = Locked<[String]>([])
        let gone = client([state("missing")], built: state("building"), medium: "book", asked: asked)
        await #expect(throws: EpubDownload.Failure(message: EpubDownload.bookFileMissing)) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: gone) { _ in }
        }
        #expect(asked.value == [get, series])

        asked.mutate { $0 = [] }
        let old = client([state("ready", stale: true)], built: state("building"), medium: "book", asked: asked)
        let url = try await EpubDownload.fetch(novelId: 7, isBook: false, client: old) { _ in }
        try? FileManager.default.removeItem(at: url.deletingLastPathComponent())
        #expect(asked.value == [get, series, download])
    }

    @Test func nothingIsAskedWhileTheAppIsAway() async throws {
        let asked = Locked<[String]>([])
        let server = client([state("building")], asked: asked)
        let task = Task {
            try await EpubDownload.fetch(novelId: 7, isBook: false, client: server, pollDelay: { _ in 0.01 }, isActive: { false }) { _ in }
        }
        try await Task.sleep(for: .milliseconds(150))
        #expect(asked.value == [get])
        task.cancel()
    }

    @Test func theServersRefusalIsShown() async throws {
        let refusal = "This novel has no downloaded chapters yet."
        let server = client([state("missing")], built: "422 {\"message\": \"\(refusal)\"}", asked: Locked([]))
        let error = await #expect(throws: APIError.self) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: server) { _ in }
        }
        #expect(error.map(EpubDownload.message) == refusal)
    }

    @Test func aFailedBuildAndAnEndlessOneEnd() async {
        let failing = client([state("missing"), state("failed", message: "No room.")], built: state("building"), asked: Locked([]))
        await #expect(throws: EpubDownload.Failure(message: "No room.")) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: failing, pollDelay: { _ in 0.01 }) { _ in }
        }
        let endless = client([state("building")], asked: Locked([]))
        await #expect(throws: EpubDownload.Failure(message: EpubDownload.stillBuilding)) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: endless, pollDelay: { _ in 0.01 }, giveUpAfter: 0.05) { _ in }
        }
    }

    @Test func aFileThatIsNotAnEpubIsRefused() async {
        let page = client([state("ready")], file: (200, "<html>Sign in</html>"), asked: Locked([]))
        await #expect(throws: EpubDownload.Failure(message: EpubDownload.notAnEpub)) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: page) { _ in }
        }
        let gone = client([state("ready")], file: (404, #"{"message": "No ePub yet."}"#), asked: Locked([]))
        let error = await #expect(throws: APIError.self) {
            _ = try await EpubDownload.fetch(novelId: 7, isBook: false, client: gone) { _ in }
        }
        #expect(error.map(EpubDownload.message) == "No ePub yet.")
    }

    @Test func leavingStopsTheAsking() async throws {
        let asked = Locked<[String]>([])
        let server = client([state("building")], asked: asked)
        let task = Task { try await EpubDownload.fetch(novelId: 7, isBook: false, client: server, pollDelay: { _ in 0.02 }) { _ in } }
        while asked.value.count < 2 { try await Task.sleep(for: .milliseconds(5)) }
        task.cancel()
        _ = await task.result
        let count = asked.value.count
        try await Task.sleep(for: .milliseconds(100))
        #expect(asked.value.count == count)
    }
}
