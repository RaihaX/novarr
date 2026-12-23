import Foundation

/// How often a server that can't be reached is asked again: after 5, 10 and
/// 20 seconds, then every 30.
enum ProbeSchedule {
    /// The wait before scheduled try number `attempt` (0 for the first).
    static func delay(attempt: Int) -> TimeInterval {
        let first: TimeInterval = 5, longest: TimeInterval = 30
        guard attempt > 0 else { return first }
        return min(longest, first * pow(2, Double(min(attempt, 8))))
    }
}

/// Finds out that the server is back when nothing else asks it anything:
/// `ask`s on the `ProbeSchedule` while `needed` (the server is marked
/// unreachable and the app is in the foreground). Only one `ask` runs at a time.
/// Mirrors android domain/ServerProbe.kt.
@MainActor
final class ServerProbe {
    /// The clock, so tests don't wait.
    var sleep: @Sendable (TimeInterval) async throws -> Void = { seconds in
        try await Task.sleep(for: .seconds(seconds))
    }

    private let needed: @MainActor () -> Bool
    private let ask: @MainActor () async -> Void
    private var task: Task<Void, Never>?
    private var asking = false

    init(needed: @escaping @MainActor () -> Bool, ask: @escaping @MainActor () async -> Void) {
        self.needed = needed
        self.ask = ask
    }

    /// The server became unreachable: asked again on the schedule (one already running carries on).
    func lost() {
        if task == nil { start(atOnce: false) }
    }

    /// A network came up, or the app is in the foreground again: asked at
    /// once, and the schedule starts over. A request still waiting on the
    /// network that went away is given up.
    func now() { start(atOnce: true) }

    /// The server answered, or the app left the foreground. A request under
    /// way finishes; nothing follows it.
    func stop() {
        guard !asking else { return }
        task?.cancel()
        task = nil
    }

    private func start(atOnce: Bool) {
        guard needed() else { return }
        let previous = task
        previous?.cancel()
        task = Task {
            await previous?.value // never two at once
            await run(atOnce: atOnce)
            // Cancelled: stopped, or another took its place.
            if !Task.isCancelled { task = nil }
        }
    }

    private func run(atOnce: Bool) async {
        var attempt = 0
        var waits = !atOnce
        while !Task.isCancelled, needed() {
            if waits {
                do { try await sleep(ProbeSchedule.delay(attempt: attempt)) } catch { return }
                attempt += 1
                guard !Task.isCancelled, needed() else { return }
            }
            waits = true
            asking = true
            await ask()
            asking = false
        }
    }
}
