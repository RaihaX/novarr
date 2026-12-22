import Foundation
import Testing
@testable import Novarr

/// Real played time (played_ms): measured only while playing, owed until the
/// server acknowledges it, never lost by a replaced record or a failed send,
/// never sent twice after a success.
@Suite("Played time")
struct PlayedTimeTests {
    func sample(_ clock: Int64, _ position: Int64, playing: Bool = true, speed: Double = 1, id: Int = 1) -> PlayedTime.Sample {
        PlayedTime.Sample(audiobookId: id, clockMs: clock, positionMs: position, playing: playing, speed: speed)
    }

    func rec(_ id: Int, _ position: Int64, at: Int64) -> ListeningRecord {
        ListeningRecord(audiobookId: id, positionMs: position, speed: 1, finished: false, recordedAt: at)
    }

    func store(_ file: URL = temporaryFile(ListeningStore.fileName)) -> ListeningStore { ListeningStore(fileURL: file) }

    // Measuring

    @Test func onlyTimeSpentPlayingCounts() {
        // A normal tick while playing: the clock.
        #expect(PlayedTime.credit(from: sample(0, 10_000), to: sample(500, 10_500)) == 500)
        // Paused (or stalled) at the start of the interval: nothing.
        #expect(PlayedTime.credit(from: sample(0, 10_000, playing: false), to: sample(60_000, 10_000)) == 0)
        // No baseline, another audiobook, or the clock going nowhere: nothing.
        #expect(PlayedTime.credit(from: nil, to: sample(500, 10_500)) == 0)
        #expect(PlayedTime.credit(from: sample(0, 10_000, id: 2), to: sample(500, 10_500)) == 0)
        #expect(PlayedTime.credit(from: sample(500, 10_000), to: sample(500, 10_000)) == 0)
        // Paused during the interval: only what the position moved (plus the tolerance), not the clock.
        #expect(PlayedTime.credit(from: sample(0, 0), to: sample(60_000, 2_000, playing: false)) == 3_000)
    }

    @Test func itIsClockTimeWhateverTheSpeed() {
        // Half a second at 2×: the position moves a second, half a second played.
        #expect(PlayedTime.credit(from: sample(0, 0, speed: 2), to: sample(500, 1_000, speed: 2)) == 500)
        // Two hours at 1.5× with the app held back: the position says 3 h of book, 2 h played.
        let twoHours: Int64 = 7_200_000
        #expect(PlayedTime.credit(from: sample(0, 0, speed: 1.5), to: sample(twoHours, 10_800_000, speed: 1.5)) == twoHours)
    }

    @Test func aLongGapCountsOnlyWhatThePositionShowsWasHeard() {
        // Suspended for an hour, the audio stopped after 10 minutes: 10 minutes (and the tolerance).
        #expect(PlayedTime.credit(from: sample(0, 0), to: sample(3_600_000, 600_000)) == 601_000)
        // Gone backwards (a seek the model didn't see): no more than the tolerance.
        #expect(PlayedTime.credit(from: sample(0, 500_000), to: sample(3_600_000, 100_000)) == PlayedTime.toleranceMs)
    }

    @Test func sendingIsCappedAtADay() {
        #expect(PlayedTime.sendable(-5) == 0)
        #expect(PlayedTime.sendable(1_234) == 1_234)
        #expect(PlayedTime.sendable(200_000_000) == 86_400_000)
    }

    @Test func theLedgerNeverGoesNegative() {
        var ledger = PlayedLedger()
        ledger.add(1_000, to: 1)
        ledger.add(-50, to: 1)
        ledger.acknowledge(5_000, for: 1)
        #expect(ledger.unacknowledged(1) == 0)
        #expect(ledger.totals.isEmpty)
    }

    // The store

    @Test func aRecordCarriesEverythingOwedAndAReplacedOneLosesNothing() async {
        let store = store()
        await store.record(rec(1, 100, at: 1_000), played: 60_000)
        #expect(await store.pending().map(\.playedMs) == [60_000])
        // A newer record replaces the unsent one: it carries both.
        await store.record(rec(1, 200, at: 2_000), played: 30_000)
        #expect(await store.pending().map(\.playedMs) == [90_000])
        // A record made without playing (a seek while paused) carries what is owed.
        await store.record(rec(1, 50, at: 3_000))
        #expect(await store.pending().map(\.playedMs) == [90_000])
        // Another audiobook keeps its own.
        await store.record(rec(2, 10, at: 4_000), played: 5_000)
        #expect(await store.unacknowledgedPlayed(1) == 90_000)
        #expect(await store.unacknowledgedPlayed(2) == 5_000)
    }

