import Foundation

/// A streamed audiobook that stopped because the connection did: whether and
/// when it plays on by itself. It does at the same place once the network is
/// back, within `window` of the drop; after that it stays paused.
struct StreamRecovery: Equatable, Sendable {
    /// How long after the drop it may still start by itself.
    static let window: Duration = .seconds(120)
    /// Connected, but the server didn't answer: how long until the next try.
    static let retryEvery: Duration = .seconds(15)
    /// Playing this far past the place it stopped, it has recovered.
    static let recoveredMs: Int64 = 1_000

    let since: ContinuousClock.Instant
    /// Where it stopped (or was moved to since).
    var positionMs: Int64
    /// The last failure, which the next try counts from.
    private(set) var failedAt: ContinuousClock.Instant
    /// There was no network at some point since the last failure.
    private var wasOffline = false

    init(at now: ContinuousClock.Instant, positionMs: Int64) {
        since = now
        failedAt = now
        self.positionMs = positionMs
    }

    enum Step: Equatable { case wait, retry, giveUp }

    mutating func step(now: ContinuousClock.Instant, connected: Bool) -> Step {
        if isOver(now) { return .giveUp }
        guard connected else {
            wasOffline = true
            return .wait
        }
        return wasOffline || failedAt.duration(to: now) >= Self.retryEvery ? .retry : .wait
    }

    /// Too late to start by itself (also after the app was suspended meanwhile).
    func isOver(_ now: ContinuousClock.Instant) -> Bool { since.duration(to: now) >= Self.window }

    /// A try failed too: the window stays the one of the first drop.
    mutating func failedAgain(at now: ContinuousClock.Instant) {
        failedAt = now
        wasOffline = false
    }

    /// Really playing again, so another drop gets a window of its own.
    func hasRecovered(positionMs: Int64) -> Bool { abs(positionMs - self.positionMs) > Self.recoveredMs }

    /// What a part that couldn't play leads to.
    enum Failure: Equatable {
        /// Paused by then: nothing starts and nothing is said; the next play prepares it afresh.
        case stayPaused
        /// Fresh addresses for the parts, and on from here.
        case reload
        /// Wait for the connection.
        case recover
        /// Paused, with the message.
        case giveUp
    }

    static func onFailure(wantsPlay: Bool, local: Bool, network: Bool, reloadedLately: Bool) -> Failure {
        if !wantsPlay { return .stayPaused }
        if local { return .giveUp }
        if network { return .recover }
        return reloadedLately ? .giveUp : .reload
    }
}
