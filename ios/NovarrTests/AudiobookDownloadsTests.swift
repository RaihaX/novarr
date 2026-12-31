import Foundation
import Testing
@testable import Novarr

@Suite("Audiobook downloads: kept, continued, cleaned up")
@MainActor
struct AudiobookDownloadsTests {
    private let storage = AudioStorage(root: temporaryFile("x").deletingLastPathComponent())
    private let network = NetworkConditions()

    /// What the server does with a request for a part (nil: the connection drops) and for the book.
    private final class Server: @unchecked Sendable {
        let parts = Locked<[Int]>([])
        let part = Locked<@Sendable (_ index: Int, _ turn: Int) -> (Int, Data)?>({ index, _ in (200, Data("part\(index)".utf8)) })
        let book = Locked<(Int, String)?>(nil)
        let hold = Locked(false)
    }
    private let server = Server()

    private func downloads(parts count: Int = 3) -> (AudiobookDownloads, APIClient) {
        let server = server
        let address = Locked("")
        let (base, session) = StubURLProtocol.register { request, _ in
            let path = request.url?.path ?? ""
            guard path.hasPrefix("/part/") else {
                if let (status, body) = server.book.value { return (status, Data(body.utf8)) }
                let parts = (0..<count).map {
                    #"{"index": \#($0), "url": "\#(address.value)/part/\#($0)", "mime": "audio/mpeg", "size_bytes": 5}"#
                }.joined(separator: ",")
                return (200, Data(#"{"audiobook": {"id": 12, "title": "Book", "duration_ms": 1000, "parts": [\#(parts)], "chapters": []}}"#.utf8))
            }
            if server.hold.value { throw StubURLProtocol.NoAnswer() }
            let index = Int(path.dropFirst(6)) ?? -1
            server.parts.mutate { $0.append(index) }
            guard let answer = server.part.value(index, server.parts.value.count) else { throw URLError(.networkConnectionLost) }
            return answer
        }
        address.mutate { $0 = base.absoluteString }
        let downloads = AudiobookDownloads(network: network, downloader: PartDownloader(configuration: session.configuration)) {
            var prefs = ListeningPrefs()
            prefs.wifiOnlyDownloads = false
            return prefs
        }
        downloads.retrySleep = { _ in }
        return (downloads, APIClient(baseURL: base, session: session))
    }

    private func wanted() -> [Int: String] {
        (try? Data(contentsOf: storage.wantedDownloadsFile)).flatMap { try? JSONDecoder().decode([Int: String].self, from: $0) } ?? [:]
    }

    private func exists(_ id: Int, _ name: String = "") -> Bool {
        FileManager.default.fileExists(atPath: storage.downloadDirectory(id).appending(path: name).path)
    }

    private func put(_ id: Int, _ name: String, _ text: String = "part0") throws {
        try FileManager.default.createDirectory(at: storage.downloadDirectory(id), withIntermediateDirectories: true)
        try Data(text.utf8).write(to: storage.downloadDirectory(id).appending(path: name))
    }

    private func eventually(_ what: Comment, _ condition: () -> Bool) async throws {
        for _ in 0..<500 {
            if condition() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
        Issue.record("Timed out waiting for \(what)")
    }

    private func isDone(_ downloads: AudiobookDownloads) -> Bool {
        if case .done = downloads.state(12) { true } else { false }
    }

    private func isFailed(_ downloads: AudiobookDownloads) -> Bool {
        if case .failed = downloads.state(12) { true } else { false }
    }

    @Test func patienceCountsFailuresWithoutProgress() {
        var patience = DownloadPatience(limit: 3)
        // Something arrives before the third: it counts from the start. Less than before is no progress.
        let goesOn = [0, 0, 10, 10, 5].map { patience.failed(at: $0) }
        #expect(goesOn == [true, true, true, true, false])
    }

    @Test func whatIsARefusal() {
        #expect(AudiobookDownloads.isRefusal(.rejected(HTTPFailure(status: 403, body: Data("{}".utf8)))))
        #expect(AudiobookDownloads.isRefusal(.rejected(HTTPFailure(status: 404))))
        #expect(AudiobookDownloads.isRefusal(.http(status: 410, message: nil)))
        for passing in [.rejected(HTTPFailure(status: 403, body: Data("<html>".utf8))), .http(status: 403, message: nil),
                        .rejected(HTTPFailure(status: 401, body: Data("{}".utf8))), .http(status: 503, message: nil),
                        .timedOut, .decoding("")] as [APIError] {
            #expect(!AudiobookDownloads.isRefusal(passing), "\(passing)")
        }
    }

    /// Twelve parts, each cut off once: more drops than the limit, but each part made progress.
    @Test func aLongBookOutlastsManyDrops() async throws {
        let (downloads, client) = downloads(parts: 12)
        server.part.mutate { $0 = { index, turn in turn.isMultiple(of: 2) ? (200, Data("part\(index % 10)".utf8)) : nil } }
        downloads.sessionChanged(storage: storage, client: client)
        downloads.start(12, title: "Book")
        #expect(wanted() == [12: "Book"])
        try await eventually("the download") { isDone(downloads) }
        #expect(server.parts.value.count == 24)
        #expect(wanted().isEmpty)
    }

    /// Given up for want of a connection: what it got stays, and it goes on when the app is next opened.
    @Test func anInterruptedDownloadGoesOnWhereItWas() async throws {
        let (downloads, client) = downloads()
        server.part.mutate { $0 = { index, _ in index == 0 ? (200, Data("part0".utf8)) : nil } }
        downloads.sessionChanged(storage: storage, client: client)
        downloads.start(12, title: "Book")
        try await eventually("the failure") { isFailed(downloads) }
        #expect(server.parts.value == [0] + Array(repeating: 1, count: 8))
        #expect(exists(12, "part-000.mp3"))
        #expect(wanted() == [12: "Book"])

        // The app is started again.
        server.part.mutate { $0 = { index, _ in (200, Data("part\(index)".utf8)) } }
        server.parts.mutate { $0 = [] }
        let (next, nextClient) = self.downloads()
        next.sessionChanged(storage: storage, client: nextClient)
        #expect(next.state(12) == .none) // not before the app is in front
        next.becameActive()
        try await eventually("the download") { isDone(next) }
        #expect(server.parts.value == [1, 2])
        #expect(wanted().isEmpty)
    }

    /// Signed out while it ran: it is still wanted, and its files are there.
    @Test func theEndOfTheSessionKeepsIt() async throws {
        let (downloads, client) = downloads()
        server.hold.mutate { $0 = true }
        try put(12, "part-000.mp3")
        downloads.sessionChanged(storage: storage, client: client)
        #expect(!exists(12)) // nobody wanted that one
        downloads.start(12, title: "Book")
        try await eventually("its start") { exists(12, "detail.json") }
        downloads.sessionChanged(storage: nil, client: nil)
        #expect(downloads.state(12) == .none)
        #expect(wanted() == [12: "Book"])
        #expect(exists(12, "detail.json"))
    }

    @Test func cancellingLeavesNothing() async throws {
        let (downloads, client) = downloads()
        downloads.sessionChanged(storage: storage, client: client)
        server.hold.mutate { $0 = true }
        downloads.start(12, title: "Book")
        try await eventually("its start") { exists(12, "detail.json") }
        try put(12, "part-000.mp3")
        downloads.cancel(12)
        #expect(downloads.state(12) == .none)
        #expect(wanted().isEmpty)
        try await Task.sleep(for: .milliseconds(200)) // the stopped request has nowhere to leave anything
        #expect(!exists(12))
    }

    @Test func aFailedOneCanBeCancelledToo() async throws {
        let (downloads, client) = downloads()
        server.part.mutate { $0 = { index, _ in index == 0 ? (200, Data("part0".utf8)) : nil } }
        downloads.sessionChanged(storage: storage, client: client)
        downloads.start(12, title: "Book")
        try await eventually("the failure") { isFailed(downloads) }
        downloads.cancel(12)
        #expect(!exists(12))
        #expect(wanted().isEmpty)
    }

    @Test func aRefusedOneIsForgotten() async throws {
        let (downloads, client) = downloads()
        downloads.sessionChanged(storage: storage, client: client)
        try put(12, "part-000.mp3")
        server.book.mutate { $0 = (404, #"{"message":"No such audiobook."}"#) }
        downloads.start(12, title: "Book")
        try await eventually("the failure") { isFailed(downloads) }
        #expect(!exists(12))
        #expect(wanted().isEmpty)
    }

    /// Complete, wanted and unknown ones at launch.
    @Test func theLaunchSweepTakesOnlyTheUnwanted() throws {
        try put(1, "part-000.mp3")
        try put(2, "part-000.mp3")
        try put(3, "part-000.mp3")
        let manifest = AudiobookDownloadManifest(id: 3, title: "Done", files: [0: "part-000.mp3"], bytes: 5)
        try JSONEncoder().encode(manifest).write(to: storage.downloadDirectory(3).appending(path: AudiobookDownloads.manifestName))
        try JSONEncoder().encode([2: "Wanted", 3: "Done"]).write(to: storage.wantedDownloadsFile)
        let (downloads, client) = downloads()
        downloads.sessionChanged(storage: storage, client: client)
        #expect(!exists(1) && exists(2) && exists(3))
        #expect(downloads.all().map(\.id) == [3])
        downloads.cancel(3) // finished meanwhile: cancelling takes nothing away
        #expect(exists(3))
        #expect(wanted() == [2: "Wanted"])
    }
}
