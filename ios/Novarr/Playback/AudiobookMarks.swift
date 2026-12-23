import Foundation

/// "Mark as unread" / "Mark as finished" for an audiobook's listening progress.
enum AudiobookMark: String, Sendable, Equatable, CaseIterable {
    /// Forget where the reader was: position 0, not finished (no longer in progress).
    case unread
    /// Listened to: finished, at the position it was at.
    case finished

    /// The menu item.
    var label: String {
        switch self {
        case .unread: "Mark as unread"
        case .finished: "Mark as finished"
        }
    }

    var systemImage: String {
        switch self {
        case .unread: "circle.dashed"
        case .finished: "checkmark.circle"
        }
    }

    /// The toast once done.
    var doneMessage: String {
        switch self {
        case .unread: "Marked as unread"
        case .finished: "Marked as finished"
        }
    }

    /// The same for several audiobooks.
    func doneMessage(count: Int) -> String {
        count == 1 ? doneMessage : "Marked \(count) audiobooks as \(rawValue)"
    }
}

/// Where an audiobook stands on this device: what a mark starts from (and what Undo puts back).
struct AudiobookState: Equatable, Sendable {
    var positionMs: Int64
    var finished: Bool
    var speed: Double

    init(positionMs: Int64 = 0, finished: Bool = false, speed: Double = 1) {
        self.positionMs = positionMs
        self.finished = finished
        self.speed = speed
    }
}

/// The rules for marking an audiobook, pure. A mark is an ordinary listening
/// record (`ListeningStore`, `ListeningSync`): kept on this device, sent with
/// the other positions (offline too), last write wins by recorded time. It
/// adds no played time of its own (`PlayedTime`).
enum AudiobookMarks {
    /// What the menus offer: "Mark as unread" with any progress or when
    /// finished, "Mark as finished" when not finished. Unknown: both.
    static func offered(_ state: AudiobookState?) -> [AudiobookMark] {
        guard let state else { return [.unread, .finished] }
        var out: [AudiobookMark] = []
        if state.positionMs > 0 || state.finished { out.append(.unread) }
        if !state.finished { out.append(.finished) }
        return out
    }

    /// This device's view of an audiobook: the newer of its own latest record
    /// and the server's progress (`ListeningSync.resolve`), with the speed of
    /// whichever it came from (else 1).
    static func state(local: ListeningRecord?, server: AudiobookProgress?) -> AudiobookState {
        let resolved = ListeningSync.resolve(local, server)
        let speed = resolved.fromLocal ? local?.speed : server?.speed
        return AudiobookState(positionMs: max(resolved.positionMs, 0), finished: resolved.finished, speed: validSpeed(speed))
    }

    /// The record a mark writes (`recordedAt` is `now`; the store moves it
    /// past anything it already holds). Unread: position 0, not finished.
    /// Finished: the position as it is, finished. Never any played time.
    static func record(_ mark: AudiobookMark, audiobookId: Int, from state: AudiobookState, now: Int64) -> ListeningRecord {
        switch mark {
        case .unread:
            return ListeningRecord(audiobookId: audiobookId, positionMs: 0, speed: validSpeed(state.speed),
                                   finished: false, recordedAt: now, playedMs: 0)
        case .finished:
            return ListeningRecord(audiobookId: audiobookId, positionMs: max(state.positionMs, 0),
                                   speed: validSpeed(state.speed), finished: true, recordedAt: now, playedMs: 0)
        }
    }

    /// Undo: a new record putting `previous` back (newer than the mark, so it wins everywhere).
    static func restore(_ previous: AudiobookState, audiobookId: Int, now: Int64) -> ListeningRecord {
        ListeningRecord(audiobookId: audiobookId, positionMs: max(previous.positionMs, 0), speed: validSpeed(previous.speed),
                        finished: previous.finished, recordedAt: now, playedMs: 0)
    }

    /// When a mark is recorded: now, or just after the record already held
    /// if that one is later (a clock set back), so an older record can never win over it.
    static func markTime(now: Int64, latest: ListeningRecord?) -> Int64 {
        guard let latest, latest.recordedAt >= now else { return now }
        return latest.recordedAt + 1
    }

