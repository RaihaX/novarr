import Foundation
import os

/// This device's listening state for one session (server and user), in one
/// small JSON file: the latest position per audiobook (sent or not), which of
/// them still have to be sent, and the audiobook last played (restored at the
/// next launch). Mirrors android store/ListeningStore.kt.
///
/// Progress is absolute (a whole-book position), so only an audiobook's
/// newest position matters: a new one replaces an older unsent one, and an
/// older one never replaces a newer one (last write wins by recorded time).
actor ListeningStore {
    struct Entry: Codable, Sendable, Equatable {
        var record: ListeningRecord
        var pending: Bool
        /// When something other than Novarr (a proxy, a captive portal) first
        /// refused this record; see `QueuedReplyRule`. Files from before it decode it as nil.
        var foreignSince: Date? = nil
        /// On how many flushes that has happened; nil with a `foreignSince` means once.
        var foreignCount: Int? = nil
    }

    struct Snapshot: Codable, Sendable, Equatable {
        var entries: [Entry] = []
        var lastAudiobookId: Int?
        /// Played time the server hasn't acknowledged yet (`PlayedTime`).
        var played = PlayedLedger()

        enum CodingKeys: String, CodingKey { case entries, lastAudiobookId, played }

        init() {}

        /// A file from an earlier version has no `played`: nothing owed.
        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: CodingKeys.self)
            entries = try c.decodeIfPresent([Entry].self, forKey: .entries) ?? []
            lastAudiobookId = try c.decodeIfPresent(Int.self, forKey: .lastAudiobookId)
            played = (try? c.decodeIfPresent(PlayedLedger.self, forKey: .played)) ?? PlayedLedger()
        }
    }

    enum FlushOutcome: Sendable, Equatable {
        case drained(sent: Int, dropped: Int)
        case stalled(sent: Int, remaining: Int)
        /// Everything that could go out did; the rest was refused by something
        /// other than Novarr, which says nothing about reaching the server.
        case held(sent: Int, dropped: Int, remaining: Int)
        /// The request was called off here, not failed; the rest stays pending.
        case interrupted(sent: Int, remaining: Int)
        case unauthenticated(sent: Int, remaining: Int)
        case busy
    }

    static let fileName = "listening.json"

    let fileURL: URL
    private var state: Snapshot
    private let now: @Sendable () -> Date
    private var flushing = false
    private let log = Logger(subsystem: "au.com.atomicinsights.novarr", category: "Listening")

    init(fileURL: URL, now: @escaping @Sendable () -> Date = { Date() }) {
        self.fileURL = fileURL
        self.now = now
        let data = try? Data(contentsOf: fileURL)
        let stored = data.flatMap { try? JSONDecoder().decode(Snapshot.self, from: $0) }
        state = stored ?? Snapshot()
        if data != nil, stored == nil { CorruptFile.setAside(fileURL, now: now()) }
    }

    /// Records a position to send, adding `playedMs` of real playback to what
    /// the server is owed for that audiobook; the record carries the whole
    /// amount owed (so a newer record replacing an unsent one loses nothing).
    /// False when a newer one was already recorded (it is kept; the played
    /// time is still added and goes with the next record).
    @discardableResult
    func record(_ record: ListeningRecord, played playedMs: Int64 = 0) -> Bool {
        state.played.add(playedMs, to: record.audiobookId)
        var record = record
        record.playedMs = state.played.unacknowledged(record.audiobookId)
        let current = state.entries.first { $0.record.audiobookId == record.audiobookId }
        guard ListeningSync.supersedes(record, current?.record) else {
            if playedMs > 0 { persist() }
            return false
        }
        state.entries.removeAll { $0.record.audiobookId == record.audiobookId }
        state.entries.append(Entry(record: record, pending: true))
        persist()
        return true
    }

    /// Adds played time to what the server is owed without recording a
    /// position (it hasn't changed, or may not be recorded yet): it goes with the next one.
    func addPlayed(_ playedMs: Int64, to audiobookId: Int) {
        guard playedMs > 0 else { return }
        state.played.add(playedMs, to: audiobookId)
        persist()
    }

    /// Records a mark (`AudiobookMarks`: unread, finished, or Undo putting the
    /// state back) as the audiobook's position: it replaces any unsent record
    /// of that audiobook, and its time is moved past the one held (a clock set
    /// back) so nothing older can win over it. `playedMs` is real playback
    /// measured up to the mark (the player's, when it is the loaded one): it
    /// joins what is owed as with any record. The mark adds none of its own,
    /// so it carries only time already owed (none when everything was sent).
    /// Returns the record as stored.
    @discardableResult
    func recordMark(_ mark: ListeningRecord, played playedMs: Int64 = 0) -> ListeningRecord {
        var mark = mark
        mark.recordedAt = AudiobookMarks.markTime(now: mark.recordedAt, latest: latest(mark.audiobookId))
        record(mark, played: playedMs)
        return latest(mark.audiobookId) ?? mark
    }

    /// Played time not yet acknowledged for `audiobookId`.
    func unacknowledgedPlayed(_ audiobookId: Int) -> Int64 { state.played.unacknowledged(audiobookId) }

    /// This device's latest position for `audiobookId` (sent or not).
    func latest(_ audiobookId: Int) -> ListeningRecord? {
        state.entries.first { $0.record.audiobookId == audiobookId }?.record
    }

    /// Positions still to be sent, oldest first.
    func pending() -> [ListeningRecord] {
        state.entries.filter(\.pending).map(\.record).sorted { $0.recordedAt < $1.recordedAt }
    }

    func pendingCount() -> Int { state.entries.count(where: \.pending) }

    func lastAudiobookId() -> Int? { state.lastAudiobookId }

    func setLastAudiobookId(_ id: Int?) {
        guard state.lastAudiobookId != id else { return }
        state.lastAudiobookId = id
        persist()
    }

    /// Sends every pending position, oldest first, reading what is pending
    /// again after each: one recorded meanwhile goes out too (only the one
    /// sent is marked done). Stops at a retryable failure or a 401, keeping
    /// the rest; a position the server refuses outright (a deleted audiobook)
    /// is dropped. An answer that isn't Novarr's (thrown as a `QueuedReply`)
    /// proves nothing, so the position waits; when it is a refusal the other
    /// audiobooks' still go, and it is given up in the end (`QueuedReplyRule`).
    func flush(_ send: @Sendable (ListeningRecord) async throws -> Void) async -> FlushOutcome {
        guard !flushing else { return .busy }
        flushing = true
        defer { flushing = false }
        var sent = 0
        var dropped = 0
        // Only an audiobook's newest position is kept, so one refused here
        // never has another of the same audiobook waiting behind it.
        var refused: Set<ListeningRecord> = []
        while let record = pending().first(where: { !refused.contains($0) }) {
            do {
                try await send(record)
                acknowledged(record)
                sent += 1
            } catch let reply as QueuedReply {
                let index = state.entries.firstIndex { $0.record == record }
                switch QueuedReplyRule.decide(status: reply.status, contentType: reply.contentType,
                                              foreignSince: index.flatMap { state.entries[$0].foreignSince },
                                              foreignCount: index.flatMap { state.entries[$0].foreignCount }, now: now()) {
                case .delivered:
                    acknowledged(record)
                    sent += 1
                case .retryLater:
                    return .stalled(sent: sent, remaining: pendingCount())
                case .hold(let foreignSince, let foreignCount):
                    // A newer record may have replaced it while it was on the wire.
                    if let index {
                        state.entries[index].foreignSince = foreignSince
                        state.entries[index].foreignCount = foreignCount
                        persist()
                    }
                    refused.insert(record)
                case .drop:
                    log.error("Dropping a listening position refused with \(reply.status, privacy: .public) (\(reply.contentType ?? "no type", privacy: .public)): \(reply.message ?? "", privacy: .public)")
                    dropped += 1
                    markSent(record)
                }
            } catch {
                let apiError = APIError.from(error)
                if apiError == .cancelled { return .interrupted(sent: sent, remaining: pendingCount()) }
                if apiError.isUnauthenticated { return .unauthenticated(sent: sent, remaining: pendingCount()) }
                if apiError.isRetryable { return .stalled(sent: sent, remaining: pendingCount()) }
                log.error("Dropping a listening position the server refused: \(String(describing: apiError), privacy: .public)")
                dropped += 1
                markSent(record)
            }
        }
        let remaining = pendingCount()
        return remaining == 0 ? .drained(sent: sent, dropped: dropped)
            : .held(sent: sent, dropped: dropped, remaining: remaining)
    }

    private func markSent(_ record: ListeningRecord, persisting: Bool = true) {
        for i in state.entries.indices where state.entries[i].record == record {
            state.entries[i].pending = false
        }
        if persisting { persist() }
    }

    /// The server answered (2xx, stale or not): the record is done and the
    /// played time it carried (as sent, at most 24 h) is no longer owed. A
    /// newer record of the same audiobook, recorded while this one was on the
    /// wire, carried that time too: it comes off that one as well, so it is
    /// never sent twice. Time played since stays owed.
    private func acknowledged(_ record: ListeningRecord) {
        markSent(record, persisting: false)
        let sentMs = PlayedTime.sendable(record.playedMs)
        if sentMs > 0 {
            state.played.acknowledge(sentMs, for: record.audiobookId)
            for i in state.entries.indices
            where state.entries[i].pending && state.entries[i].record.audiobookId == record.audiobookId {
                state.entries[i].record.playedMs = max(state.entries[i].record.playedMs - sentMs, 0)
            }
        }
        persist()
    }

    private func persist() {
        do {
            try FileManager.default.createDirectory(at: fileURL.deletingLastPathComponent(), withIntermediateDirectories: true)
            try JSONEncoder().encode(state).write(to: fileURL, options: .atomic)
        } catch {
            log.error("Could not save listening state: \(error.localizedDescription, privacy: .public)")
        }
    }
}
