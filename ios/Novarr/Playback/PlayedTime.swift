import Foundation

/// How long the audio really played, sent with each progress write as
/// `played_ms` so the server counts listening in full even when many minutes
/// arrive in one write (offline, or a rewind listened to again). Pure: the
/// model samples the player, the store keeps the ledger.
///
/// Measuring: the playback model takes a `Sample` (monotonic clock, whole-book
/// position, playing or not) on every tick (twice a second while playing) and
/// at every pause, seek, stop and book change. The time between two samples
/// counts only when the first one was playing, and never more than the
/// position moved in that time (at the slower of the two speeds) plus a
/// second of tolerance. So a normal tick counts the clock; a long gap (ticks
/// held back, or the app suspended while audio played) counts what the
/// position shows was heard; paused, stalled or a seek (the baseline is reset
/// at the target) counts nothing. It is clock time, not book time: an hour at
/// 1.8× is an hour.
enum PlayedTime {
    /// The most one write may carry (24 h), as the server accepts.
    static let maxSendMs: Int64 = 86_400_000
    /// Allowed between the clock and the position (they are not read at the same instant).
    static let toleranceMs: Int64 = 1_000

    struct Sample: Equatable, Sendable {
        var audiobookId: Int
        /// `SleepTimer.monotonicNow()`.
        var clockMs: Int64
        /// Whole-book position.
        var positionMs: Int64
        var playing: Bool
        var speed: Double
    }

    /// Milliseconds played between `previous` and `current` (0 without a
    /// previous sample of the same audiobook that was playing).
    static func credit(from previous: Sample?, to current: Sample) -> Int64 {
        guard let previous, previous.audiobookId == current.audiobookId, previous.playing else { return 0 }
        let elapsed = current.clockMs - previous.clockMs
        guard elapsed > 0 else { return 0 }
        let speed = [previous.speed, current.speed].filter { $0.isFinite && $0 > 0 }.min() ?? 1
        let advanced = current.positionMs - previous.positionMs
        let heard = advanced > 0 ? Int64((Double(advanced) / max(speed, ListeningPrefs.minSpeed)).rounded()) : 0
        return min(elapsed, heard + toleranceMs)
    }

    /// What a write carries on the wire: 0...24 h.
    static func sendable(_ ms: Int64) -> Int64 { min(max(ms, 0), maxSendMs) }
}

/// Played time not yet acknowledged by the server, per audiobook. Grows with
/// listening, shrinks only by what an acknowledged write carried, never below
/// zero. Kept in the listening store's file (per session), so it survives the
/// app being killed while offline.
struct PlayedLedger: Codable, Equatable, Sendable {
    /// Keyed by the audiobook id as text (a JSON object).
    private(set) var totals: [String: Int64] = [:]

    init() {}

    init(from decoder: Decoder) throws {
        let raw = (try? decoder.singleValueContainer().decode([String: Int64].self)) ?? [:]
        totals = raw.filter { $0.value > 0 && Int($0.key) != nil }
    }

    func encode(to encoder: Encoder) throws {
        var c = encoder.singleValueContainer()
        try c.encode(totals)
    }

    func unacknowledged(_ audiobookId: Int) -> Int64 { totals[String(audiobookId)] ?? 0 }

    mutating func add(_ ms: Int64, to audiobookId: Int) {
        guard ms > 0 else { return }
        let current = unacknowledged(audiobookId)
        totals[String(audiobookId)] = current > Int64.max - ms ? Int64.max : current + ms
    }

    /// An acknowledged write carried `sentMs`: only that comes off (time played meanwhile stays).
    mutating func acknowledge(_ sentMs: Int64, for audiobookId: Int) {
        let left = unacknowledged(audiobookId) - max(sentMs, 0)
        totals[String(audiobookId)] = left > 0 ? left : nil
    }
}