    @Test func anOlderRecordStillAddsItsTime() async {
        let store = store()
        await store.record(rec(1, 100, at: 2_000), played: 1_000)
        #expect(await !store.record(rec(1, 50, at: 1_000), played: 2_000))
        #expect(await store.unacknowledgedPlayed(1) == 3_000)
        // ...and the next record carries it.
        await store.record(rec(1, 150, at: 3_000))
        #expect(await store.pending().map(\.playedMs) == [3_000])
    }

    @Test func aFailedSendKeepsEverything() async {
        let store = store()
        await store.record(rec(1, 100, at: 1_000), played: 7_200_000)
        #expect(await store.flush { _ in throw APIError.unreachable("offline") } == .stalled(sent: 0, remaining: 1))
        #expect(await store.unacknowledgedPlayed(1) == 7_200_000)
        // A refused record (a deleted audiobook) is dropped but was not acknowledged.
        _ = await store.flush { _ in throw APIError.rejected(HTTPFailure(status: 404, message: "gone")) }
        #expect(await store.unacknowledgedPlayed(1) == 7_200_000)
    }

    @Test func anAcknowledgementSubtractsOnlyWhatWasSent() async {
        let store = store()
        await store.record(rec(1, 100, at: 1_000), played: 10_000)
        let gate = Gate()
        let flushing = Task { await store.flush { _ in await gate.wait() } }
        await gate.entered()
        // Played while the first was on the wire: a newer record carries 10 s + 4 s.
        await store.record(rec(1, 200, at: 2_000), played: 4_000)
        await gate.open()
        #expect(await flushing.value == .drained(sent: 1, dropped: 0))
        // Only the 10 s sent came off; the waiting record now carries just the 4 s, not the 10 s again.
        #expect(await store.unacknowledgedPlayed(1) == 4_000)
        #expect(await store.pending().map(\.playedMs) == [4_000])
        let sent = PlayedRecorder()
        #expect(await store.flush { await sent.add($0.playedMs) } == .drained(sent: 1, dropped: 0))
        #expect(await sent.values == [4_000])
        #expect(await store.unacknowledgedPlayed(1) == 0)
    }

    @Test func moreThanADayIsSentInDayLongPieces() async {
        let store = store()
        await store.record(rec(1, 100, at: 1_000), played: 90_000_000)
        _ = await store.flush { _ in }
        // A day went; the rest is still owed and goes with the next record.
        #expect(await store.unacknowledgedPlayed(1) == 3_600_000)
        await store.record(rec(1, 200, at: 2_000))
        #expect(await store.pending().map(\.playedMs) == [3_600_000])
    }

    @Test func whatIsOwedSurvivesARestart() async {
        let file = temporaryFile(ListeningStore.fileName)
        let first = store(file)
        await first.record(rec(1, 100, at: 1_000), played: 7_200_000)
        _ = await first.flush { _ in throw APIError.timedOut }
        let reopened = store(file)
        #expect(await reopened.unacknowledgedPlayed(1) == 7_200_000)
        #expect(await reopened.pending().map(\.playedMs) == [7_200_000])
    }

    @Test func aFileFromThePreviousVersionStillLoads() async throws {
        let file = temporaryFile(ListeningStore.fileName)
        try FileManager.default.createDirectory(at: file.deletingLastPathComponent(), withIntermediateDirectories: true)
        let old = #"{"entries":[{"record":{"audiobookId":3,"positionMs":4000,"speed":1.5,"finished":false,"recordedAt":1000},"pending":true}],"lastAudiobookId":3}"#
        try Data(old.utf8).write(to: file)
        let store = store(file)
        #expect(await store.lastAudiobookId() == 3)
        #expect(await store.pending() == [ListeningRecord(audiobookId: 3, positionMs: 4_000, speed: 1.5, finished: false, recordedAt: 1_000)])
        #expect(await store.unacknowledgedPlayed(3) == 0)
    }

    // The request

    @Test func theBodyCarriesPlayedMs() throws {
        let body = APIClient.audiobookProgressBody(positionMs: 1, speed: 1, finished: false, recordedAt: "x", playedMs: 61_000)
        let object = try #require(try JSONSerialization.jsonObject(with: body.encoded()) as? [String: Any])
        #expect((object["played_ms"] as? NSNumber)?.int64Value == 61_000)
        let capped = APIClient.audiobookProgressBody(positionMs: 1, speed: 1, finished: false, recordedAt: "x", playedMs: 100_000_000)
        let cappedObject = try #require(try JSONSerialization.jsonObject(with: capped.encoded()) as? [String: Any])
        #expect((cappedObject["played_ms"] as? NSNumber)?.int64Value == 86_400_000)
    }