    static func validSpeed(_ speed: Double?) -> Double {
        guard let speed, speed.isFinite, speed > 0 else { return 1 }
        return speed
    }
}

/// The audiobooks marked on this device this session, as their latest local
/// record: laid over what the screens got from the server so a mark shows
/// everywhere at once, without waiting for the network. A record counts only
/// while it is newer than the server's progress (`ListeningSync.resolve`),
/// so it stops mattering once the server has it or something newer.
struct AudiobookMarkOverlay: Equatable, Sendable {
    private(set) var records: [Int: ListeningRecord] = [:]

    var isEmpty: Bool { records.isEmpty }

    func contains(_ audiobookId: Int) -> Bool { records[audiobookId] != nil }

    /// Keeps `record` as the audiobook's latest (an older one never replaces a newer one).
    mutating func set(_ record: ListeningRecord) {
        guard ListeningSync.supersedes(record, records[record.audiobookId]) else { return }
        records[record.audiobookId] = record
    }

    mutating func removeAll() { records = [:] }

    /// The local record when it is newer than the server's `progress` (nil: the server's stands).
    func newer(_ audiobookId: Int, than progress: AudiobookProgress?) -> ListeningRecord? {
        guard let record = records[audiobookId] else { return nil }
        return ListeningSync.resolve(record, progress).fromLocal ? record : nil
    }

    /// The progress to show for an audiobook.
    func progress(_ audiobookId: Int, server: AudiobookProgress?) -> AudiobookProgress? {
        guard let record = newer(audiobookId, than: server) else { return server }
        return AudiobookProgress(positionMs: record.positionMs, finished: record.finished,
                                 updatedAt: ListeningSync.isoOf(record.recordedAt), speed: record.speed)
    }

    func applied(_ item: AudiobookSummary) -> AudiobookSummary {
        guard records[item.id] != nil else { return item }
        var item = item
        item.progress = progress(item.id, server: item.progress)
        return item
    }

    func applied(_ items: [AudiobookSummary]) -> [AudiobookSummary] {
        isEmpty ? items : items.map(applied)
    }

    /// Continue listening: applied, and only those started and not finished.
    func continuing(_ items: [AudiobookSummary]) -> [AudiobookSummary] {
        isEmpty ? items : applied(items).filter { $0.started && $0.progress?.finished != true }
    }

    /// Stats' Listening now: an audiobook marked unread or finished leaves it;
    /// one put back in progress (Undo) shows where it now is.
    func listeningNow(_ items: [StatsListeningNow]) -> [StatsListeningNow] {
        guard !isEmpty else { return items }
        return items.compactMap { item in
            let server = AudiobookProgress(positionMs: item.positionMs, finished: false, updatedAt: item.updatedAt, speed: item.speed)
            guard let record = newer(item.audiobookId, than: server) else { return item }
            guard record.positionMs > 0, !record.finished else { return nil }
            var item = item
            item.positionMs = record.positionMs
            item.speed = AudiobookMarks.validSpeed(record.speed)
            item.updatedAt = ListeningSync.isoOf(record.recordedAt)
            if item.durationMs > 0 {
                item.percent = Int(min(max(record.positionMs * 100 / item.durationMs, 0), 99))
            }
            return item
        }
    }
}

/// A mark just made, for its toast ("Marked as unread · Undo").
struct MarkNotice: Identifiable, Equatable, Sendable {
    let id = UUID()
    var audiobookId: Int
    var mark: AudiobookMark
    /// What Undo puts back.
    var previous: AudiobookState
    /// The rest, when several audiobooks were marked at once.
    var others: [MarkNotice] = []

    var message: String { others.isEmpty ? mark.doneMessage : mark.doneMessage(count: others.count + 1) }

    /// One notice for several marks (nil for none).
    static func together(_ notices: [MarkNotice]) -> MarkNotice? {
        guard var first = notices.first else { return nil }
        first.others = Array(notices.dropFirst())
        return first
    }
}
