import Foundation
import Testing
@testable import Novarr

@Suite("Seeking in a book", .serialized) // real players
@MainActor
struct BookPlayerSeekTests {
    @Test func onlyTheLastSeekCounts() {
        var seeks = LatestOnly()
        let first = seeks.begin()
        #expect(seeks.isLatest(first))
        let second = seeks.begin()
        #expect(!seeks.isLatest(first)) // called off: its end changes nothing
        #expect(seeks.isLatest(second))
    }

    /// A minute of silence (8 kHz, 8 bit, mono).
    private func silence() throws -> URL {
        let rate: UInt32 = 8_000, length = rate * 60
        func bytes<T: FixedWidthInteger>(_ value: T) -> Data { withUnsafeBytes(of: value.littleEndian) { Data($0) } }
        var wav = Data("RIFF".utf8) + bytes(length + 36) + Data("WAVEfmt ".utf8) + bytes(UInt32(16))
        wav += bytes(UInt16(1)) + bytes(UInt16(1)) + bytes(rate) + bytes(rate) + bytes(UInt16(1)) + bytes(UInt16(8))
        wav += Data("data".utf8) + bytes(length) + Data(repeating: 128, count: Int(length))
        let url = temporaryFile("silence.wav")
        try FileManager.default.createDirectory(at: url.deletingLastPathComponent(), withIntermediateDirectories: true)
        try wav.write(to: url)
        return url
    }

    /// The place read never goes back to an earlier one, in a part or across two.
    @Test func quickSkipsAddUp() async throws {
        let file = try silence()
        let player = BookPlayer()
        defer { player.clear() }
        player.load([file, file], part: 0, offsetMs: 5_000, speed: 1, play: false)
        for (part, target) in [(0, 10_000), (0, 20_000), (0, 30_000), (1, 8_000), (1, 16_000), (1, 24_000)] as [(Int, Int64)] {
            player.seek(part: part, offsetMs: target)
            for _ in 0..<20 {
                let place = try #require(player.position)
                #expect(place.part == part && abs(place.offsetMs - target) < 50, "\(place) for part \(part) at \(target)")
                await Task.yield()
            }
        }
        // Until the part is ready, and after (the end of a seek can come before that).
        for _ in 0..<100 {
            let place = try #require(player.position)
            #expect(place.part == 1 && abs(place.offsetMs - 24_000) < 50, "\(place)")
            try await Task.sleep(for: .milliseconds(10))
        }
        #expect(player.player.currentItem?.status == .readyToPlay)
        // The place is the player's own again: it moves once it plays.
        player.play()
        for _ in 0..<300 where (player.position?.offsetMs ?? 0) <= 24_200 { try await Task.sleep(for: .milliseconds(10)) }
        #expect((player.position?.offsetMs ?? 0) > 24_200)
    }
}