    @Test func playedMsGoesOverTheWire() async throws {
        let bodies = PlayedBodies()
        let client = StubURLProtocol.client(token: "tok") { _, body in
            bodies.add(body)
            return (200, Data(#"{"progress":{"position_ms":1},"stale":true}"#.utf8))
        }
        let store = ListeningStore(fileURL: temporaryFile(ListeningStore.fileName))
        await store.record(rec(7, 4_000, at: 1_800_000_000_000), played: 45_000)
        let outcome = await store.flush { record in
            _ = try await client.saveAudiobookProgress(id: record.audiobookId, positionMs: record.positionMs, speed: record.speed,
                                                       finished: record.finished, recordedAt: ListeningSync.isoOf(record.recordedAt),
                                                       playedMs: record.playedMs)
        }
        #expect(outcome == .drained(sent: 1, dropped: 0))
        let sent = try #require(try bodies.first.flatMap { try JSONSerialization.jsonObject(with: $0) as? [String: Any] })
        #expect((sent["played_ms"] as? NSNumber)?.int64Value == 45_000)
        // A stale answer is still an acknowledgement.
        #expect(await store.unacknowledgedPlayed(7) == 0)
    }

    // Answers that aren't Novarr's

    /// Sends everything pending in `store` through `client`, as the player does.
    private func flush(_ store: ListeningStore, _ client: APIClient) async -> ListeningStore.FlushOutcome {
        await store.flush { record in
            _ = try await client.saveAudiobookProgress(id: record.audiobookId, positionMs: record.positionMs, speed: record.speed,
                                                       finished: record.finished, recordedAt: ListeningSync.isoOf(record.recordedAt),
                                                       playedMs: record.playedMs)
        }
    }

    @Test func aCaptivePortalPageKeepsThePositionAndTheTime() async {
        let file = temporaryFile(ListeningStore.fileName)
        let store = store(file)
        await store.record(rec(7, 4_000, at: 1_000), played: 45_000)
        let portal = StubURLProtocol.client(contentType: "text/html") { _, _ in (200, Data("<html>Welcome</html>".utf8)) }
        #expect(await flush(store, portal) == .stalled(sent: 0, remaining: 1))
        let reopened = self.store(file)
        #expect(await reopened.pending().map(\.playedMs) == [45_000])
        #expect(await reopened.unacknowledgedPlayed(7) == 45_000)

        // Novarr's own answer clears both.
        let novarr = StubURLProtocol.client { _, _ in (200, Data(#"{"progress":{"position_ms":4000},"stale":false}"#.utf8)) }
        #expect(await flush(reopened, novarr) == .drained(sent: 1, dropped: 0))
        #expect(await reopened.pendingCount() == 0)
        #expect(await reopened.unacknowledgedPlayed(7) == 0)
    }

    @Test func aProxysRefusalKeepsThePositionForADay() async {
        let file = temporaryFile(ListeningStore.fileName)
        let clock = TestClock()
        let first = ListeningStore(fileURL: file, now: { clock.now })
        await first.record(rec(7, 4_000, at: 1_000), played: 45_000)
        let proxy = StubURLProtocol.client(contentType: "text/html") { _, _ in (403, Data("<html>Blocked</html>".utf8)) }
        #expect(await flush(first, proxy) == .stalled(sent: 0, remaining: 1))
        #expect(await first.unacknowledgedPlayed(7) == 45_000)

        // Counted from the first refusal, across a relaunch.
        clock.advance(24 * 3600 - 1)
        let reopened = ListeningStore(fileURL: file, now: { clock.now })
        #expect(await flush(reopened, proxy) == .stalled(sent: 0, remaining: 1))
        clock.advance(1)
        #expect(await flush(reopened, proxy) == .drained(sent: 0, dropped: 1))
        // The time was never acknowledged: it goes with the next record.
        #expect(await reopened.unacknowledgedPlayed(7) == 45_000)
    }

    @Test func novarrsOwnRefusalDropsThePosition() async {
        let store = store()
        await store.record(rec(7, 4_000, at: 1_000), played: 45_000)
        let client = StubURLProtocol.client { _, _ in (422, Data(#"{"message":"Nope"}"#.utf8)) }
        #expect(await flush(store, client) == .drained(sent: 0, dropped: 1))
        #expect(await store.unacknowledgedPlayed(7) == 45_000)
    }

    @Test func aSignOutAnswerIsReportedAndKeepsThePosition() async {
        let store = store()
        await store.record(rec(7, 4_000, at: 1_000), played: 45_000)
        let reported = PlayedBodies()
        let client = StubURLProtocol.client(token: "tok", onUnauthorized: { _ in reported.add(Data()) }) { _, _ in (401, Data("{}".utf8)) }
        #expect(await flush(store, client) == .unauthenticated(sent: 0, remaining: 1))
        #expect(reported.first != nil)
    }
}

actor PlayedRecorder {
    private(set) var values: [Int64] = []
    func add(_ value: Int64) { values.append(value) }
}

final class PlayedBodies: @unchecked Sendable {
    private let lock = NSLock()
    private var bodies: [Data] = []
    func add(_ body: Data?) { lock.withLock { if let body { bodies.append(body) } } }
    var first: Data? { lock.withLock { bodies.first } }
}
