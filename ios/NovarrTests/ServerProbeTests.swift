import Foundation
import Testing
@testable import Novarr

/// An unreachable server is asked again until it answers.
@Suite("Asking an unreachable server again")
@MainActor
struct ServerProbeTests {
    @MainActor
    private final class Server {
        var needed = true
        var asked = 0
        var running = 0
        var most = 0
        var answersAt = Int.max
        /// Requests wait here until released.
        var holds = false
        let waits = Locked<[TimeInterval]>([])

        func ask() async {
            asked += 1
            running += 1
            most = max(most, running)
            while holds { await Task.yield() }
            running -= 1
            if asked >= answersAt { needed = false }
        }

        /// A clock that is through every wait at once, or that never is.
        func probe(waiting: Bool = false) -> ServerProbe {
            let probe = ServerProbe(needed: { self.needed }, ask: { await self.ask() })
            let waits = waits
            probe.sleep = { seconds in
                waits.mutate { $0.append(seconds) }
                if waiting { try await Task.sleep(for: .seconds(3600)) }
            }
            return probe
        }
    }

    private func until(_ what: Comment, _ condition: () -> Bool) async throws {
        let deadline = ContinuousClock.now + .seconds(5)
        while !condition() {
            try #require(ContinuousClock.now < deadline, what)
            await Task.yield()
        }
    }

    /// Time for anything wrongly started to show.
    private func settle() async { for _ in 0..<200 { await Task.yield() } }

    @Test func theDelaysAre5Then10Then20ThenAlways30Seconds() {
        #expect((0...4).map(ProbeSchedule.delay) == [5, 10, 20, 30, 30])
        #expect(ProbeSchedule.delay(attempt: .max) == 30)
    }

    @Test func itAsksOnTheScheduleUntilTheServerAnswers() async throws {
        let server = Server()
        server.answersAt = 5
        server.probe().lost()
        try await until("the answer") { !server.needed }
        await settle()
        #expect(server.asked == 5)
        #expect(server.waits.value == [5, 10, 20, 30, 30])
    }

    @Test func aNetworkComingUpAsksAtOnceAndStartsTheScheduleOver() async throws {
        let server = Server()
        let probe = server.probe(waiting: true)
        probe.lost()
        try await until("the first wait") { server.waits.value == [5] }
        #expect(server.asked == 0)
        probe.now()
        try await until("the wait after it") { server.waits.value == [5, 5] }
        #expect(server.asked == 1)
        probe.stop()
    }

    @Test func nothingIsAskedWhenNotNeeded() async {
        let server = Server()
        server.needed = false
        let probe = server.probe()
        probe.now()
        probe.lost()
        await settle()
        #expect(server.asked == 0)
        #expect(server.waits.value.isEmpty)
    }

    @Test func stoppedItAsksNothingAndCanStartAgain() async throws {
        let server = Server()
        let probe = server.probe(waiting: true)
        probe.lost()
        try await until("the first wait") { server.waits.value == [5] }
        probe.stop()
        await settle()
        #expect(server.asked == 0)
        probe.lost()
        try await until("the wait after it") { server.waits.value == [5, 5] }
        probe.stop()
    }

    @Test func neverTwoAtOnce() async throws {
        let server = Server()
        server.holds = true
        server.answersAt = 2
        let probe = server.probe(waiting: true)
        probe.now()
        try await until("the first request") { server.asked == 1 }
        probe.now()
        probe.lost()
        await settle()
        #expect(server.asked == 1)
        server.holds = false
        try await until("the second request") { !server.needed }
        #expect(server.asked == 2)
        #expect(server.most == 1)
    }

    /// The app itself: marked unreachable, back when meta answers, nothing asked in the background.
    @Test func theAppFindsOutThatTheServerIsBack() async throws {
        let up = Locked(false)
        let asked = Locked(0)
        let app = SavedCopyRetryTests.makeApp { _, _ in
            asked.mutate { $0 += 1 }
            guard up.value else { throw URLError(.cannotConnectToHost) }
            return (200, Data(#"{"app":"novarr","api_version":1}"#.utf8))
        }
        app.serverProbe.sleep = { _ in try await Task.sleep(for: .seconds(3600)) }
        app.setActive(false)
        app.noteFailure(.unreachable("x"))
        await app.networkBecameAvailable()
        await settle()
        #expect(asked.value == 0)
        app.setActive(true)
        try await until("the failed try") { asked.value == 1 }
        #expect(!app.isReachable)
        let answers = app.serverAnswers
        up.mutate { $0 = true }
        await app.networkBecameAvailable()
        try await until("the answer") { app.isReachable }
        #expect(app.serverAnswers == answers + 1)
    }
}
