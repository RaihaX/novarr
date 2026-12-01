import Foundation
import Testing
@testable import Novarr

/// "Mark as unread" / "Mark as finished" on an audiobook: what is offered,
/// the record a mark writes, how it goes through the listening store with
/// the unsent records and the played-time ledger, Undo, and how the screens
/// show it before the server has it.
@Suite("Audiobook marks")
struct AudiobookMarkTests {
    func rec(_ id: Int, _ position: Int64, at: Int64, finished: Bool = false, speed: Double = 1) -> ListeningRecord {
        ListeningRecord(audiobookId: id, positionMs: position, speed: speed, finished: finished, recordedAt: at)
    }

    func store() -> ListeningStore { ListeningStore(fileURL: temporaryFile(ListeningStore.fileName)) }

    actor Sent {
        var records: [ListeningRecord] = []
        func add(_ record: ListeningRecord) { records.append(record) }
    }

    // What is offered

    @Test func unreadNeedsProgressAndFinishedNeedsNotFinished() {
        #expect(AudiobookMarks.offered(AudiobookState(positionMs: 0, finished: false)) == [.finished])
        #expect(AudiobookMarks.offered(AudiobookState(positionMs: 60_000, finished: false)) == [.unread, .finished])
        #expect(AudiobookMarks.offered(AudiobookState(positionMs: 0, finished: true)) == [.unread])
        #expect(AudiobookMarks.offered(AudiobookState(positionMs: 43_000_000, finished: true)) == [.unread])
        #expect(AudiobookMarks.offered(nil) == [.unread, .finished])
        #expect(AudiobookMark.unread.label == "Mark as unread")
        #expect(AudiobookMark.finished.label == "Mark as finished")
    }

    // The state a mark starts from

    @Test func theStateIsTheNewerOfThisDeviceAndTheServer() {
        let server = AudiobookProgress(positionMs: 60_000, finished: false, updatedAt: "2026-12-01T10:00:00Z", speed: 1.5)
        let serverAt = ListeningSync.parseInstant("2026-12-01T10:00:00Z")!
        // The server's is newer: its position and speed.
        let older = rec(1, 5_000, at: serverAt - 1_000, speed: 2)
        #expect(AudiobookMarks.state(local: older, server: server) == AudiobookState(positionMs: 60_000, finished: false, speed: 1.5))
        // This device's is newer (unsent): its own.
        let newer = rec(1, 90_000, at: serverAt + 1_000, speed: 2)
        #expect(AudiobookMarks.state(local: newer, server: server) == AudiobookState(positionMs: 90_000, finished: false, speed: 2))
        // Nothing anywhere: the start, at 1×; a server without a speed: 1×.
        #expect(AudiobookMarks.state(local: nil, server: nil) == AudiobookState(positionMs: 0, finished: false, speed: 1))
        #expect(AudiobookMarks.state(local: nil, server: AudiobookProgress(positionMs: 10, finished: true)).speed == 1)
    }

    // The record a mark writes

    @Test func unreadIsTheStartNotFinishedWithNoPlayedTime() {
        let state = AudiobookState(positionMs: 60_000, finished: false, speed: 1.25)
        let mark = AudiobookMarks.record(.unread, audiobookId: 7, from: state, now: 1_000)
        #expect(mark == ListeningRecord(audiobookId: 7, positionMs: 0, speed: 1.25, finished: false, recordedAt: 1_000, playedMs: 0))
    }

    @Test func finishedKeepsThePositionAndIsFinished() {
        let state = AudiobookState(positionMs: 60_000, finished: false, speed: 1.25)
        let mark = AudiobookMarks.record(.finished, audiobookId: 7, from: state, now: 1_000)
        #expect(mark == ListeningRecord(audiobookId: 7, positionMs: 60_000, speed: 1.25, finished: true, recordedAt: 1_000, playedMs: 0))
        // Never started: finished at 0. A speed that can't be used: 1.
        let fresh = AudiobookMarks.record(.finished, audiobookId: 7, from: AudiobookState(speed: .nan), now: 1_000)
        #expect(fresh.positionMs == 0 && fresh.finished && fresh.speed == 1)
    }

    @Test func theWireBodyIsTheContract() throws {
        let mark = AudiobookMarks.record(.unread, audiobookId: 7, from: AudiobookState(positionMs: 60_000, speed: 1.5), now: 1_000)
        let body = APIClient.audiobookProgressBody(positionMs: mark.positionMs, speed: mark.speed, finished: mark.finished,
                                                   recordedAt: ListeningSync.isoOf(mark.recordedAt), playedMs: mark.playedMs)
        let object = try #require(try JSONSerialization.jsonObject(with: body.encoded()) as? [String: Any])
        #expect((object["position_ms"] as? NSNumber)?.int64Value == 0)
        #expect(object["speed"] as? Double == 1.5)
        #expect(object["finished"] as? Bool == false)
        #expect((object["played_ms"] as? NSNumber)?.int64Value == 0)
    }

