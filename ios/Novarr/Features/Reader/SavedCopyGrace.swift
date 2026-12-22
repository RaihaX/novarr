import Foundation

/// How long a chapter (or an audiobook) that is already saved on this device
/// waits for the server before the saved copy is shown.
///
/// With no network at all a request fails at once, but with a network and no
/// route to the server (Tailscale off, server down, weak signal) it hangs
/// until its timeout, up to 30 seconds. A saved chapter shouldn't make the
/// reader wait for that. Only used when there is a saved copy: without one
/// the full wait is the only way to show anything.
enum SavedCopyGrace {
    /// Seconds; the text and the manga reader share it.
    static let period: TimeInterval = 1.5
    /// For a downloaded audiobook: longer, as the server's answer also says
    /// where another device has listened to.
    static let audiobookPeriod: TimeInterval = 3

    /// Runs `request` against the grace period. Returns its answer if it came
    /// in time and nil if the period ended first (the request is cancelled).
    /// An error thrown in time is passed on, so a refused connection or a
    /// server error is handled as it is without a saved copy.
    /// `sleep` is the clock, so tests don't wait.
    static func answer<Value: Sendable>(
        within period: TimeInterval = Self.period,
        sleep: @escaping @Sendable (TimeInterval) async throws -> Void,
        _ request: @escaping @Sendable () async throws -> Value
    ) async throws -> Value? {
        try await withThrowingTaskGroup(of: Value?.self) { group in
            // The group waits for both tasks before returning, so the loser
            // has to be cancelled or it would hold up the winner.
            defer { group.cancelAll() }
            group.addTask { try await request() }
            group.addTask {
                try await sleep(period)
                return nil
            }
            return try await group.next() ?? nil
        }
    }
}
