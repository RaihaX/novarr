import Foundation
import Testing
@testable import Novarr

/// Collects what a flush sends, and can be told to fail.
private final class Recorder: @unchecked Sendable {
    private let lock = NSLock()
    private var _sent: [(PendingWrite.Kind, Int)] = []
    var failWith: Error?
    var failOnlyFor: PendingWrite.Kind?

    var sent: [(kind: PendingWrite.Kind, age: Int)] { lock.withLock { _sent.map { ($0.0, $0.1) } } }

    func send(_ kind: PendingWrite.Kind, _ age: Int) throws -> QueuedReply {
        try lock.withLock {
            if let failWith, failOnlyFor == nil || failOnlyFor == kind { throw failWith }
            _sent.append((kind, age))
        }
        return QueuedReply(status: 200, contentType: "application/json")
    }
}

@Suite("Offline write queue")
struct WriteQueueTests {
    let a = PendingWrite.Kind.setRead(chapterId: 1, read: true)
    let b = PendingWrite.Kind.progress(chapterId: 2, progress: 50, read: false)
    let c = PendingWrite.Kind.bulkRead(.upTo(9, novelId: 4, read: true))

    @Test func sendsInRecordedOrder() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        await queue.enqueue(b)
        await queue.enqueue(c)
        let recorder = Recorder()
        let outcome = await queue.flush { try recorder.send($0, $1) }
        #expect(outcome == .drained(sent: 3, dropped: 0))
        #expect(recorder.sent.map(\.kind) == [a, b, c])
        #expect(await queue.count == 0)
    }

    @Test func ageIsMillisecondsSinceRecorded() async {
        let clock = TestClock()
        let queue = WriteQueue(fileURL: temporaryFile(), now: { clock.now })
        await queue.enqueue(a)
        clock.advance(2.5)
        await queue.enqueue(b)
        clock.advance(1)
        let recorder = Recorder()
        _ = await queue.flush { try recorder.send($0, $1) }
        #expect(recorder.sent.map(\.age) == [3500, 1000])
    }

    @Test func ageNeverNegative() {
        let write = PendingWrite(id: UUID(), kind: a, recordedAt: Date(timeIntervalSince1970: 100))
        #expect(write.age(at: Date(timeIntervalSince1970: 50)) == 0)
        #expect(write.age(at: Date(timeIntervalSince1970: 100.25)) == 250)
    }

    @Test func persistsAcrossReinit() async {
        let file = temporaryFile()
        let clock = TestClock()
        let first = WriteQueue(fileURL: file, now: { clock.now })
        await first.enqueue(a)
        await first.enqueue(c)
        let before = await first.items

        let second = WriteQueue(fileURL: file, now: { clock.now })
        let after = await second.items
        #expect(after == before)

        // Age keeps counting from the original recording time after a relaunch.
        clock.advance(60)
        let recorder = Recorder()
        _ = await second.flush { try recorder.send($0, $1) }
        #expect(recorder.sent.map(\.age) == [60_000, 60_000])
    }

    @Test func successRemovesFromDisk() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(a)
        _ = await queue.flush { _, _ in QueuedReply(status: 204) }
        #expect(await WriteQueue(fileURL: file).count == 0)
    }

    @Test func retryableFailureKeepsEverythingInOrder() async {
        let file = temporaryFile()
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(a)
        await queue.enqueue(b)
        await queue.enqueue(c)

        let recorder = Recorder()
        recorder.failWith = URLError(.notConnectedToInternet)
        recorder.failOnlyFor = b
        let outcome = await queue.flush { try recorder.send($0, $1) }

        #expect(outcome == .stalled(sent: 1, remaining: 2))
        #expect(recorder.sent.map(\.kind) == [a])
        #expect(await queue.items.map(\.kind) == [b, c])
        #expect(await WriteQueue(fileURL: file).items.map(\.kind) == [b, c])

        // Back online: the rest goes out, still in order.
        recorder.failWith = nil
        let retry = await queue.flush { try recorder.send($0, $1) }
        #expect(retry == .drained(sent: 2, dropped: 0))
        #expect(recorder.sent.map(\.kind) == [a, b, c])
    }

    @Test func serverErrorsAreRetried() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        let outcome = await queue.flush { _, _ in throw APIError.http(status: 503, message: nil) }
        #expect(outcome == .stalled(sent: 0, remaining: 1))
    }

    @Test func permanentRejectionsAreDropped() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        await queue.enqueue(b)
        let recorder = Recorder()
        recorder.failWith = APIError.http(status: 422, message: "The read field is required.")
        recorder.failOnlyFor = a
        let outcome = await queue.flush { try recorder.send($0, $1) }
        #expect(outcome == .drained(sent: 1, dropped: 1))
        #expect(recorder.sent.map(\.kind) == [b])
    }

    @Test func newerScrollPositionReplacesOlderOne() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(.progress(chapterId: 5, progress: 10, read: false))
        await queue.enqueue(a)
        await queue.enqueue(.progress(chapterId: 5, progress: 60, read: false))
        await queue.enqueue(.progress(chapterId: 5, progress: 100, read: true))
        #expect(await queue.items.map(\.kind) == [
            a,
            .progress(chapterId: 5, progress: 60, read: false),
            .progress(chapterId: 5, progress: 100, read: true),
        ])
    }

    @Test func flushThroughAPIClientPostsContractBodies() async throws {
        let bodies = BodyLog()
        let client = StubURLProtocol.client { request, body in
            #expect(request.httpMethod == "POST")
            #expect(request.value(forHTTPHeaderField: "Accept") == "application/json")
            bodies.append(request.url?.path ?? "", body ?? Data())
            return (200, Data(#"{"success":true,"read":true}"#.utf8))
        }
        let clock = TestClock()
        let queue = WriteQueue(fileURL: temporaryFile(), now: { clock.now })
        await queue.enqueue(.progress(chapterId: 7, progress: 42, read: false))
        await queue.enqueue(.setRead(chapterId: 8, read: false))
        await queue.enqueue(.bulkRead(.upTo(9, novelId: 4, read: true)))
        clock.advance(1.5)

        let outcome = await queue.flush(using: client)
        #expect(outcome == .drained(sent: 3, dropped: 0))

        let log = bodies.entries
        #expect(log.map(\.path) == ["/api/v1/chapters/7/progress", "/api/v1/chapters/8/read", "/api/v1/chapters/bulk-read"])
        let progress = try JSONSerialization.jsonObject(with: log[0].body) as? [String: Any]
        #expect(progress?["progress"] as? Int == 42)
        #expect(progress?["read"] == nil) // only sent when marking read
        #expect(progress?["age"] as? Int == 1500)
        let read = try JSONSerialization.jsonObject(with: log[1].body) as? [String: Any]
        #expect(read?["read"] as? Bool == false)
        let bulk = try JSONSerialization.jsonObject(with: log[2].body) as? [String: Any]
        #expect(bulk?["scope"] as? String == "up_to")
        #expect(bulk?["anchor_id"] as? Int == 9)
        #expect(bulk?["read"] as? Bool == true)
        #expect(bulk?["age"] as? Int == 1500)
    }

    @Test func flushThroughAPIClientStopsWhenServerIsDown() async {
        let client = StubURLProtocol.client { _, _ in (500, Data(#"{"message":"Server Error"}"#.utf8)) }
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        await queue.enqueue(b)
        let outcome = await queue.flush(using: client)
        #expect(outcome == .stalled(sent: 0, remaining: 2))
    }

    // MARK: Answers that aren't Novarr's

    @Test func aCaptivePortalPageDoesNotCountAsDelivered() async {
        let file = temporaryFile()
        let client = StubURLProtocol.client(contentType: "text/html; charset=utf-8") { _, _ in
            (200, Data("<html>Welcome to the hotel Wi-Fi</html>".utf8))
        }
        let queue = WriteQueue(fileURL: file)
        await queue.enqueue(a)
        await queue.enqueue(b)
        #expect(await queue.flush(using: client) == .stalled(sent: 0, remaining: 2))
        #expect(await WriteQueue(fileURL: file).items.map(\.kind) == [a, b])
    }

    @Test func novarrsOwnRefusalIsDropped() async {
        let client = StubURLProtocol.client { _, _ in (422, Data(#"{"message":"Nope"}"#.utf8)) }
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        #expect(await queue.flush(using: client) == .drained(sent: 0, dropped: 1))
    }

    @Test func aProxysRefusalIsDroppedAfterThreeRefusalsAndADay() async {
        let file = temporaryFile()
        let clock = TestClock()
        let first = clock.now
        let proxy = StubURLProtocol.client(contentType: "text/html") { _, _ in (403, Data("<html>Blocked</html>".utf8)) }
        let queue = WriteQueue(fileURL: file, now: { clock.now })
        await queue.enqueue(a)
        #expect(await queue.flush(using: proxy) == .held(sent: 0, dropped: 0, remaining: 1))

        // The first refusal is remembered across a relaunch, and a later one doesn't move it.
        clock.advance(24 * 3600 - 1)
        let reopened = WriteQueue(fileURL: file, now: { clock.now })
        #expect(await reopened.items.first?.foreignSince == first)
        #expect(await reopened.flush(using: proxy) == .held(sent: 0, dropped: 0, remaining: 1))
        #expect(await reopened.items.first?.foreignSince == first)
        #expect(await WriteQueue(fileURL: file).items.first?.foreignCount == 2)

        clock.advance(1)
        #expect(await reopened.flush(using: proxy) == .drained(sent: 0, dropped: 1))
        #expect(await WriteQueue(fileURL: file).count == 0)
    }

    @Test func aWriteAProxyRefusedIsDeliveredOnceNovarrAnswers() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        let proxy = StubURLProtocol.client(contentType: nil) { _, _ in (404, Data()) }
        #expect(await queue.flush(using: proxy) == .held(sent: 0, dropped: 0, remaining: 1))
        let novarr = StubURLProtocol.client { _, _ in (200, Data("{}".utf8)) }
        #expect(await queue.flush(using: novarr) == .drained(sent: 1, dropped: 0))
    }

    /// Refuses (as a proxy would) or delivers, by kind; what was delivered is kept.
    private func flush(_ queue: WriteQueue, refusing refused: [PendingWrite.Kind],
                       sent: Locked<[PendingWrite.Kind]>) async -> WriteQueue.FlushOutcome {
        await queue.flush { kind, _ in
            if refused.contains(kind) { return QueuedReply(status: 403, contentType: "text/html") }
            sent.mutate { $0.append(kind) }
            return QueuedReply(status: 200, contentType: "application/json")
        }
    }

    @Test func oneRefusedWriteHoldsBackOnlyItsOwnChapter() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        let refused = PendingWrite.Kind.setRead(chapterId: 1, read: true)
        let sameChapter = PendingWrite.Kind.progress(chapterId: 1, progress: 30, read: false)
        let overlapping = PendingWrite.Kind.bulkRead(BulkReadRequest(read: true, scope: .ids, ids: [1, 7]))
        let behindTheBulk = PendingWrite.Kind.setRead(chapterId: 7, read: false)
        let other = PendingWrite.Kind.bulkRead(BulkReadRequest(read: true, scope: .ids, ids: [8, 9]))
        for kind in [refused, b, sameChapter, overlapping, behindTheBulk, other] { await queue.enqueue(kind, novelId: 4) }

        let sent = Locked<[PendingWrite.Kind]>([])
        #expect(await flush(queue, refusing: [refused], sent: sent) == .held(sent: 2, dropped: 0, remaining: 4))
        #expect(sent.value == [b, other])
        #expect(await queue.items.map(\.kind) == [refused, sameChapter, overlapping, behindTheBulk])

        // Let through: the ones that waited go out in the order they were made.
        #expect(await flush(queue, refusing: [], sent: sent) == .drained(sent: 4, dropped: 0))
        #expect(sent.value == [b, other, refused, sameChapter, overlapping, behindTheBulk])
    }

    @Test func aWriteMadeDuringAFlushGoesOutWithIt() async {
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        let gate = Gate()
        let flushing = Task {
            await queue.flush { _, _ in
                await gate.wait()
                return QueuedReply(status: 204)
            }
        }
        await gate.entered()
        await queue.enqueue(b)
        await gate.open()
        #expect(await flushing.value == .drained(sent: 2, dropped: 0))
    }

    @Test func aFlushCalledOffKeepsTheWrite() async {
        for error in [CancellationError(), URLError(.cancelled)] as [any Error] {
            let queue = WriteQueue(fileURL: temporaryFile())
            await queue.enqueue(a)
            await queue.enqueue(b)
            #expect(await queue.flush { _, _ in throw error } == .interrupted(sent: 0, remaining: 2))
            #expect(await queue.items.map(\.kind) == [a, b])
        }
    }

    /// Only Novarr's own 401 ends the session; a proxy's or captive portal's is no answer.
    @Test(arguments: [(#"{"message":"Sign in to continue.","code":"unauthenticated"}"#, true), ("", false),
                      ("<html>Sign in to the Wi-Fi</html>", false), (#"{"message":"Proxy sign-in required"}"#, false)])
    func onlyNovarrs401EndsTheSession(body: String, signedOut: Bool) async {
        let rejected = Recorder()
        let client = StubURLProtocol.client(token: "tok", onUnauthorized: { _ in
            _ = try? rejected.send(.setRead(chapterId: 0, read: true), 0)
        }) { _, _ in (401, Data(body.utf8)) }
        let queue = WriteQueue(fileURL: temporaryFile())
        await queue.enqueue(a)
        #expect(await queue.flush(using: client) == (signedOut ? .unauthenticated(sent: 0, remaining: 1)
                                                               : .stalled(sent: 0, remaining: 1)))
        #expect(rejected.sent.count == (signedOut ? 1 : 0))
    }

    // MARK: The file

    /// Written before refusals were counted: a time alone stands for one.
    @Test func aQueueFileWithoutTheCountStillLoads() async throws {
        let file = temporaryFile()
        try write(#"""
        [{"id":"6F0E3B0A-9B1C-4C8E-9A53-0D7C1D5B8A11","recordedAt":1800000000000,"foreignSince":1800000000000,
          "kind":{"setRead":{"chapterId":1,"read":true}}}]
        """#, to: file)
        let queue = WriteQueue(fileURL: file, now: { Date(timeIntervalSince1970: 1_800_000_000 + 3 * 24 * 3600) })
        #expect(await queue.items.first?.foreignSince != nil)
        #expect(await queue.items.first?.foreignCount == nil)
        let sent = Locked<[PendingWrite.Kind]>([])
        // The second refusal, days later: kept. The third is the last.
        #expect(await flush(queue, refusing: [a], sent: sent) == .held(sent: 0, dropped: 0, remaining: 1))
        #expect(await queue.items.first?.foreignCount == 2)
        #expect(await flush(queue, refusing: [a], sent: sent) == .drained(sent: 0, dropped: 1))
    }

    /// Written by 2.14: no `foreignSince`.
    @Test func aQueueFileFromTheLastReleaseStillLoads() async throws {
        let file = temporaryFile()
        try write(#"""
        [{"id":"6F0E3B0A-9B1C-4C8E-9A53-0D7C1D5B8A11","recordedAt":1800000000000,"novelId":4,
          "kind":{"progress":{"chapterId":2,"progress":50,"read":false}}},
         {"id":"6F0E3B0A-9B1C-4C8E-9A53-0D7C1D5B8A12","recordedAt":1800000001000,
          "kind":{"setRead":{"chapterId":1,"read":true}}}]
        """#, to: file)
        let items = await WriteQueue(fileURL: file).items
        #expect(items.map(\.kind) == [b, a])
        #expect(items.map(\.novelId) == [4, nil])
        #expect(items.allSatisfy { $0.foreignSince == nil })
        #expect(try corruptCopies(of: file).isEmpty)
    }

    @Test func aCorruptQueueFileIsSetAsideNotOverwritten() async throws {
        let file = temporaryFile()
        try write("[{half a que", to: file)
        let clock = TestClock()
        let queue = WriteQueue(fileURL: file, now: { clock.now })
        #expect(await queue.count == 0)
        await queue.enqueue(a)

        #expect(try corruptCopies(of: file) == ["queue.json.corrupt-1800000000"])
        let copy = file.deletingLastPathComponent().appending(path: "queue.json.corrupt-1800000000")
        #expect(try String(contentsOf: copy, encoding: .utf8) == "[{half a que")
        #expect(await WriteQueue(fileURL: file).items.map(\.kind) == [a])
    }

    @Test func onlyTheThreeNewestCorruptCopiesAreKept() async throws {
        let file = temporaryFile()
        // The last two fall in the same second and must both survive.
        for (index, seconds) in [100, 200, 300, 400, 400].enumerated() {
            try write("bad \(index)", to: file)
            _ = WriteQueue(fileURL: file, now: { Date(timeIntervalSince1970: TimeInterval(seconds)) })
        }
        #expect(try corruptCopies(of: file) == ["queue.json.corrupt-300", "queue.json.corrupt-400", "queue.json.corrupt-401"])
    }

    @Test func aCorruptListeningFileIsSetAsideToo() async throws {
        let file = temporaryFile(ListeningStore.fileName)
        try write("not json", to: file)
        let store = ListeningStore(fileURL: file, now: { Date(timeIntervalSince1970: 500) })
        #expect(await store.pendingCount() == 0)
        await store.setLastAudiobookId(3)
        #expect(try corruptCopies(of: file) == ["listening.json.corrupt-500"])
        let copy = file.deletingLastPathComponent().appending(path: "listening.json.corrupt-500")
        #expect(try String(contentsOf: copy, encoding: .utf8) == "not json")
        #expect(await ListeningStore(fileURL: file).lastAudiobookId() == 3)
    }

    private func write(_ text: String, to file: URL) throws {
        try FileManager.default.createDirectory(at: file.deletingLastPathComponent(), withIntermediateDirectories: true)
        try Data(text.utf8).write(to: file)
    }

    private func corruptCopies(of file: URL) throws -> [String] {
        try FileManager.default.contentsOfDirectory(atPath: file.deletingLastPathComponent().path)
            .filter { $0.contains(".corrupt-") }.sorted()
    }
}

@Suite("What an answer means for a queued write")
struct QueuedReplyRuleTests {
    private let now = Date(timeIntervalSince1970: 1_800_000_000)

    private func decide(_ status: Int, _ type: String?, since: Date? = nil, count: Int? = nil) -> QueuedReplyRule.Decision {
        QueuedReplyRule.decide(status: status, contentType: type, foreignSince: since, foreignCount: count, now: now)
    }

    @Test func aSuccessCountsOnlyWhenItIsNovarrs() {
        #expect(decide(200, "application/json") == .delivered)
        #expect(decide(201, "Application/JSON; charset=UTF-8") == .delivered)
        #expect(decide(204, nil) == .delivered)
        #expect(decide(200, "text/html") == .retryLater)
        #expect(decide(200, nil) == .retryLater)
        // However long ago a proxy first refused it: a success page never drops it.
        #expect(decide(200, "text/html", since: .distantPast, count: 9) == .retryLater)
    }

    @Test func novarrsRefusalDropsAtOnce() {
        #expect(decide(422, "application/json") == .drop)
        #expect(decide(404, "application/problem+json") == .drop)
    }

    @Test func passingTroubleIsRetriedInAnyFormat() {
        for status in [401, 408, 429, 500, 502, 503, 530] {
            #expect(decide(status, "application/json") == .retryLater)
            #expect(decide(status, "text/html", since: .distantPast, count: 9) == .retryLater)
        }
    }

    @Test func aForeignRefusalIsFinalOnlyAfterThreeAndADay() {
        #expect(decide(403, "text/html") == .hold(foreignSince: now, foreignCount: 1))
        #expect(decide(404, nil) == .hold(foreignSince: now, foreignCount: 1))
        // The second, over three days: the device was offline in between.
        let days = now.addingTimeInterval(-3 * 24 * 3600)
        #expect(decide(403, "text/html", since: days, count: 1) == .hold(foreignSince: days, foreignCount: 2))
        #expect(decide(403, "text/html", since: days) == .hold(foreignSince: days, foreignCount: 2)) // from before the count
        // The third within an hour, and just short of a day.
        let hour = now.addingTimeInterval(-3600)
        #expect(decide(403, "text/html", since: hour, count: 2) == .hold(foreignSince: hour, foreignCount: 3))
        let recent = now.addingTimeInterval(-24 * 3600 + 1)
        #expect(decide(403, "text/html", since: recent, count: 8) == .hold(foreignSince: recent, foreignCount: 9))
        // The third, a day on.
        #expect(decide(403, "text/html", since: now.addingTimeInterval(-24 * 3600), count: 2) == .drop)
        // The clock was set back since the first one: the day starts again.
        #expect(decide(403, "text/html", since: now.addingTimeInterval(9_999), count: 5)
            == .hold(foreignSince: now, foreignCount: 6))
    }

    @Test func jsonIsRecognisedByItsMediaType() {
        #expect(QueuedReplyRule.isJSON("application/vnd.api+json"))
        #expect(!QueuedReplyRule.isJSON("text/html; note=application/json"))
        #expect(!QueuedReplyRule.isJSON(""))
    }
}

@Suite("Which writes wait for one another")
struct WriteOrderTests {
    private func write(_ kind: PendingWrite.Kind, novel: Int? = 4) -> PendingWrite {
        PendingWrite(id: UUID(), kind: kind, recordedAt: Date(timeIntervalSince1970: 0), novelId: novel)
    }

    private func highlight(_ chapterId: Int, _ excerpt: String, note: String? = nil) throws -> PendingWrite {
        write(.highlight(try #require(HighlightDraft(chapterId: chapterId, excerpt: excerpt, note: note))))
    }

    @Test func progressReadAndLookUpMarksGoByChapter() {
        let progress = write(.progress(chapterId: 1, progress: 5, read: false))
        #expect(WriteOrder.sameTarget(progress, write(.setRead(chapterId: 1, read: true))))
        #expect(WriteOrder.sameTarget(progress, write(.lookupRead(chapterId: 1))))
        #expect(!WriteOrder.sameTarget(progress, write(.setRead(chapterId: 2, read: true))))
    }

    @Test func aBulkMarkGoesByEveryChapterItMayCover() {
        let one = write(.setRead(chapterId: 1, read: true))
        let ids = write(.bulkRead(BulkReadRequest(read: true, scope: .ids, ids: [1, 2])))
        #expect(WriteOrder.sameTarget(one, ids) && WriteOrder.sameTarget(ids, one))
        #expect(!WriteOrder.sameTarget(write(.setRead(chapterId: 3, read: true)), ids))
        // "Up to here": which chapters isn't known, so any of the series.
        let upTo = write(.bulkRead(.upTo(9, novelId: 4, read: true)))
        #expect(WriteOrder.sameTarget(one, upTo) && WriteOrder.sameTarget(upTo, ids))
        #expect(WriteOrder.sameTarget(write(.setRead(chapterId: 1, read: true), novel: nil), upTo))
        #expect(!WriteOrder.sameTarget(write(.setRead(chapterId: 1, read: true), novel: 5), upTo))
        #expect(!WriteOrder.sameTarget(write(.bulkRead(.upTo(9, novelId: 5, read: true)), novel: 5), upTo))
    }

    @Test func aHighlightGoesByItsPassage() throws {
        let first = try highlight(1, "A line")
        #expect(WriteOrder.sameTarget(first, try highlight(1, "A line", note: "noted")))
        #expect(!WriteOrder.sameTarget(first, try highlight(1, "Another")))
        #expect(!WriteOrder.sameTarget(first, write(.setRead(chapterId: 1, read: true))))
    }

    @Test func theNextWriteIsTheOldestThatNeedNotWait() {
        let items = [write(.setRead(chapterId: 1, read: true)),
                     write(.bulkRead(BulkReadRequest(read: true, scope: .ids, ids: [1, 2]))),
                     write(.setRead(chapterId: 2, read: false)), // behind the bulk mark, which waits itself
                     write(.setRead(chapterId: 3, read: true))]
        #expect(WriteOrder.next(in: items, refused: []) == items[0])
        #expect(WriteOrder.next(in: items, refused: [items[0].id]) == items[3])
        #expect(WriteOrder.next(in: items, refused: [items[0].id, items[3].id]) == nil)
    }
}

private final class BodyLog: @unchecked Sendable {
    private let lock = NSLock()
    private var _entries: [(path: String, body: Data)] = []
    var entries: [(path: String, body: Data)] { lock.withLock { _entries } }
    func append(_ path: String, _ body: Data) { lock.withLock { _entries.append((path, body)) } }
}