    @Test func aMarkIsRecordedAfterAnythingHeld() {
        #expect(AudiobookMarks.markTime(now: 5_000, latest: nil) == 5_000)
        #expect(AudiobookMarks.markTime(now: 5_000, latest: rec(1, 1, at: 4_000)) == 5_000)
        // A record from a clock that ran ahead (or the same millisecond): the mark goes just after it.
        #expect(AudiobookMarks.markTime(now: 5_000, latest: rec(1, 1, at: 5_000)) == 5_001)
        #expect(AudiobookMarks.markTime(now: 5_000, latest: rec(1, 1, at: 9_000)) == 9_001)
    }

    // Through the store

    @Test func aMarkReplacesTheUnsentRecordAndAnOlderOneNeverWins() async {
        let store = store()
        await store.record(rec(1, 60_000, at: 1_000))
        let mark = AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(positionMs: 60_000), now: 2_000)
        let stored = await store.recordMark(mark)
        #expect(stored.positionMs == 0 && !stored.finished && stored.recordedAt == 2_000)
        #expect(await store.pending() == [stored])
        // The old position, recorded before the mark and arriving late (the player's last save): refused.
        #expect(await store.record(rec(1, 61_000, at: 1_500)) == false)
        #expect(await store.latest(1) == stored)
        // Another audiobook's unsent record is untouched.
        await store.record(rec(2, 5_000, at: 1_200))
        #expect(await store.pending().map(\.audiobookId) == [2, 1])
    }

    @Test func aMarkWinsOverARecordFromAClockThatRanAhead() async {
        let store = store()
        await store.record(rec(1, 60_000, at: 9_000))
        let stored = await store.recordMark(AudiobookMarks.record(.finished, audiobookId: 1,
                                                                  from: AudiobookState(positionMs: 60_000), now: 2_000))
        #expect(stored.recordedAt == 9_001 && stored.finished && stored.positionMs == 60_000)
        #expect(await store.pending() == [stored])
    }

    @Test func aMarkAddsNoPlayedTimeAndLosesNone() async {
        let store = store()
        // Everything sent: the mark carries 0.
        let clean = await store.recordMark(AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(), now: 1_000))
        #expect(clean.playedMs == 0)
        #expect(await store.unacknowledgedPlayed(1) == 0)

        // Listened offline: 90 s owed on an unsent record. The mark replaces the record, invents
        // nothing, and the time really played is still owed (sent with it, credited as usual).
        await store.record(rec(2, 90_000, at: 1_000), played: 90_000)
        let mark = await store.recordMark(AudiobookMarks.record(.unread, audiobookId: 2,
                                                                from: AudiobookState(positionMs: 90_000), now: 2_000))
        #expect(mark.playedMs == 90_000)
        #expect(await store.unacknowledgedPlayed(2) == 90_000)
        // The player's last unrecorded stretch is handed over with the mark: owed, not lost.
        let more = await store.recordMark(AudiobookMarks.record(.finished, audiobookId: 2, from: AudiobookState(), now: 3_000),
                                          played: 5_000)
        #expect(more.playedMs == 95_000)

        // Sent and acknowledged: nothing owed any more.
        let sent = Sent()
        _ = await store.flush { await sent.add($0) }
        #expect(await sent.records.filter { $0.audiobookId == 2 }.map(\.finished) == [true])
        #expect(await store.unacknowledgedPlayed(2) == 0)
    }

    @Test func offlineTheMarkWaitsAndIsSentLater() async {
        let store = store()
        await store.record(rec(1, 60_000, at: 1_000))
        let mark = await store.recordMark(AudiobookMarks.record(.unread, audiobookId: 1,
                                                                from: AudiobookState(positionMs: 60_000), now: 2_000))
        let offline = await store.flush { _ in throw URLError(.notConnectedToInternet) }
        #expect(offline == .stalled(sent: 0, remaining: 1))
        #expect(await store.pending() == [mark])
        let sent = Sent()
        _ = await store.flush { await sent.add($0) }
        #expect(await sent.records == [mark])
        #expect(await store.pendingCount() == 0)
    }

    @Test func undoPutsThePreviousStateBackAndWins() async {
        let store = store()
        let previous = AudiobookState(positionMs: 60_000, finished: false, speed: 1.5)
        let mark = await store.recordMark(AudiobookMarks.record(.unread, audiobookId: 1, from: previous, now: 2_000))
        // Undo in the same millisecond: still after the mark.
        let undo = await store.recordMark(AudiobookMarks.restore(previous, audiobookId: 1, now: 2_000))
        #expect(undo.recordedAt > mark.recordedAt)
        #expect(undo.positionMs == 60_000 && !undo.finished && undo.speed == 1.5 && undo.playedMs == 0)
        #expect(await store.pending() == [undo])
        // Undo of a finished mark on a finished book: finished again.
        let wasFinished = AudiobookMarks.restore(AudiobookState(positionMs: 43_000_000, finished: true), audiobookId: 1, now: 3_000)
        #expect(wasFinished.finished && wasFinished.positionMs == 43_000_000)
    }

    // On the screens, before the server has it

    func book(_ id: Int, _ position: Int64, finished: Bool = false, updatedAt: String? = "2026-12-01T10:00:00Z") -> AudiobookSummary {
        AudiobookSummary(id: id, title: "Book \(id)", durationMs: 43_260_000,
                         progress: AudiobookProgress(positionMs: position, finished: finished, updatedAt: updatedAt, speed: 1))
    }

    var serverAt: Int64 { ListeningSync.parseInstant("2026-12-01T10:00:00Z")! }

    @MainActor @Test func aMarkLeavesContinueListeningAtOnce() {
        var overlay = AudiobookMarkOverlay()
        let list = [book(1, 60_000), book(2, 120_000)]
        #expect(overlay.continuing(list) == list)
        overlay.set(AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(positionMs: 60_000), now: serverAt + 5_000))
        #expect(overlay.continuing(list).map(\.id) == [2])
        // The full list shows it with no progress.
        let shown = overlay.applied(list)
        #expect(shown[0].started == false && shown[0].fraction == 0)
        #expect(shown[1] == list[1])
        // Finished: gone from Continue listening, finished in the list.
        overlay.set(AudiobookMarks.record(.finished, audiobookId: 2, from: AudiobookState(positionMs: 120_000), now: serverAt + 6_000))
        #expect(overlay.continuing(list).isEmpty)
        #expect(overlay.applied(list)[1].progress?.finished == true)
        #expect(AudiobookTile.caption(overlay.applied(list)[1]) == "FINISHED")
    }

    @Test func undoBringsItBack() {
        var overlay = AudiobookMarkOverlay()
        let list = [book(1, 60_000)]
        let previous = AudiobookState(positionMs: 60_000, finished: false, speed: 1)
        overlay.set(AudiobookMarks.record(.unread, audiobookId: 1, from: previous, now: serverAt + 5_000))
        #expect(overlay.continuing(list).isEmpty)
        overlay.set(AudiobookMarks.restore(previous, audiobookId: 1, now: serverAt + 6_000))
        #expect(overlay.continuing(list).map(\.id) == [1])
        #expect(overlay.continuing(list)[0].progress?.positionMs == 60_000)
        // An older record never replaces the newer one held.
        overlay.set(AudiobookMarks.record(.unread, audiobookId: 1, from: previous, now: serverAt + 1_000))
        #expect(overlay.continuing(list).map(\.id) == [1])
    }

    @Test func newerServerProgressWinsOverAnOldMark() {
        var overlay = AudiobookMarkOverlay()
        // Marked unread, then listened on another device later: the server's newer progress shows.
        overlay.set(AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(positionMs: 60_000), now: serverAt - 60_000))
        let list = [book(1, 300_000)]
        #expect(overlay.continuing(list) == list)
        // The server has the mark itself (the same time): no difference either way.
        var same = AudiobookMarkOverlay()
        same.set(AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(), now: serverAt))
        #expect(same.continuing([book(1, 0)]).isEmpty)
    }

    @Test func listeningNowDropsTheMarkedOnes() {
        var overlay = AudiobookMarkOverlay()
        let items = [
            StatsListeningNow(audiobookId: 1, title: "Sarah", positionMs: 60_000, durationMs: 43_260_000, percent: 0,
                              updatedAt: "2026-12-01T10:00:00Z"),
            StatsListeningNow(audiobookId: 2, title: "Other", positionMs: 600_000, durationMs: 1_200_000, percent: 50,
                              updatedAt: "2026-12-01T10:00:00Z"),
        ]
        #expect(overlay.listeningNow(items) == items)
        overlay.set(AudiobookMarks.record(.unread, audiobookId: 1, from: AudiobookState(positionMs: 60_000), now: serverAt + 1_000))
        #expect(overlay.listeningNow(items).map(\.audiobookId) == [2])
        overlay.set(AudiobookMarks.record(.finished, audiobookId: 2, from: AudiobookState(positionMs: 600_000), now: serverAt + 1_000))
        #expect(overlay.listeningNow(items).isEmpty)
        // Undo of the second: back, where it was.
        overlay.set(AudiobookMarks.restore(AudiobookState(positionMs: 900_000), audiobookId: 2, now: serverAt + 2_000))
        let back = overlay.listeningNow(items)
        #expect(back.map(\.audiobookId) == [2])
        #expect(back.first?.positionMs == 900_000 && back.first?.percent == 75)
    }
}
