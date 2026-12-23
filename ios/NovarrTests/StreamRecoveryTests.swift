import Foundation
import Testing
@testable import Novarr

@Suite("A stream that stopped with the connection")
struct StreamRecoveryTests {
    private let start = ContinuousClock.now

    @Test func itTriesAgainAsSoonAsTheNetworkIsBack() {
        var recovery = StreamRecovery(at: start, positionMs: 5_000)
        #expect(recovery.step(now: start + .seconds(1), connected: false) == .wait)
        #expect(recovery.step(now: start + .seconds(119), connected: false) == .wait)
        #expect(recovery.step(now: start + .seconds(119), connected: true) == .retry)
    }

    @Test func connectedAllAlongItTriesEveryFifteenSeconds() {
        var recovery = StreamRecovery(at: start, positionMs: 5_000)
        #expect(recovery.step(now: start + .seconds(14), connected: true) == .wait)
        #expect(recovery.step(now: start + .seconds(15), connected: true) == .retry)
        recovery.failedAgain(at: start + .seconds(16))
        #expect(recovery.step(now: start + .seconds(30), connected: true) == .wait)
        #expect(recovery.step(now: start + .seconds(31), connected: true) == .retry)
    }

    @Test func theWindowIsTheFirstDrops() {
        var recovery = StreamRecovery(at: start, positionMs: 5_000)
        recovery.failedAgain(at: start + .seconds(110))
        #expect(recovery.step(now: start + .seconds(120), connected: true) == .giveUp)
        #expect(recovery.step(now: start + .seconds(3_600), connected: false) == .giveUp)
    }

    @Test func itHasRecoveredOnceItPlayedOn() {
        let recovery = StreamRecovery(at: start, positionMs: 5_000)
        #expect(!recovery.hasRecovered(positionMs: 5_900))
        #expect(recovery.hasRecovered(positionMs: 6_100))
    }

    @Test func whatAFailureLeadsTo() {
        func failure(wantsPlay: Bool = true, local: Bool = false, network: Bool = false,
                     reloadedLately: Bool = false) -> StreamRecovery.Failure {
            StreamRecovery.onFailure(wantsPlay: wantsPlay, local: local, network: network, reloadedLately: reloadedLately)
        }
        #expect(failure() == .reload)
        #expect(failure(reloadedLately: true) == .giveUp)
        #expect(failure(network: true) == .recover)
        #expect(failure(network: true, reloadedLately: true) == .recover)
        #expect(failure(local: true, network: true) == .giveUp)
        #expect(failure(wantsPlay: false, network: true) == .stayPaused)
    }

    @Test func aURLErrorInsideAnotherIsTheNetwork() {
        let lost = NSError(domain: NSURLErrorDomain, code: NSURLErrorNetworkConnectionLost)
        let wrapped = NSError(domain: "AVFoundationErrorDomain", code: -11800, userInfo: [NSUnderlyingErrorKey: lost])
        #expect(PartFailure(lost).network)
        #expect(PartFailure(wrapped).network)
        // An address that ran out (403) or is gone (404).
        #expect(!PartFailure(NSError(domain: NSURLErrorDomain, code: NSURLErrorNoPermissionsToReadFile)).network)
        #expect(!PartFailure(NSError(domain: "CoreMediaErrorDomain", code: -12938)).network)
        #expect(!PartFailure(nil).network)
    }
}

@Suite("Parts that can't be played", .serialized) // one audio session
@MainActor
struct BookPlayerFailureTests {
    /// `seconds` of silence (8 kHz, 8 bit, mono) in a file.
    private static func silence(seconds: UInt32) throws -> URL {
        let rate: UInt32 = 8_000, length = rate * seconds
        func bytes<T: FixedWidthInteger>(_ value: T) -> Data { withUnsafeBytes(of: value.littleEndian) { Data($0) } }
        var wav = Data("RIFF".utf8) + bytes(length + 36) + Data("WAVEfmt ".utf8) + bytes(UInt32(16))
        wav += bytes(UInt16(1)) + bytes(UInt16(1)) + bytes(rate) + bytes(rate) + bytes(UInt16(1)) + bytes(UInt16(8))
        wav += Data("data".utf8) + bytes(length) + Data(repeating: 128, count: Int(length))
        let file = temporaryFile("part.wav")
        try FileManager.default.createDirectory(at: file.deletingLastPathComponent(), withIntermediateDirectories: true)
        try wav.write(to: file)
        return file
    }

    private final class Failures { var places: [(part: Int, offsetMs: Int64)] = [] }

    private func player(_ failures: Failures) -> BookPlayer {
        let player = BookPlayer()
        player.onEvent = { [weak player] event in
            guard case .failed = event, let place = player?.position else { return }
            failures.places.append(place)
        }
        return player
    }

    private func eventually(_ what: Comment, _ condition: () -> Bool) async throws {
        for _ in 0..<800 {
            if condition() { return }
            try await Task.sleep(for: .milliseconds(10))
        }
        Issue.record("Timed out waiting for \(what)")
    }

    @Test func aQueuedPartThatFailsWaitsUntilItIsReached() async throws {
        let failures = Failures()
        let player = player(failures)
        player.load([try Self.silence(seconds: 3), temporaryFile("missing.wav"), try Self.silence(seconds: 3)],
                    part: 0, offsetMs: 0, speed: 1, play: true)
        try await eventually("the first part near its end") { (player.position?.offsetMs ?? 0) > 2_000 }
        #expect(player.isPlaying)
        #expect(failures.places.isEmpty)
        try await eventually("the second part's failure") { !failures.places.isEmpty }
        // Not skipped over: the place is the start of the part that failed.
        #expect(failures.places.first?.part == 1)
        #expect(failures.places.first?.offsetMs == 0)
        player.clear()
    }

    @Test func aQueuedPartThatWorksByThenJustPlays() async throws {
        let failures = Failures()
        let player = player(failures)
        let late = temporaryFile("late.wav")
        player.load([try Self.silence(seconds: 3), late], part: 0, offsetMs: 0, speed: 1, play: true)
        try await eventually("the first part playing") { (player.position?.offsetMs ?? 0) > 1_000 }
        try FileManager.default.createDirectory(at: late.deletingLastPathComponent(), withIntermediateDirectories: true)
        try FileManager.default.copyItem(at: try Self.silence(seconds: 3), to: late)
        try await eventually("the second part playing") { player.position?.part == 1 && (player.position?.offsetMs ?? 0) > 500 }
        #expect(failures.places.isEmpty)
        player.clear()
    }

    @Test func aPartThatFailsKeepsThePlaceAskedFor() async throws {
        let failures = Failures()
        let player = player(failures)
        player.load([temporaryFile("missing.wav"), try Self.silence(seconds: 3)], part: 0, offsetMs: 1_500, speed: 1, play: true)
        try await eventually("the failure") { !failures.places.isEmpty }
        #expect(failures.places.first?.part == 0)
        #expect(failures.places.first?.offsetMs == 1_500)
        player.clear()
    }
}
